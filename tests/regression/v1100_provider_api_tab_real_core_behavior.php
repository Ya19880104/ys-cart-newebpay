<?php
/**
 * 藍新 API 分頁存檔接真 Core 的供應商開關。
 * 核心回失敗，或舊核心（set_provider_enabled 回 void）讀回不符時，不寫測試模式、商店代號與金鑰，轉址 saved=0。
 * 1.1.0 ADD3（DEV 第 17 步）：存檔後藍新是關閉的（YS CART 不再註冊藍新設定頁），改導到供應商管理頁
 * （照 YS CART 供應商切換帶 ys_ec_provider_updated=1，另帶 ys_ec_newebpay_disabled=1），由外掛在那頁印「已儲存」；
 * 其餘情況照舊導回藍新設定頁並帶 tab、saved。scenario notice 驗那則通知只在該頁、帶參數、有 manage_options 時印；
 * 供應商已經開著（在那一頁再打開藍新、網址還帶著參數）不印。
 * 只換掉設定列、$wpdb 與 WP 函式；Core 生命週期類別、藍新 manifest 與設定類別都用匯出原檔。
 *
 * Run: php -n tests/regression/v1100_provider_api_tab_real_core_behavior.php --core-root <core archive>
 *      （或設環境變數 YS_CART_CORE_ROOT）
 */

declare( strict_types=1 );

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		public static array $rows = [];
		public static array $writes = [];
		public static array $cache = [];
		/** @var list<string> 寫入沒落地的設定鍵 */
		public static array $drop = [];
		public static bool $cas_lost = false;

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

		public function forget_setting_for_table( string $table, string $key ): void {
			unset( self::$cache[ $key ] );
		}

		public function update_setting( string $key, mixed $value ): bool {
			unset( self::$cache[ $key ] );
			if ( in_array( $key, self::$drop, true ) ) {
				return false;
			}
			self::$rows[ $key ] = (string) $value;
			self::$writes[] = $key;
			return true;
		}

		public function compare_and_set_setting( string $key, string $expected, string $value ): string {
			unset( self::$cache[ $key ] );
			if ( self::$cas_lost || ( self::$rows[ $key ] ?? null ) !== $expected ) {
				return 'lost';
			}
			self::$rows[ $key ] = $value;
			self::$writes[] = $key;
			return 'written';
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSCrypto {
		public static function encrypt_for_storage( string $value ): string {
			return 'enc:' . $value;
		}
	}
}

namespace YangSheep\Ecommerce\Admin\Partials {
	/** 通知元件替身（scenario notice）：只記下收到的參數。存檔 scenario 不會呼叫。 */
	final class YSAdminNoticePartial {
		public static array $rendered = [];

		public static function render( array $args = [] ): void {
			self::$rendered[] = $args;
		}
	}
}

namespace {
	use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
	use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState;
	use YangSheep\Ecommerce\YSEcommerce;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings;
	use YangSheep\YSCartNewebpay\Plugin;

	final class NewebpayApiTabTestDb {
		public string $prefix = 'wp_';
		public string $last_error = '';

		public function prepare( string $sql, ...$args ): string {
			return (string) ( $args[0] ?? '' );
		}

		public function get_row( string $key ): ?object {
			return array_key_exists( $key, YSEcommerce::$rows ) ? (object) [ 'setting_value' => YSEcommerce::$rows[ $key ] ] : null;
		}

		public function get_var( string $key ): ?string {
			return YSEcommerce::$rows[ $key ] ?? null;
		}

		public function insert( string $table, array $data, array $format = [] ): int {
			$values = array_values( $data );
			YSEcommerce::$rows[ $values[0] ] = $values[1];
			YSEcommerce::$writes[] = $values[0];
			return 1;
		}

		public function query( string $sql ): int|false {
			return false;
		}
	}

	// 存檔動作轉址後會 exit，改在轉址點丟例外，方便檢查狀態。
	final class NewebpayApiTabTestRedirect extends \RuntimeException {}

	function current_user_can( string $capability ): bool { return 'manage_options' === $capability && ! ( $GLOBALS['newebpay_api_tab_no_cap'] ?? false ); }
	function check_admin_referer( string $action ): void {
		if ( 'ys_ec_newebpay_save_settings' !== $action ) {
			throw new \UnexpectedValueException( 'Unexpected settings nonce action' );
		}
	}
	function wp_unslash( string $value ): string { return stripslashes( $value ); }
	function sanitize_key( string $value ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	function sanitize_text_field( string $value ): string { return trim( $value ); }
	function wp_get_referer(): string { return 'https://example.test/wp-admin/admin.php?page=ys-provider-newebpay'; }
	function admin_url( string $path ): string { return 'https://example.test/wp-admin/' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . '&' . http_build_query( $args ); }
	function wp_safe_redirect( string $url ): never { throw new NewebpayApiTabTestRedirect( $url ); }
	function esc_html__( string $message, string $domain ): string { return $message; }
	function __( string $message, string $domain = 'default' ): string { return $message; }
	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$GLOBALS['newebpay_api_tab_hooks'][] = [ $hook, $callback ];
		return true;
	}
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		return add_action( $hook, $callback, $priority, $accepted_args );
	}
	function wp_die( string $message, mixed $title = '', array $args = [] ): never { throw new \RuntimeException( $message ); }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function apply_filters( string $hook, mixed $value ): mixed { return $value; }
	if ( ! function_exists( 'mb_substr' ) ) {
		// 測具送的商店代號只有 ASCII。
		function mb_substr( string $value, int $offset, int $length ): string {
			return substr( $value, $offset, $length );
		}
	}

	const PROVIDER_KEY = 'ys_provider_ys_newebpay_enabled';
	const API_KEYS = [ 'ys_ec_newebpay_test_mode', 'ys_ec_newebpay_merchant_id', 'ys_ec_newebpay_hash_key', 'ys_ec_newebpay_hash_iv' ];
	const API_BEFORE = [ '0', 'OLD', 'enc:OLDKEY', 'enc:OLDIV' ];
	const API_AFTER = [ '1', 'NEW123', 'enc:NEWKEY', 'enc:NEWIV' ];

	// [ 供應商原值, 送出時勾啟用, 失敗方式, bool 核心的預期 saved, void 核心的預期 saved ]
	$cases = [
		'enable-ok' => [ '0', true, [], '1', '1' ],
		// 只有 CAS 核心會在初始化方式列時輸；舊核心沒有 CAS，照樣寫成。
		'enable-method-state-cas-lost' => [ '0', true, [ 'cas_lost' => true ], '0', '1' ],
		'enable-provider-row-not-written' => [ '0', true, [ 'drop' => [ PROVIDER_KEY ] ], '0', '0' ],
		'disable-ok' => [ '1', false, [], '1', '1' ],
		'disable-provider-row-not-written' => [ '1', false, [ 'drop' => [ PROVIDER_KEY ] ], '0', '0' ],
		'unchanged-skips-core-switch' => [ '1', true, [ 'drop' => [ PROVIDER_KEY ] ], '1', '1' ],
		// 1.1.0 ADD3：原本就關著、這次也沒勾（例如重送表單）：存檔成功，藍新設定頁仍不存在，同樣導到供應商管理頁。
		'disabled-unchanged' => [ '0', false, [], '1', '1' ],
	];

	// 2026-12-19（feat/env-radio-1219）：新版後台的執行環境改成「正式環境」「測試環境」兩個選項，選正式會送 '0'。
	// 存檔看送出的值：只有 '1' 存測試環境，其他（'0'、沒送、陣列、別的字）都存 '0'；沒送照舊是 '0'（舊版後台的勾選框不勾就是沒送）。
	// 前後帶空白的 '1' 也不算：不先去空白再比。
	// [ 原值, 送出的值（null＝沒送）, 預期存值 ]
	$env_cases = [
		'env-radio-live'     => [ '1', '0', '0' ],
		'env-radio-test'     => [ '0', '1', '1' ],
		'env-absent'         => [ '1', null, '0' ],
		'env-array'          => [ '1', [ '1' ], '0' ],
		'env-other-text'     => [ '1', 'on', '0' ],
		'env-word-true'      => [ '1', 'true', '0' ],
		'env-leading-space'  => [ '1', ' 1', '0' ],
		'env-trailing-space' => [ '1', '1 ', '0' ],
	];

	$options = getopt( '', [ 'core-root:', 'scenario:' ] );
	$core = $options['core-root'] ?? getenv( 'YS_CART_CORE_ROOT' );
	$core_source = is_string( $core ) ? rtrim( $core, '/\\' ) . '/src' : '';
	$lifecycle_file = $core_source . '/Core/Provider/YSProviderLifecycleState.php';
	$registry_file = $core_source . '/Core/Provider/YSProviderLifecycleRegistry.php';
	if ( ! is_file( $lifecycle_file ) || ! is_file( $registry_file ) ) {
		fwrite( STDERR, "HOST_GATE: provide the pinned V3 core archive using --core-root or YS_CART_CORE_ROOT.\n" );
		exit( 2 );
	}

	if ( 'notice' === ( $options['scenario'] ?? null ) ) {
		// 1.1.0 ADD3：供應商管理頁上的「已儲存」通知。register() 要掛 admin_notices；只在 ys-ec-providers、
		// 帶 ys_ec_newebpay_disabled=1、而且有 manage_options 時印一則 success（帶 WordPress 通知外框，讓 YS CART 收進頁內）。
		$addon_dir = dirname( __DIR__, 2 ) . '/';
		define( 'ABSPATH', __DIR__ . '/' );
		define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
		define( 'YS_CART_NEWEBPAY_DIR', $addon_dir );
		define( 'YS_CART_NEWEBPAY_BASENAME', 'ys-cart-newebpay/ys-cart-newebpay.php' );
		define( 'YS_CART_NEWEBPAY_VERSION', '1.1.0' );
		$wpdb = new NewebpayApiTabTestDb();
		require $registry_file;
		require $lifecycle_file;
		require $addon_dir . 'src/Plugin.php';
		require $addon_dir . 'src/Gateway/Newebpay/YSNewebpaySettings.php';
		$out   = [];
		$error = null;
		try {
			YSNewebpaySettings::register();
			$out['hooked'] = in_array( [ 'admin_notices', [ YSNewebpaySettings::class, 'render_disabled_notice' ] ], $GLOBALS['newebpay_api_tab_hooks'] ?? [], true );
			$variants = [
				'providers_flag'    => [ [ 'page' => 'ys-ec-providers', 'ys_ec_provider_updated' => '1', 'ys_ec_newebpay_disabled' => '1' ], false, 1 ],
				'providers_no_flag' => [ [ 'page' => 'ys-ec-providers', 'ys_ec_provider_updated' => '1' ], false, 0 ],
				'other_page_flag'   => [ [ 'page' => 'ys-provider-newebpay', 'ys_ec_newebpay_disabled' => '1' ], false, 0 ],
				'array_page'        => [ [ 'page' => [ 'ys-ec-providers' ], 'ys_ec_newebpay_disabled' => '1' ], false, 0 ],
				'array_flag'        => [ [ 'page' => 'ys-ec-providers', 'ys_ec_newebpay_disabled' => [ '1' ] ], false, 0 ],
				'no_capability'     => [ [ 'page' => 'ys-ec-providers', 'ys_ec_newebpay_disabled' => '1' ], true, 0 ],
				'reopened'          => [ [ 'page' => 'ys-ec-providers', 'ys_ec_newebpay_disabled' => '1' ], false, 0 ],
				'closed_again'      => [ [ 'page' => 'ys-ec-providers', 'ys_ec_newebpay_disabled' => '1' ], false, 1 ],
			];
			foreach ( $variants as $name => [ $get, $no_cap, $expected ] ) {
				YSEcommerce::$rows[ PROVIDER_KEY ] = 'reopened' === $name ? '1' : '0';
				YSEcommerce::$cache = [];
				$_GET = $get;
				$GLOBALS['newebpay_api_tab_no_cap'] = $no_cap;
				YSAdminNoticePartial::$rendered = [];
				YSNewebpaySettings::render_disabled_notice();
				$rendered = YSAdminNoticePartial::$rendered;
				$out[ $name ] = $expected === count( $rendered )
					&& ( 0 === $expected || ( 'success' === ( $rendered[0]['tone'] ?? null ) && true === ( $rendered[0]['wp_admin_notice'] ?? null )
						&& '藍新設定已儲存，藍新已停用。' === ( $rendered[0]['text'] ?? null ) ) );
			}
		} catch ( \Throwable $throwable ) {
			$error = get_class( $throwable ) . ': ' . $throwable->getMessage();
		}
		echo json_encode( [ 'notice' => $out, 'error' => $error ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ), PHP_EOL;
		exit( 0 );
	}

	if ( isset( $options['scenario'], $env_cases[ $options['scenario'] ] ) ) {
		// 執行環境存檔：供應商原本就開著、這次也勾啟用（不切換核心開關），只看測試模式那一列存成什麼。
		[ $env_before, $env_post, $env_expected ] = $env_cases[ $options['scenario'] ];
		$addon_dir = dirname( __DIR__, 2 ) . '/';
		define( 'ABSPATH', __DIR__ . '/' );
		define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
		define( 'YS_CART_NEWEBPAY_DIR', $addon_dir );
		define( 'YS_CART_NEWEBPAY_BASENAME', 'ys-cart-newebpay/ys-cart-newebpay.php' );
		define( 'YS_CART_NEWEBPAY_VERSION', '1.1.0' );
		$wpdb = new NewebpayApiTabTestDb();
		require $registry_file;
		require $lifecycle_file;
		require $addon_dir . 'src/Plugin.php';
		require $addon_dir . 'src/Gateway/Newebpay/YSNewebpaySettings.php';
		YSEcommerce::$rows = [
			PROVIDER_KEY => '1',
			'ys_ec_newebpay_enabled' => '1',
			'ys_methods_payment_state' => '{"other_gw":{"enabled":true,"order":1,"provider_id":"other"}}',
			'ys_methods_shipping_state' => '{"other_ship":{"enabled":true,"order":1,"provider_id":"other"}}',
		] + array_combine( API_KEYS, [ $env_before, 'OLD', 'enc:OLDKEY', 'enc:OLDIV' ] );
		$_POST = [ 'ys_ec_newebpay_tab' => 'api', 'ys_ec_newebpay_enabled' => '1', 'ys_ec_newebpay_merchant_id' => 'OLD' ];
		if ( null !== $env_post ) {
			$_POST['ys_ec_newebpay_test_mode'] = $env_post;
		}
		$saved = null;
		$error = null;
		try {
			YSNewebpaySettings::handle_save();
		} catch ( NewebpayApiTabTestRedirect $redirect ) {
			parse_str( (string) parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $query );
			$saved = $query['saved'] ?? null;
		} catch ( \Throwable $throwable ) {
			$error = get_class( $throwable ) . ': ' . $throwable->getMessage();
		}
		echo json_encode( [ 'saved' => $saved, 'error' => $error, 'test_mode' => YSEcommerce::$rows['ys_ec_newebpay_test_mode'] ?? null, 'expected' => $env_expected ], JSON_THROW_ON_ERROR ), PHP_EOL;
		exit( 0 );
	}

	if ( isset( $options['scenario'] ) ) {
		$scenario = $options['scenario'];
		if ( ! isset( $cases[ $scenario ] ) ) {
			fwrite( STDERR, "Unknown test scenario.\n" );
			exit( 2 );
		}
		[ $provider_before, $submit_enabled, $failure ] = $cases[ $scenario ];
		$addon_dir = dirname( __DIR__, 2 ) . '/';
		define( 'ABSPATH', __DIR__ . '/' );
		define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
		define( 'YS_CART_NEWEBPAY_DIR', $addon_dir );
		define( 'YS_CART_NEWEBPAY_BASENAME', 'ys-cart-newebpay/ys-cart-newebpay.php' );
		define( 'YS_CART_NEWEBPAY_VERSION', '1.1.0' );
		$wpdb = new NewebpayApiTabTestDb();
		require $registry_file;
		require $lifecycle_file;
		require $addon_dir . 'src/Plugin.php';
		require $addon_dir . 'src/Gateway/Newebpay/YSNewebpaySettings.php';

		// 別家供應商的方式列已存在，開啟藍新時核心要補上藍新的列。
		YSEcommerce::$rows = [
			PROVIDER_KEY => $provider_before,
			'ys_ec_newebpay_enabled' => $provider_before,
			'ys_methods_payment_state' => '{"other_gw":{"enabled":true,"order":1,"provider_id":"other"}}',
			'ys_methods_shipping_state' => '{"other_ship":{"enabled":true,"order":1,"provider_id":"other"}}',
		] + array_combine( API_KEYS, API_BEFORE );
		YSEcommerce::$cas_lost = (bool) ( $failure['cas_lost'] ?? false );
		YSEcommerce::$drop = $failure['drop'] ?? [];

		$_POST = [
			'ys_ec_newebpay_tab' => 'api',
			'ys_ec_newebpay_test_mode' => '1',
			'ys_ec_newebpay_merchant_id' => ' NEW123 ',
			'ys_ec_newebpay_hash_key' => 'NEWKEY',
			'ys_ec_newebpay_hash_iv' => 'NEWIV',
		];
		if ( $submit_enabled ) {
			$_POST['ys_ec_newebpay_enabled'] = '1';
		}
		$saved = null;
		$error = null;
		try {
			YSNewebpaySettings::handle_save();
		} catch ( NewebpayApiTabTestRedirect $redirect ) {
			parse_str( (string) parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $query );
			$saved = $query;
		} catch ( \Throwable $throwable ) {
			$error = get_class( $throwable ) . ': ' . $throwable->getMessage();
		}
		$api_rows = [];
		foreach ( API_KEYS as $key ) {
			$api_rows[] = YSEcommerce::$rows[ $key ] ?? null;
		}
		$return = ( new \ReflectionMethod( YSProviderLifecycleState::class, 'set_provider_enabled' ) )->getReturnType();
		echo json_encode( [
			'core_switch_returns' => $return instanceof \ReflectionNamedType ? $return->getName() : null,
			'redirect' => $saved,
			'error' => $error,
			'provider_enabled' => YSProviderLifecycleState::is_provider_enabled( 'ys_newebpay', Plugin::manifest(), true ),
			'api_rows' => $api_rows,
			'api_writes' => array_values( array_intersect( YSEcommerce::$writes, API_KEYS ) ),
		], JSON_THROW_ON_ERROR ), PHP_EOL;
		exit( 0 );
	}

	$pass = 0;
	$fail = 0;
	$shape = null;
	foreach ( $cases as $scenario => [ $provider_before, $submit_enabled, $failure, $saved_on_bool_core, $saved_on_void_core ] ) {
		$process = proc_open(
			[ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), __FILE__, '--core-root', $core, '--scenario', $scenario ],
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
		$actual = json_decode( $stdout, true );
		$shape = $actual['core_switch_returns'] ?? $shape;
		$saved = 'bool' === $shape ? $saved_on_bool_core : $saved_on_void_core;
		$switched = '1' === $saved ? $submit_enabled : '1' === $provider_before;
		$expected = [
			'core_switch_returns' => $shape,
			// 這次存檔成功關閉（或維持關閉）藍新：藍新設定頁已不存在，導到供應商管理頁（Core 的 ys_ec_provider_updated＋外掛的已儲存參數）；
			// 其餘（開啟、存檔失敗）照舊導回藍新設定頁。
			'redirect' => '1' === $saved && ! $submit_enabled
				? [ 'page' => 'ys-ec-providers', 'ys_ec_provider_updated' => '1', 'ys_ec_newebpay_disabled' => '1' ]
				: [ 'page' => 'ys-provider-newebpay', 'tab' => 'api', 'saved' => $saved ],
			'error' => null,
			// 存檔成功時開關要是送出的值；失敗時維持原值。
			'provider_enabled' => $switched,
			// 失敗時其餘 API 設定一筆都不寫。
			'api_rows' => '1' === $saved ? API_AFTER : API_BEFORE,
			'api_writes' => '1' === $saved ? API_KEYS : [],
		];
		if ( in_array( $shape, [ 'bool', 'void' ], true ) && 0 === $rc && '' === $stderr && $expected === $actual ) {
			++$pass;
			echo "PASS {$scenario} (set_provider_enabled returns {$shape})\n";
		} else {
			++$fail;
			echo "FAIL {$scenario}: expected ", json_encode( $expected ), ", rc={$rc}, stdout=", trim( $stdout ), ', stderr=', trim( $stderr ), PHP_EOL;
		}
	}

	// 2026-12-19：執行環境存檔看值（見上面 $env_cases）。
	foreach ( $env_cases as $scenario => [ $env_before, $env_post, $env_expected ] ) {
		$process = proc_open(
			[ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), __FILE__, '--core-root', $core, '--scenario', $scenario ],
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
		$rc     = proc_close( $process );
		$actual = json_decode( (string) $stdout, true );
		// 送的是陣列時 sanitize 前就要擋下，不能出轉型警告（stderr 要空）。
		if ( 0 === $rc && '' === $stderr && is_array( $actual ) && null === $actual['error'] && '1' === $actual['saved'] && $env_expected === $actual['test_mode'] ) {
			++$pass;
			echo "PASS {$scenario} (before {$env_before}, saved test_mode {$env_expected})\n";
		} else {
			++$fail;
			echo "FAIL {$scenario}: expected test_mode {$env_expected}, rc={$rc}, stdout=", trim( (string) $stdout ), ', stderr=', trim( (string) $stderr ), PHP_EOL;
		}
	}

	// 1.1.0 ADD3：供應商管理頁上的「已儲存」通知。
	$process = proc_open(
		[ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), __FILE__, '--core-root', $core, '--scenario', 'notice' ],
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
	$rc     = proc_close( $process );
	$actual = json_decode( $stdout, true );
	$names  = [ 'hooked', 'providers_flag', 'providers_no_flag', 'other_page_flag', 'array_page', 'array_flag', 'no_capability', 'reopened', 'closed_again' ];
	if ( 0 === $rc && '' === $stderr && is_array( $actual ) && array_key_exists( 'error', $actual ) && null === $actual['error']
		&& array_fill_keys( $names, true ) === ( $actual['notice'] ?? null ) ) {
		++$pass;
		echo "PASS notice-on-providers-page-after-disable\n";
	} else {
		++$fail;
		echo 'FAIL notice-on-providers-page-after-disable: rc=', $rc, ', stdout=', trim( (string) $stdout ), ', stderr=', trim( (string) $stderr ), PHP_EOL;
	}
	echo "RESULT pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
