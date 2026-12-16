<?php
/**
 * 訂單來源的回跳網域：核心 3.0.6 起用 `ys_ec_order_source_return_hosts` 收集「顧客付款或選門市後導回本站時，
 * 不當成訂單來源」的主機。藍新宣告 core.newebpay.com（正式）與 ccore.newebpay.com（測試）：顧客的瀏覽器會到這兩台的
 * MPG 付款頁與超商門市地圖（API/Logistic/storeMap），再被導回本站。查詢、關帳、退款與建立物流單是伺服器對伺服器，
 * 主機相同、不另列。核心在 init 優先順序 20 整理清單，所以要在 plugins_loaded 掛上；核心沒有這個 filter 時沒有作用。
 *
 * 真的執行 Plugin::init()：設定頁註冊用替身，其餘 hook 只記下來；外掛類別照主檔的 PSR-4 規則載入，
 * 確認 init() 只掛 filter、不先載入宣告主機的類別（沒有自動載入器的測具也能呼叫 init()）。
 *
 * 用法：php tests/regression/v306_order_source_return_hosts.php
 */

declare( strict_types = 1 );

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	// 設定頁註冊的替身：這一格只看 init() 掛了什麼。
	final class YSNewebpaySettings {
		public static function register(): void {}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	$GLOBALS['v306rh_filters'] = [];

	function add_filter( string $tag, $cb = null, int $priority = 10, int $args = 1 ): bool {
		$GLOBALS['v306rh_filters'][] = [ $tag, $cb, $priority, $args ];
		return true;
	}

	function add_action( string $tag, $cb = null, int $priority = 10, int $args = 1 ): bool {
		return add_filter( $tag, $cb, $priority, $args );
	}

	$root = dirname( __DIR__, 2 );
	spl_autoload_register(
		static function ( string $class ) use ( $root ): void {
			$prefix = 'YangSheep\\YSCartNewebpay\\';
			if ( 0 !== strpos( $class, $prefix ) ) {
				return;
			}
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
		}
	);

	$pass  = 0;
	$fail  = 0;
	$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $label . ( '' === $detail ? '' : '：' . $detail ) . PHP_EOL;
	};

	$class = 'YangSheep\\YSCartNewebpay\\Analytics\\YSNewebpayOrderSourceReturnHosts';

	\YangSheep\YSCartNewebpay\Plugin::instance()->init();
	$hooked = array_values( array_filter( $GLOBALS['v306rh_filters'], static fn( array $f ): bool => 'ys_ec_order_source_return_hosts' === $f[0] ) );
	$check( 'R1 Plugin::init() 掛一個 ys_ec_order_source_return_hosts：YSNewebpayOrderSourceReturnHosts::declare_hosts，優先順序 10', 1 === count( $hooked ) && [ $class, 'declare_hosts' ] === $hooked[0][1] && 10 === $hooked[0][2], (string) json_encode( $hooked ) );
	$check( 'R2 init() 只掛 filter，還沒載入宣告主機的類別（核心套用 filter 時才載入）', ! class_exists( $class, false ) );

	$out = 1 === count( $hooked ) && is_callable( $hooked[0][1] ) ? call_user_func( $hooked[0][1], [ 'payuni.com.tw', 'shoplinepayments.com' ] ) : null;
	$check( 'R3 核心內建的保留，後面加上 core.newebpay.com、ccore.newebpay.com，只加這兩筆', [ 'payuni.com.tw', 'shoplinepayments.com', 'core.newebpay.com', 'ccore.newebpay.com' ] === $out, (string) json_encode( $out ) );
	$check( 'R4 傳進來的不是陣列：原樣交回', class_exists( $class ) && 'not-a-list' === $class::declare_hosts( 'not-a-list' ) );

	// 顧客瀏覽器實際會到的藍新主機：MPG 付款頁與物流（含 storeMap 門市地圖）的網址主機，正式與測試各一台。
	$browser = [];
	foreach ( [ 'src/Gateway/Newebpay/YSNewebpayClient.php' => '~MPG_(?:TEST|PROD)_URL\s*=\s*\'https://([a-z0-9.-]+)/~', 'src/Logistics/Newebpay/YSNewebpayLogisticsClient.php' => '~(?:TEST|PROD)_BASE_URL\s*=\s*\'https://([a-z0-9.-]+)/~' ] as $path => $pattern ) {
		preg_match_all( $pattern, (string) file_get_contents( $root . '/' . $path ), $m );
		$browser = array_merge( $browser, $m[1] );
	}
	$browser = array_values( array_unique( $browser ) );
	sort( $browser );
	$declared = is_array( $out ) ? array_slice( $out, 2 ) : [];
	sort( $declared );
	$check( 'R5 宣告的就是付款頁與門市地圖的主機（正式、測試各一台），沒有多列', [ 'ccore.newebpay.com', 'core.newebpay.com' ] === $browser && $browser === $declared, (string) json_encode( [ 'browser' => $browser, 'declared' => $declared ] ) );

	// 掛上的時間：主檔在 plugins_loaded（優先順序 30）呼叫 Plugin::init()，早於 init 20。
	$main = str_replace( "\r\n", "\n", (string) file_get_contents( $root . '/ys-cart-newebpay.php' ) );
	$check(
		'R6 主檔在 plugins_loaded（30）呼叫 Plugin::init()',
		1 === preg_match( "~add_action\\(\\n\\t'plugins_loaded',\\n\\tstatic function \\(\\): void \\{.*?Plugin::instance\\(\\)->init\\(\\);\\n\\t\\},\\n\\t30\\n\\);~s", $main )
	);

	echo "v306_order_source_return_hosts: {$pass} PASS / {$fail} FAIL" . PHP_EOL;
	exit( 0 === $fail ? 0 : 1 );
}
