<?php
/**
 * 藍新物流通知離線夾具。
 *
 * 移植自 fix/ship-cancel-terminal-guard-1122（3e6cb47）的 tests/Support/shipping-notify-fixture.php，改成本分支的物流單身分（D4）：
 * 找物流單用 merchant_trade_no（新號，1.1.3 起讀 20 列，之前兩列）或舊外掛號 YSL{訂單ID}T{秒} 的 provider_trade_no（兩列）；
 * 不支援依訂單付款欄或追蹤碼找訂單（D4 不退回，查到這種 SQL 直接丟例外）。
 *
 * 三種模式（--mode）：
 * - stub：物流管線用 shipping-pipeline-stub.php，照核心語意（冪等、轉換驗證、未落盤回 persisted=false、兩段式發 hook、
 *   依 event_id 找回、物流單守門），寫入時做 CAS。訂單替身沒有 compare_and_set_shipping_status，代表核心 3.0.2 之前的 hook 語意。
 * - core：載入 --core=<核心匯出> 的 YSShippingPipelineState、YSCarrierAdapter、YSShippingPipelineService 原始碼。
 *   訂單、物流單列、日誌、hook、物流權威仍是記憶體替身。核心 YSOrder.php 有 compare_and_set_shipping_status 時，訂單替身也提供。
 * - legacy：不定義物流管線類別與物流權威類別，代表 YS CART 3.0.2 之前。
 * - partial：同 stub，但物流權威替身有 with_order_serialization／label_callback_authority、沒有 newest_active_label_id，
 *   代表「只有部分 3.0.2 介面」的 YS CART（介面不在要有退路，不可變成致命錯誤）。
 * 沒給 --mode 時：有 --core 就是 core，否則 stub。
 *
 * 不連 DB、不連藍新、不碰站台。
 */

declare( strict_types = 1 );

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$ship_options                  = getopt( '', [ 'root:', 'core:', 'mode:' ] );
	$GLOBALS['ship_core_root']     = rtrim( (string) ( $ship_options['core'] ?? '' ), '/\\' );
	$GLOBALS['ship_plugin_root']   = rtrim( (string) ( $ship_options['root'] ?? dirname( __DIR__, 2 ) ), '/\\' );
	$GLOBALS['ship_mode_given']    = array_key_exists( 'mode', $ship_options );
	$GLOBALS['ship_mode']          = (string) ( $ship_options['mode'] ?? ( '' !== $GLOBALS['ship_core_root'] ? 'core' : 'stub' ) );
	if ( ! in_array( $GLOBALS['ship_mode'], [ 'stub', 'core', 'legacy', 'partial' ], true ) || ( 'core' === $GLOBALS['ship_mode'] && '' === $GLOBALS['ship_core_root'] ) ) {
		fwrite( STDERR, "usage: --mode=stub|core|legacy|partial（core 要 --core=<核心匯出>）\n" );
		exit( 2 );
	}
	$GLOBALS['ship_legacy_core']   = 'legacy' === $GLOBALS['ship_mode'];
	$ship_core_order_file          = $GLOBALS['ship_core_root'] . '/src/Models/YSOrder.php';
	$GLOBALS['ship_core_cas']      = 'core' === $GLOBALS['ship_mode'] && is_file( $ship_core_order_file )
		&& str_contains( (string) file_get_contents( $ship_core_order_file ), 'function compare_and_set_shipping_status(' );
	$ship_authority_file           = $GLOBALS['ship_core_root'] . '/src/Services/Shipping/YSShippingDispatchAuthority.php';
	$GLOBALS['ship_callback_guard'] = 'stub' === $GLOBALS['ship_mode']
		|| ( 'core' === $GLOBALS['ship_mode'] && is_file( $ship_authority_file ) && str_contains( (string) file_get_contents( $ship_authority_file ), 'function label_callback_authority(' ) );

	final class ShipFixture {
		public static bool $valid = true;
		public static array $decoded = [];
		public static ?array $label = null;
		/** 其他物流單列（只參與查詢，用來做撞號）；寫入只寫 $label。 */
		public static array $other_labels = [];
		public static array $order = [];
		public static bool $order_missing = false;
		/** 找物流單列的查詢失敗（get_results 回 null 並留下 last_error）；legacy 那個只算舊外掛號的第二道查詢。 */
		public static int $label_lookup_errors = 0;
		public static int $legacy_lookup_errors = 0;
		/** 物流單列 UPDATE：回 false 的次數。 */
		public static int $label_write_failures = 0;
		/** 訂單 update：回 false、丟例外的次數。 */
		public static int $order_write_failures = 0;
		public static int $order_write_throws = 0;
		/** 單次掛鉤：在第一份請求寫物流單列／寫訂單「之前」送進第二份請求。 */
		public static ?\Closure $on_label_write = null;
		public static ?\Closure $on_order_write = null;
		/**
		 * 單次掛鉤：物流單列 UPDATE 落盤「之後」、訂單 CAS 落盤「之後」、hook 的 do_action 記下之後。
		 * 可以送進第二份請求，或丟例外模擬行程在這一刻中止（寫入已落盤、呼叫端收不到結果）。
		 */
		public static ?\Closure $after_label_write = null;
		public static ?\Closure $after_order_write = null;
		public static ?\Closure $on_hook = null;
		/** 單次掛鉤：拿到訂單序列化之後、執行內層之前（模擬排在前面的取消或改單）。 */
		public static ?\Closure $on_serialized = null;
		/** YSOrder::find() 因資料庫錯誤回 null 的次數（照核心：連 null 也進請求快取）。 */
		public static int $order_find_errors = 0;
		/** 可在指定的未快取訂單讀取注入故障或模擬已落盤的並行變更。 */
		public static ?\Closure $on_order_find = null;
		/** 核心 3.0.2 只改 shipping_status_detail 的 CAS（把 hook 標成 published）次數；不算在 order_writes 裡。 */
		public static int $hook_marks = 0;
		/** stub 模式預排的管線回傳（格式異常、核心讀不到訂單等）。 */
		public static array $pipeline_results = [];
		public static int $label_writes = 0;
		public static int $order_writes = 0;
		/** 只改訂單物流單號（tracking_number）的寫入次數，不算在 order_writes 裡；$number_write_failures 是回 false 的次數。 */
		public static int $number_writes = 0;
		public static int $number_write_failures = 0;
		public static int $label_reads = 0;
		public static int $order_finds = 0;
		public static int $verify_calls = 0;
		public static int $replay_calls = 0;
		public static int $pipeline_calls = 0;
		public static array $pipeline_extra = [];
		public static string $callback_authority = 'current';
		public static ?int $active_label_id = 0;
		public static int $authority_calls = 0;
		public static bool $serialization_available = true;
		public static int $serialization_depth = 0;
		public static int $serialization_calls = 0;
		public static array $blocked_events = [];
		public static bool $blocked_write_available = true;
		public static array $replay_seen = [];
		public static array $hooks = [];
		public static array $logs = [];
		public static array $order_cache = [];

		public static function new_request(): void {
			self::$order_cache = [];
		}

		/** 外掛自己（newebpay_shipping 頻道）寫的指定等級筆數；核心管線自己的日誌不算。 */
		public static function plugin_logs( string $level, string $needle = '' ): int {
			return count( array_filter( self::$logs, static fn( array $log ): bool => $level === $log['level'] && 'newebpay_shipping' === $log['channel'] && ( '' === $needle || str_contains( (string) $log['message'], $needle ) ) ) );
		}

		public static function warnings( string $needle = '' ): int {
			return self::plugin_logs( 'warning', $needle );
		}

		public static function label_detail(): array {
			$detail = json_decode( (string) ( self::$label['status_detail'] ?? '' ), true );
			return is_array( $detail ) ? $detail : [];
		}

		public static function order_history(): array {
			$detail = json_decode( (string) ( self::$order['shipping_status_detail'] ?? '' ), true );
			return is_array( $detail['history'] ?? null ) ? $detail['history'] : [];
		}

		/** 拒絕紀錄的種類（stub 與核心的記法不同）。 */
		public static function blocked_kinds(): array {
			return array_values( array_map( static fn( array $record ): string => is_array( $record[2] ?? null ) ? (string) ( $record[2]['meta']['blocked'] ?? '' ) : (string) ( $record[2] ?? '' ), self::$blocked_events ) );
		}

		/** 查詢能看到的物流單列（新到舊）。 */
		public static function labels(): array {
			$rows = self::$other_labels;
			if ( null !== self::$label ) {
				$rows[] = self::$label;
			}
			usort( $rows, static fn( array $a, array $b ): int => (int) $b['id'] <=> (int) $a['id'] );
			return $rows;
		}
	}

	class WP_REST_Request {
		public function __construct( public string $body = '', public array $params = [] ) {}
		public function get_body(): string { return $this->body; }
		public function get_params(): array { return $this->params; }
		public function get_param( string $key ): mixed { return $this->params[ $key ] ?? null; }
	}
	class WP_REST_Response {
		public function __construct( private mixed $data, private int $status = 200 ) {}
		public function get_status(): int { return $this->status; }
		public function get_data(): mixed { return $this->data; }
	}
	function current_time( string $type ): string { return '2026-11-21 12:00:00'; }
	function sanitize_text_field( string $value ): string { return trim( $value ); }
	// YS CART 3.0.6 的物流狀態名稱走 __()。
	function __( string $text, string $domain = 'default' ): string { return $text; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
	function apply_filters( string $name, mixed $value, mixed ...$args ): mixed {
		if ( 'ys_ec_shipping_carrier_adapter' === $name && 'newebpay' === ( $args[0] ?? '' ) ) {
			return new \YangSheep\YSCartNewebpay\Services\Shipping\Adapters\YSNewebpayAdapter();
		}
		return $value;
	}
	function do_action( string $name, mixed ...$args ): void {
		if ( 'ys_ec_pipeline_state_advanced' === $name ) {
			ShipFixture::$hooks[] = [ 'order_id' => $args[0] ?? null, 'to' => $args[1] ?? null, 'from' => $args[2] ?? null, 'reason' => $args[3] ?? null, 'event_id' => $args[5] ?? '' ];
			if ( null !== ShipFixture::$on_hook ) { $hook = ShipFixture::$on_hook; ShipFixture::$on_hook = null; $hook(); }
		}
	}

	/** SQL 替身：保留原 SQL 與參數；物流單列 UPDATE 只在 status_detail 等於 WHERE 給的前像時才寫（CAS）。 */
	final class ShipWpdb {
		public string $prefix = 'wp_';
		public string $last_error = '';

		private const BY_MERCHANT = 'SELECT * FROM wp_ys_ec_shipping_labels WHERE merchant_trade_no = %s AND provider = %s ORDER BY id DESC LIMIT 20';
		private const BY_MERCHANT2 = 'SELECT * FROM wp_ys_ec_shipping_labels WHERE merchant_trade_no = %s AND provider = %s ORDER BY id DESC LIMIT 2';
		private const BY_LEGACY   = 'SELECT * FROM wp_ys_ec_shipping_labels WHERE order_id = %d AND provider = %s AND ( provider_trade_no = %s ) ORDER BY id DESC LIMIT 2';
		private const BY_LEGACY2  = 'SELECT * FROM wp_ys_ec_shipping_labels WHERE order_id = %d AND provider = %s AND ( provider_trade_no = %s OR provider_trade_no = %s ) ORDER BY id DESC LIMIT 2';

		public function prepare( string $sql, mixed ...$args ): string {
			return json_encode( [ 'sql' => $sql, 'args' => $args ], JSON_THROW_ON_ERROR );
		}

		public function get_results( string $prepared ): ?array {
			$this->last_error = '';
			$p    = json_decode( $prepared, true );
			$sql  = (string) ( $p['sql'] ?? $prepared );
			$args = (array) ( $p['args'] ?? [] );
			$by_merchant = in_array( $sql, [ self::BY_MERCHANT, self::BY_MERCHANT2 ], true );
			if ( ! $by_merchant && ! in_array( $sql, [ self::BY_LEGACY, self::BY_LEGACY2 ], true ) ) {
				throw new \RuntimeException( '不支援的物流單列查詢（D4 只認商店號或舊外掛號）：' . $sql );
			}
			++ShipFixture::$label_reads;
			if ( ShipFixture::$label_lookup_errors > 0 ) { --ShipFixture::$label_lookup_errors; $this->last_error = 'fixture label lookup failure'; return null; }
			if ( ! $by_merchant && ShipFixture::$legacy_lookup_errors > 0 ) { --ShipFixture::$legacy_lookup_errors; $this->last_error = 'fixture legacy label lookup failure'; return null; }
			$match = $by_merchant
				? static fn( array $l ): bool => (string) ( $l['merchant_trade_no'] ?? '' ) === (string) $args[0] && $l['provider'] === $args[1]
				: static fn( array $l ): bool => (int) $l['order_id'] === (int) $args[0] && $l['provider'] === $args[1] && in_array( (string) $l['provider_trade_no'], array_map( 'strval', array_slice( $args, 2 ) ), true );
			$rows = [];
			foreach ( ShipFixture::labels() as $label ) {
				if ( $match( $label ) ) {
					$rows[] = (object) $label;
				}
				if ( ( self::BY_MERCHANT === $sql ? 20 : 2 ) === count( $rows ) ) {
					break;
				}
			}
			return $rows;
		}

		public function get_row( string $prepared ): ?object {
			$this->last_error = '';
			$p   = json_decode( $prepared, true );
			$sql = (string) ( $p['sql'] ?? $prepared );
			$args = (array) ( $p['args'] ?? [] );
			if ( str_contains( $sql, 'shipping_labels' ) && preg_match( '/WHERE\s+id\s*=\s*%d/', $sql ) ) {
				++ShipFixture::$label_reads;
				if ( null === ShipFixture::$label ) { return null; }
				return (int) ShipFixture::$label['id'] === (int) ( $args[0] ?? 0 ) ? (object) ShipFixture::$label : null;
			}
			throw new \RuntimeException( '不支援的離線查詢（D4 不退回用訂單付款欄或追蹤碼找單）：' . $sql );
		}

		/** 舊程式的無條件寫入。 */
		public function update( string $table, array $data, array $where ): int|false {
			if ( ! str_contains( $table, 'shipping_labels' ) ) { throw new \RuntimeException( '不支援的離線 update：' . $table ); }
			return $this->apply_label_write( $data, null, false );
		}

		public function query( string $prepared ): int|false {
			$p = json_decode( $prepared, true );
			if ( ! is_array( $p ) || ! str_starts_with( (string) $p['sql'], 'UPDATE ' ) || ! str_contains( (string) $p['sql'], 'shipping_labels' ) ) {
				throw new \RuntimeException( '不支援的離線 SQL，不能冒充資料庫通過。' );
			}
			$sql  = (string) $p['sql'];
			$args = (array) $p['args'];
			$set  = (string) strstr( $sql, ' WHERE ', true );
			$where = (string) strstr( $sql, ' WHERE ' );
			preg_match_all( '/([a-z_]+)\s*=\s*%[sd]/', $set, $columns );
			$data = [];
			foreach ( $columns[1] as $i => $column ) { $data[ $column ] = $args[ $i ]; }
			$rest = array_slice( $args, count( $columns[1] ) );
			if ( ! preg_match( "/^ WHERE id = %d AND (status_detail IS NULL|CAST\\(status_detail AS BINARY\\) = CAST\\(%s AS BINARY\\))( AND is_cancelled = 0)?( AND status <> 'cancelled')?$/", $where, $m, PREG_UNMATCHED_AS_NULL ) ) {
				throw new \RuntimeException( '物流單列 UPDATE 必須以 id 與 status_detail 前像（逐位元組）為條件：' . $where );
			}
			if ( (int) ( $rest[0] ?? 0 ) !== (int) ( ShipFixture::$label['id'] ?? -1 ) ) { return 0; }
			$expected = 'status_detail IS NULL' === $m[1] ? null : (string) ( $rest[1] ?? '' );
			return $this->apply_label_write( $data, $expected, true, null !== $m[2], null !== $m[3] );
		}

		private function apply_label_write( array $data, ?string $expected, bool $cas, bool $check_cancel_flag = false, bool $check_cancel_status = false ): int|false {
			if ( null !== ShipFixture::$on_label_write ) { $hook = ShipFixture::$on_label_write; ShipFixture::$on_label_write = null; $hook(); }
			$this->last_error = '';
			if ( ShipFixture::$label_write_failures > 0 ) { --ShipFixture::$label_write_failures; $this->last_error = 'fixture label write failure'; return false; }
			if ( null === ShipFixture::$label ) { return 0; }
			if ( ( $check_cancel_flag && 0 !== (int) ( ShipFixture::$label['is_cancelled'] ?? 0 ) )
				|| ( $check_cancel_status && 'cancelled' === ShipFixture::$label['status'] ) ) { return 0; }
			if ( $cas && ( ShipFixture::$label['status_detail'] ?? null ) !== $expected ) { return 0; }
			foreach ( $data as $column => $value ) { ShipFixture::$label[ $column ] = $value; }
			++ShipFixture::$label_writes;
			if ( null !== ShipFixture::$after_label_write ) { $hook = ShipFixture::$after_label_write; ShipFixture::$after_label_write = null; $hook(); }
			return 1;
		}
	}
}

namespace YangSheep\Ecommerce\Models {
	/** 訂單替身共用的部分；實際的 YSOrder 在下面依核心版本二選一。 */
	abstract class YSOrderFixtureBase {
		public static function table(): string { return 'wp_ys_ec_orders'; }
		public static function forget( int $id ): void { unset( \ShipFixture::$order_cache[ $id ] ); }
		/** 照核心 find()：查詢前清掉 last_error；資料庫錯誤時回 null 並留下 last_error，null 也進請求快取。 */
		public static function find( int $id ): ?object {
			global $wpdb;
			++\ShipFixture::$order_finds;
			if ( array_key_exists( $id, \ShipFixture::$order_cache ) ) { return \ShipFixture::$order_cache[ $id ]; }
			if ( null !== \ShipFixture::$on_order_find ) { ( \ShipFixture::$on_order_find )(); }
			if ( \ShipFixture::$order_find_errors > 0 ) {
				--\ShipFixture::$order_find_errors;
				$wpdb->last_error = 'fixture order find failure';
				return \ShipFixture::$order_cache[ $id ] = null;
			}
			$wpdb->last_error = '';
			$found = ( \ShipFixture::$order_missing || (int) ( \ShipFixture::$order['id'] ?? 0 ) !== $id ) ? null : (object) \ShipFixture::$order;
			return \ShipFixture::$order_cache[ $id ] = $found;
		}
		/** 照核心 update()：回 bool；寫入前先跑單次掛鉤（同時到的第二份）。 */
		public static function update( int $id, array $data ): bool {
			if ( [ 'tracking_number' ] === array_keys( $data ) ) {
				if ( \ShipFixture::$number_write_failures > 0 ) { --\ShipFixture::$number_write_failures; return false; }
				\ShipFixture::$order['tracking_number'] = $data['tracking_number'];
				++\ShipFixture::$number_writes;
				self::forget( $id );
				return true;
			}
			return 'won' === self::write( $id, $data, null );
		}
		/** stub 管線用：$expected_status 不為 null 時做 CAS。回 won／lost／error。 */
		public static function write( int $id, array $data, ?string $expected_status ): string {
			if ( null !== \ShipFixture::$on_order_write ) { $hook = \ShipFixture::$on_order_write; \ShipFixture::$on_order_write = null; $hook(); }
			if ( \ShipFixture::$order_write_throws > 0 ) { --\ShipFixture::$order_write_throws; throw new \RuntimeException( 'fixture order write exception' ); }
			if ( \ShipFixture::$order_write_failures > 0 ) { --\ShipFixture::$order_write_failures; return 'error'; }
			if ( null !== $expected_status && (string) ( \ShipFixture::$order['shipping_status'] ?? '' ) !== $expected_status ) { return 'lost'; }
			foreach ( $data as $column => $value ) { \ShipFixture::$order[ $column ] = $value; }
			++\ShipFixture::$order_writes;
			self::forget( $id );
			return 'won';
		}
	}

	if ( $GLOBALS['ship_core_cas'] ) {
		/**
		 * 核心 3.0.2 起的 YSOrder：多了物流 pipeline 專用的 CAS。
		 * WHERE 帶 shipping_status 與 shipping_status_detail 的原值（null＝IS NULL），對得上才寫並自動帶 updated_at；
		 * 寫 1 列回 won、0 列回 lost、失敗或參數不合法回 error，寫完一律 forget。
		 */
		class YSOrder extends YSOrderFixtureBase {
			public const TRANSITION_WON   = 'won';
			public const TRANSITION_LOST  = 'lost';
			public const TRANSITION_ERROR = 'error';
			private const SHIPPING_CAS_COLUMNS = [ 'shipping_status', 'shipping_status_detail', 'shipping_updated_at' ];

			public static function compare_and_set_shipping_status( int $id, ?string $expected_status, ?string $expected_detail, array $data ): string {
				if ( $id <= 0 || [] === $data ) { return self::TRANSITION_ERROR; }
				foreach ( $data as $column => $value ) {
					if ( ! in_array( $column, self::SHIPPING_CAS_COLUMNS, true ) || ! is_string( $value ) ) { return self::TRANSITION_ERROR; }
				}
				if ( null !== \ShipFixture::$on_order_write ) { $hook = \ShipFixture::$on_order_write; \ShipFixture::$on_order_write = null; $hook(); }
				if ( \ShipFixture::$order_write_throws > 0 ) { --\ShipFixture::$order_write_throws; throw new \RuntimeException( 'fixture order write exception' ); }
				if ( \ShipFixture::$order_write_failures > 0 ) { --\ShipFixture::$order_write_failures; self::forget( $id ); return self::TRANSITION_ERROR; }
				$row = \ShipFixture::$order;
				if ( \ShipFixture::$order_missing || (int) ( $row['id'] ?? 0 ) !== $id
					|| ( $row['shipping_status'] ?? null ) !== $expected_status
					|| ( $row['shipping_status_detail'] ?? null ) !== $expected_detail ) {
					self::forget( $id );
					return self::TRANSITION_LOST;
				}
				$data['updated_at'] = current_time( 'mysql' );
				foreach ( $data as $column => $value ) { \ShipFixture::$order[ $column ] = $value; }
				if ( array_key_exists( 'shipping_status', $data ) ) {
					++\ShipFixture::$order_writes;
				} else {
					++\ShipFixture::$hook_marks;
				}
				self::forget( $id );
				if ( null !== \ShipFixture::$after_order_write ) { $hook = \ShipFixture::$after_order_write; \ShipFixture::$after_order_write = null; $hook(); }
				return self::TRANSITION_WON;
			}
		}
	} else {
		/** 核心 3.0.2 之前的 YSOrder：沒有 compare_and_set_shipping_status。 */
		class YSOrder extends YSOrderFixtureBase {}
	}
}

namespace YangSheep\Ecommerce\Handlers {
	class YSShippingHandler {
		public static function table(): string { return 'wp_ys_ec_shipping_labels'; }
	}
}

namespace YangSheep\Ecommerce\Shipping {
	class YSShippingRegistry {
		public static function get( string $id ): ?object {
			return new class() {
				public function get_type(): string { return 'cvs'; }
				public function get_provider(): string { return 'newebpay'; }
			};
		}
	}
}

namespace YangSheep\Ecommerce\Services\Shipping {
	if ( $GLOBALS['ship_callback_guard'] ) {
		final class YSShippingDispatchAuthority {
			public static function with_order_serialization( int $order_id, callable $work ): array {
				++\ShipFixture::$serialization_calls;
				if ( 7 !== $order_id || ! \ShipFixture::$serialization_available ) {
					return [ 'guard' => false, 'result' => null, 'serialization_release' => 'not_acquired' ];
				}
				++\ShipFixture::$serialization_depth;
				try {
					if ( null !== \ShipFixture::$on_serialized ) { $hook = \ShipFixture::$on_serialized; \ShipFixture::$on_serialized = null; $hook(); }
					return [ 'guard' => true, 'result' => $work(), 'serialization_release' => 'released' ];
				} finally {
					--\ShipFixture::$serialization_depth;
				}
			}

			/**
			 * 照核心：只看有沒有作廢中的嘗試列；舊式本機取消（只有物流單的 is_cancelled／status，沒有嘗試列）仍回 current。
			 * 測具用 $callback_authority 指定回傳值。第三個參數照核心是傳參考，帶回現行物流單。
			 */
			public static function label_callback_authority( int $order_id, int $label_id, ?int &$current_label_id = null ): string {
				if ( 0 === \ShipFixture::$serialization_depth || 7 !== $order_id || 3 !== $label_id ) {
					throw new \RuntimeException( '物流單身分判定不在同一張訂單的序列化鎖內。' );
				}
				$current_label_id = 'current' === \ShipFixture::$callback_authority ? $label_id : \ShipFixture::$active_label_id;
				++\ShipFixture::$authority_calls;
				return \ShipFixture::$callback_authority;
			}

			/** 照核心：不含已取消（is_cancelled=1 或 status='cancelled'）的最新物流單；$active_label_id=0 時由夾具的物流單決定。 */
			public static function newest_active_label_id( int $order_id ): ?int {
				if ( 0 === \ShipFixture::$serialization_depth || 7 !== $order_id ) {
					throw new \RuntimeException( '有效物流單查詢不在同一張訂單的序列化鎖內。' );
				}
				if ( 0 === \ShipFixture::$active_label_id && null !== \ShipFixture::$label
					&& 0 === (int) \ShipFixture::$label['is_cancelled'] && 'cancelled' !== \ShipFixture::$label['status'] ) {
					return (int) \ShipFixture::$label['id'];
				}
				return \ShipFixture::$active_label_id;
			}
		}
	} elseif ( 'partial' === $GLOBALS['ship_mode'] ) {
		/** 只有部分介面的物流權威：沒有 newest_active_label_id()。外掛呼叫到就是 Error（未定義方法）。 */
		final class YSShippingDispatchAuthority {
			public static function with_order_serialization( int $order_id, callable $work ): array {
				++\ShipFixture::$serialization_calls;
				return [ 'guard' => true, 'result' => $work(), 'serialization_release' => 'released' ];
			}
			public static function label_callback_authority( int $order_id, int $label_id ): string {
				++\ShipFixture::$authority_calls;
				return \ShipFixture::$callback_authority;
			}
		}
	}
}

namespace YangSheep\Ecommerce\Admin {
	final class YSOrderAdmin {
		public static function log_order_event_once( int $order_id, string $event_type, string $key, array $event ): bool {
			if ( ! \ShipFixture::$blocked_write_available ) {
				return false;
			}
			\ShipFixture::$blocked_events[ $key ] ??= [ $order_id, $event_type, $event ];
			return true;
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	class YSLogger {
		public static function error( mixed ...$args ): void { self::record( 'error', $args ); }
		public static function warning( mixed ...$args ): void { self::record( 'warning', $args ); }
		public static function info( mixed ...$args ): void { self::record( 'info', $args ); }
		private static function record( string $level, array $args ): void {
			\ShipFixture::$logs[] = [ 'level' => $level, 'channel' => $args[0] ?? '', 'message' => $args[1] ?? '', 'context' => $args[2] ?? [] ];
		}
	}
}

namespace YangSheep\Ecommerce\Security {
	class YSWebhookGuard {
		public static function verify_ip( string $context ): bool { return true; }
		/** 照舊核心：同一簽章在 TTL 內第二次來就回 false（記住鍵）。$replay_seen 清空＝TTL 過了。 */
		public static function check_replay( string $context, string $signature, int $ttl ): bool {
			++\ShipFixture::$replay_calls;
			$key = $context . '|' . $signature;
			if ( isset( \ShipFixture::$replay_seen[ $key ] ) ) { return false; }
			\ShipFixture::$replay_seen[ $key ] = true;
			return true;
		}
	}
	class YSRateLimiter {
		public static function check( mixed ...$args ): bool { return true; }
	}
}

namespace YangSheep\YSCartNewebpay\Logistics\Newebpay {
	class YSNewebpayLogisticsClient {
		public function verify_and_decode_callback( array $params ): ?array {
			++\ShipFixture::$verify_calls;
			return \ShipFixture::$valid ? \ShipFixture::$decoded : null;
		}
	}
}

namespace {
	$ship_core = $GLOBALS['ship_core_root'];
	$ship_root = $GLOBALS['ship_plugin_root'];
	if ( 'core' === $GLOBALS['ship_mode'] ) {
		foreach ( [ 'Enums/YSShippingPipelineState.php', 'Services/Shipping/YSCarrierAdapter.php', 'Services/Shipping/YSShippingPipelineService.php' ] as $rel ) {
			require_once $ship_core . '/src/' . $rel;
		}
	} else {
		require_once __DIR__ . '/shipping-pipeline-stub.php';
	}
	require_once $ship_root . '/src/Services/Shipping/Adapters/YSNewebpayAdapter.php';
	if ( is_file( $ship_root . '/src/Api/YSNewebpayInboundPolicy.php' ) ) {
		require_once $ship_root . '/src/Api/YSNewebpayInboundPolicy.php';
	}
	require_once $ship_root . '/src/Api/YSNewebpayShippingNotifyController.php';
}
