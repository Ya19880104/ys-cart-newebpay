<?php

namespace YangSheep\YSCartNewebpay\Api;

use YangSheep\Ecommerce\Handlers\YSShippingHandler;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Security\YSInboundPermission;
use YangSheep\Ecommerce\Security\YSRateLimiter;
use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority;
use YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\YSCartNewebpay\Logistics\Newebpay\YSNewebpayLogisticsClient;
use YangSheep\YSCartNewebpay\Services\Shipping\Adapters\YSNewebpayAdapter;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipmentOrderNumber;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayShipmentOrderNumber::class, false ) ) {
	require_once dirname( __DIR__ ) . '/Shipping/Newebpay/YSNewebpayShipmentOrderNumber.php';
}

/**
 * 藍新物流貨態通知。
 *
 * 身分：通知只套到能證明身分的那一張藍新物流單。
 * - 新號：物流單的 merchant_trade_no（＝實送商店訂單編號）相等；通知帶藍新交易編號時也要等於物流單的 provider_trade_no。
 * - 舊外掛號 `YSL{訂單ID}T{秒}`：只認那張訂單上 provider_trade_no 等於舊號或等於通知藍新交易編號的物流單。
 * - 取貨不付款的單取消後重新建立，送的是同一個編號：先認沒有取消的那一張；帶的物流單號是先前取消那張的就不套用。
 * 對不到、沒取消的撞到兩張、身分不符都不寫；不用號碼裡的訂單 ID、付款欄或追蹤碼退回去推進訂單。
 *
 * 不設時間鎖：同一份通知可能是藍新的合法重送，驗章通過後一律照內容處理。冪等靠兩件事：
 * - 物流單列 status_detail 裡的已處理標記（processed_events），只在這份通知處理成功、而且寫進物流單列之後才有。
 *   兩段式發布要先取得 hook 確實發出的結果，或已發布的同事件讀回證據，才寫處理標記。未能確認時回 500 讓藍新重送。
 * - 核心物流管線的狀態判斷（同一個狀態不再推進；轉換不合法就拒絕；同一個通知的轉換已落盤就不再套用）。
 *
 * 終態守門：在訂單序列化鎖內確認物流單是目前有效的那一張（核心 newest_active_label_id 不含已取消，
 * 包括舊式本機取消旗標），訂單不是 label_cancelled，權威是 current；不是就交核心記拒絕紀錄、不寫物流單。
 * 物流單的寫入另以 `is_cancelled = 0 AND status <> 'cancelled'` 為條件，取消後不會被覆寫。
 *
 * 回應規則是本外掛自訂的（通知不設時間鎖，去重靠核心物流管線的狀態判斷與物流單上的處理標記），
 * 不是藍新物流的規格（本機與參考外掛都找不到藍新物流通知的回應與重送規則）：
 * - 成功、已處理過（含核心回 already_applied）、永久結果（對不到物流單、撞號、身分不符、物流單的訂單不存在、
 *   對照不到狀態碼、管線拒絕轉換，以及已記錄的取消或舊物流單通知）回 200；
 * - 查詢失敗（找物流單、讀訂單、讀物流權威）、取不到訂單序列化、序列化內物流單身分變了、寫入未落盤、
 *   處理中丟例外（含發 hook 時）、管線回傳格式不符回 500，期待藍新重送。
 * YS CART 低於 3.0.2（缺物流權威介面）時不處理，回 200 並記 error log（README「相容性」）。
 */
final class YSNewebpayShippingNotifyController {
	public const REST_NAMESPACE = 'ys-ecommerce/v1';
	private const MAX_BODY_BYTES = 65536;
	private const INBOUND_RATE = [ 300, 60 ];
	private const LOG_CHANNEL = 'newebpay_shipping';
	private const PIPELINE_REASON = 'webhook_newebpay';
	/** 物流單列 status_detail 裡最多記幾個已處理的通知。 */
	private const MAX_PROCESSED_EVENTS = 20;

	public static function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/newebpay/shipping-notify',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle_notify' ],
				'permission_callback' => [ __CLASS__, 'notify_permission' ],
			]
		);
	}

	public static function notify_permission( \WP_REST_Request $request ) {
		if ( ! class_exists( YSInboundPermission::class ) ) {
			return true;
		}

		$callback = YSInboundPermission::build( 'newebpay_shipping_notify', YSNewebpayInboundPolicy::permission_options( [
			'body_max_bytes' => self::MAX_BODY_BYTES,
			'rate_limit'     => self::INBOUND_RATE,
			'allowed_types'  => [ 'application/x-www-form-urlencoded' ],
		] ) );
		return $callback( $request );
	}

	public static function handle_notify( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$body = (string) $request->get_body();
		if ( strlen( $body ) > self::MAX_BODY_BYTES ) {
			return new \WP_REST_Response( 'Body too large.', 413 );
		}

		$client             = new YSNewebpayLogisticsClient();
		$signature_verified = false;
		$verification_valid = false;
		$data = $client->verify_and_decode_callback( $request->get_params(), $signature_verified, $verification_valid );
		$rate_error = YSNewebpayInboundPolicy::report(
			$request, 'newebpay_shipping_notify', self::INBOUND_RATE, $signature_verified ? true : $verification_valid
		);
		if ( null !== $rate_error ) {
			return $rate_error;
		}
		if ( null === $data ) {
			// 最舊版沒有 Core permission，保留原桶與 429 回應，但只在未通過驗章時檢查。
			if ( ! $signature_verified && ! class_exists( YSInboundPermission::class ) && class_exists( YSRateLimiter::class )
				&& ! YSRateLimiter::check( 'newebpay_shipping_notify', self::INBOUND_RATE[0], self::INBOUND_RATE[1] ) ) {
				return new \WP_REST_Response( 'Too many requests.', 429 );
			}
			YSLogger::warning( self::LOG_CHANNEL, 'Shipping notify verification failed.' );
			return new \WP_REST_Response( 'Invalid callback.', 400 );
		}

		// 不設任何以簽章或時間為條件的鍵：回應只看這一份通知自己的處理結果。
		try {
			$outcome = self::process_shipping_update( $data );
		} catch ( \Throwable $error ) {
			self::log( 'error', 'Shipping notify processing raised an exception; asking NewebPay to resend.', [ 'exception' => get_class( $error ) ] );
			return self::retry_response();
		}

		if ( ! $outcome['ack'] ) {
			return self::retry_response();
		}

		return new \WP_REST_Response( 'OK', 200 );
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array{ack:bool,hook_event:array<string,mixed>}
	 */
	private static function process_shipping_update( array $data ): array {
		$merchant_order_no = sanitize_text_field( (string) ( $data['MerchantOrderNo'] ?? '' ) );
		$trade_no          = sanitize_text_field( (string) ( $data['TradeNo'] ?? '' ) );
		if ( '' === $merchant_order_no ) {
			self::log( 'warning', 'Shipping notify without MerchantOrderNo.' );
			return self::ack();
		}

		if ( ! self::core_ready() ) {
			self::log( 'error', '物流通知需要 YS CART 3.0.2 以上的物流權威介面，未處理', [
				'merchant_order_no' => $merchant_order_no,
				'trade_no'          => $trade_no,
			] );
			return self::ack();
		}

		$status   = sanitize_text_field( (string) ( $data['RetId'] ?? '' ) );
		$detail   = self::status_detail( $data );
		$event_id = self::event_id( $merchant_order_no, $detail );

		$match = self::find_label( $merchant_order_no, $trade_no, $detail['lgs_no'] );
		if ( 'error' === $match['state'] ) {
			self::log_unmatched( $match['state'], $merchant_order_no, $trade_no, $status );
			return self::retry();
		}
		if ( 'found' !== $match['state'] ) {
			self::log_unmatched( $match['state'], $merchant_order_no, $trade_no, $status );
			return self::ack();
		}
		$label = $match['label'];

		// 這份通知先前已處理完：不再推進、不寫入、不發 hook。
		if ( self::has_processed( $label, $event_id ) ) {
			return self::ack();
		}

		$order = YSOrder::find( (int) $label->order_id );
		if ( ! $order ) {
			// 核心 YSOrder::find() 在資料庫錯誤時也回 null（連 null 也進請求快取）。暫時讀不到不等於找不到單：回可重送。
			if ( self::db_error() ) {
				self::log( 'error', 'Shipping notify order lookup failed.', [ 'merchant_order_no' => $merchant_order_no ] );
				return self::retry();
			}
			self::log( 'warning', 'Shipping notify order not found.', [ 'merchant_order_no' => $merchant_order_no ] );
			return self::ack();
		}

		$order_id = (int) $order->id;
		$label_id = (int) $label->id;
		$outcome  = self::with_order_serialization( $order_id, static function () use ( $merchant_order_no, $trade_no, $order_id, $label_id, $status, $detail, $event_id ): array {
			// 拿到序列化之後重讀重核：同一張物流單、同一張訂單。
			$lookup = self::find_label( $merchant_order_no, $trade_no, $detail['lgs_no'] );
			if ( 'error' === $lookup['state'] ) {
				return self::retry();
			}
			$fresh = $lookup['label'];
			if ( 'found' !== $lookup['state'] || $label_id !== (int) $fresh->id || $order_id !== (int) $fresh->order_id ) {
				self::log( 'error', '物流通知在訂單序列化內無法確認同一張標籤，未套用（回 500 讓藍新重送）', [
					'order_id'          => $order_id,
					'label_id'          => $label_id,
					'merchant_order_no' => $merchant_order_no,
					'state'             => $lookup['state'],
				] );
				return self::retry();
			}
			if ( self::has_processed( $fresh, $event_id ) ) {
				return self::ack();
			}

			// 鎖可能排在其他通知或取消之後。不要用進鎖前的訂單快取判斷。
			YSOrder::forget( $order_id );
			$authority = self::label_projection_authority( $order_id, $label_id );
			if ( ! in_array( $authority, [ 'current', 'stale' ], true ) ) {
				self::log( 'error', '物流通知對到標籤，但目前讀不到物流權威，未套用（回 500 讓藍新重送）', [
					'order_id'          => $order_id,
					'label_id'          => $label_id,
					'merchant_order_no' => $merchant_order_no,
				] );
				return self::retry();
			}

			return self::apply_shipping_update( $order_id, $fresh, $status, $detail, $event_id, $authority, $merchant_order_no, $trade_no );
		} );
		if ( isset( $outcome['after_hook'] ) ) {
			if ( ! self::publish_hook( $outcome['hook_event'] ) ) {
				return self::retry();
			}
			return $outcome['after_hook']();
		}
		return $outcome;
	}

	/**
	 * 只在訂單序列化鎖內呼叫。
	 *
	 * @param array<string,string> $detail
	 * @return array{ack:bool,hook_event:array<string,mixed>,after_hook?:callable}
	 */
	private static function apply_shipping_update( int $order_id, object $label, string $status, array $detail, string $event_id, string $authority, string $merchant_order_no, string $trade_no ): array {
		$label_id = (int) $label->id;
		$pipeline = self::advance_pipeline( $order_id, $status, $event_id, $label_id );
		if ( 'retry' === $pipeline['result'] ) {
			return self::retry();
		}
		if ( 'blocked' === $pipeline['result'] ) {
			// 核心已記錄終態拒絕。這不是一般轉換拒絕，不得寫物流欄位或發 hook。
			return self::ack();
		}
		$hook_event = $pipeline['hook_event'];
		if ( 'stale' === $authority ) {
			if ( [] !== $hook_event ) {
				// 歷程裡先前已落盤的事件仍要補發。退出鎖後只補 hook，不更新舊物流單。
				return self::ack( $hook_event ) + [ 'after_hook' => static fn(): array => self::ack() ];
			}
			return 'applied' === $pipeline['result']
				? self::ack()
				: self::record_blocked_notification( $order_id, $label_id, $status, $event_id );
		}
		if ( 'rejected' === $pipeline['result'] ) {
			self::log( 'warning', 'Shipping notify transition rejected by the shipping pipeline.', [
				'order_id' => $order_id,
				'ret_id'   => $status,
				'from'     => $pipeline['from'],
				'to'       => $pipeline['to'],
			] );
			// 管線拒絕是永久結果：訂單不推進、不記處理標記（再送來仍問管線）。這份比物流單上已記的新，
			// 就照樣把原始狀態記進物流單，讓後台看得到藍新最新的貨態；舊的或已經記過的就不寫。
			if ( self::is_older_event( $label, $detail['event_time'] ) || self::label_shows( $label, $detail ) ) {
				return self::ack();
			}
			return 'retry' === self::write_label( $label, $status, $detail, $event_id, false, false ) ? self::retry() : self::ack();
		}
		if ( 'unmapped' === $pipeline['result'] ) {
			self::log( 'warning', 'Shipping notify status could not be mapped to the shipping pipeline.', [
				'order_id' => $order_id,
				'ret_id'   => $status,
			] );
		}

		$stale = self::is_older_event( $label, $detail['event_time'] );
		// 晚到的舊通知：物流單列不倒退；這份通知也沒有要補發的 hook，就什麼都不寫。
		if ( $stale && [] === $hook_event ) {
			return self::ack();
		}

		if ( [] !== $hook_event ) {
			// 在鎖外發 hook，確證後重新取鎖，用同一張有效物流單的前像寫處理標記。
			return self::ack( $hook_event ) + [
				'after_hook' => static fn(): array => self::finish_after_hook( $order_id, $label_id, $merchant_order_no, $trade_no, $status, $detail, $event_id ),
			];
		}

		$written = self::write_label( $label, $status, $detail, $event_id, $stale );
		if ( 'retry' === $written ) {
			return self::retry();
		}
		if ( 'already' === $written ) {
			// 同時到的另一份已經處理完這份通知（hook 由它負責）。
			return self::ack();
		}

		return self::ack( $hook_event );
	}

	private static function with_order_serialization( int $order_id, callable $work ): array {
		$locked = YSShippingDispatchAuthority::with_order_serialization( $order_id, $work );
		if ( true !== ( $locked['guard'] ?? false )
			|| ! in_array( $locked['serialization_release'] ?? '', [ 'released', 'session_closed', 'reentrant' ], true )
			|| ! is_array( $locked['result'] ?? null ) ) {
			self::log( 'error', '物流通知取不到訂單序列化或結果不完整，未套用（回 500 讓藍新重送）', [ 'order_id' => $order_id ] );
			return self::retry();
		}
		return $locked['result'];
	}

	/** @param array<string,string> $detail */
	private static function finish_after_hook( int $order_id, int $label_id, string $merchant_order_no, string $trade_no, string $status, array $detail, string $event_id ): array {
		return self::with_order_serialization( $order_id, static function () use ( $order_id, $label_id, $merchant_order_no, $trade_no, $status, $detail, $event_id ): array {
			$lookup = self::find_label( $merchant_order_no, $trade_no, $detail['lgs_no'] );
			if ( 'error' === $lookup['state'] ) {
				return self::retry();
			}
			$label = $lookup['label'];
			if ( 'found' !== $lookup['state'] || $label_id !== (int) $label->id || $order_id !== (int) $label->order_id || self::has_processed( $label, $event_id ) ) {
				return self::ack();
			}
			YSOrder::forget( $order_id );
			$authority = self::label_projection_authority( $order_id, $label_id );
			if ( 'stale' === $authority ) {
				return self::ack();
			}
			if ( 'current' !== $authority ) {
				return self::retry();
			}
			$written = self::write_label( $label, $status, $detail, $event_id, self::is_older_event( $label, $detail['event_time'] ) );
			return 'retry' === $written ? self::retry() : self::ack();
		} );
	}

	/**
	 * 物流單能不能投影到訂單：必須是目前有效的那一張（核心 newest_active_label_id 不含已取消的列，
	 * 包括舊式本機取消旗標），訂單不是 label_cancelled，而且核心權威是 current。
	 *
	 * @return string current｜stale｜error
	 */
	private static function label_projection_authority( int $order_id, int $label_id ): string {
		$current = YSShippingDispatchAuthority::newest_active_label_id( $order_id );
		if ( null === $current ) {
			return 'error';
		}
		if ( $label_id !== $current ) {
			return 'stale';
		}
		$order = YSOrder::find( $order_id );
		if ( ! $order ) {
			return 'error';
		}
		if ( 'label_cancelled' === ( $order->shipping_status ?? '' ) ) {
			return 'stale';
		}
		return YSShippingDispatchAuthority::label_callback_authority( $order_id, $label_id );
	}

	private static function record_blocked_notification( int $order_id, int $label_id, string $status, string $event_id ): array {
		$current_label_id = YSShippingDispatchAuthority::newest_active_label_id( $order_id );
		$order            = YSOrder::find( $order_id );
		if ( null === $current_label_id || ! $order ) {
			return self::retry();
		}
		$raw_status = (string) ( $order->shipping_status ?? '' );
		$blocked    = 'label_cancelled' === $raw_status ? 'label_cancelled' : 'stale_label';
		$target     = ( new YSNewebpayAdapter() )->map_to_pipeline_state( $status ) ?? 'unmapped';
		$extra      = self::callback_identity( $label_id, $status, $event_id ) + [ 'current_label_id' => $current_label_id ];
		$result     = YSShippingPipelineService::record_blocked_callback(
			$order_id, $target, $extra, $blocked, $raw_status
		);
		return $blocked === ( $result['blocked'] ?? null ) && false !== ( $result['persisted'] ?? null )
			? self::ack()
			: self::retry();
	}

	/** @return array{event_id:string,provider:string,provider_code:string,label_id:int} */
	private static function callback_identity( int $label_id, string $status, string $event_id ): array {
		return [ 'event_id' => $event_id, 'provider' => 'newebpay', 'provider_code' => $status, 'label_id' => $label_id ];
	}

	/**
	 * @return array{result:string,hook_event:array<string,mixed>,from:string,to:string}
	 */
	private static function advance_pipeline( int $order_id, string $status, string $event_id, int $label_id ): array {
		// 有物流單列可記處理完成：核心有 publish_advance_hook() 時改兩段式，hook 由外掛在落盤之後交給核心發。
		$two_stage = method_exists( YSShippingPipelineService::class, 'publish_advance_hook' );
		$result    = YSShippingPipelineService::advance_from_carrier_status(
			$order_id,
			$status,
			self::PIPELINE_REASON,
			self::callback_identity( $label_id, $status, $event_id ),
			! $two_stage
		);

		if ( ! is_array( $result ) || ! is_bool( $result['success'] ?? null ) ) {
			self::log( 'error', 'Shipping pipeline returned an unexpected result.', [ 'order_id' => $order_id ] );
			return self::pipeline_result( 'retry' );
		}

		if ( true === $result['success'] ) {
			$hook_event = $two_stage && is_array( $result['hook_event'] ?? null ) ? $result['hook_event'] : [];
			return self::pipeline_result( 'ok', $hook_event );
		}

		$from = is_string( $result['from'] ?? null ) ? $result['from'] : '';
		$to   = is_string( $result['to'] ?? null ) ? $result['to'] : '';

		// 未落盤是暫時失敗；核心讀不到訂單（from 為空）時，這張單剛剛才找到，多半也是暫時讀取失敗。
		if ( false === ( $result['persisted'] ?? null ) || '' === $from ) {
			self::log( 'error', 'Shipping pipeline did not persist the transition.', [ 'order_id' => $order_id, 'ret_id' => $status ] );
			return self::pipeline_result( 'retry' );
		}

		// 核心 3.0.2：這份通知的轉換先前已落盤，訂單已被別的通知推到別的狀態（already_applied）。不是拒絕：
		// 兩段式時核心交回那次的事件，照契約交給 publish_advance_hook()（還沒標 published 才會真的發）；
		// 同步模式核心已當場處理。之後照成功的路徑記處理標記。
		if ( true === ( $result['already_applied'] ?? null ) ) {
			$hook_event = $two_stage && is_array( $result['hook_event'] ?? null ) ? $result['hook_event'] : [];
			return self::pipeline_result( 'applied', $hook_event, $from, $to );
		}

		if ( in_array( $result['blocked'] ?? null, [ 'label_cancelled', 'stale_label' ], true ) ) {
			return '' !== $to ? self::pipeline_result( 'blocked', [], $from, $to ) : self::pipeline_result( 'retry' );
		}

		if ( '' === $to ) {
			return self::pipeline_result( 'unmapped', [], $from, $to );
		}

		return self::pipeline_result( 'rejected', [], $from, $to );
	}

	/**
	 * @param array<string,mixed> $hook_event
	 * @return array{result:string,hook_event:array<string,mixed>,from:string,to:string}
	 */
	private static function pipeline_result( string $result, array $hook_event = [], string $from = '', string $to = '' ): array {
		return [ 'result' => $result, 'hook_event' => $hook_event, 'from' => $from, 'to' => $to ];
	}

	/**
	 * 物流通知用到的 YS CART 介面都在才回 true（YS CART 3.0.2 起齊備）。這裡列的是本控制器實際呼叫的每一個
	 * YS CART 物流與訂單方法；publish_advance_hook() 不在清單，呼叫前由 advance_pipeline() 的兩段式判斷另外守住。
	 * 前七項與 YSNewebpayShippingRequester::core_ready() 相同。缺任何一項就不處理通知（回 200 並記 error），
	 * 不呼叫到不存在的方法。
	 */
	private static function core_ready(): bool {
		return class_exists( YSShippingHandler::class )
			&& method_exists( YSShippingHandler::class, 'table' )
			&& class_exists( YSShippingDispatchAuthority::class )
			&& method_exists( YSShippingDispatchAuthority::class, 'with_order_serialization' )
			&& method_exists( YSShippingDispatchAuthority::class, 'label_callback_authority' )
			&& class_exists( YSShippingPipelineService::class )
			&& method_exists( YSShippingPipelineService::class, 'advance_from_carrier_status' )
			&& method_exists( YSShippingDispatchAuthority::class, 'newest_active_label_id' )
			&& method_exists( YSShippingPipelineService::class, 'record_blocked_callback' )
			&& class_exists( YSOrder::class )
			&& method_exists( YSOrder::class, 'find' )
			&& method_exists( YSOrder::class, 'update' )
			&& is_callable( [ YSOrder::class, 'forget' ] );
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,string>
	 */
	private static function status_detail( array $data ): array {
		return [
			'ret_id'     => sanitize_text_field( (string) ( $data['RetId'] ?? '' ) ),
			'ret_string' => sanitize_text_field( (string) ( $data['RetString'] ?? '' ) ),
			'event_time' => sanitize_text_field( (string) ( $data['EventTime'] ?? '' ) ),
			'lgs_no'     => YSNewebpayShipmentOrderNumber::issued( $data['LgsNo'] ?? '' ),
			'trade_type' => sanitize_text_field( (string) ( $data['TradeType'] ?? '' ) ),
			'lgs_type'   => sanitize_text_field( (string) ( $data['LgsType'] ?? '' ) ),
			'ship_type'  => sanitize_text_field( (string) ( $data['ShipType'] ?? '' ) ),
		];
	}

	/**
	 * 同一份貨態通知（不論重送幾次）算出同一個 id：商店物流單號、狀態碼、事件時間、物流單號。
	 *
	 * @param array<string,string> $detail
	 */
	private static function event_id( string $merchant_order_no, array $detail ): string {
		return hash(
			'sha256',
			'newebpay-shipping-event-v1|' . $merchant_order_no . '|' . $detail['ret_id'] . '|' . $detail['event_time'] . '|' . $detail['lgs_no']
		);
	}

	/**
	 * 取貨不付款的單重新建立時送同一個編號，所以同一個編號可以有好幾張：先認沒有取消的那一張。
	 *
	 * @return array{state:string,label:?object}
	 *         state：found｜none｜collision（沒取消的有兩張以上）｜mismatch｜error
	 */
	private static function find_label( string $merchant_order_no, string $trade_no, string $lgs_no ): array {
		global $wpdb;
		$table  = YSShippingHandler::table();
		$legacy = false;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE merchant_trade_no = %s AND provider = %s ORDER BY id DESC LIMIT 20", $merchant_order_no, 'newebpay' ) );
		if ( '' !== (string) ( $wpdb->last_error ?? '' ) || ! is_array( $rows ) ) {
			return [ 'state' => 'error', 'label' => null ];
		}

		if ( [] === $rows && 1 === preg_match( '/^YSL(\d+)T\d+$/D', $merchant_order_no, $matches ) ) {
			// 1.0.13 以前外掛自編的號：只認那張訂單上由藍新回執（provider_trade_no）證實的標籤。
			$legacy = true;
			$args   = [ (int) $matches[1], 'newebpay', $merchant_order_no ];
			$extra  = '';
			if ( '' !== $trade_no ) {
				$extra  = ' OR provider_trade_no = %s';
				$args[] = $trade_no;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d AND provider = %s AND ( provider_trade_no = %s{$extra} ) ORDER BY id DESC LIMIT 2", ...$args ) );
			if ( '' !== (string) ( $wpdb->last_error ?? '' ) || ! is_array( $rows ) ) {
				return [ 'state' => 'error', 'label' => null ];
			}
		}

		$rows    = array_values( array_filter( $rows, 'is_object' ) );
		$current = array_values( array_filter( $rows, static fn ( object $row ): bool => empty( $row->is_cancelled ) && 'cancelled' !== ( $row->status ?? '' ) ) );
		if ( count( $current ) > 1 ) {
			return [ 'state' => 'collision', 'label' => null ];
		}
		if ( [] === $rows ) {
			return [ 'state' => 'none', 'label' => null ];
		}

		// 全部都取消了：用最後一張，後面照「物流單已取消」處理。
		$label = $current[0] ?? $rows[0];
		// 通知沒有藍新交易編號時只能看物流單號：是先前取消的那張的、不是這一張的，就不套用。
		// 這一張還沒有物流單號、或在藍新重新取過號的照收。
		$number = static fn ( object $row ): string => YSNewebpayShipmentOrderNumber::issued( $row->tracking_number ?? '' );
		if ( '' !== $lgs_no && ! in_array( $number( $label ), [ '', $lgs_no ], true ) && in_array( $lgs_no, array_map( $number, $rows ), true ) ) {
			return [ 'state' => 'mismatch', 'label' => null ];
		}
		if ( ! str_starts_with( (string) ( $label->shipping_method ?? '' ), 'ys_ec_newebpay_ship_' )
			|| ( ! $legacy && '' !== $trade_no && ! hash_equals( (string) ( $label->provider_trade_no ?? '' ), $trade_no ) ) ) {
			return [ 'state' => 'mismatch', 'label' => null ];
		}

		return [ 'state' => 'found', 'label' => $label ];
	}

	private static function log_unmatched( string $state, string $merchant_order_no, string $trade_no, string $status ): void {
		$context = [
			'merchant_order_no' => $merchant_order_no,
			'trade_no'          => $trade_no,
			'status'            => $status,
		];
		if ( 'collision' === $state ) {
			self::log( 'error', '物流通知的商店訂單編號撞號（對到兩張以上沒有取消的標籤），未套用', $context );
			return;
		}
		if ( 'mismatch' === $state ) {
			self::log( 'error', '物流通知的號碼與標籤綁定不符（物流方式、藍新交易編號或物流單號不同），未套用', $context );
			return;
		}
		if ( 'error' === $state ) {
			self::log( 'error', '物流通知查標籤失敗，未套用（回 500 讓藍新重送）', $context );
			return;
		}
		self::log( 'warning', 'Shipping notify label not found.', $context );
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function label_detail( object $label ): array {
		$detail = json_decode( (string) ( $label->status_detail ?? '' ), true );
		return is_array( $detail ) ? $detail : [];
	}

	private static function has_processed( object $label, string $event_id ): bool {
		$events = self::label_detail( $label )['processed_events'] ?? [];
		return is_array( $events ) && in_array( $event_id, $events, true );
	}

	/**
	 * 這份通知的事件時間比物流單列上已記的早：晚到的舊通知。任一邊沒有或看不懂時間就不判為舊。
	 */
	private static function is_older_event( object $label, string $event_time ): bool {
		$stored = self::label_detail( $label )['event_time'] ?? '';
		if ( ! is_string( $stored ) || '' === $stored || '' === $event_time ) {
			return false;
		}

		$incoming_ts = strtotime( $event_time );
		$stored_ts   = strtotime( $stored );
		if ( false === $incoming_ts || false === $stored_ts ) {
			return false;
		}

		return $incoming_ts < $stored_ts;
	}

	/**
	 * 物流單上記的原始狀態就是這份通知的內容（不看處理標記）。
	 *
	 * @param array<string,string> $detail
	 */
	private static function label_shows( object $label, array $detail ): bool {
		$stored = self::label_detail( $label );
		unset( $stored['processed_events'] );
		ksort( $stored );
		ksort( $detail );
		return $stored === $detail;
	}

	/**
	 * 有條件地寫物流單列：只在 status_detail 仍是讀到的那份、而且物流單沒有取消（含舊式本機取消旗標）時才寫
	 * （另一份同時寫過就不覆蓋）。晚到的舊通知只補已處理標記，不改狀態、狀態碼、物流單號與狀態時間。
	 * $mark 為 false（管線拒絕的通知）時只記原始狀態，不加已處理標記。帶物流單號的，先把訂單上的一起改（renumber_order()）。
	 *
	 * @param array<string,string> $detail
	 * @return string written｜already（另一份已處理完這份通知，或已記下同樣的原始狀態）｜retry
	 */
	private static function write_label( object $label, string $status, array $detail, string $event_id, bool $stale, bool $mark = true ): string {
		global $wpdb;
		$label_table = YSShippingHandler::table();
		$previous    = self::label_detail( $label );

		$events = array_values( array_filter( (array) ( $previous['processed_events'] ?? [] ), 'is_string' ) );
		if ( $mark ) {
			$events[] = $event_id;
			$events   = array_slice( $events, -self::MAX_PROCESSED_EVENTS );
		}

		$next                     = $stale ? $previous : $detail;
		$next['processed_events'] = $events;

		$set = [
			'status_detail' => wp_json_encode( $next, JSON_UNESCAPED_UNICODE ),
			'updated_at'    => current_time( 'mysql' ),
		];
		if ( ! $stale ) {
			if ( '' !== $detail['lgs_no'] ) {
				if ( ! self::renumber_order( $label, $detail['lgs_no'] ) ) {
					return 'retry';
				}
				$set['tracking_number'] = $detail['lgs_no'];
			}
			if ( '' !== $status ) {
				$set['status'] = $status;
			}
			$set['status_code']       = $status;
			$set['status_updated_at'] = current_time( 'mysql' );
		}

		$assignments = [];
		$values      = [];
		foreach ( $set as $column => $value ) {
			$assignments[] = "{$column} = %s";
			$values[]      = (string) $value;
		}
		$values[] = (int) $label->id;

		// 前像比對照付款通知（YSNewebpayWebhookHandler）的寫法逐位元組比，不受欄位定序影響。
		$previous_raw = $label->status_detail ?? null;
		if ( null === $previous_raw ) {
			$where = 'id = %d AND status_detail IS NULL';
		} else {
			$where    = 'id = %d AND CAST(status_detail AS BINARY) = CAST(%s AS BINARY)';
			$values[] = (string) $previous_raw;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$label_table} SET " . implode( ', ', $assignments ) . " WHERE {$where} AND is_cancelled = 0 AND status <> 'cancelled'",
				...$values
			)
		);

		if ( false === $affected ) {
			self::log( 'error', 'Shipping notify label update failed.', [ 'label_id' => (int) $label->id ] );
			return 'retry';
		}
		if ( (int) $affected > 0 ) {
			return 'written';
		}

		// 0 列：讀到之後另一份通知改過這張物流單列（或它已取消）。重讀看這份通知是不是已經由它處理完（不記標記時看原始狀態是否已記下）。
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$fresh = $wpdb->get_row(
			$wpdb->prepare( "SELECT status_detail FROM {$label_table} WHERE id = %d", (int) $label->id )
		);
		if ( $fresh && ( $mark ? self::has_processed( $fresh, $event_id ) : self::label_shows( $fresh, $detail ) ) ) {
			return 'already';
		}

		self::log( 'error', 'Shipping notify label changed concurrently; asking NewebPay to resend.', [ 'label_id' => (int) $label->id ] );
		return 'retry';
	}

	/**
	 * 訂單上的物流單號跟著物流單換：顧客在訂單明細看到的是訂單上的那一個。
	 * 建立時藍新給的是列印編號，之後才換成物流單號。訂單上是別的號碼（店家自己填的）就不動。
	 * 比物流單先寫：訂單沒有寫成時這份通知還沒記成處理完，藍新重送會再補上。
	 *
	 * @return bool 不用改或已經改好；false＝沒有寫成，請藍新重送
	 */
	private static function renumber_order( object $label, string $number ): bool {
		$order_id = (int) $label->order_id;
		$order    = YSOrder::find( $order_id );
		if ( is_object( $order ) ) {
			$shown = YSNewebpayShipmentOrderNumber::issued( $order->tracking_number ?? '' );
			if ( $number === $shown || ! in_array( $shown, [ '', YSNewebpayShipmentOrderNumber::issued( $label->tracking_number ?? '' ) ], true ) ) {
				return true;
			}
			if ( YSOrder::update( $order_id, [ 'tracking_number' => $number ] ) ) {
				return true;
			}
		}

		self::log( 'error', 'Shipping notify order tracking number update failed; asking NewebPay to resend.', [ 'order_id' => $order_id, 'label_id' => (int) $label->id ] );
		return false;
	}

	/** 上一次資料庫查詢留下錯誤（wpdb 每次查詢前會清掉 last_error）。 */
	private static function db_error(): bool {
		global $wpdb;
		return '' !== (string) ( $wpdb->last_error ?? '' );
	}

	/**
	 * @param array<string,mixed> $event
	 */
	private static function publish_hook( array $event ): bool {
		// 自動通知走一般發布（不帶 manual_retry，那是後台手動補發用的）：listener 例外只是提醒，
		// Core 照樣標 published 並回 false，下面的補發預覽讀到同一事件已發布就 ACK，不要求藍新重送。
		$can_recover = method_exists( YSShippingPipelineService::class, 'recover_pending_hook' );
		if ( true === YSShippingPipelineService::publish_advance_hook( $event ) ) {
			return true;
		}

		$order_id = $event['order_id'] ?? null;
		$event_id = $event['event_id'] ?? null;
		if ( $can_recover && is_int( $order_id ) && is_string( $event_id ) ) {
			// false 也可能是別的請求已發出。只讀 Core 的預覽，不從這裡再次派發。
			$receipt = YSShippingPipelineService::recover_pending_hook( $order_id, $event_id, false );
			$row = $receipt['row'] ?? [];
			if ( 'already_published' === ( $receipt['status'] ?? null )
				&& $order_id === ( $row['order_id'] ?? null )
				&& $event_id === ( $row['event_id'] ?? null )
				&& ( $event['from'] ?? null ) === ( $row['from'] ?? null )
				&& ( $event['to'] ?? null ) === ( $row['to'] ?? null ) ) {
				return true;
			}
		}

		self::log( 'error', 'Shipping pipeline hook publish could not be confirmed; asking NewebPay to resend.', [
			'order_id' => $order_id,
		] );
		return false;
	}

	/**
	 * @param array<string,mixed> $hook_event
	 * @return array{ack:bool,hook_event:array<string,mixed>}
	 */
	private static function ack( array $hook_event = [] ): array {
		return [ 'ack' => true, 'hook_event' => $hook_event ];
	}

	/**
	 * @return array{ack:bool,hook_event:array<string,mixed>}
	 */
	private static function retry(): array {
		return [ 'ack' => false, 'hook_event' => [] ];
	}

	private static function retry_response(): \WP_REST_Response {
		return new \WP_REST_Response( 'Retry later.', 500 );
	}

	/**
	 * 寫日誌失敗不改變回應（例如永久結果仍回 200）。
	 *
	 * @param array<string,mixed> $context
	 */
	private static function log( string $level, string $message, array $context = [] ): void {
		try {
			if ( 'error' === $level ) {
				YSLogger::error( self::LOG_CHANNEL, $message, $context );
			} else {
				YSLogger::warning( self::LOG_CHANNEL, $message, $context );
			}
		} catch ( \Throwable $ignored ) {
			// 日誌本身失敗只能放掉。
		}
	}
}
