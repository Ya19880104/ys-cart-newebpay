<?php

namespace YangSheep\YSCartNewebpay\Api;

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Security\YSInboundPermission;
use YangSheep\Ecommerce\Security\YSRateLimiter;
use YangSheep\Ecommerce\Security\YSWebhookGuard;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayClient;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentAttempt;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayReturnLink;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayWebhookHandler;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayPaymentAttempt::class, false ) ) {
	require_once dirname( __DIR__ ) . '/Gateway/Newebpay/YSNewebpayPaymentAttempt.php';
}
if ( ! class_exists( YSNewebpayReturnLink::class, false ) ) {
	require_once dirname( __DIR__ ) . '/Gateway/Newebpay/YSNewebpayReturnLink.php';
}

final class YSNewebpayCallbackController {
	public const REST_NAMESPACE = 'ys-ecommerce/v1';
	private const MAX_BODY_BYTES = 65536;
	private const NOTIFY_RATE    = [ 300, 60 ];
	private const RETURN_RATE    = [ 600, 60 ];
	private const NOTIFY_TYPES   = [ 'application/x-www-form-urlencoded' ];

	/** 付款通知驗章失敗的計數桶：和 YS CART 3.0.2 的 check_failed_verification( 'newebpay_notify' ) 同一個桶。 */
	private const NOTIFY_FAILED_BUCKET = 'wh_in_newebpay_notify';

	/** 查單結果：找到這個號碼的付款嘗試（藍新目前或先前的嘗試，見 lookup_order_by_merchant_order_no()）。 */
	public const LOOKUP_FOUND = 'found';
	/** 查單結果：查詢確實執行而且沒有對應的付款嘗試（乾淨查無）。 */
	public const LOOKUP_MISSING = 'missing';
	/** 查單結果：查詢本身出錯或無法執行（連線未就緒、SQL 錯誤、例外），不等於查無。 */
	public const LOOKUP_ERROR = 'error';
	/** 保留值，目前沒有任何產生者：正常路在交易 COMMIT 之後才派付，查單不會遇到建立中的單。這個值不接進回應分支。 */
	public const LOOKUP_BUILDING = 'building';

	public static function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/newebpay/notify',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle_notify' ],
				'permission_callback' => [ __CLASS__, 'notify_permission' ],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/newebpay/return',
			[
				'methods'             => [ 'GET', 'POST' ],
				'callback'            => [ __CLASS__, 'handle_return' ],
				'permission_callback' => [ __CLASS__, 'return_permission' ],
			]
		);
	}

	public static function notify_permission( \WP_REST_Request $request ) {
		// 付款通知不論 YS CART 版本都先驗章，只對驗章失敗計數（通知不設時間鎖）。沒有「只對驗章失敗計數」的
		// YS CART，入站 permission 一律在驗章前計數，所以不用它，改由外掛做同樣的大小、內容類型與 IP 檢查，不計數。
		if ( class_exists( YSInboundPermission::class )
			&& ! method_exists( YSInboundPermission::class, 'record_verification_outcome' )
			&& ! method_exists( YSInboundPermission::class, 'check_failed_verification' ) ) {
			return self::notify_permission_without_rate_limit( $request );
		}

		return self::inbound_permission( 'newebpay_notify', [
			'body_max_bytes' => self::MAX_BODY_BYTES,
			'rate_limit'     => self::NOTIFY_RATE,
			'allowed_types'  => self::NOTIFY_TYPES,
		], $request );
	}

	/**
	 * 3.0.2 之前的 YS CART 用：和它的入站 permission 相同的大小、內容類型與 IP 檢查（回應碼與錯誤碼也相同），但不計數。
	 */
	private static function notify_permission_without_rate_limit( \WP_REST_Request $request ) {
		$size = strlen( (string) $request->get_body() );
		if ( $size > self::MAX_BODY_BYTES ) {
			YSLogger::warning( 'newebpay', 'Notify body too large', [ 'size' => $size, 'max' => self::MAX_BODY_BYTES ] );
			return new \WP_Error( 'ys_ec_body_too_large', 'Request body is too large.', [ 'status' => 413 ] );
		}

		$parsed = $request->get_content_type();
		$type   = strtolower( trim( (string) ( is_array( $parsed ) ? ( $parsed['value'] ?? '' ) : '' ) ) );
		if ( '' === $type ) {
			$raw  = strtolower( trim( (string) $request->get_header( 'content-type' ) ) );
			$type = '' === $raw ? '' : trim( explode( ';', $raw, 2 )[0] );
		}
		if ( ! in_array( $type, self::NOTIFY_TYPES, true ) ) {
			YSLogger::warning( 'newebpay', 'Notify unsupported content type', [ 'content_type' => $type ] );
			return new \WP_Error( 'ys_ec_unsupported_media_type', 'Unsupported media type.', [ 'status' => 415 ] );
		}

		if ( ! YSWebhookGuard::verify_ip( 'newebpay_notify' ) ) {
			return new \WP_Error( 'ys_ec_ip_blocked', 'IP not allowed.', [ 'status' => 403 ] );
		}

		return true;
	}

	public static function return_permission( \WP_REST_Request $request ) {
		return self::inbound_permission( 'newebpay_return', [
			'body_max_bytes' => self::MAX_BODY_BYTES,
			'rate_limit'     => self::RETURN_RATE,
			'allowed_types'  => [],
			'verify_ip'      => false,
		], $request );
	}

	private static function inbound_permission( string $context, array $opts, \WP_REST_Request $request ) {
		if ( ! class_exists( YSInboundPermission::class ) ) {
			return true;
		}

		$callback = YSInboundPermission::build( $context, YSNewebpayInboundPolicy::permission_options( $opts ) );
		return $callback( $request );
	}

	/** 沒有 Core 失驗 helper 時的既有付款通知備援，只由驗章結果出口呼叫。 */
	private static function notify_legacy_limit(): ?\WP_Error {
		if ( ! class_exists( YSRateLimiter::class ) || YSRateLimiter::check( self::NOTIFY_FAILED_BUCKET, self::NOTIFY_RATE[0], self::NOTIFY_RATE[1] ) ) {
			return null;
		}

		YSLogger::warning( 'newebpay', 'Notify verification failures rate limited', [
			'limit'  => self::NOTIFY_RATE[0],
			'window' => self::NOTIFY_RATE[1],
		] );
		return new \WP_Error( 'ys_ec_rate_limited', 'Too many requests.', [ 'status' => 429 ] );
	}

	public static function handle_notify( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( ! YSWebhookGuard::verify_ip( 'newebpay_notify' ) ) {
			return self::json_error( 'IP not allowed.', 403 );
		}

		$body = (string) $request->get_body();
		if ( strlen( $body ) > self::MAX_BODY_BYTES ) {
			return self::json_error( 'Body too large.', 413 );
		}

		// 取貨不付款的物流單，藍新記的通知網址是付款時給的這一個；收到的是物流通知（EncryptData_）就交給物流處理，驗章也由它做。
		$params = $request->get_params();
		if ( ! isset( $params['TradeInfo'] ) && isset( $params['EncryptData_'] ) ) {
			return YSNewebpayShippingNotifyController::handle_notify( $request );
		}

		$client = new YSNewebpayClient();
		if ( ! $client->is_configured() ) {
			return YSNewebpayInboundPolicy::report( $request, 'newebpay_notify', self::NOTIFY_RATE, null, self::notify_legacy_limit( ... ) )
				?? self::json_error( 'NewebPay is not configured.', 503 );
		}

		$signature_verified = false;
		$reason             = '';
		$decoded            = $client->verify_and_decode_callback( $params, $signature_verified, $reason );
		$rate_error = YSNewebpayInboundPolicy::report( $request, 'newebpay_notify', self::NOTIFY_RATE, $signature_verified, self::notify_legacy_limit( ... ) );
		if ( null !== $rate_error ) {
			return $rate_error;
		}
		if ( null === $decoded ) {
			YSLogger::warning( 'newebpay', 'Notify verification failed', self::unreadable_context( $params, $reason ) );
			return self::json_error( 'Invalid callback.', 400 );
		}

		// 不設任何以簽章或時間為條件的鍵：同一份通知可能是藍新的合法重送，也可能有兩份同時到。
		// 重複入帳由 YS CART 的訂單狀態 CAS 與 handler 的已完成標記擋下；回應只看這一份通知自己的落帳結果，
		// 有落盤證據回 200，其餘（查單出錯、沒有證據、例外）回 500，讓藍新重送時真的重跑一次。
		try {
			$result = self::settle_notify( $decoded );
		} catch ( \Throwable $error ) {
			YSLogger::error( 'newebpay', '藍新付款通知處理時發生例外，回 500 讓藍新重送', [ 'error_class' => get_class( $error ) ] );
			return self::json_error( 'Payment settlement temporarily failed.', 500 );
		}
		if ( null === $result ) {
			// 查單本身出錯不等於找不到單：不當成已收到。
			return self::json_error( 'Order lookup temporarily failed.', 500 );
		}
		if ( true === ( $result['not_found'] ?? null ) ) {
			// 已驗章的已付款對不到任何付款嘗試：handler 已記 CRITICAL。回 404，藍新會依它的重送規則再送。
			return self::json_error( 'Order not found.', 404 );
		}
		if ( true !== ( $result['ack'] ?? null ) ) {
			return self::json_error( 'Payment settlement not confirmed.', 500 );
		}

		return new \WP_REST_Response( 'OK', 200 );
	}

	/**
	 * 找單並交 handler。查單出錯回 null（控制器回 500）；乾淨查無交 handle_unmatched()：已付款記 CRITICAL、回 not_found（控制器回 404），
	 * 未付款只記 warning、回已處理。
	 *
	 * @param array<string,mixed> $decoded
	 * @return array<string,mixed>|null null＝查單本身失敗
	 */
	private static function settle_notify( array $decoded ): ?array {
		$merchant_order_no = YSNewebpayClient::extract_result_value( $decoded, 'MerchantOrderNo' );
		$lookup            = self::lookup_order_by_merchant_order_no( $merchant_order_no );
		if ( self::LOOKUP_FOUND === $lookup['status'] ) {
			return YSNewebpayWebhookHandler::handle( (int) $lookup['order']->id, $decoded, 'webhook_newebpay_notify' );
		}
		if ( self::LOOKUP_MISSING !== $lookup['status'] ) {
			YSLogger::error( 'newebpay', 'Notify order lookup failed', [
				'merchant_order_no' => $merchant_order_no,
				'error'             => (string) ( $lookup['error'] ?? $lookup['status'] ),
			] );
			return null;
		}

		// 乾淨查無：查詢確實執行而且沒有這個號碼的付款嘗試（別站、已超出歷史、多張單都帶著、號碼裡的訂單不存在）。
		return YSNewebpayWebhookHandler::handle_unmatched( $decoded, (int) ( $lookup['order_id_hint'] ?? 0 ), 'webhook_newebpay_notify' );
	}

	/**
	 * 顧客的瀏覽器回到本站。認得藍新送來的內容時落帳並導去內容指明的那張單；認不出來時，用網址上的訂單編號與訂單 key
	 * 導回顧客自己的訂單（YSNewebpayReturnLink，只導頁，不入帳、不改狀態）；都沒有才導去購物車。
	 */
	public static function handle_return( \WP_REST_Request $request ): \WP_Error {
		$params     = $request->get_params();
		$order      = null;
		$unreadable = false;
		$reason     = '';

		$signature_verified = false;
		$client             = new YSNewebpayClient();
		$configured         = $client->is_configured();
		if ( $configured && ! empty( $params['TradeInfo'] ) && ! empty( $params['TradeSha'] ) ) {
			$decoded    = $client->verify_and_decode_callback( $params, $signature_verified, $reason );
			$unreadable = ! is_array( $decoded );
			if ( is_array( $decoded ) ) {
				$merchant_order_no = YSNewebpayClient::extract_result_value( $decoded, 'MerchantOrderNo' );
				$order             = self::find_order_by_merchant_order_no( $merchant_order_no );

				if ( $order ) {
					self::settle_from_return( (int) $order->id, $decoded );
				}
			}
		}

		$rate_error = YSNewebpayInboundPolicy::report(
			$request,
			'newebpay_return',
			self::RETURN_RATE,
			$configured ? $signature_verified : null
		);
		if ( null !== $rate_error ) {
			return $rate_error;
		}
		if ( $unreadable ) {
			YSLogger::warning( 'newebpay', 'Return verification failed', self::unreadable_context( $params, $reason ) );
		}

		if ( $order ) {
			YSOrder::issue_tks_token( (int) $order->id );
		} else {
			$order = YSNewebpayReturnLink::order_from( $params );
		}

		wp_safe_redirect( $order ? YSNewebpayReturnLink::thankyou_url( $order ) : home_url( '/cart/' ) );
		exit;
	}

	/**
	 * 瀏覽器導回時順手推進訂單（Notify 才是入帳權威）。不設重放鍵：同簽章再導回照樣交給 handler，
	 * 重複入帳由 YS CART 的訂單狀態 CAS 擋下。結果與例外都只記 log，導回一定繼續。
	 *
	 * @param array<string,mixed> $decoded
	 */
	private static function settle_from_return( int $order_id, array $decoded ): void {
		try {
			$result = YSNewebpayWebhookHandler::handle( $order_id, $decoded, 'webhook_newebpay_return' );
			if ( true !== ( $result['ack'] ?? null ) ) {
				YSLogger::warning( 'newebpay', 'Return settlement did not complete; Notify remains the source of truth.', [
					'order_id' => $order_id,
					'action'   => (string) ( $result['action'] ?? '' ),
				] );
			}
		} catch ( \Throwable $error ) {
			try {
				YSLogger::error( 'newebpay', 'Return settlement raised an exception', [ 'order_id' => $order_id, 'error_class' => get_class( $error ) ] );
			} catch ( \Throwable $ignored ) {
				// 紀錄本身失敗也只能放掉，導回一定要繼續。
			}
		}
	}

	/**
	 * 依商店訂單編號找單（導回與相容用）。只有 LOOKUP_FOUND 回訂單；查無與查單出錯都回 null，要分清楚時用 lookup_order_by_merchant_order_no()。
	 */
	public static function find_order_by_merchant_order_no( string $merchant_order_no ): ?object {
		$lookup = self::lookup_order_by_merchant_order_no( $merchant_order_no );

		return self::LOOKUP_FOUND === $lookup['status'] ? $lookup['order'] : null;
	}

	/**
	 * 新格式只用核心索引查找，命中後核對實際付款嘗試。沒有索引或查無舊號時，
	 * 僅用 YS{ID}T{秒} 的訂單 ID 讀取舊單；查單錯誤不能當成查無。
	 *
	 * @return array{status:string,order?:object,order_id_hint?:int,error?:string}
	 */
	public static function lookup_order_by_merchant_order_no( string $merchant_order_no ): array {
		$merchant_order_no = trim( $merchant_order_no );
		if ( '' === $merchant_order_no ) {
			return [ 'status' => self::LOOKUP_MISSING, 'order_id_hint' => 0 ];
		}

		$indexed_core = is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] );
		if ( $indexed_core ) {
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]{1,30}$/D', $merchant_order_no ) ) {
				return [ 'status' => self::LOOKUP_MISSING, 'order_id_hint' => 0 ];
			}
			$indexed = YSPaymentMerchantTradeNo::find_issued_order( 'newebpay', $merchant_order_no );
			if ( 'found' === $indexed['state'] && is_object( $indexed['order'] ) ) {
				$order = $indexed['order'];
				return YSNewebpayPaymentAttempt::UNKNOWN !== self::attempt_of( $order, $merchant_order_no )
					? [ 'status' => self::LOOKUP_FOUND, 'order' => $order ]
					: [ 'status' => self::LOOKUP_MISSING, 'order_id_hint' => (int) ( $order->id ?? 0 ) ];
			}
			if ( 'missing' !== $indexed['state'] ) {
				return [ 'status' => self::LOOKUP_ERROR, 'error' => $indexed['error'] ?? 'reference_index_unavailable' ];
			}
		}

		if ( 1 !== preg_match( '/^YS(\d+)T\d+$/D', $merchant_order_no, $matches ) ) {
			return [ 'status' => self::LOOKUP_MISSING, 'order_id_hint' => 0 ];
		}
		$order_id = (int) $matches[1];
		$found    = self::find_order_checked( $order_id );
		if ( self::LOOKUP_FOUND !== $found['status'] ) {
			return $found + [ 'order_id_hint' => $order_id ];
		}
		$order = $found['order'];
		$raw = $order->payment_detail ?? null;
		$detail = is_array( $raw ) ? $raw : json_decode( (string) ( $raw ?? '' ), true );
		if ( $indexed_core && is_array( $detail ) && YSPaymentMerchantTradeNo::issued( $detail, 'newebpay', $merchant_order_no ) ) {
			return [ 'status' => self::LOOKUP_ERROR, 'error' => 'reference_not_indexed' ];
		}
		return $order_id === (int) ( $order->id ?? 0 ) && YSNewebpayPaymentAttempt::UNKNOWN !== self::attempt_of( $order, $merchant_order_no )
			? $found
			: [ 'status' => self::LOOKUP_MISSING, 'order_id_hint' => $order_id ];
	}

	/**
	 * 依訂單 ID 讀單，分清楚找到、查無與讀錯。Core 有 YSOrder::find_checked() 就交給它；
	 * 沒有時照它的寫法：連線未就緒直接判讀錯、查詢前清 last_error、查詢後立刻直接讀 last_error（中間不呼叫 logger）、例外也算讀錯。
	 *
	 * @return array{status:string,order?:object,error?:string}
	 */
	private static function find_order_checked( int $order_id ): array {
		if ( is_callable( [ YSOrder::class, 'find_checked' ] ) ) {
			try {
				$checked = YSOrder::find_checked( $order_id );
			} catch ( \Throwable $error ) {
				unset( $error );
				return [ 'status' => self::LOOKUP_ERROR, 'error' => 'lookup_exception' ];
			}
			$status = is_array( $checked ) ? ( $checked['status'] ?? null ) : null;
			if ( self::LOOKUP_FOUND === $status && is_object( $checked['order'] ?? null ) ) {
				return [ 'status' => self::LOOKUP_FOUND, 'order' => $checked['order'] ];
			}
			if ( self::LOOKUP_MISSING === $status ) {
				return [ 'status' => self::LOOKUP_MISSING ];
			}
			// error 與任何非預期的形狀（包括保留值 building）都當讀錯：不能當成查無而回非 500。
			return [ 'status' => self::LOOKUP_ERROR, 'error' => is_array( $checked ) && is_string( $checked['error'] ?? null ) ? $checked['error'] : 'unexpected_lookup_result' ];
		}

		global $wpdb;
		if ( ! is_object( $wpdb ) || false === $wpdb->ready ) {
			return [ 'status' => self::LOOKUP_ERROR, 'error' => 'connection_unavailable' ];
		}
		if ( is_callable( [ YSOrder::class, 'forget' ] ) ) {
			YSOrder::forget( $order_id );
		}
		$wpdb->last_error = '';
		try {
			$order = YSOrder::find( $order_id );
		} catch ( \Throwable $error ) {
			unset( $error );
			return [ 'status' => self::LOOKUP_ERROR, 'error' => 'lookup_exception' ];
		}
		if ( '' !== (string) $wpdb->last_error ) {
			// Core 3.0.2／3.0.3 的 find() 在資料庫錯誤時也回 null；這一句留下錯誤就是讀錯，不是查無。
			return [ 'status' => self::LOOKUP_ERROR, 'error' => 'lookup_sql_error' ];
		}

		return is_object( $order ) ? [ 'status' => self::LOOKUP_FOUND, 'order' => $order ] : [ 'status' => self::LOOKUP_MISSING ];
	}

	/** 號碼屬於這張單的目前、舊或不認得的付款嘗試。 */
	private static function attempt_of( object $order, string $merchant_order_no ): string {
		$detail = json_decode( (string) ( $order->payment_detail ?? '{}' ), true );

		return YSNewebpayPaymentAttempt::classify( (int) ( $order->id ?? 0 ), $order, is_array( $detail ) ? $detail : [], $merchant_order_no );
	}

	/**
	 * 驗不過或看不懂的回傳寫進日誌的內容：原因與密文長度。不寫送來的內容與金鑰。
	 *
	 * @param array<string,mixed> $params
	 * @return array{reason:string,trade_info_length:int}
	 */
	private static function unreadable_context( array $params, ?string $reason ): array {
		$trade_info = $params['TradeInfo'] ?? '';

		return [
			'reason'            => (string) $reason,
			'trade_info_length' => is_string( $trade_info ) ? strlen( $trade_info ) : 0,
		];
	}

	private static function json_error( string $message, int $status ): \WP_REST_Response {
		return new \WP_REST_Response(
			[
				'Status'  => 'FAILED',
				'Message' => $message,
			],
			$status
		);
	}
}
