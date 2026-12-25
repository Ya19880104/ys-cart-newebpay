<?php
/**
 * Exercise the real settings save action and pinned core lifecycle, settings, and allowlist code offline.
 *
 * 1.1.0：由另一條線 ec1f04e 的 v1016_checkout_allowlist_save_behavior.php 原樣取來改名（S8 cf41417、S9 ec1f04e），
 * 內容只改這段說明與下面的版本常數。
 *
 * Run: php -n tests/regression/v1100_checkout_allowlist_save_behavior.php --core-root <core archive>
 *      （或設環境變數 YS_CART_CORE_ROOT）
 */

declare( strict_types=1 );

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		public static array $rows = [];
		public static array $writes = [];
		private static array $cache = [];

		public static function get_instance(): self {
			return new self();
		}

		public function get_setting( string $key, mixed $default = '' ): mixed {
			if ( ! array_key_exists( $key, self::$cache ) ) {
				self::$cache[ $key ] = self::$rows[ $key ] ?? null;
			}
			return self::$cache[ $key ] ?? $default;
		}

		public function forget_setting( string $key ): void {
			unset( self::$cache[ $key ] );
		}

		public function update_setting( string $key, string $value ): bool {
			self::$rows[ $key ] = $value;
			self::$writes[] = $key;
			$this->forget_setting( $key );
			return true;
		}

		/** 新版核心的讀改寫流程會呼叫；與真核心同簽名，只清請求快取。 */
		public function forget_setting_for_table( string $table, string $key ): void {
			$this->forget_setting( $key );
		}

		/** 新版核心的條件寫入；照真核心的回傳字串，值逐位元等於預期才寫，否則回 'lost'。 */
		public function compare_and_set_setting( string $key, string $expected, string $value ): string {
			if ( ! array_key_exists( $key, self::$rows ) || $expected !== self::$rows[ $key ] || $expected === $value ) {
				$this->forget_setting( $key );
				return 'lost';
			}
			self::$rows[ $key ] = $value;
			self::$writes[] = $key;
			$this->forget_setting( $key );
			return 'written';
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static array $warnings = [];

		public static function warning( string $category, string $message, array $context = [] ): void {
			self::$warnings[] = $context;
		}
	}
}

namespace {
	use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState;
	use YangSheep\Ecommerce\Services\Checkout\YSCheckoutAllowlistMerge;
	use YangSheep\Ecommerce\Utils\YSLogger;
	use YangSheep\Ecommerce\YSEcommerce;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings;

	final class NewebpayAllowlistTestDb {
		public string $prefix = 'wp_';
		/** 真 wpdb 有這個公開屬性；新版核心會寫入它，替身不宣告會出動態屬性的 Deprecated。 */
		public string $last_error = '';
		/** 讀結帳清單時資料庫出錯。 */
		public bool $list_read_error = false;

		public function prepare( string $sql, string $key ): string {
			return $key;
		}

		public function get_var( string $key ): ?string {
			return YSEcommerce::$rows[ $key ] ?? null;
		}

		/** 照真 wpdb::get_row() 的回傳形狀：有列回物件（欄位別名 setting_value），沒列回 null。 */
		public function get_row( string $key ): ?object {
			if ( $this->list_read_error && LIST_KEY === $key ) {
				$this->last_error = 'fixture read error';
				return null;
			}
			if ( ! array_key_exists( $key, YSEcommerce::$rows ) ) {
				return null;
			}
			return (object) [ 'setting_value' => YSEcommerce::$rows[ $key ] ];
		}

		/** 照真 wpdb::insert()：新增一列回 1；與 update_setting() 一樣記一筆寫入。 */
		public function insert( string $table, array $data, array $format = [] ): int|false {
			$key = (string) ( $data['setting_key'] ?? '' );
			if ( '' === $key || array_key_exists( $key, YSEcommerce::$rows ) ) {
				return false;
			}
			YSEcommerce::$rows[ $key ] = (string) $data['setting_value'];
			YSEcommerce::$writes[]     = $key;
			return 1;
		}
	}

	// The action calls exit immediately after redirect. Throw at that boundary to inspect state.
	final class NewebpayAllowlistTestRedirect extends \RuntimeException {}
	final class NewebpayAllowlistTestRejected extends \RuntimeException {
		public array $args = [];
	}

	function current_user_can( string $capability ): bool { return 'manage_options' === $capability; }
	function check_admin_referer( string $action ): void {
		if ( 'ys_ec_newebpay_save_settings' !== $action ) {
			throw new \UnexpectedValueException( 'Unexpected settings nonce action' );
		}
	}
	function wp_unslash( string $value ): string { return stripslashes( $value ); }
	function sanitize_key( string $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	function sanitize_text_field( string $value ): string { return trim( $value ); }
	function absint( string $value ): int { return abs( (int) $value ); }
	function wp_get_referer(): string { return 'https://example.test/wp-admin/' . ( $GLOBALS['allowlist_referer_query'] ?? '' ); }
	/** 照 WordPress：網址上已有的參數留著，false 是拿掉這個參數。 */
	function add_query_arg( array $args, string $url ): string {
		[ $base, $query ] = explode( '?', $url, 2 ) + [ 1 => '' ];
		parse_str( $query, $present );
		return $base . '?' . http_build_query( array_filter( array_replace( $present, $args ), static fn( mixed $value ): bool => false !== $value ) );
	}
	function wp_safe_redirect( string $url ): void { throw new NewebpayAllowlistTestRedirect( $url ); }
	function esc_html__( string $message, string $domain ): string { return $message; }
	function admin_url( string $path ): string { return 'https://example.test/wp-admin/' . $path; }
	function esc_url( string $url ): string { return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ); }
	function wp_die( string $message, mixed $title = '', array $args = [] ): never {
		$rejection = new NewebpayAllowlistTestRejected( $message, (int) ( $args['response'] ?? $title ) );
		$rejection->args = $args;
		throw $rejection;
	}
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	/** 新版核心的供應商登錄表會呼叫 apply_filters()；替身不掛任何過濾器，原值回傳。 */
	function apply_filters( string $hook_name, mixed $value, mixed ...$args ): mixed { return $value; }

	if ( ! function_exists( 'mb_substr' ) ) {
		// The installment fixture only supplies ASCII digits and commas.
		function mb_substr( string $value, int $offset, int $length ): string {
			return substr( $value, $offset, $length );
		}
	}

	const LIST_KEY = 'gateway_enabled_list';
	const METHODS_KEY = 'ys_methods_payment_state';
	const PROVIDER_KEY = 'ys_provider_ys_newebpay_enabled';
	const CAPABILITY_KEY = 'ys_capability_ys_newebpay_payment_enabled';
	const SNAPSHOT_FIELD = 'ys_ec_newebpay_payment_snapshot';
	const SHIPPING_METHODS_KEY = 'ys_methods_shipping_state';
	const SHIPPING_CAPABILITY_KEY = 'ys_capability_ys_newebpay_shipping_enabled';
	const SHIPPING_SNAPSHOT_FIELD = 'ys_ec_newebpay_shipping_snapshot';
	const SHIPPING_LIST_KEY = 'ys_ec_shipping_enabled_list';
	const CREDIT_ID = 'ys_ec_newebpay_credit';
	const INSTALLMENT_ID = 'ys_ec_newebpay_installment';
	const ATM_ID = 'ys_ec_newebpay_atm';
	const CREDIT_SETTING = 'ys_ec_newebpay_credit_enabled';
	const INSTALLMENT_SETTING = 'ys_ec_newebpay_installment_enabled';
	const ATM_SETTING = 'ys_ec_newebpay_atm_enabled';
	const EXISTING_LIST = '["ys_ec_atm","ys_ec_cod"]';
	const CREDIT_LIST = '["ys_ec_atm","ys_ec_newebpay_credit","ys_ec_cod"]';
	const CREDIT_ROW = [ 'enabled' => false, 'order' => 17, 'provider_id' => 'ys_newebpay', 'note' => 'credit metadata' ];
	const INSTALLMENT_ROW = [ 'enabled' => true, 'order' => 3, 'provider_id' => 'ys_newebpay', 'note' => [ 'installment metadata' ] ];
	const ATM_ROW = [ 'enabled' => false, 'order' => 20, 'provider_id' => 'ys_newebpay', 'note' => 'ATM metadata' ];
	const OTHER_ROW = [ 'enabled' => true, 'order' => 5, 'provider_id' => 'other_provider', 'note' => 'unrelated' ];
	const SEEDED_STATE = [
		INSTALLMENT_ID => INSTALLMENT_ROW,
		'other_gateway' => OTHER_ROW,
		CREDIT_ID => CREDIT_ROW,
		ATM_ID => ATM_ROW,
	];
	const AMOUNT_AND_EXPIRY_ROWS = [
		'ys_ec_newebpay_trade_limit' => '23456',
		'ys_ec_newebpay_atm_expire_days' => '7',
		'ys_ec_newebpay_cvs_expire_days' => '11',
		'ys_ec_newebpay_barcode_expire_days' => '13',
	];
	const SHIP_711 = 'ys_ec_newebpay_ship_711_c2c';
	const SHIP_FAMILY = 'ys_ec_newebpay_ship_family_c2c';
	const SHIP_HILIFE = 'ys_ec_newebpay_ship_hilife_c2c';
	const SHIP_OK = 'ys_ec_newebpay_ship_ok_c2c';
	const SHIP_711_B2C = 'ys_ec_newebpay_ship_711_b2c';

	$credit_on = array_replace( CREDIT_ROW, [ 'enabled' => true ] );
	$shipping_ids = [ SHIP_711, SHIP_FAMILY, SHIP_HILIFE, SHIP_OK, SHIP_711_B2C ];
	$shipping_all_on = [ 'unrelated_shipping' => OTHER_ROW ];
	$shipping_legacy_rows = [];
	foreach ( $shipping_ids as $order => $method_id ) {
		$shipping_all_on[ $method_id ] = [ 'enabled' => true, 'order' => $order + 6, 'provider_id' => 'ys_newebpay' ];
		$shipping_legacy_rows[ 'shipping_' . $method_id . '_enabled' ] = '1';
	}
	$shipping_protected_rows = $shipping_legacy_rows + [
		METHODS_KEY => '{"ys_ec_newebpay_credit":{"enabled":true}}',
		SHIPPING_LIST_KEY => '["unrelated_shipping"]',
	];
	$shipping_initial = array_replace( $shipping_all_on, [
		SHIP_FAMILY => array_replace( $shipping_all_on[ SHIP_FAMILY ], [ 'enabled' => false ] ),
		SHIP_HILIFE => array_replace( $shipping_all_on[ SHIP_HILIFE ], [ 'enabled' => false ] ),
	] );
	$shipping_concurrent = array_replace( $shipping_initial, [
		'unrelated_shipping' => array_replace( OTHER_ROW, [ 'order' => 30, 'note' => 'concurrent update' ] ),
		SHIP_HILIFE => $shipping_all_on[ SHIP_HILIFE ],
	] );

	$cases = [
		'a-append' => [ 'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ] ], EXISTING_LIST, '["ys_ec_atm","ys_ec_cod","ys_ec_newebpay_credit"]', 1, 0 ],
		'b-duplicate' => [ 'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ] ], CREDIT_LIST, CREDIT_LIST, 0, 0 ],
		// 1.1.3：在藍新設定頁關掉的也移出結帳清單，「金流設置」那一列和結帳頁才一致，那一列也能直接再打開。
		'c-unchecked' => [ 'payment', [ CREDIT_SETTING => [ CREDIT_ID, false ] ], CREDIT_LIST, EXISTING_LIST, 1, 0 ],
		'c2-unchecked-unrestricted' => [ 'payment', [ CREDIT_SETTING => [ CREDIT_ID, false ] ], null, null, 0, 0 ],
		'c3-unchecked-malformed' => [ 'payment', [ CREDIT_SETTING => [ CREDIT_ID, false ] ], '{"broken":1}', '{"broken":1}', 0, 0 ],
		'c4-one-off-one-on' => [
			'payment', [ CREDIT_SETTING => [ CREDIT_ID, false ], ATM_SETTING => [ ATM_ID, true ] ],
			CREDIT_LIST, '["ys_ec_atm","ys_ec_cod","ys_ec_newebpay_atm"]', 2, 0,
		],
		'c5-unchecked-installment' => [ 'installment', [ INSTALLMENT_SETTING => [ INSTALLMENT_ID, false ] ], '["ys_ec_newebpay_installment","ys_ec_cod"]', '["ys_ec_cod"]', 1, 0 ],
		'd-unrestricted' => [ 'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ] ], null, null, 0, 0 ],
		'e-old-core' => [ 'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ] ], EXISTING_LIST, EXISTING_LIST, 0, 0 ],
		'f-installment' => [ 'installment', [ INSTALLMENT_SETTING => [ INSTALLMENT_ID, true ] ], EXISTING_LIST, '["ys_ec_atm","ys_ec_cod","ys_ec_newebpay_installment"]', 1, 0 ],
		// 1.1.4：打開的方式沒有加進結帳清單時，存檔後的網址帶 ys_newebpay_list_failed=1，設定頁出一行提示；方式照樣存成打開。
		'g-malformed' => [ 'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ] ], '{"broken":1}', '{"broken":1}', 0, 1, [ 'list_failed' => true ] ],
		'g2-read-error' => [ 'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ] ], EXISTING_LIST, EXISTING_LIST, 0, 1, [ 'list_failed' => true, 'list_read_error' => true ] ],
		'g3-read-error-installment' => [ 'installment', [ INSTALLMENT_SETTING => [ INSTALLMENT_ID, true ] ], EXISTING_LIST, EXISTING_LIST, 0, 1, [ 'list_failed' => true, 'list_read_error' => true ] ],
		// 上一次的提示還在網址上，這一次加進去了：網址不留那個參數。
		'g4-next-save-succeeds' => [
			'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ] ],
			EXISTING_LIST, '["ys_ec_atm","ys_ec_cod","ys_ec_newebpay_credit"]', 1, 0,
			[ 'referer_query' => '?tab=payment&saved=1&ys_newebpay_list_failed=1' ],
		],
		// 只有關掉：結帳頁本來就看不到，不出提示。
		'g5-closing-while-read-error' => [ 'payment', [ CREDIT_SETTING => [ CREDIT_ID, false ] ], CREDIT_LIST, EXISTING_LIST, 1, 0, [ 'list_read_error' => true ] ],
		'h-multiple-selected' => [
			'payment',
			[
				CREDIT_SETTING => [ CREDIT_ID, true ],
				'ys_ec_newebpay_atm_enabled' => [ 'ys_ec_newebpay_atm', true ],
				'ys_ec_newebpay_cvs_enabled' => [ 'ys_ec_newebpay_cvs', true ],
			],
			EXISTING_LIST,
			'["ys_ec_atm","ys_ec_cod","ys_ec_newebpay_credit","ys_ec_newebpay_atm","ys_ec_newebpay_cvs"]',
			3,
			0,
		],
		'i-installment-unchecked' => [ 'installment', [ INSTALLMENT_SETTING => [ INSTALLMENT_ID, false ] ], EXISTING_LIST, EXISTING_LIST, 0, 0 ],
		'j-payment-preserves-other-fields' => [
			'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ] ],
			EXISTING_LIST, '["ys_ec_atm","ys_ec_cod","ys_ec_newebpay_credit"]', 1, 0,
			[
				'rows' => [ INSTALLMENT_SETTING => '1' ] + AMOUNT_AND_EXPIRY_ROWS,
				'initial_state' => SEEDED_STATE,
				'expected_state' => array_replace( SEEDED_STATE, [ CREDIT_ID => $credit_on ] ),
				'render' => [ 'inst_enabled', '0', '1' ],
			],
		],
		'k-installment-preserves-other-state' => [
			'installment', [ INSTALLMENT_SETTING => [ INSTALLMENT_ID, true ] ],
			EXISTING_LIST, '["ys_ec_atm","ys_ec_cod","ys_ec_newebpay_installment"]', 1, 0,
			[
				'rows' => [ CREDIT_SETTING => '1', 'ys_ec_newebpay_inst_flag' => '6,12' ],
				'initial_state' => array_replace( SEEDED_STATE, [
					CREDIT_ID => $credit_on,
					INSTALLMENT_ID => array_replace( INSTALLMENT_ROW, [ 'enabled' => false ] ),
				] ),
				'expected_state' => array_replace( SEEDED_STATE, [ CREDIT_ID => $credit_on ] ),
				'render' => [ 'credit_enabled', '1', '0' ],
			],
		],
		'l-raw-on-legacy-off-provider-off' => [
			'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ] ],
			EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'rows' => [ PROVIDER_KEY => '0' ],
				'initial_state' => [ CREDIT_ID => array_replace( CREDIT_ROW, [ 'enabled' => 'yes' ] ) ],
				'expected_state' => [ CREDIT_ID => array_replace( CREDIT_ROW, [ 'enabled' => 'yes' ] ) ],
				'expected_enabled' => [ CREDIT_ID => 'yes' ],
				'render' => [ 'credit_enabled', '1', '0' ],
				'expected_effective_credit' => false,
			],
		],
		'm-raw-off-legacy-on' => [
			'payment', [ CREDIT_SETTING => [ CREDIT_ID, false ] ],
			CREDIT_LIST, CREDIT_LIST, 0, 0,
			[
				'initial_state' => [ CREDIT_ID => CREDIT_ROW ],
				'expected_state' => [ CREDIT_ID => CREDIT_ROW ],
				'render' => [ '', '0', '0' ],
			],
		],
		'n-stale-form-preserves-concurrent-disable' => [
			'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ], ATM_SETTING => [ ATM_ID, true ] ],
			EXISTING_LIST, '["ys_ec_atm","ys_ec_cod","ys_ec_newebpay_atm"]', 1, 0,
			[
				'initial_state' => array_replace( SEEDED_STATE, [ CREDIT_ID => $credit_on ] ),
				'concurrent_state' => SEEDED_STATE,
				'expected_state' => array_replace( SEEDED_STATE, [ ATM_ID => array_replace( ATM_ROW, [ 'enabled' => true ] ) ] ),
				'expected_enabled' => [ CREDIT_ID => false, ATM_ID => true ],
				'render' => [ 'credit_enabled,inst_enabled', '1', '1' ],
			],
		],
		'o-legacy-core-payment-preserves-installment' => [
			'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ] ],
			EXISTING_LIST, EXISTING_LIST, 0, 0,
			[ 'legacy_core' => true, 'rows' => [ INSTALLMENT_SETTING => '1' ] ],
		],
		'p-missing-snapshot' => [
			'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ] ],
			EXISTING_LIST, EXISTING_LIST, 0, 0,
			[ 'snapshot' => null, 'rejected' => true, 'initial_state' => SEEDED_STATE, 'expected_state' => SEEDED_STATE ],
		],
		'q-snapshot-is-array' => [
			'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ] ],
			EXISTING_LIST, EXISTING_LIST, 0, 0,
			[ 'snapshot' => [ 'credit_enabled' ], 'rejected' => true, 'initial_state' => SEEDED_STATE, 'expected_state' => SEEDED_STATE ],
		],
		'r-api-keeps-unconfigured-methods' => [
			'api', [], EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'rows' => [ PROVIDER_KEY => '1', 'ys_ec_newebpay_merchant_id' => 'offline-merchant' ],
				'post' => [ 'ys_ec_newebpay_enabled' => '1', 'ys_ec_newebpay_test_mode' => '1' ],
				'initial_state' => [ CREDIT_ID => CREDIT_ROW ],
				'expected_state' => [ CREDIT_ID => CREDIT_ROW ],
			],
		],
		's-missing-lifecycle-row-stays-off' => [
			'payment', [ CREDIT_SETTING => [ CREDIT_ID, false ] ], CREDIT_LIST, CREDIT_LIST, 0, 0,
			[
				'initial_state' => [],
				'expected_state' => [],
				'expected_enabled' => [ CREDIT_ID => null ],
				'render' => [ '', '0', '0' ],
				'expected_effective_credit' => false,
			],
		],
		't-installment-writes-submitted-terms' => [
			'installment', [], EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'seed' => [ 'ys_ec_newebpay_inst_flag' => '3,6' ],
				'post' => [ 'ys_ec_newebpay_inst_flag' => ' 6,12,18 ' ],
				'written_values' => [ 'ys_ec_newebpay_inst_flag' => '6,12,18' ],
			],
		],
		'u-api-writes-submitted-merchant-id' => [
			'api', [], EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'seed' => [ 'ys_ec_newebpay_merchant_id' => 'offline-merchant' ],
				'post' => [ 'ys_ec_newebpay_enabled' => '1', 'ys_ec_newebpay_test_mode' => '1', 'ys_ec_newebpay_merchant_id' => ' W2fixture001 ' ],
				'written_values' => [ 'ys_ec_newebpay_merchant_id' => 'W2fixture001' ],
			],
		],
		'v-payment-keeps-an-unchanged-checked-method' => [
			'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ], ATM_SETTING => [ ATM_ID, true ] ],
			EXISTING_LIST, '["ys_ec_atm","ys_ec_cod","ys_ec_newebpay_atm"]', 1, 0,
			[
				'initial_state' => array_replace( SEEDED_STATE, [ CREDIT_ID => $credit_on ] ),
				'expected_state' => array_replace( SEEDED_STATE, [
					CREDIT_ID => $credit_on,
					ATM_ID => array_replace( ATM_ROW, [ 'enabled' => true ] ),
				] ),
				'render' => [ 'credit_enabled,inst_enabled', '1', '1' ],
			],
		],
		// 1.1.5：繳費期限（天）與刷卡交易秒數。範圍照藍新手冊 NDNF-1.1.9：天數 1～180（第 30 頁）、秒數 60～900 或留空（第 29 頁）。
		'v1-time-limits-in-range' => [
			'payment', [], EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'seed' => [ 'ys_ec_newebpay_credit_trade_seconds' => '600', 'ys_ec_newebpay_atm_expire_days' => '7' ],
				'rows' => [ 'ys_ec_newebpay_trade_limit' => '23456' ],
				'post' => [ 'ys_ec_newebpay_atm_expire_days' => '1', 'ys_ec_newebpay_cvs_expire_days' => ' 180 ', 'ys_ec_newebpay_barcode_expire_days' => '030', 'ys_ec_newebpay_credit_trade_seconds' => '60' ],
				'written_values' => [ 'ys_ec_newebpay_credit_trade_seconds' => '60', 'ys_ec_newebpay_atm_expire_days' => '1', 'ys_ec_newebpay_cvs_expire_days' => '180', 'ys_ec_newebpay_barcode_expire_days' => '30' ],
			],
		],
		'v2-time-limits-out-of-range-are-not-stored' => [
			'payment', [], EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'rows' => [ 'ys_ec_newebpay_credit_trade_seconds' => '600' ] + AMOUNT_AND_EXPIRY_ROWS,
				'post' => [ 'ys_ec_newebpay_atm_expire_days' => '0', 'ys_ec_newebpay_cvs_expire_days' => '181', 'ys_ec_newebpay_barcode_expire_days' => '', 'ys_ec_newebpay_credit_trade_seconds' => '59' ],
				'time_errors' => 'credit_seconds,atm_expire_days,cvs_expire_days,bar_expire_days',
			],
		],
		'v3-one-bad-field-does-not-stop-the-others' => [
			'payment', [ CREDIT_SETTING => [ CREDIT_ID, true ] ],
			EXISTING_LIST, '["ys_ec_atm","ys_ec_cod","ys_ec_newebpay_credit"]', 1, 0,
			[
				'rows' => [ 'ys_ec_newebpay_cvs_expire_days' => '11', 'ys_ec_newebpay_credit_trade_seconds' => '600' ],
				'post' => [ 'ys_ec_newebpay_atm_expire_days' => '5', 'ys_ec_newebpay_cvs_expire_days' => '7.5', 'ys_ec_newebpay_barcode_expire_days' => '9', 'ys_ec_newebpay_credit_trade_seconds' => '901' ],
				'written_values' => [ 'ys_ec_newebpay_atm_expire_days' => '5', 'ys_ec_newebpay_barcode_expire_days' => '9' ],
				'time_errors' => 'credit_seconds,cvs_expire_days',
			],
		],
		'v4-seconds-can-be-cleared-and-the-old-error-leaves-the-url' => [
			'payment', [], EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'seed' => [ 'ys_ec_newebpay_credit_trade_seconds' => '600' ],
				'post' => [ 'ys_ec_newebpay_credit_trade_seconds' => ' ' ],
				'written_values' => [ 'ys_ec_newebpay_credit_trade_seconds' => '' ],
				'referer_query' => '?tab=payment&saved=1&ys_newebpay_time_errors=credit_seconds',
			],
		],
		'v5-fields-that-are-not-text-are-left-alone' => [
			'payment', [], EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'rows' => AMOUNT_AND_EXPIRY_ROWS,
				'post' => [ 'ys_ec_newebpay_atm_expire_days' => [ '5' ] ],
			],
		],
		'w-shipping-keeps-all-five-methods-when-provider-paused' => [
			'shipping', [], EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'rows' => [ PROVIDER_KEY => '0' ] + $shipping_protected_rows,
				'initial_state' => $shipping_all_on,
				'expected_state' => $shipping_all_on,
				'render' => [ implode( ',', $shipping_ids ), $shipping_ids, [] ],
				'only_writes' => [],
			],
		],
		'x-shipping-saves-only-toggles-with-fresh-state-when-capability-paused' => [
			'shipping', [], EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'rows' => [ SHIPPING_CAPABILITY_KEY => '0' ] + $shipping_protected_rows,
				'post' => [ CREDIT_SETTING => '1', 'shipping_unrelated_shipping_enabled' => '1' ],
				'initial_state' => $shipping_initial,
				'concurrent_state' => $shipping_concurrent,
				'expected_state' => array_replace( $shipping_concurrent, [
					SHIP_711 => array_replace( $shipping_all_on[ SHIP_711 ], [ 'enabled' => false ] ),
					SHIP_FAMILY => $shipping_all_on[ SHIP_FAMILY ],
				] ),
				'render' => [ SHIP_711 . ',' . SHIP_OK . ',' . SHIP_711_B2C, [ SHIP_711, SHIP_OK, SHIP_711_B2C ], [] ],
				'shipping_changes' => [ SHIP_711 => false, SHIP_FAMILY => true ],
				'only_writes' => [ SHIPPING_METHODS_KEY ],
			],
		],
		'y-shipping-rejects-missing-snapshot-without-writes' => [
			'shipping', [], EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'rows' => $shipping_protected_rows,
				'initial_state' => $shipping_all_on,
				'expected_state' => $shipping_all_on,
				'render' => [ implode( ',', $shipping_ids ), $shipping_ids, $shipping_ids ],
				'snapshot' => null,
				'shipping_changes' => [ SHIP_711 => false ],
				'rejected' => true,
				'expected_rejection_notice' => true,
			],
		],
		'z-shipping-rejects-array-snapshot-without-writes' => [
			'shipping', [], EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'rows' => $shipping_protected_rows,
				'initial_state' => $shipping_all_on,
				'expected_state' => $shipping_all_on,
				'render' => [ implode( ',', $shipping_ids ), $shipping_ids, $shipping_ids ],
				'snapshot' => [ SHIP_711 ],
				'shipping_changes' => [ SHIP_711 => false ],
				'rejected' => true,
			],
		],
		'aa-legacy-shipping-saves-only-the-changed-row' => [
			'shipping', [], EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'legacy_core' => true,
				'rows' => [ 'ys_ec_newebpay_enabled' => '1' ] + $shipping_protected_rows,
				'written_values' => [ 'shipping_' . SHIP_711 . '_enabled' => '0' ],
				'render' => [ null, $shipping_ids, $shipping_ids ],
				'shipping_changes' => [ SHIP_711 => false ],
				'only_writes' => [ 'shipping_' . SHIP_711 . '_enabled' ],
			],
		],
		'ab-reopening-provider-restores-previous-shipping-methods' => [
			'shipping', [], EXISTING_LIST, EXISTING_LIST, 0, 0,
			[
				'rows' => [
					PROVIDER_KEY => '0',
					SHIPPING_LIST_KEY => json_encode( [ 'unrelated_shipping', ...$shipping_ids ], JSON_THROW_ON_ERROR ),
				] + $shipping_protected_rows,
				'initial_state' => $shipping_initial,
				'expected_state' => $shipping_initial,
				'render' => [ SHIP_711 . ',' . SHIP_OK . ',' . SHIP_711_B2C, [ SHIP_711, SHIP_OK, SHIP_711_B2C ], [] ],
				'only_writes' => [],
				'expected_reopened_methods' => [ SHIP_711, SHIP_OK, SHIP_711_B2C ],
			],
		],
	];

	$options = getopt( '', [ 'core-root:', 'scenario:' ] );
	$core = $options['core-root'] ?? getenv( 'YS_CART_CORE_ROOT' );
	$core_source = is_string( $core ) ? rtrim( $core, '/\\' ) . '/src' : '';
	$merger_file = $core_source . '/Services/Checkout/YSCheckoutAllowlistMerge.php';
	$lifecycle_file = $core_source . '/Core/Provider/YSProviderLifecycleState.php';
	$registry_file = $core_source . '/Core/Provider/YSProviderLifecycleRegistry.php';
	$switch_file = $core_source . '/Services/Payment/YSPaymentMethodSwitch.php';
	if ( ! is_file( $merger_file ) || ! is_file( $lifecycle_file ) || ! is_file( $registry_file ) ) {
		fwrite( STDERR, "HOST_GATE: provide the pinned V3 core archive using --core-root or YS_CART_CORE_ROOT.\n" );
		exit( 2 );
	}

	if ( isset( $options['scenario'] ) ) {
		$scenario = $options['scenario'];
		if ( ! isset( $cases[ $scenario ] ) ) {
			fwrite( STDERR, "Unknown test scenario.\n" );
			exit( 2 );
		}
		[ $tab, $fields, $initial ] = $cases[ $scenario ];
		$details = $cases[ $scenario ][6] ?? [];
		$legacy_core = $details['legacy_core'] ?? false;
		$shipping = 'shipping' === $tab;
		$state_key = $shipping ? SHIPPING_METHODS_KEY : METHODS_KEY;
		$snapshot_field = $shipping ? SHIPPING_SNAPSHOT_FIELD : SNAPSHOT_FIELD;
		$addon_dir = dirname( __DIR__, 2 ) . '/';

		define( 'ABSPATH', __DIR__ . '/' );
		define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
		define( 'YS_CART_NEWEBPAY_DIR', $addon_dir );
		define( 'YS_CART_NEWEBPAY_BASENAME', 'ys-cart-newebpay/ys-cart-newebpay.php' );
		define( 'YS_CART_NEWEBPAY_VERSION', '1.1.0' );
		$wpdb = new NewebpayAllowlistTestDb();
		$wpdb->list_read_error = $details['list_read_error'] ?? false;
		$GLOBALS['allowlist_referer_query'] = $details['referer_query'] ?? '';
		if ( null !== $initial ) {
			YSEcommerce::$rows[ LIST_KEY ] = $initial;
		}
		if ( ! $legacy_core && 'e-old-core' !== $scenario ) {
			require $merger_file;
		}
		if ( ! $legacy_core ) {
			if ( is_file( $switch_file ) ) {
				require_once $switch_file;
			}
			require $registry_file;
			require $lifecycle_file;
			YSEcommerce::$rows[ PROVIDER_KEY ] = '1';
			YSEcommerce::$rows[ CAPABILITY_KEY ] = '1';
			YSEcommerce::$rows[ SHIPPING_CAPABILITY_KEY ] = '1';
		}
		require $addon_dir . 'src/Plugin.php';
		require $addon_dir . 'src/Gateway/Newebpay/YSNewebpaySettings.php';

		$aliases = array_flip( YSNewebpaySettings::SETTING_KEYS );
		$_POST = [ 'ys_ec_newebpay_tab' => $tab ];
		$initial_state = [];
		$initially_checked = [];
		foreach ( $fields as $setting => [ $method, $checked ] ) {
			YSEcommerce::$rows[ $setting ] = $checked ? '0' : '1';
			if ( $checked ) {
				$_POST[ $setting ] = '1';
			} else {
				$initial_state[ $method ] = [ 'enabled' => true, 'provider_id' => 'ys_newebpay', 'order' => 0 ];
				$initially_checked[] = $aliases[ $setting ];
			}
		}
		$_POST += $details['post'] ?? [];
		$protected_rows = $details['rows'] ?? [];
		YSEcommerce::$rows = array_replace( YSEcommerce::$rows, $details['seed'] ?? [], $protected_rows );
		$render = null;
		$effective_credit = null;
		if ( ! $legacy_core ) {
			$initial_state = $details['initial_state'] ?? $initial_state;
			YSEcommerce::$rows[ $state_key ] = wp_json_encode( $initial_state );
			$_POST[ $snapshot_field ] = implode( ',', $initially_checked );
		}
		if ( isset( $details['render'] ) ) {
			$settings = YSNewebpaySettings::get_settings_for_render();
			if ( $shipping ) {
				$snapshot = $settings['shipping_snapshot'] ?? null;
				$checked_ids = [];
				$effective_ids = [];
				foreach ( $settings['logistics'] as $id => $method ) {
					if ( '1' === $method['enabled'] ) {
						$checked_ids[] = $id;
					}
					if ( YSNewebpaySettings::is_logistics_method_enabled( $id ) ) {
						$effective_ids[] = $id;
					}
				}
				$render = [ $snapshot, $checked_ids, $effective_ids ];
				// Submit the rendered checkboxes, with only the merchant's chosen changes applied.
				foreach ( $settings['logistics'] as $id => $method ) {
					if ( $details['shipping_changes'][ $id ] ?? ( '1' === $method['enabled'] ) ) {
						$_POST[ 'shipping_' . $id . '_enabled' ] = '1';
					}
				}
			} else {
				$snapshot = $settings['payment_snapshot'] ?? null;
				$render = [ $snapshot, $settings['credit_enabled'], $settings['inst_enabled'] ];
			}
			if ( ! $legacy_core ) {
				$_POST[ $snapshot_field ] = $snapshot;
			}
		}
		if ( ! $legacy_core ) {
			if ( array_key_exists( 'expected_effective_credit', $details ) ) {
				$effective_credit = YSNewebpaySettings::is_method_enabled( 'credit' );
			}
			if ( isset( $details['concurrent_state'] ) ) {
				// A second request changes storage after render. The current request still has the old cache.
				YSEcommerce::$rows[ $state_key ] = wp_json_encode( $details['concurrent_state'] );
			}
			if ( array_key_exists( 'snapshot', $details ) ) {
				if ( null === $details['snapshot'] ) {
					unset( $_POST[ $snapshot_field ] );
				} else {
					$_POST[ $snapshot_field ] = $details['snapshot'];
				}
			}
		}

		$redirect_query = null;
		$rejection_status = null;
		$rejection_notice = null;
		try {
			YSNewebpaySettings::handle_save();
		} catch ( NewebpayAllowlistTestRedirect $redirect ) {
			$redirect_query = parse_url( $redirect->getMessage(), PHP_URL_QUERY );
		} catch ( NewebpayAllowlistTestRejected $error ) {
			$rejection_status = $error->getCode();
			if ( isset( $details['expected_rejection_notice'] ) ) {
				$message = $error->getMessage();
				$rejection_notice = str_contains( $message, '這次的變更尚未儲存' )
					&& ! str_contains( $message, '<a' )
					&& 'https://example.test/wp-admin/admin.php?page=ys-provider-newebpay' === ( $error->args['link_url'] ?? '' )
					&& '返回藍新設定頁' === ( $error->args['link_text'] ?? '' );
			}
		}
		$rejected = null !== $rejection_status;
		if ( null === $redirect_query && ! $rejected ) {
			fwrite( STDERR, "The save handler did not issue a redirect or reject the request.\n" );
			exit( 1 );
		}
		$state = $legacy_core ? [] : YSProviderLifecycleState::get_methods_state( $shipping ? 'shipping' : 'payment', true );
		$flags = [];
		$lifecycle = [];
		foreach ( $fields as $setting => [ $method ] ) {
			$flags[ $setting ] = YSEcommerce::$rows[ $setting ];
			$lifecycle[ $method ] = $state[ $method ]['enabled'] ?? null;
		}
		$written_values = $details['written_values'] ?? [];
		$protected_rows = array_diff_key( $protected_rows, $written_values );
		$protected_keys = array_keys( $protected_rows );
		if ( ! $legacy_core ) {
			$payment_keys = array_intersect_key( YSNewebpaySettings::SETTING_KEYS, YSNewebpaySettings::PAYMENT_METHOD_IDS );
			$protected_keys = array_merge( $protected_keys, array_values( $payment_keys ) );
		}
		$result = [
			'list' => YSEcommerce::$rows[ LIST_KEY ] ?? null,
			'list_writes' => count( array_keys( YSEcommerce::$writes, LIST_KEY, true ) ),
			'flags' => $flags,
			'lifecycle' => $lifecycle,
			'redirect' => $redirect_query,
			'warning_count' => count( YSLogger::$warnings ),
			'modern_core' => class_exists( YSCheckoutAllowlistMerge::class, false ),
			'protected_rows' => array_intersect_key( YSEcommerce::$rows, $protected_rows ),
			'protected_writes' => array_values( array_intersect( YSEcommerce::$writes, $protected_keys ) ),
			'state' => isset( $details['expected_state'] ) ? $state : null,
			'render' => $render,
			'effective_credit' => $effective_credit,
			'rejected' => $rejected,
			'rejection_status' => $rejection_status,
			'rejection_notice' => $rejection_notice,
			'writes_on_rejection' => $rejected ? YSEcommerce::$writes : [],
			'written_values' => array_intersect_key( YSEcommerce::$rows, $written_values ),
			'explicit_writes' => array_values( array_intersect( YSEcommerce::$writes, array_keys( $written_values ) ) ),
			'only_writes' => isset( $details['only_writes'] ) ? YSEcommerce::$writes : null,
		];
		if ( isset( $details['expected_reopened_methods'] ) ) {
			// A second request reopens the provider through the real API settings save.
			$_POST = [
				'ys_ec_newebpay_tab' => 'api',
				'ys_ec_newebpay_enabled' => '1',
				'ys_ec_newebpay_test_mode' => '1',
			];
			$reopen_redirect = null;
			try {
				YSNewebpaySettings::handle_save();
			} catch ( NewebpayAllowlistTestRedirect $redirect ) {
				$reopen_redirect = parse_url( $redirect->getMessage(), PHP_URL_QUERY );
			}
			$result['reopen'] = [
				$reopen_redirect,
				YSProviderLifecycleState::get_methods_state( 'shipping', true ),
				array_values( array_filter( $shipping_ids, [ YSNewebpaySettings::class, 'is_logistics_method_enabled' ] ) ),
				YSEcommerce::$rows[ SHIPPING_LIST_KEY ],
			];
		}
		echo json_encode( $result, JSON_THROW_ON_ERROR ), PHP_EOL;
		exit( 0 );
	}

	$pass = 0;
	$fail = 0;
	foreach ( $cases as $scenario => [ $tab, $fields, $initial, $expected_list, $expected_writes, $expected_warnings ] ) {
		$details = $cases[ $scenario ][6] ?? [];
		$legacy_core = $details['legacy_core'] ?? false;
		$rejected = $details['rejected'] ?? false;
		if ( ! empty( $details['list_read_error'] ) && ! str_contains( (string) file_get_contents( $merger_file ), "'read_failed'" ) ) {
			echo "SKIP {$scenario}: this core treats an unreadable list as never saved\n";
			continue;
		}
		$process = proc_open(
			[ PHP_BINARY, '-n', __FILE__, '--core-root', $core, '--scenario', $scenario ],
			[ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
			$pipes
		);
		if ( ! is_resource( $process ) ) {
			fwrite( STDERR, "Could not start the offline test worker.\n" );
			exit( 2 );
		}
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$rc = proc_close( $process );
		$expected_flags = [];
		$expected_lifecycle = [];
		foreach ( $fields as $setting => [ $method, $checked ] ) {
			$expected_flag_enabled = $legacy_core ? $checked : ! $checked;
			$expected_flags[ $setting ] = $expected_flag_enabled ? '1' : '0';
			$expected_lifecycle[ $method ] = $legacy_core ? null : $checked && ! $rejected;
		}
		if ( isset( $details['expected_enabled'] ) ) {
			$expected_lifecycle = $details['expected_enabled'];
		}
		$written_values = $details['written_values'] ?? [];
		$expected = [
			'list' => $expected_list,
			'list_writes' => $expected_writes,
			'flags' => $expected_flags,
			'lifecycle' => $expected_lifecycle,
			'redirect' => $rejected ? null : "tab={$tab}&saved=1" . ( empty( $details['list_failed'] ) ? '' : '&ys_newebpay_list_failed=1' ) . ( empty( $details['time_errors'] ) ? '' : '&' . http_build_query( [ 'ys_newebpay_time_errors' => $details['time_errors'] ] ) ),
			'warning_count' => $expected_warnings,
			'modern_core' => ! $legacy_core && 'e-old-core' !== $scenario,
			'protected_rows' => array_diff_key( $details['rows'] ?? [], $written_values ),
			'protected_writes' => [],
			'state' => $details['expected_state'] ?? null,
			'render' => $details['render'] ?? null,
			'effective_credit' => $details['expected_effective_credit'] ?? null,
			'rejected' => $rejected,
			'rejection_status' => $rejected ? 400 : null,
			'rejection_notice' => $details['expected_rejection_notice'] ?? null,
			'writes_on_rejection' => [],
			'written_values' => $written_values,
			'explicit_writes' => array_keys( $written_values ),
			'only_writes' => $details['only_writes'] ?? null,
		];
		if ( isset( $details['expected_reopened_methods'] ) ) {
			$expected['reopen'] = [
				'tab=api&saved=1',
				$details['expected_state'],
				$details['expected_reopened_methods'],
				$details['rows'][ SHIPPING_LIST_KEY ],
			];
		}
		$actual = json_decode( $stdout, true );
		if ( 0 === $rc && '' === $stderr && $expected === $actual ) {
			++$pass;
			echo "PASS {$scenario}\n";
		} else {
			++$fail;
			echo "FAIL {$scenario}: expected ", json_encode( $expected ), ", rc={$rc}, stdout=", trim( $stdout ), ', stderr=', trim( $stderr ), PHP_EOL;
		}
	}
	echo "RESULT pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
