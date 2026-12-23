<?php
/**
 * D4 先紅測具：藍新物流送出的商店訂單編號要等於 YS CART 授權落盤的物流特店交易編號。
 *
 * 執行外掛真碼（物流 requester、物流通知控制器）。YS CART 物流服務是替身，簽章照 Core 31563cc8／b571dfb3：
 *   - YSShippingHandler::table()
 *   - YSShippingDispatchAuthority::with_order_serialization( int, callable ): array
 *     YSShippingDispatchAuthority::label_callback_authority( int, int ): 'current'|'stale'|'error'
 *     YSShippingDispatchAuthority::newest_active_label_id( int ): ?int（X-1 起用到）
 *   - YSShippingPipelineService::advance_from_carrier_status( int, string, string = '', array = [], bool = true ): array
 *     YSShippingPipelineService::record_blocked_callback( int, string, array, string, string ): array（X-1 起用到）
 *   X-1 起物流通知照 3e6cb47 移植：先推進物流流程（Core 守門擋舊單／已取消），再以 status_detail 前像＋未取消為條件寫物流單；
 *   回應依處理結果 200／500。完整的通知契約在 v1014_x1_shipping_notify_terminal_contract.php，這裡只留身分（D4）相關的格。
 * Core 呼叫 requester 的形狀照 YSShippingHandler：preflight( $order_data )、create_order( $order_data )（merchant_trade_no 已釘回授權值，:1104-1106）、
 * query_status( provider_trade_no, context )（:3461-3476）、get_print_url( provider_trade_nos, print_context )（:3770-3809）、
 * cancel_order( context )（:3061-3071）。藍新物流 API client 是替身，記錄每一次外送。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1014_d4_logistics_merchant_no_contract.php [--root=<外掛根目錄>]
 */

declare( strict_types = 1 );

namespace {
	final class D4Query {
		public function __construct( public string $sql, public array $args ) {}
	}

	final class D4 {
		public const METHOD = 'ys_ec_newebpay_ship_711_c2c';
		public const NOW    = '2026-12-02 12:00:00';

		public static array $labels = [];
		public static array $orders = [];
		public static array $authority = [];
		public static array $logs = [];
		public static array $calls = [];
		public static array $label_updates = [];
		public static array $advances = [];
		/** X-1：Core 管線守門擋下、記成拒絕紀錄的通知（[訂單, 目標, 種類, 標籤]）；不算推進。 */
		public static array $blocked = [];
		public static array $order_updates = [];
		public static array $transients = [];
		public static array $seen = [];
		public static mixed $create_response = null;
		public static mixed $query_response = null;
		public static ?array $notify_data = null;
		public static bool $fail_label_update = false;
		/** @var callable|null 拿到訂單序列化之後、執行內層之前跑一次（模擬期間別的寫入者改了標籤）。 */
		public static $before_serialized = null;
		/** @var list<string> YSRateLimiter::check 被呼叫的 action；$rate_block＝true 時替身回「超過」（J-05）。 */
		public static array $rate_calls = [];
		public static bool $rate_block = false;

		public static function reset(): void {
			self::$labels = [];
			self::$orders = [];
			self::$authority = [];
			self::$logs = [];
			self::$calls = [];
			self::$label_updates = [];
			self::$advances = [];
			self::$blocked = [];
			self::$order_updates = [];
			self::$transients = [];
			self::$seen = [];
			self::$create_response = null;
			self::$query_response = null;
			self::$notify_data = null;
			self::$fail_label_update = false;
			self::$before_serialized = null;
			self::$rate_calls = [];
			self::$rate_block = false;
		}

		/** 與 Core YSShippingDispatchAuthority::merchant_trade_no() 相同的導出（:2969-2981）。 */
		public static function grant( int $order_id, int $attempt = 1 ): string {
			return 'YSL' . strtoupper( substr( hash( 'sha256', 'ys-shipping-label|' . $order_id . '|' . self::METHOD . '|' . $attempt ), 0, 17 ) );
		}

		public static function label( int $id, int $order_id, string $merchant, string $provider_trade_no, array $extra = [] ): void {
			self::$labels[ $id ] = $extra + [
				'id'                => $id,
				'order_id'          => $order_id,
				'provider'          => 'newebpay',
				'shipping_method'   => self::METHOD,
				'logistics_subtype' => '',
				'merchant_trade_no' => $merchant,
				'provider_trade_no' => $provider_trade_no,
				'tracking_number'   => 'TRK' . $id,
				'cvs_payment_no'    => '',
				'validation_no'     => '',
				'status'            => 'created',
				'status_detail'     => '',
				'status_code'       => '',
				'status_updated_at' => null,
				'is_cancelled'      => 0,
				'updated_at'        => '2026-12-01 00:00:00',
			];
		}

		public static function order( int $id, array $extra = [] ): void {
			self::$orders[ $id ] = $extra + [ 'id' => $id, 'order_number' => 'N' . $id, 'gateway_trade_no' => '', 'tracking_number' => '', 'shipping_status' => '' ];
		}

		public static function calls( string $api ): array {
			return array_values( array_filter( self::$calls, static fn( array $c ): bool => $api === $c[0] ) );
		}

		public static function external_calls(): int {
			return count( array_filter( self::$calls, static fn( array $c ): bool => 'verify' !== $c[0] ) );
		}

		public static function logged( string $level, string $needle ): bool {
			foreach ( self::$logs as [ $l, , $message ] ) {
				if ( $l === $level && str_contains( $message, $needle ) ) {
					return true;
				}
			}
			return false;
		}

		public static function no_writes(): bool {
			return [] === self::$label_updates && [] === self::$advances && [] === self::$order_updates;
		}
	}

	final class D4Wpdb {
		public string $prefix = 'wp_';
		public string $last_error = '';

		public function prepare( string $sql, mixed ...$args ): D4Query {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			return new D4Query( $sql, array_values( $args ) );
		}

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		/** @return list<object> */
		private static function newest( callable $match, int $limit ): array {
			$ids = array_keys( D4::$labels );
			rsort( $ids );
			$rows = [];
			foreach ( $ids as $id ) {
				if ( $match( D4::$labels[ $id ] ) ) {
					$rows[] = (object) D4::$labels[ $id ];
				}
				if ( count( $rows ) === $limit ) {
					break;
				}
			}
			return $rows;
		}

		public function get_results( D4Query $q ): array {
			$this->last_error = '';
			$a = $q->args;
			// 1.1.3 起讀 20 列：取貨不付款的單取消後重新建立，送的是同一個編號。
			if ( 1 === preg_match( '/^SELECT \* FROM wp_ys_ec_shipping_labels WHERE merchant_trade_no = %s AND provider = %s ORDER BY id DESC LIMIT (2|20)$/D', $q->sql, $limit ) ) {
				return self::newest( static fn( array $l ): bool => $l['merchant_trade_no'] === $a[0] && $l['provider'] === $a[1], (int) $limit[1] );
			}
			if ( 'SELECT * FROM wp_ys_ec_shipping_labels WHERE order_id = %d AND provider = %s AND ( provider_trade_no = %s ) ORDER BY id DESC LIMIT 2' === $q->sql ) {
				return self::newest( static fn( array $l ): bool => $l['order_id'] === (int) $a[0] && $l['provider'] === $a[1] && $l['provider_trade_no'] === $a[2], 2 );
			}
			if ( 'SELECT * FROM wp_ys_ec_shipping_labels WHERE order_id = %d AND provider = %s AND ( provider_trade_no = %s OR provider_trade_no = %s ) ORDER BY id DESC LIMIT 2' === $q->sql ) {
				return self::newest( static fn( array $l ): bool => $l['order_id'] === (int) $a[0] && $l['provider'] === $a[1] && in_array( $l['provider_trade_no'], [ $a[2], $a[3] ], true ), 2 );
			}
			if ( "SELECT * FROM wp_ys_ec_shipping_labels WHERE provider = %s AND provider_trade_no = %s AND shipping_method = %s AND is_cancelled = 0 AND status != 'cancelled' ORDER BY id DESC LIMIT 2" === $q->sql ) {
				return self::newest( static fn( array $l ): bool => $l['provider'] === $a[0] && $l['provider_trade_no'] === $a[1] && $l['shipping_method'] === $a[2] && 0 === (int) $l['is_cancelled'] && 'cancelled' !== $l['status'], 2 );
			}
			throw new \RuntimeException( '非預期的 get_results SQL：' . $q->sql );
		}

		public function get_row( D4Query $q ): ?object {
			$this->last_error = '';
			$a = $q->args;
			// 1.0.13 以前：以 provider_trade_no 找標籤、以付款欄或追蹤碼找訂單。
			if ( 'SELECT * FROM wp_ys_ec_shipping_labels WHERE provider_trade_no = %s AND provider = %s ORDER BY id DESC LIMIT 1' === $q->sql ) {
				return self::newest( static fn( array $l ): bool => $l['provider_trade_no'] === $a[0] && $l['provider'] === $a[1], 1 )[0] ?? null;
			}
			if ( 'SELECT * FROM wp_ys_ec_orders WHERE gateway_trade_no = %s OR tracking_number = %s ORDER BY id DESC LIMIT 1' === $q->sql ) {
				$ids = array_keys( D4::$orders );
				rsort( $ids );
				foreach ( $ids as $id ) {
					if ( D4::$orders[ $id ]['gateway_trade_no'] === $a[0] || D4::$orders[ $id ]['tracking_number'] === $a[1] ) {
						return (object) D4::$orders[ $id ];
					}
				}
				return null;
			}
			if ( 'SELECT tracking_number, status, status_detail, status_code FROM wp_ys_ec_shipping_labels WHERE id = %d AND order_id = %d' === $q->sql ) {
				$label = D4::$labels[ (int) $a[0] ] ?? null;
				if ( null === $label || $label['order_id'] !== (int) $a[1] ) {
					return null;
				}
				return (object) array_intersect_key( $label, array_flip( [ 'tracking_number', 'status', 'status_detail', 'status_code' ] ) );
			}
			// X-1：條件式寫入 0 列後重讀 status_detail。
			if ( 'SELECT status_detail FROM wp_ys_ec_shipping_labels WHERE id = %d' === $q->sql ) {
				$label = D4::$labels[ (int) $a[0] ] ?? null;
				return null === $label ? null : (object) [ 'status_detail' => $label['status_detail'] ];
			}
			throw new \RuntimeException( '非預期的 get_row SQL：' . $q->sql );
		}

		/**
		 * X-1：物流單的條件式寫入（照移植後的控制器）。只認「id＋status_detail 前像＋未取消」的 WHERE；
		 * 前像不符或物流單已取消（is_cancelled 或 status=cancelled）寫 0 列。
		 */
		public function query( D4Query $q ): int|false {
			$this->last_error = '';
			if ( 1 !== preg_match( "/^UPDATE wp_ys_ec_shipping_labels SET (.+) WHERE id = %d AND (status_detail IS NULL|CAST\\(status_detail AS BINARY\\) = CAST\\(%s AS BINARY\\)) AND is_cancelled = 0 AND status <> 'cancelled'\$/", $q->sql, $m ) ) {
				throw new \RuntimeException( '非預期的 query SQL：' . $q->sql );
			}
			if ( D4::$fail_label_update ) {
				$this->last_error = 'fixture database error';
				return false;
			}
			preg_match_all( '/([a-z_]+) = %s/', $m[1], $columns );
			$data = [];
			foreach ( $columns[1] as $i => $column ) {
				$data[ $column ] = $q->args[ $i ];
			}
			$rest  = array_slice( $q->args, count( $columns[1] ) );
			$id    = (int) $rest[0];
			$label = D4::$labels[ $id ] ?? null;
			if ( null === $label || 0 !== (int) $label['is_cancelled'] || 'cancelled' === $label['status'] ) {
				return 0;
			}
			$expected = 'status_detail IS NULL' === $m[2] ? null : (string) $rest[1];
			if ( $label['status_detail'] !== $expected ) {
				return 0;
			}
			foreach ( $data as $column => $value ) {
				D4::$labels[ $id ][ $column ] = $value;
			}
			D4::$label_updates[] = [ $id, $data, 'cas' ];
			return 1;
		}

		public function update( string $table, array $data, array $where ): int|false {
			$this->last_error = '';
			if ( 'wp_ys_ec_shipping_labels' !== $table ) {
				throw new \RuntimeException( '非預期的 update 表：' . $table );
			}
			if ( D4::$fail_label_update ) {
				$this->last_error = 'fixture database error';
				return false;
			}
			$count = 0;
			foreach ( D4::$labels as $id => $label ) {
				foreach ( $where as $column => $value ) {
					if ( (string) ( $label[ $column ] ?? '' ) !== (string) $value ) {
						continue 2;
					}
				}
				foreach ( $data as $column => $value ) {
					D4::$labels[ $id ][ $column ] = $value;
				}
				D4::$label_updates[] = [ $id, $data, $where ];
				++$count;
			}
			return $count;
		}
	}

	final class WP_REST_Request {
		public function __construct( private string $signature ) {}

		public function get_body(): string {
			return 'fixture';
		}

		public function get_params(): array {
			return [ 'UID_' => 'fixture', 'EncryptData_' => 'enc', 'HashData_' => $this->signature ];
		}

		public function get_param( string $key ): mixed {
			return $this->get_params()[ $key ] ?? null;
		}
	}

	final class WP_REST_Response {
		public function __construct( private mixed $data = null, private int $status = 200 ) {}

		public function get_status(): int {
			return $this->status;
		}

		public function get_data(): mixed {
			return $this->data;
		}
	}

	function sanitize_text_field( string $value ): string {
		return trim( $value );
	}

	function sanitize_email( string $value ): string {
		return trim( $value );
	}

	function is_email( string $email ): string|false {
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
	}

	function absint( mixed $value ): int {
		return abs( (int) $value );
	}

	function rest_url( string $path = '' ): string {
		return 'https://shop.test/wp-json/' . $path;
	}

	function get_option( string $name, mixed $default = false ): mixed {
		return $default;
	}

	function wp_json_encode( mixed $value, int $flags = 0 ): string|false {
		return json_encode( $value, $flags );
	}

	function current_time( string $type ): string {
		return D4::NOW;
	}

	function wp_generate_password( int $length = 12, bool $special = true ): string {
		return str_repeat( 'k', $length );
	}

	function set_transient( string $key, mixed $value, int $ttl = 0 ): bool {
		D4::$transients[ $key ] = $value;
		return true;
	}

	if ( ! function_exists( 'mb_substr' ) ) {
		function mb_substr( string $string, int $start, ?int $length = null, ?string $encoding = null ): string {
			preg_match_all( '/./us', $string, $chars );
			return implode( '', array_slice( $chars[0], $start, $length ) );
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function info( string $channel, string $message, array $context = [] ): void {
			\D4::$logs[] = [ 'info', $channel, $message, $context ];
		}

		public static function warning( string $channel, string $message, array $context = [] ): void {
			\D4::$logs[] = [ 'warning', $channel, $message, $context ];
		}

		public static function error( string $channel, string $message, array $context = [] ): void {
			\D4::$logs[] = [ 'error', $channel, $message, $context ];
		}

		public static function debug( string $channel, string $message, array $context = [] ): void {
			\D4::$logs[] = [ 'debug', $channel, $message, $context ];
		}
	}
}

namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static function find( int $id ): ?object {
			return isset( \D4::$orders[ $id ] ) ? (object) \D4::$orders[ $id ] : null;
		}

		public static function forget( int $id ): void {}

		public static function table(): string {
			return 'wp_ys_ec_orders';
		}

		public static function update( int $id, array $fields ): bool {
			\D4::$order_updates[] = [ $id, $fields ];
			return true;
		}
	}
}

namespace YangSheep\Ecommerce\Security {
	final class YSWebhookGuard {
		public static function check_replay( string $context, string $signature, int $ttl ): bool {
			if ( isset( \D4::$seen[ $context ][ $signature ] ) ) {
				return false;
			}
			\D4::$seen[ $context ][ $signature ] = true;
			return true;
		}
	}

	/** 限流替身：記下 action；D4::$rate_block＝true 時回「超過」。 */
	final class YSRateLimiter {
		public static function check( string $action, int $limit = 60, int $window = 60 ): bool {
			\D4::$rate_calls[] = $action;
			return ! \D4::$rate_block;
		}
	}

	/** 入站 permission 替身（Core 有 YSInboundPermission）。測具直接呼叫 handle_notify，不經過 permission。 */
	final class D4InboundPermission {
		public static function build( string $context, array $opts = [] ): callable {
			return static fn(): bool => true;
		}
	}

	// 子程序 old-core-rate 模擬還沒有入站 permission 層的舊 Core。
	if ( ! in_array( '--cell=old-core-rate', (array) ( $_SERVER['argv'] ?? [] ), true ) ) {
		class_alias( D4InboundPermission::class, 'YangSheep\Ecommerce\Security\YSInboundPermission' );
	}
}

namespace YangSheep\Ecommerce\Handlers {
	final class YSShippingHandler {
		public static function table(): string {
			return 'wp_ys_ec_shipping_labels';
		}
	}
}

namespace YangSheep\Ecommerce\Services\Shipping {
	if ( in_array( '--cell=core-min-api', (array) ( $_SERVER['argv'] ?? [] ), true ) ) {
		// 3.0.1 以前的 Core 沒有 label_callback_authority()（newest_active_label_id 也還是 YSShippingHandler 的私有方法）：
		// 只在子程序 --cell=core-min-api 宣告缺這兩個方法的替身。
		final class YSShippingDispatchAuthority {
			public static function with_order_serialization( int $order_id, callable $fn ): array {
				return [ 'guard' => true, 'reason' => 'acquired', 'result' => $fn(), 'serialization_release' => 'released' ];
			}
		}
	} elseif ( in_array( '--cell=core-no-lca', (array) ( $_SERVER['argv'] ?? [] ), true ) ) {
		// 只缺 label_callback_authority()、其餘物流介面都在：單獨證明通知控制器與建單的 core_ready() 都查這一項
		// （core-min-api 兩項都缺，拿掉任一項檢查都還會被另一項擋下）。只在子程序 --cell=core-no-lca 宣告。
		final class YSShippingDispatchAuthority {
			public static function with_order_serialization( int $order_id, callable $fn ): array {
				return [ 'guard' => true, 'reason' => 'acquired', 'result' => $fn(), 'serialization_release' => 'released' ];
			}

			public static function newest_active_label_id( int $order_id ): ?int {
				return 9;
			}
		}
	} else {
		final class YSShippingDispatchAuthority {
			public static array $serialized = [];

			public static function with_order_serialization( int $order_id, callable $fn ): array {
				self::$serialized[] = $order_id;
				if ( null !== \D4::$before_serialized ) {
					$hook = \D4::$before_serialized;
					\D4::$before_serialized = null;
					$hook( $order_id );
				}
				return [ 'guard' => true, 'reason' => 'acquired', 'result' => $fn(), 'serialization_release' => 'released' ];
			}

			public static function label_callback_authority( int $order_id, int $label_id ): string {
				return \D4::$authority[ $order_id . ':' . $label_id ] ?? 'stale';
			}

			/** X-1：照 Core（core-v302 YSShippingDispatchAuthority.php:2831）：這張訂單沒取消的最新一張；沒有就 0。 */
			public static function newest_active_label_id( int $order_id ): ?int {
				$ids = array_keys( \D4::$labels );
				rsort( $ids );
				foreach ( $ids as $id ) {
					$label = \D4::$labels[ $id ];
					if ( $order_id === (int) $label['order_id'] && 0 === (int) $label['is_cancelled'] && 'cancelled' !== $label['status'] ) {
						return $id;
					}
				}
				return 0;
			}
		}
	}

	final class YSShippingPipelineService {
		/**
		 * X-1：照 Core callback_guard（core-v302 YSShippingPipelineService.php:385-415）。帶 label_id 時，那張不是最新有效單
		 * 或權威不是 current 就記拒絕紀錄、不推進；權威讀不到回未落盤。其餘記成推進。
		 */
		public static function advance_from_carrier_status( int $order_id, string $carrier_status, string $reason = '', array $extra = [], bool $publish_hook = true ): array {
			$label_id = (int) ( $extra['label_id'] ?? 0 );
			if ( $label_id > 0 ) {
				$active    = YSShippingDispatchAuthority::newest_active_label_id( $order_id );
				$authority = $active === $label_id ? YSShippingDispatchAuthority::label_callback_authority( $order_id, $label_id ) : 'stale';
				if ( 'error' === $authority ) {
					return [ 'success' => false, 'persisted' => false, 'from' => 'unknown', 'to' => 'in_transit' ];
				}
				if ( 'current' !== $authority ) {
					return self::record_blocked_callback( $order_id, 'in_transit', $extra + [ 'current_label_id' => $active ], 'stale_label', '' );
				}
			}
			\D4::$advances[] = [ 'order_id' => $order_id, 'status' => $carrier_status, 'reason' => $reason, 'extra' => $extra ];
			return [ 'success' => true, 'persisted' => true, 'from' => 'preparing', 'to' => 'in_transit' ];
		}

		public static function record_blocked_callback( int $order_id, string $target, array $extra, string $blocked, string $raw_status ): array {
			\D4::$blocked[] = [ $order_id, $target, $blocked, (int) ( $extra['label_id'] ?? 0 ) ];
			return [ 'success' => false, 'from' => '' === $raw_status ? 'unknown' : $raw_status, 'to' => $target, 'blocked' => $blocked ];
		}
	}
}

namespace YangSheep\YSCartNewebpay\Logistics\Newebpay {
	final class YSNewebpayLogisticsClient {
		public function create_shipment( array $payload ): array {
			\D4::$calls[] = [ 'create', $payload ];
			return is_callable( \D4::$create_response ) ? ( \D4::$create_response )( $payload ) : (array) \D4::$create_response;
		}

		public function query_shipment( array $payload ): array {
			\D4::$calls[] = [ 'query', $payload ];
			return is_callable( \D4::$query_response ) ? ( \D4::$query_response )( $payload ) : (array) \D4::$query_response;
		}

		public function build_print_label_form( array $payload ): array {
			\D4::$calls[] = [ 'print', $payload ];
			return [ 'action_url' => 'https://ccore.newebpay.test/API/Logistic/printLabel', 'fields' => [ 'EncryptData_' => 'enc:' . implode( ',', (array) $payload['MerchantOrderNo'] ) ] ];
		}

		public function modify_shipment( array $payload ): array {
			\D4::$calls[] = [ 'modify', $payload ];
			return [ 'success' => false ];
		}

		public function get_shipment_no( array $payload ): array {
			\D4::$calls[] = [ 'shipment_no', $payload ];
			return [ 'success' => false ];
		}

		public function trace( array $payload ): array {
			\D4::$calls[] = [ 'trace', $payload ];
			return [ 'success' => false ];
		}

		public function verify_and_decode_callback( array $params, ?bool &$signature_verified = null, ?bool &$verification_valid = null ): ?array {
			\D4::$calls[] = [ 'verify', $params ];
			$signature_verified = is_array( \D4::$notify_data );
			$verification_valid = $signature_verified;
			return \D4::$notify_data;
		}
	}
}

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay {
	class YSNewebpayShipping {
		public function get_id(): string {
			return \D4::METHOD;
		}

		public function get_provider(): string {
			return 'newebpay';
		}

		public function get_trade_type(): string {
			return '3';
		}

		public function get_lgs_type(): string {
			return 'C2C';
		}

		public function get_ship_type(): string {
			return '1';
		}
	}
}

namespace {
	use YangSheep\YSCartNewebpay\Api\YSNewebpayShippingNotifyController as Notify;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipping;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShippingRequester;

	$options = getopt( '', [ 'root:', 'core:', 'core-version:', 'cell:' ] );
	$root = rtrim( (string) ( $options['root'] ?? dirname( __DIR__, 2 ) ), '/\\' );
	define( 'ABSPATH', __DIR__ . '/' );
	// 常數無法在同一程序改值：最低 Core 的格在子程序以 --core-version 覆寫。
	define( 'YS_ECOMMERCE_VERSION', (string) ( $options['core-version'] ?? '3.0.2.1' ) );
	require_once $root . '/src/Shipping/Newebpay/YSNewebpayShippingRequester.php';
	if ( is_file( $root . '/src/Api/YSNewebpayInboundPolicy.php' ) ) {
		require_once $root . '/src/Api/YSNewebpayInboundPolicy.php';
	}
	require_once $root . '/src/Api/YSNewebpayShippingNotifyController.php';
	$wpdb = new D4Wpdb();

	$pass = 0;
	$fail = 0;
	$check = static function ( string $id, bool $ok, string $note = '' ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $id . ( '' !== $note ? '：' . $note : '' ) . PHP_EOL;
	};
	$cell = static function ( string $id, callable $body ) use ( $check ): void {
		try {
			$body();
		} catch ( \Throwable $error ) {
			$check( $id, false, '例外 ' . get_class( $error ) . '：' . $error->getMessage() );
		}
	};

	$requester = static fn(): YSNewebpayShippingRequester => new YSNewebpayShippingRequester( new YSNewebpayShipping() );
	$order_data = static fn( int $order_id, ?string $merchant ): array => array_filter( [
		'order_id'          => $order_id,
		'receiver_name'     => '王小明',
		'receiver_phone'    => '0912-345-678',
		'receiver_email'    => 'buyer@example.test',
		'receiver_store_id' => '123456',
		'product_amount'    => 100,
		'product_name'      => 'YS CART Order',
		'label_attempt'     => 1,
		'operation_key'     => hash( 'sha256', 'ys-shipping-label|' . $order_id . '|' . D4::METHOD . '|1' ),
		'merchant_trade_no' => $merchant,
	], static fn( $v ): bool => null !== $v );
	$created = static fn( array $data ): array => [ 'success' => true, 'data' => $data, 'message' => '', 'status' => 'SUCCESS', 'raw' => [] ];
	$query_context = static fn( int $label_id, int $order_id, string $merchant, string $provider_trade_no ): array => [
		'label_id'          => $label_id,
		'order_id'          => $order_id,
		'provider'          => 'newebpay',
		'provider_trade_no' => $provider_trade_no,
		'merchant_trade_no' => $merchant,
		'shipping_method'   => D4::METHOD,
		'logistics_subtype' => '',
	];
	$notify = static function ( ?array $data, string $signature ): \WP_REST_Response {
		D4::$notify_data = $data;
		return Notify::handle_notify( new \WP_REST_Request( $signature ) );
	};
	$ok_200 = static fn( \WP_REST_Response $r ): bool => 200 === $r->get_status();
	$label_written = static fn( int $label_id ): bool => [] !== array_filter( D4::$label_updates, static fn( array $u ): bool => $label_id === $u[0] );
	$advanced_with_label = static fn( int $order_id, int $label_id, string $status ): bool => 1 === count( D4::$advances )
		&& $order_id === D4::$advances[0]['order_id'] && $status === D4::$advances[0]['status']
		&& 'webhook_newebpay' === D4::$advances[0]['reason']
		&& $label_id === ( D4::$advances[0]['extra']['label_id'] ?? null ) && 'newebpay' === ( D4::$advances[0]['extra']['provider'] ?? null );

	// 最低 Core：只在子程序跑。core-min＝以 --core-version 覆寫成 3.0.1；core-min-api＝版本夠但缺 label_callback_authority()
	// 與 newest_active_label_id()；core-no-lca＝版本夠、只缺 label_callback_authority()。
	// 授權號、門市、供應商回應都齊，唯一的差別是 Core。
	if ( in_array( $options['cell'] ?? '', [ 'core-min', 'core-min-api', 'core-no-lca' ], true ) ) {
		D4::reset();
		$grant = D4::grant( 57 );
		D4::$create_response = $created( [ 'MerchantOrderNo' => $grant, 'TradeNo' => 'P1', 'LgsNo' => 'L1' ] );
		$r = $requester();
		$data = $order_data( 57, $grant );
		$threw = false;
		try {
			$r->preflight( $data );
		} catch ( \Throwable ) {
			$threw = true;
		}
		$result = $r->create_order( $data );
		$ok = $threw && [] === D4::calls( 'create' ) && true !== ( $result['success'] ?? null ) && 'provider_failed' === ( $result['outcome'] ?? null );
		$create_calls = count( D4::calls( 'create' ) );
		$notify_note = '';
		if ( in_array( $options['cell'], [ 'core-min-api', 'core-no-lca' ], true ) ) {
			// 缺物流權威介面時，貨態通知回 200、0 筆寫入、記 error（既有行為，補測格）。
			D4::reset();
			D4::order( 57 );
			D4::label( 9, 57, $grant, 'P1' );
			$response = $notify( [ 'MerchantOrderNo' => $grant, 'TradeNo' => 'P1', 'RetId' => '4' ], $options['cell'] );
			$notify_ok = $ok_200( $response ) && D4::no_writes() && D4::logged( 'error', '3.0.2' );
			$ok = $ok && $notify_ok;
			$notify_note = ' notify_dropped=' . var_export( $notify_ok, true );
		}
		echo ( $ok ? 'CORE-MIN-OK' : 'CORE-MIN-BAD' ) . sprintf( ' preflight_threw=%s create_calls=%d outcome=%s', var_export( $threw, true ), $create_calls, json_encode( $result['outcome'] ?? null ) ) . $notify_note . PHP_EOL;
		exit( 0 );
	}

	// 舊 Core 沒有 YSInboundPermission：物流 Notify 只在驗章失敗後使用備援桶。只在子程序跑。
	if ( 'old-core-rate' === ( $options['cell'] ?? '' ) ) {
		$fixture = static function (): void {
			D4::reset();
			D4::order( 57, [ 'tracking_number' => 'L1' ] );
			D4::label( 9, 57, D4::grant( 57 ), 'P1' );
			D4::$authority = [ '57:9' => 'current' ];
		};
		$data = [ 'MerchantOrderNo' => D4::grant( 57 ), 'TradeNo' => 'P1', 'LgsNo' => 'L1', 'RetId' => '4', 'RetString' => '配送中' ];
		$fixture();
		D4::$rate_block = true;
		$passed = $notify( $data, 'old-core-rate-1' );
		$verified_ok = $ok_200( $passed ) && $label_written( 9 ) && [] === D4::$rate_calls
			&& 1 === count( D4::calls( 'verify' ) );

		$fixture();
		D4::$rate_block = true;
		$blocked = $notify( null, 'old-core-rate-2' );
		$failed_ok = 429 === $blocked->get_status() && D4::no_writes()
			&& 1 === count( D4::calls( 'verify' ) ) && [ 'newebpay_shipping_notify' ] === D4::$rate_calls;
		$ok = ! class_exists( \YangSheep\Ecommerce\Security\YSInboundPermission::class ) && $verified_ok && $failed_ok;
		echo ( $ok ? 'OLD-RATE-OK' : 'OLD-RATE-BAD' ) . sprintf( ' verified=%d failed=%d', $passed->get_status(), $blocked->get_status() ) . PHP_EOL;
		exit( 0 );
	}

	// ── D4-R01 三種單號分開 ──────────────────────────────────────────────
	$cell( 'D4-R01a 新建單實送商店號＝授權落盤值，供應商號與寄件碼分欄', static function () use ( $check, $requester, $order_data, $created ): void {
		D4::reset();
		$grant = D4::grant( 57 );
		D4::$create_response = $created( [ 'MerchantOrderNo' => $grant, 'TradeNo' => 'P1', 'LgsNo' => 'L1', 'StorePrintNo' => 'S1' ] );
		$r = $requester();
		$data = $order_data( 57, $grant );
		if ( method_exists( $r, 'preflight' ) ) {
			$r->preflight( $data );
		}
		$result = $r->create_order( $data );
		$sent = D4::calls( 'create' );
		$check( 'D4-R01a 新建單實送商店號＝授權落盤值，供應商號與寄件碼分欄', 1 === count( $sent )
			&& $grant === ( $sent[0][1]['MerchantOrderNo'] ?? null )
			&& true === ( $result['success'] ?? null ) && 'P1' === ( $result['provider_trade_no'] ?? null ) && 'L1' === ( $result['tracking_no'] ?? null ),
			'送出 ' . json_encode( $sent[0][1]['MerchantOrderNo'] ?? null ) . '，授權 ' . $grant . '，provider_trade_no ' . json_encode( $result['provider_trade_no'] ?? null ) );
	} );

	$cell( 'D4-R01b 回報成功但沒有藍新交易編號：不拿商店號或寄件碼充當，交 Core 判結果不明', static function () use ( $check, $requester, $order_data, $created ): void {
		D4::reset();
		$grant = D4::grant( 57 );
		D4::$create_response = $created( [ 'MerchantOrderNo' => $grant, 'LgsNo' => 'L1' ] );
		$result = $requester()->create_order( $order_data( 57, $grant ) );
		$check( 'D4-R01b 回報成功但沒有藍新交易編號：不拿商店號或寄件碼充當，交 Core 判結果不明', 1 === count( D4::calls( 'create' ) )
			&& '' === trim( (string) ( $result['provider_trade_no'] ?? '' ) ) && 'provider_failed' !== ( $result['outcome'] ?? null ),
			'provider_trade_no ' . json_encode( $result['provider_trade_no'] ?? null ) );
	} );

	$cell( 'D4-R01c 回包商店號與送出的不同：不算建單成功、也不算明確拒絕', static function () use ( $check, $requester, $order_data, $created ): void {
		D4::reset();
		$grant = D4::grant( 57 );
		D4::$create_response = $created( [ 'MerchantOrderNo' => 'YSLOTHERSITE0000001', 'TradeNo' => 'P1', 'LgsNo' => 'L1' ] );
		$result = $requester()->create_order( $order_data( 57, $grant ) );
		$check( 'D4-R01c 回包商店號與送出的不同：不算建單成功、也不算明確拒絕', 1 === count( D4::calls( 'create' ) )
			&& true !== ( $result['success'] ?? null ) && 'provider_failed' !== ( $result['outcome'] ?? null ) );
	} );

	$cell( 'D4-R01d 前置守門：沒有授權號或格式不符就不送（preflight 擲例外、create_order 0 次外送）', static function () use ( $check, $requester, $order_data, $created ): void {
		$ok = true;
		$notes = [];
		foreach ( [ 'missing' => null, 'too_long' => 'YSL0123456789ABCDEF01', 'symbol' => 'YSL-0123456789ABCDE' ] as $case => $merchant ) {
			D4::reset();
			D4::$create_response = $created( [ 'TradeNo' => 'P1' ] );
			$r = $requester();
			$data = $order_data( 57, $merchant );
			$threw = false;
			if ( method_exists( $r, 'preflight' ) ) {
				try {
					$r->preflight( $data );
				} catch ( \Throwable ) {
					$threw = true;
				}
			}
			$result = $r->create_order( $data );
			$case_ok = $threw && [] === D4::calls( 'create' ) && true !== ( $result['success'] ?? null ) && 'provider_failed' === ( $result['outcome'] ?? null );
			$ok = $ok && $case_ok;
			$notes[] = $case . '=' . ( $case_ok ? 'ok' : 'bad' );
		}
		$check( 'D4-R01d 前置守門：沒有授權號或格式不符就不送（preflight 擲例外、create_order 0 次外送）', $ok, implode( ' ', $notes ) );
	} );

	$cell( 'D4-R01e 缺門市：0 次外送並回明確失敗（provider_failed），Core 不必人工裁決', static function () use ( $check, $requester, $order_data, $created ): void {
		D4::reset();
		$grant = D4::grant( 57 );
		D4::$create_response = $created( [ 'MerchantOrderNo' => $grant, 'TradeNo' => 'P1', 'LgsNo' => 'L1' ] );
		$data = [ 'receiver_store_id' => '' ] + $order_data( 57, $grant );
		$result = $requester()->create_order( $data );
		$check( 'D4-R01e 缺門市：0 次外送並回明確失敗（provider_failed），Core 不必人工裁決', [] === D4::calls( 'create' )
			&& true !== ( $result['success'] ?? null ) && 'provider_failed' === ( $result['outcome'] ?? null ),
			'outcome ' . json_encode( $result['outcome'] ?? null ) . '，外送 ' . count( D4::calls( 'create' ) ) );
	} );

	// ── D4-R02 主動查詢與列印 ──────────────────────────────────────────
	$cell( 'D4-R02a 查詢封包只用實送商店號（三值各異）', static function () use ( $check, $requester, $query_context ): void {
		D4::reset();
		$grant = D4::grant( 57 );
		D4::$query_response = [ 'success' => true, 'data' => [ 'MerchantOrderNo' => $grant, 'TradeNo' => 'P1', 'LgsNo' => 'L1', 'RetId' => '4', 'RetString' => '配送中' ], 'message' => '', 'status' => 'SUCCESS' ];
		$result = $requester()->query_status( 'P1', $query_context( 9, 57, $grant, 'P1' ) );
		$sent = D4::calls( 'query' );
		$check( 'D4-R02a 查詢封包只用實送商店號（三值各異）', 1 === count( $sent ) && $grant === ( $sent[0][1]['MerchantOrderNo'] ?? null )
			&& true === ( $result['success'] ?? null ),
			'送出 ' . json_encode( $sent[0][1]['MerchantOrderNo'] ?? null ) );
	} );

	$cell( 'D4-R02b 遠端回其他單、回空或交易編號衝突：查詢回失敗（Core 不寫標籤）', static function () use ( $check, $requester, $query_context ): void {
		$grant = D4::grant( 57 );
		$ok = true;
		$notes = [];
		foreach ( [
			'other'    => [ 'MerchantOrderNo' => 'YSLOTHER00000000001', 'TradeNo' => 'P1', 'RetId' => '6' ],
			'empty'    => [],
			'conflict' => [ 'MerchantOrderNo' => $grant, 'TradeNo' => 'P9', 'RetId' => '6' ],
			'no_echo'  => [ 'TradeNo' => 'P1', 'RetId' => '6' ],
		] as $case => $data ) {
			D4::reset();
			D4::$query_response = [ 'success' => true, 'data' => $data, 'message' => '', 'status' => 'SUCCESS' ];
			$result = $requester()->query_status( 'P1', $query_context( 9, 57, $grant, 'P1' ) );
			$case_ok = true !== ( $result['success'] ?? null );
			$ok = $ok && $case_ok;
			$notes[] = $case . '=' . ( $case_ok ? 'ok' : 'bad' );
		}
		$check( 'D4-R02b 遠端回其他單、回空或交易編號衝突：查詢回失敗（Core 不寫標籤）', $ok, implode( ' ', $notes ) );
	} );

	$cell( 'D4-R02c 沒有 context 也不是舊外掛號：不查詢、0 次外送', static function () use ( $check, $requester ): void {
		D4::reset();
		D4::$query_response = [ 'success' => true, 'data' => [ 'MerchantOrderNo' => 'P1', 'RetId' => '6' ], 'message' => '', 'status' => 'SUCCESS' ];
		$result = $requester()->query_status( 'P1' );
		$check( 'D4-R02c 沒有 context 也不是舊外掛號：不查詢、0 次外送', [] === D4::calls( 'query' ) && true !== ( $result['success'] ?? null ) );
	} );

	$cell( 'D4-R02d 舊外掛把自編商店號存成 provider_trade_no 的標籤：用原號查（對照組）', static function () use ( $check, $requester, $query_context ): void {
		D4::reset();
		$legacy = 'YSL60T1700000000';
		D4::$query_response = [ 'success' => true, 'data' => [ 'MerchantOrderNo' => $legacy, 'TradeNo' => 'P60', 'RetId' => '4' ], 'message' => '', 'status' => 'SUCCESS' ];
		$result = $requester()->query_status( $legacy, $query_context( 10, 60, D4::grant( 60 ), $legacy ) );
		$sent = D4::calls( 'query' );
		$check( 'D4-R02d 舊外掛把自編商店號存成 provider_trade_no 的標籤：用原號查（對照組）', 1 === count( $sent ) && $legacy === ( $sent[0][1]['MerchantOrderNo'] ?? null ) && true === ( $result['success'] ?? null ) );
	} );

	$cell( 'D4-R02e 列印只用實送商店號；對不到唯一標籤就不產表單', static function () use ( $check, $requester ): void {
		D4::reset();
		$grant = D4::grant( 57 );
		D4::label( 9, 57, $grant, 'P1' );
		$print_context = [ 'labels' => [ [ 'provider_trade_no' => 'P1', 'cvs_payment_no' => '', 'cvs_validation_no' => '', 'shipping_method' => D4::METHOD, 'logistics_subtype' => '' ] ] ];
		$key = $requester()->get_print_url( [ 'P1' ], $print_context );
		$sent = D4::calls( 'print' );
		$good = '' !== $key && 1 === count( $sent ) && [ $grant ] === ( $sent[0][1]['MerchantOrderNo'] ?? null );

		D4::reset();
		D4::label( 9, 57, $grant, 'P1' );
		D4::label( 11, 58, D4::grant( 58 ), 'P1' );
		$dup = $requester()->get_print_url( [ 'P1' ], $print_context );
		$dup_ok = '' === $dup && [] === D4::calls( 'print' );

		D4::reset();
		$none = $requester()->get_print_url( [ 'P404' ], [ 'labels' => [] ] );
		$none_ok = '' === $none && [] === D4::calls( 'print' );
		$check( 'D4-R02e 列印只用實送商店號；對不到唯一標籤就不產表單', $good && $dup_ok && $none_ok,
			sprintf( 'good=%s dup=%s none=%s 送出=%s', var_export( $good, true ), var_export( $dup_ok, true ), var_export( $none_ok, true ), json_encode( $sent[0][1]['MerchantOrderNo'] ?? null ) ) );
	} );

	$cell( 'D4-R02f 查詢回包沒帶商店號＝暫時無法確認（warning）；帶了但不同＝不是這張單（error）；都回失敗', static function () use ( $check, $requester, $query_context ): void {
		$grant = D4::grant( 57 );
		$ok = true;
		$notes = [];
		foreach ( [
			'empty'             => [ [], 'warning' ],
			'no_echo'           => [ [ 'TradeNo' => 'P1', 'RetId' => '6' ], 'warning' ],
			'other'             => [ [ 'MerchantOrderNo' => 'YSLOTHER00000000001', 'TradeNo' => 'P1', 'RetId' => '6' ], 'error' ],
			'conflict'          => [ [ 'MerchantOrderNo' => $grant, 'TradeNo' => 'P9', 'RetId' => '6' ], 'error' ],
			'no_echo_conflict'  => [ [ 'TradeNo' => 'P9', 'RetId' => '6' ], 'error' ],
		] as $case => [ $data, $level ] ) {
			D4::reset();
			D4::$query_response = [ 'success' => true, 'data' => $data, 'message' => '', 'status' => 'SUCCESS' ];
			$result = $requester()->query_status( 'P1', $query_context( 9, 57, $grant, 'P1' ) );
			$message = (string) ( $result['message'] ?? '' );
			$case_ok = true !== ( $result['success'] ?? null ) && 1 === count( D4::calls( 'query' ) ) && 1 === count( D4::$logs );
			if ( 'warning' === $level ) {
				$case_ok = $case_ok && str_contains( $message, '暫時無法確認物流狀態' ) && ! str_contains( $message, '不符' )
					&& D4::logged( 'warning', '沒有商店訂單編號' ) && ! D4::logged( 'error', '' );
			} else {
				$case_ok = $case_ok && str_contains( $message, '不符' ) && ! str_contains( $message, '暫時無法確認' )
					&& D4::logged( 'error', '不是這張單' ) && ! D4::logged( 'warning', '' );
			}
			$ok = $ok && $case_ok;
			$notes[] = $case . '=' . ( $case_ok ? 'ok' : 'bad' );
		}
		$check( 'D4-R02f 查詢回包沒帶商店號＝暫時無法確認（warning）；帶了但不同＝不是這張單（error）；都回失敗', $ok, implode( ' ', $notes ) );
	} );

	// ── D4-R03 通知驗身分 ──────────────────────────────────────────────
	$notify_fixture = static function (): void {
		D4::reset();
		D4::order( 57, [ 'tracking_number' => 'L1' ] );
		D4::order( 58, [ 'gateway_trade_no' => 'PAY58' ] );
		D4::order( 60 );
		D4::order( 61 );
		D4::order( 62 );
		D4::order( 64 );
		D4::label( 9, 57, D4::grant( 57 ), 'P1' );
		D4::label( 10, 60, D4::grant( 60 ), 'YSL60T1700000000' );
		D4::label( 11, 61, D4::grant( 61 ), 'P61' );
		D4::label( 12, 62, D4::grant( 62 ), 'YSL62T1700000000' );
		D4::label( 13, 62, D4::grant( 62, 2 ), 'P62B' );
		D4::label( 14, 64, D4::grant( 64 ), 'YSL64T1700000000' );
		D4::$authority = [ '57:9' => 'current', '60:10' => 'current', '61:11' => 'current', '62:12' => 'stale', '62:13' => 'current', '64:14' => 'error' ];
	};

	$cell( 'D4-R03a 合法新號：更新那一張標籤並帶 label_id 推進', static function () use ( $check, $notify_fixture, $notify, $ok_200, $label_written, $advanced_with_label ): void {
		$notify_fixture();
		$response = $notify( [ 'MerchantOrderNo' => D4::grant( 57 ), 'TradeNo' => 'P1', 'LgsNo' => 'L1', 'RetId' => '4', 'RetString' => '配送中' ], 'r03a' );
		$check( 'D4-R03a 合法新號：更新那一張標籤並帶 label_id 推進', $ok_200( $response ) && $label_written( 9 ) && 1 === count( D4::$label_updates )
			&& '4' === D4::$labels[9]['status_code'] && $advanced_with_label( 57, 9, '4' ) && [] === D4::$order_updates );
	} );

	$cell( 'D4-R03b 可證舊號：舊外掛號＋藍新交易編號對得上那張單的標籤，更新該標籤', static function () use ( $check, $notify_fixture, $notify, $label_written, $advanced_with_label ): void {
		$notify_fixture();
		$notify( [ 'MerchantOrderNo' => 'YSL61T1700000000', 'TradeNo' => 'P61', 'RetId' => '5' ], 'r03b-1' );
		$with_trade = $label_written( 11 ) && 1 === count( D4::$label_updates ) && $advanced_with_label( 61, 11, '5' );
		$notify_fixture();
		$notify( [ 'MerchantOrderNo' => 'YSL60T1700000000', 'RetId' => '5' ], 'r03b-2' );
		$fallback = $label_written( 10 ) && 1 === count( D4::$label_updates ) && $advanced_with_label( 60, 10, '5' );
		$check( 'D4-R03b 可證舊號：舊外掛號＋藍新交易編號對得上那張單的標籤，更新該標籤', $with_trade && $fallback,
			sprintf( 'with_trade=%s fallback=%s', var_export( $with_trade, true ), var_export( $fallback, true ) ) );
	} );

	$negatives = [
		'D4-R03c 錯商店號（剛好等於訂單追蹤碼）' => [ 'MerchantOrderNo' => 'L1', 'TradeNo' => 'P1', 'RetId' => '6' ],
		'D4-R03d 拿藍新交易編號當商店號'       => [ 'MerchantOrderNo' => 'P1', 'RetId' => '6' ],
		'D4-R03e 新號對了但交易編號不同'       => [ 'MerchantOrderNo' => 'GRANT57', 'TradeNo' => 'P9', 'RetId' => '6' ],
		'D4-R03f 舊標籤（同單已有較新的標籤）' => [ 'MerchantOrderNo' => 'YSL62T1700000000', 'RetId' => '6' ],
		'D4-R03g 只有付款序號'                 => [ 'MerchantOrderNo' => 'PAY58', 'RetId' => '6' ],
		'D4-R03h 只有本地訂單 ID'              => [ 'MerchantOrderNo' => 'YSL57T1799999999', 'RetId' => '6' ],
	];
	foreach ( $negatives as $label => $data ) {
		$cell( $label . '：0 筆寫入、不推進', static function () use ( $check, $label, $data, $notify_fixture, $notify, $ok_200 ): void {
			$notify_fixture();
			if ( 'GRANT57' === $data['MerchantOrderNo'] ) {
				$data['MerchantOrderNo'] = D4::grant( 57 );
			}
			$response = $notify( $data, 'neg-' . md5( $label ) );
			// X-1：舊標籤的通知交 Core 守門記成 stale_label 拒絕紀錄（不算推進）；其他身分不符的連 Core 都不問。
			$blocked = str_starts_with( $label, 'D4-R03f' ) ? [ [ 62, 'in_transit', 'stale_label', 12 ] ] : [];
			$check( $label . '：0 筆寫入、不推進', $ok_200( $response ) && D4::no_writes() && $blocked === D4::$blocked,
				sprintf( 'label_updates=%d advances=%d order_updates=%d blocked=%s', count( D4::$label_updates ), count( D4::$advances ), count( D4::$order_updates ), json_encode( D4::$blocked ) ) );
		} );
	}

	$cell( 'D4-R03i 權威暫不可讀與真正不相干分流（前者 error、後者只記找不到），都 0 寫入', static function () use ( $check, $notify_fixture, $notify ): void {
		$notify_fixture();
		// X-1 起權威讀不到回 500（可重送），真正不相干回 200（永久結果）。
		$a = $notify( [ 'MerchantOrderNo' => 'YSL64T1700000000', 'RetId' => '6' ], 'r03i-a' );
		$authority_error = 500 === $a->get_status() && D4::no_writes() && D4::logged( 'error', '權威' );
		$notify_fixture();
		$b = $notify( [ 'MerchantOrderNo' => 'YSLFFFFFFFFFFFFFFFF0', 'TradeNo' => 'PX', 'RetId' => '6' ], 'r03i-b' );
		$unrelated = 200 === $b->get_status() && D4::no_writes() && D4::logged( 'warning', 'not found' ) && ! D4::logged( 'error', '權威' );
		$check( 'D4-R03i 權威暫不可讀與真正不相干分流（前者 error、後者只記找不到），都 0 寫入', $authority_error && $unrelated,
			sprintf( 'authority_error=%s unrelated=%s', var_export( $authority_error, true ), var_export( $unrelated, true ) ) );
	} );

	$cell( 'D4-R03j 同一商店號對到兩張標籤：寧可不寫、記撞號', static function () use ( $check, $notify_fixture, $notify ): void {
		$notify_fixture();
		$dup = D4::grant( 70 );
		D4::order( 70 );
		D4::order( 71 );
		D4::label( 20, 70, $dup, 'P70' );
		D4::label( 21, 71, $dup, 'P71' );
		D4::$authority['70:20'] = 'current';
		D4::$authority['71:21'] = 'current';
		$notify( [ 'MerchantOrderNo' => $dup, 'RetId' => '6' ], 'r03j' );
		$check( 'D4-R03j 同一商店號對到兩張標籤：寧可不寫、記撞號', D4::no_writes() && D4::logged( 'error', '撞號' ) );
	} );

	// X-1 改寫：原本「標籤寫入讀回不符就不推進」；照 3e6cb47 改成先推進物流流程、再條件式寫標籤，寫不進去回 500 讓藍新重送，
	// 重送時 Core 冪等（同狀態）、標籤補寫並記處理標記（v1014_x1 的 A2）。
	$cell( 'D4-R03k 標籤寫入失敗：回 500 讓藍新重送、標籤沒寫成、記 error', static function () use ( $check, $notify_fixture, $notify ): void {
		$notify_fixture();
		D4::$fail_label_update = true;
		$response = $notify( [ 'MerchantOrderNo' => D4::grant( 57 ), 'TradeNo' => 'P1', 'RetId' => '4' ], 'r03k' );
		$check( 'D4-R03k 標籤寫入失敗：回 500 讓藍新重送、標籤沒寫成、記 error', 500 === $response->get_status() && [] === D4::$label_updates
			&& 1 === count( D4::$advances ) && [] === D4::$order_updates && D4::logged( 'error', 'label update failed' ),
			sprintf( 'status=%d label_updates=%d advances=%d', $response->get_status(), count( D4::$label_updates ), count( D4::$advances ) ) );
	} );

	$cell( 'D4-R03l 號碼對到的標籤不是藍新物流方式：0 筆寫入、記綁定不符', static function () use ( $check, $notify_fixture, $notify ): void {
		$notify_fixture();
		D4::order( 72 );
		D4::label( 22, 72, D4::grant( 72 ), 'P72', [ 'shipping_method' => 'ys_ec_payuni_ship_711' ] );
		D4::$authority['72:22'] = 'current';
		$notify( [ 'MerchantOrderNo' => D4::grant( 72 ), 'TradeNo' => 'P72', 'RetId' => '4' ], 'r03l' );
		$check( 'D4-R03l 號碼對到的標籤不是藍新物流方式：0 筆寫入、記綁定不符', D4::no_writes() && D4::logged( 'error', '綁定不符' ) );
	} );

	$cell( 'D4-R03m 查到標籤後、拿到序列化前標籤被改到別張訂單：序列化內重核不符，0 筆寫入', static function () use ( $check, $notify_fixture, $notify ): void {
		$notify_fixture();
		D4::$before_serialized = static function ( int $order_id ): void {
			D4::$labels[9]['order_id'] = 58;
		};
		$response = $notify( [ 'MerchantOrderNo' => D4::grant( 57 ), 'TradeNo' => 'P1', 'RetId' => '4' ], 'r03m' );
		// X-1 起回 500（可重送），原本回 200。
		$check( 'D4-R03m 查到標籤後、拿到序列化前標籤被改到別張訂單：序列化內重核不符，0 筆寫入', 500 === $response->get_status() && D4::no_writes() && D4::logged( 'error', '序列化' ),
			sprintf( 'status=%d label_updates=%d advances=%d', $response->get_status(), count( D4::$label_updates ), count( D4::$advances ) ) );
	} );

	// ── D4-R04 遠端已受理但回應遺失 ───────────────────────────────────
	$cell( 'D4-R04 遠端已受理但回應遺失：只送一次、用授權號、不判明確拒絕；之後同號通知不動任何單', static function () use ( $check, $requester, $order_data, $notify ): void {
		D4::reset();
		D4::order( 57, [ 'tracking_number' => 'L1' ] );
		D4::order( 59 );
		D4::label( 15, 59, D4::grant( 59 ), 'P59' );
		D4::$authority['59:15'] = 'current';
		$grant = D4::grant( 57 );
		D4::$create_response = [ 'success' => false, 'data' => null, 'message' => 'cURL error 28: Operation timed out', 'status' => 'HTTP_ERROR', 'raw' => null ];
		$result = $requester()->create_order( $order_data( 57, $grant ) );
		$sent = D4::calls( 'create' );
		$send_ok = 1 === count( $sent ) && $grant === ( $sent[0][1]['MerchantOrderNo'] ?? null )
			&& true !== ( $result['success'] ?? null ) && 'provider_failed' !== ( $result['outcome'] ?? null );
		// Core 判結果不明、不落標籤；藍新稍後送來這個號的通知。
		$notify( [ 'MerchantOrderNo' => $grant, 'TradeNo' => 'P57LATE', 'RetId' => '1' ], 'r04' );
		$check( 'D4-R04 遠端已受理但回應遺失：只送一次、用授權號、不判明確拒絕；之後同號通知不動任何單', $send_ok && D4::no_writes(),
			'送出 ' . json_encode( $sent[0][1]['MerchantOrderNo'] ?? null ) . '，授權 ' . $grant );
	} );

	// ── D4-R05 取消／相容 ─────────────────────────────────────────────
	$cell( 'D4-R05a 取消：回「不支援」、0 次外送', static function () use ( $check, $requester, $query_context ): void {
		D4::reset();
		$result = $requester()->cancel_order( $query_context( 9, 57, D4::grant( 57 ), 'P1' ) + [ 'cvs_payment_no' => '', 'cvs_validation_no' => '' ] );
		$check( 'D4-R05a 取消：回「不支援」、0 次外送', is_array( $result ) && 'unsupported' === ( $result['outcome'] ?? null ) && 0 === D4::external_calls() );
	} );

	$cell( 'D4-R05b 介面接得住 Core 3.0.2 的呼叫形狀（query 帶 context、列印帶 context、取消帶陣列）', static function () use ( $check ): void {
		$class = new \ReflectionClass( YSNewebpayShippingRequester::class );
		$query = $class->getMethod( 'query_status' )->getParameters();
		$print = $class->getMethod( 'get_print_url' )->getParameters();
		$cancel = $class->getMethod( 'cancel_order' )->getParameters();
		$type = static fn( \ReflectionParameter $p ): string => (string) $p->getType();
		$ok = 2 === count( $query ) && 'array' === $type( $query[1] ) && $query[1]->isOptional()
			&& 2 === count( $print ) && 'array' === $type( $print[1] ) && $print[1]->isOptional()
			&& 1 === count( $cancel ) && 'array' === $type( $cancel[0] )
			&& $class->hasMethod( 'preflight' );
		$check( 'D4-R05b 介面接得住 Core 3.0.2 的呼叫形狀（query 帶 context、列印帶 context、取消帶陣列）', $ok );
	} );

	// ── D4-R06／R07 最低 Core 3.0.2：執行期擋 ─────────────────────────
	$cell( 'D4-R06 YS CART 低於 3.0.2 或缺物流權威介面：preflight 擲例外、create_order 0 次外送並回明確失敗；缺介面時貨態通知 0 寫入', static function () use ( $check, $root ): void {
		$ok = true;
		$notes = [];
		foreach ( [ 'version_3_0_1' => [ '--core-version=3.0.1', '--cell=core-min' ], 'no_label_authority' => [ '--cell=core-min-api' ], 'only_label_authority_missing' => [ '--cell=core-no-lca' ] ] as $case => $args ) {
			$command = array_merge( [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', __FILE__, '--root=' . $root ], $args );
			$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
			$out = stream_get_contents( $pipes[1] );
			stream_get_contents( $pipes[2] );
			proc_close( $process );
			$case_ok = str_contains( (string) $out, 'CORE-MIN-OK' );
			$ok = $ok && $case_ok;
			$notes[] = $case . '=' . trim( (string) $out );
		}
		$check( 'D4-R06 YS CART 低於 3.0.2 或缺物流權威介面：preflight 擲例外、create_order 0 次外送並回明確失敗；缺介面時貨態通知 0 寫入', $ok, implode( '；', $notes ) );
	} );

	$cell( 'D4-R07 管理員通知：物流介面不足也提示，文字講到藍新物流不建單', static function () use ( $check, $root ): void {
		$main = (string) file_get_contents( $root . '/ys-cart-newebpay.php' );
		// 通知的觸發條件要包含物流的 core_ready()（只出現在註解裡不算）。
		$gate = 1 === preg_match( '/if \( ! \\\\YangSheep\\\\YSCartNewebpay\\\\Gateway\\\\Newebpay\\\\YSNewebpayPaymentAttempt::core_ready\(\)\s*\|\| ! \\\\YangSheep\\\\YSCartNewebpay\\\\Shipping\\\\Newebpay\\\\YSNewebpayShippingRequester::core_ready\(\) \) \{/', $main );
		$ok = $gate && str_contains( $main, '藍新物流不會向藍新建立物流單' );
		$check( 'D4-R07 管理員通知：物流介面不足也提示，文字講到藍新物流不建單', $ok );
	} );

	// ── D4-R08（J-05）：Core 有入站 permission 層時，物流 Notify 不再自己做第二層限流 ──
	$cell( 'D4-R08 已驗章物流通知不扣備援桶，僅在無 Core 入站介面且失驗時限流', static function () use ( $check, $notify_fixture, $notify, $ok_200, $label_written, $root ): void {
		$notify_fixture();
		D4::$rate_block = true;
		$response = $notify( [ 'MerchantOrderNo' => D4::grant( 57 ), 'TradeNo' => 'P1', 'LgsNo' => 'L1', 'RetId' => '4', 'RetString' => '配送中' ], 'r08' );
		$current  = class_exists( \YangSheep\Ecommerce\Security\YSInboundPermission::class ) && $ok_200( $response ) && $label_written( 9 ) && [] === D4::$rate_calls;
		$command  = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', __FILE__, '--root=' . $root, '--cell=old-core-rate' ];
		$process  = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$out      = stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		proc_close( $process );
		$check( 'D4-R08 已驗章物流通知不扣備援桶，僅在無 Core 入站介面且失驗時限流', $current && str_contains( (string) $out, 'OLD-RATE-OK' ),
			sprintf( 'status=%d rate_calls=%s old_core=%s', $response->get_status(), json_encode( D4::$rate_calls ), trim( (string) $out ) ) );
	} );

	echo "REGRESSION v1014_d4_logistics_merchant_no_contract PASS={$pass} FAIL={$fail}" . PHP_EOL;
	exit( 0 === $fail ? 0 : 1 );
}
