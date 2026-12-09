<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

use YangSheep\Ecommerce\Handlers\YSShippingHandler;
use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority;
use YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentAttempt;
use YangSheep\YSCartNewebpay\Logistics\Newebpay\YSNewebpayLogisticsClient;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayPaymentAttempt::class, false ) ) {
	require_once dirname( __DIR__, 2 ) . '/Gateway/Newebpay/YSNewebpayPaymentAttempt.php';
}

/**
 * 藍新物流 requester。
 *
 * 三種號碼分開：
 *   - 商店訂單編號（MerchantOrderNo）＝ YS CART 授權落盤的物流特店交易編號 `merchant_trade_no`，
 *     送出前 Core 已把它釘回授權值（YSShippingHandler :1104-1106）；本外掛不再自己編號。
 *   - 供應商物流識別＝藍新回的 TradeNo，存成標籤的 provider_trade_no。
 *   - 寄件／追蹤碼＝LgsNo 或 StorePrintNo，存成 tracking_no。
 * 1.0.13 以前外掛自編 `YSL{訂單ID}T{秒}`，那些舊標籤只有在 provider_trade_no 就是舊號時才能用原號查詢與列印。
 */
final class YSNewebpayShippingRequester {
	/** 藍新物流商店訂單編號限制：20 碼內英數（與 Core 物流特店交易編號上限相同）。 */
	private const MERCHANT_ORDER_NO_PATTERN = '/^[A-Za-z0-9]{1,20}$/D';
	private const LEGACY_MERCHANT_ORDER_NO  = '/^YSL(\d+)T\d+$/D';

	private YSNewebpayShipping $shipping;
	private YSNewebpayLogisticsClient $client;

	public function __construct( YSNewebpayShipping $shipping, ?YSNewebpayLogisticsClient $client = null ) {
		$this->shipping = $shipping;
		$this->client   = $client ?: new YSNewebpayLogisticsClient();
	}

	/**
	 * 物流用到的 YS CART 版本與介面都在才回 true（3.0.2 起齊備）。
	 *
	 * 不在時不向藍新建單：建出去的物流單在舊 Core 上收不到貨態（物流通知需要 label_callback_authority()）。
	 * 版本下限與付款共用 YSNewebpayPaymentAttempt::REQUIRES_CORE；介面清單與 YSNewebpayShippingNotifyController::core_ready() 相同。
	 */
	public static function core_ready(): bool {
		if ( ! defined( 'YS_ECOMMERCE_VERSION' )
			|| version_compare( (string) YS_ECOMMERCE_VERSION, YSNewebpayPaymentAttempt::REQUIRES_CORE, '<' ) ) {
			return false;
		}

		return class_exists( YSShippingHandler::class )
			&& method_exists( YSShippingHandler::class, 'table' )
			&& class_exists( YSShippingDispatchAuthority::class )
			&& method_exists( YSShippingDispatchAuthority::class, 'with_order_serialization' )
			&& method_exists( YSShippingDispatchAuthority::class, 'label_callback_authority' )
			&& class_exists( YSShippingPipelineService::class )
			&& method_exists( YSShippingPipelineService::class, 'advance_from_carrier_status' );
	}

	/**
	 * Core 在登記送出之前呼叫：Core 版本或介面不足、沒有授權號或格式不符就擲例外，
	 * Core 判「送出前拒絕」、什麼都沒送。
	 *
	 * @param array<string,mixed> $order_data
	 */
	public function preflight( array $order_data ): void {
		if ( ! self::core_ready() ) {
			throw new \RuntimeException( self::core_not_ready_message() );
		}
		if ( '' === self::granted_merchant_order_no( $order_data ) ) {
			throw new \InvalidArgumentException( '缺少 YS CART 發的物流特店交易編號，或不是 20 碼內英數，未向藍新送出建單。' );
		}
	}

	/**
	 * @param array<string,mixed> $order_data
	 * @return array<string,mixed>
	 */
	public function create_order( array $order_data ): array {
		if ( ! self::core_ready() ) {
			// 正常流程 preflight 已擋下；這裡再守一次，什麼都不送。
			return [
				'success' => false,
				'outcome' => 'provider_failed',
				'message' => self::core_not_ready_message(),
			];
		}
		$merchant_order_no = self::granted_merchant_order_no( $order_data );
		if ( '' === $merchant_order_no ) {
			// 正常流程 preflight 已擋下；這裡再守一次，什麼都不送。
			return [
				'success' => false,
				'outcome' => 'provider_failed',
				'message' => '缺少 YS CART 發的物流特店交易編號，或不是 20 碼內英數，未向藍新送出建單。',
			];
		}
		$is_cod            = $this->is_cod_order( $order_data );
		$params            = [
			'MerchantOrderNo' => $merchant_order_no,
			'TradeType'       => $is_cod ? '1' : $this->shipping->get_trade_type(),
			'UserName'        => mb_substr( sanitize_text_field( (string) ( $order_data['receiver_name'] ?? '' ) ), 0, 20 ),
			'UserTel'         => preg_replace( '/[^0-9]/', '', (string) ( $order_data['receiver_phone'] ?? '' ) ),
			'UserEmail'       => $this->resolve_email( $order_data ),
			'StoreID'         => sanitize_text_field( (string) ( $order_data['receiver_store_id'] ?? '' ) ),
			'Amt'             => (string) max( 0, absint( $order_data['product_amount'] ?? 0 ) ),
			'NotifyURL'       => rest_url( 'ys-ecommerce/v1/newebpay/shipping-notify' ),
			'ItemDesc'        => mb_substr( sanitize_text_field( (string) ( $order_data['product_name'] ?? 'YS CART Order' ) ), 0, 50 ),
			'LgsType'         => $this->shipping->get_lgs_type(),
			'ShipType'        => $this->shipping->get_ship_type(),
			'TimeStamp'       => (string) time(),
		];

		if ( '' === $params['StoreID'] ) {
			// 什麼都沒送：明確失敗，Core 不必當成結果不明等人工裁決。
			return [
				'success' => false,
				'outcome' => 'provider_failed',
				'message' => 'NewebPay shipment requires selected CVS store.',
			];
		}

		$response = $this->client->create_shipment( $params );
		if ( empty( $response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $response['message'] ?? 'NewebPay shipment create failed.' ),
				'raw'     => $response,
			];
		}

		$data = is_array( $response['data'] ?? null ) ? $response['data'] : [];
		$echo = sanitize_text_field( (string) ( $data['MerchantOrderNo'] ?? '' ) );
		if ( '' !== $echo && ! hash_equals( $merchant_order_no, $echo ) ) {
			// 回的是另一張單：不能當成這張單已建立，也不能當成明確拒絕（Core 判結果不明、不自動重送）。
			YSLogger::error( 'newebpay_shipping', '藍新建單回覆的商店訂單編號與送出的不同，結果不明', [
				'merchant_order_no' => $merchant_order_no,
				'echo'              => $echo,
			] );
			return [
				'success' => false,
				'message' => '藍新回覆的商店訂單編號與送出的不同，建單結果不明，請到藍新後台核對。',
				'raw'     => $response,
			];
		}

		// 只認藍新交易編號；沒有就留空，Core 會判「成功但沒有物流編號＝結果不明」，不標已建立。
		$trade_no = sanitize_text_field( (string) ( $data['TradeNo'] ?? '' ) );
		$tracking = sanitize_text_field( (string) ( $data['LgsNo'] ?? $data['StorePrintNo'] ?? '' ) );
		$status   = sanitize_text_field( (string) ( $data['Status'] ?? $response['status'] ?? 'created' ) );

		YSLogger::info(
			'newebpay_shipping',
			'Shipment created',
			[
				'merchant_order_no' => $merchant_order_no,
				'trade_no'          => $trade_no,
				'lgs_type'          => $this->shipping->get_lgs_type(),
				'ship_type'         => $this->shipping->get_ship_type(),
			]
		);

		return [
			'success'           => true,
			'label_id'          => $merchant_order_no,
			'tracking_no'       => $tracking,
			'status'            => '' !== $status ? $status : 'created',
			'provider_trade_no' => $trade_no,
			'raw'               => $data,
		];
	}

	/**
	 * Core 以標籤的 provider_trade_no 加 context（:3461-3476）呼叫；查詢只送實送的商店訂單編號，
	 * 回覆必須是同一張單才算成功，否則 Core 不寫標籤。
	 *
	 * @param array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public function query_status( string $provider_trade_no, array $context = [] ): array {
		$provider_trade_no = sanitize_text_field( $provider_trade_no );
		$merchant_order_no = self::sent_merchant_order_no(
			$provider_trade_no,
			(string) ( $context['merchant_trade_no'] ?? '' ),
			(int) ( $context['order_id'] ?? 0 ),
			(string) ( $context['provider_trade_no'] ?? $provider_trade_no )
		);
		if ( '' === $merchant_order_no ) {
			return [
				'success' => false,
				'message' => '找不到這張物流單送給藍新的商店訂單編號，未向藍新查詢。',
			];
		}

		$response = $this->client->query_shipment(
			[
				'MerchantOrderNo' => $merchant_order_no,
				'TimeStamp'       => (string) time(),
			]
		);

		if ( empty( $response['success'] ) ) {
			return [
				'success' => false,
				'message' => (string) ( $response['message'] ?? 'NewebPay shipment query failed.' ),
				'raw'     => $response,
			];
		}

		$data = is_array( $response['data'] ?? null ) ? $response['data'] : [];
		$echo = sanitize_text_field( (string) ( $data['MerchantOrderNo'] ?? '' ) );
		$echo_trade_no = sanitize_text_field( (string) ( $data['TradeNo'] ?? '' ) );
		// 舊外掛把商店號存成 provider_trade_no 時，本地沒有藍新交易編號可比。
		$compare_trade_no = ! hash_equals( $merchant_order_no, $provider_trade_no );
		$log_context      = [
			'merchant_order_no' => $merchant_order_no,
			'provider_trade_no' => $provider_trade_no,
			'echo'              => $echo,
			'echo_trade_no'     => $echo_trade_no,
		];
		// 帶了號碼但不同：回的是另一張單。
		if ( ( '' !== $echo && ! hash_equals( $merchant_order_no, $echo ) )
			|| ( $compare_trade_no && '' !== $echo_trade_no && ! hash_equals( $provider_trade_no, $echo_trade_no ) ) ) {
			YSLogger::error( 'newebpay_shipping', '藍新物流查詢回覆不是這張單，未採用', $log_context );
			return [
				'success' => false,
				'message' => '藍新物流查詢回覆的單號與這張物流單不符，未採用。',
			];
		}
		// 沒帶商店號：證明不了是這張單，同樣不採用；顧客在前台更新貨態也會看到這段訊息，所以只說暫時無法確認。
		if ( '' === $echo ) {
			YSLogger::warning( 'newebpay_shipping', '藍新物流查詢回覆沒有商店訂單編號，暫時無法確認物流狀態，未採用', $log_context );
			return [
				'success' => false,
				'message' => '暫時無法確認物流狀態，請稍後再試。',
			];
		}

		$status = sanitize_text_field( (string) ( $data['RetId'] ?? $data['Status'] ?? $response['status'] ?? '' ) );

		return [
			'success'     => true,
			'status'      => $status,
			'status_text' => sanitize_text_field( (string) ( $data['RetString'] ?? $response['message'] ?? '' ) ),
			'tracking_no' => sanitize_text_field( (string) ( $data['LgsNo'] ?? $data['StorePrintNo'] ?? '' ) ),
			'update_time' => sanitize_text_field( (string) ( $data['EventTime'] ?? current_time( 'mysql' ) ) ),
			'data'        => $data,
			'raw'         => $data,
		];
	}

	/**
	 * 藍新物流取消尚未串接：回「不支援」，不向藍新送任何請求（Core :3061-3074 以 context 陣列呼叫）。
	 *
	 * @param array<string,mixed> $context
	 * @return array{outcome:string,message:string}
	 */
	public function cancel_order( array $context ): array {
		unset( $context );

		return [
			'outcome' => 'unsupported',
			'message' => '藍新物流目前不支援線上取消，請到藍新後台處理這張物流單。',
		];
	}

	/**
	 * Core 傳標籤的 provider_trade_no 陣列（:3770-3809）；3.0.2 的列印 context 沒有商店訂單編號，
	 * 所以逐一從標籤表找出唯一那張藍新標籤，用它實送的商店訂單編號列印。任何一張對不到就不產表單。
	 *
	 * @param string|array<int,mixed> $label_ids
	 * @param array<string,mixed>     $context
	 */
	public function get_print_url( string|array $label_ids, array $context = [] ): string {
		unset( $context );
		$ids = is_array( $label_ids ) ? $label_ids : [ $label_ids ];
		$ids = array_values(
			array_filter(
				array_map(
					static fn( $id ): string => sanitize_text_field( (string) $id ),
					$ids
				)
			)
		);

		if ( empty( $ids ) ) {
			return '';
		}

		$merchant_order_nos = [];
		foreach ( $ids as $provider_trade_no ) {
			$merchant_order_no = $this->merchant_order_no_for_print( $provider_trade_no );
			if ( '' === $merchant_order_no ) {
				YSLogger::error( 'newebpay_shipping', '找不到物流單送給藍新的商店訂單編號，未產生列印表單', [
					'provider_trade_no' => $provider_trade_no,
				] );
				return '';
			}
			$merchant_order_nos[] = $merchant_order_no;
		}

		$form = $this->client->build_print_label_form(
			[
				'LgsType'         => $this->shipping->get_lgs_type(),
				'ShipType'        => $this->shipping->get_ship_type(),
				'MerchantOrderNo' => wp_json_encode( $merchant_order_nos ),
				'TimeStamp'       => (string) time(),
			]
		);

		$print_key = 'ys_ec_print_' . wp_generate_password( 12, false );
		set_transient(
			$print_key,
			[
				'api_url' => $form['action_url'],
				'fields'  => $form['fields'],
			],
			300
		);

		return $print_key;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function modify_order( string $label_id, array $data ): array {
		$response = $this->client->modify_shipment(
			[
				'MerchantOrderNo' => sanitize_text_field( $label_id ),
				'LgsType'         => $this->shipping->get_lgs_type(),
				'ShipType'        => $this->shipping->get_ship_type(),
				'UserName'        => mb_substr( sanitize_text_field( (string) ( $data['receiver_name'] ?? '' ) ), 0, 20 ),
				'UserTel'         => preg_replace( '/[^0-9]/', '', (string) ( $data['receiver_phone'] ?? '' ) ),
				'UserEmail'       => sanitize_email( (string) ( $data['receiver_email'] ?? '' ) ),
				'StoreID'         => sanitize_text_field( (string) ( $data['receiver_store_id'] ?? '' ) ),
				'TimeStamp'       => (string) time(),
			]
		);

		return [
			'success' => ! empty( $response['success'] ),
			'message' => (string) ( $response['message'] ?? '' ),
			'data'    => $response['data'] ?? null,
			'raw'     => $response,
		];
	}

	/**
	 * @param array<int,string> $merchant_order_nos
	 * @return array<string,mixed>
	 */
	public function get_shipment_no( array $merchant_order_nos ): array {
		$merchant_order_nos = array_slice(
			array_values(
				array_filter(
					array_map(
						static fn( $id ): string => sanitize_text_field( (string) $id ),
						$merchant_order_nos
					)
				)
			),
			0,
			10
		);

		$response = $this->client->get_shipment_no(
			[
				'MerchantOrderNo' => wp_json_encode( $merchant_order_nos ),
				'TimeStamp'       => (string) time(),
			]
		);

		return [
			'success' => ! empty( $response['success'] ),
			'message' => (string) ( $response['message'] ?? '' ),
			'data'    => $response['data'] ?? null,
			'raw'     => $response,
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	public function trace( string $label_id ): array {
		$response = $this->client->trace(
			[
				'MerchantOrderNo' => sanitize_text_field( $label_id ),
				'TimeStamp'       => (string) time(),
			]
		);

		return [
			'success' => ! empty( $response['success'] ),
			'message' => (string) ( $response['message'] ?? '' ),
			'data'    => $response['data'] ?? null,
			'raw'     => $response,
		];
	}

	/**
	 * @param array<string,mixed> $order_data
	 */
	private function resolve_email( array $order_data ): string {
		$email = sanitize_email( (string) ( $order_data['receiver_email'] ?? $order_data['email'] ?? '' ) );
		if ( is_email( $email ) ) {
			return $email;
		}

		return sanitize_email( (string) get_option( 'admin_email', '' ) );
	}

	private static function core_not_ready_message(): string {
		return sprintf( '藍新物流需要 YS CART %s 以上版本，請先更新 YS CART；未向藍新送出建單。', YSNewebpayPaymentAttempt::REQUIRES_CORE );
	}

	/**
	 * Core 授權落盤的物流特店交易編號；缺或不是 20 碼內英數回空字串。
	 *
	 * @param array<string,mixed> $order_data
	 */
	private static function granted_merchant_order_no( array $order_data ): string {
		$merchant_order_no = $order_data['merchant_trade_no'] ?? null;

		return is_string( $merchant_order_no ) && 1 === preg_match( self::MERCHANT_ORDER_NO_PATTERN, $merchant_order_no )
			? $merchant_order_no
			: '';
	}

	/**
	 * 這張標籤實際送給藍新的商店訂單編號。
	 *
	 * 1.0.13 以前的舊標籤若 provider_trade_no 就是舊外掛號 `YSL{訂單ID}T{秒}`、而且訂單 ID 對得上，用原號；
	 * 其餘用標籤落盤的 merchant_trade_no（改用 YS CART 發的編號建單之後，實送值＝授權值）。都證明不了回空字串。
	 */
	private static function sent_merchant_order_no( string $provider_trade_no, string $merchant_trade_no, int $order_id, string $label_provider_trade_no ): string {
		if ( '' === $provider_trade_no || ! hash_equals( $provider_trade_no, $label_provider_trade_no ) ) {
			return '';
		}
		if ( 1 === preg_match( self::LEGACY_MERCHANT_ORDER_NO, $provider_trade_no, $matches ) ) {
			return $order_id > 0 && (int) $matches[1] === $order_id ? $provider_trade_no : '';
		}

		return 1 === preg_match( self::MERCHANT_ORDER_NO_PATTERN, $merchant_trade_no ) ? $merchant_trade_no : '';
	}

	/** 列印用：provider_trade_no 對到唯一一張未取消的本方式藍新標籤，回它實送的商店訂單編號。 */
	private function merchant_order_no_for_print( string $provider_trade_no ): string {
		if ( ! class_exists( YSShippingHandler::class ) ) {
			return '';
		}

		global $wpdb;
		$table = YSShippingHandler::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE provider = %s AND provider_trade_no = %s AND shipping_method = %s AND is_cancelled = 0 AND status != 'cancelled' ORDER BY id DESC LIMIT 2", 'newebpay', $provider_trade_no, $this->shipping->get_id() ) );
		if ( '' !== (string) ( $wpdb->last_error ?? '' ) || ! is_array( $rows ) || 1 !== count( $rows ) || ! is_object( $rows[0] ) ) {
			return '';
		}

		return self::sent_merchant_order_no(
			$provider_trade_no,
			(string) ( $rows[0]->merchant_trade_no ?? '' ),
			(int) ( $rows[0]->order_id ?? 0 ),
			(string) ( $rows[0]->provider_trade_no ?? '' )
		);
	}

	/**
	 * @param array<string,mixed> $order_data
	 */
	private function is_cod_order( array $order_data ): bool {
		if ( ! empty( $order_data['is_cod'] ) ) {
			return true;
		}

		$order_id = (int) ( $order_data['order_id'] ?? 0 );
		if ( $order_id <= 0 || ! class_exists( YSOrder::class ) ) {
			return false;
		}

		$order = YSOrder::find( $order_id );
		if ( ! $order ) {
			return false;
		}

		return in_array( (string) ( $order->payment_method ?? $order->gateway_id ?? '' ), [ 'ys_ec_cod', 'cod' ], true );
	}
}
