<?php
/**
 * 1.1.6：藍新超商取貨的最高金額與最高重量，可以在藍新設定頁的「物流方式」分頁各自設定。
 *
 * 真的：YS CART 的 YSShippingRegistry、YSCheckoutAvailabilityService、YSCheckoutValidationService 與後台元件，
 * 外掛的五種運送方式、YSNewebpaySettings::handle_save()／render_page() 與新舊兩份樣板。
 * 替身：設定表、供應商開關、商品、商品重量、其他限制規則。
 *
 *   L 結帳頁、訂閱、送出驗證都照同一個上限；沒有設定時照原本的 20000 元與 10／5 公斤。
 *   S 存檔：沒有動的不寫；超出範圍的那一格不存、其他照存；清空就回到原本的上限。
 *   F 兩份樣板的欄位、目前的上限、範圍、單位，沒有存的那一格下面的原因，以及儲存鈕的位置。
 *
 * 用法：php -n … tests/regression/v1160_shipping_limits_behavior.php --core=<YS CART 根目錄> [--root=<外掛根目錄>]
 * 沒給 --core 時印 SKIP 並以 0 結束。
 */

declare( strict_types = 1 );

namespace {
	$opts = getopt( '', [ 'core:', 'root:' ] );
	$core = is_string( $opts['core'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['core'] ), '/' ) : '';
	$root = is_string( $opts['root'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['root'] ), '/' ) : str_replace( '\\', '/', dirname( __DIR__, 2 ) );
	if ( '' === $core ) {
		echo "SKIP v1160 shipping limits: --core not given\n";
		exit( 0 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_CART_NEWEBPAY_DIR', $root . '/' );
	define( 'YS_CART_NEWEBPAY_VERSION', 'fixture' );
	define( 'YS_CART_NEWEBPAY_BASENAME', 'ys-cart-newebpay/ys-cart-newebpay.php' );

	final class Shop {
		/** @var array<string,string> 設定表 */
		public static array $settings = [];
		/** @var list<string> 寫過的設定 */
		public static array $writes = [];
		public static bool $kh      = false;
		public static bool $refuse  = false;
	}
	final class ShopRedirect extends RuntimeException {}

	function __( $text, $domain = 'default' ): string { return (string) $text; }
	function esc_html( $v ): string { return htmlspecialchars( (string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
	function esc_attr( $v ): string { return esc_html( $v ); }
	function esc_url( $v ): string { return esc_html( $v ); }
	function esc_url_raw( $v ): string { return (string) $v; }
	function esc_html__( $v, $domain = '' ): string { return esc_html( $v ); }
	function esc_attr__( $v, $domain = '' ): string { return esc_attr( $v ); }
	function esc_html_e( $v, $domain = '' ): void { echo esc_html( $v ); }
	function esc_attr_e( $v, $domain = '' ): void { echo esc_attr( $v ); }
	function wp_unslash( mixed $value ): mixed { return is_string( $value ) ? stripslashes( $value ) : $value; }
	function sanitize_text_field( mixed $value ): string { return is_scalar( $value ) ? trim( strip_tags( (string) $value ) ) : ''; }
	function sanitize_key( mixed $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
	function sanitize_html_class( mixed $value ): string { return preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $value ); }
	function sanitize_email( mixed $value ): string { return is_scalar( $value ) ? trim( (string) $value ) : ''; }
	function is_email( mixed $email ): string|false { return is_string( $email ) && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function number_format_i18n( $value, $decimals = 0 ): string { return number_format( (float) $value, (int) $decimals ); }
	function wp_kses_post( $value ): string { return (string) $value; }
	function checked( $actual, $expected = true, $echo = true ): string {
		$r = (string) $actual === (string) $expected ? " checked='checked'" : '';
		if ( $echo ) { echo $r; }
		return $r;
	}
	function current_user_can( $cap ): bool { return true; }
	function is_user_logged_in(): bool { return true; }
	function get_current_user_id(): int { return 516; }
	function get_option( string $name, mixed $default = false ): mixed { return $default; }
	function get_transient( string $name ): mixed { return false; }
	function check_admin_referer( $action ): void {}
	function wp_nonce_field( $action ): void { echo '<input type="hidden" name="_wpnonce" value="fixture">'; }
	function wp_die( $message = '', $title = '', $args = [] ): void { throw new LogicException( 'wp_die: ' . $message ); }
	function admin_url( string $path = '' ): string { return 'https://shop.example/wp-admin/' . $path; }
	function rest_url( string $path = '' ): string { return 'https://shop.example/wp-json/' . $path; }
	function home_url( string $path = '' ): string { return 'https://shop.example/' . ltrim( $path, '/' ); }
	function wp_parse_url( $url, $part = -1 ): mixed { return parse_url( (string) $url, $part ); }
	function wp_get_referer(): string { return 'https://shop.example/wp-admin/admin.php?page=ys-provider-newebpay&tab=shipping&saved=1&ys_newebpay_limit_errors=old'; }
	function wp_safe_redirect( string $url ): bool { throw new ShopRedirect( $url ); }
	function add_query_arg( mixed $key, mixed $value = null, mixed $url = null ): string {
		$args = is_array( $key ) ? $key : [ $key => $value ];
		$base = (string) ( is_array( $key ) ? $value : $url );
		parse_str( (string) parse_url( $base, PHP_URL_QUERY ), $query );
		$query = array_filter( array_replace( $query, $args ), static fn ( mixed $v ): bool => false !== $v );
		return preg_replace( '/\?.*$/', '', $base ) . '?' . http_build_query( $query );
	}
	function add_action( ...$args ): bool { return true; }
	function add_filter( ...$args ): bool { return true; }
	function do_action( string $tag, mixed ...$args ): void {}
	function apply_filters( string $tag, mixed $value, mixed ...$args ): mixed { return $value; }

	// 運送方式的上限直接查設定表；和 YS CART 的設定讀寫用同一份資料。
	$GLOBALS['wpdb'] = new class() {
		public string $prefix     = 'wp_';
		public string $last_error = '';
		public function prepare( string $sql, mixed ...$args ): string { return vsprintf( str_replace( '%s', "'%s'", $sql ), $args ); }
		public function get_var( string $sql ): ?string { return 1 === preg_match( "/FROM wp_ys_ec_settings WHERE setting_key = '([^']+)'/", $sql, $m ) ? ( Shop::$settings[ $m[1] ] ?? null ) : null; }
	};
}

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		private static ?self $instance = null;
		public static function get_instance(): self { return self::$instance ??= new self(); }
		public function get_setting( string $key, mixed $default = '' ): mixed { return \Shop::$settings[ $key ] ?? $default; }
		public function update_setting( string $key, mixed $value ): bool {
			\Shop::$settings[ $key ] = (string) $value;
			\Shop::$writes[]         = $key;
			return true;
		}
		public function read_checkout_payment_list_setting(): array { return [ 'status' => 'missing', 'value' => null ]; }
	}
}
namespace YangSheep\Ecommerce\Admin {
	final class YSAdminAssets {
		public static function is_rebuilt_request(): bool { return \Shop::$kh; }
	}
	final class YSAdminApp {
		/** @var array<string,mixed> 頁首的選項 */
		public static array $options = [];
		public static function open( string $title, string $crumb = '', array $actions = [], string $subtitle = '', array $options = [] ): void {
			self::$options = $options;
			echo '<div id="ysca-admin">';
		}
		public static function close(): void { echo '</div>'; }
	}
}
namespace YangSheep\Ecommerce\Core\Provider {
	/** 五種運送方式都開著；存檔只看有沒有回成功。 */
	final class YSProviderLifecycleState {
		public static function truthy( mixed $value ): bool { return (bool) $value; }
		public static function is_provider_enabled( string $provider, array $manifest = [], bool $fresh = false ): bool { return true; }
		public static function is_method_enabled( string $type, string $id, array $manifest = [] ): bool { return true; }
		public static function get_methods_state( string $domain, bool $fresh = false ): array {
			return array_fill_keys( [ 'ys_ec_newebpay_ship_711_c2c', 'ys_ec_newebpay_ship_family_c2c', 'ys_ec_newebpay_ship_hilife_c2c', 'ys_ec_newebpay_ship_ok_c2c', 'ys_ec_newebpay_ship_711_b2c' ], [ 'enabled' => true ] );
		}
		public static function set_provider_methods_enabled( string $domain, string $provider, array $methods ): bool { return ! \Shop::$refuse; }
		public static function sort_methods( string $type, array $methods ): array { return $methods; }
	}
}
namespace YangSheep\Ecommerce\Settings {
	final class YSSettingsRepository {
		public static function get( string $key, mixed $default = null ): mixed { return $default; }
	}
}
namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function __callStatic( string $level, array $args ): void {}
	}
}
namespace YangSheep\Ecommerce\Models {
	final class YSProduct {
		public static function find( int $id ): ?object { return (object) [ 'id' => $id, 'is_virtual' => '0', 'allowed_shipping_methods' => null ]; }
	}
}
namespace YangSheep\Ecommerce\Services\Checkout {
	final class YSTemperatureLayerAvailabilityContext {
		public static function for_selection( ?string $partition_key, bool $requires_shipping, mixed $policy = null, mixed $authority = null ): ?self { return null; }
	}
	/** 單件重量照這一列的 kg；YS CART 會另外查商品，這裡直接給。 */
	final class YSCheckoutFulfillmentService {
		public static function prepare_item_snapshots( array $items, callable $product, callable $variant ): ?array {
			return array_map( static fn ( array $item ): array => [ 'unit_weight_kg' => isset( $item['kg'] ) ? (string) $item['kg'] : null ], array_values( $items ) );
		}
	}
}
namespace YangSheep\Ecommerce\Shipping\Pickup {
	final class YSPickupCheckout {
		public static function is_pickup_method( string $id ): bool { return false; }
		public static function frontend_payload(): array { return []; }
		public static function validate( array $data ): array { return []; }
	}
}
namespace YangSheep\Ecommerce\Handlers {
	final class YSRestrictionEngine {
		public static function is_available( string $type, string $id, array $items, string $country, float $total ): bool { return true; }
	}
	final class YSCheckoutHandler {
		public static function calculate_order_totals_public( array $cart_items, array $data, string $coupon_code = '', ?array $partition = null ): array {
			return [ 'subtotal' => 0.0, 'shipping_total' => 0.0, 'coupon_discount' => 0.0, 'credit_used' => 0.0, 'discount_total' => 0.0, 'total' => 100.0 ];
		}
		public static function cart_has_subscription( array $cart_items ): bool { return false; }
		public static function is_cart_all_virtual( array $cart_items ): bool { return false; }
		public static function is_cvs_shipping( string $method ): bool { return true; }
		public static function is_pickup_shipping( string $method ): bool { return false; }
		public static function is_zero_payment_order( float $order_total, array $cart_items ): bool { return false; }
	}
}

namespace {
	use YangSheep\Ecommerce\Services\Checkout\YSCheckoutAvailabilityService as Availability;
	use YangSheep\Ecommerce\Services\Checkout\YSCheckoutValidationService as Validation;
	use YangSheep\Ecommerce\Shipping\YSShippingRegistry as Registry;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings as Settings;

	require_once $core . '/tests/Support/src-autoload.php';
	foreach ( [ 'Core/Provider/YSProviderLifecycleRegistry', 'Gateways/YSGatewayInterface', 'Shipping/YSShippingMethodId', 'Shipping/YSShippingInterface', 'Shipping/YSShippingRegistry', 'Services/Checkout/YSCheckoutAvailabilityService', 'Gateways/YSGatewayRegistry', 'Services/Checkout/YSCheckoutOrderService', 'Utils/YSUtf8', 'Utils/YSValidator', 'Services/Checkout/YSCheckoutValidationService', 'Utils/YSPriceHelper', 'Admin/Ui/YSAdminUi', 'Admin/Partials/YSAdminNoticePartial', 'Admin/Partials/YSAdminTextPartial' ] as $file ) {
		if ( is_file( $core . '/src/' . $file . '.php' ) ) {
			require_once $core . '/src/' . $file . '.php';
		}
	}
	spl_autoload_register( static function ( string $name ) use ( $root ): void {
		$prefix = 'YangSheep\\YSCartNewebpay\\';
		$file   = $root . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
		if ( str_starts_with( $name, $prefix ) && is_file( $file ) ) {
			require_once $file;
		}
	} );

	const SEVEN  = 'ys_ec_newebpay_ship_711_c2c';
	const FAMILY = 'ys_ec_newebpay_ship_family_c2c';
	const HILIFE = 'ys_ec_newebpay_ship_hilife_c2c';
	const OK     = 'ys_ec_newebpay_ship_ok_c2c';
	const BULK   = 'ys_ec_newebpay_ship_711_b2c';
	const ALL    = [ SEVEN, FAMILY, HILIFE, OK, BULK ];
	$base = [ 'ys_ec_newebpay_enabled' => '1', 'ys_ec_newebpay_merchant_id' => 'MS1', 'ys_ec_newebpay_hash_key' => 'k', 'ys_ec_newebpay_hash_iv' => 'v' ];
	$name = static fn ( string $id, string $limit ): string => 'shipping_' . $id . '_' . $limit;

	foreach ( [ 'YSNewebpayShipping711C2C', 'YSNewebpayShippingFamilyC2C', 'YSNewebpayShippingHilifeC2C', 'YSNewebpayShippingOkC2C', 'YSNewebpayShipping711B2C' ] as $class ) {
		$class = 'YangSheep\\YSCartNewebpay\\Shipping\\Newebpay\\' . $class;
		Registry::register( new $class() );
	}

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' ' . json_encode( $diag, JSON_UNESCAPED_UNICODE ) ) . "\n";
	};
	$saved = static function ( array $limits ) use ( $base ): void {
		Shop::$settings = $base + $limits;
		Shop::$writes   = [];
	};
	$cart = static fn ( float $price, float $kg = 0.0, int $qty = 1 ): array => [ 'line' => [ 'product_id' => 51, 'qty' => $qty, 'price' => $price, 'requires_shipping' => true ] + ( $kg > 0 ? [ 'kg' => $kg ] : [] ) ];
	/** 送出時有沒有被運送方式擋下來（一種都不能選時，YS CART 回的是另一句）。 */
	$submit = static fn ( string $id, array $items ): bool => [] === array_filter( Validation::validate_fields( [
		'billing_name' => '王小明', 'billing_phone' => '0912345678', 'billing_email' => 'buyer@example.test', 'billing_country' => 'TW', 'shipping_method' => $id, 'payment_method' => '',
		'same_as_recipient' => '1', 'cvs_store_id' => '991182', 'cvs_store_name' => '測試門市', 'billing_city' => '臺北市', 'billing_district' => '中正區', 'billing_postcode' => '100', 'billing_address' => '重慶南路一段 122 號',
	], false, $items, '' ), static fn ( string $error ): bool => 1 === preg_match( '/運送|配送|物流/u', $error ) );
	/** 結帳頁、不算新訂單的清單、試算（直接問清單）、訂閱、送出驗證：五個地方的答案要一樣；一樣時回那一份清單，不一樣時把五個都回出來。 */
	$listed = static function ( array $items ) use ( $submit ): array {
		$subtotal = 0.0;
		foreach ( $items as $item ) {
			$subtotal += $item['price'] * $item['qty'];
		}
		$data    = [ 'billing_country' => 'TW', 'cart_items' => Availability::with_server_weight_authority( $items ), 'order_total' => $subtotal ];
		$answers = [
			'checkout'     => array_keys( Availability::get_available_shipping_methods( 'TW', $items, $subtotal ) ),
			'existing'     => array_keys( Availability::get_available_shipping_methods( 'TW', $items, $subtotal, null, false ) ),
			'quote'        => array_keys( Registry::get_available( $data ) ),
			'subscription' => array_keys( Registry::get_available_for_subscription_profile( $data, null ) ),
			'submit'       => array_values( array_filter( ALL, static fn ( string $id ): bool => $submit( $id, $items ) ) ),
		];
		return 1 === count( array_unique( array_map( 'json_encode', $answers ) ) ) ? $answers['checkout'] : $answers;
	};

	preg_match( "/define\( 'YS_ECOMMERCE_VERSION', '([^']+)' \)/", (string) file_get_contents( $core . '/ys-cart.php' ), $version );
	echo 'MODE core=' . ( $version[1] ?? '?' ) . "\n";

	// ---- L
	$saved( [] );
	$got = [ $listed( $cart( 20000.0 ) ), $listed( $cart( 20001.0 ) ), $listed( $cart( 10000.0, 0.0, 2 ) ) ];
	$check( [ ALL, [], ALL ] === $got, 'L1 沒有設定：20000 元以內五種都出現，超過就都不出現', $got );
	$got = [ $listed( $cart( 100.0, 5.0 ) ), $listed( $cart( 100.0, 2.6, 2 ) ), $listed( $cart( 100.0, 5.0, 2 ) ), $listed( $cart( 100.0, 10.5 ) ) ];
	$check( [ ALL, [ SEVEN, BULK ], [ SEVEN, BULK ], [] ] === $got, 'L1 沒有設定：7-ELEVEN 到 10 公斤，其他三種到 5 公斤', $got );

	$saved( [ $name( SEVEN, 'max_amount' ) => '5000', $name( BULK, 'max_amount' ) => '8000' ] );
	$got = [ $listed( $cart( 5000.0 ) ), $listed( $cart( 5001.0 ) ), $listed( $cart( 8001.0 ) ) ];
	$check( [ ALL, [ FAMILY, HILIFE, OK, BULK ], [ FAMILY, HILIFE, OK ] ] === $got, 'L2 金額上限每一種各自算，7-ELEVEN 的 C2C 與 B2C 也分開', $got );

	$saved( [ $name( SEVEN, 'max_weight' ) => '4.5', $name( FAMILY, 'max_weight' ) => '8', $name( OK, 'max_weight' ) => '0' ] );
	$got = [ $listed( $cart( 100.0, 4.5 ) ), $listed( $cart( 100.0, 8.0 ) ), $listed( $cart( 100.0, 60.0 ) ) ];
	$check( [ ALL, [ FAMILY, OK, BULK ], [ OK ] ] === $got, 'L3 重量上限每一種各自算，可以有小數；0 是不限制', $got );

	foreach ( [ '空白' => [ '', '' ], '文字' => [ 'abc', 'abc' ], '負數' => [ '-1', '-1' ] ] as $kind => [ $amount, $weight ] ) {
		$saved( [ $name( FAMILY, 'max_amount' ) => $amount, $name( FAMILY, 'max_weight' ) => $weight ] );
		$got = [ $listed( $cart( 20000.0, 5.0 ) ), in_array( FAMILY, $listed( $cart( 20001.0 ) ), true ), in_array( FAMILY, $listed( $cart( 100.0, 5.1 ) ), true ) ];
		$check( [ ALL, false, false ] === $got, "L4 存的是{$kind}：照原本的上限", $got );
	}
	$saved( [ $name( FAMILY, 'max_amount' ) => '30000', $name( HILIFE, 'max_amount' ) => '0' ] );
	$got = [ $listed( $cart( 20000.0 ) ), $listed( $cart( 20001.0 ) ) ];
	$check( [ ALL, [] ] === $got, 'L4 存的金額超過 20000 或是 0：藍新不收，照 20000 元', $got );

	// ---- S
	/** 送出「物流方式」分頁；$typed 是店家改過的格子，其他格照畫面上的值送。回傳 [ 帶回去的網址參數, 寫了哪些設定 ]。 */
	$save = static function ( array $typed = [], array $drop = [], string $tab = 'shipping' ) use ( $name ): array {
		$_POST = [ 'ys_ec_newebpay_tab' => $tab, 'ys_ec_newebpay_shipping_snapshot' => implode( ',', ALL ), 'ys_ec_newebpay_payment_snapshot' => '' ];
		foreach ( ALL as $id ) {
			$_POST[ $name( $id, 'enabled' ) ]    = '1';
			$_POST[ $name( $id, 'max_amount' ) ] = Shop::$settings[ $name( $id, 'max_amount' ) ] ?? '20000';
			$_POST[ $name( $id, 'max_weight' ) ] = Shop::$settings[ $name( $id, 'max_weight' ) ] ?? ( in_array( $id, [ SEVEN, BULK ], true ) ? '10' : '5' );
		}
		$_POST = array_diff_key( array_replace( $_POST, $typed ), array_flip( $drop ) );
		$query = [];
		try {
			Settings::handle_save();
		} catch ( ShopRedirect $redirect ) {
			parse_str( (string) parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $query );
		}
		return [ array_diff_key( $query, [ 'page' => 1 ] ), Shop::$writes ];
	};
	$done = [ 'tab' => 'shipping', 'saved' => '1' ];

	$saved( [] );
	$got = $save();
	$check( [ $done, [] ] === $got, 'S1 沒有改上限就按儲存：不寫任何上限，網址上一次的錯誤也拿掉', $got );

	$got = $save( [ $name( SEVEN, 'max_amount' ) => ' 8000 ', $name( SEVEN, 'max_weight' ) => '4.50', $name( OK, 'max_weight' ) => '0', $name( BULK, 'max_amount' ) => '1' ] );
	$check( [ $done, [ $name( SEVEN, 'max_amount' ), $name( SEVEN, 'max_weight' ), $name( OK, 'max_weight' ), $name( BULK, 'max_amount' ) ] ] === $got
		&& [ '8000', '4.5', '0', '1' ] === [ Shop::$settings[ $name( SEVEN, 'max_amount' ) ] ?? null, Shop::$settings[ $name( SEVEN, 'max_weight' ) ] ?? null, Shop::$settings[ $name( OK, 'max_weight' ) ] ?? null, Shop::$settings[ $name( BULK, 'max_amount' ) ] ?? null ],
		'S2 改了哪幾格就存哪幾格', [ $got, Shop::$settings ] );
	$got = [ $listed( $cart( 8000.0, 4.0 ) ), $listed( $cart( 8001.0 ) ) ];
	$check( [ [ SEVEN, FAMILY, HILIFE, OK ], [ FAMILY, HILIFE, OK ] ] === $got, 'S2 存好之後結帳馬上照新的上限', $got );

	$bad = [
		[ 'max_amount', [ '0', '20001', '-5', '1.5', '1e3', '八千' ] ],
		[ 'max_weight', [ '-1', '100.01', '1.234', '5kg', '1e1' ] ],
	];
	foreach ( $bad as [ $limit, $values ] ) {
		$got = [];
		foreach ( $values as $value ) {
			$saved( [ $name( FAMILY, $limit ) => '3' ] );
			[ $query, $writes ] = $save( [ $name( FAMILY, $limit ) => $value, $name( SEVEN, 'max_amount' ) => '700' ] );
			if ( $done + [ 'ys_newebpay_limit_errors' => $name( FAMILY, $limit ) ] !== $query || [ $name( SEVEN, 'max_amount' ) ] !== $writes || '3' !== Shop::$settings[ $name( FAMILY, $limit ) ] ) {
				$got[ $value ] = [ $query, $writes ];
			}
		}
		$check( [] === $got, "S3 {$limit} 超出範圍的那一格不存、保留原本的值，其他格照存", $got );
	}
	$saved( [] );
	[ $query ] = $save( [ $name( SEVEN, 'max_amount' ) => '0', $name( BULK, 'max_weight' ) => '101' ] );
	$check( $name( SEVEN, 'max_amount' ) . ',' . $name( BULK, 'max_weight' ) === ( $query['ys_newebpay_limit_errors'] ?? null ), 'S3 兩格都超出範圍：兩格都記下來', $query );

	$saved( [ $name( SEVEN, 'max_amount' ) => '8000', $name( FAMILY, 'max_weight' ) => '3' ] );
	$got = $save( [ $name( SEVEN, 'max_amount' ) => '', $name( FAMILY, 'max_weight' ) => ' ' ] );
	$check( [ $done, [ $name( SEVEN, 'max_amount' ), $name( FAMILY, 'max_weight' ) ] ] === $got && [ ALL, ALL ] === [ $listed( $cart( 20000.0 ) ), $listed( $cart( 100.0, 5.0 ) ) ], 'S4 清空那一格：回到原本的上限', [ $got, Shop::$settings ] );

	$saved( [ $name( SEVEN, 'max_amount' ) => '8000' ] );
	$got = $save( [ $name( SEVEN, 'max_amount' ) => [ '1' ] ], [ $name( FAMILY, 'max_amount' ), $name( FAMILY, 'max_weight' ) ] );
	$check( [ $done, [] ] === $got, 'S5 沒有送來、或不是文字的格子不動', $got );
	Shop::$refuse = true;
	$got          = $save( [ $name( SEVEN, 'max_amount' ) => '9000' ], [ $name( OK, 'enabled' ) ] );
	Shop::$refuse = false;
	$check( [ [ 'tab' => 'shipping', 'saved' => '0' ], [] ] === $got, 'S6 開關沒有存成：上限也不存，畫面寫沒有存', $got );
	$got = $save( [ $name( SEVEN, 'max_amount' ) => '9000' ], [], 'log' );
	$check( ! in_array( $name( SEVEN, 'max_amount' ), $got[1], true ), 'S7 在別的分頁儲存不動上限', $got );

	// ---- F
	$dom = static function ( bool $kh, array $get = [] ): DOMXPath {
		Shop::$kh = $kh;
		$_GET     = $get + [ 'page' => 'ys-provider-newebpay', 'tab' => 'shipping' ];
		ob_start();
		Settings::render_page();
		$document = new DOMDocument();
		libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="UTF-8">' . ob_get_clean() );
		return new DOMXPath( $document );
	};
	$text = static fn ( ?DOMNode $node ): string => null === $node ? '' : trim( (string) preg_replace( '/\s+/u', ' ', $node->textContent ) );
	foreach ( [ '新版後台' => true, '舊版後台' => false ] as $page => $kh ) {
		$saved( [ $name( SEVEN, 'max_amount' ) => '8000', $name( FAMILY, 'max_weight' ) => '0', $name( OK, 'max_amount' ) => 'abc' ] );
		$x   = $dom( $kh );
		$got = [];
		foreach ( $x->query( '//form//input[contains(@name,"_max_")]' ) as $input ) {
			$got[ $input->getAttribute( 'name' ) ] = [ $input->getAttribute( 'type' ), $input->getAttribute( 'value' ), $input->getAttribute( 'min' ), $input->getAttribute( 'max' ), $input->getAttribute( 'step' ) ];
		}
		$want = [];
		foreach ( ALL as $id ) {
			$want[ $name( $id, 'max_amount' ) ] = [ 'number', SEVEN === $id ? '8000' : '20000', '1', '20000', '1' ];
			$want[ $name( $id, 'max_weight' ) ] = [ 'number', [ SEVEN => '10', BULK => '10', FAMILY => '0' ][ $id ] ?? '5', '0', '100', 'any' ];
		}
		$check( $want === $got, "F1 {$page}：每一種兩格，顯示現在的上限", $got );

		$labels = [];
		foreach ( array_keys( $want ) as $field ) {
			$labels[] = $text( $x->query( '//label[@for="' . $field . '"]' )->item( 0 ) );
		}
		$spoken = [];
		foreach ( $x->query( '//form//input[contains(@name,"_max_")]' ) as $input ) {
			$spoken[] = $input->getAttribute( 'aria-label' );
		}
		$check( 10 === count( array_filter( $labels, static fn ( string $l ): bool => str_starts_with( $l, '最高金額' ) || str_starts_with( $l, '最高重量' ) ) ) && 10 === count( array_unique( $spoken ) ) && '7-ELEVEN C2C 超商取貨最高金額' === ( $spoken[0] ?? '' ),
			"F2 {$page}：欄名看得到，報讀時分得出是哪一種", [ $labels, $spoken ] );

		$form = $text( $x->query( '//form' )->item( 0 ) );
		$check( str_contains( $form, '商品小計或總重量超過上限，結帳頁就不會出現那一種超商取貨。重量填 0 是不限制。訂閱每一期扣款前也照這個上限，超過時那一期不會扣款。' ) && 5 <= substr_count( $form, '公斤' ) && 5 <= substr_count( $form, 'NT$' ) && 0 === $x->query( '//*[@role="alert"]' )->length, "F3 {$page}：寫出超過上限會怎樣，有單位，平常沒有紅字", $form );

		$errors = $name( FAMILY, 'max_amount' ) . ',' . $name( BULK, 'max_weight' );
		$x      = $dom( $kh, [ 'saved' => '1', 'ys_newebpay_limit_errors' => $errors . ',shipping_x_max_amount,<b>' ] );
		$alerts = [];
		foreach ( $x->query( '//form//*[@role="alert" or contains(@class,"invalid-feedback")]' ) as $node ) {
			$alerts[] = $text( $node );
		}
		$check( [ '這一格沒有儲存。請填 1 到 20000 的整數。', '這一格沒有儲存。請填 0 到 100 的數字，最多兩位小數。' ] === $alerts, "F4 {$page}：沒有存的那幾格下面寫原因", $alerts );
		$whole = $text( $x->document->documentElement );
		$check( str_contains( $whole, '其他設定已儲存。寫著紅字的那幾格沒有儲存，請改好再按一次「儲存設定」。' ) && ! str_contains( $whole, '設定已儲存。 ' ) && ! str_contains( $whole, 'shipping_x' ), "F5 {$page}：最上面寫其他設定已儲存，不會說全部存好了", mb_substr( $whole, 0, 200 ) );

		$x = $dom( $kh, [ 'tab' => 'payment', 'saved' => '1', 'ys_newebpay_limit_errors' => $errors ] );
		$check( 0 === $x->query( '//form//*[@role="alert"]' )->length && 0 === $x->query( '//input[contains(@name,"_max_")]' )->length, "F6 {$page}：別的分頁不受影響" );

		$head   = \YangSheep\Ecommerce\Admin\YSAdminApp::$options;
		$id     = $x->query( '//form' )->item( 0 )->getAttribute( 'id' );
		$inside = $x->query( '//form//button[@type="submit"]|//form//input[@type="submit"]' )->length;
		$rows   = $kh && \YangSheep\Ecommerce\Admin\Ui\YSAdminUi::supports( 'layout.field_rows' );
		$check( $rows ? 0 === $inside && '' !== $id && [ 'save' => [ 'form' => $id, 'label' => '儲存設定', 'unsaved' => true ] ] === $head : 1 === $inside && [] === $head,
			"F7 {$page}：儲存鈕只有一顆，" . ( $rows ? '在頁首、送出的是這張表單' : '照舊在表單最下面' ), [ $id, $inside, $head ] );
	}

	echo "RESULT pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
