<?php
/**
 * D5 第一層先紅測具：藍新商店訂單編號（MerchantOrderNo）與 YS CART 付款嘗試的歸屬（M1–M7）。
 *
 * 執行外掛真碼（金流閘道、回呼控制器、回呼處理、對帳器、Plugin 掛鉤）加 YS CART 真的
 * YSPaymentAttempt、YSPaymentDispatch、YSPaymentDetailStore、YSPaymentDetailResult、
 * YSOrderStatusSets；重付歸檔鍵用 YSCheckoutHandler 的私有規則（反射呼叫）。資料庫是程序內
 * 假 $wpdb，只接受 Core 與外掛實際送出的 SQL 形狀。Core lifecycle 是替身：它在最新明細與
 * 訂單列上執行外掛交進來的守衛，守衛回否就不轉狀態並回 outcome＝'stale'（同 Core OUTCOME_STALE）。
 * R7b、R7c 模擬回呼處理途中顧客重付（外掛寫入前、Core 轉狀態前各一格）。
 *
 * 用法：
 *   php -n -d sys_temp_dir=G:/tmp tests/regression/v1014_d5_payment_attempt_binding_contract.php --core=<YS CART 根目錄> [--root=<外掛根目錄>]
 * 沒給 --core 時印 SKIP 並以 0 結束。R19、R20 是第二層（號碼格式），本版不修，印 XFAIL 不計入失敗。
 */

declare( strict_types = 1 );

namespace {
	final class D5Redirect extends \RuntimeException {}

	final class D5Query {
		public function __construct( public string $sql, public array $args ) {}
	}

	final class D5 {
		public const ID     = 57;
		public const OLD    = 'YS57T1700000000';
		public const NEW    = 'YS57T1700000500';
		public const CREDIT = 'ys_ec_newebpay_credit';
		public const ATM    = 'ys_ec_newebpay_atm';
		public const PAYUNI = 'ys_ec_payuni_credit';
		public const NOW    = '2026-12-02 12:00:00';

		public static array $orders = [];
		public static array $logs = [];
		public static array $events = [];
		public static array $event_keys = [];
		public static array $lifecycle = [];
		public static array $closed_paid_notices = [];
		public static array $decoded = [];
		/** true＝藍新驗章替身回 null（簽章不對）。 */
		public static bool $verify_fail = false;
		/** 藍新的付款方式開關（供應商、付款能力、方式任一層關掉時，閘道讀到的都是關）。 */
		public static bool $methods_on = true;
		public static bool $provider_on = true;
		public static array $filters = [];
		public static array $actions = [];
		public static array $mpg_calls = [];
		public static array $query_calls = [];
		public static array $sql = [];
		public static array $order_updates = [];
		/** @var callable|null */
		public static $on_build_form = null;
		/** @var callable|null */
		public static $before_update = null;
		/** @var callable|null 在 lifecycle 替身讀單之前執行一次（模擬外掛寫入後、Core 轉狀態前的並行寫入）。 */
		public static $before_lifecycle = null;
		/**
		 * 資料庫比較語意替身：
		 *   'fixture'：原本的程序內語意（逐位元組比、命中就回 1 列）。
		 *   'mysql'：MySQL 8.4 原生 JSON 欄。存進去的值會被正規化（鍵依長度再位元組排序、冒號與逗號後加空白），
		 *            讀出來是正規化後的文字；欄位直接和字串參數用 = 比時，字串被當成 JSON 字串純量，
		 *            與 JSON 物件或陣列永遠不等；CAST(… AS BINARY) 兩邊比的是正規化後文字的位元組。
		 *   'mariadb'：MariaDB 的 JSON 是 LONGTEXT 別名（utf8mb4_bin），原樣存、原樣讀，= 與 CAST(… AS BINARY) 都逐位元組比。
		 * 兩種引擎的 UPDATE 都回「實際有改到的列數」（值與原值相同回 0）。
		 */
		public static string $engine = 'fixture';
		public static array $plugin_predicates = [];
		public static array $refund_calls = [];
		/** 站台 option（收款待核收件匣）、寄信、replay 保留與 Core lifecycle 指定結果。 */
		public static array $options = [];
		public static bool $add_option_fail = false;
		public static array $mails = [];
		public static array $core_mails = [];
		public static bool $core_mail_result = true;
		/**
		 * @var array<string,array<string,string>> context → signature → 'reserved'｜'committed'
		 * 與 Core 相同：check_replay 與 reserve 用同一把鍵（check_replay＝reserve＋立刻 commit）。
		 */
		public static array $replay = [];
		/** @var list<string> 外掛呼叫過的重放介面（'方法:context'）。J-01 起付款回呼不設重放鍵，這裡應一直是空的。 */
		public static array $guard_calls = [];
		/** @var list<string> YSRateLimiter::check 被呼叫的 action；$rate_block＝true 時替身回「超過」。 */
		public static array $rate_calls = [];
		public static bool $rate_block = false;
		/** @var list<string> 下一次 lifecycle 呼叫依序取用：'lost'｜'error'｜'rejected'｜'no_outcome'｜'throw' */
		public static array $lifecycle_force = [];
		/** @var list<int> YSOrder::find 對這些 ID 模擬資料庫錯誤（回 null 並設 last_error）。 */
		public static array $find_fail = [];
		/** 舊格式號碼的查找欄查詢模擬資料庫錯誤（回空陣列並設 last_error）。 */
		public static bool $lookup_error = false;
		/**
		 * 已結束的訂單收到已付款時，lifecycle 替身是否像 Core 3.0.2 一樣認領「已通知」並寄「已結束的訂單收到付款」
		 * （false＝Core 沒寄，例如範本不存在或金額不符）。
		 */
		public static bool $core_closed_claim = true;
		/**
		 * J-07：option 替身切到 WordPress 語意。false（預設）時
		 * get_option／add_option／update_option 與原本相同。開啟後：每個「行程」（$wp_pid）各有值快取與 notoptions；
		 * add_option 只在 notoptions 沒有這個名字時才先查是否存在，之後是 INSERT … ON DUPLICATE KEY UPDATE
		 * （新列、舊列改值回 true；舊列同值回 false、不清 notoptions）；$wp_race 在存在檢查之後、寫入之前跑一次（另一個行程在空檔做的事）。
		 */
		public static bool $wp_semantics = false;
		public static int $wp_pid = 0;
		/** @var array<int,array{values?:array<string,mixed>,notoptions?:array<string,bool>}> */
		public static array $wp_cache = [];
		/** @var callable|null */
		public static $wp_race = null;
		/** options 表直查（收件匣確認紀錄在不在）模擬資料庫錯誤（回 null 並設 last_error）。 */
		public static bool $option_read_error = false;
		/** 舊格式號碼查找欄的 prepare() 回空字串（真 wpdb 的 get_results 遇到空查詢回 null、不設 last_error）。 */
		public static bool $prepare_empty = false;
		/** 舊格式號碼查找欄的 get_results() 丟例外。 */
		public static bool $lookup_throw = false;
		/** @var list<int> YSOrder::find 對這些 ID 丟例外。 */
		public static array $find_throw = [];
		/** 子程序 find-checked：Core 的 find_checked() 丟例外；回非預期形狀。 */
		public static bool $find_checked_throw = false;
		public static bool $find_checked_garbage = false;
		/** @var list<int> 呼叫過 YSOrder::find／find_checked 的訂單 ID（依序）。 */
		public static array $find_calls = [];
		public static array $find_checked_calls = [];
		/** log_order_event_once 回 false、不寫入（例如 Core 的事件冪等欄位還沒就緒）。 */
		public static bool $event_fail = false;
		/** log_order_event_once 丟例外。 */
		public static bool $event_throw = false;
		/** @var callable|null 下一次 Core 讀單 SQL（core_select）之前執行一次（模擬帳本寫入讀到的列已換了嘗試）。 */
		public static $before_core_select = null;
		/** @var array<string,mixed> 子程序 no-email-api：YS CART 設定（只有子程序宣告 YSEcommerce 替身時才讀得到）。 */
		public static array $ec_settings = [];
		/**
		 * 1.1.0 ADD3（DEV 第 11b 步）：Core 3.0.2.1 站台實際的 wp_ys_ec_orders 欄位（DEV 證據 step11-diag-columns.txt 原樣，
		 * MySQL 8.4；沒有 payuni_mer_trade_no、shopline_reference_id 兩個查找欄）。D5::$schema 設成這份時，
		 * 每一句碰到 wp_ys_ec_orders 的 SQL 只要用到清單外的欄位，就照 MySQL 回 Unknown column（wpdb：last_error 有值、
		 * get_results 回空陣列、get_row 回 null、query 回 false）。
		 */
		public const DEV_3021_ORDER_COLUMNS = [ 'id', 'order_number', 'customer_id', 'user_id', 'status', 'subtotal', 'shipping_total', 'discount_total', 'credit_used', 'coupon_discount', 'tier_discount', 'total', 'currency', 'gateway_id', 'gateway_trade_no', 'payment_method', 'payment_detail', 'paid_at', 'shipping_method_id', 'shipping_provider', 'fulfillment_snapshot', 'billing_name', 'billing_phone', 'billing_email', 'billing_country', 'billing_postcode', 'billing_state', 'billing_city', 'billing_district', 'billing_address', 'billing_address2', 'shipping_name', 'shipping_phone', 'shipping_country', 'shipping_postcode', 'shipping_state', 'shipping_city', 'shipping_district', 'shipping_address', 'shipping_address2', 'cvs_store_id', 'cvs_store_name', 'cvs_store_addr', 'customer_note', 'admin_note', 'coupon_id', 'discount_ids', 'tracking_number', 'shipping_status', 'shipping_status_detail', 'shipping_updated_at', 'label_printed', 'refunded_amount', 'refunded_at', 'customer_ip', 'customer_ua', 'expires_at', 'subscription_period_key', 'created_at', 'updated_at', 'orderer_name', 'orderer_phone', 'orderer_email', 'invoice_type', 'invoice_buyer_type', 'invoice_carrier_type', 'invoice_carrier_id', 'invoice_tax_id', 'invoice_buyer_name', 'invoice_donate_code', 'printed_invoice_at', 'printed_shipping_at', 'status_event_seq', 'status_event_queue', 'status_event_pending', 'status_event_available_at', 'status_event_last_published', 'partition_contract_version', 'partition_key', 'partition_generation', 'partition_fingerprint', 'temperature_layer_key', 'temperature_layer_title_snapshot', 'temperature_layer_slug_snapshot', 'temperature_config_revision', 'temperature_layer_compatibility_digest', 'temperature_partition_epoch_digest', 'temperature_policy_digest' ];
		/** @var list<string>|null null＝不檢查欄位（原本的行為）。 */
		public static ?array $schema = null;
		/** @var list<string> 依 D5::$schema 判成 Unknown column 的欄位（依序）。 */
		public static array $schema_misses = [];

		/** D5::$schema 有設時，回這句 SQL 用到、但訂單表沒有的第一個欄位；沒有回 null。 */
		public static function unknown_order_column( string $sql ): ?string {
			if ( null === self::$schema || ! str_contains( $sql, 'wp_ys_ec_orders' ) ) {
				return null;
			}
			// 去掉字串常值（JSON 路徑、'cancelled' 之類）、佔位與表名，剩下的小寫識別字都當欄位。SQL 關鍵字與函式在這份測具一律大寫。
			$bare = (string) preg_replace( "/'(?:[^'\\\\]|\\\\.)*'/", ' ', $sql );
			$bare = (string) preg_replace( '/%[sdf]/', ' ', $bare );
			$bare = str_replace( 'wp_ys_ec_orders', ' ', $bare );
			preg_match_all( '/(?<![A-Za-z0-9_$.])[a-z_][a-z0-9_]*(?![A-Za-z0-9_(])/', $bare, $identifiers );
			foreach ( $identifiers[0] as $identifier ) {
				if ( ! in_array( $identifier, self::$schema, true ) ) {
					self::$schema_misses[] = $identifier;
					return $identifier;
				}
			}
			return null;
		}

		public static function reset(): void {
			self::$schema = null;
			self::$schema_misses = [];
			self::$methods_on = self::$provider_on = true;
			self::$options = [ 'admin_email' => 'owner@shop.test', 'blogname' => 'Fixture Shop' ];
			self::$add_option_fail = false;
			self::$wp_semantics = false;
			self::$wp_pid = 0;
			self::$wp_cache = [];
			self::$wp_race = null;
			self::$option_read_error = false;
			self::$mails = [];
			self::$core_mails = [];
			self::$core_mail_result = true;
			self::$replay = [];
			self::$guard_calls = [];
			self::$rate_calls = [];
			self::$rate_block = false;
			self::$lifecycle_force = [];
			self::$find_fail = [];
			self::$lookup_error = false;
			self::$core_closed_claim = true;
			self::$prepare_empty = false;
			self::$lookup_throw = false;
			self::$find_throw = [];
			self::$find_checked_throw = false;
			self::$find_checked_garbage = false;
			self::$find_calls = [];
			self::$find_checked_calls = [];
			self::$event_fail = false;
			self::$event_throw = false;
			self::$before_core_select = null;
			self::$ec_settings = [];
			if ( isset( $GLOBALS['wpdb'] ) ) {
				$GLOBALS['wpdb']->last_error = '';
				$GLOBALS['wpdb']->ready = true;
			}
			self::$orders = [];
			self::$logs = [];
			self::$events = [];
			self::$event_keys = [];
			self::$lifecycle = [];
			self::$closed_paid_notices = [];
			self::$decoded = [];
			self::$verify_fail = false;
			self::$actions = [];
			self::$mpg_calls = [];
			self::$query_calls = [];
			self::$sql = [];
			self::$order_updates = [];
			self::$on_build_form = null;
			self::$before_update = null;
			self::$before_lifecycle = null;
			self::$engine = 'fixture';
			self::$plugin_predicates = [];
			self::$refund_calls = [];
		}

		public static function detail( int $id ): array {
			$raw = self::$orders[ $id ]['payment_detail'] ?? null;
			$decoded = null === $raw ? [] : json_decode( (string) $raw, true );
			return is_array( $decoded ) ? $decoded : [];
		}

		public static function put_detail( int $id, array $detail ): void {
			self::$orders[ $id ]['payment_detail'] = self::encode( $detail );
		}

		/** 寫進資料庫後的樣子：MySQL 原生 JSON 會正規化，其餘原樣。 */
		public static function encode( array $detail ): string {
			return 'mysql' === self::$engine ? self::mysql_json( $detail ) : json_encode( $detail, JSON_THROW_ON_ERROR );
		}

		/** 一段送進資料庫的 JSON 文字存進去之後的樣子。 */
		public static function stored( ?string $raw ): ?string {
			if ( null === $raw || 'mysql' !== self::$engine ) {
				return $raw;
			}
			$decoded = json_decode( $raw, true );
			return JSON_ERROR_NONE === json_last_error() ? self::mysql_json( $decoded ) : $raw;
		}

		/** MySQL 原生 JSON 的文字形式：物件鍵依長度再位元組排序，`": "` 與 `", "` 分隔。 */
		public static function mysql_json( mixed $value ): string {
			if ( is_array( $value ) ) {
				if ( array_is_list( $value ) ) {
					return '[' . implode( ', ', array_map( [ self::class, 'mysql_json' ], $value ) ) . ']';
				}
				$keys = array_map( 'strval', array_keys( $value ) );
				usort( $keys, static fn( string $a, string $b ): int => strlen( $a ) <=> strlen( $b ) ?: strcmp( $a, $b ) );
				$parts = [];
				foreach ( $keys as $key ) {
					$parts[] = json_encode( $key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . ': ' . self::mysql_json( $value[ $key ] );
				}
				return '{' . implode( ', ', $parts ) . '}';
			}
			return json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR );
		}

		public static function logged( string $level, string $needle, array $context_match = [] ): bool {
			foreach ( self::$logs as [ $l, , $message, $context ] ) {
				if ( $l !== $level || ! str_contains( $message, $needle ) ) {
					continue;
				}
				$ok = true;
				foreach ( $context_match as $key => $value ) {
					if ( ( $context[ $key ] ?? null ) !== $value ) {
						$ok = false;
						break;
					}
				}
				if ( $ok ) {
					return true;
				}
			}
			return false;
		}
	}

	final class D5Wpdb {
		public string $prefix = 'wp_';
		public string $options = 'wp_options';
		public string $last_error = '';
		/** 與真 wpdb 相同的公開屬性：連線就緒才是 true（付款回呼的查單判讀直接讀它）。 */
		public bool $ready = true;
		public string $dbname = 'fixture';

		/** 只接受收件匣的「這些 option 名稱有沒有列」直查（J-07）。 */
		public function get_var( D5Query $q ): ?string {
			if ( 1 === preg_match( '/^SELECT COUNT\(\*\) FROM wp_options WHERE option_name IN \(%s(?:, %s)*\)$/D', $q->sql ) ) {
				if ( substr_count( $q->sql, '%s' ) !== count( $q->args ) ) {
					throw new \RuntimeException( '收件匣直查的佔位數與參數數不同：' . $q->sql . ' ' . json_encode( $q->args ) );
				}
				D5::$sql[] = 'option_exists';
				$this->last_error = '';
				if ( D5::$option_read_error ) {
					$this->last_error = 'fixture option read error';
					return null;
				}
				$found = 0;
				foreach ( $q->args as $name ) {
					if ( array_key_exists( (string) $name, D5::$options ) ) {
						++$found;
					}
				}
				return (string) $found;
			}
			throw new \RuntimeException( '非預期的 get_var SQL：' . $q->sql );
		}

		public function prepare( string $sql, mixed ...$args ): D5Query|string {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			if ( D5::$prepare_empty && str_contains( $sql, 'payuni_mer_trade_no' ) ) {
				return '';
			}
			return new D5Query( $sql, array_values( $args ) );
		}

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		/** D5::$schema 有設、這句 SQL 用到訂單表沒有的欄位時，照 MySQL 設 last_error 並回 true。 */
		private function schema_rejects( D5Query $q ): bool {
			$column = D5::unknown_order_column( $q->sql );
			if ( null === $column ) {
				return false;
			}
			$this->last_error = "Unknown column '{$column}' in 'where clause'";
			return true;
		}

		public function get_row( D5Query $q ): ?object {
			if ( $this->schema_rejects( $q ) ) {
				return null;
			}
			if ( 1 === preg_match( '/^SELECT ([a-z_]+(?:, [a-z_]+)*) FROM wp_ys_ec_orders WHERE id = %d$/D', $q->sql, $m ) ) {
				D5::$sql[] = 'core_select';
				if ( null !== D5::$before_core_select ) {
					$hook = D5::$before_core_select;
					D5::$before_core_select = null;
					$hook();
				}
				$id = (int) $q->args[0];
				if ( ! isset( D5::$orders[ $id ] ) ) {
					return null;
				}
				$row = new \stdClass();
				foreach ( explode( ', ', $m[1] ) as $column ) {
					if ( ! array_key_exists( $column, D5::$orders[ $id ] ) ) {
						$this->last_error = "Unknown column '{$column}'";
						return null;
					}
					$row->{$column} = D5::$orders[ $id ][ $column ];
				}
				return $row;
			}
			if ( str_contains( $q->sql, "JSON_EXTRACT(payment_detail, '$.newebpay_merchant_order_no')" ) ) {
				// 1.0.13 以前的全表 JSON 退路：回最大 ID 的相符訂單。
				D5::$sql[] = 'json_scan';
				$number = (string) $q->args[0];
				$ids = array_keys( D5::$orders );
				rsort( $ids );
				foreach ( $ids as $id ) {
					$detail = D5::detail( $id );
					if ( ( $detail['newebpay_merchant_order_no'] ?? null ) === $number || ( $detail['mer_trade_no'] ?? null ) === $number ) {
						return (object) D5::$orders[ $id ];
					}
				}
				return null;
			}
			throw new \RuntimeException( '非預期的 get_row SQL：' . $q->sql );
		}

		public function get_results( D5Query|string|null $q ): ?array {
			if ( ! $q instanceof D5Query ) {
				// 與 wpdb 相同：查詢字串是空的（prepare 失敗）時不送出，回 null、不設 last_error。
				if ( null === $q || '' === $q ) {
					D5::$sql[] = 'empty_query';
					return null;
				}
				throw new \RuntimeException( '非預期的 get_results 查詢：' . $q );
			}
			if ( $this->schema_rejects( $q ) ) {
				return [];
			}
			if ( 1 === preg_match( '/^SELECT \* FROM wp_ys_ec_orders WHERE payuni_mer_trade_no = %s AND gateway_id LIKE %s ORDER BY id DESC LIMIT 2$/D', $q->sql ) ) {
				// payuni_mer_trade_no 是 payment_detail.mer_trade_no 的查找欄。
				D5::$sql[] = 'lookup_column';
				// 與 wpdb 相同：每次查詢先清掉上一次的錯誤。
				$this->last_error = '';
				if ( D5::$lookup_throw ) {
					throw new \RuntimeException( 'fixture lookup exception' );
				}
				if ( D5::$lookup_error ) {
					$this->last_error = 'fixture lookup error';
					return [];
				}
				[ $number, $like ] = $q->args;
				$prefix = stripslashes( substr( (string) $like, 0, -1 ) );
				$ids = array_keys( D5::$orders );
				rsort( $ids );
				$rows = [];
				foreach ( $ids as $id ) {
					if ( ( D5::detail( $id )['mer_trade_no'] ?? null ) === $number
						&& str_starts_with( (string) D5::$orders[ $id ]['gateway_id'], $prefix ) ) {
						$rows[] = (object) D5::$orders[ $id ];
					}
					if ( 2 === count( $rows ) ) {
						break;
					}
				}
				return $rows;
			}
			throw new \RuntimeException( '非預期的 get_results SQL：' . $q->sql );
		}

		public function query( D5Query $q ): int|false {
			if ( $this->schema_rejects( $q ) ) {
				return false;
			}
			$core ='/^UPDATE wp_ys_ec_orders SET payment_detail = %s, updated_at = %s((?:, [a-z_]+ = %s)*) WHERE id = %d( AND BINARY status = BINARY %s)?'
				. ' AND (CAST\( CAST\( payment_detail AS CHAR \) AS BINARY \) = CAST\( %s AS BINARY \)|payment_detail IS NULL)'
				. '((?: AND (?:BINARY [a-z_]+ = BINARY %s|[a-z_]+ = %s|[a-z_]+ IS NULL))*)$/D';

			if ( 1 === preg_match( $core, $q->sql, $m ) ) {
				// 1.1.4 起外掛回呼補寫的已處理標記也走 YS CART 的寫入（外掛自己組 UPDATE 會落到最後的例外）；從呼叫的函式認出是外掛那一次。
				$kind      = in_array( 'cas_update_payment_detail', array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ), 'function' ), true ) ? 'plugin' : 'core';
				D5::$sql[] = $kind . '_update';
				$args = $q->args;
				$encoded = array_shift( $args );
				$now = array_shift( $args );
				preg_match_all( '/, ([a-z_]+) = %s/', $m[1], $set_columns );
				$sets = [];
				foreach ( $set_columns[1] as $column ) {
					$sets[ $column ] = array_shift( $args );
				}
				$id = (int) array_shift( $args );
				$status = '' !== $m[2] ? array_shift( $args ) : null;
				$raw_is_null = 'payment_detail IS NULL' === $m[3];
				$raw = $raw_is_null ? null : array_shift( $args );
				$predicate = $raw_is_null ? 'null' : 'binary';
				preg_match_all( '/ AND (?:BINARY ([a-z_]+) = BINARY %s|([a-z_]+) = %s|([a-z_]+) IS NULL)/', $m[4], $pre, PREG_SET_ORDER );
				$preimages = [];
				foreach ( $pre as $p ) {
					if ( '' !== ( $p[1] ?? '' ) ) {
						$preimages[ $p[1] ] = array_shift( $args );
					} elseif ( '' !== ( $p[2] ?? '' ) ) {
						$preimages[ $p[2] ] = array_shift( $args );
					} else {
						$preimages[ $p[3] ] = null;
					}
				}
				if ( 'plugin' === $kind ) {
					D5::$plugin_predicates[] = $predicate;
				}
				return $this->apply( $kind, $id, $raw, $predicate, $status, $preimages, [ 'payment_detail' => $encoded, 'updated_at' => $now ] + $sets );
			}

			throw new \RuntimeException( '非預期的 query SQL：' . $q->sql );
		}

		/** WHERE 的明細比對：'null'＝IS NULL；'text'＝欄位直接 = 字串參數；'binary'＝CAST(… AS BINARY) 兩邊位元組比。 */
		private static function detail_matches( ?string $stored, ?string $raw, string $predicate ): bool {
			if ( 'null' === $predicate ) {
				return null === $stored;
			}
			if ( null === $stored ) {
				return false;
			}
			if ( 'mysql' === D5::$engine && 'text' === $predicate ) {
				// 原生 JSON 欄與字串參數比：字串是 JSON 字串純量，與存著的 JSON 物件／陣列永遠不等。
				return false;
			}
			return $stored === $raw;
		}

		private function apply( string $kind, int $id, ?string $raw, string $predicate, ?string $status, array $preimages, array $writes ): int|false {
			$this->last_error = '';
			if ( null !== D5::$before_update ) {
				$hook = ( D5::$before_update )( $kind, $id, $writes );
				if ( false === $hook ) {
					$this->last_error = 'fixture database error';
					return false;
				}
				if ( is_int( $hook ) ) {
					return $hook;
				}
			}
			if ( ! isset( D5::$orders[ $id ] ) ) {
				return 0;
			}
			$order = D5::$orders[ $id ];
			if ( null !== $status && $order['status'] !== $status ) {
				return 0;
			}
			if ( ! self::detail_matches( $order['payment_detail'], $raw, $predicate ) ) {
				return 0;
			}
			foreach ( $preimages as $column => $value ) {
				if ( null === $value ? null !== $order[ $column ] : (string) $order[ $column ] !== (string) $value ) {
					return 0;
				}
			}
			if ( 'fixture' === D5::$engine ) {
				foreach ( $writes as $column => $value ) {
					D5::$orders[ $id ][ $column ] = $value;
				}
				return 1;
			}
			$changed = false;
			foreach ( $writes as $column => $value ) {
				if ( 'payment_detail' === $column ) {
					$value = D5::stored( null === $value ? null : (string) $value );
				}
				$before = $order[ $column ] ?? null;
				if ( ( null === $before ) !== ( null === $value ) || (string) $before !== (string) $value ) {
					$changed = true;
				}
				D5::$orders[ $id ][ $column ] = $value;
			}
			return $changed ? 1 : 0;
		}
	}

	final class WP_REST_Request {
		public function __construct( private string $signature ) {}

		public function get_body(): string {
			return 'fixture';
		}

		public function get_params(): array {
			return [ 'TradeInfo' => 'fixture', 'TradeSha' => $this->signature ];
		}

		public function get_param( string $key ): mixed {
			return $this->get_params()[ $key ] ?? null;
		}
	}

	final class WP_REST_Response {
		public function __construct( private mixed $data, private int $status = 200 ) {}

		public function get_status(): int {
			return $this->status;
		}

		public function get_data(): mixed {
			return $this->data;
		}
	}

	/** 舊 Core 的付款通知驗章失敗額度用完時，外掛回 WP_Error 429（old-core-rate 子程序用）。 */
	final class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_data(): array {
			return $this->data;
		}
	}

	function wp_json_encode( mixed $value, int $flags = 0 ): string|false {
		return json_encode( $value, $flags );
	}

	function current_time( string $type ): string {
		return D5::NOW;
	}

	function rest_url( string $path = '' ): string {
		return 'https://shop.test/wp-json/' . $path;
	}

	function home_url( string $path = '' ): string {
		return 'https://shop.test' . $path;
	}

	function add_query_arg( array $args, string $url ): string {
		return $url . '?' . http_build_query( $args );
	}

	function wp_safe_redirect( string $url ): never {
		throw new D5Redirect( $url );
	}

	function is_email( string $email ): string|false {
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
	}

	function get_option( string $name, mixed $default = false ): mixed {
		if ( ! D5::$wp_semantics ) {
			return array_key_exists( $name, D5::$options ) ? D5::$options[ $name ] : $default;
		}
		$pid = D5::$wp_pid;
		if ( array_key_exists( $name, D5::$wp_cache[ $pid ]['values'] ?? [] ) ) {
			return D5::$wp_cache[ $pid ]['values'][ $name ];
		}
		if ( isset( D5::$wp_cache[ $pid ]['notoptions'][ $name ] ) ) {
			return $default;
		}
		if ( array_key_exists( $name, D5::$options ) ) {
			D5::$wp_cache[ $pid ]['values'][ $name ] = D5::$options[ $name ];
			return D5::$options[ $name ];
		}
		D5::$wp_cache[ $pid ]['notoptions'][ $name ] = true;
		return $default;
	}

	/** D5::$wp_semantics 為 false 時：已存在回 false、不覆寫。為 true 時照 WordPress（見 D5::$wp_semantics）。 */
	function add_option( string $name, mixed $value = '', string $deprecated = '', mixed $autoload = null ): bool {
		if ( ! D5::$wp_semantics ) {
			if ( D5::$add_option_fail || array_key_exists( $name, D5::$options ) ) {
				return false;
			}
			D5::$options[ $name ] = $value;
			return true;
		}
		$pid = D5::$wp_pid;
		// WordPress：notoptions 沒有這個名字才先查一次是否已存在。
		if ( ! isset( D5::$wp_cache[ $pid ]['notoptions'][ $name ] ) && false !== get_option( $name ) ) {
			return false;
		}
		if ( null !== D5::$wp_race ) {
			$race = D5::$wp_race;
			D5::$wp_race = null;
			$race( $name, $value );
		}
		if ( D5::$add_option_fail ) {
			return false;
		}
		// INSERT … ON DUPLICATE KEY UPDATE：舊列同值影響 0 列，add_option 回 false、不清 notoptions。
		if ( array_key_exists( $name, D5::$options ) && D5::$options[ $name ] === $value ) {
			return false;
		}
		D5::$options[ $name ] = $value;
		D5::$wp_cache[ $pid ]['values'][ $name ] = $value;
		unset( D5::$wp_cache[ $pid ]['notoptions'][ $name ] );
		return true;
	}

	function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
		if ( ! D5::$wp_semantics ) {
			D5::$options[ $name ] = $value;
			return true;
		}
		$pid = D5::$wp_pid;
		$old = get_option( $name );
		if ( $old === $value ) {
			return false;
		}
		if ( false === $old ) {
			return add_option( $name, $value, '', $autoload );
		}
		if ( ! array_key_exists( $name, D5::$options ) ) {
			return false;
		}
		D5::$options[ $name ] = $value;
		D5::$wp_cache[ $pid ]['values'][ $name ] = $value;
		return true;
	}

	function wp_mail( string|array $to, string $subject, string $message, string|array $headers = '', array $attachments = [] ): bool {
		D5::$mails[] = [ 'to' => $to, 'subject' => $subject, 'message' => $message ];
		return true;
	}

	function esc_html( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}

	function sanitize_text_field( string $value ): string {
		return trim( $value );
	}

	function wp_generate_uuid4(): string {
		return '00000000-0000-4000-8000-000000000057';
	}

	// 以 -n 執行時沒有 mbstring；只補產表單用到的這一個。
	if ( ! function_exists( 'mb_substr' ) ) {
		function mb_substr( string $string, int $start, ?int $length = null, ?string $encoding = null ): string {
			preg_match_all( '/./us', $string, $chars );
			return implode( '', array_slice( $chars[0], $start, $length ) );
		}
	}

	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		D5::$filters[ $hook ][] = [ $callback, $priority, $accepted_args ];
		return true;
	}

	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		return add_filter( $hook, $callback, $priority, $accepted_args );
	}

	function has_action( string $hook, mixed $callback = false ): bool {
		return ! empty( D5::$filters[ $hook ] );
	}

	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		$callbacks = D5::$filters[ $hook ] ?? [];
		usort( $callbacks, static fn( array $a, array $b ): int => $a[1] <=> $b[1] );
		foreach ( $callbacks as [ $callback, , $accepted ] ) {
			$value = $callback( $value, ...array_slice( $args, 0, max( 0, $accepted - 1 ) ) );
		}
		return $value;
	}

	function do_action( string $hook, mixed ...$args ): void {
		D5::$actions[] = [ $hook, $args ];
	}
}

namespace YangSheep\Ecommerce\Models {
	trait D5OrderStub {
		public static function find( int $id ): ?object {
			\D5::$find_calls[] = $id;
			if ( in_array( $id, \D5::$find_throw, true ) ) {
				throw new \RuntimeException( 'fixture find exception' );
			}
			if ( in_array( $id, \D5::$find_fail, true ) ) {
				$GLOBALS['wpdb']->last_error = 'fixture find error';
				return null;
			}
			// 查無時不動 last_error（同 Core find()：自己不清，上一句留下的錯誤會留著）。
			return isset( \D5::$orders[ $id ] ) ? (object) \D5::$orders[ $id ] : null;
		}

		public static function forget( int $id ): void {}

		public static function table(): string {
			return 'wp_ys_ec_orders';
		}

		public static function update( int $id, array $fields ): bool {
			\D5::$order_updates[] = [ $id, $fields ];
			if ( ! isset( \D5::$orders[ $id ] ) ) {
				return false;
			}
			foreach ( $fields as $column => $value ) {
				\D5::$orders[ $id ][ $column ] = $value;
			}
			return true;
		}

		public static function issue_tks_token( int $id ): void {}

		public static function generate_order_key( int $id, string $number ): string {
			return 'key' . $id;
		}
	}

	if ( in_array( '--cell=find-checked', (array) ( $_SERVER['argv'] ?? [] ), true ) ) {
		/** 子程序 find-checked：Core 有 YSOrder::find_checked()。行為照 Core：未就緒、讀錯、例外都回 error。 */
		final class YSOrder {
			use D5OrderStub;

			public static function find_checked( int $id ): array {
				global $wpdb;
				\D5::$find_checked_calls[] = $id;
				if ( \D5::$find_checked_throw ) {
					throw new \RuntimeException( 'fixture find_checked exception' );
				}
				if ( \D5::$find_checked_garbage ) {
					return [ 'status' => 'building' ];
				}
				if ( $id <= 0 ) {
					return [ 'status' => 'missing' ];
				}
				if ( ! is_object( $wpdb ) || false === $wpdb->ready ) {
					return [ 'status' => 'error', 'error' => 'connection_unavailable' ];
				}
				$wpdb->last_error = '';
				if ( in_array( $id, \D5::$find_throw, true ) ) {
					return [ 'status' => 'error', 'error' => 'lookup_query_failed' ];
				}
				if ( in_array( $id, \D5::$find_fail, true ) ) {
					$wpdb->last_error = 'fixture find error';
					return [ 'status' => 'error', 'error' => 'lookup_sql_error' ];
				}
				return isset( \D5::$orders[ $id ] ) ? [ 'status' => 'found', 'order' => (object) \D5::$orders[ $id ] ] : [ 'status' => 'missing' ];
			}
		}
	} else {
		/** 主程序：Core 3.0.2／3.0.3 沒有 find_checked()。 */
		final class YSOrder {
			use D5OrderStub;
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function info( string $channel, string $message, array $context = [] ): void {
			\D5::$logs[] = [ 'info', $channel, $message, $context ];
		}

		public static function warning( string $channel, string $message, array $context = [] ): void {
			\D5::$logs[] = [ 'warning', $channel, $message, $context ];
		}

		public static function error( string $channel, string $message, array $context = [] ): void {
			\D5::$logs[] = [ 'error', $channel, $message, $context ];
		}

		public static function debug( string $channel, string $message, array $context = [] ): void {
			\D5::$logs[] = [ 'debug', $channel, $message, $context ];
		}
	}

	final class YSPriceHelper {
		public static function round( float $value ): float {
			return round( $value );
		}
	}
}

namespace YangSheep\Ecommerce\Security {
	/**
	 * 重放介面替身。與 Core 3.0.2 相同（YSWebhookGuard.php:89-101、:160-173）：check_replay 是 reserve 加立刻 commit，
	 * 兩者用同一把鍵，所以舊版藍新用 check_replay 留下的鍵，新版的 reserve 讀得到。每次呼叫都記進 D5::$guard_calls。
	 * 子程序 no-reserve：YS CART 太舊、沒有 replay 保留介面（只有 check_replay）。
	 */
	final class D5LegacyGuard {
		public static function verify_ip( string $context ): bool {
			return true;
		}

		public static function check_replay( string $context, string $signature, int $ttl ): bool {
			\D5::$guard_calls[] = 'check_replay:' . $context;
			if ( isset( \D5::$replay[ $context ][ $signature ] ) ) {
				return false;
			}
			\D5::$replay[ $context ][ $signature ] = 'committed';
			return true;
		}
	}

	final class D5ReplayGuard {
		public static function verify_ip( string $context ): bool {
			return true;
		}

		public static function check_replay( string $context, string $signature, int $ttl ): bool {
			\D5::$guard_calls[] = 'check_replay:' . $context;
			if ( isset( \D5::$replay[ $context ][ $signature ] ) ) {
				return false;
			}
			\D5::$replay[ $context ][ $signature ] = 'committed';
			return true;
		}

		/** 與 Core 相同的三態：已完成的重放（committed_duplicate）、另一個 worker 處理中（in_progress）、取得。 */
		public static function reserve( string $context, string $signature, int $reserve_ttl = 120 ): YSReplayReservation {
			\D5::$guard_calls[] = 'reserve:' . $context;
			$state = \D5::$replay[ $context ][ $signature ] ?? null;
			if ( 'committed' === $state ) {
				return new YSReplayReservation( 'committed_duplicate', null );
			}
			if ( 'reserved' === $state ) {
				return new YSReplayReservation( 'in_progress', null );
			}
			\D5::$replay[ $context ][ $signature ] = 'reserved';
			return new YSReplayReservation( 'acquired', 'token:' . $context . ':' . $signature );
		}

		public static function commit_replay( string $context, string $signature, string $token, int $ttl_seconds = 600 ): bool {
			\D5::$guard_calls[] = 'commit_replay:' . $context;
			if ( 'token:' . $context . ':' . $signature !== $token || 'reserved' !== ( \D5::$replay[ $context ][ $signature ] ?? null ) ) {
				return false;
			}
			\D5::$replay[ $context ][ $signature ] = 'committed';
			return true;
		}

		public static function release_replay( string $context, string $signature, string $token ): bool {
			\D5::$guard_calls[] = 'release_replay:' . $context;
			if ( 'token:' . $context . ':' . $signature !== $token || 'reserved' !== ( \D5::$replay[ $context ][ $signature ] ?? null ) ) {
				return false;
			}
			unset( \D5::$replay[ $context ][ $signature ] );
			return true;
		}
	}

	/** 限流替身：記下 action；D5::$rate_block＝true 時回「超過」。 */
	final class YSRateLimiter {
		public static function check( string $action, int $limit = 60, int $window = 60 ): bool {
			\D5::$rate_calls[] = $action;
			return ! \D5::$rate_block;
		}
	}

	/** 入站 permission 替身（Core 有 YSInboundPermission）。測具直接呼叫 handle_notify，不經過 permission。 */
	final class D5InboundPermission {
		public static function build( string $context, array $opts = [] ): callable {
			return static fn(): bool => true;
		}
	}

	// 外掛看到的 YSWebhookGuard：主程序是有 reserve 的 Core，子程序 no-reserve 換成沒有 reserve 的舊 Core。
	class_alias( in_array( '--cell=no-reserve', (array) ( $_SERVER['argv'] ?? [] ), true ) ? D5LegacyGuard::class : D5ReplayGuard::class, 'YangSheep\Ecommerce\Security\YSWebhookGuard' );
	// YSInboundPermission：主程序有；子程序 no-reserve、old-core-rate 模擬還沒有入站 permission 層的舊 Core。
	if ( [] === array_intersect( [ '--cell=no-reserve', '--cell=old-core-rate' ], (array) ( $_SERVER['argv'] ?? [] ) ) ) {
		class_alias( D5InboundPermission::class, 'YangSheep\Ecommerce\Security\YSInboundPermission' );
	}

	final class YSReplayReservation {
		public function __construct( private string $state, private ?string $token ) {}

		public function get_token(): ?string {
			return $this->token;
		}

		public function is_acquired(): bool {
			return 'acquired' === $this->state;
		}

		public function can_acknowledge(): bool {
			return 'committed_duplicate' === $this->state;
		}
	}
}

namespace YangSheep\Ecommerce\Email {
	if ( ! in_array( '--cell=no-email-api', (array) ( $_SERVER['argv'] ?? [] ), true ) ) {
		/** Core 店家通知信替身：只記錄送了哪個範本、哪張單與變數。子程序 no-email-api 不宣告（模擬 YS CART 沒有這個 API）。 */
		final class YSEmailManager {
			public static function get_instance(): self {
				return new self();
			}

			public function send_payment_settlement_admin_notice( string $email_key, object $order, array $extra ): bool {
				\D5::$core_mails[] = [ 'key' => $email_key, 'order_id' => (int) ( $order->id ?? 0 ), 'extra' => $extra ];
				return \D5::$core_mail_result;
			}
		}
	}
}

namespace YangSheep\Ecommerce {
	if ( in_array( '--cell=no-email-api', (array) ( $_SERVER['argv'] ?? [] ), true ) ) {
		/** 子程序 no-email-api：YS CART 設定替身，只提供店家信箱（D5::$ec_settings）。主程序不宣告，維持原本「沒有 YSEcommerce」的情境。 */
		final class YSEcommerce {
			public static function get_instance(): self {
				return new self();
			}

			public function get_setting( string $key, mixed $default = null ): mixed {
				return array_key_exists( $key, \D5::$ec_settings ) ? \D5::$ec_settings[ $key ] : $default;
			}
		}
	}
}

namespace YangSheep\Ecommerce\DTOs {
	final class YSPaymentDetailDTO {
		public array $notes = [];

		private function __construct( public readonly array $data ) {}

		public static function from_legacy_array( array $data, string $gateway_id ): self {
			return new self( $data );
		}

		public function add_note( string $note, string $type = 'info' ): self {
			$this->notes[] = [ $type, $note ];
			return $this;
		}

		public function get_payment_label(): string {
			return '';
		}
	}
}

namespace YangSheep\Ecommerce\Admin {
	final class YSOrderAdmin {
		public static function log_order_event_once( int $order_id, string $action, string $idempotency_key, array $data = [] ): bool {
			// 與 Core 相同：寫不進去（例如 order_event_idempotency_schema_ready() 為假）回 false、不留列。
			if ( \D5::$event_fail ) {
				return false;
			}
			if ( \D5::$event_throw ) {
				throw new \RuntimeException( 'fixture order event exception' );
			}
			$key = $order_id . '|' . $action . '|' . $idempotency_key;
			if ( isset( \D5::$event_keys[ $key ] ) ) {
				return true;
			}
			\D5::$event_keys[ $key ] = true;
			\D5::$events[] = [ 'order_id' => $order_id, 'action' => $action, 'key' => $idempotency_key, 'data' => $data ];
			return true;
		}

		public static function log_order_event( int $order_id, string $action, array $data = [] ): void {
			\D5::$events[] = [ 'order_id' => $order_id, 'action' => $action, 'key' => null, 'data' => $data ];
		}
	}
}

namespace YangSheep\Ecommerce\Gateways {
	interface YSGatewayInterface {}
}

namespace YangSheep\Ecommerce\Services\Payment {
	use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;

	interface YSPaymentReconcilerInterface {}

	final class YSPaymentReconcileResult {
		private function __construct( public string $action, public ?YSPaymentDetailDTO $detail = null, public string $status = '' ) {}

		public static function paid( YSPaymentDetailDTO $detail, string $message, array $data ): self {
			return new self( 'paid', $detail, 'processing' );
		}

		public static function offline_pending( YSPaymentDetailDTO $detail, string $message, array $data ): self {
			return new self( 'offline_pending', $detail, 'offline_payment' );
		}

		public static function hold( string $message, ?YSPaymentDetailDTO $detail, array $data ): self {
			return new self( 'hold', $detail );
		}

		public static function failed( YSPaymentDetailDTO $detail, string $target, string $message, array $data ): self {
			return new self( 'failed', $detail, $target );
		}

		public static function error( string $message, ?YSPaymentDetailDTO $detail, array $data ): self {
			return new self( 'error', $detail );
		}

		public static function unsupported( string $message ): self {
			return new self( 'unsupported' );
		}
	}

	/**
	 * Core lifecycle 替身：與 Core 相同，守衛在最新明細與「不含 id 的訂單列」上執行；回否＝舊嘗試，不轉狀態。
	 * 回傳形狀同 Core 3.0.2 outcome()（:2235-2248）：success＝applied 或 idempotent；retryable 只有 error。
	 * D5::$lifecycle_force 可指定下一次呼叫的結果（lost、error、rejected、缺 outcome、丟例外），不改訂單。
	 */
	final class YSPaymentLifecycleService {
		private static function result( string $outcome, string $message = '' ): array {
			return [
				'success'   => in_array( $outcome, [ 'applied', 'idempotent' ], true ),
				'retryable' => 'error' === $outcome,
				'outcome'   => $outcome,
				'message'   => $message,
			];
		}

		private const CLOSED = [ 'cancelled', 'failed', 'timeout', 'abnormal', 'trash', 'refunded' ];

		/** 付款後狀態：Core YSOrderStatus::is_paid()（src/Enums/YSOrderStatus.php:53-58）扣掉 processing（processing 就是已付款的目標狀態）。 */
		private const PAID_AFTER = [ 'paid', 'awaiting_ship', 'shipping', 'shipped', 'completed' ];

		public static function mark_paid( int $order_id, YSPaymentDetailDTO $detail, string $reason = '', ?callable $attempt_guard = null, array $options = [] ): array {
			return self::transition( 'paid', $order_id, $detail, $reason, $attempt_guard, 'processing', [ 'pending', 'offline_payment' ], $options );
		}

		public static function mark_pending_offline( int $order_id, YSPaymentDetailDTO $detail, string $reason = '', ?callable $attempt_guard = null, array $options = [] ): array {
			return self::transition( 'offline', $order_id, $detail, $reason, $attempt_guard, 'offline_payment', [ 'pending' ], $options );
		}

		public static function mark_failed( int $order_id, YSPaymentDetailDTO $detail, string $reason = '', string $target_status = 'failed', ?callable $attempt_guard = null, array $options = [] ): array {
			return self::transition( 'failed', $order_id, $detail, $reason, $attempt_guard, $target_status, [ 'pending', 'offline_payment' ], $options );
		}

		/**
		 * $options 照 Core transition_to（31563cc8 :186-189、:341-348、:440-484）：detail_patch 在最新明細上先套、再合併 DTO；
		 * columns 與狀態同一句寫入（gateway_trade_no 空字串略過）。只有 applied、idempotent 會寫；stale、rejected、指定結果都不寫。
		 * 每次呼叫另記 columns 與「狀態改好那一刻的訂單列」（row_after），供核對 Core 的狀態 hook 讀得到門市欄。
		 */
		private static function transition( string $kind, int $order_id, YSPaymentDetailDTO $detail, string $reason, ?callable $guard, string $target, array $from, array $options = [] ): array {
			if ( null !== \D5::$before_lifecycle ) {
				$hook = \D5::$before_lifecycle;
				\D5::$before_lifecycle = null;
				$hook( $order_id );
			}
			$order = \D5::$orders[ $order_id ] ?? null;
			if ( null === $order ) {
				return self::result( 'rejected', '訂單不存在' );
			}
			$row = $order;
			unset( $row['id'] );
			$existing = \D5::detail( $order_id );
			$verdict = null === $guard ? null : ( true === $guard( $existing, (object) $row ) );
			\D5::$lifecycle[] = [ 'kind' => $kind, 'order_id' => $order_id, 'reason' => $reason, 'data' => $detail->data, 'guard' => $verdict, 'columns' => is_array( $options['columns'] ?? null ) ? $options['columns'] : [], 'patch' => isset( $options['detail_patch'] ) ];
			if ( false === $verdict ) {
				// 與 Core 相同：守衛回否時 outcome＝OUTCOME_STALE（'stale'，YSPaymentLifecycleService 31563cc8 :2164、:2287-2292）。
				return self::result( 'stale', 'stale attempt' );
			}
			if ( [] !== \D5::$lifecycle_force ) {
				$forced = array_shift( \D5::$lifecycle_force );
				if ( 'throw' === $forced ) {
					throw new \RuntimeException( 'fixture lifecycle exception' );
				}
				return 'no_outcome' === $forced ? [ 'success' => false ] : self::result( $forced, 'forced ' . $forced );
			}
			// 已付款送到付款後狀態（待出貨、出貨中、已出貨、已完成）的單：同 Core 的收據重放（YSPaymentLifecycleService :294-295、:440），
			// 走冪等分支，照樣套 detail_patch 與 columns，不改訂單狀態。替身假設這張單有目前的付款收據（先付款、後出貨的正常情況；
			// 沒有收據時 Core :391-394 不寫）。
			$receipt_replay = 'paid' === $kind && $order['status'] !== $target && in_array( $order['status'], self::PAID_AFTER, true );
			if ( ! $receipt_replay && $order['status'] !== $target && ! in_array( $order['status'], $from, true ) ) {
				if ( 'paid' === $kind && in_array( $order['status'], self::CLOSED, true ) ) {
					\D5::$closed_paid_notices[] = $order_id;
					// 同 Core 3.0.2 YSPaymentSettlementPolicy::notify_paid_after_close()：付款明細
					// _ys_payment_settlement.notices.paid_after_close[ sha256('payment|' . 交易) ] 認領成功才寄，同一筆只寄一次。
					$transaction = trim( (string) ( $detail->data['trade_no'] ?? '' ) ) ?: trim( (string) ( $detail->data['mer_trade_no'] ?? '' ) );
					$claim       = hash( 'sha256', 'payment|' . $transaction );
					if ( \D5::$core_closed_claim && '' !== $transaction && ! isset( $existing['_ys_payment_settlement']['notices']['paid_after_close'][ $claim ] ) ) {
						$existing['_ys_payment_settlement']['schema'] = 1;
						$existing['_ys_payment_settlement']['notices']['paid_after_close'][ $claim ] = 1764676800;
						\D5::put_detail( $order_id, $existing );
						\D5::$core_mails[] = [ 'key' => 'admin_payment_received_after_close', 'order_id' => $order_id, 'extra' => [ 'trade_no' => $transaction ] ];
					}
				}
				return self::result( 'rejected', 'rejected' );
			}
			$idempotent = $order['status'] === $target || $receipt_replay;
			$merged = $existing;
			if ( isset( $options['detail_patch'] ) && is_callable( $options['detail_patch'] ) ) {
				$patched = ( $options['detail_patch'] )( $merged );
				if ( is_array( $patched ) ) {
					$merged = $patched;
				}
			}
			foreach ( $detail->data as $key => $value ) {
				if ( '' !== $value && null !== $value ) {
					$merged[ $key ] = $value;
				}
			}
			\D5::put_detail( $order_id, $merged );
			foreach ( is_array( $options['columns'] ?? null ) ? $options['columns'] : [] as $column => $value ) {
				if ( 'gateway_trade_no' === $column && '' === (string) $value ) {
					continue;
				}
				\D5::$orders[ $order_id ][ $column ] = (string) $value;
			}
			if ( '' === (string) \D5::$orders[ $order_id ]['gateway_trade_no'] && '' !== (string) ( $detail->data['gateway_trade_no'] ?? '' ) ) {
				\D5::$orders[ $order_id ]['gateway_trade_no'] = (string) $detail->data['gateway_trade_no'];
			}
			if ( ! $receipt_replay ) {
				\D5::$orders[ $order_id ]['status'] = $target;
			}
			if ( 'paid' === $kind && ! $idempotent ) {
				\D5::$orders[ $order_id ]['paid_at'] = \D5::NOW;
			}
			\D5::$lifecycle[ count( \D5::$lifecycle ) - 1 ]['row_after'] = \D5::$orders[ $order_id ];
			return self::result( $idempotent ? 'idempotent' : 'applied' );
		}
	}
}

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	final class YSNewebpayClient {
		public function is_configured(): bool {
			return true;
		}

		public function is_test_mode(): bool {
			return true;
		}

		public function build_mpg_form( array $trade ): array {
			\D5::$mpg_calls[] = $trade;
			if ( null !== \D5::$on_build_form ) {
				( \D5::$on_build_form )( $trade );
			}
			return [
				'action_url' => 'https://ccore.newebpay.test/MPG/mpg_gateway',
				'fields'     => [ 'MerchantID' => 'fixture', 'TradeInfo' => 'enc:' . $trade['MerchantOrderNo'], 'TradeSha' => 'sha', 'Version' => '2.0' ],
			];
		}

		public function verify_and_decode_callback( array $params, ?bool &$signature_verified = null ): ?array {
			$signature_verified = ! \D5::$verify_fail;
			return $signature_verified ? \D5::$decoded : null;
		}

		public static function extract_result_value( array $payload, string $key, string $fallback = '' ): string {
			$result = $payload['Result'] ?? null;
			if ( is_array( $result ) && array_key_exists( $key, $result ) ) {
				return (string) $result[ $key ];
			}
			return array_key_exists( $key, $payload ) ? (string) $payload[ $key ] : $fallback;
		}

		/** 退款替身：只記錄送了哪個商店訂單編號，一律回藍新已受理。 */
		public function refund_credit_card( string $merchant_order_no, int $amount ): array {
			\D5::$refund_calls[] = [ 'credit', $merchant_order_no, $amount ];
			return [ 'success' => true, 'message' => 'fixture refund accepted' ];
		}

		public function refund_ewallet( string $trade_no, string $merchant_order_no, int $amount ): array {
			\D5::$refund_calls[] = [ 'ewallet', $merchant_order_no, $amount ];
			return [ 'success' => true, 'message' => 'fixture refund accepted' ];
		}

		/**
		 * 查詢替身。1.1.0 起信用卡退款前也會查（帶逾時秒數）；回 CloseStatus 3（請款完成），退款照舊送退款，
		 * R22 驗的「只送目前號碼」不變。對帳器不看 CloseStatus。
		 */
		public function query_trade( string $merchant_order_no, int $amount, int $timeout = 30 ): array {
			\D5::$query_calls[] = [ $merchant_order_no, $amount ];
			return [
				'success' => true,
				'data'    => [ 'Status' => 'SUCCESS', 'Result' => [ 'MerchantOrderNo' => $merchant_order_no, 'TradeNo' => 'Q1', 'TradeStatus' => '1', 'PaymentType' => 'CREDIT', 'Amt' => 100, 'CloseStatus' => '3' ] ],
			];
		}
	}

	final class YSNewebpaySettings {
		public const METHOD_KEY_TO_ID = [ 'credit' => 'ys_ec_newebpay_credit', 'atm' => 'ys_ec_newebpay_atm' ];

		public static function register(): void {}

		public static function get( string $name, string $default = '' ): string {
			return $default;
		}

		/** 沒有設定刷卡秒數。 */
		public static function clean_time_limit( string $alias, string $value ): ?string {
			return $value;
		}

		public static function is_method_enabled( string $method_key ): bool {
			return \D5::$provider_on && \D5::$methods_on;
		}

		/** 結帳清單沒存過（全部都算在內）的站：關著的那一列打不開。 */
		public static function is_method_switchable( string $method_key ): bool {
			return self::is_method_enabled( $method_key );
		}

		public static function is_payment_open(): bool {
			return \D5::$provider_on;
		}

		public static function is_global_enabled(): bool {
			return \D5::$provider_on;
		}

		public static function is_logistics_method_enabled( string $method_id ): bool {
			return true;
		}
	}
}

namespace {
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
	use YangSheep\YSCartNewebpay\Api\YSNewebpayCallbackController as Controller;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayClient;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayCreditGateway;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentReconciler;

	$options = getopt( '', [ 'root:', 'core:', 'core-version:', 'cell:' ] );
	$root = rtrim( (string) ( $options['root'] ?? dirname( __DIR__, 2 ) ), '/\\' );
	$core = rtrim( (string) ( $options['core'] ?? '' ), '/\\' );
	if ( '' === $core ) {
		echo "SKIP v1014_d5_payment_attempt_binding_contract：需要 --core=<YS CART 根目錄>\n";
		exit( 0 );
	}
	$core_main = (string) file_get_contents( $core . '/ys-cart.php' );
	if ( 1 !== preg_match( "/define\\( 'YS_ECOMMERCE_VERSION', '([0-9.]+)' \\);/", $core_main, $version ) ) {
		echo "FATAL: 讀不到 YS_ECOMMERCE_VERSION\n";
		exit( 1 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_VERSION', (string) ( $options['core-version'] ?? $version[1] ) );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );

	// YS CART 3.0.6 起，付款明細的讀寫另用 YSPaymentDetailJson；3.0.5 以前沒有這個檔。
	if ( is_file( $core . '/src/Services/Payment/YSPaymentDetailJson.php' ) ) {
		require_once $core . '/src/Services/Payment/YSPaymentDetailJson.php';
	}
	foreach ( [
		'Services/Payment/YSPaymentAttempt.php',
		'Services/Payment/YSPaymentDetailResult.php',
		'Services/Payment/YSPaymentDetailStore.php',
		'Services/Payment/YSPaymentDispatch.php',
		'Services/Order/YSOrderStatusSets.php',
		'Gateways/Shopline/YSShoplineAttempt.php',
		'Handlers/YSCheckoutHandler.php',
	] as $relative ) {
		// 子程序 late-no-status-sets：模擬 3.0.2 以前沒有 YSOrderStatusSets 的 Core。
		if ( 'late-no-status-sets' === ( $options['cell'] ?? '' ) && 'Services/Order/YSOrderStatusSets.php' === $relative ) {
			continue;
		}
		require_once $core . '/src/' . $relative;
	}
	if ( is_readable( $root . '/src/Api/YSNewebpayInboundPolicy.php' ) ) {
		require_once $root . '/src/Api/YSNewebpayInboundPolicy.php';
	}
	// init() 掛回跳網域 filter 時，這裡的 add_filter 替身要求 callable，類別要先在。
	if ( is_readable( $root . '/src/Analytics/YSNewebpayOrderSourceReturnHosts.php' ) ) {
		require_once $root . '/src/Analytics/YSNewebpayOrderSourceReturnHosts.php';
	}
	foreach ( [ 'Admin/YSNewebpayOrderShipmentHint', 'Shipping/Newebpay/YSNewebpayShipmentRefusal', 'Shipping/Newebpay/YSNewebpayShipmentOrderNumber', 'Shipping/Newebpay/YSNewebpayCheckoutPairing' ] as $class ) {
		if ( is_readable( $root . '/src/' . $class . '.php' ) ) {
			require_once $root . '/src/' . $class . '.php';
		}
	}
	foreach ( [
		'src/Gateway/Newebpay/YSNewebpayGatewayBase.php',
		'src/Gateway/Newebpay/YSNewebpayCreditRefundRouter.php',
		'src/Gateway/Newebpay/YSNewebpayCreditGateway.php',
		'src/Gateway/Newebpay/YSNewebpayWebhookHandler.php',
		'src/Gateway/Newebpay/YSNewebpayPaymentReconciler.php',
		'src/Api/YSNewebpayCallbackController.php',
		'src/Plugin.php',
	] as $relative ) {
		require_once $root . '/' . $relative;
	}
	$wpdb = new D5Wpdb();
	\YangSheep\YSCartNewebpay\Plugin::instance()->init();

	$pass = 0;
	$fail = 0;
	$xfail = 0;
	$check = static function ( string $id, bool $ok, string $note = '' ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $id . ( '' !== $note ? '：' . $note : '' ) . PHP_EOL;
	};
	$xcheck = static function ( string $id, bool $ok, string $note ) use ( &$xfail ): void {
		if ( ! $ok ) {
			++$xfail;
		}
		echo ( $ok ? '[XPASS] ' : '[XFAIL] ' ) . $id . '：' . $note . PHP_EOL;
	};
	$cell = static function ( string $id, callable $body ) use ( $check ): void {
		try {
			$body();
		} catch ( \Throwable $error ) {
			$check( $id, false, '例外 ' . get_class( $error ) . '：' . $error->getMessage() );
		}
	};

	$attempt = static function ( int $generation, string $provider, string $gateway ): array {
		return [
			'id'         => '',
			'generation' => $generation,
			'nonce'      => str_repeat( dechex( $generation ), 32 ),
			'provider'   => $provider,
			'gateway_id' => $gateway,
			'started_at' => '2026-12-02 11:0' . $generation . ':00',
		];
	};
	$put = static function ( int $id, array $columns, array $detail ): void {
		D5::$orders[ $id ] = $columns + [
			'id'               => $id,
			'order_number'     => 'N' . $id,
			'status'           => 'pending',
			'total'            => 100.0,
			'gateway_id'       => '',
			'payment_method'   => '',
			'gateway_trade_no' => '',
			'paid_at'          => null,
			'updated_at'       => '2026-12-02 10:00:00',
			'billing_email'    => 'buyer@example.test',
			'payment_detail'   => D5::encode( $detail ),
		];
	};
	// 藍新重付藍新，新號碼已綁定；舊號碼在付款嘗試歷史。目前嘗試預設是信用卡，可指定別的藍新付款方式。
	$nwp_to_nwp = static function ( string $status = 'pending', string $current = D5::CREDIT ) use ( $attempt, $put ): void {
		$a1 = $attempt( 1, 'newebpay', D5::ATM );
		$a2 = $attempt( 2, 'newebpay', $current );
		$put( D5::ID, [ 'status' => $status, 'gateway_id' => $current, 'payment_method' => $current, 'gateway_trade_no' => D5::NEW ], [
			'ys_payment_attempt'         => $a2,
			'ys_payment_attempt_history' => [ [
				'attempt'    => $a1,
				'fields'     => [ 'mer_trade_no' => D5::OLD, 'newebpay_merchant_order_no' => D5::OLD, 'newebpay_operation_key' => YSPaymentDispatch::operation_key( D5::ID, $a1 ), 'newebpay_method' => 'atm', 'payment_provider' => 'newebpay' ],
				'retired_at' => '2026-12-02 11:02:00',
			] ],
			'mer_trade_no'               => D5::NEW,
			'newebpay_merchant_order_no' => D5::NEW,
			'newebpay_operation_key'     => YSPaymentDispatch::operation_key( D5::ID, $a2 ),
			'newebpay_method'            => D5::ATM === $current ? 'atm' : 'credit',
			'newebpay_test_mode'         => '1',
			'payment_provider'           => 'newebpay',
			'newebpay_store'             => [ 'store_id' => 'S1' ],
			'_ys_newebpay_refunds'       => [],
			'fixture_other'              => 'kept',
		] );
	};
	// 藍新重付別家（修好前重付，最上層仍留藍新鍵）；歷史只有 Core 歸檔的 mer_trade_no。
	$nwp_to_payuni = static function ( string $status = 'pending', string $column = '', array $extra = [] ) use ( $attempt, $put ): void {
		$a1 = $attempt( 1, 'newebpay', D5::CREDIT );
		$a2 = $attempt( 2, 'payuni', D5::PAYUNI );
		$put( D5::ID, [ 'status' => $status, 'gateway_id' => D5::PAYUNI, 'payment_method' => D5::PAYUNI, 'gateway_trade_no' => $column, 'paid_at' => 'pending' === $status ? null : '2026-12-02 11:30:00' ], $extra + [
			'ys_payment_attempt'         => $a2,
			'ys_payment_attempt_history' => [ [ 'attempt' => $a1, 'fields' => [ 'mer_trade_no' => D5::OLD, 'gateway_trade_no' => D5::OLD ], 'retired_at' => '2026-12-02 11:02:00' ] ],
			'newebpay_merchant_order_no' => D5::OLD,
			'newebpay_method'            => 'credit',
			'payment_provider'           => 'newebpay',
			'fixture_other'              => 'kept',
		] );
	};
	$paid = static function ( string $number, string $type = 'CREDIT', array $extra = [] ): array {
		return [ 'Status' => 'SUCCESS', 'Message' => '授權成功', 'Result' => [ 'MerchantOrderNo' => $number, 'TradeNo' => 'NWP' . substr( $number, -6 ), 'PaymentType' => $type, 'Amt' => 100, 'PayTime' => '2026-12-02 12:00:00' ] + $extra ];
	};
	$failed = static function ( string $number ): array {
		return [ 'Status' => 'MPG03009', 'Message' => '交易失敗', 'Result' => [ 'MerchantOrderNo' => $number, 'TradeNo' => 'NWP' . substr( $number, -6 ), 'PaymentType' => 'CREDIT', 'Amt' => 100 ] ];
	};
	$take_number = static function ( string $number ): array {
		return [ 'Status' => 'SUCCESS', 'Message' => '取號成功', 'Result' => [ 'MerchantOrderNo' => $number, 'TradeNo' => 'NWP' . substr( $number, -6 ), 'PaymentType' => 'VACC', 'Amt' => 100, 'CodeNo' => '99887766', 'BankCode' => '012', 'ExpireDate' => '2026-12-05' ] ];
	};
	$notify = static function ( array $decoded, string $signature ): \WP_REST_Response {
		D5::$decoded = $decoded;
		return Controller::handle_notify( new \WP_REST_Request( $signature ) );
	};
	$return = static function ( array $decoded, string $signature ): string {
		D5::$decoded = $decoded;
		try {
			Controller::handle_return( new \WP_REST_Request( $signature ) );
		} catch ( D5Redirect $redirect ) {
			return $redirect->getMessage();
		}
		return '';
	};
	$ok_200 = static fn( \WP_REST_Response $r ): bool => 200 === $r->get_status() && 'OK' === $r->get_data();
	$ledger = static fn( int $id ): array => is_array( D5::detail( $id )['_ys_newebpay_late_settlements'] ?? null ) ? D5::detail( $id )['_ys_newebpay_late_settlements'] : [];
	$late_events = static fn(): array => array_values( array_filter( D5::$events, static fn( array $e ): bool => 'newebpay_late_settlement' === $e['action'] ) );
	$no_transition = static fn(): bool => [] === array_filter( D5::$lifecycle, static fn( array $c ): bool => false !== $c['guard'] );
	// 舊號付款只該多出遲到付款帳本、店家信的「已通知」認領（認領鍵另由 T-NW-7、T-NW-16、T-NW-17 核）
	// 與給 YS CART 的紀錄（1.1.3 起，內容由 v1130_unpaid_redirect_reopen_behavior 核），其餘欄位不動。
	$without_ledger = static function ( int $id ): array {
		$order = D5::$orders[ $id ];
		$detail = D5::detail( $id );
		unset( $detail['_ys_newebpay_late_settlements'], $detail['_ys_newebpay_unapplied_notices'], $detail['_ys_newebpay_late_paid'] );
		$order['payment_detail'] = $detail;
		unset( $order['updated_at'] );
		return $order;
	};
	$dispatch_fixture = static function ( int $id, string $gateway, array $extra = [], array $columns = [] ) use ( $attempt, $put ): array {
		$a = $attempt( 1, 'newebpay', $gateway );
		$dispatch = YSPaymentDispatch::make( $id, $a, $gateway );
		$put( $id, $columns + [ 'gateway_id' => $gateway, 'payment_method' => $gateway, 'gateway_trade_no' => '' ], $extra + [ 'ys_payment_attempt' => $a, YSPaymentDispatch::KEY => $dispatch['record'] ] );
		return $dispatch;
	};
	$pay = static function ( int $id, array $dispatch ): array {
		$gateway = new YSNewebpayCreditGateway();
		return YSPaymentDispatch::with_context( $dispatch['token'], $id, $dispatch['operation_key'], static fn(): array => $gateway->process_payment( $id ) );
	};
	$has_form = static fn( array $r ): bool => ! empty( $r['success'] ) && ! empty( $r['form_data']['fields']['TradeInfo'] );
	$no_form = static fn( array $r ): bool => empty( $r['success'] ) && empty( $r['form_data'] ) && empty( $r['redirect_url'] );
	$sent_number = static fn(): string => (string) ( D5::$mpg_calls[ count( D5::$mpg_calls ) - 1 ]['MerchantOrderNo'] ?? '' );
	$checkout = new \ReflectionClass( \YangSheep\Ecommerce\Handlers\YSCheckoutHandler::class );
	$repay_keys = static function ( string $previous, string $next, int $id ) use ( $checkout ): array {
		$base = array_values( array_unique( array_merge(
			( new \ReflectionClassConstant( $checkout->getName(), 'REPAY_ATTEMPT_IDENTITY_KEYS' ) )->getValue(),
			\YangSheep\Ecommerce\Gateways\Shopline\YSShoplineAttempt::RECONCILIATION_IDENTITY_KEYS
		) ) );
		return $checkout->getMethod( 'repay_attempt_identity_keys' )->invoke( null, $base, $previous, $next, $id );
	};
	$repay_purge = static function () use ( $checkout ): array {
		return array_values( array_unique( array_merge(
			( new \ReflectionClassConstant( $checkout->getName(), 'REPAY_ATTEMPT_PURGE_KEYS' ) )->getValue(),
			array_diff( \YangSheep\Ecommerce\Gateways\Shopline\YSShoplineAttempt::PER_ATTEMPT_KEYS, \YangSheep\Ecommerce\Gateways\Shopline\YSShoplineAttempt::RECONCILIATION_IDENTITY_KEYS )
		) ) );
	};
	// 回呼處理途中顧客改用 PayUni 重付：用 Core 真的 YSPaymentAttempt::begin() 與重付歸檔鍵（含本外掛 filter 的貢獻）換掉付款嘗試與金流欄位。
	$repay_to_payuni = static function ( int $id ) use ( $repay_keys, $repay_purge ): void {
		$next = YSPaymentAttempt::begin( D5::detail( $id ), 'payuni', D5::PAYUNI, $repay_keys( (string) D5::$orders[ $id ]['gateway_id'], D5::PAYUNI, $id ) );
		foreach ( $repay_purge() as $key ) {
			unset( $next[ $key ] );
		}
		D5::put_detail( $id, $next );
		D5::$orders[ $id ]['gateway_id']       = D5::PAYUNI;
		D5::$orders[ $id ]['payment_method']   = D5::PAYUNI;
		D5::$orders[ $id ]['gateway_trade_no'] = '';
	};

	// 最低 Core：只在子程序以 --core-version 覆寫時跑（常數無法在同一程序改值）。
	if ( 'core-min' === ( $options['cell'] ?? '' ) ) {
		D5::reset();
		$dispatch = $dispatch_fixture( D5::ID, D5::CREDIT );
		$result = $pay( D5::ID, $dispatch );
		$available = ( new YSNewebpayCreditGateway() )->is_available( [ 'total' => 100 ] );
		echo ( $no_form( $result ) && ! $available && [] === D5::$mpg_calls && 'core_select' !== ( D5::$sql[0] ?? '' ) ? 'CORE-MIN-OK' : 'CORE-MIN-BAD' ) . PHP_EOL;
		exit( 0 );
	}

	// 3.0.2 以前的 Core 沒有 YSOrderStatusSets：只在子程序跑（主程序已載入該類別）。
	if ( 'late-no-status-sets' === ( $options['cell'] ?? '' ) ) {
		D5::reset();
		$nwp_to_nwp();
		$response = $notify( $paid( D5::OLD ), 'late-no-sets' );
		$entries = $ledger( D5::ID )[ D5::OLD ] ?? [];
		$events = $late_events();
		$dispatch = $dispatch_fixture( 58, D5::CREDIT );
		$gate_closed = ! ( new YSNewebpayCreditGateway() )->is_available( [ 'total' => 100 ] ) && $no_form( $pay( 58, $dispatch ) );
		$ok = ! class_exists( \YangSheep\Ecommerce\Services\Order\YSOrderStatusSets::class, false )
			&& $ok_200( $response ) && 1 === count( $entries ) && 1 === count( $events )
			&& false === ( $events[0]['data']['meta']['duplicate_payment'] ?? null )
			&& D5::logged( 'error', '遲到付款帳本', [ 'merchant_order_no' => D5::OLD ] ) && $gate_closed;
		echo ( $ok ? 'LATE-NO-SETS-OK' : 'LATE-NO-SETS-BAD' ) . sprintf( ' entries=%d events=%d gate_closed=%s', count( $entries ), count( $events ), var_export( $gate_closed, true ) ) . PHP_EOL;
		exit( 0 );
	}

	// YS CART 沒有店家通知信 API（send_payment_settlement_admin_notice）：店家信退回 wp_mail。只在子程序跑（主程序已宣告 YSEmailManager 替身）。
	if ( 'no-email-api' === ( $options['cell'] ?? '' ) ) {
		$notice      = \YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayStoreNotice::class;
		$card        = [ 'Card6No' => 'C6X5521', 'Card4No' => 'C4X9137' ];
		$secret_free = static function (): bool {
			$blob = (string) json_encode( [ D5::$mails, D5::$logs ], JSON_UNESCAPED_UNICODE );
			foreach ( [ 'Card6No', 'Card4No', 'C6X5521', 'C4X9137', 'TradeInfo', 'TradeSha', 'HashKey', 'HashIV' ] as $needle ) {
				if ( str_contains( $blob, $needle ) ) {
					return false;
				}
			}
			return true;
		};
		$out = [];

		// 舊號在已付款訂單收到付款：寄給 YS CART 設定的店家信箱（去頭尾空白）；站名含換行也拆不開信頭；內文有事實與重複付款說明、沒有卡號；重送不再寄。
		D5::reset();
		D5::$ec_settings         = [ 'admin_email' => ' store@shop.test ' ];
		D5::$options['blogname'] = "Fixture Shop\r\nBcc: evil@example.test";
		$nwp_to_nwp( 'processing' );
		$first   = $notify( $paid( D5::OLD, 'CREDIT', $card ), 'no-email-api-1' );
		$again   = $notify( $paid( D5::OLD, 'CREDIT', $card ), 'no-email-api-2' );
		$subject = (string) ( D5::$mails[0]['subject'] ?? "\n" );
		$body    = (string) ( D5::$mails[0]['message'] ?? '' );
		$out['retired_paid'] = $ok_200( $first ) && $ok_200( $again ) && 1 === count( D5::$mails ) && [] === D5::$core_mails
			&& 'store@shop.test' === ( D5::$mails[0]['to'] ?? null )
			&& 1 !== preg_match( '/[\r\n]/', $subject ) && str_contains( $subject, '藍新收到一筆未自動入帳的付款' ) && str_contains( $subject, 'Fixture Shop Bcc:' )
			&& str_contains( $body, '商店訂單編號：' . D5::OLD ) && str_contains( $body, 'NWP' . substr( D5::OLD, -6 ) ) && str_contains( $body, '訂單 ID：' . D5::ID )
			&& str_contains( $body, '重複付款' ) && $secret_free();

		// 店家信箱設定空白：退回 WordPress 的 admin_email；訂單已取消時說明是「沒有改動或恢復訂單」那一版。
		D5::reset();
		D5::$ec_settings = [ 'admin_email' => '   ' ];
		$nwp_to_nwp( 'cancelled' );
		$response = $notify( $paid( D5::OLD ), 'no-email-api-blank' );
		$body     = (string) ( D5::$mails[0]['message'] ?? '' );
		$out['blank_setting'] = $ok_200( $response ) && 1 === count( D5::$mails ) && 'owner@shop.test' === ( D5::$mails[0]['to'] ?? null )
			&& str_contains( $body, '沒有改動或恢復訂單' ) && ! str_contains( $body, '重複付款' );

		// 兩個信箱都空：不寄、記一次 warning、回 200（已認領，重送也不補寄）。
		D5::reset();
		D5::$ec_settings            = [ 'admin_email' => '' ];
		D5::$options['admin_email'] = '';
		$nwp_to_nwp();
		$response = $notify( $paid( D5::OLD ), 'no-email-api-none' );
		$again    = $notify( $paid( D5::OLD ), 'no-email-api-none' );
		$warned   = count( array_filter( D5::$logs, static fn( array $log ): bool => 'warning' === $log[0] && str_contains( (string) $log[2], '店家通知信沒有寄出' ) ) );
		$out['no_recipient'] = $ok_200( $response ) && $ok_200( $again ) && [] === D5::$mails && 1 === $warned
			&& 1 === count( D5::detail( D5::ID )['_ys_newebpay_unapplied_notices'] ?? [] );

		// 不認得號碼的說明，也走同一條退路；內文的商店訂單編號去掉控制字元。
		D5::reset();
		$nwp_to_nwp();
		$sent = $notice::send( D5::ID, $notice::REASON_UNKNOWN, [ 'merchant_order_no' => "YS57\r\nX", 'trade_no' => 'NWP777', 'amount' => 100.0, 'payment_type' => 'VACC', 'pay_time' => '2026-12-02 12:00:00' ] );
		$body = (string) ( D5::$mails[0]['message'] ?? '' );
		$out['unknown_direct'] = true === $sent && 1 === count( D5::$mails ) && 'owner@shop.test' === ( D5::$mails[0]['to'] ?? null )
			&& str_contains( $body, '已不是這張訂單目前或先前的藍新付款嘗試' ) && str_contains( $body, '商店訂單編號：YS57 X' );

		$ok = ! class_exists( \YangSheep\Ecommerce\Email\YSEmailManager::class, false ) && ! in_array( false, $out, true );
		echo ( $ok ? 'NO-EMAIL-API-OK ' : 'NO-EMAIL-API-BAD ' ) . json_encode( $out ) . PHP_EOL;
		exit( 0 );
	}

	// 舊 Core（沒有 replay 保留介面 reserve、也沒有 YSInboundPermission）：只在子程序跑（主程序的 Core 兩個都有）。
	// J-01 起付款回呼不設重放鍵，舊 Core 一樣照常處理，也不退回舊的 check_replay。
	if ( 'no-reserve' === ( $options['cell'] ?? '' ) ) {
		D5::reset();
		$nwp_to_nwp();
		$response  = $notify( $paid( D5::NEW ), 'no-reserve' );
		$notify_ok = $ok_200( $response ) && 'processing' === D5::$orders[ D5::ID ]['status'] && 1 === count( D5::$lifecycle )
			&& [] === D5::$guard_calls && [] === D5::$replay;
		$status    = $response->get_status();
		D5::reset();
		$nwp_to_nwp();
		$url       = $return( $paid( D5::NEW ), 'no-reserve-return' );
		$return_ok = 'https://shop.test/thankyou/?order=57&key=key57' === $url && 'processing' === D5::$orders[ D5::ID ]['status']
			&& 1 === count( D5::$lifecycle ) && [] === D5::$guard_calls && [] === D5::$replay;
		$ok = ! method_exists( \YangSheep\Ecommerce\Security\YSWebhookGuard::class, 'reserve' )
			&& ! class_exists( \YangSheep\Ecommerce\Security\YSInboundPermission::class )
			&& $notify_ok && $return_ok;
		echo ( $ok ? 'NO-RESERVE-OK' : 'NO-RESERVE-BAD' ) . sprintf( ' status=%d notify_ok=%s return_ok=%s url=%s', $status, var_export( $notify_ok, true ), var_export( $return_ok, true ), $url ) . PHP_EOL;
		exit( 0 );
	}

	// 舊 Core 沒有 YSInboundPermission：付款通知也先驗章。已驗章的不計數、限流器會擋也照常入帳；
	// 驗章失敗才計數（和 Core 3.0.2 同一個桶 wh_in_newebpay_notify），擋時回 429、不擋時照原本回 400。只在子程序跑。
	if ( 'old-core-rate' === ( $options['cell'] ?? '' ) ) {
		D5::reset();
		$nwp_to_nwp();
		D5::$rate_block = true;
		$verified    = $notify( $paid( D5::NEW ), 'old-core-rate' );
		$verified_ok = $ok_200( $verified ) && 'processing' === D5::$orders[ D5::ID ]['status'] && 1 === count( D5::$lifecycle ) && [] === D5::$rate_calls;
		D5::$verify_fail = true;
		$blocked     = Controller::handle_notify( new \WP_REST_Request( 'old-core-rate-bad' ) );
		$blocked_ok  = $blocked instanceof \WP_Error && 'ys_ec_rate_limited' === $blocked->get_error_code() && 429 === ( $blocked->get_error_data()['status'] ?? 0 )
			&& [ 'wh_in_newebpay_notify' ] === D5::$rate_calls;
		D5::$rate_block = false;
		$failed      = Controller::handle_notify( new \WP_REST_Request( 'old-core-rate-bad' ) );
		$failed_ok   = $failed instanceof \WP_REST_Response && 400 === $failed->get_status()
			&& [ 'wh_in_newebpay_notify', 'wh_in_newebpay_notify' ] === D5::$rate_calls && 1 === count( D5::$lifecycle );
		$ok = ! class_exists( \YangSheep\Ecommerce\Security\YSInboundPermission::class ) && $verified_ok && $blocked_ok && $failed_ok;
		echo ( $ok ? 'OLD-RATE-OK' : 'OLD-RATE-BAD' ) . sprintf(
			' verified=%d blocked=%s failed=%s rate_calls=%s',
			$verified->get_status(),
			$blocked instanceof \WP_Error ? 'WP_Error:' . $blocked->get_error_code() : (string) $blocked->get_status(),
			$failed instanceof \WP_Error ? 'WP_Error:' . $failed->get_error_code() : (string) $failed->get_status(),
			json_encode( D5::$rate_calls )
		) . PHP_EOL;
		exit( 0 );
	}

	// T-NW-4：Core 有 find_checked() 時，號碼含訂單 ID 的查單交給它判讀，
	// 外掛不再自己呼叫 find()。只在子程序跑（同一程序裡 YSOrder 的形狀不能換）。
	if ( 'find-checked' === ( $options['cell'] ?? '' ) ) {
		$out = [];
		// 連線未就緒：500；只問 find_checked()，不呼叫 find()，不交 handler。
		D5::reset();
		$nwp_to_nwp();
		$GLOBALS['wpdb']->ready = false;
		$response = $notify( $paid( D5::NEW ), 'fc-ready' );
		$out['ready_false'] = 500 === $response->get_status() && [ D5::ID ] === D5::$find_checked_calls && [] === D5::$find_calls && [] === D5::$lifecycle;
		// 上一句留下 last_error、這一句查詢成功而且查無：404，不是 500。
		D5::reset();
		$nwp_to_nwp();
		$GLOBALS['wpdb']->last_error = 'fixture stale error from previous statement';
		$response = $notify( $paid( 'YS999999999T1700000000' ), 'fc-stale' );
		$out['stale_missing'] = 404 === $response->get_status() && [ 999999999 ] === D5::$find_checked_calls && [] === D5::$find_calls;
		// 讀錯：500。
		D5::reset();
		$nwp_to_nwp();
		D5::$find_fail = [ D5::ID ];
		$response = $notify( $paid( D5::NEW ), 'fc-sql' );
		$out['sql_error'] = 500 === $response->get_status() && [] === D5::$lifecycle && [] === D5::$find_calls;
		// find_checked() 丟例外：500。
		D5::reset();
		$nwp_to_nwp();
		D5::$find_checked_throw = true;
		$response = $notify( $paid( D5::NEW ), 'fc-throw' );
		$out['throw'] = 500 === $response->get_status() && [] === D5::$lifecycle && [] === D5::$find_calls;
		// 回非預期形狀（例如保留值 building）：當讀錯，500。
		D5::reset();
		$nwp_to_nwp();
		D5::$find_checked_garbage = true;
		$response = $notify( $paid( D5::NEW ), 'fc-garbage' );
		$out['garbage'] = 500 === $response->get_status() && [] === D5::$lifecycle && [] === D5::$find_calls;
		// 對照：查得到、是目前嘗試：照常入帳 200。
		D5::reset();
		$nwp_to_nwp();
		$response = $notify( $paid( D5::NEW ), 'fc-found' );
		$out['found'] = $ok_200( $response ) && 'processing' === D5::$orders[ D5::ID ]['status'] && [ D5::ID ] === D5::$find_checked_calls;
		$ok = method_exists( YSOrder::class, 'find_checked' ) && ! in_array( false, $out, true );
		echo ( $ok ? 'FIND-CHECKED-OK' : 'FIND-CHECKED-BAD' ) . ' ' . json_encode( $out ) . PHP_EOL;
		exit( 0 );
	}

	$cell( 'R0 YS CART 低於 3.0.2：不產付款表單、付款方式不可用', static function () use ( $check, $root, $core ): void {
		$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', __FILE__, '--root=' . $root, '--core=' . $core, '--core-version=3.0.1', '--cell=core-min' ];
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$out = stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		proc_close( $process );
		$check( 'R0 YS CART 低於 3.0.2：不產付款表單、付款方式不可用', str_contains( (string) $out, 'CORE-MIN-OK' ), trim( (string) $out ) );
	} );

	$cell( 'R1 藍新重付藍新，舊號碼已付款 notify', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $ledger, $late_events, $no_transition, $without_ledger ): void {
		D5::reset();
		$nwp_to_nwp();
		$before = $without_ledger( D5::ID );
		$first = $notify( $paid( D5::OLD ), 'r1-a' );
		$replay = $notify( $paid( D5::OLD ), 'r1-b' );
		$entries = $ledger( D5::ID )[ D5::OLD ] ?? [];
		$entry = array_values( $entries )[0] ?? [];
		$events = $late_events();
		$check( 'R1 藍新重付藍新，舊號碼已付款 notify', $ok_200( $first ) && $ok_200( $replay )
			&& 1 === count( $entries ) && 'NWP000000' === ( $entry['trade_no'] ?? null ) && is_numeric( $entry['amount'] ?? null ) && 100.0 === (float) $entry['amount']
			&& 1 === count( $events ) && D5::ID === $events[0]['order_id']
			&& $before === $without_ledger( D5::ID ) && $no_transition()
			&& D5::logged( 'error', '遲到付款帳本', [ 'merchant_order_no' => D5::OLD ] ),
			sprintf( 'entries=%d trade=%s amount=%s events=%d same=%s transition=%s', count( $entries ), json_encode( $entry['trade_no'] ?? null ), var_export( $entry['amount'] ?? null, true ), count( $events ), var_export( $before === $without_ledger( D5::ID ), true ), var_export( $no_transition(), true ) ) );
	} );

	$cell( 'R2 同上，return 導回這張訂單頁且不轉狀態', static function () use ( $check, $nwp_to_nwp, $return, $paid, $ledger, $no_transition ): void {
		D5::reset();
		$nwp_to_nwp();
		$url = $return( $paid( D5::OLD ), 'r2-a' );
		$check( 'R2 同上，return 導回這張訂單頁且不轉狀態', 'https://shop.test/thankyou/?order=57&key=key57' === $url
			&& $no_transition() && 'pending' === D5::$orders[ D5::ID ]['status'] && 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ), $url );
	} );

	$cell( 'R3 藍新重付別家，舊號碼已付款，訂單待付款', static function () use ( $check, $nwp_to_payuni, $notify, $paid, $ok_200, $ledger, $late_events, $no_transition, $without_ledger ): void {
		D5::reset();
		$nwp_to_payuni();
		$before = $without_ledger( D5::ID );
		$response = $notify( $paid( D5::OLD ), 'r3-a' );
		$check( 'R3 藍新重付別家，舊號碼已付款，訂單待付款', $ok_200( $response )
			&& '' === D5::$orders[ D5::ID ]['gateway_trade_no'] && $before === $without_ledger( D5::ID )
			&& $no_transition() && 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() ) );
	} );

	$cell( 'R4 同 R3，訂單已由新嘗試付款：交易編號欄不變、事件寫明重複付款', static function () use ( $check, $nwp_to_payuni, $notify, $paid, $ok_200, $ledger, $late_events, $no_transition, $without_ledger ): void {
		D5::reset();
		$nwp_to_payuni( 'processing', 'PAYUNI-TRADE-9', [ 'mer_trade_no' => 'PU57A', 'trade_no' => 'PAYUNI-TRADE-9', 'gateway_trade_no' => 'PAYUNI-TRADE-9' ] );
		$before = $without_ledger( D5::ID );
		$response = $notify( $paid( D5::OLD ), 'r4-a' );
		$events = $late_events();
		$check( 'R4 同 R3，訂單已由新嘗試付款：交易編號欄不變、事件寫明重複付款', $ok_200( $response )
			&& 'PAYUNI-TRADE-9' === D5::$orders[ D5::ID ]['gateway_trade_no'] && $before === $without_ledger( D5::ID )
			&& $no_transition() && 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] )
			&& 1 === count( $events ) && str_contains( (string) ( $events[0]['data']['message'] ?? '' ), '重複付款' )
			&& true === ( $events[0]['data']['meta']['duplicate_payment'] ?? null ) );
	} );

	$cell( 'R5 舊號碼的失敗回呼，訂單在新嘗試待付款：訂單不變', static function () use ( $check, $nwp_to_payuni, $notify, $failed, $no_transition ): void {
		D5::reset();
		$nwp_to_payuni();
		$before = D5::$orders[ D5::ID ];
		$notify( $failed( D5::OLD ), 'r5-a' );
		$check( 'R5 舊號碼的失敗回呼，訂單在新嘗試待付款：訂單不變', $before === D5::$orders[ D5::ID ] && $no_transition() );
	} );

	$cell( 'R6 舊號碼的取號回呼，訂單在新嘗試待付款：訂單不變', static function () use ( $check, $nwp_to_payuni, $notify, $take_number, $no_transition ): void {
		D5::reset();
		$nwp_to_payuni();
		$before = D5::$orders[ D5::ID ];
		$notify( $take_number( D5::OLD ), 'r6-a' );
		$check( 'R6 舊號碼的取號回呼，訂單在新嘗試待付款：訂單不變', $before === D5::$orders[ D5::ID ] && $no_transition() );
	} );

	$cell( 'R7 重付完成、新號碼還沒綁定時，舊號碼已付款：判成舊嘗試', static function () use ( $check, $attempt, $put, $notify, $paid, $ledger, $no_transition ): void {
		D5::reset();
		$a1 = $attempt( 1, 'newebpay', D5::CREDIT );
		$a2 = $attempt( 2, 'newebpay', D5::CREDIT );
		$put( D5::ID, [ 'gateway_id' => D5::CREDIT, 'payment_method' => D5::CREDIT, 'gateway_trade_no' => '' ], [
			'ys_payment_attempt'         => $a2,
			'ys_payment_attempt_history' => [ [ 'attempt' => $a1, 'fields' => [ 'mer_trade_no' => D5::OLD, 'gateway_trade_no' => D5::OLD ], 'retired_at' => '2026-12-02 11:02:00' ] ],
			'newebpay_merchant_order_no' => D5::OLD,
			'payment_provider'           => 'newebpay',
		] );
		$notify( $paid( D5::OLD ), 'r7-a' );
		$check( 'R7 重付完成、新號碼還沒綁定時，舊號碼已付款：判成舊嘗試', $no_transition()
			&& 'pending' === D5::$orders[ D5::ID ]['status'] && '' === D5::$orders[ D5::ID ]['gateway_trade_no']
			&& 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) );
	} );

	// 1.1.0 ADD4 起外掛交給 Core 前不寫任何欄位（原本的「外掛寫入前」競態不存在了）：讀單後、交給 Core 前換嘗試，由 Core 守衛擋下。
	$cell( 'R7b 回呼讀單後、交給 Core 前顧客改付別家：外掛交給 Core 前不送任何 UPDATE，Core 守衛擋下，新嘗試沒有藍新標記，改記遲到付款帳本', static function () use ( $check, $nwp_to_nwp, $repay_to_payuni, $notify, $paid, $ok_200, $ledger, $late_events, $no_transition ): void {
		D5::reset();
		$nwp_to_nwp();
		$writes_before_core = null;
		D5::$before_lifecycle = static function ( int $id ) use ( &$writes_before_core, $repay_to_payuni ): void {
			$writes_before_core = count( array_keys( D5::$sql, 'plugin_update', true ) );
			$repay_to_payuni( $id );
		};
		$response = $notify( $paid( D5::NEW ), 'r7b-a' );
		$detail = D5::detail( D5::ID );
		$check( 'R7b 回呼讀單後、交給 Core 前顧客改付別家：外掛交給 Core 前不送任何 UPDATE，Core 守衛擋下，新嘗試沒有藍新標記，改記遲到付款帳本', 0 === $writes_before_core && $ok_200( $response ) && $no_transition()
			&& 'pending' === D5::$orders[ D5::ID ]['status'] && '' === D5::$orders[ D5::ID ]['gateway_trade_no']
			&& ! array_key_exists( '_ys_newebpay_trade_no', $detail ) && 'payuni' === ( $detail['ys_payment_attempt']['provider'] ?? null )
			&& 1 === count( $ledger( D5::ID )[ D5::NEW ] ?? [] ) && 1 === count( $late_events() ),
			sprintf( 'writes_before_core=%s lifecycle=%d gateway_trade_no=%s ledger=%d', var_export( $writes_before_core, true ), count( D5::$lifecycle ), json_encode( D5::$orders[ D5::ID ]['gateway_trade_no'] ), count( $ledger( D5::ID )[ D5::NEW ] ?? [] ) ) );
	} );

	$cell( 'R7c 外掛寫入後、Core 轉狀態前顧客改付別家：Core 守衛擋下不轉狀態，改記遲到付款帳本', static function () use ( $check, $nwp_to_nwp, $repay_to_payuni, $notify, $paid, $ok_200, $ledger, $late_events ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$before_lifecycle = $repay_to_payuni;
		$response = $notify( $paid( D5::NEW ), 'r7c-a' );
		$check( 'R7c 外掛寫入後、Core 轉狀態前顧客改付別家：Core 守衛擋下不轉狀態，改記遲到付款帳本', $ok_200( $response )
			&& 1 === count( D5::$lifecycle ) && false === D5::$lifecycle[0]['guard'] && 'pending' === D5::$orders[ D5::ID ]['status']
			&& 1 === count( $ledger( D5::ID )[ D5::NEW ] ?? [] ) && 1 === count( $late_events() ),
			sprintf( 'lifecycle=%d guard=%s status=%s ledger=%d events=%d', count( D5::$lifecycle ), var_export( D5::$lifecycle[0]['guard'] ?? 'none', true ), D5::$orders[ D5::ID ]['status'], count( $ledger( D5::ID )[ D5::NEW ] ?? [] ), count( $late_events() ) ) );
	} );

	$cell( 'R8a 產表單途中別的寫入者改了明細：別人的鍵還在', static function () use ( $check, $dispatch_fixture, $pay, $has_form, $no_form, $sent_number ): void {
		D5::reset();
		$dispatch = $dispatch_fixture( D5::ID, D5::CREDIT );
		D5::$on_build_form = static function (): void {
			$detail = D5::detail( D5::ID );
			$detail['other_writer'] = 'kept';
			D5::put_detail( D5::ID, $detail );
		};
		$result = $pay( D5::ID, $dispatch );
		$detail = D5::detail( D5::ID );
		$check( 'R8a 產表單途中別的寫入者改了明細：別人的鍵還在', $no_form( $result )
			|| ( $has_form( $result ) && 'kept' === ( $detail['other_writer'] ?? null ) && $sent_number() === ( $detail['mer_trade_no'] ?? null ) ) );
	} );

	$cell( 'R8b CAS 讀寫之間別的寫入者改了明細：重讀重放後兩邊都在', static function () use ( $check, $dispatch_fixture, $pay, $has_form, $sent_number ): void {
		D5::reset();
		$dispatch = $dispatch_fixture( D5::ID, D5::CREDIT );
		$injected = false;
		D5::$before_update = static function ( string $kind, int $id ) use ( &$injected ): mixed {
			if ( 'core' === $kind && D5::ID === $id && ! $injected ) {
				$injected = true;
				$detail = D5::detail( $id );
				$detail['other_writer_cas'] = 'kept';
				D5::put_detail( $id, $detail );
			}
			return null;
		};
		$result = $pay( D5::ID, $dispatch );
		$detail = D5::detail( D5::ID );
		$check( 'R8b CAS 讀寫之間別的寫入者改了明細：重讀重放後兩邊都在', $injected && $has_form( $result )
			&& 'kept' === ( $detail['other_writer_cas'] ?? null ) && $sent_number() === ( $detail['mer_trade_no'] ?? null )
			// 1.1.3 重釘：YS CART 3.0.5 起，當場付款的訂單交易編號欄留空等藍新交易編號（才會依時間開放重付）；更早的版本照舊寫商店訂單編號。
			&& ( class_exists( \YangSheep\Ecommerce\Services\Payment\YSPaymentLateSuccess::class ) ? '' : $sent_number() ) === D5::$orders[ D5::ID ]['gateway_trade_no'] );
	} );

	$r9 = [
		'R9a 綁定寫入資料庫錯誤'      => [ static fn(): mixed => false, [], [] ],
		'R9b CAS 用盡'                => [ static function ( string $kind, int $id ): mixed {
			$detail = D5::detail( $id );
			$detail['concurrent'] = ( $detail['concurrent'] ?? 0 ) + 1;
			D5::put_detail( $id, $detail );
			return null;
		}, [], [] ],
		'R9c 派送已不是自己的'        => [ null, [ 'replace_token' => true ], [] ],
		'R9d 訂單已不是待付款'        => [ null, [], [ 'status' => 'processing' ] ],
		'R9e 不在派送期間呼叫'        => [ null, [ 'outside' => true ], [] ],
	];
	foreach ( $r9 as $label => [ $hook, $mode, $columns ] ) {
		$cell( $label . '：process_payment 回失敗、沒有表單', static function () use ( $check, $label, $hook, $mode, $columns, $dispatch_fixture, $pay, $no_form ): void {
			D5::reset();
			$dispatch = $dispatch_fixture( D5::ID, D5::CREDIT, [], $columns );
			if ( ! empty( $mode['replace_token'] ) ) {
				$detail = D5::detail( D5::ID );
				$detail[ YSPaymentDispatch::KEY ]['token'] = str_repeat( 'f', 32 );
				D5::put_detail( D5::ID, $detail );
			}
			D5::$before_update = $hook;
			$result = ! empty( $mode['outside'] )
				? ( new YSNewebpayCreditGateway() )->process_payment( D5::ID )
				: $pay( D5::ID, $dispatch );
			$check( $label . '：process_payment 回失敗、沒有表單', $no_form( $result ) );
		} );
	}

	$cell( 'R9f 同一次付款嘗試已綁定另一個號碼：不覆寫、不給表單', static function () use ( $check, $dispatch_fixture, $pay, $no_form ): void {
		D5::reset();
		$dispatch = $dispatch_fixture( D5::ID, D5::CREDIT );
		$prior = 'YS57T1700000001';
		$detail = D5::detail( D5::ID );
		$detail['mer_trade_no'] = $prior;
		$detail['newebpay_merchant_order_no'] = $prior;
		$detail['newebpay_operation_key'] = $dispatch['operation_key'];
		D5::put_detail( D5::ID, $detail );
		$result = $pay( D5::ID, $dispatch );
		$after = D5::detail( D5::ID );
		$check( 'R9f 同一次付款嘗試已綁定另一個號碼：不覆寫、不給表單', $no_form( $result )
			&& $prior === ( $after['mer_trade_no'] ?? null ) && $prior === ( $after['newebpay_merchant_order_no'] ?? null ) );
	} );

	$cell( 'R9g 訂單的付款方式是藍新 ATM，卻由信用卡閘道產表單：不綁、不給表單', static function () use ( $check, $dispatch_fixture, $pay, $no_form ): void {
		D5::reset();
		$dispatch = $dispatch_fixture( D5::ID, D5::ATM );
		$result = $pay( D5::ID, $dispatch );
		$check( 'R9g 訂單的付款方式是藍新 ATM，卻由信用卡閘道產表單：不綁、不給表單', $no_form( $result )
			&& D5::ATM === D5::$orders[ D5::ID ]['payment_method'] && D5::ATM === D5::$orders[ D5::ID ]['gateway_id']
			&& ! array_key_exists( 'mer_trade_no', D5::detail( D5::ID ) ) );
	} );

	$cell( 'R10 目前金流不是藍新但留有藍新殘留鍵：對帳器不認、不查舊號碼', static function () use ( $check, $nwp_to_payuni ): void {
		D5::reset();
		$nwp_to_payuni();
		$reconciler = new YSNewebpayPaymentReconciler( new YSNewebpayClient() );
		$order = YSOrder::find( D5::ID );
		$supports = $reconciler->supports( $order );
		if ( $supports ) {
			$reconciler->reconcile( $order );
		}
		$check( 'R10 目前金流不是藍新但留有藍新殘留鍵：對帳器不認、不查舊號碼', ! $supports && [] === D5::$query_calls );
	} );

	$cell( 'R11 目前是藍新嘗試：對帳器只查目前號碼（對照組）', static function () use ( $check, $nwp_to_nwp ): void {
		D5::reset();
		$nwp_to_nwp();
		$reconciler = new YSNewebpayPaymentReconciler( new YSNewebpayClient() );
		$order = YSOrder::find( D5::ID );
		$supports = $reconciler->supports( $order );
		$result = $supports ? $reconciler->reconcile( $order ) : null;
		$check( 'R11 目前是藍新嘗試：對帳器只查目前號碼（對照組）', $supports && 'paid' === $result?->action && [ [ D5::NEW, 100 ] ] === D5::$query_calls );
	} );

	$cell( 'R12 號碼裡的訂單 ID 是 57，訂單 900 帶著同一個號碼：不得套到 900', static function () use ( $check, $attempt, $put, $nwp_to_nwp, $notify, $paid, $ok_200 ): void {
		D5::reset();
		$nwp_to_nwp();
		$x = 'YS57T1700000999';
		$a = $attempt( 1, 'newebpay', D5::CREDIT );
		$put( 900, [ 'gateway_id' => D5::CREDIT, 'payment_method' => D5::CREDIT, 'gateway_trade_no' => $x ], [
			'ys_payment_attempt'         => $a,
			'mer_trade_no'               => $x,
			'newebpay_merchant_order_no' => $x,
			'newebpay_operation_key'     => YSPaymentDispatch::operation_key( 900, $a ),
			'payment_provider'           => 'newebpay',
		] );
		$before = D5::$orders;
		$response = $notify( $paid( $x ), 'r12-a' );
		// 號碼是 57 的、但不是 57 目前或先前的嘗試＝乾淨查無；已付款回 404，CRITICAL 帶拆出的訂單 ID 57。
		$check( 'R12 號碼裡的訂單 ID 是 57，訂單 900 帶著同一個號碼：不得套到 900（已付款回 404＋CRITICAL）', 404 === $response->get_status()
			&& $before === D5::$orders && [] === D5::$lifecycle && ! in_array( 'json_scan', D5::$sql, true )
			&& D5::logged( 'error', 'CRITICAL', [ 'merchant_order_no' => $x, 'trade_no' => 'NWP000999', 'order_id' => D5::ID ] )
			&& D5::logged( 'error', 'not found', [ 'merchant_order_no' => $x, 'trade_no' => 'NWP000999' ] ), (string) $response->get_status() );
	} );

	// 1.1.0 ADD3 起改判：本外掛發給藍新的號碼一律是 YS{ID}T{秒}，非 YS 格式號碼不是本站藍新嘗試的號碼。
	// 就算有一張單的明細帶著（只可能是別處寫進去的），也不查資料庫、不入帳；已付款回 404＋一筆不帶 order_id 的 CRITICAL。
	$cell( 'R12b 非 YS 格式號碼即使有一張藍新目前嘗試帶著：不查資料庫、不入帳，已付款回 404＋不帶 order_id 的 CRITICAL', static function () use ( $check, $put, $notify, $paid ): void {
		D5::reset();
		$put( 900, [ 'gateway_id' => D5::CREDIT, 'payment_method' => D5::CREDIT, 'gateway_trade_no' => 'LEGACY900' ], [ 'newebpay_merchant_order_no' => 'LEGACY900', 'mer_trade_no' => 'LEGACY900' ] );
		$before   = D5::$orders;
		$response = $notify( $paid( 'LEGACY900' ), 'r12b-a' );
		$check( 'R12b 非 YS 格式號碼即使有一張藍新目前嘗試帶著：不查資料庫、不入帳，已付款回 404＋不帶 order_id 的 CRITICAL', 404 === $response->get_status()
			&& [] === D5::$lifecycle && [] === D5::$sql && $before === D5::$orders
			&& D5::logged( 'error', 'CRITICAL', [ 'merchant_order_no' => 'LEGACY900', 'trade_no' => 'NWP' . substr( 'LEGACY900', -6 ) ] )
			&& [] === array_filter( D5::$logs, static fn( array $log ): bool => str_starts_with( (string) $log[2], 'CRITICAL' ) && array_key_exists( 'order_id', $log[3] ) ), (string) $response->get_status() );
	} );

	$cell( 'R12c 非 YS 格式號碼兩張單都帶著：一張都不套', static function () use ( $check, $put, $notify, $paid ): void {
		D5::reset();
		foreach ( [ 900, 901 ] as $id ) {
			$put( $id, [ 'gateway_id' => D5::CREDIT, 'payment_method' => D5::CREDIT, 'gateway_trade_no' => 'LEGACY900' ], [ 'newebpay_merchant_order_no' => 'LEGACY900', 'mer_trade_no' => 'LEGACY900' ] );
		}
		$before = D5::$orders;
		$notify( $paid( 'LEGACY900' ), 'r12c-a' );
		$check( 'R12c 非 YS 格式號碼兩張單都帶著：一張都不套', $before === D5::$orders && [] === D5::$lifecycle );
	} );

	// 1.1.0 ADD3（DEV 第 11b 步）：Core 3.0.2.1 站台的訂單表沒有 payuni_mer_trade_no。非 YS 格式的號碼不是本外掛發的，
	// 不得因為查一個不存在的欄位回 500；照乾淨查無回 404、記恰好一筆不帶 order_id 的 CRITICAL。同一份欄位清單下，YS 格式號碼照常入帳（對照）。
	$cell( 'R11b-3021 Core 3.0.2.1 訂單表（DEV 實際欄位）：非 YS 格式、對不到訂單的已付款回 404，記恰好一筆不帶 order_id 的 CRITICAL，不記查單失敗、不送任何 SQL；YS 格式照常入帳（對照）', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200 ): void {
		$number = 'ZZ20261207NOMATCH01';
		D5::reset();
		D5::$schema = D5::DEV_3021_ORDER_COLUMNS;
		$nwp_to_nwp();
		$before   = D5::$orders;
		$response = $notify( $paid( $number ), 'r11b-3021' );
		$crit     = array_values( array_filter( D5::$logs, static fn( array $log ): bool => 'error' === $log[0] && str_starts_with( (string) $log[2], 'CRITICAL' ) ) );
		$context  = $crit[0][3] ?? [];
		$out      = [];
		$out['unmatched'] = 404 === $response->get_status() && 1 === count( $crit ) && $number === ( $context['merchant_order_no'] ?? null )
			&& 'NWP' . substr( $number, -6 ) === ( $context['trade_no'] ?? null ) && ! array_key_exists( 'order_id', $context )
			&& ! D5::logged( 'error', 'Notify order lookup failed' ) && [] === D5::$sql && [] === D5::$schema_misses
			&& '' === $GLOBALS['wpdb']->last_error && [] === D5::$lifecycle && $before === D5::$orders;
		$status = $response->get_status();
		$misses = D5::$schema_misses;
		D5::reset();
		D5::$schema = D5::DEV_3021_ORDER_COLUMNS;
		$nwp_to_nwp();
		$control = $notify( $paid( D5::NEW ), 'r11b-3021-control' );
		$out['control'] = $ok_200( $control ) && 'processing' === D5::$orders[ D5::ID ]['status'] && 1 === count( D5::$lifecycle ) && [] === D5::$schema_misses;
		$check( 'R11b-3021 Core 3.0.2.1 訂單表（DEV 實際欄位）：非 YS 格式、對不到訂單的已付款回 404，記恰好一筆不帶 order_id 的 CRITICAL，不記查單失敗、不送任何 SQL；YS 格式照常入帳（對照）', ! in_array( false, $out, true ),
			json_encode( [ 'out' => $out, 'status' => $status, 'misses' => $misses, 'control_misses' => D5::$schema_misses ], JSON_UNESCAPED_UNICODE ) );
	} );

	$cell( 'R13 從藍新嘗試重付：嘗試鍵歸檔、去重鍵不帶到新嘗試、整單鍵保留、前一次不是藍新不貢獻', static function () use ( $check, $attempt, $put, $repay_keys, $repay_purge, $pay, $has_form, $sent_number ): void {
		D5::reset();
		$a1 = $attempt( 1, 'newebpay', D5::CREDIT );
		$n1 = 'YS57T1700000100';
		$detail = [
			'ys_payment_attempt'              => $a1,
			'mer_trade_no'                    => $n1,
			'newebpay_merchant_order_no'      => $n1,
			'newebpay_operation_key'          => YSPaymentDispatch::operation_key( D5::ID, $a1 ),
			'newebpay_method'                 => 'credit',
			'newebpay_test_mode'              => '1',
			'newebpay_form_created_at'        => '2026-12-02 11:00:00',
			'newebpay_payment_type'           => 'CREDIT',
			'newebpay_callback_at'            => '2026-12-02 11:05:00',
			'newebpay_status_message'         => '授權失敗',
			'payment_provider'                => 'newebpay',
			'trade_no'                        => 'T1',
			'gateway_trade_no'                => 'T1',
			'_ys_newebpay_trade_no'           => 'T1',
			'_ys_newebpay_last_status'        => 'MPG03009',
			'_ys_newebpay_last_action'        => 'MPG03009|MPG03009|T1|',
			'_ys_newebpay_completed_trade_no' => 'T1',
			'newebpay_store'                  => [ 'store_id' => 'S1' ],
			'_ys_newebpay_refunds'            => [ [ 'refund_order_id' => 'R1' ] ],
		];
		$keys = $repay_keys( D5::CREDIT, D5::CREDIT, D5::ID );
		$next = YSPaymentAttempt::begin( $detail, 'newebpay', D5::CREDIT, $keys );
		foreach ( $repay_purge() as $key ) {
			unset( $next[ $key ] );
		}
		$dispatch = YSPaymentDispatch::make( D5::ID, YSPaymentAttempt::current( $next ), D5::CREDIT );
		$next[ YSPaymentDispatch::KEY ] = $dispatch['record'];
		$put( D5::ID, [ 'gateway_id' => D5::CREDIT, 'payment_method' => D5::CREDIT, 'gateway_trade_no' => '' ], $next );

		$archived = $next['ys_payment_attempt_history'][0]['fields'] ?? [];
		$root_clean = true;
		foreach ( [ 'newebpay_merchant_order_no', 'newebpay_operation_key', 'newebpay_method', 'newebpay_test_mode', 'newebpay_form_created_at', 'newebpay_payment_type', 'newebpay_callback_at', 'newebpay_status_message', 'payment_provider' ] as $key ) {
			$root_clean = $root_clean && ! array_key_exists( $key, $next ) && array_key_exists( $key, $archived );
		}

		$result = $pay( D5::ID, $dispatch );
		$bound = D5::detail( D5::ID );
		$dedup_clean = true;
		foreach ( [ '_ys_newebpay_trade_no', '_ys_newebpay_last_status', '_ys_newebpay_last_action', '_ys_newebpay_completed_trade_no' ] as $key ) {
			$dedup_clean = $dedup_clean && ! array_key_exists( $key, $bound );
		}
		$order_wide = [ 'store_id' => 'S1' ] === ( $bound['newebpay_store'] ?? null ) && [ [ 'refund_order_id' => 'R1' ] ] === ( $bound['_ys_newebpay_refunds'] ?? null );
		$other_provider = apply_filters( 'ys_ec_repay_attempt_history_keys', [], D5::PAYUNI, D5::CREDIT, D5::ID );
		$check( 'R13 從藍新嘗試重付：嘗試鍵歸檔、去重鍵不帶到新嘗試、整單鍵保留、前一次不是藍新不貢獻', $root_clean
			&& $n1 === ( $archived['newebpay_merchant_order_no'] ?? null )
			&& $has_form( $result ) && $dedup_clean && $order_wide && $sent_number() === ( $bound['mer_trade_no'] ?? null )
			&& [] === $other_provider,
			sprintf( 'root_clean=%s dedup_clean=%s order_wide=%s other=%s', var_export( $root_clean, true ), var_export( $dedup_clean, true ), var_export( $order_wide, true ), json_encode( $other_provider ) ) );
	} );

	$cell( 'R14 目前嘗試的已付款 notify、重送、return 交錯：core 只被呼叫一次（對照組）', static function () use ( $check, $nwp_to_nwp, $notify, $return, $paid ): void {
		D5::reset();
		$nwp_to_nwp();
		$notify( $paid( D5::NEW ), 'r14-a' );
		$notify( $paid( D5::NEW ), 'r14-a' );
		$return( $paid( D5::NEW ), 'r14-b' );
		$notify( $paid( D5::NEW ), 'r14-c' );
		$check( 'R14 目前嘗試的已付款 notify、重送、return 交錯：core 只被呼叫一次（對照組）', 1 === count( D5::$lifecycle )
			&& 'paid' === D5::$lifecycle[0]['kind'] && false !== D5::$lifecycle[0]['guard'] && 'processing' === D5::$orders[ D5::ID ]['status'] );
	} );

	$cell( 'R15 既有 v10121_notify_trade_status_contract 全部 112 格全綠', static function () use ( $check, $root ): void {
		$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', $root . '/tests/regression/v10121_notify_trade_status_contract.php', '--root=' . $root ];
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$out = (string) stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		$code = proc_close( $process );
		$check( 'R15 既有 v10121_notify_trade_status_contract 全部 112 格全綠', 0 === $code && str_contains( $out, 'PASS=112 FAIL=0' ) );
	} );

	$cell( 'R16 升級前產生、還在付款途中的訂單（沒有 operation key、欄位是占位號碼）：正常入帳', static function () use ( $check, $attempt, $put, $notify, $paid ): void {
		D5::reset();
		$a1 = $attempt( 1, 'newebpay', D5::CREDIT );
		$n = 'YS57T1700000300';
		$put( D5::ID, [ 'gateway_id' => D5::CREDIT, 'payment_method' => D5::CREDIT, 'gateway_trade_no' => $n ], [
			'ys_payment_attempt'         => $a1,
			'mer_trade_no'               => $n,
			'newebpay_merchant_order_no' => $n,
			'newebpay_method'            => 'credit',
			'newebpay_test_mode'         => '1',
			'newebpay_form_created_at'   => '2026-12-02 11:00:00',
			'payment_provider'           => 'newebpay',
		] );
		$notify( $paid( $n ), 'r16-a' );
		$check( 'R16 升級前產生、還在付款途中的訂單（沒有 operation key、欄位是占位號碼）：正常入帳', 1 === count( D5::$lifecycle )
			&& false !== D5::$lifecycle[0]['guard'] && 'processing' === D5::$orders[ D5::ID ]['status'] );
	} );

	$cell( 'R17 訂單已逾時、沒有重付，目前號碼已付款：仍走到 core 已結束訂單收到付款', static function () use ( $check, $nwp_to_nwp, $notify, $paid ): void {
		D5::reset();
		$nwp_to_nwp( 'timeout' );
		$notify( $paid( D5::NEW ), 'r17-a' );
		$check( 'R17 訂單已逾時、沒有重付，目前號碼已付款：仍走到 core 已結束訂單收到付款', 1 === count( D5::$lifecycle )
			&& false !== D5::$lifecycle[0]['guard'] && [ D5::ID ] === D5::$closed_paid_notices );
	} );

	$cell( 'R18 原始碼契約：歸屬與守衛不用時間；三個 lifecycle 都帶守衛；產表單不再 YSOrder::update', static function () use ( $check, $root ): void {
		$attempt_src = (string) @file_get_contents( $root . '/src/Gateway/Newebpay/YSNewebpayPaymentAttempt.php' );
		$handler = (string) file_get_contents( $root . '/src/Gateway/Newebpay/YSNewebpayWebhookHandler.php' );
		// 統一來源的換行，讓 LF 與 CRLF 匯出都能使用同一組比對條件（同 e279ba87 的換行整理）。
		$gateway = str_replace( "\r\n", "\n", (string) file_get_contents( $root . '/src/Gateway/Newebpay/YSNewebpayGatewayBase.php' ) );
		$start = strpos( $gateway, 'public function process_payment(' );
		$end = false === $start ? false : strpos( $gateway, "\n\t}\n", $start );
		$process = false === $start || false === $end ? '' : substr( $gateway, $start, $end - $start );
		$no_time = '' !== $attempt_src
			&& 1 !== preg_match( '/transient|\btime\s*\(|strtotime|_IN_SECONDS|current_time|DateTime|\[\s*[\'"][a-z_]*_at[\'"]\s*\]/i', $attempt_src );
		// 1.1.0 ADD4：守衛之後可再帶這份通知交給 Core 寫的欄位（$core_options）。
		$guards = 1 === preg_match( '/YSPaymentLifecycleService::mark_paid\(\s*\$order_id,\s*\$detail,\s*\$source,\s*\$attempt_guard(?:,\s*\$core_options)?\s*\)/', $handler )
			&& 1 === preg_match( '/YSPaymentLifecycleService::mark_pending_offline\(\s*\$order_id,\s*\$detail,\s*\$source \. \'_pending\',\s*\$attempt_guard(?:,\s*\$core_options)?\s*\)/', $handler )
			&& 1 === preg_match( "/YSPaymentLifecycleService::mark_failed\\([^;]*'failed',\\s*\\\$attempt_guard(?:,\\s*\\\$core_options)?\\s*\\)/s", $handler )
			&& str_contains( $handler, '$attempt_guard = YSNewebpayPaymentAttempt::guard( $order_id, $merchant_order_no );' );
		$no_blind = '' !== $process && ! str_contains( $process, 'YSOrder::update(' ) && str_contains( $process, 'YSPaymentDetailStore::mutate(' ) === false
			&& str_contains( $gateway, 'YSPaymentDetailStore::mutate(' )
			// 1.1.4：回呼補寫付款明細也走 YS CART 的寫入，不自己組 SQL 改訂單表。
			&& str_contains( $handler, 'YSPaymentDetailStore::mutate(' ) && ! str_contains( $handler, '$wpdb' );
		$check( 'R18 原始碼契約：歸屬與守衛不用時間；三個 lifecycle 都帶守衛；產表單不再 YSOrder::update；回呼不自己改訂單表', $no_time && $guards && $no_blind,
			sprintf( 'no_time=%s guards=%s no_blind=%s', var_export( $no_time, true ), var_export( $guards, true ), var_export( $no_blind, true ) ) );
	} );

	$cell( 'R19（第二層）', static function () use ( $xcheck, $dispatch_fixture, $root ): void {
		D5::reset();
		$dispatch = $dispatch_fixture( D5::ID, D5::CREDIT );
		$gateway = new YSNewebpayCreditGateway();
		$results = YSPaymentDispatch::with_context( $dispatch['token'], D5::ID, $dispatch['operation_key'], static fn(): array => [ $gateway->process_payment( D5::ID ), $gateway->process_payment( D5::ID ) ] );
		$numbers = array_column( D5::$mpg_calls, 'MerchantOrderNo' );
		$same = ! empty( $results[0]['success'] ) && ! empty( $results[1]['success'] ) && 2 === count( $numbers ) && $numbers[0] === $numbers[1];
		// 兩站同 ID 同秒：號碼只由訂單 ID 與秒數組成時必然相同。
		$site_unique = ! str_contains( (string) file_get_contents( $root . '/src/Gateway/Newebpay/YSNewebpayGatewayBase.php' ), "substr( 'YS' . \$order_id . 'T' . time(), 0, 30 )" );
		$xcheck( 'R19（第二層）同一次嘗試呼叫兩次 process_payment 應同號；兩站同 ID 同秒應不同號', $same && $site_unique,
			'號碼格式本版不改。觀察：兩次呼叫號碼 ' . implode( '／', $numbers ) . '（號碼含秒數，同一秒內才同號；跨秒時第二次綁定會因號碼不相容被擋、不給表單）；第二次'
			. ( empty( $results[1]['success'] ) ? '回失敗' : '給表單' ) . '；號碼不含站別＝' . var_export( ! $site_unique, true ) );
	} );

	$cell( 'R20（第二層）', static function () use ( $xcheck, $nwp_to_nwp, $notify, $paid ): void {
		D5::reset();
		$nwp_to_nwp();
		// 別站同 ID 同秒簽出同一個號碼：本站無從分辨。
		$notify( $paid( D5::NEW ), 'r20-other-site' );
		$xcheck( 'R20（第二層）別站簽出的已付款結果送到本站不套用', [] === D5::$lifecycle,
			'號碼相撞時第一層分辨不了（另案處理）；號碼不撞時由 R12 的「不認得」擋下。觀察：lifecycle 呼叫 ' . count( D5::$lifecycle ) . ' 次' );
	} );

	// ── R21 外掛回呼補寫付款明細（1.1.4 起走 YS CART 的 YSPaymentDetailStore::mutate()）的資料庫可攜性（MySQL 8.4 原生 JSON 與 MariaDB LONGTEXT；比較語意見 D5::$engine）──
	$engines = [ 'mysql' => 'MySQL 8.4 原生 JSON', 'mariadb' => 'MariaDB LONGTEXT' ];
	$cas_method = new \ReflectionMethod( \YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayWebhookHandler::class, 'cas_update_payment_detail' );
	$cas = static fn( int $id, callable $mutator, array|\Closure $also = [] ): string => (string) $cas_method->invoke( null, $id, $mutator, $also );
	$plugin_updates = static fn(): int => count( array_keys( D5::$sql, 'plugin_update', true ) );

	foreach ( $engines as $engine => $engine_label ) {
		// 1.1.0 ADD4 起外掛交給 Core 前不寫；外掛自己的 CAS 只剩 Core 證實後的已處理標記（同筆已完成、付款號碼欄）。
		$cell( 'R21a（' . $engine_label . '）目前嘗試的已付款 notify：Core 入帳一次，外掛的已處理標記 CAS 寫得進去', static function () use ( $check, $engine, $engine_label, $nwp_to_nwp, $notify, $paid, $ok_200 ): void {
			D5::reset();
			D5::$engine = $engine;
			$nwp_to_nwp();
			$response = $notify( $paid( D5::NEW ), 'r21a-' . $engine );
			$detail = D5::detail( D5::ID );
			$check( 'R21a（' . $engine_label . '）目前嘗試的已付款 notify：Core 入帳一次，外掛的已處理標記 CAS 寫得進去', $ok_200( $response )
				&& 1 === count( D5::$lifecycle ) && 'paid' === D5::$lifecycle[0]['kind'] && true === D5::$lifecycle[0]['guard']
				&& 'processing' === D5::$orders[ D5::ID ]['status'] && 'NWP000500' === D5::$orders[ D5::ID ]['gateway_trade_no']
				&& 'NWP000500' === ( $detail['_ys_newebpay_trade_no'] ?? null ) && 'NWP000500' === ( $detail['_ys_newebpay_completed_trade_no'] ?? null )
				&& 'kept' === ( $detail['fixture_other'] ?? null ) && in_array( 'plugin_update', D5::$sql, true )
				&& ! D5::logged( 'error', 'CRITICAL' ),
				sprintf( 'status=%s lifecycle=%d predicates=%s', D5::$orders[ D5::ID ]['status'], count( D5::$lifecycle ), implode( ',', D5::$plugin_predicates ) ) );
		} );

		$cell( 'R21b（' . $engine_label . '）ATM 取號後繳費：兩次回呼都寫得進去，入帳後記下同筆已完成', static function () use ( $check, $engine, $engine_label, $nwp_to_nwp, $notify, $paid, $take_number, $ok_200 ): void {
			D5::reset();
			D5::$engine = $engine;
			$nwp_to_nwp( 'pending', D5::ATM );
			$issued = $notify( $take_number( D5::NEW ), 'r21b-issue-' . $engine );
			$was_offline = 'offline_payment' === D5::$orders[ D5::ID ]['status'];
			$settled = $notify( $paid( D5::NEW, 'VACC', [ 'CodeNo' => '99887766', 'BankCode' => '012' ] ), 'r21b-paid-' . $engine );
			$kinds = array_column( D5::$lifecycle, 'kind' );
			$check( 'R21b（' . $engine_label . '）ATM 取號後繳費：兩次回呼都寫得進去，入帳後記下同筆已完成', $ok_200( $issued ) && $ok_200( $settled ) && $was_offline
				&& [ 'offline', 'paid' ] === $kinds && 'processing' === D5::$orders[ D5::ID ]['status']
				&& 'NWP000500' === ( D5::detail( D5::ID )['_ys_newebpay_completed_trade_no'] ?? null ),
				sprintf( 'offline=%s lifecycle=%s status=%s', var_export( $was_offline, true ), implode( ',', $kinds ), D5::$orders[ D5::ID ]['status'] ) );
		} );
	}

	$cell( 'R21c（MySQL 8.4 原生 JSON）同值重放：讀回的正規化文字和外掛編碼不同，仍判冪等、不再送 UPDATE', static function () use ( $check, $nwp_to_nwp, $cas, $plugin_updates ): void {
		D5::reset();
		D5::$engine = 'mysql';
		$nwp_to_nwp();
		$mark = static function ( array $detail ): array {
			$detail['_ys_newebpay_last_status'] = 'SUCCESS';
			return $detail;
		};
		$first = $cas( D5::ID, $mark, [ 'gateway_trade_no' => 'NT-57' ] );
		$after_first = D5::$orders[ D5::ID ]['payment_detail'];
		$updates = $plugin_updates();
		$replay = $cas( D5::ID, $mark, [ 'gateway_trade_no' => 'NT-57' ] );
		$check( 'R21c（MySQL 8.4 原生 JSON）同值重放：讀回的正規化文字和外掛編碼不同，仍判冪等、不再送 UPDATE', 'written' === $first && 'written' === $replay
			&& 1 === $updates && $updates === $plugin_updates() && $after_first === D5::$orders[ D5::ID ]['payment_detail']
			&& 'NT-57' === D5::$orders[ D5::ID ]['gateway_trade_no'],
			sprintf( 'first=%s replay=%s updates=%d→%d', $first, $replay, $updates, $plugin_updates() ) );
	} );

	foreach ( $engines as $engine => $engine_label ) {
		$cell( 'R21d（' . $engine_label . '）payment_detail 是 NULL：走 IS NULL 分支、寫成有效 JSON', static function () use ( $check, $engine, $engine_label, $nwp_to_nwp, $cas, $plugin_updates ): void {
			D5::reset();
			D5::$engine = $engine;
			$nwp_to_nwp();
			D5::$orders[ D5::ID ]['payment_detail'] = null;
			$result = $cas( D5::ID, static fn( array $detail ): array => [ '_ys_newebpay_last_status' => 'SUCCESS' ] + $detail );
			$stored = D5::$orders[ D5::ID ]['payment_detail'];
			$check( 'R21d（' . $engine_label . '）payment_detail 是 NULL：走 IS NULL 分支、寫成有效 JSON', 'written' === $result
				&& 1 === $plugin_updates() && [ 'null' ] === D5::$plugin_predicates && is_string( $stored ) && [ '_ys_newebpay_last_status' => 'SUCCESS' ] === json_decode( $stored, true ),
				sprintf( 'result=%s updates=%d stored=%s', $result, $plugin_updates(), json_encode( $stored ) ) );
		} );
	}

	$cell( 'R21e（MariaDB LONGTEXT，沒有 json_valid 檢查的舊表）明細不是有效 JSON：不寫、原文留著（YS CART 的寫入不清掉讀不懂的付款紀錄）', static function () use ( $check, $nwp_to_nwp, $cas, $plugin_updates ): void {
		D5::reset();
		D5::$engine = 'mariadb';
		$nwp_to_nwp();
		D5::$orders[ D5::ID ]['payment_detail'] = '{broken-json';
		$result = $cas( D5::ID, static fn( array $detail ): array => $detail );
		$check( 'R21e（MariaDB LONGTEXT，沒有 json_valid 檢查的舊表）明細不是有效 JSON：不寫、原文留著（YS CART 的寫入不清掉讀不懂的付款紀錄）', 'failed' === $result
			&& 0 === $plugin_updates() && '{broken-json' === D5::$orders[ D5::ID ]['payment_detail'],
			sprintf( 'result=%s stored=%s', $result, json_encode( D5::$orders[ D5::ID ]['payment_detail'] ) ) );
	} );

	$cell( 'R21f（MySQL 8.4 原生 JSON）CAS 讀寫之間別人改了明細：第一次 0 列，重讀重放後兩邊的鍵都在', static function () use ( $check, $nwp_to_nwp, $cas, $plugin_updates ): void {
		D5::reset();
		D5::$engine = 'mysql';
		$nwp_to_nwp();
		$raced = false;
		D5::$before_update = static function ( string $kind, int $id ) use ( &$raced ): mixed {
			if ( 'plugin' === $kind && ! $raced ) {
				$raced = true;
				$detail = D5::detail( $id );
				$detail['concurrent_writer'] = 'kept';
				D5::put_detail( $id, $detail );
			}
			return null;
		};
		$result = $cas( D5::ID, static function ( array $detail ): array {
			$detail['_ys_newebpay_last_status'] = 'SUCCESS';
			return $detail;
		} );
		$detail = D5::detail( D5::ID );
		$check( 'R21f（MySQL 8.4 原生 JSON）CAS 讀寫之間別人改了明細：第一次 0 列，重讀重放後兩邊的鍵都在', $raced && 'written' === $result
			&& 2 === $plugin_updates() && 'kept' === ( $detail['concurrent_writer'] ?? null ) && 'SUCCESS' === ( $detail['_ys_newebpay_last_status'] ?? null ),
			sprintf( 'result=%s updates=%d', $result, $plugin_updates() ) );
	} );

	$cell( 'R21g SQL 失敗立即中止（不重試、資料不變）；連續競爭最多試五次（YS CART 的上限）', static function () use ( $check, $nwp_to_nwp, $cas, $plugin_updates ): void {
		$mark = static function ( array $detail ): array {
			$detail['_ys_newebpay_last_status'] = 'SUCCESS';
			return $detail;
		};
		D5::reset();
		D5::$engine = 'mysql';
		$nwp_to_nwp();
		$before = D5::$orders[ D5::ID ];
		D5::$before_update = static fn( string $kind ): mixed => 'plugin' === $kind ? false : null;
		$sql_false = $cas( D5::ID, $mark );
		$sql_false_ok = 'failed' === $sql_false && 1 === $plugin_updates() && $before === D5::$orders[ D5::ID ];

		D5::reset();
		D5::$engine = 'mysql';
		$nwp_to_nwp();
		D5::$before_update = static function ( string $kind, int $id ): mixed {
			if ( 'plugin' === $kind ) {
				$detail = D5::detail( $id );
				$detail['race'] = ( $detail['race'] ?? 0 ) + 1;
				D5::put_detail( $id, $detail );
			}
			return null;
		};
		$exhausted = $cas( D5::ID, $mark );
		$exhausted_ok = 'failed' === $exhausted && 5 === $plugin_updates();
		$check( 'R21g SQL 失敗立即中止（不重試、資料不變）；連續競爭最多試五次（YS CART 的上限）', $sql_false_ok && $exhausted_ok,
			sprintf( 'sql_false=%s exhausted=%s updates=%d', $sql_false, $exhausted, $plugin_updates() ) );
	} );

	$cell( 'R21h 只補空白的欄位：決定要寫哪些之後別人先填了，不蓋掉別人的，其他空白的照補；已有的藍新交易編號照這份通知換掉', static function () use ( $check, $nwp_to_nwp, $cas ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$orders[ D5::ID ] = [ 'cvs_store_id' => '', 'cvs_store_name' => '', 'gateway_trade_no' => D5::NEW ] + D5::$orders[ D5::ID ];
		$fill = static function ( object $row ): array {
			$columns = [ 'gateway_trade_no' => 'NWP000500' ];
			foreach ( [ 'cvs_store_id' => 'ST-N', 'cvs_store_name' => '門市N' ] as $column => $value ) {
				if ( '' === (string) ( $row->{$column} ?? '' ) ) {
					$columns[ $column ] = $value;
				}
			}
			return $columns;
		};
		$mark = static fn( array $detail ): array => [ '_ys_newebpay_last_status' => 'SUCCESS' ] + $detail;
		D5::$before_core_select = static function (): void {
			D5::$orders[ D5::ID ]['cvs_store_name'] = '別人先填的';
		};
		$result = $cas( D5::ID, $mark, $fill );
		$row    = D5::$orders[ D5::ID ];
		$check( 'R21h 只補空白的欄位：決定要寫哪些之後別人先填了，不蓋掉別人的，其他空白的照補；已有的藍新交易編號照這份通知換掉', 'written' === $result && 'ST-N' === $row['cvs_store_id']
			&& '別人先填的' === $row['cvs_store_name'] && 'NWP000500' === $row['gateway_trade_no'] && 'SUCCESS' === ( D5::detail( D5::ID )['_ys_newebpay_last_status'] ?? null ),
			sprintf( 'result=%s row=%s', $result, json_encode( array_intersect_key( $row, [ 'cvs_store_id' => 1, 'cvs_store_name' => 1, 'gateway_trade_no' => 1 ] ), JSON_UNESCAPED_UNICODE ) ) );
	} );

	$cell( 'R21i 補寫時付款嘗試已經換了：不寫，訂單一個字都沒動', static function () use ( $check, $nwp_to_nwp, $cas ): void {
		D5::reset();
		$nwp_to_nwp();
		$is_current = \YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentAttempt::guard( D5::ID, D5::NEW );
		$mark       = static fn( array $detail, ?object $row = null ): ?array => $is_current( $detail, $row ) ? [ '_ys_newebpay_last_status' => 'SUCCESS' ] + $detail : null;
		D5::$before_core_select = static function (): void {
			D5::$orders[ D5::ID ]['gateway_id']     = D5::PAYUNI;
			D5::$orders[ D5::ID ]['payment_method'] = D5::PAYUNI;
		};
		$gone   = $cas( D5::ID, $mark );
		$detail = D5::detail( D5::ID );
		D5::reset();
		$nwp_to_nwp();
		$same = $cas( D5::ID, $mark );
		$check( 'R21i 補寫時付款嘗試已經換了：不寫，訂單一個字都沒動', 'aborted' === $gone && ! array_key_exists( '_ys_newebpay_last_status', $detail ) && 'written' === $same,
			sprintf( 'gone=%s same=%s', $gone, $same ) );
	} );

	// ── R22 退款只送目前付款嘗試的號碼（GatewayBase::process_refund 用 YSNewebpayPaymentAttempt::current_number）──
	$cell( 'R22a 藍新重付藍新、新嘗試已付款後退款：只送目前號碼（對照組）', static function () use ( $check, $nwp_to_nwp ): void {
		D5::reset();
		$nwp_to_nwp( 'processing' );
		$result = ( new YSNewebpayCreditGateway() )->process_refund( D5::ID, 100.0, 'r22a', [ 'refund_request_id' => 'r22a' ] );
		// 1.1.0：信用卡退款前先查請款狀態，查詢也只用目前號碼。
		$check( 'R22a 藍新重付藍新、新嘗試已付款後退款：只送目前號碼（對照組）', ! empty( $result['success'] ) && [ [ 'credit', D5::NEW, 100 ] ] === D5::$refund_calls
			&& [ D5::NEW ] === array_column( D5::$query_calls, 0 ),
			'refund_calls=' . json_encode( D5::$refund_calls ) . ' query_calls=' . json_encode( D5::$query_calls ) );
	} );

	$cell( 'R22b 目前金流不是藍新（重付到 PayUni 已付款），最上層留著藍新舊號：藍新退款拒絕、0 次對外', static function () use ( $check, $nwp_to_payuni ): void {
		D5::reset();
		$nwp_to_payuni( 'processing', 'PAYUNI-TRADE-9', [ 'mer_trade_no' => 'PU57A', 'trade_no' => 'PAYUNI-TRADE-9', 'gateway_trade_no' => 'PAYUNI-TRADE-9' ] );
		$result = ( new YSNewebpayCreditGateway() )->process_refund( D5::ID, 100.0, 'r22b', [ 'refund_request_id' => 'r22b' ] );
		$check( 'R22b 目前金流不是藍新（重付到 PayUni 已付款），最上層留著藍新舊號：藍新退款拒絕、0 次對外', empty( $result['success'] )
			&& 'rejected_terminal' === ( $result['outcome'] ?? null ) && [] === D5::$refund_calls && [] === D5::$query_calls,
			'outcome=' . json_encode( $result['outcome'] ?? null ) . ' refund_calls=' . json_encode( D5::$refund_calls ) );
	} );

	$cell( 'R22c 目前是藍新嘗試，但最上層兩個號碼鍵不一致：退款拒絕、0 次對外（不猜用哪一個）', static function () use ( $check, $nwp_to_nwp ): void {
		D5::reset();
		$nwp_to_nwp( 'processing' );
		$detail = D5::detail( D5::ID );
		$detail['newebpay_merchant_order_no'] = D5::OLD;
		D5::put_detail( D5::ID, $detail );
		$result = ( new YSNewebpayCreditGateway() )->process_refund( D5::ID, 100.0, 'r22c', [ 'refund_request_id' => 'r22c' ] );
		$check( 'R22c 目前是藍新嘗試，但最上層兩個號碼鍵不一致：退款拒絕、0 次對外（不猜用哪一個）', empty( $result['success'] )
			&& 'rejected_terminal' === ( $result['outcome'] ?? null ) && [] === D5::$refund_calls && [] === D5::$query_calls,
			'refund_calls=' . json_encode( D5::$refund_calls ) );
	} );

	$cell( 'R22d 關掉藍新之後：新訂單選不到，已送出的付款照樣入帳、照樣退款', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200 ): void {
		D5::reset();
		$nwp_to_nwp();
		$gateway = new YSNewebpayCreditGateway();
		$was_on  = $gateway->is_enabled() && $gateway->is_available( [ 'total' => 100 ] );
		D5::$methods_on = false;
		$listed  = $gateway->is_enabled() || $gateway->is_available( [ 'total' => 100 ] );
		$paid_ok = $ok_200( $notify( $paid( D5::NEW ), 'r22d' ) ) && 'processing' === D5::$orders[ D5::ID ]['status'] && 1 === count( D5::$lifecycle );
		$result  = $gateway->process_refund( D5::ID, 100.0, 'r22d', [ 'refund_request_id' => 'r22d' ] );
		$check( 'R22d 關掉藍新之後：新訂單選不到，已送出的付款照樣入帳、照樣退款', $was_on && ! $listed && $paid_ok
			&& $gateway->supports_gateway_refund() && ! empty( $result['success'] ) && [ [ 'credit', D5::NEW, 100 ] ] === D5::$refund_calls,
			sprintf( 'was_on=%s listed=%s paid=%s refund_calls=%s', var_export( $was_on, true ), var_export( $listed, true ), var_export( $paid_ok, true ), json_encode( D5::$refund_calls ) ) );
	} );

	$cell( 'R22e 關掉的付款方式，「金流設置」那一列的說明寫明在哪裡關掉的；直接送出付款被擋', static function () use ( $check ): void {
		D5::reset();
		$gateway = new YSNewebpayCreditGateway();
		$on      = $gateway->get_description();
		D5::$methods_on = false;
		$method_off = $gateway->get_description();
		$sent = $gateway->process_payment( D5::ID );
		D5::$provider_on = false;
		$provider_off = $gateway->get_description();
		$check( 'R22e 關掉的付款方式，「金流設置」那一列的說明寫明在哪裡關掉的；直接送出付款被擋',
			[ '透過藍新 MPG 使用信用卡付款。', '在藍新設定的「金流方式」分頁關閉了，請到那裡打開。', '供應商已關閉，只用來處理先前訂單的退款。' ] === [ $on, $method_off, $provider_off ]
				&& [ 'success' => false, 'message' => '這個付款方式目前沒有開放，請改用其他付款方式。' ] === $sent,
			json_encode( [ $on, $method_off, $provider_off, $sent ], JSON_UNESCAPED_UNICODE ) );
	} );

	// ── R23 失敗、取號回呼在 Core 轉狀態前遇到重付（Core 守衛回 stale）──
	$status_actions = static fn(): array => array_values( array_filter( D5::$actions, static fn( array $a ): bool => 'ys_newebpay_payment_status_changed' === $a[0] ) );
	$cell( 'R23a 失敗回呼：外掛寫入後、Core 轉狀態前顧客改付別家 → Core 回 stale，訂單仍待付款、新嘗試不受影響、沒有帳本', static function () use ( $check, $nwp_to_nwp, $repay_to_payuni, $notify, $failed, $ok_200, $ledger, $status_actions ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$before_lifecycle = $repay_to_payuni;
		$response = $notify( $failed( D5::NEW ), 'r23a' );
		$check( 'R23a 失敗回呼：外掛寫入後、Core 轉狀態前顧客改付別家 → Core 回 stale，訂單仍待付款、新嘗試不受影響、沒有帳本', $ok_200( $response )
			&& 1 === count( D5::$lifecycle ) && 'failed' === D5::$lifecycle[0]['kind'] && false === D5::$lifecycle[0]['guard']
			&& 'pending' === D5::$orders[ D5::ID ]['status'] && D5::PAYUNI === D5::$orders[ D5::ID ]['gateway_id'] && '' === D5::$orders[ D5::ID ]['gateway_trade_no']
			&& [] === $ledger( D5::ID ) && [] === $status_actions()
			&& D5::logged( 'info', '先前付款嘗試的回呼（未付款）', [ 'merchant_order_no' => D5::NEW ] ),
			sprintf( 'lifecycle=%d guard=%s status=%s', count( D5::$lifecycle ), var_export( D5::$lifecycle[0]['guard'] ?? 'none', true ), D5::$orders[ D5::ID ]['status'] ) );
	} );

	$cell( 'R23b 取號回呼（ATM）：外掛寫入後、Core 轉狀態前顧客改付別家 → Core 回 stale，訂單不變成等候付款、沒有帳本', static function () use ( $check, $nwp_to_nwp, $repay_to_payuni, $notify, $take_number, $ok_200, $ledger, $status_actions ): void {
		D5::reset();
		$nwp_to_nwp( 'pending', D5::ATM );
		D5::$before_lifecycle = $repay_to_payuni;
		$response = $notify( $take_number( D5::NEW ), 'r23b' );
		$check( 'R23b 取號回呼（ATM）：外掛寫入後、Core 轉狀態前顧客改付別家 → Core 回 stale，訂單不變成等候付款、沒有帳本', $ok_200( $response )
			&& 1 === count( D5::$lifecycle ) && 'offline' === D5::$lifecycle[0]['kind'] && false === D5::$lifecycle[0]['guard']
			&& 'pending' === D5::$orders[ D5::ID ]['status'] && D5::PAYUNI === D5::$orders[ D5::ID ]['gateway_id']
			&& [] === $ledger( D5::ID ) && [] === $status_actions()
			&& D5::logged( 'info', '先前付款嘗試的回呼（未付款）', [ 'merchant_order_no' => D5::NEW ] ),
			sprintf( 'lifecycle=%d guard=%s status=%s', count( D5::$lifecycle ), var_export( D5::$lifecycle[0]['guard'] ?? 'none', true ), D5::$orders[ D5::ID ]['status'] ) );
	} );

	// ── R24 遲到付款帳本本身就是「舊嘗試」的依據（YSNewebpayPaymentAttempt::is_retired 看帳本）──
	$cell( 'R24 號碼已不在付款嘗試歷史、但已在遲到付款帳本：仍判舊嘗試，下一筆交易記進帳本', static function () use ( $check, $nwp_to_payuni, $notify, $paid, $ok_200, $ledger, $late_events, $no_transition ): void {
		D5::reset();
		$nwp_to_payuni();
		$detail = D5::detail( D5::ID );
		$other = 'YS57T1699999999';
		$detail['ys_payment_attempt_history'][0]['fields'] = [ 'mer_trade_no' => $other, 'gateway_trade_no' => $other ];
		$detail['_ys_newebpay_late_settlements'] = [ D5::OLD => [ 'NWP-PRIOR' => [ 'trade_no' => 'NWP-PRIOR', 'amount' => 100.0 ] ] ];
		D5::put_detail( D5::ID, $detail );
		$response = $notify( $paid( D5::OLD ), 'r24' );
		$rows = $ledger( D5::ID )[ D5::OLD ] ?? [];
		$check( 'R24 號碼已不在付款嘗試歷史、但已在遲到付款帳本：仍判舊嘗試，下一筆交易記進帳本', $ok_200( $response )
			&& [ 'NWP-PRIOR', 'NWP000000' ] === array_keys( $rows ) && 1 === count( $late_events() ) && $no_transition()
			&& ! D5::logged( 'error', '不是這張訂單目前或先前的付款嘗試' ),
			'ledger_keys=' . json_encode( array_keys( $rows ) ) . ' events=' . count( $late_events() ) );
	} );

	// ── R25 Core 沒有 YSOrderStatusSets（3.0.2 以前）時，舊嘗試付款照樣記帳本、寫事件與 log；付款方式關閉 ──
	$cell( 'R25 YS CART 沒有 YSOrderStatusSets：舊號付款記帳本、事件與 log 不缺；付款方式不可用、不產表單', static function () use ( $check, $root, $core ): void {
		$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', __FILE__, '--root=' . $root, '--core=' . $core, '--cell=late-no-status-sets' ];
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$out = stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		proc_close( $process );
		$lines = preg_split( '/\R/', trim( (string) $out ) ) ?: [ '' ];
		$check( 'R25 YS CART 沒有 YSOrderStatusSets：舊號付款記帳本、事件與 log 不缺；付款方式不可用、不產表單', str_contains( (string) $out, 'LATE-NO-SETS-OK' ), (string) end( $lines ) );
	} );

	// ── 回應依已落盤證據、舊格式歷史查找、收款待核收件匣 ──
	// J-01：付款回呼不設重放鍵，去重交給 Core 訂單狀態 CAS 與 handler 的已完成標記。
	$inbox = static function (): array {
		$rows = [];
		foreach ( D5::$options as $name => $value ) {
			if ( str_starts_with( (string) $name, 'ys_newebpay_payment_review_' ) ) {
				$rows[] = $value;
			}
		}
		return $rows;
	};
	// 收款待核已拆：$inbox() 一律該是空的（留著當「沒有寫收款待核 option」的斷言）。
	// 對得到單、沒入帳的已付款改記訂單事件 newebpay_unapplied_paid；$options_written 列出替身預設以外寫過的 option。
	$unapplied_events = static fn(): array => array_values( array_filter( D5::$events, static fn( array $e ): bool => 'newebpay_unapplied_paid' === $e['action'] ) );
	$options_written  = static fn(): array => array_values( array_diff( array_keys( D5::$options ), [ 'admin_email', 'blogname' ] ) );
	// 外掛寄的店家信＝Core 範本 admin_payment_settlement_unresolved（Core 沒有這個 API 時退回 wp_mail）。
	$store_notices = static fn(): array => array_values( array_filter( D5::$core_mails, static fn( array $m ): bool => 'admin_payment_settlement_unresolved' === $m['key'] ) );
	// UNKNOWN 已付款的「已通知」認領（付款明細，鍵＝訂單事件冪等鍵）。
	$notice_claims = static fn( int $id ): array => is_array( D5::detail( $id )['_ys_newebpay_unapplied_notices'] ?? null ) ? D5::detail( $id )['_ys_newebpay_unapplied_notices'] : [];
	// 卡號、加密原文與簽章不得出現在 log、訂單事件與店家信。
	$secret_free = static function ( array $needles = [] ): bool {
		$blob = (string) json_encode( [ D5::$logs, D5::$events, D5::$core_mails, D5::$mails ], JSON_UNESCAPED_UNICODE );
		foreach ( array_merge( [ 'Card6No', 'Card4No', 'C6X5521', 'C4X9137', 'TradeInfo', 'TradeSha', 'HashKey', 'HashIV' ], $needles ) as $needle ) {
			if ( str_contains( $blob, $needle ) ) {
				return false;
			}
		}
		return true;
	};
	// 控制器沒有呼叫任何重放介面（reserve、commit_replay、release_replay、check_replay）。
	$no_replay_key = static fn(): bool => [] === D5::$guard_calls;
	$status_is = static fn( \WP_REST_Response $r, int $code ): bool => $code === $r->get_status();

	// 1.1.0 ADD3（DEV 第 10 步）：訂單上的付款號碼（gateway_trade_no 欄）只記 YS CART 證實的那一份通知。
	// DEV：已付款訂單（實付 …039）再收到第 5 步那份錯金額通知（…038），YS CART 拒收，欄位卻被改成 …038。
	// 這裡用 lifecycle 替身回 rejected 模擬 YS CART 的金額不符拒收（Core 冪等分支金額不符回 REJECTED）。
	$cell( 'R10-ADD3 被 YS CART 拒收的已付款通知不改訂單的付款號碼：已付款（實付 NWP000039）收到錯金額 NWP000038、待付款收到錯金額，欄位都不變；YS CART 入帳時寫這份通知的交易編號；冪等時只補還是商店訂單編號（或空白）的欄位，不蓋掉已記的交易編號', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $unapplied_events ): void {
		$with_trade = static function ( string $trade, int $amount ) use ( $paid ): array {
			$payload = $paid( D5::NEW );
			$payload['Result']['TradeNo'] = $trade;
			$payload['Result']['Amt']     = $amount;
			return $payload;
		};
		$out = [];
		$seen = [];

		// a) DEV 第 10 步：已付款訂單，實付 NWP000039 已記在欄位；同一嘗試的錯金額通知 NWP000038 被拒收。
		D5::reset();
		$nwp_to_nwp( 'processing' );
		D5::$orders[ D5::ID ]['gateway_trade_no'] = 'NWP000039';
		D5::$lifecycle_force = [ 'rejected' ];
		$response = $notify( $with_trade( 'NWP000038', 37 ), 'r10-paid-rejected' );
		$seen['paid_rejected'] = D5::$orders[ D5::ID ]['gateway_trade_no'];
		$out['paid_rejected'] = $ok_200( $response ) && 'NWP000039' === D5::$orders[ D5::ID ]['gateway_trade_no'] && 'processing' === D5::$orders[ D5::ID ]['status']
			&& 1 === count( D5::$lifecycle ) && 1 === count( $unapplied_events() );

		// b) DEV 第 5 步：待付款訂單收到錯金額，被拒收；欄位仍是綁定時寫的商店訂單編號。
		D5::reset();
		$nwp_to_nwp();
		D5::$lifecycle_force = [ 'rejected' ];
		$response = $notify( $with_trade( 'NWP000038', 37 ), 'r10-pending-rejected' );
		$seen['pending_rejected'] = D5::$orders[ D5::ID ]['gateway_trade_no'];
		$out['pending_rejected'] = $ok_200( $response ) && D5::NEW === D5::$orders[ D5::ID ]['gateway_trade_no'] && 'pending' === D5::$orders[ D5::ID ]['status']
			&& 1 === count( $unapplied_events() );

		// c) 對照：待付款訂單收到正確金額，YS CART 入帳，欄位是這份通知的交易編號。
		D5::reset();
		$nwp_to_nwp();
		$response = $notify( $with_trade( 'NWP000039', 100 ), 'r10-applied' );
		$seen['applied'] = D5::$orders[ D5::ID ]['gateway_trade_no'];
		$out['applied'] = $ok_200( $response ) && 'NWP000039' === D5::$orders[ D5::ID ]['gateway_trade_no'] && 'processing' === D5::$orders[ D5::ID ]['status'];

		// d) YS CART 冪等（訂單已付款、欄位還是商店訂單編號，例如第一次的標記沒寫成）：補上這份通知的交易編號。
		D5::reset();
		$nwp_to_nwp( 'processing' );
		$response = $notify( $with_trade( 'NWP000039', 100 ), 'r10-idempotent-fill' );
		$seen['idempotent_fill'] = D5::$orders[ D5::ID ]['gateway_trade_no'];
		$out['idempotent_fill'] = $ok_200( $response ) && 'NWP000039' === D5::$orders[ D5::ID ]['gateway_trade_no'];

		// e) YS CART 冪等、欄位已是別的交易編號：不蓋掉（欄位記的是 YS CART 入帳的那一份）。
		D5::reset();
		$nwp_to_nwp( 'processing' );
		D5::$orders[ D5::ID ]['gateway_trade_no'] = 'NWP000039';
		$response = $notify( $with_trade( 'NWP000041', 100 ), 'r10-idempotent-keep' );
		$seen['idempotent_keep'] = D5::$orders[ D5::ID ]['gateway_trade_no'];
		$out['idempotent_keep'] = $ok_200( $response ) && 'NWP000039' === D5::$orders[ D5::ID ]['gateway_trade_no'];

		// f) YS CART 這一次轉了狀態（applied）：一律記這份通知的交易編號，欄位原本是別的交易編號（例如先前回呼記下的）也換掉。
		D5::reset();
		$nwp_to_nwp();
		D5::$orders[ D5::ID ]['gateway_trade_no'] = 'NWP000050';
		$response = $notify( $with_trade( 'NWP000051', 100 ), 'r10-applied-over-trade' );
		$seen['applied_over_trade'] = D5::$orders[ D5::ID ]['gateway_trade_no'];
		$out['applied_over_trade'] = $ok_200( $response ) && 'NWP000051' === D5::$orders[ D5::ID ]['gateway_trade_no'] && 'processing' === D5::$orders[ D5::ID ]['status'];

		// g) 通知沒有 TradeNo、YS CART 入帳：沒有交易編號可記，欄位維持綁定時的商店訂單編號（不寫成空字串）。
		D5::reset();
		$nwp_to_nwp();
		$response = $notify( $with_trade( '', 100 ), 'r10-applied-no-trade' );
		$seen['applied_no_trade'] = D5::$orders[ D5::ID ]['gateway_trade_no'];
		$out['applied_no_trade'] = $ok_200( $response ) && D5::NEW === D5::$orders[ D5::ID ]['gateway_trade_no'] && 'processing' === D5::$orders[ D5::ID ]['status'];

		$check( 'R10-ADD3 被 YS CART 拒收的已付款通知不改訂單的付款號碼：已付款（實付 NWP000039）收到錯金額 NWP000038、待付款收到錯金額，欄位都不變；YS CART 入帳時寫這份通知的交易編號；冪等時只補還是商店訂單編號（或空白）的欄位，不蓋掉已記的交易編號', ! in_array( false, $out, true ),
			json_encode( [ 'out' => $out, 'gateway_trade_no' => $seen ], JSON_UNESCAPED_UNICODE ) );
	} );

	// 1.1.0 ADD4：被 YS CART 拒收的通知不改訂單。外掛交給 Core 前不寫任何欄位；這份通知要記的付款明細鍵與門市、物流單號欄
	// 交給 Core 在接受時一起寫（規則同 gateway_trade_no）。拒收的事實照舊記在訂單事件與 log。
	// 每個欄位一格：六種情境（已付款收到錯金額、待付款收到錯金額、已結束的訂單收到付款、已付款收到失敗、已付款收到取號、Core 未證實）
	// 下這個欄位都和通知到達前一樣。訂單上原本的值刻意都和通知的值不同（付款明細的商店訂單編號原本不存在），寫了就看得出來。
	$add4_detail_keys = [ '_ys_newebpay_trade_no', '_ys_newebpay_last_status', 'newebpay_merchant_order_no', 'newebpay_payment_type', 'newebpay_callback_at', 'newebpay_status_message', 'newebpay_store', 'shipping' ];
	$add4_columns     = [ 'cvs_store_id', 'cvs_store_name', 'cvs_store_addr', 'tracking_number' ];
	$add4_fields = static function ( int $id ) use ( $add4_detail_keys, $add4_columns ): array {
		$detail = D5::detail( $id );
		$out = [];
		foreach ( $add4_detail_keys as $key ) {
			$out[ $key ] = array_key_exists( $key, $detail ) ? $detail[ $key ] : '(absent)';
		}
		foreach ( $add4_columns as $column ) {
			$out[ $column ] = array_key_exists( $column, D5::$orders[ $id ] ) ? D5::$orders[ $id ][ $column ] : '(absent)';
		}
		return $out;
	};
	// 通知帶超商門市與物流單號（藍新超商取貨付款的回傳欄位），交易編號、金額與訊息可指定。
	$add4_notice = static function ( array $payload, string $trade, int $amount, string $suffix = 'N' ): array {
		$payload['Result'] = [
			'TradeNo'     => $trade,
			'Amt'         => $amount,
			'StoreCode'   => 'ST-' . $suffix,
			'StoreName'   => '門市' . $suffix,
			'StoreAddr'   => '地址' . $suffix,
			'StoreType'   => '1',
			'CVSCOMName'  => '收件人' . $suffix,
			'CVSCOMPhone' => '0900' . $suffix,
			'LgsNo'       => 'LG-' . $suffix,
			'LgsType'     => 'C2C',
			'TradeType'   => '1',
		] + $payload['Result'];
		$payload['Message'] = (string) ( $payload['Message'] ?? '' ) . $suffix;
		return $payload;
	};
	// 訂單上已記先前那份通知的值（每一欄都和新通知不同）。
	$add4_recorded = static function ( string $status, string $gateway = D5::CREDIT ) use ( $nwp_to_nwp ): void {
		$nwp_to_nwp( $status, $gateway );
		D5::$orders[ D5::ID ] = [ 'cvs_store_id' => 'ST-OLD', 'cvs_store_name' => '門市OLD', 'cvs_store_addr' => '地址OLD', 'tracking_number' => 'LG-OLD' ] + D5::$orders[ D5::ID ];
		$detail = D5::detail( D5::ID );
		unset( $detail['newebpay_merchant_order_no'] );
		D5::put_detail( D5::ID, [
			'_ys_newebpay_trade_no'           => 'NWP000039',
			'_ys_newebpay_last_status'        => 'PRIOR-STATUS',
			'newebpay_payment_type'           => 'PRIOR-TYPE',
			'newebpay_callback_at'            => '2026-12-02 11:30:00',
			'newebpay_status_message'         => 'PRIOR-MESSAGE',
			'shipping'                        => [ 'provider' => 'newebpay', 'store_id' => 'ST-OLD' ],
			'_ys_newebpay_last_action'        => 'SUCCESS|SUCCESS|NWP000039|2026-12-02 11:30:00',
			'_ys_newebpay_completed_trade_no' => 'NWP000039',
		] + $detail );
	};
	$add4_runs = [];
	$add4_error = '';
	try {
		$scenarios = [
			// 已付款訂單收到同一嘗試的錯金額通知（Core 冪等分支金額不符回 REJECTED，這裡用替身指定）。
			'paid_wrong_amount'    => [ 'processing', D5::CREDIT, $add4_notice( $paid( D5::NEW, 'CVSCOM' ), 'NWP000038', 37 ), [ 'rejected' ], 200 ],
			// 待付款訂單收到錯金額通知。
			'pending_wrong_amount' => [ 'pending', D5::CREDIT, $add4_notice( $paid( D5::NEW, 'CVSCOM' ), 'NWP000038', 37 ), [ 'rejected' ], 200 ],
			// 已結束（取消）的訂單收到付款：Core 拒收，只寫它自己的「已通知」認領。
			'closed_paid'          => [ 'cancelled', D5::CREDIT, $add4_notice( $paid( D5::NEW, 'CVSCOM' ), 'NWP000038', 100 ), [], 200 ],
			// 已付款訂單收到失敗通知：Core 禁止的轉換。
			'paid_failed'          => [ 'processing', D5::CREDIT, $add4_notice( $failed( D5::NEW ), 'NWP000038', 100 ), [], 200 ],
			// 已付款訂單收到取號通知：Core 禁止的轉換。
			'paid_take_number'     => [ 'processing', D5::ATM, $add4_notice( $take_number( D5::NEW ), 'NWP000038', 100 ), [], 200 ],
			// Core 沒有證實（lost）：回 500 讓藍新重送。
			'core_lost'            => [ 'pending', D5::CREDIT, $add4_notice( $paid( D5::NEW, 'CVSCOM' ), 'NWP000038', 100 ), [ 'lost' ], 500 ],
		];
		foreach ( $scenarios as $name => [ $status, $gateway, $payload, $force, $code ] ) {
			D5::reset();
			$add4_recorded( $status, $gateway );
			D5::$lifecycle_force = $force;
			$before   = $add4_fields( D5::ID );
			$response = $notify( $payload, 'r10-add4-' . $name );
			$add4_runs[ $name ] = [
				'before'    => $before,
				'after'     => $add4_fields( D5::ID ),
				'status'    => $response->get_status(),
				'code'      => $code,
				'lifecycle' => count( D5::$lifecycle ),
				'events'    => count( $unapplied_events() ),
				'start'     => $status,
				'order'     => D5::$orders[ D5::ID ]['status'],
				'trade_col' => D5::$orders[ D5::ID ]['gateway_trade_no'],
			];
		}
	} catch ( \Throwable $error ) {
		$add4_error = get_class( $error ) . '：' . $error->getMessage();
	}
	foreach ( array_merge( $add4_detail_keys, $add4_columns ) as $add4_field ) {
		$add4_label = 'R10-ADD4 拒收時不變：' . $add4_field . '（已付款收到錯金額、待付款收到錯金額、已結束的訂單收到付款、已付款收到失敗、已付款收到取號、Core 未證實；訂單狀態與付款號碼欄也不變，已付款的拒收記一筆訂單事件）';
		$cell( $add4_label, static function () use ( $check, $add4_label, $add4_field, &$add4_runs, $add4_error ): void {
			$ok = '' === $add4_error && 6 === count( $add4_runs );
			$seen = [];
			foreach ( $add4_runs as $name => $run ) {
				$same = $run['before'][ $add4_field ] === $run['after'][ $add4_field ];
				$seen[ $name ] = $same ? 'same' : [ 'before' => $run['before'][ $add4_field ], 'after' => $run['after'][ $add4_field ] ];
				$ok = $ok && $same && $run['code'] === $run['status'] && 1 === $run['lifecycle'] && D5::NEW === $run['trade_col']
					&& $run['start'] === $run['order']
					&& ( str_starts_with( $name, 'paid_wrong' ) || str_starts_with( $name, 'pending_wrong' ) ? 1 === $run['events'] : true );
			}
			$check( $add4_label, $ok, '' !== $add4_error ? $add4_error : json_encode( $seen, JSON_UNESCAPED_UNICODE ) );
		} );
	}

	$cell( 'R10-ADD4 Core 接受才寫：待付款收到超商取貨付款、取號、失敗通知，交給 Core 前外掛不送任何 UPDATE；12 個欄位都是這份通知的值，門市與物流單號在 Core 改狀態的那一刻已在訂單列上（Core 的狀態 hook 讀得到）', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $failed, $take_number, $add4_notice, $add4_fields, $ok_200 ): void {
		$expected_columns = [ 'cvs_store_id' => 'ST-N', 'cvs_store_name' => '門市N', 'cvs_store_addr' => '地址N', 'tracking_number' => 'LG-N' ];
		$out = [];
		foreach ( [
			'paid'         => [ D5::CREDIT, $add4_notice( $paid( D5::NEW, 'CVSCOM' ), 'NWP000039', 100 ), 'processing', 'SUCCESS', 'CVSCOM', '授權成功N' ],
			'take_number'  => [ D5::ATM, $add4_notice( $take_number( D5::NEW ), 'NWP000039', 100 ), 'offline_payment', 'SUCCESS', 'VACC', '取號成功N' ],
			'failed'       => [ D5::CREDIT, $add4_notice( $failed( D5::NEW ), 'NWP000039', 100 ), 'failed', 'MPG03009', 'CREDIT', '交易失敗N' ],
		] as $name => [ $gateway, $payload, $target, $status, $type, $message ] ) {
			D5::reset();
			$nwp_to_nwp( 'pending', $gateway );
			D5::$orders[ D5::ID ] = [ 'cvs_store_id' => '', 'cvs_store_name' => '', 'cvs_store_addr' => '', 'tracking_number' => '' ] + D5::$orders[ D5::ID ];
			$writes_before_core = null;
			D5::$before_lifecycle = static function () use ( &$writes_before_core ): void {
				$writes_before_core = count( array_keys( D5::$sql, 'plugin_update', true ) );
			};
			$response = $notify( $payload, 'r10-add4-applied-' . $name );
			$fields   = $add4_fields( D5::ID );
			$row      = D5::$lifecycle[0]['row_after'] ?? [];
			$shipping = is_array( $fields['shipping'] ) ? $fields['shipping'] : [];
			$store    = is_array( $fields['newebpay_store'] ) ? $fields['newebpay_store'] : [];
			$out[ $name ] = [
				'response'   => $ok_200( $response ),
				'no_prewrite'=> 0 === $writes_before_core,
				'status'     => $target === D5::$orders[ D5::ID ]['status'],
				'detail'     => 'NWP000039' === $fields['_ys_newebpay_trade_no'] && $status === $fields['_ys_newebpay_last_status']
					&& D5::NEW === $fields['newebpay_merchant_order_no'] && $type === $fields['newebpay_payment_type']
					&& D5::NOW === $fields['newebpay_callback_at'] && $message === $fields['newebpay_status_message']
					&& 'ST-N' === ( $store['store_id'] ?? null ) && 'LG-N' === ( $store['lgs_no'] ?? null )
					&& 'ST-N' === ( $shipping['store_id'] ?? null ) && 'LG-N' === ( $shipping['tracking_number'] ?? null ),
				'columns'    => array_intersect_key( $fields, $expected_columns ) === $expected_columns,
				'row_at_status_change' => $target === ( $row['status'] ?? null ) && array_intersect_key( $row, $expected_columns ) === $expected_columns,
			];
		}
		$ok = true;
		foreach ( $out as $flags ) {
			$ok = $ok && ! in_array( false, $flags, true );
		}
		$check( 'R10-ADD4 Core 接受才寫：待付款收到超商取貨付款、取號、失敗通知，交給 Core 前外掛不送任何 UPDATE；12 個欄位都是這份通知的值，門市與物流單號在 Core 改狀態的那一刻已在訂單列上（Core 的狀態 hook 讀得到）', $ok, json_encode( $out, JSON_UNESCAPED_UNICODE ) );
	} );

	$cell( 'R10-ADD4 Core 冪等只補空白：已付款訂單再收到同一嘗試的通知，已記的付款方式、商店訂單編號、門市資料與門市名稱欄不蓋掉，空白的補上並寫已處理標記；_ys_newebpay_trade_no 已是別筆時整句不寫（不補標記、不補付款號碼）', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $add4_notice, $add4_fields, $ok_200 ): void {
		$out = [];

		// a) 先前那份通知的已處理標記沒寫成（_ys_newebpay_trade_no 不在、狀態訊息空白），門市名稱欄已記、其餘門市欄空白。
		D5::reset();
		$nwp_to_nwp( 'processing' );
		D5::$orders[ D5::ID ] = [ 'cvs_store_id' => '', 'cvs_store_name' => '門市OLD', 'cvs_store_addr' => '', 'tracking_number' => '' ] + D5::$orders[ D5::ID ];
		D5::put_detail( D5::ID, [
			'newebpay_payment_type'   => 'PRIOR-TYPE',
			'newebpay_status_message' => '',
			'shipping'                => [ 'provider' => 'newebpay', 'store_id' => 'ST-OLD' ],
		] + D5::detail( D5::ID ) );
		$response = $notify( $add4_notice( $paid( D5::NEW, 'CVSCOM' ), 'NWP000039', 100 ), 'r10-add4-fill' );
		$fields   = $add4_fields( D5::ID );
		$detail   = D5::detail( D5::ID );
		$out['fill'] = [
			'response'  => $ok_200( $response ),
			'lifecycle' => 1 === count( D5::$lifecycle ) && false === D5::$lifecycle[0]['patch'] && [] === D5::$lifecycle[0]['columns'],
			'filled'    => 'NWP000039' === $fields['_ys_newebpay_trade_no'] && 'SUCCESS' === $fields['_ys_newebpay_last_status']
				&& D5::NOW === $fields['newebpay_callback_at'] && '授權成功N' === $fields['newebpay_status_message']
				&& 'ST-N' === $fields['cvs_store_id'] && '地址N' === $fields['cvs_store_addr'] && 'LG-N' === $fields['tracking_number']
				&& '門市N' === ( $fields['shipping']['store_name'] ?? null ),
			'kept'      => 'PRIOR-TYPE' === $fields['newebpay_payment_type'] && D5::NEW === $fields['newebpay_merchant_order_no']
				&& [ 'store_id' => 'S1' ] === $fields['newebpay_store'] && '門市OLD' === $fields['cvs_store_name']
				&& 'ST-OLD' === ( $fields['shipping']['store_id'] ?? null ),
			'marked'    => 'NWP000039' === ( $detail['_ys_newebpay_completed_trade_no'] ?? null ) && isset( $detail['_ys_newebpay_last_action'] )
				&& 'NWP000039' === D5::$orders[ D5::ID ]['gateway_trade_no'],
		];

		// b) _ys_newebpay_trade_no 已是別筆（NWP000040，Core 先前入帳那一筆的標記沒寫成）：這份 NWP000041 不改任何欄位、不寫標記、不補付款號碼。
		D5::reset();
		$nwp_to_nwp( 'processing' );
		D5::put_detail( D5::ID, [ '_ys_newebpay_trade_no' => 'NWP000040' ] + D5::detail( D5::ID ) );
		// 只看外掛寫的欄位與標記（Core 冪等合併自己的 DTO 欄位是基底既有行為，另上 Core 卡）。
		$plugin_view = static function () use ( $add4_fields ): array {
			$detail = D5::detail( D5::ID );
			return $add4_fields( D5::ID ) + [
				'last_action' => $detail['_ys_newebpay_last_action'] ?? '(absent)',
				'completed'   => $detail['_ys_newebpay_completed_trade_no'] ?? '(absent)',
				'trade_col'   => D5::$orders[ D5::ID ]['gateway_trade_no'],
			];
		};
		$before   = $plugin_view();
		$response = $notify( $add4_notice( $paid( D5::NEW, 'CVSCOM' ), 'NWP000041', 100 ), 'r10-add4-other-trade' );
		$out['other_trade'] = [
			'response'  => $ok_200( $response ),
			'unchanged' => $before === $plugin_view() && D5::NEW === D5::$orders[ D5::ID ]['gateway_trade_no'],
			'warned'    => D5::logged( 'warning', '已處理標記未寫入' ),
		];

		$ok = true;
		foreach ( $out as $flags ) {
			$ok = $ok && ! in_array( false, $flags, true );
		}
		$check( 'R10-ADD4 Core 冪等只補空白：已付款訂單再收到同一嘗試的通知，已記的付款方式、商店訂單編號、門市資料與門市名稱欄不蓋掉，空白的補上並寫已處理標記；_ys_newebpay_trade_no 已是別筆時整句不寫（不補標記、不補付款號碼）', $ok, json_encode( $out, JSON_UNESCAPED_UNICODE ) );
	} );

	// 付款後狀態（待出貨、出貨中、已出貨、已完成）的單，先前那份已付款的已處理標記沒寫成，又收到同一嘗試的已付款：
	// Core 對付款後狀態走收據重放的冪等分支，外掛若交了覆寫與門市欄，Core 照樣會寫進去。
	// 所以外掛要把付款後狀態也當成已在目標狀態：不交給 Core，Core 證實後只補空白（同上一格的處理中）。
	$cell( 'R10-ADD4 付款後狀態的重送：待出貨、出貨中、已出貨、已完成等付款後狀態的單收到同一嘗試的已付款（先前那份的標記沒寫成），外掛不交覆寫與門市欄給 Core、訂單狀態不變；已記的付款方式、門市資料、門市名稱與物流單號不蓋掉，空白的補上並寫已處理標記與付款號碼', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $add4_notice, $add4_fields, $ok_200 ): void {
		$out = [];
		foreach ( [ 'paid', 'awaiting_ship', 'shipping', 'shipped', 'completed' ] as $status ) {
			D5::reset();
			$nwp_to_nwp( $status );
			D5::$orders[ D5::ID ] = [ 'cvs_store_id' => '', 'cvs_store_name' => '門市OLD', 'cvs_store_addr' => '', 'tracking_number' => 'LG-OLD' ] + D5::$orders[ D5::ID ];
			D5::put_detail( D5::ID, [
				'newebpay_payment_type'   => 'PRIOR-TYPE',
				'newebpay_status_message' => '',
				'shipping'                => [ 'provider' => 'newebpay', 'store_id' => 'ST-OLD' ],
			] + D5::detail( D5::ID ) );
			$response = $notify( $add4_notice( $paid( D5::NEW, 'CVSCOM' ), 'NWP000039', 100 ), 'r10-add4-after-paid-' . $status );
			$fields   = $add4_fields( D5::ID );
			$detail   = D5::detail( D5::ID );
			$out[ $status ] = [
				'response'  => $ok_200( $response ),
				'lifecycle' => 1 === count( D5::$lifecycle ) && 'paid' === D5::$lifecycle[0]['kind']
					&& false === D5::$lifecycle[0]['patch'] && [] === D5::$lifecycle[0]['columns'],
				'status'    => $status === D5::$orders[ D5::ID ]['status'],
				'filled'    => 'NWP000039' === $fields['_ys_newebpay_trade_no'] && 'SUCCESS' === $fields['_ys_newebpay_last_status']
					&& D5::NOW === $fields['newebpay_callback_at'] && '授權成功N' === $fields['newebpay_status_message']
					&& 'ST-N' === $fields['cvs_store_id'] && '地址N' === $fields['cvs_store_addr']
					&& '門市N' === ( $fields['shipping']['store_name'] ?? null ),
				'kept'      => 'PRIOR-TYPE' === $fields['newebpay_payment_type'] && D5::NEW === $fields['newebpay_merchant_order_no']
					&& [ 'store_id' => 'S1' ] === $fields['newebpay_store'] && '門市OLD' === $fields['cvs_store_name']
					&& 'LG-OLD' === $fields['tracking_number'] && 'ST-OLD' === ( $fields['shipping']['store_id'] ?? null ),
				'marked'    => 'NWP000039' === ( $detail['_ys_newebpay_completed_trade_no'] ?? null ) && isset( $detail['_ys_newebpay_last_action'] )
					&& 'NWP000039' === D5::$orders[ D5::ID ]['gateway_trade_no'],
			];
		}
		$ok = 5 === count( $out );
		foreach ( $out as $flags ) {
			$ok = $ok && ! in_array( false, $flags, true );
		}
		$check( 'R10-ADD4 付款後狀態的重送：待出貨、出貨中、已出貨、已完成等付款後狀態的單收到同一嘗試的已付款（先前那份的標記沒寫成），外掛不交覆寫與門市欄給 Core、訂單狀態不變；已記的付款方式、門市資料、門市名稱與物流單號不蓋掉，空白的補上並寫已處理標記與付款號碼', $ok, json_encode( $out, JSON_UNESCAPED_UNICODE ) );
	} );

	// 藍新 MPG 的回傳有兩組門市：超商代碼繳費的 StoreType、StoreID 是顧客繳費的門市；超商取貨的 StoreCode、StoreName、StoreAddr
	// 才是取貨門市。繳費門市另外記（newebpay_pay_store），不寫進訂單的取貨門市欄、newebpay_store 與 shipping。
	$pay_store_label = 'R10-ADD5 超商代碼付款通知帶的門市是繳費門市：不改訂單的取貨門市欄、不進 newebpay_store 與 shipping，另記在 newebpay_pay_store（YS CART 入帳時、只補空白時都一樣）；取貨門市照舊只認 StoreCode 那一組';
	$cell( $pay_store_label, static function () use ( $check, $pay_store_label, $nwp_to_nwp, $notify, $paid, $ok_200 ): void {
		$pickup  = [ 'cvs_store_id' => 'PICKUP001', 'cvs_store_name' => '取貨門市', 'cvs_store_addr' => '取貨地址', 'tracking_number' => 'LG-PICKUP' ];
		$blank   = [ 'cvs_store_id' => '', 'cvs_store_name' => '', 'cvs_store_addr' => '', 'tracking_number' => '' ];
		$seven   = [ 'StoreType' => '1', 'StoreID' => 'PAY7777', 'CodeNo' => 'LLL22251222001' ];
		$family  = [ 'StoreType' => '2', 'StoreID' => '全家繳費店', 'CodeNo' => 'FFF22251222001' ];
		$both    = [ 'StoreCode' => 'ST-N', 'StoreName' => '門市N', 'StoreAddr' => '地址N', 'StoreType' => '全家', 'StoreID' => 'PAY7777' ];
		$chosen  = [ 'cvs_store_id' => 'ST-N', 'cvs_store_name' => '門市N', 'cvs_store_addr' => '地址N', 'tracking_number' => '' ];
		$out     = [];
		foreach ( [
			// 情境 => [ 訂單狀態, 訂單原本的取貨門市, 通知, 之後的取貨門市, 付款明細的取貨門市代號與類別, 繳費門市 ]
			'applied_seven'  => [ 'offline_payment', $pickup, $seven, $pickup, [ null, null ], [ 'store_id' => 'PAY7777', 'store_type' => '1' ] ],
			'applied_family' => [ 'offline_payment', $pickup, $family, $pickup, [ null, null ], [ 'store_id' => '全家繳費店', 'store_type' => '2' ] ],
			'fill_pickup'    => [ 'processing', $pickup, $seven, $pickup, [ null, null ], [ 'store_id' => 'PAY7777', 'store_type' => '1' ] ],
			'fill_blank'     => [ 'processing', $blank, $seven, $blank, [ null, null ], [ 'store_id' => 'PAY7777', 'store_type' => '1' ] ],
			'both_groups'    => [ 'offline_payment', $blank, $both, $chosen, [ 'ST-N', '全家' ], [ 'store_id' => 'PAY7777' ] ],
			'no_store'       => [ 'offline_payment', $pickup, [], $pickup, [ null, null ], null ],
		] as $name => [ $status, $before, $extra, $after, [ $store_id, $store_type ], $pay_store ] ) {
			D5::reset();
			$nwp_to_nwp( $status, 'ys_ec_newebpay_cvs' );
			D5::$orders[ D5::ID ] = $before + D5::$orders[ D5::ID ];
			$detail = D5::detail( D5::ID );
			unset( $detail['newebpay_store'], $detail['shipping'] );
			D5::put_detail( D5::ID, $detail );
			$response = $notify( $paid( D5::NEW, 'CVS', $extra ), 'r10-add5-' . $name );
			$detail   = D5::detail( D5::ID );
			$store    = $detail['newebpay_store'] ?? [];
			$shipping = $detail['shipping'] ?? [];
			$out[ $name ] = [
				'response'  => $ok_200( $response ) && 'processing' === D5::$orders[ D5::ID ]['status'],
				'pickup'    => $after === array_intersect_key( D5::$orders[ D5::ID ], $after ),
				'detail'    => $store_id === ( $store['store_id'] ?? null ) && $store_type === ( $store['store_type'] ?? null )
					&& $store_id === ( $shipping['store_id'] ?? null ) && $store_type === ( $shipping['store_type'] ?? null ),
				'pay_store' => $pay_store === ( $detail['newebpay_pay_store'] ?? null ),
			];
		}
		$ok = 6 === count( $out );
		foreach ( $out as $flags ) {
			$ok = $ok && ! in_array( false, $flags, true );
		}
		$check( $pay_store_label, $ok, json_encode( $out, JSON_UNESCAPED_UNICODE ) );
	} );

	$cell( 'R26a Core 回 lost：非 200、不寫已處理標記、不碰重放鍵；藍新用同簽章重送才入帳', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $no_replay_key, $status_is ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$lifecycle_force = [ 'lost' ];
		$first = $notify( $paid( D5::NEW ), 'r26a' );
		$detail = D5::detail( D5::ID );
		$unmarked = ! array_key_exists( '_ys_newebpay_last_action', $detail ) && ! array_key_exists( '_ys_newebpay_completed_trade_no', $detail );
		$retry = $notify( $paid( D5::NEW ), 'r26a' );
		$after = D5::detail( D5::ID );
		$check( 'R26a Core 回 lost：非 200、不寫已處理標記、不碰重放鍵；藍新用同簽章重送才入帳', $status_is( $first, 500 ) && $unmarked
			&& $ok_200( $retry ) && 2 === count( D5::$lifecycle ) && 'processing' === D5::$orders[ D5::ID ]['status'] && $no_replay_key()
			&& 'NWP000500' === ( $after['_ys_newebpay_completed_trade_no'] ?? null ) && isset( $after['_ys_newebpay_last_action'] ),
			sprintf( 'first=%d unmarked=%s retry=%d lifecycle=%d guard_calls=%s', $first->get_status(), var_export( $unmarked, true ), $retry->get_status(), count( D5::$lifecycle ), json_encode( D5::$guard_calls ) ) );
	} );

	// 1.1.0 ADD4 起外掛交給 Core 前不寫，原本的「外掛前置寫入失敗回 500、不交 Core」不存在了；外掛唯一的寫入（已處理標記）在 Core 證實之後。
	$cell( 'R26b Core 回 error、缺 outcome：都回 500、不碰重放鍵、明細不變；外掛自己的寫入失敗擋不住 Core（交給 Core 前不寫），Core 入帳後標記寫不進去只記 warning、回 200', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $no_replay_key, $status_is ): void {
		$codes = [];
		foreach ( [ 'error', 'no_outcome' ] as $forced ) {
			D5::reset();
			$nwp_to_nwp();
			$before = D5::$orders[ D5::ID ];
			D5::$lifecycle_force = [ $forced ];
			$response = $notify( $paid( D5::NEW ), 'r26b-' . $forced );
			$codes[ $forced ] = $status_is( $response, 500 ) && $no_replay_key() && 'pending' === D5::$orders[ D5::ID ]['status'] && $before === D5::$orders[ D5::ID ];
		}
		D5::reset();
		$nwp_to_nwp();
		D5::$before_update = static fn( string $kind ): mixed => 'plugin' === $kind ? false : null;
		$response = $notify( $paid( D5::NEW ), 'r26b-plugin-write' );
		$codes['plugin_write_after_core'] = $ok_200( $response ) && $no_replay_key() && 1 === count( D5::$lifecycle ) && 'processing' === D5::$orders[ D5::ID ]['status']
			&& ! array_key_exists( '_ys_newebpay_completed_trade_no', D5::detail( D5::ID ) ) && D5::logged( 'warning', '已處理標記未寫入' );
		$check( 'R26b Core 回 error、缺 outcome：都回 500、不碰重放鍵、明細不變；外掛自己的寫入失敗擋不住 Core（交給 Core 前不寫），Core 入帳後標記寫不進去只記 warning、回 200', ! in_array( false, $codes, true ), json_encode( $codes ) );
	} );

	$cell( 'R26c 處理途中丟例外：不外逸、回 500、不碰重放鍵', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $no_replay_key, $status_is ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$lifecycle_force = [ 'throw' ];
		$thrown = null;
		try {
			$response = $notify( $paid( D5::NEW ), 'r26c' );
		} catch ( \Throwable $error ) {
			$thrown = $error;
			$response = null;
		}
		$check( 'R26c 處理途中丟例外：不外逸、回 500、不碰重放鍵', null === $thrown && null !== $response && $status_is( $response, 500 )
			&& $no_replay_key(),
			null !== $thrown ? 'thrown=' . $thrown->getMessage() : 'status=' . $response?->get_status() );
	} );

	// 舊流程保留之後行程中斷，留下保留中的鍵。原本這期間同一份通知一律回 409、不處理。
	$cell( 'R26d 殘留的保留鍵（舊流程保留後行程中斷）：照常入帳回 200、不回 409；同簽重送只走冪等、Core 不再推進；不碰重放鍵', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $no_replay_key, $status_actions ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$replay['newebpay_notify']['r26d'] = 'reserved';
		$first = $notify( $paid( D5::NEW ), 'r26d' );
		$retry = $notify( $paid( D5::NEW ), 'r26d' );
		$check( 'R26d 殘留的保留鍵（舊流程保留後行程中斷）：照常入帳回 200、不回 409；同簽重送只走冪等、Core 不再推進；不碰重放鍵', $ok_200( $first ) && $ok_200( $retry )
			&& 1 === count( D5::$lifecycle ) && 'processing' === D5::$orders[ D5::ID ]['status'] && 1 === count( $status_actions() )
			&& $no_replay_key() && 'reserved' === ( D5::$replay['newebpay_notify']['r26d'] ?? null ),
			sprintf( 'first=%d retry=%d lifecycle=%d guard_calls=%s', $first->get_status(), $retry->get_status(), count( D5::$lifecycle ), json_encode( D5::$guard_calls ) ) );
	} );

	// 並行：第一份已寫外掛明細、還沒交 Core 轉狀態時，第二份同簽通知到達。兩份都進 handler，由 Core 的狀態 CAS 決定只入帳一次。
	$cell( 'R26e 同一份通知並行到兩個行程：兩份都進 handler、都回 200；Core 只入帳一次（另一次冪等）、狀態變更 action 只發一次；不碰重放鍵', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $no_replay_key, $status_actions ): void {
		D5::reset();
		$nwp_to_nwp();
		$inner = null;
		D5::$before_lifecycle = static function ( int $id ) use ( $notify, $paid, &$inner ): void {
			$inner = $notify( $paid( D5::NEW ), 'r26e' );
		};
		$outer = $notify( $paid( D5::NEW ), 'r26e' );
		$check( 'R26e 同一份通知並行到兩個行程：兩份都進 handler、都回 200；Core 只入帳一次（另一次冪等）、狀態變更 action 只發一次；不碰重放鍵', null !== $inner && $ok_200( $inner ) && $ok_200( $outer )
			&& 2 === count( D5::$lifecycle ) && 'processing' === D5::$orders[ D5::ID ]['status'] && D5::NOW === D5::$orders[ D5::ID ]['paid_at']
			&& 1 === count( $status_actions() ) && $no_replay_key(),
			sprintf( 'inner=%s outer=%d lifecycle=%d actions=%d guard_calls=%s', null === $inner ? 'null' : (string) $inner->get_status(), $outer->get_status(), count( D5::$lifecycle ), count( $status_actions() ), json_encode( D5::$guard_calls ) ) );
	} );

	// 舊版（check_replay 600 秒）留下同 context 名的已提交鍵，站台在鍵到期前升級，藍新重送同一份。
	$cell( 'J01a 升級前舊版留下的同名已提交重放鍵：Notify 照常入帳回 200（不是不處理就回 200）、Return 照常推進並導回；不碰重放鍵', static function () use ( $check, $nwp_to_nwp, $notify, $return, $paid, $ok_200, $no_replay_key, $status_actions ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$replay['newebpay_notify']['j01a'] = 'committed';
		$response  = $notify( $paid( D5::NEW ), 'j01a' );
		$notify_ok = $ok_200( $response ) && 'processing' === D5::$orders[ D5::ID ]['status'] && 1 === count( D5::$lifecycle )
			&& 1 === count( $status_actions() ) && $no_replay_key() && 'committed' === ( D5::$replay['newebpay_notify']['j01a'] ?? null );
		$notify_note = sprintf( 'notify=%d status=%s lifecycle=%d', $response->get_status(), D5::$orders[ D5::ID ]['status'], count( D5::$lifecycle ) );
		D5::reset();
		$nwp_to_nwp();
		D5::$replay['newebpay_return']['j01a-return'] = 'committed';
		$url       = $return( $paid( D5::NEW ), 'j01a-return' );
		$return_ok = 'https://shop.test/thankyou/?order=57&key=key57' === $url && 'processing' === D5::$orders[ D5::ID ]['status']
			&& 1 === count( D5::$lifecycle ) && $no_replay_key();
		$check( 'J01a 升級前舊版留下的同名已提交重放鍵：Notify 照常入帳回 200（不是不處理就回 200）、Return 照常推進並導回；不碰重放鍵', $notify_ok && $return_ok,
			$notify_note . sprintf( ' return_status=%s return_lifecycle=%d url=%s', D5::$orders[ D5::ID ]['status'], count( D5::$lifecycle ), $url ) );
	} );

	$cell( 'J01c 原始碼契約：付款回呼控制器不設重放鍵（不出現 reserve、commit_replay、release_replay、check_replay，也沒有「Core 沒有 reserve」的閘）', static function () use ( $check, $root ): void {
		$source = (string) file_get_contents( $root . '/src/Api/YSNewebpayCallbackController.php' );
		$found  = array_values( array_filter( [ 'reserve(', 'reserve_replay', 'commit_replay', 'release_replay', 'check_replay', "'reserve'" ], static fn( string $needle ): bool => str_contains( $source, $needle ) ) );
		$check( 'J01c 原始碼契約：付款回呼控制器不設重放鍵（不出現 reserve、commit_replay、release_replay、check_replay，也沒有「Core 沒有 reserve」的閘）', '' !== $source && [] === $found, 'found=' . json_encode( $found ) );
	} );

	// J-05：Core 有入站 permission 層時，控制器不再自己做第二層限流（同門檻、各自計數的重複層）。
	$cell( 'J05a Core 有 YSInboundPermission：Notify 不再自己做第二層限流（限流器設成會擋，已驗章的通知仍照常入帳回 200）', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200 ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$rate_block = true;
		$response = $notify( $paid( D5::NEW ), 'j05a' );
		$check( 'J05a Core 有 YSInboundPermission：Notify 不再自己做第二層限流（限流器設成會擋，已驗章的通知仍照常入帳回 200）', class_exists( \YangSheep\Ecommerce\Security\YSInboundPermission::class )
			&& $ok_200( $response ) && [] === D5::$rate_calls && 'processing' === D5::$orders[ D5::ID ]['status'] && 1 === count( D5::$lifecycle ),
			sprintf( 'status=%d rate_calls=%s order=%s', $response->get_status(), json_encode( D5::$rate_calls ), D5::$orders[ D5::ID ]['status'] ) );
	} );

	$cell( 'J05b 舊 Core 沒有 YSInboundPermission：Notify 也先驗章，已驗章的不計數、照常入帳；驗章失敗才計數（擋時回 429）', static function () use ( $check, $root, $core ): void {
		$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', __FILE__, '--root=' . $root, '--core=' . $core, '--cell=old-core-rate' ];
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$out = stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		proc_close( $process );
		$check( 'J05b 舊 Core 沒有 YSInboundPermission：Notify 也先驗章，已驗章的不計數、照常入帳；驗章失敗才計數（擋時回 429）', str_contains( (string) $out, 'OLD-RATE-OK' ), trim( (string) $out ) );
	} );

	$cell( 'R27a 已處理標記不預寫：Core 未證實時，另一入口帶不同簽章重送仍交 Core', static function () use ( $check, $nwp_to_nwp, $notify, $return, $paid ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$lifecycle_force = [ 'lost' ];
		$notify( $paid( D5::NEW ), 'r27a-notify' );
		$return( $paid( D5::NEW ), 'r27a-return' );
		$check( 'R27a 已處理標記不預寫：Core 未證實時，另一入口帶不同簽章重送仍交 Core', 2 === count( D5::$lifecycle )
			&& 'processing' === D5::$orders[ D5::ID ]['status'],
			sprintf( 'lifecycle=%d status=%s', count( D5::$lifecycle ), D5::$orders[ D5::ID ]['status'] ) );
	} );

	$cell( 'R27b 舊版預寫的信用卡已付款標記、訂單仍待付款：不當成已完成，照常交 Core；訂單已付款時才當重送（對照）', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200 ): void {
		$legacy = static function ( string $status ) use ( $nwp_to_nwp ): void {
			D5::reset();
			$nwp_to_nwp( $status );
			$detail = D5::detail( D5::ID );
			$detail['_ys_newebpay_trade_no'] = 'NWP000500';
			$detail['_ys_newebpay_last_status'] = 'SUCCESS';
			$detail['_ys_newebpay_last_action'] = 'SUCCESS|SUCCESS|NWP000500|2026-12-02 12:00:00';
			D5::put_detail( D5::ID, $detail );
		};
		$legacy( 'pending' );
		$pending = $notify( $paid( D5::NEW ), 'r27b-pending' );
		$pending_ok = $ok_200( $pending ) && 1 === count( D5::$lifecycle ) && 'processing' === D5::$orders[ D5::ID ]['status'];
		$legacy( 'processing' );
		$paid_order = $notify( $paid( D5::NEW ), 'r27b-paid' );
		$paid_ok = $ok_200( $paid_order ) && [] === D5::$lifecycle;
		$check( 'R27b 舊版預寫的信用卡已付款標記、訂單仍待付款：不當成已完成，照常交 Core；訂單已付款時才當重送（對照）', $pending_ok && $paid_ok,
			sprintf( 'pending_ok=%s paid_ok=%s', var_export( $pending_ok, true ), var_export( $paid_ok, true ) ) );
	} );

	// 非 YS 格式（舊系統）號碼重付後：舊號碼只在付款嘗試歷史。
	$legacy_repaid = static function ( int $id, string $old, string $current, string $gateway ) use ( $attempt, $put ): void {
		$a1 = $attempt( 1, 'newebpay', D5::CREDIT );
		$a2 = D5::PAYUNI === $gateway ? $attempt( 2, 'payuni', D5::PAYUNI ) : $attempt( 2, 'newebpay', $gateway );
		$put( $id, [ 'gateway_id' => $gateway, 'payment_method' => $gateway, 'gateway_trade_no' => '' ], [
			'ys_payment_attempt'         => $a2,
			'ys_payment_attempt_history' => [ [ 'attempt' => $a1, 'fields' => [ 'mer_trade_no' => $old, 'newebpay_merchant_order_no' => $old ], 'retired_at' => '2026-12-02 11:02:00' ] ],
			'mer_trade_no'               => $current,
		] + ( D5::PAYUNI === $gateway ? [] : [ 'newebpay_merchant_order_no' => $current, 'payment_provider' => 'newebpay' ] ) );
	};

	// 乾淨查無的已付款回 404＋CRITICAL，不再記收款待核；以下兩格用的 log 判斷。
	$not_found_logged = static fn( string $number ): bool => D5::logged( 'error', 'Notify order not found', [ 'merchant_order_no' => $number ] );
	$cell( 'R28b 舊格式號碼出現在兩張單的歷史：一張都不套，已付款回 404 並記 CRITICAL（不記收款待核）', static function () use ( $check, $legacy_repaid, $notify, $paid, $ledger, $inbox, $not_found_logged ): void {
		D5::reset();
		$legacy_repaid( 900, 'LEGACYDUP', 'LEGACY900B', D5::CREDIT );
		$legacy_repaid( 901, 'LEGACYDUP', 'LEGACY901B', D5::CREDIT );
		$before = D5::$orders;
		$response = $notify( $paid( 'LEGACYDUP' ), 'r28b' );
		$check( 'R28b 舊格式號碼出現在兩張單的歷史：一張都不套，已付款回 404 並記 CRITICAL（不記收款待核）', 404 === $response->get_status() && [] === D5::$lifecycle
			&& [] === $ledger( 900 ) && [] === $ledger( 901 ) && $before === D5::$orders
			&& [] === $inbox() && $not_found_logged( 'LEGACYDUP' ),
			(string) $response->get_status() );
	} );

	// 1.1.0 ADD3 起：非 YS 格式號碼不查資料庫（不再查 payuni_mer_trade_no 查找欄），查找欄出錯的旗標碰不到，前後都回 404、不入帳。
	$cell( 'R28c 查單本身失敗（YS 格式讀單）：回 500、不碰重放鍵、不記收款待核；恢復後同簽章重送照常入帳。非 YS 格式號碼不查資料庫：查找欄出錯也碰不到，前後都回 404、不入帳', static function () use ( $check, $put, $nwp_to_nwp, $notify, $paid, $ok_200, $inbox, $no_replay_key, $status_is ): void {
		D5::reset();
		$put( 900, [ 'gateway_id' => D5::CREDIT, 'payment_method' => D5::CREDIT, 'gateway_trade_no' => '' ], [ 'mer_trade_no' => 'LEGACY900A', 'newebpay_merchant_order_no' => 'LEGACY900A' ] );
		D5::$lookup_error = true;
		$lookup = $notify( $paid( 'LEGACY900A' ), 'r28c-lookup' );
		$lookup_ok = $status_is( $lookup, 404 ) && [] === $inbox() && [] === D5::$lifecycle && [] === D5::$sql;
		D5::$lookup_error = false;
		$lookup_retry = $notify( $paid( 'LEGACY900A' ), 'r28c-lookup' );
		$lookup_ok = $lookup_ok && $status_is( $lookup_retry, 404 ) && [] === D5::$lifecycle && 'pending' === D5::$orders[900]['status'] && [] === $inbox() && $no_replay_key()
			&& [] === D5::$sql && ! D5::logged( 'error', 'Notify order lookup failed' );
		D5::reset();
		$nwp_to_nwp();
		D5::$find_fail = [ D5::ID ];
		$find = $notify( $paid( D5::NEW ), 'r28c-find' );
		$find_ok = $status_is( $find, 500 ) && $no_replay_key() && [] === $inbox() && [] === D5::$lifecycle;
		D5::$find_fail = [];
		$find_retry = $notify( $paid( D5::NEW ), 'r28c-find' );
		$find_ok = $find_ok && $ok_200( $find_retry ) && 1 === count( D5::$lifecycle ) && 'processing' === D5::$orders[ D5::ID ]['status'] && [] === $inbox() && $no_replay_key();
		$check( 'R28c 查單本身失敗（YS 格式讀單）：回 500、不碰重放鍵、不記收款待核；恢復後同簽章重送照常入帳。非 YS 格式號碼不查資料庫：查找欄出錯也碰不到，前後都回 404、不入帳', $lookup_ok && $find_ok,
			sprintf( 'lookup=%d lookup_retry=%d find=%d find_retry=%d', $lookup->get_status(), $lookup_retry->get_status(), $find->get_status(), $find_retry->get_status() ) );
	} );

	$cell( 'R28f 非 YS 格式舊號碼只在付款嘗試歷史（1.1.0 ADD3 起不查資料庫）：找不到原訂單，已付款每次投遞都回 404 並記 CRITICAL（不會零紀錄）；不入帳、不進帳本、不改訂單、不寫 option、不寄信', static function () use ( $check, $legacy_repaid, $notify, $paid, $ledger, $inbox, $no_replay_key ): void {
		$results = [];
		$crit_of = static fn(): array => array_values( array_filter( D5::$logs, static fn( array $log ): bool => 'error' === $log[0] && str_starts_with( (string) $log[2], 'CRITICAL' ) && 'LEGACY900A' === ( $log[3]['merchant_order_no'] ?? null ) ) );
		foreach ( [ 'newebpay' => D5::CREDIT, 'payuni' => D5::PAYUNI ] as $name => $gateway ) {
			D5::reset();
			$legacy_repaid( 900, 'LEGACY900A', 'LEGACY900B', $gateway );
			$before = D5::$orders;
			$first  = $notify( $paid( 'LEGACY900A' ), 'r28f-' . $name . '-1' );
			$again  = $notify( $paid( 'LEGACY900A' ), 'r28f-' . $name . '-2' );
			$crit   = $crit_of();
			$context = $crit[0][3] ?? [];
			$results[ $name ] = 404 === $first->get_status() && 404 === $again->get_status()
				&& $no_replay_key()
				&& [] === D5::$lifecycle && $before === D5::$orders && [] === $ledger( 900 )
				&& [] === D5::$sql
				&& 2 === count( $crit ) && 'NWP' . substr( 'LEGACY900A', -6 ) === ( $context['trade_no'] ?? null )
				&& 100.0 === ( $context['amount'] ?? null ) && ! array_key_exists( 'order_id', $context )
				&& [] === $inbox() && [] === D5::$mails && [] === D5::$core_mails && [ 'admin_email', 'blogname' ] === array_keys( D5::$options );
		}
		$check( 'R28f 非 YS 格式舊號碼只在付款嘗試歷史（1.1.0 ADD3 起不查資料庫）：找不到原訂單，已付款每次投遞都回 404 並記 CRITICAL（不會零紀錄）；不入帳、不進帳本、不改訂單、不寫 option、不寄信', ! in_array( false, $results, true ),
			json_encode( [ 'results' => $results, 'sql' => D5::$sql, 'mails' => count( D5::$mails ) ], JSON_UNESCAPED_UNICODE ) );
	} );

	$cell( 'R29a 歷史超限（號碼不在歷史也不在帳本）已付款：乾淨查無，每次投遞都回 404 並記 CRITICAL（帶訂單 ID 57、號碼、交易編號、金額）；不入帳、不寫 option、不寄信', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $inbox ): void {
		D5::reset();
		$nwp_to_nwp();
		$before = D5::$orders;
		$lost = 'YS57T1600000000';
		$first = $notify( $paid( $lost ), 'r29a-1' );
		$again = $notify( $paid( $lost ), 'r29a-2' );
		$crit = array_values( array_filter( D5::$logs, static fn( array $log ): bool => 'error' === $log[0] && str_starts_with( (string) $log[2], 'CRITICAL' ) && $lost === ( $log[3]['merchant_order_no'] ?? null ) ) );
		$context = $crit[0][3] ?? [];
		$check( 'R29a 歷史超限（號碼不在歷史也不在帳本）已付款：乾淨查無，每次投遞都回 404 並記 CRITICAL（帶訂單 ID 57、號碼、交易編號、金額）；不入帳、不寫 option、不寄信', 404 === $first->get_status() && 404 === $again->get_status()
			&& $before === D5::$orders && [] === D5::$lifecycle
			&& 2 === count( $crit ) && D5::ID === ( $context['order_id'] ?? null ) && 'NWP000000' === ( $context['trade_no'] ?? null ) && 100.0 === ( $context['amount'] ?? null )
			&& [] === $inbox() && [] === D5::$core_mails && [] === D5::$mails,
			json_encode( [ 'first' => $first->get_status(), 'again' => $again->get_status(), 'crit' => count( $crit ) ], JSON_UNESCAPED_UNICODE ) );
	} );

	// 紀錄留在訂單上（遲到付款帳本＋訂單事件），不另記收款待核。帳本第一次落帳時寄恰好一封店家信（Core 範本），重送不再寄。
	$cell( 'R29b 輪替（舊嘗試已付款）：遲到付款帳本與訂單事件各一筆、訂單不動、恰好一封店家信（Core 範本）；不記收款待核、不寫 option；重送不重記、不再寄', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $ledger, $late_events, $unapplied_events, $inbox, $options_written, $store_notices ): void {
		D5::reset();
		$nwp_to_nwp();
		$first = $notify( $paid( D5::OLD ), 'r29b-1' );
		$after_first = $store_notices();
		$again = $notify( $paid( D5::OLD ), 'r29b-2' );
		$notice = $after_first[0]['extra'] ?? [];
		$check( 'R29b 輪替（舊嘗試已付款）：遲到付款帳本與訂單事件各一筆、訂單不動、恰好一封店家信（Core 範本）；不記收款待核、不寫 option；重送不重記、不再寄', $ok_200( $first ) && $ok_200( $again )
			&& 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() ) && D5::ID === ( $late_events()[0]['order_id'] ?? null )
			&& [] === $unapplied_events() && [] === $inbox() && [] === $options_written()
			&& 1 === count( $after_first ) && 1 === count( $store_notices() ) && 1 === count( D5::$core_mails ) && [] === D5::$mails
			&& D5::ID === ( $after_first[0]['order_id'] ?? null ) && D5::OLD === ( $notice['merchant_trade_no'] ?? null )
			&& str_contains( (string) ( $notice['last_observation'] ?? '' ), 'NWP000000' ) && str_contains( (string) ( $notice['unresolved_handling'] ?? '' ), '先前的藍新付款嘗試' )
			&& 'pending' === D5::$orders[ D5::ID ]['status'],
			json_encode( [ 'late_events' => count( $late_events() ), 'core_mails' => count( D5::$core_mails ), 'notice' => $notice, 'options' => $options_written() ], JSON_UNESCAPED_UNICODE ) );
	} );

	$cell( 'R29c 號碼對不到任何訂單的已付款：回 404 並記 CRITICAL（拆不出訂單 ID 就不帶）、不寫 option、不寄信；非付款回呼只回 200', static function () use ( $check, $notify, $paid, $failed, $ok_200, $inbox, $not_found_logged ): void {
		D5::reset();
		$response = $notify( $paid( 'NOSUCH001' ), 'r29c' );
		$paid_ok = 404 === $response->get_status() && $not_found_logged( 'NOSUCH001' )
			&& ! D5::logged( 'error', 'CRITICAL', [ 'order_id' => 0 ] )
			&& [] === $inbox() && [] === D5::$mails && [] === D5::$core_mails;
		D5::reset();
		$unpaid = $notify( $failed( 'NOSUCH002' ), 'r29c-failed' );
		$unpaid_ok = $ok_200( $unpaid ) && [] === $inbox() && [] === D5::$mails && ! D5::logged( 'error', '' );
		$check( 'R29c 號碼對不到任何訂單的已付款：回 404 並記 CRITICAL（拆不出訂單 ID 就不帶）、不寫 option、不寄信；非付款回呼只回 200', $paid_ok && $unpaid_ok,
			sprintf( 'paid=%d paid_ok=%s unpaid_ok=%s', $response->get_status(), var_export( $paid_ok, true ), var_export( $unpaid_ok, true ) ) );
	} );

	// 處理途中付款嘗試換了，而且號碼已不在付款嘗試歷史（歷史超限）：重新分流時判成不認得。
	$repay_and_trim = static function ( int $id ) use ( $repay_to_payuni ): void {
		$repay_to_payuni( $id );
		$detail = D5::detail( $id );
		$detail['ys_payment_attempt_history'] = [];
		D5::put_detail( $id, $detail );
	};

	// 「對不到單」已不記收款待核（乾淨查無回 404，見 T-NW-1、T-NW-9）；「處理途中歷史超限」的重送在控制器就是乾淨查無（404），
	// 這兩種移出本格。後半：收款待核已拆，本格改成「紀錄寫不進去」——舊嘗試是遲到付款帳本、Core 拒絕是訂單事件。
	$cell( 'R29d 紀錄寫不進去（舊嘗試的帳本、Core 拒絕的訂單事件）：回 500、不碰重放鍵、不寄信、不寫 option；恢復後同簽章重送才記一次（舊嘗試這時才寄恰好一封，Core 拒絕不寄）', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $ledger, $late_events, $unapplied_events, $options_written, $no_replay_key, $status_is, $store_notices ): void {
		$scenarios = [
			'retired'  => [ D5::OLD, [] ],
			'rejected' => [ D5::NEW, [ 'rejected', 'rejected' ] ],
		];
		$results = [];
		foreach ( $scenarios as $name => [ $number, $force ] ) {
			D5::reset();
			$nwp_to_nwp();
			D5::$lifecycle_force = $force;
			if ( 'retired' === $name ) {
				D5::$before_update = static fn( string $kind ): mixed => 'core' === $kind ? false : null;
			} else {
				D5::$event_fail = true;
			}
			$first = $notify( $paid( $number ), 'r29d-' . $name );
			$first_ok = $status_is( $first, 500 ) && $no_replay_key() && [] === $ledger( D5::ID ) && [] === $late_events() && [] === $unapplied_events()
				&& [] === D5::$core_mails && [] === D5::$mails && [] === $options_written();
			D5::$before_update = null;
			D5::$event_fail    = false;
			$retry = $notify( $paid( $number ), 'r29d-' . $name );
			$results[ $name ] = $first_ok && $ok_200( $retry ) && $no_replay_key() && ( 'retired' === $name ? 1 : 0 ) === count( $store_notices() ) && count( $store_notices() ) === count( D5::$core_mails ) && [] === D5::$mails && [] === $options_written()
				&& ( 'retired' !== $name || ( 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() ) && [] === $unapplied_events() ) )
				&& ( 'rejected' !== $name || ( 1 === count( $unapplied_events() ) && 'pending' === D5::$orders[ D5::ID ]['status'] && ! array_key_exists( '_ys_newebpay_last_action', D5::detail( D5::ID ) ) ) );
		}
		$check( 'R29d 紀錄寫不進去（舊嘗試的帳本、Core 拒絕的訂單事件）：回 500、不碰重放鍵、不寄信、不寫 option；恢復後同簽章重送才記一次（舊嘗試這時才寄恰好一封，Core 拒絕不寄）', ! in_array( false, $results, true ),
			json_encode( $results ) );
	} );

	$cell( 'R29h 舊嘗試已付款、遲到付款帳本寫不進去：回 500 讓藍新重送，這一次不留帳本、不寫訂單事件、不寄信、不寫 option；恢復後帳本、事件與店家信各補上一次', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $ledger, $late_events, $unapplied_events, $options_written, $no_replay_key, $status_is, $store_notices ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$before_update = static fn( string $kind ): mixed => 'core' === $kind ? false : null;
		$first = $notify( $paid( D5::OLD ), 'r29h' );
		$first_ok = $status_is( $first, 500 ) && $no_replay_key() && [] === $ledger( D5::ID ) && [] === $late_events() && [] === $unapplied_events()
			&& [] === $options_written() && [] === D5::$core_mails && [] === D5::$mails
			&& D5::logged( 'error', 'CRITICAL', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::OLD ] );
		D5::$before_update = null;
		$retry = $notify( $paid( D5::OLD ), 'r29h' );
		$check( 'R29h 舊嘗試已付款、遲到付款帳本寫不進去：回 500 讓藍新重送，這一次不留帳本、不寫訂單事件、不寄信、不寫 option；恢復後帳本、事件與店家信各補上一次', $first_ok && $ok_200( $retry ) && $no_replay_key()
			&& 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() ) && [] === $options_written() && 1 === count( $store_notices() ) && 1 === count( D5::$core_mails ) && [] === D5::$mails,
			sprintf( 'first=%d first_ok=%s retry=%d ledger=%d', $first->get_status(), var_export( $first_ok, true ), $retry->get_status(), count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) ) );
	} );

	$cell( 'R29i 處理途中付款嘗試換了、號碼也已不在歷史：重新分流判成不認得，已付款在訂單上記一筆訂單事件（unknown_attempt）＋CRITICAL、回 200、不入帳；恰好一封店家信、付款明細記一筆已通知認領、不寫 option', static function () use ( $check, $nwp_to_nwp, $repay_and_trim, $notify, $paid, $ok_200, $ledger, $unapplied_events, $options_written, $store_notices, $notice_claims ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$before_lifecycle = $repay_and_trim;
		$response = $notify( $paid( D5::NEW ), 'r29i' );
		$events = $unapplied_events();
		$notices = $store_notices();
		$check( 'R29i 處理途中付款嘗試換了、號碼也已不在歷史：重新分流判成不認得，已付款在訂單上記一筆訂單事件（unknown_attempt）＋CRITICAL、回 200、不入帳；恰好一封店家信、付款明細記一筆已通知認領、不寫 option', $ok_200( $response )
			&& 1 === count( D5::$lifecycle ) && false === D5::$lifecycle[0]['guard'] && 'pending' === D5::$orders[ D5::ID ]['status'] && [] === $ledger( D5::ID )
			&& 1 === count( $events ) && D5::ID === $events[0]['order_id'] && 'unknown_attempt' === ( $events[0]['data']['meta']['reason'] ?? null )
			&& D5::logged( 'error', 'CRITICAL', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::NEW, 'event_written' => true ] )
			&& 1 === count( $notices ) && 1 === count( D5::$core_mails ) && D5::NEW === ( $notices[0]['extra']['merchant_trade_no'] ?? null )
			&& [ $events[0]['key'] ] === array_keys( $notice_claims( D5::ID ) ) && [] === D5::$mails && [] === $options_written(),
			json_encode( [ 'events' => count( $events ), 'lifecycle' => count( D5::$lifecycle ), 'notices' => count( $notices ), 'claims' => array_keys( $notice_claims( D5::ID ) ) ], JSON_UNESCAPED_UNICODE ) );
	} );

	$cell( 'R29j 處理途中付款嘗試換了、重新讀單失敗：回 500、不碰重放鍵、不記帳本與訂單事件、不寄信；恢復後同簽章重送記成舊嘗試（帳本＋事件＋店家信各一）', static function () use ( $check, $nwp_to_nwp, $repay_to_payuni, $notify, $paid, $ok_200, $ledger, $late_events, $unapplied_events, $options_written, $no_replay_key, $status_is, $store_notices ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$before_lifecycle = static function ( int $id ) use ( $repay_to_payuni ): void {
			$repay_to_payuni( $id );
			D5::$find_fail = [ $id ];
		};
		$first = $notify( $paid( D5::NEW ), 'r29j' );
		$first_ok = $status_is( $first, 500 ) && $no_replay_key() && [] === $ledger( D5::ID ) && [] === $late_events() && [] === $unapplied_events() && [] === $options_written() && [] === D5::$core_mails;
		D5::$find_fail = [];
		$retry = $notify( $paid( D5::NEW ), 'r29j' );
		$check( 'R29j 處理途中付款嘗試換了、重新讀單失敗：回 500、不碰重放鍵、不記帳本與訂單事件、不寄信；恢復後同簽章重送記成舊嘗試（帳本＋事件＋店家信各一）', $first_ok && $ok_200( $retry ) && $no_replay_key()
			&& 1 === count( $ledger( D5::ID )[ D5::NEW ] ?? [] ) && 1 === count( $late_events() ) && [] === $unapplied_events() && [] === $options_written()
			&& 1 === count( $store_notices() ) && 1 === count( D5::$core_mails ),
			sprintf( 'first=%d first_ok=%s retry=%d', $first->get_status(), var_export( $first_ok, true ), $retry->get_status() ) );
	} );

	$cell( 'R29e 目前嘗試已付款但 Core 業務拒絕（例如金額不符）：訂單事件（rejected）一筆＋CRITICAL、回 200、不寫已處理標記、不寄信；非付款的拒絕只回 200、不寫事件', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $failed, $ok_200, $unapplied_events, $options_written ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$lifecycle_force = [ 'rejected' ];
		$response = $notify( $paid( D5::NEW ), 'r29e' );
		$events = $unapplied_events();
		$paid_ok = $ok_200( $response ) && 1 === count( $events ) && 'rejected' === ( $events[0]['data']['meta']['reason'] ?? null ) && D5::ID === $events[0]['order_id']
			&& [] === D5::$core_mails && [] === D5::$mails && [] === $options_written() && 'pending' === D5::$orders[ D5::ID ]['status']
			&& ! array_key_exists( '_ys_newebpay_last_action', D5::detail( D5::ID ) );
		D5::reset();
		$nwp_to_nwp( 'processing' );
		$unpaid = $notify( $failed( D5::NEW ), 'r29e-failed' );
		$unpaid_ok = $ok_200( $unpaid ) && [] === $unapplied_events() && [] === $options_written() && 'processing' === D5::$orders[ D5::ID ]['status'];
		$check( 'R29e 目前嘗試已付款但 Core 業務拒絕（例如金額不符）：訂單事件（rejected）一筆＋CRITICAL、回 200、不寫已處理標記、不寄信；非付款的拒絕只回 200、不寫事件', $paid_ok && $unpaid_ok,
			sprintf( 'paid_ok=%s unpaid_ok=%s events=%d', var_export( $paid_ok, true ), var_export( $unpaid_ok, true ), count( $events ) ) );
	} );

	$cell( 'R29f 不認得號碼的取號回呼：200、不進收款待核', static function () use ( $check, $nwp_to_nwp, $notify, $take_number, $ok_200, $inbox ): void {
		D5::reset();
		$nwp_to_nwp();
		$response = $notify( $take_number( 'YS57T1600000000' ), 'r29f' );
		$check( 'R29f 不認得號碼的取號回呼：200、不進收款待核', $ok_200( $response ) && [] === $inbox() && [] === D5::$lifecycle && [] === D5::$core_mails );
	} );

	// 帳本第一次落帳（CAS 真的寫入）時寄一封；寄不出照 Core notify_paid_after_close 慣例「已認領不補寄」，只記 warning、不影響 ack。
	$cell( 'R29g 舊嘗試已付款、不同簽章再到達三次（Core 範本信寄不出）：都回 200、帳本與訂單事件各一筆、只在第一次落帳時呼叫 Core 範本信一次、寄不出記 warning 不補寄、不退回 wp_mail、不寫 option', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $ledger, $late_events, $options_written, $store_notices ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$core_mail_result = false;
		$first  = $notify( $paid( D5::OLD ), 'r29g-1' );
		$second = $notify( $paid( D5::OLD ), 'r29g-2' );
		$third  = $notify( $paid( D5::OLD ), 'r29g-3' );
		$check( 'R29g 舊嘗試已付款、不同簽章再到達三次（Core 範本信寄不出）：都回 200、帳本與訂單事件各一筆、只在第一次落帳時呼叫 Core 範本信一次、寄不出記 warning 不補寄、不退回 wp_mail、不寫 option', $ok_200( $first ) && $ok_200( $second ) && $ok_200( $third )
			&& 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() )
			&& 1 === count( $store_notices() ) && 1 === count( D5::$core_mails ) && [] === D5::$mails && [] === $options_written()
			&& D5::logged( 'warning', '店家通知信沒有寄出', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::OLD ] ),
			sprintf( 'statuses=%d/%d/%d core_mails=%d', $first->get_status(), $second->get_status(), $third->get_status(), count( D5::$core_mails ) ) );
	} );

	$cell( 'R30 Return 入口：不設重放鍵；Core 未證實時同簽章再導回仍交 Core，一律導回感謝頁', static function () use ( $check, $nwp_to_nwp, $return, $paid, $no_replay_key ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$lifecycle_force = [ 'lost' ];
		$first = $return( $paid( D5::NEW ), 'r30' );
		$second = $return( $paid( D5::NEW ), 'r30' );
		$check( 'R30 Return 入口：不設重放鍵；Core 未證實時同簽章再導回仍交 Core，一律導回感謝頁', 'https://shop.test/thankyou/?order=57&key=key57' === $first
			&& $first === $second && 2 === count( D5::$lifecycle ) && 'processing' === D5::$orders[ D5::ID ]['status'] && $no_replay_key()
			&& D5::logged( 'warning', 'Return settlement did not complete' ),
			sprintf( 'first=%s lifecycle=%d guard_calls=%s', $first, count( D5::$lifecycle ), json_encode( D5::$guard_calls ) ) );
	} );

	// 本格原本核收款待核 option 的並行寫入。收款待核已拆：改成在同樣的 WordPress option 語意與競態
	// （notoptions 快取、add_option 回 false、options 直查出錯）下，兩個行程送同一筆已付款，外掛完全不讀寫 option，去重交給訂單上的紀錄
	// （訂單事件冪等鍵、遲到付款帳本的 CAS）。
	$cell( 'R29k 並行（原收款待核並行寫入）：WordPress option 語意與競態下兩個行程送同一筆已付款（Core 拒絕、舊嘗試）：都回 200、訂單上的紀錄只一筆、舊嘗試恰好一封店家信（Core 拒絕不寄）；外掛不寫任何 option、option 競態與直查出錯都不影響結果', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $ledger, $late_events, $unapplied_events, $options_written, $store_notices ): void {
		$cases = [
			'rejected' => [ D5::NEW, [ 'rejected', 'rejected' ] ],
			'retired'  => [ D5::OLD, [] ],
		];
		$results = [];
		foreach ( $cases as $name => [ $number, $force ] ) {
			D5::reset();
			$nwp_to_nwp();
			D5::$lifecycle_force   = $force;
			D5::$wp_semantics      = true;
			D5::$wp_pid            = 1;
			$raced                 = false;
			D5::$wp_race           = static function ( string $option, mixed $value ) use ( &$raced ): void {
				$raced                  = true;
				D5::$options[ $option ] = $value;
			};
			D5::$add_option_fail   = true;
			D5::$option_read_error = true;
			$first      = $notify( $paid( $number ), 'r29k-' . $name );
			D5::$wp_pid = 3; // 另一個行程的重送。
			$retry      = $notify( $paid( $number ), 'r29k-' . $name );
			$records    = 'rejected' === $name ? count( $unapplied_events() ) : count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) + count( $late_events() );
			$results[ $name ] = sprintf( 'first=%d retry=%d records=%d raced=%s options=%d', $first->get_status(), $retry->get_status(), $records, var_export( $raced, true ), count( $options_written() ) );
			$results[ $name . '_ok' ] = $ok_200( $first ) && $ok_200( $retry ) && ( 'rejected' === $name ? 1 : 2 ) === $records
				&& false === $raced && [] === $options_written() && ( 'retired' === $name ? 1 : 0 ) === count( $store_notices() ) && count( $store_notices() ) === count( D5::$core_mails ) && [] === D5::$mails;
		}

		$oks = array_filter( $results, static fn( mixed $v, string $k ): bool => str_ends_with( $k, '_ok' ), ARRAY_FILTER_USE_BOTH );
		$check( 'R29k 並行（原收款待核並行寫入）：WordPress option 語意與競態下兩個行程送同一筆已付款（Core 拒絕、舊嘗試）：都回 200、訂單上的紀錄只一筆、舊嘗試恰好一封店家信（Core 拒絕不寄）；外掛不寫任何 option、option 競態與直查出錯都不影響結果',
			2 === count( $oks ) && ! in_array( false, $oks, true ), json_encode( $results, JSON_UNESCAPED_UNICODE ) );
	} );

	// 本格原本核收款待核通知的同簽章補寄。現在：同簽章重送三次只留一筆紀錄、恰好一封店家信、不碰重放鍵。
	$cell( 'R29l 舊嘗試已付款、藍新同簽章重送三次：都回 200、帳本與訂單事件各一筆、恰好一封店家信（重送不再寄）、不碰重放鍵', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $ledger, $late_events, $options_written, $store_notices ): void {
		D5::reset();
		$nwp_to_nwp();
		$first  = $notify( $paid( D5::OLD ), 'r29l' );
		$second = $notify( $paid( D5::OLD ), 'r29l' );
		$third  = $notify( $paid( D5::OLD ), 'r29l' );
		$check( 'R29l 舊嘗試已付款、藍新同簽章重送三次：都回 200、帳本與訂單事件各一筆、恰好一封店家信（重送不再寄）、不碰重放鍵', $ok_200( $first ) && $ok_200( $second ) && $ok_200( $third )
			&& 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() )
			&& 1 === count( $store_notices() ) && 1 === count( D5::$core_mails ) && [] === D5::$mails && [] === $options_written() && [] === D5::$guard_calls,
			sprintf( 'statuses=%d/%d/%d core_mails=%d', $first->get_status(), $second->get_status(), $third->get_status(), count( D5::$core_mails ) ) );
	} );

	// J-08：Return 路徑上 handler 丟例外——不外逸、一定導回感謝頁、訂單不動、留 error log。
	$cell( 'R30b Return 入口 handler 丟例外：不外逸、導回感謝頁、訂單仍待付款、記 error log', static function () use ( $check, $nwp_to_nwp, $return, $paid, $status_actions ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$lifecycle_force = [ 'throw' ];
		$thrown   = null;
		$redirect = '';
		try {
			$redirect = $return( $paid( D5::NEW ), 'r30b' );
		} catch ( \Throwable $error ) {
			$thrown = get_class( $error ) . ':' . $error->getMessage();
		}
		$check( 'R30b Return 入口 handler 丟例外：不外逸、導回感謝頁、訂單仍待付款、記 error log', null === $thrown
			&& 'https://shop.test/thankyou/?order=57&key=key57' === $redirect && 'pending' === D5::$orders[ D5::ID ]['status'] && [] === $status_actions()
			&& 1 === count( D5::$lifecycle ) && D5::logged( 'error', 'Return settlement raised an exception', [ 'order_id' => D5::ID ] ),
			sprintf( 'thrown=%s redirect=%s status=%s lifecycle=%d', var_export( $thrown, true ), $redirect, D5::$orders[ D5::ID ]['status'], count( D5::$lifecycle ) ) );
	} );

	$cell( 'R31 舊 Core（沒有 replay 保留介面、沒有 YSInboundPermission）：Notify 照常入帳回 200（不再回 503）、Return 照常推進並導回；不退回舊的 check_replay', static function () use ( $check, $root, $core ): void {
		$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', __FILE__, '--root=' . $root, '--core=' . $core, '--cell=no-reserve' ];
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$out = stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		proc_close( $process );
		$check( 'R31 舊 Core（沒有 replay 保留介面、沒有 YSInboundPermission）：Notify 照常入帳回 200（不再回 503）、Return 照常推進並導回；不退回舊的 check_replay', str_contains( (string) $out, 'NO-RESERVE-OK' ), trim( (string) $out ) );
	} );

	// Q4：付款狀態變更 action（ys_newebpay_payment_status_changed）只在這一次的結果確認落盤後發，未確認與重送不發。
	$cell( 'R32a 狀態變更 action：Core 這一次真的改了狀態（applied）才發一次；別入口重送（外掛冪等）、標記遺失後 Core 冪等都不再發', static function () use ( $check, $nwp_to_nwp, $notify, $return, $paid, $ok_200, $status_actions ): void {
		D5::reset();
		$nwp_to_nwp();
		$first = $notify( $paid( D5::NEW ), 'r32a-notify' );
		$after_first = $status_actions();
		$return( $paid( D5::NEW ), 'r32a-return' );
		$detail = D5::detail( D5::ID );
		unset( $detail['_ys_newebpay_completed_trade_no'], $detail['_ys_newebpay_last_action'] );
		D5::put_detail( D5::ID, $detail );
		$again = $notify( $paid( D5::NEW ), 'r32a-notify-again' );
		$actions = $status_actions();
		$check( 'R32a 狀態變更 action：Core 這一次真的改了狀態（applied）才發一次；別入口重送（外掛冪等）、標記遺失後 Core 冪等都不再發', $ok_200( $first ) && $ok_200( $again )
			&& 1 === count( $after_first ) && D5::ID === ( $after_first[0][1][0] ?? null ) && 'mark_paid' === ( $after_first[0][1][2] ?? null ) && 'paid' === ( $after_first[0][1][3] ?? null )
			&& 1 === count( $actions ) && 2 === count( D5::$lifecycle ) && 'processing' === D5::$orders[ D5::ID ]['status'],
			sprintf( 'after_first=%d actions=%d lifecycle=%d', count( $after_first ), count( $actions ), count( D5::$lifecycle ) ) );
	} );

	$cell( 'R32b 狀態變更 action：Core 未證實（lost、error、缺 outcome、例外）都不發；恢復後同簽章重送入帳時才發一次', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $status_actions, $status_is ): void {
		$results = [];
		foreach ( [ 'lost', 'error', 'no_outcome', 'throw' ] as $forced ) {
			D5::reset();
			$nwp_to_nwp();
			D5::$lifecycle_force = [ $forced ];
			$first = $notify( $paid( D5::NEW ), 'r32b-' . $forced );
			$silent = $status_is( $first, 500 ) && [] === $status_actions();
			$retry = $notify( $paid( D5::NEW ), 'r32b-' . $forced );
			$actions = $status_actions();
			$results[ $forced ] = $silent && $ok_200( $retry ) && 1 === count( $actions ) && 'mark_paid' === ( $actions[0][1][2] ?? null );
		}
		$check( 'R32b 狀態變更 action：Core 未證實（lost、error、缺 outcome、例外）都不發；恢復後同簽章重送入帳時才發一次', ! in_array( false, $results, true ), json_encode( $results ) );
	} );

	// Core 拒絕的已付款不再發 mark_paid_rejected。原本靠收款待核「這一次新記」做到至多一次；訂單事件的 log_order_event_once()
	// 分不出新寫或已存在，又不能每次重送都發，所以改成不發（訂單狀態本來就沒變）。repo 內沒有這個 action 的監聽者。
	$cell( 'R32c 狀態變更 action：Core 拒絕的已付款一律不發（訂單狀態沒變）；事件寫不進去回 500、寫成回 200、重送仍 200，三次都不發，事件只一筆', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $unapplied_events, $status_actions, $status_is ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$lifecycle_force = [ 'rejected', 'rejected', 'rejected' ];
		D5::$event_fail      = true;
		$failed_write = $notify( $paid( D5::NEW ), 'r32c-1' );
		$silent = $status_is( $failed_write, 500 ) && [] === $status_actions();
		D5::$event_fail = false;
		$recorded = $notify( $paid( D5::NEW ), 'r32c-1' );
		$after_recorded = $status_actions();
		$resend = $notify( $paid( D5::NEW ), 'r32c-2' );
		$actions = $status_actions();
		$check( 'R32c 狀態變更 action：Core 拒絕的已付款一律不發（訂單狀態沒變）；事件寫不進去回 500、寫成回 200、重送仍 200，三次都不發，事件只一筆', $silent && $ok_200( $recorded ) && $ok_200( $resend )
			&& [] === $after_recorded && [] === $actions && 1 === count( $unapplied_events() ) && 3 === count( D5::$lifecycle ),
			sprintf( 'silent=%s after_recorded=%d actions=%d lifecycle=%d', var_export( $silent, true ), count( $after_recorded ), count( $actions ), count( D5::$lifecycle ) ) );
	} );

	$cell( 'R32d 狀態變更 action：非付款回呼被 Core 拒絕（訂單已付款後收到失敗）或 Core 冪等（已是失敗）都不發——這一次沒有落盤的結果', static function () use ( $check, $nwp_to_nwp, $notify, $failed, $ok_200, $status_actions ): void {
		D5::reset();
		$nwp_to_nwp( 'processing' );
		$rejected = $notify( $failed( D5::NEW ), 'r32d-rejected' );
		$rejected_ok = $ok_200( $rejected ) && [] === $status_actions() && 1 === count( D5::$lifecycle ) && 'processing' === D5::$orders[ D5::ID ]['status'];
		D5::reset();
		$nwp_to_nwp( 'failed' );
		$idempotent = $notify( $failed( D5::NEW ), 'r32d-idempotent' );
		$idempotent_ok = $ok_200( $idempotent ) && [] === $status_actions() && 1 === count( D5::$lifecycle ) && 'failed' === D5::$orders[ D5::ID ]['status'];
		$check( 'R32d 狀態變更 action：非付款回呼被 Core 拒絕（訂單已付款後收到失敗）或 Core 冪等（已是失敗）都不發——這一次沒有落盤的結果', $rejected_ok && $idempotent_ok,
			sprintf( 'rejected_ok=%s idempotent_ok=%s', var_export( $rejected_ok, true ), var_export( $idempotent_ok, true ) ) );
	} );

	// 已結束的訂單收到已付款，YS CART 自己會寄「已結束的訂單收到付款」。外掛不另寄，只在訂單上記訂單事件。
	$cell( 'R33a 已結束的訂單收到目前嘗試的已付款：YS CART 自己寄一封「已結束的訂單收到付款」；外掛記一筆訂單事件（rejected）、不寄第二封、不寫 option；重送也不寄、不重記', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $unapplied_events, $options_written ): void {
		$results = [];
		foreach ( [ 'cancelled', 'timeout' ] as $status ) {
			D5::reset();
			$nwp_to_nwp( $status );
			$first  = $notify( $paid( D5::NEW ), 'r33a-' . $status . '-1' );
			$again  = $notify( $paid( D5::NEW ), 'r33a-' . $status . '-2' );
			$events = $unapplied_events();
			$results[ $status ] = $ok_200( $first ) && $ok_200( $again ) && 2 === count( D5::$lifecycle ) && $status === D5::$orders[ D5::ID ]['status']
				&& 1 === count( $events ) && 'rejected' === ( $events[0]['data']['meta']['reason'] ?? null )
				&& [ 'admin_payment_received_after_close' ] === array_column( D5::$core_mails, 'key' ) && [] === D5::$mails && [] === $options_written();
		}
		$check( 'R33a 已結束的訂單收到目前嘗試的已付款：YS CART 自己寄一封「已結束的訂單收到付款」；外掛記一筆訂單事件（rejected）、不寄第二封、不寫 option；重送也不寄、不重記', ! in_array( false, $results, true ),
			json_encode( [ 'results' => $results, 'core_mails' => array_column( D5::$core_mails, 'key' ), 'mails' => count( D5::$mails ) ], JSON_UNESCAPED_UNICODE ) );
	} );

	// 原本：判不出 YS CART 已寄時收款待核照寄（寧可多一封）。現在外掛不寄任何信，四種情境都只留訂單事件。
	$cell( 'R33b 已結束的訂單、判不出 YS CART 已寄（沒有已通知紀錄、紀錄是別筆交易、結算資料壞掉、重讀訂單失敗）：外掛不寄信，只記一筆訂單事件（rejected）＋CRITICAL、回 200', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $unapplied_events, $options_written ): void {
		$variants = [
			'no_claim'          => static function (): void {
				D5::$core_closed_claim = false;
			},
			'other_transaction' => static function (): void {
				D5::$core_closed_claim = false;
				$detail = D5::detail( D5::ID );
				$detail['_ys_payment_settlement'] = [ 'schema' => 1, 'notices' => [ 'paid_after_close' => [ hash( 'sha256', 'payment|NWPOTHER' ) => 1764676800 ] ] ];
				D5::put_detail( D5::ID, $detail );
			},
			'malformed'         => static function (): void {
				D5::$core_closed_claim = false;
				$detail = D5::detail( D5::ID );
				$detail['_ys_payment_settlement'] = 'broken';
				D5::put_detail( D5::ID, $detail );
			},
			'reread_failed'     => static function (): void {
				D5::$before_lifecycle = static function ( int $id ): void {
					D5::$find_fail = [ $id ];
				};
			},
		];
		$results = [];
		foreach ( $variants as $name => $setup ) {
			D5::reset();
			$nwp_to_nwp( 'cancelled' );
			$setup();
			$response = $notify( $paid( D5::NEW ), 'r33b-' . $name );
			$events   = $unapplied_events();
			$ours     = count( array_filter( D5::$core_mails, static fn( array $m ): bool => 'admin_payment_settlement_unresolved' === $m['key'] ) ) + count( D5::$mails );
			$results[ $name ] = $ok_200( $response ) && 1 === count( $events ) && 'rejected' === ( $events[0]['data']['meta']['reason'] ?? null )
				&& D5::logged( 'error', 'CRITICAL', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::NEW, 'event_written' => true ] )
				&& 0 === $ours && [] === $options_written();
		}
		$check( 'R33b 已結束的訂單、判不出 YS CART 已寄（沒有已通知紀錄、紀錄是別筆交易、結算資料壞掉、重讀訂單失敗）：外掛不寄信，只記一筆訂單事件（rejected）＋CRITICAL、回 200', ! in_array( false, $results, true ), json_encode( $results ) );
	} );

	// 原本核 YSNewebpayPaymentReviewInbox::record() 的補寄規則。現在整個類別已刪除：改成核類別與檔案都不在，任何路徑都不會再走到它。
	$cell( 'R33c 收款待核類別已移除：YSNewebpayPaymentReviewInbox、YSNewebpayPaymentReviewAdmin 不存在、檔案不在；處理一份 Core 拒絕的已付款之後也沒有被載入', static function () use ( $check, $root, $nwp_to_nwp, $notify, $paid ): void {
		D5::reset();
		$nwp_to_nwp( 'cancelled' );
		$notify( $paid( D5::NEW ), 'r33c' );
		$classes = [ 'YSNewebpayPaymentReviewInbox', 'YSNewebpayPaymentReviewAdmin' ];
		$ok      = true;
		foreach ( $classes as $class ) {
			$ok = $ok && ! class_exists( '\\YangSheep\\YSCartNewebpay\\Gateway\\Newebpay\\' . $class, false )
				&& ! is_file( $root . '/src/Gateway/Newebpay/' . $class . '.php' );
		}
		$check( 'R33c 收款待核類別已移除：YSNewebpayPaymentReviewInbox、YSNewebpayPaymentReviewAdmin 不存在、檔案不在；處理一份 Core 拒絕的已付款之後也沒有被載入', $ok );
	} );

	// 原本核外掛判斷「YS CART 已寄」用的鍵與 Core 相同。現在外掛不讀那個鍵；Core 那半照舊核（已結束訂單的目前嘗試收款信由 Core 自己認領、自己寄）。
	// 外掛只為舊嘗試與不認得的已付款寄 Core 範本 admin_payment_settlement_unresolved（集中在 YSNewebpayStoreNotice），
	// 不碰 Core 的 _ys_payment_settlement、不寄 Core 的「已結束的訂單收到付款」範本；handler 自己不呼叫 wp_mail。
	$cell( 'R33d 原始碼契約：YS CART 仍自己認領並寄「已結束的訂單收到付款」（STATE_KEY、notices.paid_after_close、sha256(來源|交易)、生命週期以 payment 為來源、交易＝交易編號否則商店訂單編號）；外掛不讀那個鍵、不寄那個範本，店家信只走 Core 範本 admin_payment_settlement_unresolved（YSNewebpayStoreNotice）', static function () use ( $check, $root, $core ): void {
		$policy    = (string) @file_get_contents( $core . '/src/Services/Payment/YSPaymentSettlementPolicy.php' );
		$lifecycle = (string) @file_get_contents( $core . '/src/Services/Payment/YSPaymentLifecycleService.php' );
		$handler   = (string) file_get_contents( $root . '/src/Gateway/Newebpay/YSNewebpayWebhookHandler.php' );
		$notice    = (string) @file_get_contents( $root . '/src/Gateway/Newebpay/YSNewebpayStoreNotice.php' );
		$src_hits  = [];
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$text = $file->isFile() ? (string) file_get_contents( $file->getPathname() ) : '';
			if ( str_contains( $text, '_ys_payment_settlement' ) || str_contains( $text, 'admin_payment_received_after_close' ) ) {
				$src_hits[] = $file->getFilename();
			}
		}
		$core_ok   = 1 === preg_match( "/public const STATE_KEY = '_ys_payment_settlement';/", $policy )
			&& 1 === preg_match( "/\\\$key\\s+= hash\\( 'sha256', \\\$source \\. '\\|' \\. \\\$transaction \\);/", $policy )
			&& 1 === preg_match( "/\\\$root\\['notices'\\]\\['paid_after_close'\\]\\[ \\\$key \\] = \\\$now;/", $policy )
			&& 1 === preg_match( "/YSPaymentSettlementPolicy::notify_paid_after_close\\( \\\$order_id, 'payment', \\\$transaction, \\[/", $lifecycle )
			&& 1 === preg_match( "/\\\$transaction\\s+= '' !== \\\$trade_no \\? \\\$trade_no : \\\$mer_trade_no;/", $lifecycle );
		$plugin_ok = [] === $src_hits && ! str_contains( $handler, 'paid_after_close' ) && ! str_contains( $handler, 'wp_mail' )
			&& 1 === substr_count( $notice, "'admin_payment_settlement_unresolved'" ) && str_contains( $notice, '->send_payment_settlement_admin_notice(' )
			&& ! str_contains( $notice, 'paid_after_close' );
		$check( 'R33d 原始碼契約：YS CART 仍自己認領並寄「已結束的訂單收到付款」（STATE_KEY、notices.paid_after_close、sha256(來源|交易)、生命週期以 payment 為來源、交易＝交易編號否則商店訂單編號）；外掛不讀那個鍵、不寄那個範本，店家信只走 Core 範本 admin_payment_settlement_unresolved（YSNewebpayStoreNotice）', $core_ok && $plugin_ok,
			sprintf( 'core_ok=%s plugin_ok=%s src_hits=%s', var_export( $core_ok, true ), var_export( $plugin_ok, true ), json_encode( $src_hits ) ) );
	} );

	// 舊控制器在業務前 check_replay（保留＋立刻提交），
	// 查單失敗或無識別回 200、丟掉 handler 結果、例外後同簽第二投直接 200。下面各格照情況命名；每格都含「同簽再送」。
	// J-01 起不設重放鍵：「之後同簽只回 200 不再入帳」靠 handler 的已完成標記與 Core 狀態 CAS，不靠鍵。
	// 1.1.0 ADD3 起：非 YS 格式號碼不查資料庫，原本的「舊格式查找欄出錯」變體改成「查找欄出錯也碰不到，四投都回 404、不入帳」。
	$cell( 'N-LOOKUP-ERROR 查單 SQL 出錯（YS 格式讀單）：第一投與同簽第二投都回 500、不碰重放鍵、不入帳也不記收款待核；恢復後同簽才入帳，之後同簽只回 200 不再入帳。非 YS 格式號碼不查資料庫：四投都回 404、不入帳', static function () use ( $check, $put, $nwp_to_nwp, $notify, $paid, $ok_200, $inbox, $no_replay_key, $status_is, $status_actions ): void {
		$results = [];
		foreach ( [ 'lookup_column' => 'LEGACY900A', 'order_read' => D5::NEW ] as $variant => $number ) {
			D5::reset();
			if ( 'lookup_column' === $variant ) {
				$put( 900, [ 'gateway_id' => D5::CREDIT, 'payment_method' => D5::CREDIT, 'gateway_trade_no' => '' ], [ 'mer_trade_no' => 'LEGACY900A', 'newebpay_merchant_order_no' => 'LEGACY900A' ] );
				$order_id          = 900;
				D5::$lookup_error = true;
			} else {
				$nwp_to_nwp();
				$order_id      = D5::ID;
				D5::$find_fail = [ D5::ID ];
			}
			$signature = 'w6-lookup-' . $variant;
			$first     = $notify( $paid( $number ), $signature );
			$second    = $notify( $paid( $number ), $signature );
			$held_code = 'lookup_column' === $variant ? 404 : 500;
			$held      = $status_is( $first, $held_code ) && $status_is( $second, $held_code )
				&& [] === D5::$lifecycle && [] === $inbox() && 'pending' === D5::$orders[ $order_id ]['status'];
			D5::$lookup_error = false;
			D5::$find_fail    = [];
			$recovered = $notify( $paid( $number ), $signature );
			$replayed  = $notify( $paid( $number ), $signature );
			$results[ $variant ] = 'lookup_column' === $variant
				? $held && $status_is( $recovered, 404 ) && $status_is( $replayed, 404 ) && 'pending' === D5::$orders[ $order_id ]['status']
					&& [] === D5::$lifecycle && [] === $status_actions() && $no_replay_key() && [] === $inbox() && [] === D5::$sql
					&& ! D5::logged( 'error', 'Notify order lookup failed' )
				: $held && $ok_200( $recovered ) && $ok_200( $replayed ) && 'processing' === D5::$orders[ $order_id ]['status']
					&& 1 === count( D5::$lifecycle ) && 1 === count( $status_actions() ) && $no_replay_key() && [] === $inbox();
		}
		$check( 'N-LOOKUP-ERROR 查單 SQL 出錯（YS 格式讀單）：第一投與同簽第二投都回 500、不碰重放鍵、不入帳也不記收款待核；恢復後同簽才入帳，之後同簽只回 200 不再入帳。非 YS 格式號碼不查資料庫：四投都回 404、不入帳', ! in_array( false, $results, true ), json_encode( $results ) );
	} );

	$cell( 'N-LOOKUP-ERROR（無識別）已付款通知沒有商店訂單編號：不當成已完成的零紀錄——每次投遞都回 404 並記 CRITICAL（藍新會重送）；不寫 option、不寄信、不交 Core；不碰重放鍵', static function () use ( $check, $notify, $paid, $inbox, $no_replay_key ): void {
		D5::reset();
		$statuses = [];
		foreach ( [ 1, 2, 3 ] as $i ) {
			$statuses[] = $notify( $paid( '' ), 'w6-no-id' )->get_status();
		}
		$crit = array_values( array_filter( D5::$logs, static fn( array $log ): bool => 'error' === $log[0] && str_starts_with( (string) $log[2], 'CRITICAL' ) && '' === ( $log[3]['merchant_order_no'] ?? null ) ) );
		$ok   = [ 404, 404, 404 ] === $statuses && 3 === count( $crit ) && ! array_key_exists( 'order_id', $crit[0][3] ?? [] ) && $no_replay_key()
			&& [] === $inbox() && [] === D5::$mails && [] === D5::$core_mails && [] === D5::$lifecycle && [ 'admin_email', 'blogname' ] === array_keys( D5::$options );
		$check( 'N-LOOKUP-ERROR（無識別）已付款通知沒有商店訂單編號：不當成已完成的零紀錄——每次投遞都回 404 並記 CRITICAL（藍新會重送）；不寫 option、不寄信、不交 Core；不碰重放鍵', $ok,
			sprintf( 'statuses=%s criticals=%d mails=%d', json_encode( $statuses ), count( $crit ), count( D5::$mails ) ) );
	} );

	// 1.1.0 ADD4 起外掛交給 Core 前不寫（沒有 persist_failed），外掛自己的寫入只剩 Core 證實後的已處理標記。
	$cell( 'N-WRITE-FALSE 外掛寫付款明細失敗（只剩 Core 入帳後的已處理標記）：Core 照常入帳一次，第一投與同簽第二投都回 200、記 warning、不碰重放鍵；第二投走 Core 冪等；恢復後同簽補上標記，之後同簽不再交 Core，狀態變更 action 只發一次', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $no_replay_key, $status_is, $status_actions ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$before_update = static fn( string $kind ): mixed => 'plugin' === $kind ? false : null;
		$first  = $notify( $paid( D5::NEW ), 'w6-write' );
		$second = $notify( $paid( D5::NEW ), 'w6-write' );
		$held   = $ok_200( $first ) && $ok_200( $second ) && 2 === count( D5::$lifecycle ) && 'processing' === D5::$orders[ D5::ID ]['status']
			&& ! array_key_exists( '_ys_newebpay_completed_trade_no', D5::detail( D5::ID ) ) && D5::logged( 'warning', '已處理標記未寫入' );
		D5::$before_update = null;
		$recovered = $notify( $paid( D5::NEW ), 'w6-write' );
		$replayed  = $notify( $paid( D5::NEW ), 'w6-write' );
		$ok        = $held && $ok_200( $recovered ) && $ok_200( $replayed ) && 'processing' === D5::$orders[ D5::ID ]['status'] && $no_replay_key()
			&& 3 === count( D5::$lifecycle ) && 1 === count( $status_actions() ) && 'NWP000500' === ( D5::detail( D5::ID )['_ys_newebpay_completed_trade_no'] ?? null );
		$check( 'N-WRITE-FALSE 外掛寫付款明細失敗（只剩 Core 入帳後的已處理標記）：Core 照常入帳一次，第一投與同簽第二投都回 200、記 warning、不碰重放鍵；第二投走 Core 冪等；恢復後同簽補上標記，之後同簽不再交 Core，狀態變更 action 只發一次', $ok,
			sprintf( 'first=%d second=%d recovered=%d replayed=%d lifecycle=%d actions=%d', $first->get_status(), $second->get_status(), $recovered->get_status(), $replayed->get_status(), count( D5::$lifecycle ), count( $status_actions() ) ) );
	} );

	// 1.1.0 ADD4 起外掛交給 Core 前不寫：外掛寫入時丟例外只會發生在 Core 證實之後（已處理標記），Core 已入帳一次。
	// 這時回 500、狀態變更 action 沒發（標記寫入原本就是這樣，這格不改這個行為），恢復後只走 Core 冪等、不重複發。
	$cell( 'N-THROW-REPLAY 丟例外（外掛寫已處理標記時：Core 已入帳一次；Core 轉狀態時：未入帳）：不外逸、回 500、不碰重放鍵；恢復後同簽實際重跑、只入帳一次、狀態變更 action 不重複發', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $no_replay_key, $status_is, $status_actions ): void {
		$results = [];
		foreach ( [ 'plugin_write', 'core_lifecycle' ] as $variant ) {
			D5::reset();
			$nwp_to_nwp();
			if ( 'plugin_write' === $variant ) {
				D5::$before_update = static function ( string $kind ): mixed {
					if ( 'plugin' === $kind ) {
						throw new \RuntimeException( 'fixture plugin write exception' );
					}
					return null;
				};
			} else {
				D5::$lifecycle_force = [ 'throw' ];
			}
			$signature = 'w6-throw-' . $variant;
			$thrown    = null;
			$first     = null;
			try {
				$first = $notify( $paid( D5::NEW ), $signature );
			} catch ( \Throwable $error ) {
				$thrown = get_class( $error );
			}
			// 外掛寫標記時丟例外：Core 已入帳一次（處理中、paid_at 有值）；Core 轉狀態時丟例外：還是待付款。
			$applied_once = 'plugin_write' === $variant
				? 'processing' === D5::$orders[ D5::ID ]['status'] && 1 === count( D5::$lifecycle ) && D5::NOW === D5::$orders[ D5::ID ]['paid_at']
				: 'pending' === D5::$orders[ D5::ID ]['status'];
			$held = null === $thrown && null !== $first && $status_is( $first, 500 ) && $applied_once && [] === $status_actions();
			D5::$before_update   = null;
			D5::$lifecycle_force = [];
			$calls_before = count( D5::$lifecycle );
			$recovered    = $notify( $paid( D5::NEW ), $signature );
			$replayed     = $notify( $paid( D5::NEW ), $signature );
			$results[ $variant ] = $held && $ok_200( $recovered ) && $ok_200( $replayed ) && 'processing' === D5::$orders[ D5::ID ]['status']
				&& $calls_before + 1 === count( D5::$lifecycle )
				&& ( 'plugin_write' === $variant ? count( $status_actions() ) <= 1 : 1 === count( $status_actions() ) )
				&& 'NWP000500' === ( D5::detail( D5::ID )['_ys_newebpay_completed_trade_no'] ?? null ) && $no_replay_key();
			if ( null !== $thrown ) {
				$results[ $variant . '_thrown' ] = $thrown;
			}
			if ( ! $results[ $variant ] ) {
				$results[ $variant . '_actions' ] = count( $status_actions() );
				$results[ $variant . '_lifecycle' ] = count( D5::$lifecycle );
			}
		}
		$check( 'N-THROW-REPLAY 丟例外（外掛寫已處理標記時：Core 已入帳一次；Core 轉狀態時：未入帳）：不外逸、回 500、不碰重放鍵；恢復後同簽實際重跑、只入帳一次、狀態變更 action 不重複發', [ 'plugin_write' => true, 'core_lifecycle' => true ] === $results, json_encode( $results ) );
	} );

	// ── 藍新乾淨查無收斂、查單判讀 ──
	// 乾淨查無而且已付款：一筆 CRITICAL＋404；未付款（取號、失敗）：warning＋200；查單讀錯：500。不新增任何以簽章或時間為條件的鍵。
	$ghost               = 'YS999999999T1700000000';
	$criticals           = static fn(): array => array_values( array_filter( D5::$logs, static fn( array $log ): bool => 'error' === $log[0] && str_starts_with( (string) $log[2], 'CRITICAL' ) ) );
	$not_found_criticals = static fn(): array => array_values( array_filter( $criticals(), static fn( array $log ): bool => str_contains( (string) $log[2], 'Notify order not found' ) ) );
	$errors              = static fn(): array => array_values( array_filter( D5::$logs, static fn( array $log ): bool => 'error' === $log[0] ) );
	$not_found_404      = static fn( \WP_REST_Response $r ): bool => 404 === $r->get_status() && [ 'Status' => 'FAILED', 'Message' => 'Order not found.' ] === $r->get_data();
	$legacy_current      = static function ( int $id, string $number ) use ( $put ): void {
		$put( $id, [ 'gateway_id' => D5::CREDIT, 'payment_method' => D5::CREDIT, 'gateway_trade_no' => '' ], [ 'mer_trade_no' => $number, 'newebpay_merchant_order_no' => $number ] );
	};

	$cell( 'T-NW-1 號碼是不存在的 YS999999999T…、已驗章且已付款：回 404；一筆 CRITICAL 含 MerchantOrderNo、TradeNo、Amt、PaymentType 與拆出的訂單 ID，不含卡號；沒有新增 option、沒有任何訂單被改', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ghost, $criticals, $not_found_criticals, $options_written, $not_found_404 ): void {
		D5::reset();
		$nwp_to_nwp();
		$before   = D5::$orders;
		$response = $notify( $paid( $ghost, 'CREDIT', [ 'Card6No' => 'C6X5521', 'Card4No' => 'C4X9137' ] ), 't-nw-1' );
		$crit     = $not_found_criticals();
		$context  = $crit[0][3] ?? [];
		$logs     = (string) json_encode( D5::$logs, JSON_UNESCAPED_UNICODE );
		$check( 'T-NW-1 號碼是不存在的 YS999999999T…、已驗章且已付款：回 404；一筆 CRITICAL 含 MerchantOrderNo、TradeNo、Amt、PaymentType 與拆出的訂單 ID，不含卡號；沒有新增 option、沒有任何訂單被改',
			$not_found_404( $response ) && 1 === count( $crit ) && 1 === count( $criticals() )
			&& $ghost === ( $context['merchant_order_no'] ?? null ) && 'NWP000000' === ( $context['trade_no'] ?? null )
			&& 100.0 === ( $context['amount'] ?? null ) && 'CREDIT' === ( $context['payment_type'] ?? null ) && 999999999 === ( $context['order_id'] ?? null )
			&& ! str_contains( $logs, 'C6X5521' ) && ! str_contains( $logs, 'C4X9137' )
			&& [] === $options_written() && $before === D5::$orders && [] === D5::$lifecycle && [] === D5::$events && [] === D5::$mails && [] === D5::$core_mails,
			json_encode( [ 'status' => $response->get_status(), 'data' => $response->get_data(), 'crit' => $crit, 'options' => $options_written() ], JSON_UNESCAPED_UNICODE ) );
	} );

	$cell( 'T-NW-2 同一個不存在的號碼，只取號（VACC、沒有 PayTime）或失敗：回 200，只有 warning、沒有 error', static function () use ( $check, $nwp_to_nwp, $notify, $take_number, $failed, $ok_200, $ghost, $errors, $options_written ): void {
		$results = [];
		foreach ( [ 'take_number' => $take_number( $ghost ), 'failed' => $failed( $ghost ) ] as $name => $decoded ) {
			D5::reset();
			$nwp_to_nwp();
			$response = $notify( $decoded, 't-nw-2-' . $name );
			$results[ $name ] = $ok_200( $response ) && [] === $errors() && D5::logged( 'warning', 'Notify order not found', [ 'merchant_order_no' => $ghost ] )
				&& [] === $options_written() && [] === D5::$lifecycle && [] === D5::$events;
		}
		$check( 'T-NW-2 同一個不存在的號碼，只取號（VACC、沒有 PayTime）或失敗：回 200，只有 warning、沒有 error', [ 'take_number' => true, 'failed' => true ] === $results, json_encode( $results ) );
	} );

	$cell( 'T-NW-3 號碼拆得出的訂單存在、號碼不在目前嘗試也不在歷史（UNKNOWN），已付款：回 404，CRITICAL 帶拆出的訂單 ID，該單沒有被改', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $not_found_criticals, $options_written, $not_found_404 ): void {
		D5::reset();
		$nwp_to_nwp();
		$before   = D5::$orders;
		$lost     = 'YS57T1600000000';
		$response = $notify( $paid( $lost ), 't-nw-3' );
		$crit     = $not_found_criticals();
		$check( 'T-NW-3 號碼拆得出的訂單存在、號碼不在目前嘗試也不在歷史（UNKNOWN），已付款：回 404，CRITICAL 帶拆出的訂單 ID，該單沒有被改',
			$not_found_404( $response ) && 1 === count( $crit ) && D5::ID === ( $crit[0][3]['order_id'] ?? null ) && $lost === ( $crit[0][3]['merchant_order_no'] ?? null )
			&& $before === D5::$orders && [] === D5::$lifecycle && [] === D5::$events && [] === $options_written(),
			json_encode( [ 'status' => $response->get_status(), 'crit' => $crit ], JSON_UNESCAPED_UNICODE ) );
	} );

	$cell( 'T-NW-4 號碼含訂單 ID 的查單判讀（Core 沒有 find_checked）：ready=false 回 500 且不讀單；上一句留下 last_error、本句查無回 404；讀錯、例外回 500；恢復後照常入帳', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $ghost, $not_found_criticals, $status_is ): void {
		$out = [];
		D5::reset();
		$nwp_to_nwp();
		$GLOBALS['wpdb']->ready = false;
		$first = $notify( $paid( D5::NEW ), 't-nw-4-ready' );
		$out['ready_false'] = $status_is( $first, 500 ) && [] === D5::$find_calls && [] === D5::$lifecycle && [] === $not_found_criticals();
		$GLOBALS['wpdb']->ready = true;
		$retry = $notify( $paid( D5::NEW ), 't-nw-4-ready' );
		$out['ready_recovered'] = $ok_200( $retry ) && 'processing' === D5::$orders[ D5::ID ]['status'];

		D5::reset();
		$nwp_to_nwp();
		$GLOBALS['wpdb']->last_error = 'fixture stale error from previous statement';
		$stale = $notify( $paid( $ghost ), 't-nw-4-stale' );
		$out['stale_missing'] = 404 === $stale->get_status() && 1 === count( $not_found_criticals() );

		D5::reset();
		$nwp_to_nwp();
		D5::$find_fail = [ D5::ID ];
		$sql = $notify( $paid( D5::NEW ), 't-nw-4-sql' );
		$out['sql_error'] = $status_is( $sql, 500 ) && [] === D5::$lifecycle && [] === $not_found_criticals()
			&& D5::logged( 'error', 'Notify order lookup failed', [ 'merchant_order_no' => D5::NEW ] );

		D5::reset();
		$nwp_to_nwp();
		D5::$find_throw = [ D5::ID ];
		$thrown = $notify( $paid( D5::NEW ), 't-nw-4-throw' );
		$out['throw'] = $status_is( $thrown, 500 ) && [] === D5::$lifecycle && [] === $not_found_criticals()
			&& D5::logged( 'error', 'Notify order lookup failed', [ 'merchant_order_no' => D5::NEW ] );
		$check( 'T-NW-4 號碼含訂單 ID 的查單判讀（Core 沒有 find_checked）：ready=false 回 500 且不讀單；上一句留下 last_error、本句查無回 404；讀錯、例外回 500；恢復後照常入帳',
			! method_exists( \YangSheep\Ecommerce\Models\YSOrder::class, 'find_checked' ) && ! in_array( false, $out, true ), json_encode( $out ) );
	} );

	$cell( 'T-NW-4b 號碼含訂單 ID 的查單判讀（Core 有 find_checked）：交給 find_checked、不呼叫 find；ready=false、讀錯、例外、非預期形狀回 500；上一句留下 last_error 的查無回 404', static function () use ( $check, $root, $core ): void {
		$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', __FILE__, '--root=' . $root, '--core=' . $core, '--cell=find-checked' ];
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		proc_close( $process );
		$check( 'T-NW-4b 號碼含訂單 ID 的查單判讀（Core 有 find_checked）：交給 find_checked、不呼叫 find；ready=false、讀錯、例外、非預期形狀回 500；上一句留下 last_error 的查無回 404',
			str_contains( $out, 'FIND-CHECKED-OK' ) && '' === $err && ! str_contains( $out, 'Warning' ) && ! str_contains( $out, 'Deprecated' ), trim( $out . ' ' . $err ) );
	} );

	// 1.1.0 ADD3 起改判：號碼不含訂單 ID 時不查資料庫（不再查 payuni_mer_trade_no 查找欄，Core 3.0.2.1 的老站沒有這欄）。
	// 原本會回 500 的四種查找欄故障旗標都碰不到；一張、兩張單帶著都一樣乾淨查無：已付款回 404＋一筆不帶 order_id 的 CRITICAL，不入帳、不改訂單。
	$cell( 'T-NW-5 號碼不含訂單 ID：不查資料庫。SQL 出錯、prepare 回空字串、查詢丟例外、ready=false 的旗標都碰不到；一張或兩張單帶著都是乾淨查無，已付款回 404＋一筆不帶 order_id 的 CRITICAL，不入帳、不改訂單', static function () use ( $check, $notify, $paid, $legacy_current, $not_found_criticals, $not_found_404 ): void {
		$out = [];
		$flags = [
			'sql_error'     => static function (): void { D5::$lookup_error = true; },
			'prepare_empty' => static function (): void { D5::$prepare_empty = true; },
			'throw'         => static function (): void { D5::$lookup_throw = true; },
			'ready_false'   => static function (): void { $GLOBALS['wpdb']->ready = false; },
			'one_row'       => static function (): void {},
			'two_rows'      => static function () use ( $legacy_current ): void { $legacy_current( 901, 'LEGACY900A' ); },
		];
		foreach ( $flags as $name => $arm ) {
			D5::reset();
			$legacy_current( 900, 'LEGACY900A' );
			$arm();
			$before   = D5::$orders;
			$response = $notify( $paid( 'LEGACY900A' ), 't-nw-5-' . $name );
			$crit     = $not_found_criticals();
			$out[ $name ] = $not_found_404( $response ) && [] === D5::$lifecycle && 1 === count( $crit ) && ! array_key_exists( 'order_id', $crit[0][3] )
				&& $before === D5::$orders && [] === D5::$sql && ! D5::logged( 'error', 'Notify order lookup failed' );
		}
		$check( 'T-NW-5 號碼不含訂單 ID：不查資料庫。SQL 出錯、prepare 回空字串、查詢丟例外、ready=false 的旗標都碰不到；一張或兩張單帶著都是乾淨查無，已付款回 404＋一筆不帶 order_id 的 CRITICAL，不入帳、不改訂單', ! in_array( false, $out, true ), json_encode( $out ) );
	} );

	$cell( 'T-NW-9 同一份已付款查無的通知連送四次（首次投遞加三次重送）：四次都回 404、都記 CRITICAL；沒有以簽章或時間為條件的鍵把後面幾次吞掉', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ghost, $not_found_criticals, $options_written, $not_found_404, $no_replay_key ): void {
		D5::reset();
		$nwp_to_nwp();
		$statuses = [];
		$all_404  = true;
		for ( $i = 0; $i < 4; ++$i ) {
			$response   = $notify( $paid( $ghost ), 't-nw-9' );
			$statuses[] = $response->get_status();
			$all_404    = $all_404 && $not_found_404( $response );
		}
		$check( 'T-NW-9 同一份已付款查無的通知連送四次（首次投遞加三次重送）：四次都回 404、都記 CRITICAL；沒有以簽章或時間為條件的鍵把後面幾次吞掉',
			$all_404 && 4 === count( $not_found_criticals() ) && $no_replay_key() && [] === D5::$replay && [] === $options_written(),
			json_encode( [ 'statuses' => $statuses, 'criticals' => count( $not_found_criticals() ) ] ) );
	} );

	// ── 拆收款待核。對得到單的未入帳款項，紀錄留在訂單上（訂單事件或遲到付款帳本），寫成才 ack；
	// 舊 Core 上不另寄店家信，不寫任何站台 option。（$unapplied_events、$options_written 定義在 R26a 之前，舊格也用。）

	$cell( 'T-NW-6 Core 拒收已付款（金額不符）：寫成一筆訂單事件、有 CRITICAL、回 200；事件寫不進去回 500；同一份簽章再送事件不重複、回 200；不寄信、不寫 option、不寫已處理標記', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $status_is, $unapplied_events, $options_written, $status_actions, $no_replay_key ): void {
		$out = [];
		D5::reset();
		$nwp_to_nwp();
		D5::$lifecycle_force = [ 'rejected', 'rejected', 'rejected' ];
		D5::$event_fail      = true;
		$blocked = $notify( $paid( D5::NEW ), 't-nw-6' );
		$out['event_fail'] = $status_is( $blocked, 500 ) && [] === $unapplied_events()
			&& D5::logged( 'error', 'CRITICAL', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::NEW, 'event_written' => false ] );
		D5::$event_fail = false;
		$first  = $notify( $paid( D5::NEW ), 't-nw-6' );
		$events = $unapplied_events();
		$meta   = $events[0]['data']['meta'] ?? [];
		$out['recorded'] = $ok_200( $first ) && 1 === count( $events ) && D5::ID === $events[0]['order_id']
			&& 'newebpay_unapplied_paid:' . hash( 'sha256', D5::NEW . '|NWP000500' ) === $events[0]['key']
			&& 'rejected' === ( $meta['reason'] ?? null ) && D5::NEW === ( $meta['merchant_order_no'] ?? null ) && 'NWP000500' === ( $meta['trade_no'] ?? null ) && 100.0 === ( $meta['amount'] ?? null )
			&& str_contains( (string) ( $events[0]['data']['message'] ?? '' ), D5::NEW )
			&& D5::logged( 'error', 'CRITICAL', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::NEW, 'event_written' => true ] );
		$again = $notify( $paid( D5::NEW ), 't-nw-6' );
		$out['replay'] = $ok_200( $again ) && 1 === count( $unapplied_events() ) && 3 === count( D5::$lifecycle );
		$out['state'] = 'pending' === D5::$orders[ D5::ID ]['status'] && ! array_key_exists( '_ys_newebpay_last_action', D5::detail( D5::ID ) )
			&& [] === $options_written() && [] === D5::$mails && [] === D5::$core_mails && [] === $status_actions() && $no_replay_key();
		$check( 'T-NW-6 Core 拒收已付款（金額不符）：寫成一筆訂單事件、有 CRITICAL、回 200；事件寫不進去回 500；同一份簽章再送事件不重複、回 200；不寄信、不寫 option、不寫已處理標記',
			! in_array( false, $out, true ), json_encode( $out ) );
	} );

	$cell( 'T-NW-7 舊嘗試收到已付款：帳本與訂單事件都寫成回 200、恰好一封店家信、log 不是 CRITICAL（event_written=true）；帳本寫不進去回 500、不寄，恢復後補一封；帳本結果是 not_retired 走不認得的路（事件與已通知認領寫成 200＋一封、寫不進去 500 不寄）；都不寫任何 option、重送不再寄', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $status_is, $ledger, $late_events, $unapplied_events, $options_written, $store_notices, $notice_claims ): void {
		$out = [];
		D5::reset();
		$nwp_to_nwp();
		$first = $notify( $paid( D5::OLD ), 't-nw-7-a' );
		$again = $notify( $paid( D5::OLD ), 't-nw-7-a' );
		// 帳本與事件都寫成：兩次都只記一般 error log（event_written=true），整段沒有任何 CRITICAL。
		$critical = array_filter( D5::$logs, static fn( array $log ): bool => str_contains( (string) ( $log[2] ?? '' ), 'CRITICAL' ) );
		$out['recorded'] = $ok_200( $first ) && $ok_200( $again ) && 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() )
			&& [] === $unapplied_events() && 'pending' === D5::$orders[ D5::ID ]['status']
			&& [] === $options_written() && [] === D5::$mails && 1 === count( $store_notices() ) && 1 === count( D5::$core_mails )
			&& [ 'newebpay_late_paid:' . hash( 'sha256', D5::OLD . '|NWP' . substr( D5::OLD, -6 ) ) ] === array_keys( $notice_claims( D5::ID ) )
			&& [ $late_events()[0]['key'] ?? null ] === array_keys( $notice_claims( D5::ID ) )
			&& [] === $critical
			&& D5::logged( 'error', '藍新先前付款嘗試收到付款，未自動入帳，已記入遲到付款帳本', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::OLD, 'event_written' => true, 'error_class' => '' ] );

		D5::reset();
		$nwp_to_nwp();
		D5::$before_update = static fn( string $kind ): mixed => 'core' === $kind ? false : null;
		$failed = $notify( $paid( D5::OLD ), 't-nw-7-b' );
		$out['ledger_fail'] = $status_is( $failed, 500 ) && [] === $ledger( D5::ID ) && [] === $late_events() && [] === $options_written() && [] === D5::$core_mails && [] === $notice_claims( D5::ID );
		D5::$before_update = null;
		$retry = $notify( $paid( D5::OLD ), 't-nw-7-b' );
		$out['ledger_recovered'] = $ok_200( $retry ) && 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() ) && [] === $options_written()
			&& 1 === count( $store_notices() ) && 1 === count( D5::$core_mails ) && 1 === count( $notice_claims( D5::ID ) );

		foreach ( [ 'event_ok' => false, 'event_fail' => true ] as $name => $event_fail ) {
			D5::reset();
			$nwp_to_nwp();
			D5::$event_fail         = $event_fail;
			$history                = D5::detail( D5::ID )['ys_payment_attempt_history'];
			// 帳本寫入讀到的那一列上，舊號已不在歷史（例如並行的重付把歷史擠掉）：帳本回 not_retired。
			$trim = static function (): void {
				$detail = D5::detail( D5::ID );
				$detail['ys_payment_attempt_history'] = [];
				D5::put_detail( D5::ID, $detail );
			};
			D5::$before_core_select = $trim;
			$response = $notify( $paid( D5::OLD ), 't-nw-7-c-' . $name );
			$events   = $unapplied_events();
			$again    = $response;
			if ( ! $event_fail ) {
				// 同一筆再到達、又遇上同樣的競態（歷史放回去讓控制器判成舊嘗試，帳本寫入時再被擠掉）：事件不重複、不再寄。
				$detail = D5::detail( D5::ID );
				$detail['ys_payment_attempt_history'] = $history;
				D5::put_detail( D5::ID, $detail );
				D5::$before_core_select = $trim;
				$again = $notify( $paid( D5::OLD ), 't-nw-7-c-' . $name . '-again' );
			}
			$out[ 'not_retired_' . $name ] = ( $event_fail
				? $status_is( $response, 500 ) && [] === $events && [] === D5::$core_mails && [] === $notice_claims( D5::ID )
				: $ok_200( $response ) && $ok_200( $again ) && 1 === count( $events ) && 'unknown_attempt' === ( $events[0]['data']['meta']['reason'] ?? null )
					&& D5::logged( 'error', 'CRITICAL', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::OLD, 'event_written' => true ] )
					&& 1 === count( $unapplied_events() ) && 1 === count( $store_notices() ) && 1 === count( D5::$core_mails ) && [ $events[0]['key'] ] === array_keys( $notice_claims( D5::ID ) ) )
				&& null === D5::$before_core_select && [] === $ledger( D5::ID ) && [] === $late_events() && [] === $options_written() && [] === D5::$mails;
		}
		$check( 'T-NW-7 舊嘗試收到已付款：帳本與訂單事件都寫成回 200、恰好一封店家信、log 不是 CRITICAL（event_written=true）；帳本寫不進去回 500、不寄，恢復後補一封；帳本結果是 not_retired 走不認得的路（事件與已通知認領寫成 200＋一封、寫不進去 500 不寄）；都不寫任何 option、重送不再寄',
			! in_array( false, $out, true ), json_encode( $out ) );
	} );

	$cell( 'T-NW-7b 舊嘗試收到沒有 TradeNo 的已付款：帳本鍵改用回呼內容雜湊，「已通知」認領鍵等於這筆遲到付款的訂單事件鍵；同一個舊號碼收到兩筆不同的無 TradeNo 已付款各寄一封，各自重送不再寄', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $ledger, $late_events, $options_written, $store_notices, $notice_claims ): void {
		$out = [];
		D5::reset();
		$nwp_to_nwp();
		$no_trade = static function ( string $pay_time ) use ( $paid ): array {
			$decoded = $paid( D5::OLD );
			unset( $decoded['Result']['TradeNo'] );
			$decoded['Result']['PayTime'] = $pay_time;
			return $decoded;
		};
		$first   = $notify( $no_trade( '2026-12-02 12:00:00' ), 't-nw-7b-a' );
		$again   = $notify( $no_trade( '2026-12-02 12:00:00' ), 't-nw-7b-a' );
		$entries = array_keys( $ledger( D5::ID )[ D5::OLD ] ?? [] );
		$events  = $late_events();
		$claims  = array_keys( $notice_claims( D5::ID ) );
		$out['first'] = $ok_200( $first ) && $ok_200( $again ) && 1 === count( $entries ) && str_starts_with( (string) ( $entries[0] ?? '' ), 'sha256:' )
			&& 1 === count( $events ) && 1 === count( $store_notices() ) && 1 === count( D5::$core_mails )
			&& [ 'newebpay_late_paid:' . hash( 'sha256', D5::OLD . '|' . ( $entries[0] ?? '' ) ) ] === $claims
			&& [ $events[0]['key'] ?? null ] === $claims;
		$second     = $notify( $no_trade( '2026-12-02 13:00:00' ), 't-nw-7b-b' );
		$replay     = $notify( $no_trade( '2026-12-02 13:00:00' ), 't-nw-7b-b' );
		$claims     = array_keys( $notice_claims( D5::ID ) );
		$event_keys = array_column( $late_events(), 'key' );
		sort( $claims );
		sort( $event_keys );
		$out['second'] = $ok_200( $second ) && $ok_200( $replay ) && 2 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] )
			&& 2 === count( $event_keys ) && 2 === count( $store_notices() ) && 2 === count( D5::$core_mails )
			&& $event_keys === $claims && ! in_array( 'newebpay_late_paid:' . hash( 'sha256', D5::OLD . '|' ), $claims, true );
		$out['state'] = 'pending' === D5::$orders[ D5::ID ]['status'] && [] === $options_written() && [] === D5::$mails;
		$check( 'T-NW-7b 舊嘗試收到沒有 TradeNo 的已付款：帳本鍵改用回呼內容雜湊，「已通知」認領鍵等於這筆遲到付款的訂單事件鍵；同一個舊號碼收到兩筆不同的無 TradeNo 已付款各寄一封，各自重送不再寄',
			! in_array( false, $out, true ), json_encode( $out ) );
	} );

	$cell( 'T-NW-8 原始碼契約：src、templates 沒有 PaymentReviewInbox、PaymentReviewAdmin、ys_newebpay_payment_review_、收款待核；設定頁分頁清單沒有收款待核', static function () use ( $check, $root ): void {
		$hits = [];
		foreach ( [ 'src', 'templates' ] as $dir ) {
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( $file->isFile() && 1 === preg_match( '/PaymentReviewInbox|PaymentReviewAdmin|ys_newebpay_payment_review_|收款待核/u', (string) file_get_contents( $file->getPathname() ) ) ) {
					$hits[] = substr( str_replace( '\\', '/', $file->getPathname() ), strlen( str_replace( '\\', '/', $root ) ) + 1 );
				}
			}
		}
		$settings = str_replace( "\r\n", "\n", (string) file_get_contents( $root . '/src/Gateway/Newebpay/YSNewebpaySettings.php' ) );
		$tabs_ok  = 1 === preg_match( '/public const TABS = \[(.*?)\];/s', $settings, $tabs ) && str_contains( $tabs[1], "'api'" ) && ! str_contains( $tabs[1], "'review'" );
		$check( 'T-NW-8 原始碼契約：src、templates 沒有 PaymentReviewInbox、PaymentReviewAdmin、ys_newebpay_payment_review_、收款待核；設定頁分頁清單沒有收款待核',
			[] === $hits && $tabs_ok, json_encode( [ 'hits' => $hits, 'tabs_ok' => $tabs_ok ], JSON_UNESCAPED_UNICODE ) );
	} );

	// ── 舊嘗試與不認得的已付款寄恰好一封店家信，以及相關的失敗、並行與不外洩測格。

	$cell( 'T-NW-10 舊嘗試已付款：訂單已付款（重複付款）時店家信寫明重複付款並請退款；訂單已取消、逾時時寫明沒有入帳也沒有恢復訂單；都恰好一封、訂單狀態不動、重送不再寄', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $ledger, $late_events, $store_notices ): void {
		$out = [];
		foreach ( [ 'processing', 'cancelled', 'timeout' ] as $status ) {
			D5::reset();
			$nwp_to_nwp( $status );
			$first    = $notify( $paid( D5::OLD ), 't-nw-10-' . $status . '-1' );
			$again    = $notify( $paid( D5::OLD ), 't-nw-10-' . $status . '-2' );
			$notices  = $store_notices();
			$handling = (string) ( $notices[0]['extra']['unresolved_handling'] ?? '' );
			$message  = (string) ( $late_events()[0]['data']['message'] ?? '' );
			$duplicate = 'processing' === $status;
			$out[ $status ] = $ok_200( $first ) && $ok_200( $again ) && $status === D5::$orders[ D5::ID ]['status'] && [] === D5::$lifecycle
				&& 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() )
				&& 1 === count( $notices ) && 1 === count( D5::$core_mails ) && [] === D5::$mails && D5::ID === ( $notices[0]['order_id'] ?? null )
				&& ( $duplicate
					? str_contains( $handling, '重複付款' ) && str_contains( $handling, '退款' ) && str_contains( $message, '重複付款' )
					: ! str_contains( $handling, '重複付款' ) && str_contains( $handling, '沒有自動入帳' ) && str_contains( $handling, '恢復' ) );
		}
		$check( 'T-NW-10 舊嘗試已付款：訂單已付款（重複付款）時店家信寫明重複付款並請退款；訂單已取消、逾時時寫明沒有入帳也沒有恢復訂單；都恰好一封、訂單狀態不動、重送不再寄',
			! in_array( false, $out, true ), json_encode( $out ) );
	} );

	// Core 的 CAS：輸的一方重讀到與自己要寫的內容相同時回 NO_OP，decision 仍是它自己 closure 設的值（YSPaymentDetailStore :640-642）。
	// 外掛只能在「這一次真的寫入（UPDATED）」時寄，否則兩個並行的同內容寫入會各寄一封。
	// $nth：要被另一個行程搶先的是這一份的第幾次 Core 寫入。舊嘗試依序是遲到付款帳本、給 YS CART 的紀錄（YS CART 3.0.5 起才寫）、已通知認領；
	// 不認得的號碼沒有帳本那一次。$claim_nth 是已通知認領在不認得的號碼是第幾次，舊嘗試再加一。
	$claim_nth         = class_exists( \YangSheep\Ecommerce\Services\Payment\YSPaymentLateSuccess::class ) ? 2 : 1;
	$same_content_race = static function ( array $nth = [ 1 ] ) {
		$seen = 0;
		return static function ( string $kind, int $id, array $writes ) use ( &$seen, $nth ): mixed {
			if ( 'core' !== $kind ) {
				return null;
			}
			++$seen;
			if ( ! in_array( $seen, $nth, true ) ) {
				return null;
			}
			// 另一個行程搶先寫入了一模一樣的內容：這一份的 UPDATE 比不中（0 列），讀回內容等於自己要寫的。
			foreach ( $writes as $column => $value ) {
				D5::$orders[ $id ][ $column ] = 'payment_detail' === $column ? D5::stored( $value ) : $value;
			}
			return 0;
		};
	};
	$cell( 'T-NW-11 並行同內容寫入（Core 回 NO_OP）：舊嘗試帳本、不認得的已通知認領都由另一個行程寫入時，這一份回 200 但不寄信（恰好一封由寫入的一方寄）', static function () use ( $check, $nwp_to_nwp, $repay_and_trim, $notify, $paid, $ok_200, $ledger, $late_events, $unapplied_events, $store_notices, $notice_claims, $same_content_race, $claim_nth ): void {
		$out = [];
		// 舊嘗試：帳本與已通知認領都由另一個行程搶先寫入；或帳本由這一份寫入、認領被另一個行程搶先。兩種都由另一個行程寄，這一份不寄。
		foreach ( [ 'retired' => range( 1, $claim_nth + 1 ), 'retired_claim_only' => [ $claim_nth + 1 ] ] as $name => $nth ) {
			D5::reset();
			$nwp_to_nwp();
			D5::$before_update = $same_content_race( $nth );
			$retired = $notify( $paid( D5::OLD ), 't-nw-11-' . $name );
			$out[ $name ] = $ok_200( $retired ) && 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() )
				&& [ $late_events()[0]['key'] ?? null ] === array_keys( $notice_claims( D5::ID ) ) && [] === D5::$core_mails && [] === D5::$mails;
		}

		D5::reset();
		$nwp_to_nwp();
		D5::$before_lifecycle = $repay_and_trim;
		D5::$before_update    = $same_content_race( range( 1, $claim_nth ) );
		$unknown = $notify( $paid( D5::NEW ), 't-nw-11-unknown' );
		$out['unknown'] = $ok_200( $unknown ) && 1 === count( $unapplied_events() ) && 1 === count( $notice_claims( D5::ID ) )
			&& [] === D5::$core_mails && [] === D5::$mails;
		$check( 'T-NW-11 並行同內容寫入（Core 回 NO_OP）：舊嘗試帳本、不認得的已通知認領都由另一個行程寫入時，這一份回 200 但不寄信（恰好一封由寫入的一方寄）',
			! in_array( false, $out, true ), json_encode( $out ) );
	} );

	$cell( 'T-NW-12 不認得的已付款：訂單事件寫成但已通知認領寫不進去，回 500、不寄信、記 CRITICAL；之後的重送在控制器已是乾淨查無（404＋CRITICAL），不寄信', static function () use ( $check, $nwp_to_nwp, $repay_and_trim, $notify, $paid, $status_is, $unapplied_events, $store_notices, $notice_claims, $options_written, $claim_nth ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$before_lifecycle = $repay_and_trim;
		$writes               = 0;
		D5::$before_update    = static function ( string $kind ) use ( &$writes, $claim_nth ): mixed {
			return 'core' === $kind && ++$writes >= $claim_nth ? false : null;
		};
		$first    = $notify( $paid( D5::NEW ), 't-nw-12' );
		$first_ok = $status_is( $first, 500 ) && 1 === count( $unapplied_events() ) && [] === $notice_claims( D5::ID ) && [] === D5::$core_mails && [] === D5::$mails
			&& D5::logged( 'error', 'CRITICAL', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::NEW, 'notice' => 'claim_failed' ] );
		D5::$before_update = null;
		$again = $notify( $paid( D5::NEW ), 't-nw-12' );
		$check( 'T-NW-12 不認得的已付款：訂單事件寫成但已通知認領寫不進去，回 500、不寄信、記 CRITICAL；之後的重送在控制器已是乾淨查無（404＋CRITICAL），不寄信',
			$first_ok && 404 === $again->get_status() && D5::logged( 'error', 'Notify order not found', [ 'merchant_order_no' => D5::NEW ] )
			&& [] === D5::$core_mails && [] === D5::$mails && [] === $options_written(),
			sprintf( 'first=%d first_ok=%s again=%d', $first->get_status(), var_export( $first_ok, true ), $again->get_status() ) );
	} );

	$cell( 'T-NW-13 訂單事件寫入丟例外（Core 拒收、不認得的已付款）：不外逸、回 500、CRITICAL 寫「訂單事件寫入失敗」（event_written=false）、不寄信、不認領', static function () use ( $check, $nwp_to_nwp, $repay_and_trim, $notify, $paid, $status_is, $unapplied_events, $notice_claims ): void {
		$out = [];
		foreach ( [ 'rejected', 'unknown' ] as $name ) {
			D5::reset();
			$nwp_to_nwp();
			if ( 'rejected' === $name ) {
				D5::$lifecycle_force = [ 'rejected' ];
			} else {
				D5::$before_lifecycle = $repay_and_trim;
			}
			D5::$event_throw = true;
			$thrown   = null;
			$response = null;
			try {
				$response = $notify( $paid( D5::NEW ), 't-nw-13-' . $name );
			} catch ( \Throwable $error ) {
				$thrown = get_class( $error );
			}
			$out[ $name ] = null === $thrown && null !== $response && $status_is( $response, 500 ) && [] === $unapplied_events()
				&& D5::logged( 'error', '訂單事件寫入失敗', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::NEW, 'event_written' => false ] )
				&& ! D5::logged( 'error', '已記在訂單事件' ) && [] === D5::$core_mails && [] === D5::$mails && [] === $notice_claims( D5::ID );
		}
		$check( 'T-NW-13 訂單事件寫入丟例外（Core 拒收、不認得的已付款）：不外逸、回 500、CRITICAL 寫「訂單事件寫入失敗」（event_written=false）、不寄信、不認領',
			! in_array( false, $out, true ), json_encode( $out ) );
	} );

	$cell( 'T-NW-14 處理途中付款嘗試換了、判成不認得的未付款回呼（失敗）：回 200、不寫訂單事件、不寄信、不認領、不記 CRITICAL（沒有款項，不留「已付款」的假紀錄）', static function () use ( $check, $nwp_to_nwp, $repay_and_trim, $notify, $failed, $ok_200, $unapplied_events, $notice_claims ): void {
		D5::reset();
		$nwp_to_nwp();
		D5::$before_lifecycle = $repay_and_trim;
		$response = $notify( $failed( D5::NEW ), 't-nw-14' );
		$check( 'T-NW-14 處理途中付款嘗試換了、判成不認得的未付款回呼（失敗）：回 200、不寫訂單事件、不寄信、不認領、不記 CRITICAL（沒有款項，不留「已付款」的假紀錄）',
			$ok_200( $response ) && 1 === count( D5::$lifecycle ) && false === D5::$lifecycle[0]['guard'] && [] === $unapplied_events() && [] === D5::$events
			&& [] === D5::$core_mails && [] === D5::$mails && [] === $notice_claims( D5::ID ) && ! D5::logged( 'error', 'CRITICAL' )
			&& D5::logged( 'error', '不是這張訂單目前或先前的付款嘗試', [ 'order_id' => D5::ID, 'mapped' => 'failed' ] ),
			json_encode( [ 'status' => $response->get_status(), 'events' => count( D5::$events ) ] ) );
	} );

	$cell( 'T-NW-15 不外洩：帶卡號的已付款走 Core 拒收、舊嘗試、不認得三條路，log、訂單事件、店家信都不含卡號；驗章失敗回 400，log 不含 TradeInfo／TradeSha、也沒有任何 error 級 log', static function () use ( $check, $nwp_to_nwp, $repay_and_trim, $notify, $paid, $ok_200, $secret_free, $unapplied_events, $late_events, $store_notices ): void {
		$out  = [];
		$card = [ 'Card6No' => 'C6X5521', 'Card4No' => 'C4X9137' ];
		foreach ( [ 'rejected', 'retired', 'unknown' ] as $name ) {
			D5::reset();
			$nwp_to_nwp();
			$number = D5::NEW;
			if ( 'rejected' === $name ) {
				D5::$lifecycle_force = [ 'rejected' ];
			} elseif ( 'retired' === $name ) {
				$number = D5::OLD;
			} else {
				D5::$before_lifecycle = $repay_and_trim;
			}
			$response = $notify( $paid( $number, 'CREDIT', $card ), 't-nw-15-' . $name );
			// 舊嘗試落帳成功時的 error log 是「已記入遲到付款帳本」（沒有 CRITICAL 字樣）；另兩條是 CRITICAL。
			$recorded = 'retired' === $name
				? 1 === count( $late_events() ) && 1 === count( $store_notices() ) && D5::logged( 'error', '已記入遲到付款帳本' )
				: 1 === count( $unapplied_events() ) && D5::logged( 'error', 'CRITICAL' );
			$out[ $name ] = $ok_200( $response ) && $recorded && $secret_free();
		}

		D5::reset();
		$nwp_to_nwp();
		D5::$verify_fail = true;
		$secret   = 'sig-T-NW-15-SECRET';
		$rejected = $notify( $paid( D5::NEW, 'CREDIT', $card ), $secret );
		$errors   = array_filter( D5::$logs, static fn( array $log ): bool => 'error' === $log[0] );
		$out['verify_fail'] = 400 === $rejected->get_status() && [] === $errors && D5::logged( 'warning', 'Notify verification failed' )
			&& $secret_free( [ $secret ] ) && [] === D5::$lifecycle && [] === D5::$events;
		$check( 'T-NW-15 不外洩：帶卡號的已付款走 Core 拒收、舊嘗試、不認得三條路，log、訂單事件、店家信都不含卡號；驗章失敗回 400，log 不含 TradeInfo／TradeSha、也沒有任何 error 級 log',
			! in_array( false, $out, true ), json_encode( $out ) );
	} );

	// 舊嘗試的店家信也靠付款明細的「已通知」認領決定寄不寄（不看帳本這一次是新記還是先前已記），所以下面兩種「帳本已在、但這一份沒寄成」的情況，
	// 藍新重送時都會補寄恰好一封。
	$cell( 'T-NW-16 舊嘗試已付款、帳本寫入成功但讀回前同一列被別的寫入改過（YS CART 回報失敗）：這次回 500、不寄；藍新重送回 200、補寫訂單事件、恰好一封店家信；再送不再寄，別的寫入留著', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $status_is, $ledger, $late_events, $store_notices, $notice_claims ): void {
		D5::reset();
		$nwp_to_nwp();
		$fired = false;
		D5::$before_update = static function ( string $kind, int $id ) use ( &$fired ): mixed {
			if ( 'core' !== $kind || $fired ) {
				return null;
			}
			$fired = true;
			// 這一份的 UPDATE 照常寫入（回 1）；在 YS CART 讀回之前，另一個寫入在同一列加了別的鍵。
			D5::$before_core_select = static function () use ( $id ): void {
				$detail = D5::detail( $id );
				$detail['fixture_other_writer'] = 1;
				D5::put_detail( $id, $detail );
			};
			return null;
		};
		$out   = [];
		$first = $notify( $paid( D5::OLD ), 't-nw-16' );
		D5::$before_update = null;
		$out['first'] = $status_is( $first, 500 ) && 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && [] === $late_events()
			&& [] === $notice_claims( D5::ID ) && [] === D5::$core_mails && [] === D5::$mails
			&& D5::logged( 'error', '遲到付款帳本寫入失敗', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::OLD ] );
		$again = $notify( $paid( D5::OLD ), 't-nw-16' );
		$out['again'] = $ok_200( $again ) && 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() )
			&& [ $late_events()[0]['key'] ?? null ] === array_keys( $notice_claims( D5::ID ) )
			&& 1 === count( $store_notices() ) && 1 === count( D5::$core_mails ) && [] === D5::$mails;
		$third = $notify( $paid( D5::OLD ), 't-nw-16' );
		$out['third'] = $ok_200( $third ) && 1 === count( $late_events() ) && 1 === count( D5::$core_mails ) && [] === D5::$mails
			&& 1 === ( D5::detail( D5::ID )['fixture_other_writer'] ?? null ) && 'pending' === D5::$orders[ D5::ID ]['status'];
		$check( 'T-NW-16 舊嘗試已付款、帳本寫入成功但讀回前同一列被別的寫入改過（YS CART 回報失敗）：這次回 500、不寄；藍新重送回 200、補寫訂單事件、恰好一封店家信；再送不再寄，別的寫入留著',
			! in_array( false, $out, true ), json_encode( $out ) );
	} );

	$cell( 'T-NW-17 舊嘗試已付款、帳本寫成但「已通知」認領寫不進去：回 500、不寄、記 CRITICAL（notice=claim_failed）；藍新重送時帳本已在，認領寫成才寄恰好一封；再送不再寄', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $status_is, $ledger, $late_events, $store_notices, $notice_claims, $claim_nth ): void {
		D5::reset();
		$nwp_to_nwp();
		$writes = 0;
		// 遲到付款帳本與給 YS CART 的紀錄照常寫入，之後的寫入（已通知認領）都是資料庫錯誤。
		D5::$before_update = static function ( string $kind ) use ( &$writes, $claim_nth ): mixed {
			return 'core' === $kind && ++$writes >= $claim_nth + 1 ? false : null;
		};
		$out   = [];
		$first = $notify( $paid( D5::OLD ), 't-nw-17' );
		D5::$before_update = null;
		$out['first'] = $status_is( $first, 500 ) && 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() )
			&& [] === $notice_claims( D5::ID ) && [] === D5::$core_mails && [] === D5::$mails
			&& D5::logged( 'error', 'CRITICAL', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::OLD, 'reason' => 'retired_attempt', 'notice' => 'claim_failed' ] );
		$again = $notify( $paid( D5::OLD ), 't-nw-17' );
		$out['again'] = $ok_200( $again ) && 1 === count( $late_events() ) && [ $late_events()[0]['key'] ?? null ] === array_keys( $notice_claims( D5::ID ) )
			&& 1 === count( $store_notices() ) && 1 === count( D5::$core_mails ) && [] === D5::$mails;
		$third = $notify( $paid( D5::OLD ), 't-nw-17' );
		$out['third'] = $ok_200( $third ) && 1 === count( D5::$core_mails ) && 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() );
		$check( 'T-NW-17 舊嘗試已付款、帳本寫成但「已通知」認領寫不進去：回 500、不寄、記 CRITICAL（notice=claim_failed）；藍新重送時帳本已在，認領寫成才寄恰好一封；再送不再寄',
			! in_array( false, $out, true ), json_encode( $out ) );
	} );

	$cell( 'T-NW-18 店家信退回 wp_mail：YS CART 沒有店家通知信 API 時寄到 YS CART 設定的店家信箱（空白退回 WordPress 管理員信箱，都空不寄只記 warning）、主旨單行、內文有事實沒有卡號、重送不再寄；有 API 但讀不到單也退回 wp_mail；寄信途中丟例外不外逸；沒有訂單 ID 時不查單', static function () use ( $check, $root, $core, $nwp_to_nwp ): void {
		$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', __FILE__, '--root=' . $root, '--core=' . $core, '--cell=no-email-api' ];
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$child     = (string) stream_get_contents( $pipes[1] );
		$child_err = (string) stream_get_contents( $pipes[2] );
		proc_close( $process );
		$out    = [ 'no_api' => str_contains( $child, 'NO-EMAIL-API-OK' ) && '' === $child_err ];
		$notice = \YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayStoreNotice::class;
		$facts  = [ 'merchant_order_no' => D5::OLD, 'trade_no' => 'NWP777', 'amount' => 100.0, 'payment_type' => 'VACC', 'pay_time' => '2026-12-02 12:00:00' ];

		// 有 API，但寄信時讀不到單（查單失敗）：退回 wp_mail。
		D5::reset();
		$nwp_to_nwp();
		D5::$find_fail = [ D5::ID ];
		$sent = $notice::send( D5::ID, $notice::REASON_RETIRED, $facts );
		$body = (string) ( D5::$mails[0]['message'] ?? '' );
		$out['no_order'] = true === $sent && [] === D5::$core_mails && 1 === count( D5::$mails ) && 'owner@shop.test' === ( D5::$mails[0]['to'] ?? null )
			&& str_contains( $body, '訂單 ID：' . D5::ID ) && str_contains( $body, 'NWP777' );

		// 寄信途中丟例外：不外逸、回 false、warning 帶例外類別。
		D5::reset();
		$nwp_to_nwp();
		D5::$find_throw = [ D5::ID ];
		$sent = $notice::send( D5::ID, $notice::REASON_RETIRED, $facts );
		$out['throw'] = false === $sent && [] === D5::$mails && [] === D5::$core_mails
			&& D5::logged( 'warning', '店家通知信沒有寄出', [ 'order_id' => D5::ID, 'error_class' => 'RuntimeException' ] );

		// 沒有訂單 ID：不查單、直接寄 wp_mail。
		D5::reset();
		$sent = $notice::send( 0, $notice::REASON_UNKNOWN, $facts );
		$out['order_zero'] = true === $sent && [] === D5::$find_calls && 1 === count( D5::$mails ) && str_contains( (string) ( D5::$mails[0]['message'] ?? '' ), '訂單 ID：—' );

		$check( 'T-NW-18 店家信退回 wp_mail：YS CART 沒有店家通知信 API 時寄到 YS CART 設定的店家信箱（空白退回 WordPress 管理員信箱，都空不寄只記 warning）、主旨單行、內文有事實沒有卡號、重送不再寄；有 API 但讀不到單也退回 wp_mail；寄信途中丟例外不外逸；沒有訂單 ID 時不查單',
			! in_array( false, $out, true ), json_encode( $out ) . ' child=' . trim( $child ) );
	} );

	// 舊嘗試記進帳本之後，訂單事件寫不進去（回 false 或丟例外）：帳本已在，這一份照樣算已處理（回 200、寄恰好一封店家信），
	// 事件沒寫成只記 CRITICAL。同一份再送時帳本已在、不重複記，訂單事件這時補寫，店家信不再寄。
	$cell( 'T-NW-19 舊嘗試記帳後訂單事件寫不進去（回 false、丟例外）：不外逸、回 200、帳本一筆、恰好一封店家信、記 CRITICAL（event_written=false）；同一份再送帳本不重複、補寫事件（log 不再是 CRITICAL）、不再寄', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200, $ledger, $late_events, $store_notices ): void {
		$out = [];
		foreach ( [ 'false', 'throw' ] as $name ) {
			D5::reset();
			$nwp_to_nwp();
			if ( 'false' === $name ) {
				D5::$event_fail = true;
			} else {
				D5::$event_throw = true;
			}
			$thrown = null;
			$first  = null;
			try {
				$first = $notify( $paid( D5::OLD ), 't-nw-19-' . $name );
			} catch ( \Throwable $error ) {
				$thrown = get_class( $error );
			}
			D5::$event_fail  = false;
			D5::$event_throw = false;
			$out[ $name . '_first' ] = null === $thrown && null !== $first && $ok_200( $first )
				&& 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && [] === $late_events()
				&& 1 === count( $store_notices() ) && 1 === count( D5::$core_mails ) && [] === D5::$mails
				&& D5::logged( 'error', 'CRITICAL: 藍新先前付款嘗試收到付款，已記入遲到付款帳本，但訂單事件寫入失敗', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::OLD, 'event_written' => false ] );
			$mark  = count( D5::$logs );
			$again = $notify( $paid( D5::OLD ), 't-nw-19-' . $name );
			// 重送補寫事件成功：這一次只記一般 error log（event_written=true），不再記 CRITICAL。
			$again_logs = array_slice( D5::$logs, $mark );
			$again_ok   = array_filter( $again_logs, static fn( array $log ): bool => 'error' === $log[0]
				&& str_contains( (string) ( $log[2] ?? '' ), '藍新先前付款嘗試收到付款，未自動入帳，已記入遲到付款帳本' )
				&& true === ( $log[3]['event_written'] ?? null ) );
			$again_critical = array_filter( $again_logs, static fn( array $log ): bool => str_contains( (string) ( $log[2] ?? '' ), 'CRITICAL' ) );
			$out[ $name . '_again' ] = $ok_200( $again ) && 1 === count( $ledger( D5::ID )[ D5::OLD ] ?? [] ) && 1 === count( $late_events() )
				&& 1 === count( $store_notices() ) && 1 === count( D5::$core_mails ) && [] === D5::$mails
				&& 'pending' === D5::$orders[ D5::ID ]['status']
				&& 1 === count( $again_ok ) && [] === $again_critical;
		}
		$check( 'T-NW-19 舊嘗試記帳後訂單事件寫不進去（回 false、丟例外）：不外逸、回 200、帳本一筆、恰好一封店家信、記 CRITICAL（event_written=false）；同一份再送帳本不重複、補寫事件（log 不再是 CRITICAL）、不再寄',
			! in_array( false, $out, true ), json_encode( $out ) );
	} );

	// 用 YS CART 範本寄店家信時，範本把外掛給的值原樣放進信件 HTML，所以外掛交出去之前要先跳脫。值都來自已驗章的藍新回呼，這裡故意帶 HTML。
	$cell( 'T-NW-20 店家信走 YS CART 範本：商店訂單編號、交易編號、付款方式、付款時間帶 HTML 時，交給範本的值都已跳脫；處理說明包在段落裡、付款方式名稱是藍新金流', static function () use ( $check, $nwp_to_nwp ): void {
		D5::reset();
		$nwp_to_nwp();
		$notice = \YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayStoreNotice::class;
		$facts  = [ 'merchant_order_no' => '<b>YS57</b>', 'trade_no' => '<i>NWP1</i>', 'amount' => 100, 'payment_type' => '<s>VACC</s>', 'pay_time' => '"2026-12-02"&' ];
		$sent        = $notice::send( D5::ID, $notice::REASON_RETIRED, $facts );
		$extra       = D5::$core_mails[0]['extra'] ?? [];
		$observation = (string) ( $extra['last_observation'] ?? '' );
		$handling    = (string) ( $extra['unresolved_handling'] ?? '' );
		$values      = implode( "\n", array_map( 'strval', $extra ) );
		$ok = true === $sent && 1 === count( D5::$core_mails ) && [] === D5::$mails
			&& 'admin_payment_settlement_unresolved' === ( D5::$core_mails[0]['key'] ?? null )
			&& '&lt;b&gt;YS57&lt;/b&gt;' === ( $extra['merchant_trade_no'] ?? null )
			&& str_contains( $observation, '&lt;i&gt;NWP1&lt;/i&gt;' ) && str_contains( $observation, '&lt;s&gt;VACC&lt;/s&gt;' )
			&& str_contains( $observation, '&quot;2026-12-02&quot;&amp;' )
			&& str_starts_with( $handling, '<p>' ) && str_ends_with( $handling, '</p>' ) && '藍新金流' === ( $extra['payment_method_label'] ?? null )
			&& 1 !== preg_match( '/<(b|i|s)>/', $values );
		$check( 'T-NW-20 店家信走 YS CART 範本：商店訂單編號、交易編號、付款方式、付款時間帶 HTML 時，交給範本的值都已跳脫；處理說明包在段落裡、付款方式名稱是藍新金流',
			$ok, json_encode( $extra, JSON_UNESCAPED_UNICODE ) );
	} );

	// 舊嘗試記帳後訂單事件寫不進去時，那筆 CRITICAL log 帶例外類別（比照店家通知信寄不出的 log），方便判斷原因；
	// 只帶類別、不帶例外訊息。回 false 時沒有例外，類別是空字串。
	$cell( 'T-NW-21 舊嘗試記帳後訂單事件寫不進去：CRITICAL log 帶例外類別（丟例外時是例外類別、回 false 時是空字串），不帶例外訊息', static function () use ( $check, $nwp_to_nwp, $notify, $paid, $ok_200 ): void {
		$out = [];
		foreach ( [ 'false' => '', 'throw' => 'RuntimeException' ] as $name => $class ) {
			D5::reset();
			$nwp_to_nwp();
			if ( 'false' === $name ) {
				D5::$event_fail = true;
			} else {
				D5::$event_throw = true;
			}
			$response        = $notify( $paid( D5::OLD ), 't-nw-21-' . $name );
			D5::$event_fail  = false;
			D5::$event_throw = false;
			$logs            = (string) json_encode( D5::$logs, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
			$out[ $name ]    = $ok_200( $response ) && '' !== $logs
				&& D5::logged( 'error', 'CRITICAL: 藍新先前付款嘗試收到付款，已記入遲到付款帳本，但訂單事件寫入失敗', [ 'order_id' => D5::ID, 'merchant_order_no' => D5::OLD, 'event_written' => false, 'error_class' => $class ] )
				&& ! str_contains( $logs, 'fixture order event exception' );
		}
		$check( 'T-NW-21 舊嘗試記帳後訂單事件寫不進去：CRITICAL log 帶例外類別（丟例外時是例外類別、回 false 時是空字串），不帶例外訊息',
			! in_array( false, $out, true ), json_encode( $out ) );
	} );

	echo "REGRESSION v1014_d5_payment_attempt_binding_contract PASS={$pass} FAIL={$fail} XFAIL={$xfail}" . PHP_EOL;
	exit( 0 === $fail ? 0 : 1 );
}
