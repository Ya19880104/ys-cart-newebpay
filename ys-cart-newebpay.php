<?php
/**
 * Plugin Name: YS CART - NewebPay
 * Plugin URI: https://github.com/Ya19880104/ys-cart-newebpay
 * Description: Adds NewebPay MPG payment and official logistics methods to YS CART as an external provider plugin.
 * Version: 1.1.0
 * Author: YangSheep
 * Author URI: https://yangsheep.com.tw
 * Requires PHP: 8.2
 * Requires Plugins: ys-cart
 * Text Domain: ys-cart-newebpay
 */

defined( 'ABSPATH' ) || exit;

define( 'YS_CART_NEWEBPAY_VERSION', '1.1.0' );
define( 'YS_CART_NEWEBPAY_FILE', __FILE__ );
define( 'YS_CART_NEWEBPAY_DIR', plugin_dir_path( __FILE__ ) );
define( 'YS_CART_NEWEBPAY_URL', plugin_dir_url( __FILE__ ) );
define( 'YS_CART_NEWEBPAY_BASENAME', plugin_basename( __FILE__ ) );

if ( is_readable( YS_CART_NEWEBPAY_DIR . 'vendor/autoload.php' ) ) {
	require_once YS_CART_NEWEBPAY_DIR . 'vendor/autoload.php';
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'YangSheep\\YSCartNewebpay\\';

		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}

		$relative = substr( $class, strlen( $prefix ) );
		$file     = YS_CART_NEWEBPAY_DIR . 'src/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( \YangSheep\Ecommerce\Gateways\YSGatewayRegistry::class ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					if ( current_user_can( 'activate_plugins' ) ) {
						echo '<div class="notice notice-error"><p>YS CART - NewebPay requires YS CART to be active.</p></div>';
					}
				}
			);
			return;
		}

		// 最低 YS CART 版本只定義在 YSNewebpayPaymentAttempt::REQUIRES_CORE；不夠新時藍新付款方式不顯示、不產付款表單，
		// 藍新物流也不向藍新建單（YSNewebpayShippingRequester::core_ready()）。
		if ( ! \YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentAttempt::core_ready()
			|| ! \YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShippingRequester::core_ready() ) {
			add_action(
				'admin_notices',
				static function (): void {
					if ( current_user_can( 'activate_plugins' ) ) {
						echo '<div class="notice notice-error"><p>' . esc_html(
							sprintf(
								'YS CART - NewebPay 需要 YS CART %s 以上版本。更新 YS CART 前，藍新付款方式不會顯示，也不會產生付款表單；藍新物流不會向藍新建立物流單。',
								\YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentAttempt::REQUIRES_CORE
							)
						) . '</p></div>';
					}
				}
			);
		}

		if ( class_exists( '\YangSheep\PluginHubClient\YSPluginHubClient' ) ) {
			\YangSheep\PluginHubClient\YSPluginHubClient::register(
				[
					'slug'        => 'ys-cart-newebpay',
					'version'     => YS_CART_NEWEBPAY_VERSION,
					'plugin_file' => __FILE__,
					'name'        => 'YS CART - NewebPay',
				]
			);
		}

		\YangSheep\YSCartNewebpay\Plugin::instance()->init();
	},
	30
);
