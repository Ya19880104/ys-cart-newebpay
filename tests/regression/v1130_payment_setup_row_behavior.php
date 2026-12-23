<?php
/**
 * 1.1.3：藍新的付款方式在 YS CART「金流設置」單獨關掉之後，那一列還在、按得回來；在藍新設定頁關掉的也移出結帳清單，兩邊一致。
 *
 * 真的：YS CART 的供應商開關、方法開關（YSProviderLifecycleState）、結帳清單（YSPaymentMethodSwitch）、付款方式登記與清單（YSGatewayRegistry）、
 * 「金流設置」那一列的鎖住判斷（YSPaymentSetupAdmin::gateway_setup_status()）；外掛的登記、設定頁存檔與閘道。
 * 替身：設定列、資料庫與 WP 函式。
 *
 *   S0 全部開著。S1 在「金流設置」關、再打開。S2 在藍新設定頁關、再到「金流設置」打開；分期同一套。
 *   S3 結帳清單沒有存過：在藍新設定頁關掉的那一列鎖住，寫明到哪裡打開、附直接開到那個開關的連結。S4 供應商關著：只留能線上退款的，鎖住。
 *   每一步都看：新結帳與重新付款的清單。
 *
 * 用法：php -n … tests/regression/v1130_payment_setup_row_behavior.php --core=<YS CART 根目錄> [--root=<外掛根目錄>]
 */

declare( strict_types = 1 );

namespace {
	$opts = getopt( '', [ 'core:', 'root:' ] );
	$core = is_string( $opts['core'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['core'] ), '/' ) : '';
	$root = is_string( $opts['root'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['root'] ), '/' ) : str_replace( '\\', '/', dirname( __DIR__, 2 ) );
	if ( '' === $core ) {
		echo "SKIP v1130 payment setup row: --core not given\n";
		exit( 0 );
	}
	preg_match( "/define\( 'YS_ECOMMERCE_VERSION', '([^']+)' \)/", (string) file_get_contents( $core . '/ys-cart.php' ), $version );
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_VERSION', $version[1] );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_CART_NEWEBPAY_DIR', $root . '/' );
	define( 'YS_CART_NEWEBPAY_BASENAME', 'ys-cart-newebpay/ys-cart-newebpay.php' );
	define( 'YS_CART_NEWEBPAY_VERSION', '1.1.3' );

	final class RowRedirect extends RuntimeException {}
	function __( $text, $domain = 'default' ): string { return (string) $text; }
	function esc_html__( $text, $domain = 'default' ): string { return (string) $text; }
	function current_user_can( string $capability ): bool { return true; }
	function check_admin_referer( string $action ): void {}
	function wp_unslash( mixed $value ): mixed { return $value; }
	function sanitize_key( string $value ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	function sanitize_text_field( string $value ): string { return trim( $value ); }
	function wp_get_referer(): string { return 'https://shop.example/wp-admin/admin.php?page=ys-provider-newebpay'; }
	function admin_url( string $path = '' ): string { return 'https://shop.example/wp-admin/' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . '&' . http_build_query( $args ); }
	function wp_safe_redirect( string $url ): never { throw new RowRedirect( $url ); }
	function wp_die( string $message = '', mixed $title = '', array $args = [] ): never { throw new RuntimeException( $message ); }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function apply_filters( string $tag, mixed $value, mixed ...$args ): mixed { return $value; }
	function do_action( string $tag, mixed ...$args ): void {}
	function add_action( string $tag, mixed $callback, int $priority = 10, int $accepted = 1 ): bool { return true; }
	function add_filter( string $tag, mixed $callback, int $priority = 10, int $accepted = 1 ): bool { return true; }
	function get_option( string $name, mixed $default = false ): mixed { return $default; }
	if ( ! function_exists( 'mb_substr' ) ) {
		function mb_substr( string $value, int $offset, ?int $length = null ): string { return substr( $value, $offset, $length ); }
	}
}

namespace YangSheep\Ecommerce {
	/** 設定列；compare_and_set 照 YS CART：值跟預期相同才寫。 */
	final class YSEcommerce {
		public static array $rows = [];
		private static ?self $instance = null;
		public static function get_instance(): self { return self::$instance ??= new self(); }
		public function get_setting( string $key, mixed $default = '' ): mixed { return self::$rows[ $key ] ?? $default; }
		public function read_checkout_payment_list_setting(): array {
			return isset( self::$rows['gateway_enabled_list'] ) ? [ 'status' => 'value', 'value' => self::$rows['gateway_enabled_list'] ] : [ 'status' => 'missing', 'value' => null ];
		}
		public function forget_setting( string $key ): void {}
		public function forget_setting_for_table( string $table, string $key ): void {}
		public function update_setting( string $key, mixed $value ): bool { self::$rows[ $key ] = (string) $value; return true; }
		public function compare_and_set_setting( string $key, string $expected, string $value ): string {
			if ( ( self::$rows[ $key ] ?? null ) !== $expected || $expected === $value ) {
				return 'lost';
			}
			self::$rows[ $key ] = $value;
			return 'written';
		}
	}
}
namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function __callStatic( string $level, array $args ): void {}
	}
	final class YSCrypto {
		public static function encrypt_for_storage( string $value ): string { return $value; }
		public static function decrypt( string $value ): string { return $value; }
		public static function __callStatic( string $name, array $args ): string { return (string) ( $args[0] ?? '' ); }
	}
}
namespace YangSheep\Ecommerce\Handlers {
	final class YSRestrictionEngine {
		public static function is_available( string $type, string $id, array $items, string $country, float $total ): bool { return true; }
	}
}

namespace {
	use YangSheep\Ecommerce\Admin\YSPaymentSetupAdmin;
	use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState as State;
	use YangSheep\Ecommerce\Gateways\YSGatewayRegistry as Registry;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentMethodSwitch as MethodSwitch;
	use YangSheep\Ecommerce\YSEcommerce;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings as Settings;
	use YangSheep\YSCartNewebpay\Plugin;

	$GLOBALS['wpdb'] = new class() {
		public string $prefix     = 'wp_';
		public string $last_error = '';
		public function prepare( string $sql, mixed ...$args ): string { return (string) ( $args[0] ?? '' ); }
		public function get_row( string $key ): ?object { return isset( YSEcommerce::$rows[ $key ] ) ? (object) [ 'setting_value' => YSEcommerce::$rows[ $key ] ] : null; }
		public function get_var( string $key ): ?string { return YSEcommerce::$rows[ $key ] ?? null; }
	};
	// 正式環境由 YS CART 與外掛的 autoloader 載入，class_exists() 也會觸發。
	foreach ( [ 'YangSheep\\YSCartNewebpay\\' => $root, 'YangSheep\\Ecommerce\\' => $core ] as $prefix => $dir ) {
		spl_autoload_register( static function ( string $name ) use ( $prefix, $dir ): void {
			$file = $dir . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( str_starts_with( $name, $prefix ) && is_file( $file ) ) {
				require_once $file;
			}
		} );
	}

	const CREDIT      = 'ys_ec_newebpay_credit';
	const INSTALLMENT = 'ys_ec_newebpay_installment';
	const ATM         = 'ys_ec_newebpay_atm';
	const SETTINGS_AT = 'https://shop.example/wp-admin/admin.php?page=ys-provider-newebpay&tab=';
	const PROVIDERS   = 'https://shop.example/wp-admin/admin.php?page=ys-ec-providers';

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' ' . json_encode( $diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . "\n";
	};
	$status = new ReflectionMethod( YSPaymentSetupAdmin::class, 'gateway_setup_status' );
	$links  = str_contains( (string) file_get_contents( $core . '/src/Admin/YSPaymentSetupAdmin.php' ), "'get_setup_url'" );

	/** 重來一次：信用卡、分期、ATM 開著。$list 是結帳清單，null＝沒有存過。 */
	$reset = static function ( ?array $list ): void {
		$state = [];
		foreach ( array_values( Settings::PAYMENT_METHOD_IDS ) as $order => $id ) {
			$state[ $id ] = [ 'enabled' => in_array( $id, [ CREDIT, INSTALLMENT, ATM ], true ), 'order' => $order, 'provider_id' => 'ys_newebpay' ];
		}
		YSEcommerce::$rows = [
			'ys_provider_ys_newebpay_enabled' => '1', 'ys_capability_ys_newebpay_payment_enabled' => '1', 'ys_ec_newebpay_enabled' => '1', 'ys_ec_newebpay_test_mode' => '1',
			'ys_ec_newebpay_merchant_id' => 'MS1', 'ys_ec_newebpay_hash_key' => str_repeat( 'k', 32 ), 'ys_ec_newebpay_hash_iv' => str_repeat( 'v', 16 ), 'ys_methods_payment_state' => (string) json_encode( $state ),
		] + ( null === $list ? [] : [ 'gateway_enabled_list' => (string) json_encode( $list ) ] );
	};
	/** 換一次頁：重新登記付款方式（各頁面的請求都從這裡開始）。 */
	$request = static function (): void {
		( new ReflectionProperty( Registry::class, 'gateways' ) )->setValue( null, [] );
		( new ReflectionClass( Plugin::class ) )->newInstanceWithoutConstructor()->register_gateways();
	};
	/** 「金流設置」那一列：在不在、按不按得動、顯示開還是關、說明、連結；最後是新結帳與重新付款列不列。 */
	$row = static function ( string $id ) use ( $request, $status ): array {
		$request();
		$gateway = Registry::get( $id );
		$data    = [ 'billing_country' => 'TW', 'cart_items' => [], 'total' => 600.0, 'order_total' => 600.0 ];
		$setup   = null === $gateway ? [] : $status->invoke( null, $id, $gateway, YSEcommerce::get_instance() );
		return [
			'row' => null === $gateway ? 'missing' : ( $setup['enabled'] ? 'open' : 'locked' ),
			'on'  => MethodSwitch::in_list( MethodSwitch::checkout_list( YSEcommerce::get_instance() ), $id ),
			'why' => null === $gateway || $setup['enabled'] ? '' : $gateway->get_description(),
			'url' => $setup['setup_url'] ?? '',
			'pay' => [ isset( Registry::get_available( $data, true )[ $id ] ), isset( Registry::get_available( $data, false, repay_original_gateway_id: '' )[ $id ] ) ],
		];
	};
	/** 在「金流設置」按那一列的開關：同時寫結帳清單與這一種方式自己的開關。 */
	$press = static function ( string $id, bool $on ): void {
		$list = MethodSwitch::checkout_list( YSEcommerce::get_instance() ) ?? array_keys( Registry::get_all() );
		$list = $on ? array_values( array_unique( [ ...$list, $id ] ) ) : array_values( array_diff( $list, [ $id ] ) );
		YSEcommerce::$rows['gateway_enabled_list'] = (string) json_encode( $list );
		State::set_provider_methods_enabled( 'payment', 'ys_newebpay', [ $id => $on ] );
	};
	/** 在藍新設定頁的分頁上改一個開關，按儲存。 */
	$save = static function ( string $tab, string $alias, bool $on ): void {
		$settings = Settings::get_settings_for_render();
		$_POST    = [ 'ys_ec_newebpay_tab' => $tab, Settings::PAYMENT_SNAPSHOT_FIELD => $settings['payment_snapshot'] ];
		foreach ( array_keys( Settings::PAYMENT_METHOD_IDS ) as $key ) {
			if ( $key === $alias ? $on : '1' === (string) $settings[ $key ] ) {
				$_POST[ Settings::SETTING_KEYS[ $key ] ] = '1';
			}
		}
		try {
			Settings::handle_save();
		} catch ( RowRedirect $redirect ) {
			if ( ! str_contains( $redirect->getMessage(), 'saved=1' ) ) {
				throw new RuntimeException( 'not saved: ' . $redirect->getMessage() );
			}
		}
	};
	$checked = static fn ( string $alias ): bool => '1' === (string) Settings::get_settings_for_render()[ $alias ];
	$open    = [ 'row' => 'open', 'on' => true, 'why' => '', 'url' => '', 'pay' => [ true, true ] ];
	$closed  = [ 'row' => 'open', 'on' => false, 'why' => '', 'url' => '', 'pay' => [ false, false ] ];
	$full    = [ 'ys_ec_cod', CREDIT, INSTALLMENT, ATM ];
	echo 'MODE core=' . YS_ECOMMERCE_VERSION . ' setup_link=' . ( $links ? 'yes' : 'no' ) . "\n";

	// ---- S0
	$reset( $full );
	$got = array_map( $row, [ CREDIT, INSTALLMENT, ATM ] );
	$check( [ $open, $open, $open ] === $got, 'S0 開著的三種：那一列開著，新結帳與重新付款都列', $got );

	// ---- S1
	foreach ( [ CREDIT => 'credit_enabled', ATM => 'atm_enabled' ] as $id => $alias ) {
		$reset( $full );
		$request();
		$press( $id, false );
		$off     = $row( $id );
		$off_box = $checked( $alias );
		$press( $id, true );
		$on = $row( $id );
		$check( $closed === $off && ! $off_box && $open === $on && $checked( $alias ), "S1 {$id}：在「金流設置」關掉，那一列還在、按得回來；關著時結帳與重新付款都不列，藍新設定頁也顯示關著", [ $off, $off_box, $on ] );
	}

	// ---- S2
	foreach ( [ [ CREDIT, 'payment', 'credit_enabled' ], [ ATM, 'payment', 'atm_enabled' ], [ INSTALLMENT, 'installment', 'inst_enabled' ] ] as [ $id, $tab, $alias ] ) {
		$reset( $full );
		$request();
		$save( $tab, $alias, false );
		$off   = $row( $id );
		$other = array_map( $row, array_values( array_diff( [ CREDIT, INSTALLMENT, ATM ], [ $id ] ) ) );
		$press( $id, true );
		$on = $row( $id );
		$check( $closed === $off && [ $open, $open ] === $other && $open === $on && $checked( $alias ), "S2 {$id}：在藍新設定頁關掉，「金流設置」那一列跟著關、直接按就打開；另外兩種不變", [ $off, $other, $on ] );
	}

	// ---- S3
	foreach ( [ [ CREDIT, 'payment', 'credit_enabled', '金流方式' ], [ INSTALLMENT, 'installment', 'inst_enabled', '分期設定' ] ] as [ $id, $tab, $alias, $name ] ) {
		$reset( null );
		$request();
		$save( $tab, $alias, false );
		$off = $row( $id );
		$url = SETTINGS_AT . $tab . '#' . Settings::SETTING_KEYS[ $alias ];
		$save( $tab, $alias, true );
		$on = $row( $id );
		$check( [ 'row' => 'locked', 'on' => true, 'why' => "在藍新設定的「{$name}」分頁關閉了，請到那裡打開。", 'url' => $links ? $url : '', 'pay' => [ false, false ] ] === $off && $open === $on,
			"S3 {$id}：結帳清單沒有存過，在藍新設定頁關掉的那一列鎖住，寫明到哪裡打開、附連結；打開後照常", [ $off, $on ] );
	}
	// 開關的 id 等於設定鍵，由 v30000_unify_a10_admin_contract.php 用真的後台元件畫出來核對；這裡只核對兩個開關都走同一個寫法。
	$template = (string) file_get_contents( $root . '/templates/admin/gateways/newebpay-settings-kh.php' );
	$check( str_contains( $template, "'for' => \$name" ) && str_contains( $template, '$field( $keys[ $alias ], $label, [ \'type\' => \'toggle\'' ) && 1 === preg_match( "/\\\$toggle\\(\\s*'inst_enabled'/", $template ), 'S3 連結的位置就是藍新設定頁上那個開關的 id' );

	// ---- S4
	$reset( $full );
	YSEcommerce::$rows['ys_provider_ys_newebpay_enabled'] = '0';
	$got    = array_map( $row, [ CREDIT, INSTALLMENT, ATM ] );
	$locked = [ 'row' => 'locked', 'on' => true, 'why' => '供應商已關閉，只用來處理先前訂單的退款。', 'url' => $links ? PROVIDERS : '', 'pay' => [ false, false ] ];
	$check( [ $locked, $locked ] === [ $got[0], $got[1] ] && 'missing' === $got[2]['row'] && [ false, false ] === $got[2]['pay'], 'S4 供應商關著：能線上退款的留著、鎖住；不能線上退款的不登記；結帳都不列', $got );

	echo "RESULT pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
