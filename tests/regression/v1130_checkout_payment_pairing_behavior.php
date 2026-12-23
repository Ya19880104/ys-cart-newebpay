<?php
/**
 * 1.1.3：選了藍新超商取貨，結帳只列配得上的付款方式（藍新的，加上有勾選的貨到付款）；配不上的物流方式不列，應付 0 元的送出時擋。
 *
 * 真的：YS CART 的 YSCheckoutAvailabilityService、YSCheckoutValidationService::validate_fields()、YSGatewayRegistry、YSCheckoutOrderService，
 * 外掛的 YSNewebpayCheckoutPairing（照 Plugin::init() 掛，參數個數也一樣）。
 * 替身：設定、金額模型（小計加運費減折抵）、運送方式與付款方式。apply_filters() 替身照 WordPress 依註冊的參數個數截斷。
 *
 *   P1 換運送方式，付款方式跟著收放；貨到付款有勾這一種才留。P2 只移除、不加回。P3 重新付款的清單、送出驗證同一套。
 *   P4 一個付款方式都不剩的物流方式不列；貨到付款有勾的照列。P5 列付款方式時會再列運送方式：不會一直繞。
 *   P6 商品與運費都是 0 元的不列；折抵成 0 元的送出時擋；只是商品 0 元、還要付運費的照常。P7 訂閱商品。P8 物流設置的說明。
 *   O  YS CART 還沒有把運送方式交給外掛的版本（3.0.5.1）：清單照舊，不報錯。
 *
 * 用法：php -n … tests/regression/v1130_checkout_payment_pairing_behavior.php --core=<YS CART 根目錄> [--root=<外掛根目錄>]
 */

declare( strict_types = 1 );

namespace {
	$opts = getopt( '', [ 'core:', 'root:' ] );
	$core = is_string( $opts['core'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['core'] ), '/' ) : '';
	$root = is_string( $opts['root'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['root'] ), '/' ) : str_replace( '\\', '/', dirname( __DIR__, 2 ) );
	if ( '' === $core ) {
		echo "SKIP v1130 checkout payment pairing: --core not given\n";
		exit( 0 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );

	/** 每一格可以改的：關掉的付款方式、運費、折抵、開放人工續約、設定。 */
	final class Shop {
		public static array $settings = [];
		public static array $off      = [];
		public static array $cost     = [];
		public static float $discount = 0.0;
		public static bool $manual    = false;
		public static array $filters  = [];
		public static array $methods  = [];
		public static int $depth      = 0;
	}
	function __( $text, $domain = 'default' ): string { return (string) $text; }
	function add_filter( string $tag, callable $callback, int $priority = 10, int $accepted = 1 ): bool { Shop::$filters[ $tag ][ $priority ][] = [ $callback, $accepted ]; return true; }
	function apply_filters( string $tag, mixed $value, mixed ...$args ): mixed {
		$by_priority = Shop::$filters[ $tag ] ?? [];
		ksort( $by_priority );
		foreach ( $by_priority as $entries ) {
			foreach ( $entries as [ $callback, $accepted ] ) {
				$value = $callback( ...array_slice( [ $value, ...$args ], 0, $accepted ) );
			}
		}
		return $value;
	}
	function do_action( string $tag, mixed ...$args ): void {}
	function is_user_logged_in(): bool { return true; }
	function get_current_user_id(): int { return 516; }
	function sanitize_text_field( mixed $value ): string { return is_scalar( $value ) ? trim( strip_tags( (string) $value ) ) : ''; }
	function sanitize_email( mixed $value ): string { return is_scalar( $value ) ? trim( (string) $value ) : ''; }
	function is_email( mixed $email ): string|false { return is_string( $email ) && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false; }
	function wp_unslash( mixed $value ): mixed { return $value; }
	function get_option( string $name, mixed $default = false ): mixed { return $default; }
	function admin_url( string $path = '' ): string { return 'https://shop.example/wp-admin/' . $path; }
	$GLOBALS['wpdb'] = new class() {
		public string $prefix = 'wp_';
		public string $last_error = '';
		public function prepare( string $sql, mixed ...$args ): string { return $sql; }
		public function get_var( string $sql ): ?string { return null; }
	};
}

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		private static ?self $instance = null;
		public static function get_instance(): self { return self::$instance ??= new self(); }
		public function get_setting( string $key, mixed $default = '' ): mixed { return \Shop::$settings[ $key ] ?? $default; }
		public function read_checkout_payment_list_setting(): array { return [ 'status' => 'missing', 'value' => null ]; }
	}
}
namespace YangSheep\Ecommerce\Core\Provider {
	final class YSProviderLifecycleState {
		public static function is_method_enabled( string $type, string $id ): bool { return true; }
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
		public static function find( int $id ): ?object { return null; }
	}
}
namespace YangSheep\Ecommerce\Services\Subscription {
	final class YSSubscriptionRenewalPaymentMode {
		public static function manual_renewal_available(): bool { return \Shop::$manual; }
		public static function __callStatic( string $name, array $args ): bool { return false; }
	}
}
namespace YangSheep\Ecommerce\Services\Checkout {
	final class YSTemperatureLayerAvailabilityContext {
		public static function for_selection( ?string $partition_key, bool $requires_shipping, mixed $policy = null, mixed $authority = null ): ?self { return null; }
	}
	final class YSCheckoutFulfillmentService {
		public static function prepare_item_snapshots( array $items, callable $product, callable $variant ): ?array { return null; }
	}
}
namespace YangSheep\Ecommerce\Shipping {
	final class ShopMethod {
		public function __construct( private string $id, private string $type ) {}
		public function get_id(): string { return $this->id; }
		public function get_title(): string { return '運送 ' . $this->id; }
		public function get_type(): string { return $this->type; }
		public function get_description(): string { return ''; }
		public function get_provider(): string { return 'shop'; }
		public function calculate_cost( array $items, array $address = [] ): float { return \Shop::$cost[ $this->id ] ?? 0.0; }
		public function get_free_threshold(): float { return 0.0; }
		public function supports_cod(): bool { return true; }
	}
	final class YSShippingRegistry {
		public static function get_available( array $order_data ): array { return \Shop::$methods; }
		public static function get( string $id ): ?object { return \Shop::$methods[ $id ] ?? null; }
		public static function resolve_product_allowed_methods( array $items ): ?array { return null; }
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
	use YangSheep\Ecommerce\Services\Checkout\YSCheckoutOrderService;
	final class YSRestrictionEngine {
		public static function is_available( string $type, string $id, array $items, string $country, float $total ): bool { return true; }
	}
	final class YSCheckoutHandler {
		public static function calculate_order_totals_public( array $cart_items, array $data, string $coupon_code = '', ?array $partition = null ): array {
			$subtotal = 0.0;
			foreach ( $cart_items as $item ) {
				$subtotal += (float) $item['price'] * (int) $item['qty'];
			}
			$shipping = \Shop::$cost[ (string) ( $data['shipping_method'] ?? '' ) ] ?? 0.0;
			return [ 'subtotal' => $subtotal, 'shipping_total' => $shipping, 'coupon_discount' => \Shop::$discount, 'credit_used' => 0.0, 'discount_total' => \Shop::$discount, 'total' => max( 0.0, $subtotal - \Shop::$discount ) + $shipping ];
		}
		public static function cart_has_subscription( array $cart_items ): bool { return false; }
		public static function is_cart_all_virtual( array $cart_items ): bool { return false; }
		public static function is_cvs_shipping( string $method ): bool { return isset( \Shop::$methods[ $method ] ) && 'cvs' === \Shop::$methods[ $method ]->get_type(); }
		public static function is_pickup_shipping( string $method ): bool { return false; }
		public static function is_zero_payment_order( float $order_total, array $cart_items ): bool { return YSCheckoutOrderService::is_zero_payment( $order_total, $cart_items, false ); }
	}
}

namespace {
	require_once $core . '/tests/Support/src-autoload.php';
	foreach ( [ 'Core/Provider/YSProviderLifecycleRegistry', 'Gateways/YSGatewayInterface', 'Gateways/YSCardBindingGatewayInterface', 'Shipping/YSShippingMethodId', 'Services/Checkout/YSCheckoutAvailabilityService', 'Gateways/YSGatewayRegistry', 'Services/Checkout/YSCheckoutOrderService', 'Utils/YSUtf8', 'Utils/YSValidator', 'Services/Checkout/YSCheckoutValidationService', 'Utils/YSPriceHelper' ] as $file ) {
		if ( is_file( $core . '/src/' . $file . '.php' ) ) {
			require_once $core . '/src/' . $file . '.php';
		}
	}
	if ( is_file( $root . '/src/Shipping/Newebpay/YSNewebpayCheckoutPairing.php' ) ) {
		require_once $root . '/src/Shipping/Newebpay/YSNewebpayCheckoutPairing.php';
	}

	/** 貨到付款照 YS CART：問它能不能用時，會再列一次運送方式。 */
	final class ShopGateway implements \YangSheep\Ecommerce\Gateways\YSGatewayInterface {
		public function __construct( private string $id ) {}
		public function get_id(): string { return $this->id; }
		public function get_title(): string { return $this->id; }
		public function get_description(): string { return ''; }
		public function get_icon(): string { return ''; }
		public function is_enabled(): bool { return ! in_array( $this->id, Shop::$off, true ); }
		public function is_available( array $order_data ): bool {
			if ( ! $this->is_enabled() ) {
				return false;
			}
			if ( 'ys_ec_cod' === $this->id ) {
				if ( ++Shop::$depth > 20 ) {
					throw new RuntimeException( '列付款方式與列運送方式互相呼叫，停不下來' );
				}
				try {
					\YangSheep\Ecommerce\Services\Checkout\YSCheckoutAvailabilityService::get_available_shipping_methods( 'TW', (array) ( $order_data['cart_items'] ?? [] ), 600.0 );
				} finally {
					--Shop::$depth;
				}
			}
			return true;
		}
		public function get_min_amount(): float { return 0.0; }
		public function get_max_amount(): float { return 0.0; }
		public function process_payment( int $order_id ): array { return []; }
		public function process_refund( int $order_id, float $amount, string $reason = '', array $context = [] ): array { return []; }
		public function supports_token(): bool { return false; }
		public function process_token_charge( int $subscription_id, float $override_amount = 0.0 ): array { return []; }
		public function get_settings_fields(): array { return []; }
	}
}

namespace {
	use YangSheep\Ecommerce\Gateways\YSGatewayRegistry;
	use YangSheep\Ecommerce\Services\Checkout\YSCheckoutAvailabilityService as Availability;
	use YangSheep\Ecommerce\Services\Checkout\YSCheckoutValidationService as Validation;
	use YangSheep\Ecommerce\Shipping\ShopMethod;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayCheckoutPairing as Pairing;

	const COD    = 'ys_ec_cod';
	const BANK   = 'ys_ec_bank_transfer';
	const OTHER  = 'ys_ec_ecpay_credit';
	const CARD   = 'ys_ec_newebpay_credit';
	const ATM    = 'ys_ec_newebpay_atm';
	const SEVEN  = 'ys_ec_newebpay_ship_711_c2c';
	const FAMILY = 'ys_ec_newebpay_ship_family_c2c';
	const HOME   = 'shop_ship_home';
	const ZERO   = '這張訂單不用付款，請改選其他運送方式。';

	foreach ( [ COD, BANK, OTHER, CARD, ATM ] as $id ) {
		YSGatewayRegistry::register( new ShopGateway( $id ) );
	}
	Shop::$methods = [ SEVEN => new ShopMethod( SEVEN, 'cvs' ), FAMILY => new ShopMethod( FAMILY, 'cvs' ), HOME => new ShopMethod( HOME, 'home' ) ];

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' ' . json_encode( $diag, JSON_UNESCAPED_UNICODE ) ) . "\n";
	};
	/** 每一格重來；掛法照 Plugin::init()。$cod 是「可以貨到付款的運送方式」勾了哪些。 */
	$reset = static function ( array $cod = [ SEVEN, HOME ], array $off = [] ): void {
		Shop::$filters  = [];
		Shop::$off      = $off;
		Shop::$cost     = [ SEVEN => 60.0, FAMILY => 60.0, HOME => 100.0 ];
		Shop::$discount = 0.0;
		Shop::$manual   = false;
		Shop::$settings = [ 'ys_ec_cod_shipping_methods' => (string) json_encode( $cod ) ];
		if ( class_exists( Pairing::class ) ) {
			add_filter( 'ys_ec_available_payment_gateways', [ Pairing::class, 'payments' ], 10, 2 );
			add_filter( 'ys_ec_available_shipping_methods', [ Pairing::class, 'shippings' ], 10, 3 );
			add_filter( 'ys_ec_validate_store_selection', [ Pairing::class, 'zero_payment' ], 10, 5 );
			add_filter( 'ys_ec_shipping_method_setup_note', [ Pairing::class, 'setup_note' ], 10, 2 );
		}
	};
	$items = static fn ( float $price = 600.0, array $more = [] ): array => [ 'line' => $more + [ 'product_id' => 51, 'qty' => 1, 'price' => $price, 'requires_shipping' => true ] ];
	$pay   = static fn ( string $shipping ): array => array_map( 'strval', array_keys( Availability::get_available_payment_gateways( false, 'TW', $items(), 600.0, false, $shipping ) ) );
	$repay = static fn ( string $shipping ): array => array_map( 'strval', array_keys( Availability::payment_listing( false, 'TW', $items(), 600.0, false, $shipping )['gateways'] ) );
	$ship  = static fn ( ?array $cart = null, float $subtotal = 600.0 ): array => array_map( 'strval', array_keys( Availability::get_available_shipping_methods( 'TW', $cart ?? $items( $subtotal ), $subtotal ) ) );
	$submit = static fn ( string $payment, string $shipping, float $price = 600.0 ): array => array_values( Validation::validate_fields( [
		'billing_name' => '王小明', 'billing_phone' => '0912345678', 'billing_email' => 'buyer@example.test', 'billing_country' => 'TW', 'shipping_method' => $shipping, 'payment_method' => $payment,
		'same_as_recipient' => '1', 'cvs_store_id' => '991182', 'cvs_store_name' => '測試門市', 'billing_city' => '臺北市', 'billing_district' => '中正區', 'billing_postcode' => '100', 'billing_address' => '重慶南路一段 122 號',
	], false, $items( $price ), '' ) );

	// 這個 YS CART 有沒有把運送方式交給外掛。
	$reset();
	$got = 0;
	add_filter( 'ys_ec_available_payment_gateways', static function ( ...$args ) use ( &$got ) { $got = count( $args ); return $args[0]; }, 1, 9 );
	$pay( SEVEN );
	$tells = $got > 1;
	preg_match( "/define\( 'YS_ECOMMERCE_VERSION', '([^']+)' \)/", (string) file_get_contents( $core . '/ys-cart.php' ), $version );
	echo 'MODE core=' . ( $version[1] ?? '?' ) . ' tells_shipping_method=' . ( $tells ? 'yes' : 'no' ) . "\n";
	$all = [ COD, BANK, OTHER, CARD, ATM ];

	if ( ! $tells ) {
		// ---- O
		$reset();
		$check( $all === $pay( SEVEN ) && $all === $repay( SEVEN ) && $all === $pay( HOME ), 'O1 付款方式清單照舊', [ $pay( SEVEN ), $repay( SEVEN ) ] );
		$check( [] === $submit( BANK, SEVEN ) && [] === $submit( CARD, SEVEN ), 'O2 送出驗證照舊', $submit( BANK, SEVEN ) );
		$reset( [], [ CARD, ATM ] );
		$check( [ SEVEN, FAMILY, HOME ] === $ship(), 'O3 運送方式清單照舊', $ship() );
		$reset();
		Shop::$discount = 600.0;
		Shop::$cost     = [];
		$check( [] === $submit( '', SEVEN ), 'O4 應付 0 元的訂單照舊送得出去', $submit( '', SEVEN ) );
		echo "RESULT pass={$pass} fail={$fail}\n";
		exit( $fail > 0 ? 1 : 0 );
	}

	// ---- P1
	$reset();
	$seen = [ $pay( SEVEN ), $pay( HOME ), $pay( FAMILY ), $pay( SEVEN ), $pay( '' ) ];
	$check( [ [ COD, CARD, ATM ], $all, [ CARD, ATM ], [ COD, CARD, ATM ], $all ] === $seen, 'P1 藍新 7-ELEVEN 只剩貨到付款與藍新；換宅配全部回來；貨到付款沒勾全家的，選全家時沒有貨到付款', $seen );
	$reset( [ SEVEN ], [ CARD, ATM ] );
	$check( [ COD ] === $pay( SEVEN ), 'P1 沒開藍新付款、貨到付款勾了這一種：只剩貨到付款', $pay( SEVEN ) );

	// ---- P2
	$reset();
	add_filter( 'ys_ec_available_payment_gateways', static function ( array $cards ): array { unset( $cards[ CARD ], $cards[ COD ] ); return $cards; }, 5 );
	$check( [ ATM ] === $pay( SEVEN ), 'P2 別的外掛先拿掉的不會加回來', $pay( SEVEN ) );

	// ---- P3
	$reset();
	$check( [ COD, CARD, ATM ] === $repay( SEVEN ) && $all === $repay( HOME ), 'P3 重新付款的清單照訂單的運送方式收放', [ $repay( SEVEN ), $repay( HOME ) ] );
	$sent = [ $submit( BANK, SEVEN ), $submit( OTHER, SEVEN ), $submit( CARD, SEVEN ), $submit( COD, SEVEN ), $submit( COD, FAMILY ), $submit( BANK, HOME ) ];
	$bad  = [ '所選付款方式無效。' ];
	$check( $bad === $sent[0] && $bad === $sent[1] && [] === $sent[2] && [] === $sent[3] && [] !== $sent[4] && [] === $sent[5], 'P3 直接送出別家的付款被擋；藍新、勾了的貨到付款、宅配＋銀行轉帳通過', $sent );

	// ---- P4、P5（貨到付款的 is_available() 會再列一次運送方式，繞不停就丟例外）
	$reset();
	$check( [ SEVEN, FAMILY, HOME ] === $ship(), 'P4 有開藍新付款：藍新超商取貨都列', $ship() );
	$reset( [ SEVEN ], [ CARD, ATM ] );
	$check( [ SEVEN, HOME ] === $ship(), 'P4 沒開藍新付款：只列貨到付款有勾的那一種', $ship() );
	$reset( [ HOME ], [ CARD, ATM ] );
	$check( [ HOME ] === $ship(), 'P4 沒開藍新付款、貨到付款也沒勾：藍新超商取貨都不列', $ship() );
	$reset( [ SEVEN ], [ CARD, ATM, COD ] );
	$check( [ HOME ] === $ship(), 'P4 貨到付款勾了這一種、但貨到付款本身關著：不列', $ship() );
	$check( 0 === Shop::$depth, 'P5 列付款方式與列運送方式不會一直繞' );

	// ---- P6
	$reset();
	Shop::$cost = [ FAMILY => 60.0 ];
	$check( [ FAMILY, HOME ] === $ship( null, 0.0 ), 'P6 商品 0 元：運費也是 0 元的藍新超商取貨不列，還要付運費的照列', $ship( null, 0.0 ) );
	$check( [ SEVEN, FAMILY, HOME ] === $ship( [], 0.0 ), 'P6 YS CART 沒有交品項、小計 0 來問運送方式：不是 0 元的訂單，照列', $ship( [], 0.0 ) );
	$reset();
	Shop::$cost     = [];
	Shop::$discount = 600.0;
	$zero = [ $submit( '', SEVEN ), $submit( CARD, SEVEN ), $submit( '', HOME ) ];
	$check( [ [ ZERO ], [ ZERO ], [] ] === $zero, 'P6 優惠券或購物金全額折抵、免運：藍新超商取貨送出時擋，其他運送方式照常', $zero );
	$reset();
	Shop::$discount = 600.0;
	$check( [] === $submit( CARD, SEVEN ), 'P6 商品折到 0 元、還要付運費：照常', $submit( CARD, SEVEN ) );

	// ---- P7
	$sub = $items( 600.0, [ 'is_subscription' => true ] );
	$reset();
	$closed = $ship( $sub );
	Shop::$manual = true;
	$check( [ HOME ] === $closed && [ SEVEN, FAMILY, HOME ] === $ship( $sub ), 'P7 訂閱商品：不能貨到付款；藍新要店家開放人工續約才選得到，選不到時不列', [ $closed, $ship( $sub ) ] );

	// ---- P8
	$note = static fn ( string $method, mixed $before = [] ): mixed => apply_filters( 'ys_ec_shipping_method_setup_note', $before, $method );
	$says = [ 'text' => '要開啟藍新付款，或在貨到付款勾選這一種，結帳頁才會出現。', 'link_text' => '前往金流設置', 'href' => 'https://shop.example/wp-admin/admin.php?page=ys-ec-payment-setup' ];
	$reset( [ SEVEN ], [ CARD, ATM ] );
	$check( $says === $note( FAMILY ) && [] === $note( SEVEN ) && [ 'text' => '別家' ] === $note( HOME, [ 'text' => '別家' ] ), 'P8 物流設置：結帳頁不會出現的那一種寫原因與連結，其他的不寫', [ $note( FAMILY ), $note( SEVEN ), $note( HOME ) ] );
	$reset( [], [ ATM ] );
	$check( [] === $note( FAMILY ), 'P8 有開藍新付款就不寫', $note( FAMILY ) );

	echo "RESULT pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
