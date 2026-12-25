<?php

namespace YangSheep\YSCartNewebpay;

use YangSheep\Ecommerce\Api\Storefront\YSRequestParser;
use YangSheep\Ecommerce\Api\Storefront\YSRestAuth;
use YangSheep\Ecommerce\Api\Storefront\YSRestResponder;
use YangSheep\Ecommerce\Gateways\YSGatewayRegistry;
use YangSheep\Ecommerce\Security\YSInboundPermission;
use YangSheep\Ecommerce\Shipping\YSShippingRegistry;
use YangSheep\YSCartNewebpay\Admin\YSNewebpayOrderShipmentHint;
use YangSheep\YSCartNewebpay\Analytics\YSNewebpayOrderSourceReturnHosts;
use YangSheep\YSCartNewebpay\Api\Admin\YSNewebpayTestConnectionController;
use YangSheep\YSCartNewebpay\Api\YSNewebpayCallbackController;
use YangSheep\YSCartNewebpay\Api\YSNewebpayInboundPolicy;
use YangSheep\YSCartNewebpay\Api\YSNewebpayShippingNotifyController;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayApplePayGateway;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayAtmGateway;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayBarcodeDisplay;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayBarcodeGateway;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayCreditGateway;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayCvsGateway;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayInstallmentGateway;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayLatePaid;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayLinePayGateway;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentAttempt;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentReconciler;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings;
use YangSheep\YSCartNewebpay\Logistics\Newebpay\YSNewebpayLogisticsClient;
use YangSheep\YSCartNewebpay\Services\Shipping\Adapters\YSNewebpayAdapter;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayCheckoutPairing;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipmentOrderNumber;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipmentRefusal;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipping;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipping711B2C;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipping711C2C;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShippingFamilyC2C;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShippingHilifeC2C;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShippingOkC2C;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShippingRequester;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayStoreMapCheck;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayStoreSelector;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	private static ?self $instance = null;

	private const REGISTERED_SHIPPING_IDS = [
		'ys_ec_newebpay_ship_711_c2c',
		'ys_ec_newebpay_ship_family_c2c',
		'ys_ec_newebpay_ship_hilife_c2c',
		'ys_ec_newebpay_ship_ok_c2c',
		'ys_ec_newebpay_ship_711_b2c',
	];

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function init(): void {
		YSNewebpaySettings::register();
		// 核心 3.0.6 在 init 20 整理訂單來源的回跳網域，這裡（plugins_loaded）先掛上；類別等核心真的套用時才載入。
		add_filter( 'ys_ec_order_source_return_hosts', [ YSNewebpayOrderSourceReturnHosts::class, 'declare_hosts' ] );

		add_filter( 'ys_ec_provider_manifests', [ $this, 'register_manifest' ], 10, 1 );
		add_action( 'ys_ec_register_gateways', [ $this, 'register_gateways' ] );
		add_action( 'ys_ec_register_shipping_methods', [ $this, 'register_shipping_methods' ] );
		add_action( 'ys_ec_register_admin_rest_routes', [ $this, 'register_admin_routes' ] );
		add_action( 'ys_ec_register_storefront_routes', [ $this, 'register_storefront_routes' ] );
		add_action( 'ys_ec_register_payment_reconcilers', [ $this, 'register_payment_reconcilers' ] );
		add_action( 'rest_api_init', [ $this, 'register_public_routes' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_store_selector_bridge' ] );
		// 感謝頁與會員訂單明細的超商條碼：在 YS CART 顯示的三段文字下補上掃得到的條碼。
		add_filter( 'do_shortcode_tag', [ $this, 'append_payment_barcodes' ], 10, 2 );
		add_filter( 'ys_ec_shipping_requester', [ $this, 'register_shipping_requester' ], 10, 2 );
		add_filter( 'ys_ec_shipping_carrier_adapter', [ $this, 'register_carrier_adapter' ], 10, 2 );
		add_filter( 'ys_ec_shipping_provider_labels', [ $this, 'register_shipping_provider_label' ] );
		// 先付款的藍新超商取貨，物流單要送付款時的編號（YS CART 3.0.2.1.6 起有這個掛點）。
		add_filter( 'ys_ec_shipping_merchant_trade_no', [ YSNewebpayShipmentOrderNumber::class, 'for_core' ], 99, 4 );
		// 選了藍新超商取貨，結帳只列配得上的付款方式（YS CART 3.0.6 起才有運送方式這個參數，之前的照舊）。
		add_filter( 'ys_ec_available_payment_gateways', [ YSNewebpayCheckoutPairing::class, 'payments' ], 10, 2 );
		add_filter( 'ys_ec_available_shipping_methods', [ YSNewebpayCheckoutPairing::class, 'shippings' ], 10, 3 );
		add_filter( 'ys_ec_validate_store_selection', [ YSNewebpayCheckoutPairing::class, 'zero_payment' ], 10, 5 );
		add_filter( 'ys_ec_shipping_method_setup_note', [ YSNewebpayCheckoutPairing::class, 'setup_note' ], 10, 2 );
		// 藍新拒絕建立物流單：訂單頁寫出原因；升級前就停住的訂單放開一次，讓店家改完收件人重新建立。
		add_action( 'ys_ec_admin_order_detail_sidebar_before_timeline', [ YSNewebpayOrderShipmentHint::class, 'enqueue' ] );
		add_filter( 'ys_ec_shipment_failure_reason', [ YSNewebpayOrderShipmentHint::class, 'failure_reason' ], 10, 3 );
		add_action( 'admin_init', [ YSNewebpayShipmentRefusal::class, 'release_recorded' ] );
		// 重付時把上一次藍新付款嘗試的鍵歸檔進 Core 的付款嘗試歷史（只在前一次是藍新時貢獻）。
		add_filter( 'ys_ec_repay_attempt_history_keys', [ YSNewebpayPaymentAttempt::class, 'contribute_history_keys' ], 10, 4 );
		// 顧客到付款頁沒付就離開，過 YS CART 的等候時間可以重新付款；沒有入帳的付款留 YS CART 讀得到的紀錄（YSNewebpayLatePaid）。
		add_filter( 'ys_ec_redirect_late_success_recorded', [ YSNewebpayLatePaid::class, 'declare_recorded' ], 10, 3 );
		add_filter( 'ys_ec_payment_late_success_keys', [ YSNewebpayLatePaid::class, 'contribute_key' ] );
		// ATM、超商代碼：告訴 YS CART 這兩種給的是繳費號碼、哪一筆還沒有繳（YS CART 3.0.7 起才會問）。
		add_filter( 'ys_ec_offline_code_payment_methods', [ YSNewebpayLatePaid::class, 'contribute_code_methods' ] );
		add_filter( 'ys_ec_payment_code_unpaid', [ YSNewebpayLatePaid::class, 'code_unpaid' ], 10, 4 );
		add_action( 'ys_ec_order_paid', [ YSNewebpayLatePaid::class, 'on_order_paid' ], 10, 1 );
	}

	/**
	 * @param array<int,array<string,mixed>> $manifests
	 * @return array<int,array<string,mixed>>
	 */
	public function register_manifest( array $manifests ): array {
		$manifests[] = self::manifest();

		return $manifests;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function manifest(): array {
		static $manifest = null;

		if ( null === $manifest ) {
			$manifest = require YS_CART_NEWEBPAY_DIR . 'manifest.php';
		}

		return $manifest;
	}

	/**
	 * 供應商的付款開著，每一種付款方式都登記：單獨關掉的在 YS CART「金流設置」還有那一列，按得回來。
	 * 結帳與重新付款的清單由 YS CART 看每一種方式自己的開關，關掉的不會列；直接送出時閘道也會擋（process_payment()）。
	 *
	 * 供應商關掉之後，已付款的藍新單仍要能線上退款，而 YS CART 退款時要找得到閘道；所以憑證還在、能線上退款的照樣登記。
	 * 不能線上退款的（ATM、超商代碼、超商條碼）登記了也沒有用處，不登記。
	 */
	public function register_gateways(): void {
		if ( ! class_exists( YSGatewayRegistry::class ) ) {
			return;
		}

		$open       = $this->is_payment_enabled();
		$configured = ( new \YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayClient() )->is_configured();

		$gateways = [
			'ys_ec_newebpay_credit'      => YSNewebpayCreditGateway::class,
			'ys_ec_newebpay_installment' => YSNewebpayInstallmentGateway::class,
			'ys_ec_newebpay_atm'         => YSNewebpayAtmGateway::class,
			'ys_ec_newebpay_cvs'         => YSNewebpayCvsGateway::class,
			'ys_ec_newebpay_barcode'     => YSNewebpayBarcodeGateway::class,
			'ys_ec_newebpay_linepay'     => YSNewebpayLinePayGateway::class,
			'ys_ec_newebpay_applepay'    => YSNewebpayApplePayGateway::class,
		];

		foreach ( $gateways as $gateway_class ) {
			$gateway = new $gateway_class();
			if ( $open || ( $configured && $gateway->supports_gateway_refund() ) ) {
				YSGatewayRegistry::register( $gateway );
			}
		}
	}

	/**
	 * 付款對帳器只看外掛已載入、憑證已設定，不看供應商、能力、方式三層開關。
	 *
	 * 三層開關只決定還開不開放新結帳；關掉之後，已下單、還沒付款的藍新單仍要在逾時取消前向藍新補查。
	 * 憑證沒設時查不了藍新，不註冊，核心照「沒有對帳器」處理，不會顯示成會自動確認。
	 */
	public function register_payment_reconcilers( $registry ): void {
		if ( ! is_object( $registry )
			|| ! method_exists( $registry, 'register' )
			|| ! interface_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface' ) ) {
			return;
		}

		$client = new \YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayClient();
		if ( ! $client->is_configured() ) {
			return;
		}

		$registry->register( new YSNewebpayPaymentReconciler( $client ) );
	}

	public function register_shipping_methods(): void {
		if ( ! class_exists( YSShippingRegistry::class ) || ! $this->is_shipping_enabled() ) {
			return;
		}

		$methods = [
			'ys_ec_newebpay_ship_711_c2c'    => YSNewebpayShipping711C2C::class,
			'ys_ec_newebpay_ship_family_c2c' => YSNewebpayShippingFamilyC2C::class,
			'ys_ec_newebpay_ship_hilife_c2c' => YSNewebpayShippingHilifeC2C::class,
			'ys_ec_newebpay_ship_ok_c2c'     => YSNewebpayShippingOkC2C::class,
			'ys_ec_newebpay_ship_711_b2c'    => YSNewebpayShipping711B2C::class,
		];

		foreach ( $methods as $method_id => $method_class ) {
			if ( $this->is_method_enabled( 'shipping', $method_id ) ) {
				YSShippingRegistry::register( new $method_class() );
			}
		}
	}

	public function register_admin_routes( $registrar = null ): void {
		unset( $registrar );

		if ( ! $this->is_provider_enabled() ) {
			return;
		}

		YSNewebpayTestConnectionController::register_routes();
	}

	public function register_storefront_routes( string $namespace = '' ): void {
		// 付款通知與導回路由不綁三層開關：方式關掉後，已下單的藍新單仍要收得到入帳通知。
		// 憑證沒設時路由照樣在，由 handler 在驗章、找單之前回 503（可重試），不會拿空金鑰驗章。
		YSNewebpayCallbackController::register_routes();

		if ( ! $this->has_enabled_shipping_methods() ) {
			return;
		}

		register_rest_route(
			$namespace,
			'/stores/newebpay/map-url',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'newebpay_map_url' ],
				'permission_callback' => [ YSRestAuth::class, 'permission_customer_or_guest_write' ],
			]
		);
	}

	public function register_public_routes(): void {
		// 物流方式停用或憑證不齊時仍保留貨態通知路由；驗章與回應沿用 handler 的既有出口。
		YSNewebpayShippingNotifyController::register_routes();

		if ( ! $this->has_enabled_shipping_methods() ) {
			return;
		}

		register_rest_route(
			'ys-ecommerce/v1',
			'/newebpay/store-callback',
			[
				'methods'             => 'POST',
				'callback'            => [ YSNewebpayStoreSelector::class, 'handle_store_callback' ],
				'permission_callback' => [ self::class, 'store_callback_permission' ],
			]
		);
	}

	public static function store_callback_permission( \WP_REST_Request $request ) {
		if ( ! class_exists( YSInboundPermission::class ) ) {
			return true;
		}

		$callback = YSInboundPermission::build( 'newebpay_store_callback', YSNewebpayInboundPolicy::permission_options( [
			'body_max_bytes' => 65536,
			'rate_limit'     => YSNewebpayStoreSelector::INBOUND_RATE,
			'allowed_types'  => [ 'application/x-www-form-urlencoded' ],
			'verify_ip'      => false,
		] ) );
		return $callback( $request );
	}

	public function newebpay_map_url( \WP_REST_Request $request ): \WP_REST_Response {
		$params      = class_exists( YSRequestParser::class ) ? YSRequestParser::params( $request ) : $request->get_params();
		$shipping_id = sanitize_text_field( (string) ( $params['shipping_id'] ?? $params['shipping_method'] ?? '' ) );
		$cart_scope  = self::sanitize_cart_scope( (string) ( $params['cart_scope'] ?? 'default' ) );
		$return_url  = esc_url_raw( (string) ( $params['return_url'] ?? '' ) );
		$in_admin    = 'admin' === ( $params['context'] ?? '' );

		if ( ! $this->is_shipping_enabled() ) {
			return YSRestResponder::error( 'provider_disabled', '藍新物流尚未啟用。' );
		}

		if ( '' === $shipping_id ) {
			return YSRestResponder::error( 'missing_shipping_id', '缺少物流方式 ID。' );
		}

		if ( ! $this->is_method_enabled( 'shipping', $shipping_id ) ) {
			return YSRestResponder::error( 'shipping_method_disabled', '藍新物流方式尚未啟用。' );
		}

		$refusal = YSNewebpayStoreMapCheck::refusal( $shipping_id );
		$result  = '' === $refusal ? YSNewebpayStoreSelector::build_map_form_data( $shipping_id, $cart_scope, $return_url, $in_admin ? 'admin' : '', $in_admin ? self::store_map_order_id( $request, $params ) : 0 ) : false;
		if ( $result ) {
			return YSRestResponder::success( 'map_url_ready', '', $result );
		}

		// 原因已寫進日誌與設定頁；顧客看到的是下一步。店家在訂單頁更換門市（context 是 admin）時直接看原因。
		$for_store = '' !== $refusal && $in_admin && current_user_can( 'manage_options' );
		return YSRestResponder::error( 'map_url_failed', $for_store ? $refusal : __( '目前無法開啟門市地圖，請改用其他送貨方式，或稍後再試。', 'ys-cart-newebpay' ) );
	}

	/**
	 * 後台訂單頁更換門市，是替哪一張訂單開的地圖。請求沒有帶訂單編號時，從按下去的那一頁的網址取。
	 * 這個編號只跟著門市交回訂單頁，讓它核對還是不是同一張訂單；不拿來讀寫訂單。取不到時是 0。
	 *
	 * @param array<string,mixed> $params
	 */
	private static function store_map_order_id( \WP_REST_Request $request, array $params ): int {
		if ( is_scalar( $params['order_id'] ?? null ) && absint( $params['order_id'] ) > 0 ) {
			return absint( $params['order_id'] );
		}

		parse_str( (string) wp_parse_url( (string) $request->get_header( 'referer' ), PHP_URL_QUERY ), $page );
		return 'ys-ec-orders' === ( $page['page'] ?? '' ) && is_string( $page['id'] ?? null ) ? absint( $page['id'] ) : 0;
	}

	private static function sanitize_cart_scope( string $scope ): string {
		$scope = sanitize_key( $scope );
		if ( '' === $scope || ! preg_match( '/^[a-z0-9_]{1,32}$/', $scope ) ) {
			return 'default';
		}

		return $scope;
	}

	/** WordPress 的 do_shortcode_tag：每一個短代碼都會經過，不是 YS CART 顯示繳費資訊的短代碼就原樣交回。 */
	public function append_payment_barcodes( $output, $tag ) {
		return YSNewebpayBarcodeDisplay::append_to_shortcode( $output, $tag );
	}

	public function enqueue_store_selector_bridge(): void {
		if ( ! $this->has_enabled_shipping_methods() ) {
			return;
		}

		wp_enqueue_script(
			'ys-ec-newebpay-store-selector',
			YS_CART_NEWEBPAY_URL . 'assets/js/newebpay-store-selector.js',
			[],
			YS_CART_NEWEBPAY_VERSION,
			true
		);
	}

	public function register_shipping_requester( $requester, $method ) {
		if ( null !== $requester ) {
			return $requester;
		}

		if ( ! $this->has_enabled_shipping_methods() ) {
			return $requester;
		}

		if ( $method instanceof YSNewebpayShipping ) {
			return new YSNewebpayShippingRequester( $method );
		}

		return $requester;
	}

	public function register_carrier_adapter( $adapter, string $provider_key ) {
		if ( null !== $adapter ) {
			return $adapter;
		}

		// 核心以藍新的貨態對照推進既有訂單；新出貨方式仍由物流註冊控制。
		if ( 'newebpay' === $provider_key ) {
			return new YSNewebpayAdapter();
		}

		return $adapter;
	}

	/**
	 * @param array<string,string> $labels
	 * @return array<string,string>
	 */
	public function register_shipping_provider_label( array $labels ): array {
		if ( ! $this->has_enabled_shipping_methods() ) {
			return $labels;
		}

		$labels['newebpay'] = 'NewebPay';

		return $labels;
	}

	private function is_provider_enabled(): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_provider_enabled( 'ys_newebpay', self::manifest() );
		}

		return YSNewebpaySettings::is_global_enabled();
	}

	private function is_payment_enabled(): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_capability_enabled( 'ys_newebpay', 'payment', self::manifest() );
		}

		return $this->is_provider_enabled();
	}

	private function is_shipping_enabled(): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_capability_enabled( 'ys_newebpay', 'shipping', self::manifest() );
		}

		return $this->is_provider_enabled();
	}

	private function has_enabled_shipping_methods(): bool {
		if ( ! $this->is_shipping_enabled() ) {
			return false;
		}

		foreach ( self::REGISTERED_SHIPPING_IDS as $method_id ) {
			if ( $this->is_method_enabled( 'shipping', $method_id ) ) {
				return true;
			}
		}

		return false;
	}

	private function is_method_enabled( string $domain, string $method_id ): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_method_enabled( $domain, $method_id, self::manifest() );
		}

		if ( 'payment' === $domain ) {
			$legacy_map = array_flip( YSNewebpaySettings::METHOD_KEY_TO_ID );
			if ( ! isset( $legacy_map[ $method_id ] ) ) {
				return false;
			}

			return YSNewebpaySettings::is_method_enabled( $legacy_map[ $method_id ] );
		}

		if ( 'shipping' === $domain ) {
			return YSNewebpaySettings::is_logistics_method_enabled( $method_id );
		}

		return false;
	}
}
