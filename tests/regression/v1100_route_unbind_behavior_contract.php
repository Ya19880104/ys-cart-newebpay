<?php
/**
 * 1.1.0：付款與物流「舊單的通知」不綁方式開關（行為測具）。
 *
 * 移植另一條線兩件修正的行為面：
 *   - 7b19fc1：付款通知／導回路由與付款對帳器不看供應商、能力、方式三層開關；
 *     對帳器只看憑證；付款閘道照舊看開關（方式全關不能建新單）。
 *   - e798664：藍新物流憑證齊全時，物流方式全關仍註冊貨態通知路由、仍提供貨態對照
 *     （carrier adapter）；選店回呼、新出貨請求、物流名稱照舊看開關。
 * 另一條線的行為測具（v1016_notify_ungate_contract、v1016_shipping_notify_route_behavior）依賴那條線的通知替身與
 * OpenSSL，不移植；這支只載入真的 src/Plugin.php，其餘 YS CART 與外掛類別用替身，看註冊的結果。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1100_route_unbind_behavior_contract.php
 */

declare( strict_types = 1 );

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'YS_CART_NEWEBPAY_DIR', dirname( __DIR__, 2 ) . '/' );
	define( 'YS_CART_NEWEBPAY_URL', 'https://shop.test/wp-content/plugins/ys-cart-newebpay/' );
	define( 'YS_CART_NEWEBPAY_VERSION', 'test' );
	define( 'YS_CART_NEWEBPAY_BASENAME', 'ys-cart-newebpay/ys-cart-newebpay.php' );
	define( 'YS_CART_NEWEBPAY_FILE', YS_CART_NEWEBPAY_DIR . 'ys-cart-newebpay.php' );

	final class RU {
		public static bool $provider = true;
		public static bool $payment = true;
		public static bool $shipping = true;
		/** @var array<string,bool> */
		public static array $methods = [];
		public static bool $pay_configured = true;
		public static bool $ship_configured = true;
		/** @var list<string> */
		public static array $routes = [];
		/** @var list<string> */
		public static array $calls = [];
		/** @var list<object> */
		public static array $reconcilers = [];

		public static function reset(): void {
			self::$provider = self::$payment = self::$shipping = true;
			self::$methods = [];
			self::$pay_configured = self::$ship_configured = true;
			self::$routes = self::$calls = self::$reconcilers = [];
		}
	}

	function register_rest_route( string $namespace, string $route, array $args = [] ): bool {
		RU::$routes[] = $route;
		return true;
	}
	function wp_enqueue_script( ...$args ): void {
		RU::$calls[] = 'enqueue';
	}
	function add_action( ...$args ): void {}
	function add_filter( ...$args ): void {}
}

namespace YangSheep\Ecommerce\Core\Provider {
	final class YSProviderLifecycleState {
		public static function is_provider_enabled( string $provider, array $manifest = [] ): bool {
			return \RU::$provider;
		}
		public static function is_capability_enabled( string $provider, string $capability, array $manifest = [] ): bool {
			return \RU::$provider && ( 'payment' === $capability ? \RU::$payment : \RU::$shipping );
		}
		public static function is_method_enabled( string $domain, string $method_id, array $manifest = [] ): bool {
			return \RU::$provider && ( 'payment' === $domain ? \RU::$payment : \RU::$shipping ) && ( \RU::$methods[ $method_id ] ?? false );
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	interface YSPaymentReconcilerInterface {}
}

namespace YangSheep\YSCartNewebpay\Api {
	final class YSNewebpayCallbackController {
		public static function register_routes(): void {
			\RU::$routes[] = '/newebpay/notify+return';
		}
	}
	final class YSNewebpayShippingNotifyController {
		public static function register_routes(): void {
			\RU::$routes[] = '/newebpay/shipping-notify';
		}
	}
}

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	final class YSNewebpayClient {
		public function is_configured(): bool {
			return \RU::$pay_configured;
		}
	}
	final class YSNewebpayPaymentReconciler implements \YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface {
		public function __construct( public object $client ) {}
	}
	// manifest.php 只讀這個常數與類名；YS CART 的三層開關由上面的 YSProviderLifecycleState 替身回答，不走舊設定。
	final class YSNewebpaySettings {
		public const SETTING_KEYS = [ 'enabled' => 'ys_newebpay_enabled' ];
	}
}

namespace YangSheep\YSCartNewebpay\Logistics\Newebpay {
	final class YSNewebpayLogisticsClient {
		public function is_configured(): bool {
			return \RU::$ship_configured;
		}
	}
}

namespace YangSheep\YSCartNewebpay\Services\Shipping\Adapters {
	final class YSNewebpayAdapter {}
}

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay {
	class YSNewebpayShipping {}
	final class YSNewebpayShippingRequester {
		public function __construct( public object $method ) {}
	}
}

namespace {
	require YS_CART_NEWEBPAY_DIR . 'src/Plugin.php';

	$plugin = \YangSheep\YSCartNewebpay\Plugin::instance();
	$pass = 0;
	$fail = 0;
	$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $label . ( '' === $detail ? '' : '：' . $detail ) . PHP_EOL;
	};
	$registry = new class() {
		public function register( object $reconciler ): void {
			\RU::$reconcilers[] = $reconciler;
		}
	};
	$all_routes = static function () use ( $plugin ): array {
		RU::$routes = [];
		$plugin->register_storefront_routes( 'ys-ecommerce/v1' );
		$plugin->register_public_routes();
		return RU::$routes;
	};

	// 三種「關」：方式全關、付款／物流能力關、供應商關。
	$off_cases = [
		'方式全關'   => static function (): void { RU::$methods = []; },
		'能力關'     => static function (): void { RU::$payment = false; RU::$shipping = false; RU::$methods = [ 'ys_ec_newebpay_credit' => true, 'ys_ec_newebpay_ship_711_c2c' => true ]; },
		'供應商關'   => static function (): void { RU::$provider = false; RU::$methods = [ 'ys_ec_newebpay_credit' => true, 'ys_ec_newebpay_ship_711_c2c' => true ]; },
	];
	foreach ( $off_cases as $case => $arrange ) {
		RU::reset();
		$arrange();
		$routes = $all_routes();
		RU::$reconcilers = [];
		$plugin->register_payment_reconcilers( $registry );
		$adapter = $plugin->register_carrier_adapter( null, 'newebpay' );
		$requester = $plugin->register_shipping_requester( null, new \YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipping() );
		$labels = $plugin->register_shipping_provider_label( [] );
		RU::$calls = [];
		$plugin->enqueue_store_selector_bridge();
		$check( 'RU-1 ' . $case . '：付款通知／導回路由仍註冊（7b19fc1）', in_array( '/newebpay/notify+return', $routes, true ), json_encode( $routes ) );
		$check( 'RU-2 ' . $case . '：憑證齊全時付款對帳器仍註冊（7b19fc1）', 1 === count( RU::$reconcilers ) );
		$check( 'RU-3 ' . $case . '：物流憑證齊全時貨態通知路由仍註冊（e798664）', in_array( '/newebpay/shipping-notify', $routes, true ), json_encode( $routes ) );
		$check( 'RU-4 ' . $case . '：貨態對照（carrier adapter）仍提供（e798664）', $adapter instanceof \YangSheep\YSCartNewebpay\Services\Shipping\Adapters\YSNewebpayAdapter );
		$check( 'RU-5 ' . $case . '：選店回呼、選店網址、新出貨請求、物流名稱、選店前端都不提供',
			! in_array( '/newebpay/store-callback', $routes, true ) && ! in_array( '/stores/newebpay/map-url', $routes, true )
			&& null === $requester && [] === $labels && [] === RU::$calls,
			json_encode( [ $routes, $requester, $labels, RU::$calls ] ) );
	}

	// 憑證沒設：付款路由照樣註冊（handler 回 503），對帳器不註冊；物流貨態路由照樣註冊，由既有驗章出口處理（選店照開關）。
	RU::reset();
	RU::$methods = [ 'ys_ec_newebpay_credit' => true, 'ys_ec_newebpay_ship_711_c2c' => true ];
	RU::$pay_configured = false;
	RU::$ship_configured = false;
	$routes = $all_routes();
	$plugin->register_payment_reconcilers( $registry );
	$check( 'RU-6 憑證沒設：付款路由仍註冊、對帳器不註冊', in_array( '/newebpay/notify+return', $routes, true ) && [] === RU::$reconcilers );
	$check( 'RU-7 物流憑證沒設：貨態通知路由仍註冊，選店回呼照開關註冊', in_array( '/newebpay/shipping-notify', $routes, true ) && in_array( '/newebpay/store-callback', $routes, true ), json_encode( $routes ) );

	// 全開（對照）：路由、對帳器、選店、出貨請求都在。
	RU::reset();
	RU::$methods = [ 'ys_ec_newebpay_credit' => true, 'ys_ec_newebpay_ship_711_c2c' => true ];
	$routes = $all_routes();
	$plugin->register_payment_reconcilers( $registry );
	$check( 'RU-8 全開（對照）：付款、貨態、選店回呼、選店網址都註冊，對帳器一個、出貨請求有',
		[ '/newebpay/notify+return', '/stores/newebpay/map-url', '/newebpay/shipping-notify', '/newebpay/store-callback' ] === $routes
		&& 1 === count( RU::$reconcilers ) && null !== $plugin->register_shipping_requester( null, new \YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipping() ),
		json_encode( $routes ) );

	echo sprintf( 'REGRESSION v1100_route_unbind_behavior_contract PASS=%d FAIL=%d', $pass, $fail ) . PHP_EOL;
	exit( 0 === $fail ? 0 : 1 );
}
