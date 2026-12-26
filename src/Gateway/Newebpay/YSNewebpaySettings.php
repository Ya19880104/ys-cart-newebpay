<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
use YangSheep\Ecommerce\Admin\YSAdminApp;
use YangSheep\Ecommerce\Admin\YSAdminAssets;
use YangSheep\Ecommerce\Admin\Partials\YSAdminTextPartial;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMethodSwitch;
use YangSheep\Ecommerce\Core\Provider\YSProviderFirstEnable;
use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState;
use YangSheep\Ecommerce\Services\Checkout\YSCheckoutAllowlistMerge;
use YangSheep\Ecommerce\Admin\Ui\YSAdminUi;
use YangSheep\Ecommerce\Utils\YSCrypto;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\YSEcommerce;
use YangSheep\YSCartNewebpay\Plugin;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShippingLimits;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayStoreMapCheck;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayShippingLimits::class, false ) ) {
	require_once dirname( __DIR__, 2 ) . '/Shipping/Newebpay/YSNewebpayShippingLimits.php';
}

final class YSNewebpaySettings {
	private const NONCE_ACTION = 'ys_ec_newebpay_save_settings';

	/** 新版後台設定表單的 id。 */
	public const FORM_ID = 'ys-newebpay-settings-form';
	/** API 分頁關閉藍新並存檔後，導到 YS CART 供應商管理頁時帶的參數（見 handle_save()、render_disabled_notice()）。 */
	private const DISABLED_NOTICE_ARG = 'ys_ec_newebpay_disabled';
	/** 打開的付款方式沒有加進結帳顯示清單時，存檔後網址帶的參數（見 handle_save()、checkout_list_note()）。 */
	private const LIST_FAILED_ARG     = 'ys_newebpay_list_failed';
	/** 「金流方式」分頁哪幾格期限沒有存，存檔後網址帶的參數（見 save_time_limits()）。 */
	private const TIME_ERRORS_ARG     = 'ys_newebpay_time_errors';
	/** 「物流方式」分頁哪幾格上限沒有存，存檔後網址帶的參數（見 YSNewebpayShippingLimits::save()）。 */
	private const LIMIT_ERRORS_ARG    = 'ys_newebpay_limit_errors';
	private const PROVIDERS_PAGE      = 'ys-ec-providers';
	public const PAYMENT_SNAPSHOT_FIELD  = 'ys_ec_newebpay_payment_snapshot';
	public const SHIPPING_SNAPSHOT_FIELD = 'ys_ec_newebpay_shipping_snapshot';

	public const TABS = [
		'api'         => 'API 設定',
		'payment'     => '金流方式',
		'shipping'    => '物流方式',
		'installment' => '分期設定',
		'callbacks'   => '回呼網址',
		'log'         => '除錯記錄',
	];

	/**
	 * 可以填的期限：別名 => [ 最小, 最大, 可不可以留空 ]。範圍照藍新《線上交易─幕前支付技術串接手冊》NDNF-1.1.9：
	 * 交易有效時間 TradeLimit 是 60～900 秒，沒有送就不限制（第 29 頁）；繳費有效期限 ExpireDate 最多 180 天（第 30 頁）。
	 */
	private const TIME_LIMITS = [
		'credit_seconds'  => [ 60, 900, true ],
		'atm_expire_days' => [ 1, 180, false ],
		'cvs_expire_days' => [ 1, 180, false ],
		'bar_expire_days' => [ 1, 180, false ],
	];

	public const SETTING_KEYS = [
		'enabled'          => 'ys_ec_newebpay_enabled',
		'test_mode'        => 'ys_ec_newebpay_test_mode',
		'merchant_id'      => 'ys_ec_newebpay_merchant_id',
		'hash_key'         => 'ys_ec_newebpay_hash_key',
		'hash_iv'          => 'ys_ec_newebpay_hash_iv',
		'debug_enabled'    => 'ys_ec_newebpay_debug_enabled',
		'trade_limit'      => 'ys_ec_newebpay_trade_limit',
		'atm_expire_days'  => 'ys_ec_newebpay_atm_expire_days',
		'cvs_expire_days'  => 'ys_ec_newebpay_cvs_expire_days',
		'bar_expire_days'  => 'ys_ec_newebpay_barcode_expire_days',
		'credit_seconds'   => 'ys_ec_newebpay_credit_trade_seconds',
		'inst_flag'        => 'ys_ec_newebpay_inst_flag',
		'credit_enabled'   => 'ys_ec_newebpay_credit_enabled',
		'inst_enabled'     => 'ys_ec_newebpay_installment_enabled',
		'atm_enabled'      => 'ys_ec_newebpay_atm_enabled',
		'cvs_enabled'      => 'ys_ec_newebpay_cvs_enabled',
		'barcode_enabled'  => 'ys_ec_newebpay_barcode_enabled',
		'linepay_enabled'  => 'ys_ec_newebpay_linepay_enabled',
		'applepay_enabled' => 'ys_ec_newebpay_applepay_enabled',
	];

	public const PAYMENT_METHOD_IDS = [
		'credit_enabled'   => 'ys_ec_newebpay_credit',
		'inst_enabled'     => 'ys_ec_newebpay_installment',
		'atm_enabled'      => 'ys_ec_newebpay_atm',
		'cvs_enabled'      => 'ys_ec_newebpay_cvs',
		'barcode_enabled'  => 'ys_ec_newebpay_barcode',
		'linepay_enabled'  => 'ys_ec_newebpay_linepay',
		'applepay_enabled' => 'ys_ec_newebpay_applepay',
	];

	public const METHOD_KEY_TO_ID = [
		'credit'   => 'ys_ec_newebpay_credit',
		'inst'     => 'ys_ec_newebpay_installment',
		'atm'      => 'ys_ec_newebpay_atm',
		'cvs'      => 'ys_ec_newebpay_cvs',
		'barcode'  => 'ys_ec_newebpay_barcode',
		'linepay'  => 'ys_ec_newebpay_linepay',
		'applepay' => 'ys_ec_newebpay_applepay',
	];

	public const LOGISTICS_METHODS = [
		'ys_ec_newebpay_ship_711_c2c'    => '7-ELEVEN C2C 超商取貨',
		'ys_ec_newebpay_ship_family_c2c' => '全家 C2C 超商取貨',
		'ys_ec_newebpay_ship_hilife_c2c' => '萊爾富 C2C 超商取貨',
		'ys_ec_newebpay_ship_ok_c2c'     => 'OK mart C2C 超商取貨',
		'ys_ec_newebpay_ship_711_b2c'    => '7-ELEVEN B2C 超商取貨',
	];

	public static function register(): void {
		add_filter( 'ys_ec_admin_kh_addon_routes', [ __CLASS__, 'khamba_routes' ] );
		add_action( 'admin_post_ys_ec_newebpay_save_settings', [ __CLASS__, 'handle_save' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render_disabled_notice' ] );
	}

	/**
	 * API 分頁關閉藍新並存檔後，handle_save() 導到 YS CART 的供應商管理頁（藍新設定頁只在啟用時註冊，導回那頁會是
	 * 「沒有存取權限」）。YS CART 的供應商切換只帶 ys_ec_provider_updated=1、不印通知，所以「已儲存」由這裡在那一頁印。
	 * 核心有中央浮出通知（YSAdminNoticePartial::feedback）時只交給它：右下浮出、不放帶框提示，送出後由核心從網址拿掉
	 * ys_ec_newebpay_disabled，重新整理不會再跳。沒有的核心照舊掛 admin_notices、帶 WordPress 通知外框，讓 YS CART 的
	 * 通知搬移規則收進頁內（同 YS CART 的 YSPaymentListBadNotice）。
	 * 沒有中央浮出通知的核心不會拿掉這個參數：在供應商管理頁再打開藍新時網址還帶著，供應商已經開著就不印。
	 */
	public static function render_disabled_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$flag = isset( $_GET[ self::DISABLED_NOTICE_ARG ] ) && is_string( $_GET[ self::DISABLED_NOTICE_ARG ] )
			? sanitize_key( wp_unslash( $_GET[ self::DISABLED_NOTICE_ARG ] ) )
			: '';
		if ( self::PROVIDERS_PAGE !== $page || '1' !== $flag || self::is_provider_enabled() ) {
			return;
		}

		$message = __( '藍新設定已儲存，藍新已停用。', 'ys-cart-newebpay' );
		// 中央通知元件會自己跳脫文字；原生通知照原樣輸出，要先跳脫。
		if ( method_exists( YSAdminNoticePartial::class, 'feedback' ) ) {
			YSAdminNoticePartial::feedback( [
				'tone'       => 'success',
				'text'       => $message,
				'query_keys' => [ self::DISABLED_NOTICE_ARG ],
			] );
		} elseif ( class_exists( YSAdminNoticePartial::class ) ) {
			YSAdminNoticePartial::render( [
				'tone'            => 'success',
				'text'            => $message,
				'wp_admin_notice' => true,
				'attrs'           => [ 'role' => 'status' ],
			] );
		} elseif ( function_exists( 'wp_admin_notice' ) ) {
			wp_admin_notice( esc_html( $message ), [ 'type' => 'success' ] );
		}
	}

	/** 只宣告供應商設定頁；舊核心忽略這個篩選器。 */
	public static function khamba_routes( $routes ): array {
		$routes = is_array( $routes ) ? $routes : [];
		$routes['ys-provider-newebpay'] = [ '' ];
		return $routes;
	}

	public static function enqueue_assets( string $hook ): void {
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		if ( false === strpos( $hook, 'ys-ec-newebpay' )
			&& false === strpos( $hook, 'ys-ecommerce-newebpay' )
			&& false === strpos( $hook, 'ys-provider-newebpay' )
			&& ! in_array( $page, [ 'ys-ec-newebpay', 'ys-ecommerce-newebpay', 'ys-provider-newebpay' ], true )
		) {
			return;
		}

		if ( defined( 'YS_ECOMMERCE_URL' ) && defined( 'YS_ECOMMERCE_VERSION' ) ) {
			wp_enqueue_script(
				'ys-ec-password-toggle',
				YS_ECOMMERCE_URL . 'assets/js/admin/ys-ec-password-toggle.js',
				[],
				YS_ECOMMERCE_VERSION,
				true
			);
		}

		wp_enqueue_script(
			'ys-ec-newebpay-test-connection',
			YS_CART_NEWEBPAY_URL . 'assets/js/admin/newebpay-test-connection.js',
			[],
			YS_CART_NEWEBPAY_VERSION,
			true
		);

		wp_localize_script(
			'ys-ec-newebpay-test-connection',
			'ysNewebpayTestConnection',
			[
				'endpoint' => esc_url_raw( rest_url( 'ys-ecommerce-headless/v1/admin/newebpay/test-connection' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
			]
		);
	}

	public static function default_for( string $alias ): string {
		return match ( $alias ) {
			'test_mode'       => '1',
			'enabled',
			'debug_enabled',
			'credit_enabled',
			'inst_enabled',
			'atm_enabled',
			'cvs_enabled',
			'barcode_enabled',
			'linepay_enabled',
			'applepay_enabled',
			'trade_limit'     => '0',
			'atm_expire_days' => '3',
			'cvs_expire_days' => '3',
			'bar_expire_days' => '3',
			'inst_flag'       => '3,6,12',
			default           => '',
		};
	}

	public static function get( string $alias, string $fallback = '' ): string {
		$key = self::SETTING_KEYS[ $alias ] ?? '';
		if ( '' === $key ) {
			return $fallback;
		}

		return (string) YSEcommerce::get_instance()->get_setting(
			$key,
			'' !== $fallback ? $fallback : self::default_for( $alias )
		);
	}

	public static function is_global_enabled(): bool {
		return '1' === self::get( 'enabled', '0' );
	}

	public static function is_method_enabled( string $method ): bool {
		$method_id = self::METHOD_KEY_TO_ID[ $method ] ?? '';
		if ( '' !== $method_id && class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_method_enabled( 'payment', $method_id, Plugin::manifest() );
		}

		$alias = $method . '_enabled';
		return self::is_global_enabled() && '1' === self::get( $alias, '0' );
	}

	/** 供應商的付款有沒有開。 */
	public static function is_payment_open(): bool {
		return method_exists( YSProviderLifecycleState::class, 'is_capability_enabled' )
			? YSProviderLifecycleState::is_capability_enabled( 'ys_newebpay', 'payment', Plugin::manifest() )
			: self::is_global_enabled();
	}

	/**
	 * 這一種付款方式能不能在 YS CART「金流設置」那一列開關。
	 *
	 * 按下去會同時寫結帳清單與這一種方式自己的開關。YS CART 3.0.6 起，那一列連方式自己的開關一起看，關著的都在那裡打得開；
	 * 回 false 的話，「打開這些付款方式」那一行也不會列。之前的 YS CART 只看結帳清單：不在清單裡的打得開；還在清單裡
	 * （或清單沒存過＝全部都算在內）卻關著的，那一列會顯示成開著、結帳頁沒有，所以鎖住，請店家到藍新設定頁打開。
	 */
	public static function is_method_switchable( string $method ): bool {
		if ( self::is_method_enabled( $method ) ) {
			return true;
		}
		$method_id = self::METHOD_KEY_TO_ID[ $method ] ?? '';
		if ( '' === $method_id || ! class_exists( YSPaymentMethodSwitch::class ) || ! self::is_payment_open() ) {
			return false;
		}
		// 看 YS CART 有沒有「打開這些付款方式」的那一支，不比版本字串：它跟「那一列也看方式自己的開關」是同一版加的。
		if ( method_exists( YSProviderFirstEnable::class, 'open_unwritten' ) ) {
			return true;
		}

		return ! YSPaymentMethodSwitch::in_list( YSPaymentMethodSwitch::checkout_list( YSEcommerce::get_instance() ), $method_id );
	}

	/** 藍新設定頁裡這一種付款方式的開關（分期在「分期設定」分頁）；供應商關著時設定頁打不開，給供應商管理頁。 */
	public static function method_url( string $method ): string {
		if ( ! self::is_payment_open() ) {
			return admin_url( 'admin.php?page=' . self::PROVIDERS_PAGE );
		}

		return admin_url( 'admin.php?page=ys-provider-newebpay&tab=' . ( 'inst' === $method ? 'installment' : 'payment' ) . '#' . ( self::SETTING_KEYS[ $method . '_enabled' ] ?? '' ) );
	}

	public static function is_logistics_method_enabled( string $method_id ): bool {
		if ( ! isset( self::LOGISTICS_METHODS[ $method_id ] ) ) {
			return false;
		}

		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_method_enabled( 'shipping', $method_id, Plugin::manifest() );
		}

		return self::is_global_enabled()
			&& '1' === (string) YSEcommerce::get_instance()->get_setting( 'shipping_' . $method_id . '_enabled', '0' );
	}

	/**
	 * @return array<string,string>
	 */
	public static function get_all(): array {
		$out = [];
		$ec  = YSEcommerce::get_instance();

		foreach ( self::SETTING_KEYS as $alias => $key ) {
			$out[ $alias ] = (string) $ec->get_setting( $key, self::default_for( $alias ) );
		}

		return $out;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function get_settings_for_render(): array {
		$settings = self::get_all();
		$ec       = YSEcommerce::get_instance();

		$settings['enabled']         = self::is_provider_enabled() ? '1' : '0';
		$settings['hash_key_is_set'] = '' !== (string) ( $settings['hash_key'] ?? '' );
		$settings['hash_iv_is_set']  = '' !== (string) ( $settings['hash_iv'] ?? '' );
		$settings['hash_key']        = '';
		$settings['hash_iv']         = '';
		$settings['logistics']       = [];

		$has_lifecycle = self::has_lifecycle_method_writer() && method_exists( YSProviderLifecycleState::class, 'get_methods_state' );
		if ( $has_lifecycle ) {
			// 此表單編輯方法層。供應商或能力暫停時，仍顯示店家原先設定的開關。
			$state = YSProviderLifecycleState::get_methods_state( 'payment' );
			$checked_aliases = [];
			foreach ( self::PAYMENT_METHOD_IDS as $alias => $method_id ) {
				$enabled = self::method_layer_enabled( $state, $method_id );
				$settings[ $alias ] = $enabled ? '1' : '0';
				if ( $enabled ) {
					$checked_aliases[] = $alias;
				}
			}
			$settings['payment_snapshot'] = implode( ',', $checked_aliases );
		}

		$shipping_state = $has_lifecycle ? YSProviderLifecycleState::get_methods_state( 'shipping' ) : [];
		$checked_shipping = [];
		foreach ( self::LOGISTICS_METHODS as $method_id => $label ) {
			$enabled = $has_lifecycle
				? self::method_layer_enabled( $shipping_state, $method_id )
				: '1' === (string) $ec->get_setting( 'shipping_' . $method_id . '_enabled', '0' );

			$settings['logistics'][ $method_id ] = [
				'label'   => $label,
				'enabled' => $enabled ? '1' : '0',
			];
			if ( $enabled ) {
				$checked_shipping[] = $method_id;
			}
		}
		if ( $has_lifecycle ) {
			$settings['shipping_snapshot'] = implode( ',', $checked_shipping );
		}

		return $settings;
	}

	public static function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '權限不足。', 'ys-cart-newebpay' ), 403 );
		}

		check_admin_referer( self::NONCE_ACTION );

		$ec  = YSEcommerce::get_instance();
		$tab = self::sanitize_tab( isset( $_POST['ys_ec_newebpay_tab'] ) && is_string( $_POST['ys_ec_newebpay_tab'] ) ? wp_unslash( $_POST['ys_ec_newebpay_tab'] ) : 'api' );
		$saved = true;
		$list_failed = null;
		$time_errors = null;
		$limit_errors = null;

		switch ( $tab ) {
			case 'api':
				// 先寫供應商開關。核心沒寫成時，這次的測試模式、商店代號與金鑰都不寫。
				$saved = self::save_provider_enabled( isset( $_POST[ self::SETTING_KEYS['enabled'] ] ) );
				if ( ! $saved ) {
					break;
				}
				// 執行環境看送出的值：新版後台是「正式環境」「測試環境」兩個選項，選正式會送 '0'；
				// 舊版後台的勾選框不勾時不送。只有 '1' 存成測試環境，其他（'0'、沒送、不是字串）都是正式環境，存值格式不變。
				// 直接比原值：前後帶空白的 '1' 也算正式環境，不先去空白。
				$key = self::SETTING_KEYS['test_mode'];
				$ec->update_setting( $key, isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) && '1' === wp_unslash( $_POST[ $key ] ) ? '1' : '0' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 只跟 '1' 比對，不存原值

				// 欄位不是字串（例如被送成陣列）時當作沒送：不寫這一欄，也不出轉型警告。
				$key = self::SETTING_KEYS['merchant_id'];
				if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) {
					$merchant_id = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
					$ec->update_setting( $key, mb_substr( $merchant_id, 0, 20 ) );
				}

				$key      = self::SETTING_KEYS['hash_key'];
				$hash_key = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
				if ( '' !== $hash_key ) {
					$ec->update_setting( self::SETTING_KEYS['hash_key'], YSCrypto::encrypt_for_storage( $hash_key ) );
				}

				$key     = self::SETTING_KEYS['hash_iv'];
				$hash_iv = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
				if ( '' !== $hash_iv ) {
					$ec->update_setting( self::SETTING_KEYS['hash_iv'], YSCrypto::encrypt_for_storage( $hash_iv ) );
				}
				break;

			case 'payment':
				// 分期開關在另一個表單。
				$saved = self::save_tab_methods( 'payment', array_diff_key( self::PAYMENT_METHOD_IDS, [ 'inst_enabled' => true ] ), $list_failed );
				$time_errors = $saved ? self::save_time_limits() : [];
				break;

			case 'shipping':
				$method_ids = array_keys( self::LOGISTICS_METHODS );
				$saved = self::save_tab_methods( 'shipping', array_combine( $method_ids, $method_ids ) );
				$limit_errors = $saved ? YSNewebpayShippingLimits::save( $method_ids ) : [];
				break;

			case 'installment':
				$saved = self::save_tab_methods( 'payment', [ 'inst_enabled' => self::PAYMENT_METHOD_IDS['inst_enabled'] ], $list_failed );
				if ( ! $saved ) {
					break;
				}
				$key = self::SETTING_KEYS['inst_flag'];
				if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) {
					$inst_flag = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
					$inst_flag = preg_replace( '/[^0-9,]/', '', $inst_flag ) ?: '3,6,12';
					$ec->update_setting( $key, mb_substr( $inst_flag, 0, 64 ) );
				}
				break;

			case 'log':
				$key = self::SETTING_KEYS['debug_enabled'];
				$ec->update_setting( $key, isset( $_POST[ $key ] ) ? '1' : '0' );
				break;
		}

		$redirect = wp_get_referer() ?: admin_url( 'admin.php?page=ys-provider-newebpay' );
		$args     = [
			'tab'   => $tab,
			'saved' => $saved ? '1' : '0',
		];
		if ( null !== $list_failed ) {
			// false＝拿掉：上一次存檔留在網址上的不沿用。
			$args[ self::LIST_FAILED_ARG ] = $list_failed ? '1' : false;
		}
		if ( null !== $time_errors ) {
			$args[ self::TIME_ERRORS_ARG ] = [] !== $time_errors ? implode( ',', $time_errors ) : false;
		}
		if ( null !== $limit_errors ) {
			$args[ self::LIMIT_ERRORS_ARG ] = [] !== $limit_errors ? implode( ',', $limit_errors ) : false;
		}
		if ( 'api' === $tab && $saved && ! isset( $_POST[ self::SETTING_KEYS['enabled'] ] ) && self::has_provider_lifecycle() ) {
			// 這次存檔關閉（或維持關閉）藍新：有供應商生命週期的 YS CART 只為啟用中的供應商註冊設定頁
			// （YSProviderLifecycleRegistry::enabled_admin_pages()），導回藍新設定頁會是「沒有存取權限」。
			// 照 YS CART 供應商切換的作法導到供應商管理頁、帶 ys_ec_provider_updated=1；「已儲存」由 render_disabled_notice() 印。
			// 沒有生命週期的舊 YS CART 開關只存在本外掛設定裡、不影響設定頁註冊，照原本導回設定頁。
			$redirect = admin_url( 'admin.php?page=' . self::PROVIDERS_PAGE );
			$args     = [
				'ys_ec_provider_updated'  => '1',
				self::DISABLED_NOTICE_ARG => '1',
			];
		}
		wp_safe_redirect( add_query_arg( $args, $redirect ) );
		exit;
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '權限不足。', 'ys-cart-newebpay' ), 403 );
		}

		$settings            = self::get_settings_for_render();
		$hash_key_is_set     = (bool) ( $settings['hash_key_is_set'] ?? false );
		$hash_iv_is_set      = (bool) ( $settings['hash_iv_is_set'] ?? false );
		$nonce_action        = self::NONCE_ACTION;
		$tab                 = self::sanitize_tab( isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? $_GET['tab'] : 'api' );
		$snapshot_fields     = array_filter( match ( $tab ) {
			'payment', 'installment' => [ self::PAYMENT_SNAPSHOT_FIELD => $settings['payment_snapshot'] ?? null ],
			'shipping'              => [ self::SHIPPING_SNAPSHOT_FIELD => $settings['shipping_snapshot'] ?? null ],
			default                 => [],
		}, 'is_string' );
		$tabs                = self::TABS;
		$page_url            = admin_url( 'admin.php?page=ys-provider-newebpay' );
		$save_status         = isset( $_GET['saved'] ) && is_string( $_GET['saved'] ) ? sanitize_key( wp_unslash( $_GET['saved'] ) ) : null;
		$save_failed         = '0' === $save_status;
		$saved               = ! $save_failed && ( '1' === $save_status || isset( $_GET['ys_ec_newebpay_saved'] ) );
		$rebuilt             = method_exists( YSAdminAssets::class, 'is_rebuilt_request' ) && YSAdminAssets::is_rebuilt_request();
		// 新版後台、核心有中央浮出通知（feedback）與原位一行字（line）時，存檔結果不放頁首帶框提示：成功只交給右下浮出通知
		// （樣板送出）；失敗是浮出通知加上表單卡片最上面一行紅字（$save_failure，樣板印）。浮出通知送出後由核心從網址拿掉
		// 存檔參數，重新整理不會再跳。核心沒有這兩個方法、或是舊版後台時，照舊畫帶框提示。
		$save_feedback       = $rebuilt && method_exists( YSAdminNoticePartial::class, 'feedback' ) && method_exists( YSAdminNoticePartial::class, 'line' );
		// YS CART 3.0.7 起，欄名在左、欄位在右的頁面往下捲時頁首跟著（手機固定在最下面）：「儲存設定」放頁首，改了還沒存時旁邊寫「尚未儲存」。
		// 更早的頁首會捲走，照舊放在表單最下面。
		$head_save           = $rebuilt && is_callable( [ YSAdminUi::class, 'supports' ] ) && YSAdminUi::supports( 'layout.field_rows' );
		$save_failure        = '';
		$notify_url          = YSNewebpayCallbackControllerProxy::notify_url();
		$return_url          = YSNewebpayCallbackControllerProxy::return_url();
		$store_callback_url  = rest_url( 'ys-ecommerce/v1/newebpay/store-callback' );
		$shipping_notify_url = rest_url( 'ys-ecommerce/v1/newebpay/shipping-notify' );
		// 這次打開的付款方式沒有加進結帳顯示清單時的一行提示，樣板印在分頁最上面；沒有時是空陣列。
		$list_note           = $saved ? self::checkout_list_note( $tab ) : [];
		// 「金流方式」分頁的期限、「物流方式」分頁的上限；上一次存檔有哪幾格沒有存時，樣板寫 $unsaved_note，那幾格下面各寫一行原因。
		$time_errors         = $saved && 'payment' === $tab ? array_values( array_intersect( array_keys( self::TIME_LIMITS ), self::listed_errors( self::TIME_ERRORS_ARG ) ) ) : [];
		$time_fields         = 'payment' === $tab ? self::time_fields( $settings, $time_errors ) : [];
		$limit_fields        = 'shipping' === $tab ? YSNewebpayShippingLimits::fields( self::LOGISTICS_METHODS, $saved ? self::listed_errors( self::LIMIT_ERRORS_ARG ) : [] ) : [];
		$limit_errors        = array_filter( array_column( array_merge( ...array_values( $limit_fields ) ), 'error' ) );
		$unsaved_note        = [] !== $time_errors || [] !== $limit_errors ? __( '其他設定已儲存。寫著紅字的那幾格沒有儲存，請改好再按一次「儲存設定」。', 'ys-cart-newebpay' ) : '';
		// 顧客開不了門市地圖時留下的原因，樣板印在「物流方式」分頁最上面。
		$store_map_notes     = 'shipping' === $tab ? YSNewebpayStoreMapCheck::store_notes() : [];

		if ( class_exists( YSAdminApp::class ) ) {
			YSAdminApp::open( '藍新 NewebPay 設定', '金物流 / 藍新', [], '', $head_save ? [ 'save' => [ 'form' => self::FORM_ID, 'label' => __( '儲存設定', 'ys-cart-newebpay' ), 'unsaved' => true ] ] : [] );
		}

		if ( $save_failed ) {
			$message = 'api' === $tab
				? __( '未能儲存藍新啟用狀態，這次的 API 設定都沒有儲存。請重新載入本頁後再試。', 'ys-cart-newebpay' )
				: __( '未能儲存藍新付款或物流方式。請重新載入本頁後再試。', 'ys-cart-newebpay' );
			// 中央通知元件會自己跳脫文字；原生通知照原樣輸出，要先跳脫。
			if ( $save_feedback ) {
				$save_failure = $message;
				YSAdminNoticePartial::feedback( [ 'tone' => 'danger', 'text' => $message, 'query_keys' => [ 'saved' ] ] );
			} elseif ( class_exists( YSAdminNoticePartial::class ) ) {
				YSAdminNoticePartial::render( [ 'tone' => 'danger', 'text' => $message ] );
			} elseif ( function_exists( 'wp_admin_notice' ) ) {
				wp_admin_notice( esc_html( $message ), [ 'type' => 'error' ] );
			}
		}

		if ( ! is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] ) ) {
			self::render_core_note( __( '編號統一需要核心 3.0.6，目前沿用舊格式。', 'ys-cart-newebpay' ) );
		}
		// 看 YS CART 有沒有先前付款的入帳入口（YSNewebpaySupersededCredit 用的那一支），不比版本字串。
		if ( ! method_exists( YSPaymentLifecycleService::class, 'credit_superseded_payment' ) ) {
			self::render_core_note( __( '先前送出的付款要自動入帳，需要 YS CART 3.0.6 以上。', 'ys-cart-newebpay' ) );
		}

		$template = dirname( __DIR__, 3 ) . '/templates/admin/gateways/newebpay-settings.php';
		if ( $rebuilt ) {
			$template = dirname( __DIR__, 3 ) . '/templates/admin/gateways/newebpay-settings-kh.php';
		}
		if ( is_readable( $template ) ) {
			include $template;
		} else {
			echo '<div class="notice notice-error"><p>' . esc_html__( '找不到藍新設定樣板。', 'ys-cart-newebpay' ) . '</p></div>';
		}

		if ( class_exists( YSAdminApp::class ) ) {
			YSAdminApp::close();
		}
	}

	/**
	 * 付款方式存成打開了，但沒有加進「金流設置」的結帳顯示清單（清單讀不到、格式不對或寫不進去），結帳頁不會出現：
	 * 給店家的一行說明與去處，格式是 YSAdminNoticePartial 的參數。不需要提示時回空陣列。
	 *
	 * @return array<string,mixed>
	 */
	private static function checkout_list_note( string $tab ): array {
		$flag = isset( $_GET[ self::LIST_FAILED_ARG ] ) && is_string( $_GET[ self::LIST_FAILED_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::LIST_FAILED_ARG ] ) ) : '';
		if ( '1' !== $flag || ! in_array( $tab, [ 'payment', 'installment' ], true ) ) {
			return [];
		}

		return [
			'tone'  => 'warning',
			'text'  => __( '這次打開的付款方式沒有加進金流設置的結帳顯示清單：讀取或寫入這份清單時出錯。請到金流設置確認要在結帳頁顯示的付款方式都已打開。', 'ys-cart-newebpay' ),
			'link'  => [ 'text' => __( '前往金流設置', 'ys-cart-newebpay' ), 'href' => admin_url( 'admin.php?page=ys-ec-payment-setup' ) ],
			'attrs' => [ 'role' => 'alert' ],
		];
	}

	/** 填的期限整理成要存的值（空字串＝不限制）；不是範圍內的整數時回 null。 */
	public static function clean_time_limit( string $alias, string $value ): ?string {
		[ $min, $max, $optional ] = self::TIME_LIMITS[ $alias ];
		$value = trim( $value );
		if ( '' === $value ) {
			return $optional ? '' : null;
		}

		return 1 === preg_match( '/^\d{1,6}$/D', $value ) && (int) $value >= $min && (int) $value <= $max ? (string) (int) $value : null;
	}

	/**
	 * 存「金流方式」分頁的期限：超出範圍的那一格不存、保留原本的值，其他照存。欄位沒有送、或不是字串時不動。
	 *
	 * @return list<string> 沒有存的別名
	 */
	private static function save_time_limits(): array {
		$errors = [];
		foreach ( array_keys( self::TIME_LIMITS ) as $alias ) {
			$key = self::SETTING_KEYS[ $alias ];
			if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
				continue;
			}
			$value = self::clean_time_limit( $alias, sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) );
			if ( null === $value ) {
				$errors[] = $alias;
				continue;
			}
			YSEcommerce::get_instance()->update_setting( $key, $value );
		}

		return $errors;
	}

	/** @return list<string> 上一次存檔沒有存的欄位，照網址原樣；用的地方自己核對是不是真的有那一格。 */
	private static function listed_errors( string $arg ): array {
		return isset( $_GET[ $arg ] ) && is_string( $_GET[ $arg ] ) ? explode( ',', sanitize_text_field( wp_unslash( $_GET[ $arg ] ) ) ) : [];
	}

	/**
	 * 「金流方式」分頁的期限欄位，新舊兩版樣板共用。
	 *
	 * @param array<string,mixed> $settings
	 * @param list<string>        $errors   上一次存檔沒有存的別名
	 * @return list<array{name:string,label:string,hint:string,value:string,min:string,max:string,error:string}>
	 */
	private static function time_fields( array $settings, array $errors ): array {
		$fields = [];
		foreach ( [
			'credit_seconds'  => [ __( '刷卡交易時間（秒）', 'ys-cart-newebpay' ), __( '信用卡、分期與 Apple Pay：顧客到藍新的付款頁後，要在幾秒內付完，可以填 60 到 900。留空就是不限制。', 'ys-cart-newebpay' ), __( '這一格沒有儲存。請填 60 到 900 的整數，或留空。', 'ys-cart-newebpay' ) ],
			'atm_expire_days' => [ __( 'ATM 繳費期限（天）', 'ys-cart-newebpay' ), __( '取得轉帳帳號後，要在幾天內繳費，可以填 1 到 180。', 'ys-cart-newebpay' ), '' ],
			'cvs_expire_days' => [ __( '超商代碼繳費期限（天）', 'ys-cart-newebpay' ), __( '取得繳費代碼後，要在幾天內繳費，可以填 1 到 180。', 'ys-cart-newebpay' ), '' ],
			'bar_expire_days' => [ __( '超商條碼繳費期限（天）', 'ys-cart-newebpay' ), __( '取得繳費條碼後，要在幾天內繳費，可以填 1 到 180。', 'ys-cart-newebpay' ), '' ],
		] as $alias => [ $label, $hint, $error ] ) {
			$fields[] = [
				'name'  => self::SETTING_KEYS[ $alias ],
				'label' => $label,
				'hint'  => $hint,
				'value' => (string) ( $settings[ $alias ] ?? '' ),
				'min'   => (string) self::TIME_LIMITS[ $alias ][0],
				'max'   => (string) self::TIME_LIMITS[ $alias ][1],
				'error' => ! in_array( $alias, $errors, true ) ? '' : ( '' !== $error ? $error : __( '這一格沒有儲存。請填 1 到 180 的整數。', 'ys-cart-newebpay' ) ),
			];
		}

		return $fields;
	}

	/** YS CART 較舊、少了某項功能時的一行灰字。 */
	private static function render_core_note( string $text ): void {
		if ( is_callable( [ YSAdminTextPartial::class, 'render' ] ) ) {
			YSAdminTextPartial::render( [ 'text' => $text, 'tag' => 'p', 'tone' => 'muted' ] );
			return;
		}
		echo '<p class="description">' . esc_html( $text ) . '</p>';
	}

	public static function get_nonce_action(): string {
		return self::NONCE_ACTION;
	}

	private static function sanitize_tab( string $tab ): string {
		$tab = sanitize_key( $tab );
		return isset( self::TABS[ $tab ] ) ? $tab : 'api';
	}

	private static function is_provider_enabled(): bool {
		if ( method_exists( YSProviderLifecycleState::class, 'is_provider_enabled' ) ) {
			return YSProviderLifecycleState::is_provider_enabled( 'ys_newebpay', Plugin::manifest() );
		}

		return self::is_global_enabled();
	}

	/** YS CART 有供應商生命週期開關（讀與寫都有）時回 true；save_provider_enabled() 用同一個判斷決定開關寫到哪裡。 */
	private static function has_provider_lifecycle(): bool {
		return method_exists( YSProviderLifecycleState::class, 'set_provider_enabled' )
			&& method_exists( YSProviderLifecycleState::class, 'is_provider_enabled' );
	}

	/** 核心回失敗，或舊核心讀回不是這次送出的值時回 false。 */
	private static function save_provider_enabled( bool $enabled ): bool {
		if ( ! self::has_provider_lifecycle() ) {
			YSEcommerce::get_instance()->update_setting( self::SETTING_KEYS['enabled'], $enabled ? '1' : '0' );
			return true;
		}

		$manifest = Plugin::manifest();
		// 原值未變時略過核心初始化，避免填入店家這次沒有設定的方法。
		if ( $enabled === YSProviderLifecycleState::is_provider_enabled( 'ys_newebpay', $manifest, true ) ) {
			return true;
		}

		$result = YSProviderLifecycleState::set_provider_enabled( 'ys_newebpay', $enabled, $manifest );
		if ( null !== $result ) {
			return true === $result;
		}

		// 舊版回 void，只有以 fresh 讀回證明開關已落地，才繼續存其他 API 設定。
		return $enabled === YSProviderLifecycleState::is_provider_enabled( 'ys_newebpay', $manifest, true );
	}

	/** @param array<string,mixed> $state */
	private static function method_layer_enabled( array $state, string $method_id ): bool {
		$value = $state[ $method_id ]['enabled'] ?? false;
		return is_scalar( $value ) && YSProviderLifecycleState::truthy( $value );
	}

	private static function has_lifecycle_method_writer(): bool {
		return method_exists( YSProviderLifecycleState::class, 'set_provider_methods_enabled' )
			|| method_exists( YSProviderLifecycleState::class, 'update_methods_state' );
	}

	/**
	 * @param array<string,string> $method_ids  本分頁的開關對應方式 ID
	 * @param bool|null            $list_failed 付款：這次打開的方式有沒有哪一種沒加進結帳顯示清單；物流不動它
	 */
	private static function save_tab_methods( string $domain, array $method_ids, ?bool &$list_failed = null ): bool {
		$is_payment = 'payment' === $domain;
		if ( $is_payment ) {
			$list_failed = false;
		}
		$has_lifecycle = self::has_lifecycle_method_writer();
		$initial = [];
		if ( $has_lifecycle ) {
			$snapshot_field = $is_payment ? self::PAYMENT_SNAPSHOT_FIELD : self::SHIPPING_SNAPSHOT_FIELD;
			$snapshot = $_POST[ $snapshot_field ] ?? null;
			if ( ! is_string( $snapshot ) ) {
				wp_die(
					esc_html__( '表單已過期，這次的變更尚未儲存，請重新載入藍新設定頁後再儲存。', 'ys-cart-newebpay' ),
					'',
					[
						'response'  => 400,
						'link_url'  => admin_url( 'admin.php?page=ys-provider-newebpay' ),
						'link_text' => esc_html__( '返回藍新設定頁', 'ys-cart-newebpay' ),
					]
				);
				return false;
			}
			$initial = explode( ',', wp_unslash( $snapshot ) );
		}

		$ec = YSEcommerce::get_instance();
		$changed = [];
		foreach ( $method_ids as $alias => $method_id ) {
			$key = $is_payment ? self::SETTING_KEYS[ $alias ] : 'shipping_' . $method_id . '_enabled';
			$enabled = isset( $_POST[ $key ] );
			if ( $has_lifecycle ) {
				if ( $enabled !== in_array( $alias, $initial, true ) ) {
					$changed[ $method_id ] = $enabled;
				}
			} elseif ( $is_payment || $enabled !== ( '1' === (string) $ec->get_setting( $key, '0' ) ) ) {
				$ec->update_setting( $key, $enabled ? '1' : '0' );
			}
		}

		if ( [] === $changed ) {
			return true;
		}
		// 先寫核心方法層。這步失敗時保留原結帳清單及分期頁其他設定。
		if ( ! self::sync_lifecycle_methods( $domain, $changed ) ) {
			return false;
		}
		if ( $is_payment ) {
			$list_failed = ! self::merge_into_checkout_list( array_keys( array_filter( $changed ) ) );
			self::remove_from_checkout_list( array_keys( array_diff_key( $changed, array_filter( $changed ) ) ) );
		}
		return true;
	}

	/**
	 * 在藍新設定頁關掉的付款方式也移出結帳清單，和「金流設置」那一列同一個結果，那一列就能直接再打開。
	 * 清單沒存過（不限）或讀不懂時不動。別的請求同時改了清單就重讀再試。
	 *
	 * @param list<string> $method_ids
	 */
	private static function remove_from_checkout_list( array $method_ids ): void {
		$ec = YSEcommerce::get_instance();
		if ( [] === $method_ids || ! class_exists( YSPaymentMethodSwitch::class ) || ! method_exists( $ec, 'compare_and_set_setting' ) ) {
			return;
		}

		$result = 'lost';
		for ( $round = 0; 'lost' === $result && $round < 8; $round++ ) {
			$raw  = $ec->get_setting( 'gateway_enabled_list', '' );
			$list = YSPaymentMethodSwitch::read_list( $raw, $malformed );
			$kept = array_values( array_diff( $list ?? [], $method_ids ) );
			if ( null === $list || $malformed || count( $kept ) === count( $list ) ) {
				return;
			}
			$result = $ec->compare_and_set_setting( 'gateway_enabled_list', $raw, (string) wp_json_encode( $kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}
		if ( 'written' !== $result ) {
			YSLogger::warning( 'newebpay', '藍新付款方式未能移出結帳顯示清單', [ 'list' => 'gateway_enabled_list', 'methods' => $method_ids, 'result' => $result ] );
		}
	}

	/**
	 * @param list<string> $method_ids
	 * @return bool 有哪一種沒加進去（清單讀不到、格式不對、寫不進去）就回 false
	 */
	private static function merge_into_checkout_list( array $method_ids ): bool {
		if ( ! class_exists( YSCheckoutAllowlistMerge::class ) ) {
			return true;
		}

		$list = 'gateway_enabled_list';
		$done = true;
		foreach ( $method_ids as $method_id ) {
			$result = YSCheckoutAllowlistMerge::merge( $list, $method_id, false );
			if ( in_array( $result, YSCheckoutAllowlistMerge::FAILURE_RESULTS, true ) ) {
				$done = false;
				YSLogger::warning( 'newebpay', '藍新付款方式未能加進結帳顯示清單', [ 'list' => $list, 'method' => $method_id, 'result' => $result ] );
			}
		}

		return $done;
	}

	/** @param array<string,bool> $enabled_by_method 本次提交更動的方式 */
	private static function sync_lifecycle_methods( string $domain, array $enabled_by_method ): bool {
		if ( method_exists( YSProviderLifecycleState::class, 'set_provider_methods_enabled' ) ) {
			return YSProviderLifecycleState::set_provider_methods_enabled( $domain, 'ys_newebpay', $enabled_by_method );
		}
		if ( ! method_exists( YSProviderLifecycleState::class, 'update_methods_state' )
			|| ! method_exists( YSProviderLifecycleState::class, 'get_methods_state' ) ) {
			return false;
		}

		$state = YSProviderLifecycleState::get_methods_state( $domain, true );
		$order = 0;
		foreach ( $state as $row ) {
			if ( is_array( $row ) && isset( $row['order'] ) ) {
				$order = max( $order, (int) $row['order'] + 1 );
			}
		}

		foreach ( $enabled_by_method as $method_id => $enabled ) {
			$row = is_array( $state[ $method_id ] ?? null ) ? $state[ $method_id ] : [ 'order' => $order++ ];
			$row['enabled']     = $enabled;
			$row['provider_id'] = 'ys_newebpay';
			$state[ $method_id ] = $row;
		}

		$result = YSProviderLifecycleState::update_methods_state( $domain, $state );
		if ( null !== $result ) {
			return true === $result;
		}

		// 舊版回 void，只有以公開 fresh 讀回證明本次變動才繼續存其他設定。
		$saved = YSProviderLifecycleState::get_methods_state( $domain, true );
		foreach ( $enabled_by_method as $method_id => $enabled ) {
			if ( $enabled !== ( $saved[ $method_id ]['enabled'] ?? null )
				|| 'ys_newebpay' !== ( $saved[ $method_id ]['provider_id'] ?? null ) ) {
				return false;
			}
		}
		return true;
	}
}
