<?php
/**
 * 停用物流方式仍保留真 Plugin → Core factory → 藍新 adapter 接線。
 *
 * 產品碼已有方式守門，factory 模式在目前產品碼上為綠；拿掉守門的舊寫法與突變須紅。
 * integration 模式另驗真 manifest 的 ys_newebpay 與 carrier newebpay tuple，需要帶有對應修正的 Core。
 * Settings／開關／WordPress hook／方式登錄為有限替身，不做 DB、HTTP、AES 或物流商呼叫。
 * 用法：php -n -d sys_temp_dir=G:/tmp 本檔 --core=<固定核心匯出> [--root=<外掛根>] [--mode=factory|integration]
 */
declare( strict_types = 1 );

namespace YangSheep\Ecommerce\Core\Provider {
	final class YSProviderLifecycleState {
		public static function is_provider_enabled( string $provider, array $manifest = [] ): bool { return \YSNS::$provider; }
		public static function is_capability_enabled( string $provider, string $capability, array $manifest = [] ): bool {
			return \YSNS::$provider && ( 'shipping' !== $capability || \YSNS::$shipping );
		}
		public static function is_method_enabled( string $domain, string $method, array $manifest = [] ): bool {
			return \YSNS::$provider && ( 'shipping' !== $domain || \YSNS::$shipping ) && \YSNS::$methods;
		}
	}
}
namespace YangSheep\Ecommerce\Shipping {
	final class YSShippingRegistry {
		public static array $registered = [];
		public static function register( object $method ): void { self::$registered[] = $method; }
		public static function get( string $id ): ?object { return null; }
	}
}
namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	final class YSNewebpaySettings {
		public const SETTING_KEYS = [ 'enabled' => 'ys_newebpay_enabled' ];
		public static function register(): void {}
		public static function is_global_enabled(): bool { return \YSNS::$provider; }
		public static function is_logistics_method_enabled( string $id ): bool { return \YSNS::$methods; }
		public static function get( string $key, mixed $default = '' ): mixed { return $default; }
	}
}
namespace {
	use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleRegistry;
	use YangSheep\Ecommerce\Services\Shipping\YSCarrierAdapter;
	use YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService as Pipeline;
	use YangSheep\Ecommerce\Shipping\YSShippingRegistry;
	use YangSheep\YSCartNewebpay\Plugin;
	use YangSheep\YSCartNewebpay\Services\Shipping\Adapters\YSNewebpayAdapter;

	$options = getopt( '', [ 'root:', 'core:', 'mode:' ] );
	$root = rtrim( (string) ( $options['root'] ?? dirname( __DIR__, 2 ) ), '/\\' );
	$core = rtrim( (string) ( $options['core'] ?? '' ), '/\\' );
	$mode = (string) ( $options['mode'] ?? 'factory' );
	if ( ! is_file( $core . '/src/Services/Shipping/YSShippingPipelineService.php' )
		|| ! in_array( $mode, [ 'factory', 'integration' ], true ) ) {
		fwrite( STDERR, "usage: --core=<固定核心匯出> [--root=<外掛根>] [--mode=factory|integration]\n" ); exit( 2 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_CART_NEWEBPAY_DIR', $root . '/' );
	define( 'YS_CART_NEWEBPAY_VERSION', '1.1.0' );
	define( 'YS_CART_NEWEBPAY_BASENAME', 'ys-cart-newebpay/ys-cart-newebpay.php' );

	final class YSNS {
		public static bool $provider = true, $shipping = true, $methods = true;
		public static array $filters = [], $actions = [];
		public static int $effects = 0;
		public static function disable( string $kind ): void {
			self::$provider = self::$shipping = self::$methods = true;
			if ( 'provider' === $kind ) self::$provider = false;
			elseif ( 'shipping' === $kind ) self::$shipping = false;
			else self::$methods = false;
		}
	}
	function add_filter( string $tag, callable $callback, int $priority = 10, int $accepted = 1 ): bool {
		YSNS::$filters[ $tag ][ $priority ][] = [ $callback, $accepted ]; return true;
	}
	function add_action( string $tag, callable $callback, int $priority = 10, int $accepted = 1 ): bool {
		YSNS::$actions[ $tag ][] = [ $callback, $accepted ]; return true;
	}
	function apply_filters( string $tag, mixed $value, mixed ...$args ): mixed {
		$priorities = YSNS::$filters[ $tag ] ?? []; ksort( $priorities );
		foreach ( $priorities as $callbacks ) foreach ( $callbacks as [ $callback, $accepted ] ) {
			$value = $callback( ...array_slice( [ $value, ...$args ], 0, $accepted ) );
		}
		return $value;
	}
	function __( string $text, string $domain = 'ys-cart' ): string { return $text; }
	function sanitize_key( string $value ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	function wp_remote_post( mixed ...$args ): never { throw new LogicException( 'HTTP forbidden.' ); }
	function wp_remote_request( mixed ...$args ): never { throw new LogicException( 'HTTP forbidden.' ); }
	function do_action( mixed ...$args ): never { ++YSNS::$effects; throw new LogicException( 'Business hook forbidden in read-only factory proof.' ); }
	function set_transient( mixed ...$args ): never { ++YSNS::$effects; throw new LogicException( 'No time lock is permitted.' ); }

	spl_autoload_register( static function ( string $class ) use ( $root, $core ): void {
		foreach ( [ 'YangSheep\\YSCartNewebpay\\' => $root, 'YangSheep\\Ecommerce\\' => $core ] as $prefix => $directory ) {
			if ( ! str_starts_with( $class, $prefix ) ) continue;
			$file = $directory . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) { require_once $file; }
			return;
		}
	} );
	$plugin = Plugin::instance();
	$plugin->init();
	$pass = 0; $fail = 0;
	$check = static function ( string $cell, bool $ok, array $detail = [] ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $cell . ( $ok ? '' : ' ' . json_encode( $detail ) ) . PHP_EOL;
	};
	$carrier_hooks = YSNS::$filters['ys_ec_shipping_carrier_adapter'][10] ?? [];
	$check( 'NS01/init-real-filter', 1 === count( $carrier_hooks )
		&& [ $plugin, 'register_carrier_adapter' ] === $carrier_hooks[0][0] && 2 === $carrier_hooks[0][1] );

	foreach ( [ 'methods', 'shipping', 'provider' ] as $off ) {
		YSNS::disable( $off );
		YSShippingRegistry::$registered = [];
		$plugin->register_shipping_methods();
		$adapter = Pipeline::get_adapter( 'newebpay' );
		$check( 'NS02/' . $off . '/core-factory', $adapter instanceof YSNewebpayAdapter && 'newebpay' === $adapter->get_id() );
		$check( 'NS03/' . $off . '/arrival', 'arrived_at_store' === $adapter->map_to_pipeline_state( '5' ) );
		$check( 'NS04/' . $off . '/picked-up', 'delivered' === $adapter->map_to_pipeline_state( '6' ) );
		$check( 'NS05/' . $off . '/checkout-stays-off', [] === YSShippingRegistry::$registered );
	}
	$prior = new class() extends YSCarrierAdapter {
		public function get_id(): string { return 'prior'; }
		public function map_to_pipeline_state( string $status ): ?string { return null; }
		public function supports_webhook(): bool { return false; }
		public function supports_query_api(): bool { return false; }
	};
	$check( 'NS06/preserve-existing-adapter', $prior === $plugin->register_carrier_adapter( $prior, 'newebpay' ) );
	$check( 'NS07/foreign-provider-not-captured', null === $plugin->register_carrier_adapter( null, 'ecpay' )
		&& 'manual' === Pipeline::get_adapter( 'ecpay' )->get_id() );
	$check( 'NS08/zero-business-side-effects', 0 === YSNS::$effects );

	if ( 'integration' === $mode ) {
		// 真 manifest 的物流商 id 與 adapter id 不相同，不用同名的假宣告繞過 Core 接縫。
		YSNS::disable( 'provider' );
		YSProviderLifecycleRegistry::reset();
		$manifest = YSProviderLifecycleRegistry::manifest_for_method( 'shipping', 'ys_ec_newebpay_ship_711_c2c' );
		$check( 'NI01/real-provider-tuple', 'ys_newebpay' === ( $manifest['id'] ?? null )
			&& YSNewebpayAdapter::class === ( $manifest['capabilities']['shipping']['carrier_adapter'] ?? null )
			&& 'newebpay' === Pipeline::get_adapter( 'newebpay' )->get_id() );
		$order = (object) [
			'id' => 31, 'shipping_provider' => 'newebpay', 'shipping_method_id' => 'ys_ec_newebpay_ship_711_c2c',
			'shipping_status' => 'arrived_at_store', 'cvs_store_id' => '', 'cvs_store_name' => '',
		];
		$arrived = Pipeline::get_timeline_view( $order );
		$check( 'NI02/stored-carrier-cvs-type', 'cvs' === Pipeline::get_method_type( $order )
			&& 'cvs' === ( $arrived['method_type'] ?? null ) && '已到店' === ( $arrived['current_label'] ?? null )
			&& [ true, true, true, true ] === array_column( array_slice( $arrived['steps'] ?? [], 0, 4 ), 'reached' ) );
		$order->shipping_status = 'delivered';
		$delivered = Pipeline::get_timeline_view( $order );
		$check( 'NI03/stored-carrier-picked-up-label', 'cvs' === ( $delivered['method_type'] ?? null )
			&& '已取貨' === ( $delivered['current_label'] ?? null ) );
		$order->shipping_provider = '';
		$order->shipping_status = '5';
		$legacy_adapter = Pipeline::get_adapter_for_order( $order );
		$check( 'NI04/legacy-carrier-from-real-tuple', 'newebpay' === $legacy_adapter->get_id()
			&& 'cvs' === Pipeline::get_method_type( $order ) && 'arrived_at_store' === Pipeline::get_current_state( $order ) );
	}
	echo 'RESULT ' . $mode . ': ' . $pass . ' passed / ' . $fail . " failed; real Plugin/Core factory/adapter; DB/HTTP/AES NOT_RUN\n";
	exit( $fail ? 1 : 0 );
}
