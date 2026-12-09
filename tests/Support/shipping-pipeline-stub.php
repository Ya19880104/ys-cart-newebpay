<?php
/**
 * 物流管線替身（stub 模式）。移植自 fix/ship-cancel-terminal-guard-1122（3e6cb47）的 tests/Support/shipping-pipeline-stub.php。
 *
 * 語意照核心 YSShippingPipelineService：冪等、轉換驗證、未落盤回 persisted=false、兩段式發 hook（$publish_hook=false 回 hook_event）、
 * 冪等時依 extra.event_id 找回本次通知寫過的轉換。寫入時做 CAS（訂單物流狀態仍是讀到的那個才寫），落敗後重讀：已在目標狀態走冪等，
 * 否則回 persisted=false。
 *
 * 本分支加上（X-1）：照核心 3.0.2 的 callback_guard（core-v302 YSShippingPipelineService.php:385-415）擋物流單：
 * 訂單 label_cancelled → 記 label_cancelled；帶 label_id 時，newest_active_label_id() 不是這張 → 記 stale_label；
 * 是這張再問 label_callback_authority()（error → 未落盤；current → 放行；其他 → 記 stale_label）。
 * 同一個通知的轉換已在歷程裡（同狀態）時，照核心先找回、不經守門。
 *
 * legacy 模式只載入狀態列舉與 adapter 基底，不定義管線類別。
 */

declare( strict_types = 1 );

namespace YangSheep\Ecommerce\Enums {
	class YSShippingPipelineState {
		public const ORDER_PLACED     = 'order_placed';
		public const PREPARING        = 'preparing';
		public const IN_TRANSIT       = 'in_transit';
		public const ARRIVED_AT_STORE = 'arrived_at_store';
		public const DELIVERED        = 'delivered';
		public const RETURNED         = 'returned';
		public const FAILED           = 'failed';
		private const CVS = [ self::ORDER_PLACED, self::PREPARING, self::IN_TRANSIT, self::ARRIVED_AT_STORE, self::DELIVERED ];
		public static function is_terminal( string $state ): bool { return in_array( $state, [ self::DELIVERED, self::RETURNED, self::FAILED ], true ); }
		public static function all_states(): array { return [ self::ORDER_PLACED, self::PREPARING, self::IN_TRANSIT, self::ARRIVED_AT_STORE, self::DELIVERED, self::RETURNED, self::FAILED ]; }
		public static function get_state_index( string $state, string $method_type ): int { $i = array_search( $state, self::CVS, true ); return false === $i ? -1 : (int) $i; }
	}
}

namespace YangSheep\Ecommerce\Services\Shipping {
	use YangSheep\Ecommerce\Enums\YSShippingPipelineState;

	abstract class YSCarrierAdapter {
		abstract public function get_id(): string;
		abstract public function map_to_pipeline_state( string $carrier_status ): ?string;
		abstract public function supports_webhook(): bool;
		abstract public function supports_query_api(): bool;
		public function can_transition( string $from, string $to, string $method_type ): bool {
			if ( $from === $to || YSShippingPipelineState::is_terminal( $from ) ) { return false; }
			if ( YSShippingPipelineState::is_terminal( $to ) ) { return true; }
			$a = YSShippingPipelineState::get_state_index( $from, $method_type );
			$b = YSShippingPipelineState::get_state_index( $to, $method_type );
			return $a >= 0 && $b >= 0 && $b > $a;
		}
	}

	if ( ! $GLOBALS['ship_legacy_core'] ) {
		class YSShippingPipelineService {
			public static function advance_from_carrier_status( int $order_id, string $carrier_status, string $reason = '', array $extra = [], bool $publish_hook = true ): mixed {
				++\ShipFixture::$pipeline_calls;
				\ShipFixture::$pipeline_extra = $extra;
				if ( [] !== \ShipFixture::$pipeline_results ) {
					$result = array_shift( \ShipFixture::$pipeline_results );
					if ( $result instanceof \Throwable ) { throw $result; }
					return $result;
				}
				$order = \YangSheep\Ecommerce\Models\YSOrder::find( $order_id );
				if ( ! $order ) {
					return [ 'success' => false, 'from' => '', 'to' => '', 'message' => '訂單不存在' ];
				}
				$mapped = ( new \YangSheep\YSCartNewebpay\Services\Shipping\Adapters\YSNewebpayAdapter() )->map_to_pipeline_state( $carrier_status );
				if ( null === $mapped ) {
					return [ 'success' => false, 'from' => (string) $order->shipping_status, 'to' => '', 'message' => 'adapter 無法 map' ];
				}
				$extra['raw_carrier_status'] = $carrier_status;
				return self::advance( $order_id, $mapped, $reason, $extra, $publish_hook );
			}

			public static function record_blocked_callback( int $order_id, string $target, array $extra, string $blocked, string $raw_status ): array {
				$from   = '' === $raw_status ? 'unknown' : $raw_status;
				$target = in_array( $target, YSShippingPipelineState::all_states(), true ) ? $target : 'unmapped';
				if ( ! \ShipFixture::$blocked_write_available ) {
					return [ 'success' => false, 'persisted' => false, 'from' => $from, 'to' => $target ];
				}
				\ShipFixture::$blocked_events[ $extra['event_id'] ] ??= [ $order_id, $target, $blocked, $extra['provider_code'] ?? '' ];
				return [ 'success' => false, 'from' => $from, 'to' => $target, 'blocked' => $blocked ];
			}

			public static function advance( int $order_id, string $target, string $reason, array $extra, bool $publish_hook ): array {
				\YangSheep\Ecommerce\Models\YSOrder::forget( $order_id );
				$order = \YangSheep\Ecommerce\Models\YSOrder::find( $order_id );
				if ( ! $order ) {
					return [ 'success' => false, 'from' => '', 'to' => $target, 'message' => '訂單不存在' ];
				}
				$current = (string) $order->shipping_status;
				if ( $current === $target ) {
					$recovered = self::recover( $order, $order_id, $target, $reason, $extra, $publish_hook );
					if ( null !== $recovered ) {
						return $recovered;
					}
				}
				$guard = self::callback_guard( $order_id, $target, $current, $extra );
				if ( null !== $guard ) {
					return $guard;
				}
				if ( $current === $target ) {
					return self::idempotent( $order, $order_id, $target, $reason, $extra, $publish_hook );
				}
				$adapter = new \YangSheep\YSCartNewebpay\Services\Shipping\Adapters\YSNewebpayAdapter();
				if ( ! $adapter->can_transition( $current, $target, 'cvs' ) ) {
					return [ 'success' => false, 'from' => $current, 'to' => $target, 'message' => '不允許的轉換' ];
				}
				$detail     = json_decode( (string) ( $order->shipping_status_detail ?? '{}' ), true ) ?: [];
				$transition = [ 'from' => $current, 'to' => $target, 'reason' => $reason, 'extra' => $extra, 'time' => current_time( 'mysql' ) ];
				$detail['history'][] = $transition;
				$won = \YangSheep\Ecommerce\Models\YSOrder::write( $order_id, [ 'shipping_status' => $target, 'shipping_status_detail' => wp_json_encode( $detail ) ], $current );
				if ( 'error' === $won ) {
					return [ 'success' => false, 'persisted' => false, 'from' => $current, 'to' => $target, 'message' => '未落盤' ];
				}
				if ( 'lost' === $won ) {
					\YangSheep\Ecommerce\Models\YSOrder::forget( $order_id );
					$fresh = \YangSheep\Ecommerce\Models\YSOrder::find( $order_id );
					if ( $fresh && $target === (string) $fresh->shipping_status ) {
						return self::idempotent( $fresh, $order_id, $target, $reason, $extra, $publish_hook );
					}
					return [ 'success' => false, 'persisted' => false, 'from' => $current, 'to' => $target, 'message' => 'CAS 落敗' ];
				}
				$event  = self::event( $order_id, $transition );
				$result = [ 'success' => true, 'persisted' => true, 'from' => $current, 'to' => $target, 'message' => '推進成功' ];
				if ( $publish_hook ) { $result['hook_published'] = self::publish_advance_hook( $event ); }
				else { $result['hook_event'] = $event; }
				return $result;
			}

			/** 照核心 callback_guard（core-v302 :385-415）。 */
			private static function callback_guard( int $order_id, string $target, string $raw_status, array $extra ): ?array {
				if ( 'label_cancelled' === $raw_status ) {
					return self::record_blocked_callback( $order_id, $target, $extra, 'label_cancelled', $raw_status );
				}
				$label_id = max( 0, (int) ( $extra['label_id'] ?? 0 ) );
				if ( 0 === $label_id ) {
					return null;
				}
				$active_id = YSShippingDispatchAuthority::newest_active_label_id( $order_id );
				if ( null === $active_id ) {
					return [ 'success' => false, 'persisted' => false, 'from' => $raw_status, 'to' => $target ];
				}
				if ( $active_id === $label_id ) {
					$authority = YSShippingDispatchAuthority::label_callback_authority( $order_id, $label_id );
					if ( 'error' === $authority ) {
						return [ 'success' => false, 'persisted' => false, 'from' => $raw_status, 'to' => $target ];
					}
					if ( 'current' === $authority ) {
						return null;
					}
				}
				$extra['current_label_id'] = $active_id;
				return self::record_blocked_callback( $order_id, $target, $extra, 'stale_label', $raw_status );
			}

			/** 同一個通知（event_id、目標、原因相同）的轉換已在歷程裡：交回那次的事件（兩段式時）。 */
			private static function recover( object $order, int $order_id, string $target, string $reason, array $extra, bool $publish_hook ): ?array {
				$event_id = $extra['event_id'] ?? null;
				if ( $publish_hook || ! is_string( $event_id ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $event_id ) ) {
					return null;
				}
				$history = ( json_decode( (string) ( $order->shipping_status_detail ?? '{}' ), true ) ?: [] )['history'] ?? [];
				foreach ( array_reverse( $history ) as $transition ) {
					if ( ( $transition['extra']['event_id'] ?? null ) === $event_id && $target === ( $transition['to'] ?? '' ) && $reason === ( $transition['reason'] ?? '' ) ) {
						return [ 'success' => true, 'from' => $target, 'to' => $target, 'message' => 'state 無變化（idempotent）', 'hook_event' => self::event( $order_id, $transition ) ];
					}
				}
				return null;
			}

			private static function idempotent( object $order, int $order_id, string $target, string $reason, array $extra, bool $publish_hook ): array {
				return self::recover( $order, $order_id, $target, $reason, $extra, $publish_hook )
					?? [ 'success' => true, 'from' => $target, 'to' => $target, 'message' => 'state 無變化（idempotent）' ];
			}

			private static function event( int $order_id, array $transition ): array {
				return [ 'order_id' => $order_id, 'from' => $transition['from'], 'to' => $transition['to'], 'reason' => $transition['reason'], 'extra' => $transition['extra'], 'event_id' => (string) ( $transition['extra']['event_id'] ?? '' ) ];
			}

			public static function publish_advance_hook( array $event ): bool {
				do_action( 'ys_ec_pipeline_state_advanced', $event['order_id'], $event['to'], $event['from'], $event['reason'], $event['extra'], $event['event_id'] );
				return true;
			}
		}
	}
}
