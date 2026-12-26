<?php
/** 離線呈現探針；只讀合成設定，拒絕任何儲存操作。 */
declare( strict_types=1 );

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		public static function get_instance(): self { return new self(); }
		public function get_setting( string $key, $default = '' ) { return $GLOBALS['a10_settings'][ $key ] ?? $default; }
		public function update_setting( ...$args ): void { throw new \RuntimeException( 'Rendering must not write settings.' ); }
	}
}
namespace YangSheep\Ecommerce\Admin {
	final class YSAdminApp {
		public static function open( string $title, string $crumb = '', array $actions = [], string $subtitle = '', array $options = [] ): void {
			$kh = $GLOBALS['a10_mode'] === 'kh';
			echo '<div id="ysca-admin" class="' . ( $kh ? 'ysca-kh' : 'a10-legacy-shell' ) . '"><h1>' . \esc_html( $title ) . '</h1>';
			// 頁首的儲存鈕：頁面有交代要送哪張表單才畫。
			if ( isset( $options['save'] ) ) {
				echo '<button type="submit" form="' . \esc_attr( $options['save']['form'] ) . '">' . \esc_html( $options['save']['label'] ) . '</button>';
			}
		}
		public static function close(): void { echo '</div>'; }
	}
}
namespace YangSheep\YSCartJkopay\Gateway\Jkopay {
	final class YSJkopayGateway {
		public static function get_callback_url(): string { return \rest_url( 'ys-ecommerce/v1/jkopay/notify' ); }
	}
}
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	final class A10Denied extends \RuntimeException {}
	function current_user_can( $cap ): bool { return $GLOBALS['a10_case']['can_manage'] ?? true; }
	function wp_die( $message, $status = 0 ): void { throw new A10Denied( (string) $message, (int) $status ); }
	function esc_html( $v ): string { return htmlspecialchars( (string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
	function esc_attr( $v ): string { return esc_html( $v ); }
	function __( $v, $domain = '' ): string { return (string) $v; }
	function esc_html__( $v, $domain = '' ): string { return esc_html( $v ); }
	function esc_attr__( $v, $domain = '' ): string { return esc_attr( $v ); }
	function esc_html_e( $v, $domain = '' ): void { echo esc_html( $v ); }
	function esc_attr_e( $v, $domain = '' ): void { echo esc_attr( $v ); }
	function esc_url( $v ): string {
		$v = (string) $v;
		return preg_match( '~^(?:https?://|/|#)~i', $v ) ? htmlspecialchars( $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) : '';
	}
	function home_url( $path = '' ): string { return 'https://a10.example.test/' . ltrim( (string) $path, '/' ); }
	function site_url( $path = '' ): string { return home_url( $path ); }
	function admin_url( $path = '' ): string { return home_url( 'wp-admin/' . $path ); }
	function rest_url( $path = '' ): string { return home_url( 'wp-json/' . $path ); }
	function esc_url_raw( $v ): string { return (string) $v; }
	function wp_create_nonce( $action ): string { return 'fixture-wp-rest'; }
	function wp_enqueue_script( $handle, $src, $deps, $version, $footer ): void { $GLOBALS['a10_enqueues'][ $handle ] = [ 'src' => $src, 'deps' => $deps, 'version' => $version, 'footer' => $footer ]; }
	function wp_localize_script( $handle, $object, $value ): void { $GLOBALS['a10_localized'][ $handle ] = [ 'object' => $object, 'value' => $value ]; }
	function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
	function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( (string) $value ); }
	function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
	function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
	function sanitize_html_class( $value ): string { return preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $value ); }
	function wp_kses_post( $value ): string { return (string) $value; }
	function wp_kses( $value, $allowed ): string { return (string) $value; }
	function wp_json_encode( $value, $flags = 0 ): string { return json_encode( $value, $flags | JSON_THROW_ON_ERROR ); }
	function number_format_i18n( $value, $decimals = 0 ): string { return number_format( (float) $value, $decimals ); }
	function checked( $actual, $expected = true, $echo = true ): string {
		$r = (string) $actual === (string) $expected ? ' checked=\'checked\'' : '';
		if ( $echo ) { echo $r; } return $r;
	}
	function selected( $actual, $expected = true, $echo = true ): string {
		$r = (string) $actual === (string) $expected ? ' selected=\'selected\'' : '';
		if ( $echo ) { echo $r; } return $r;
	}
	function wp_nonce_field( $action ): void {
		echo '<input type="hidden" name="_wpnonce" value="fixture-' . esc_attr( $action ) . '"><input type="hidden" name="_wp_http_referer" value="/wp-admin/admin.php">';
	}
	function add_query_arg( $key, $value = null, $url = null ): string {
		$args = is_array( $key ) ? $key : [ $key => $value ];
		$base = is_array( $key ) ? (string) $value : (string) $url;
		$parts = parse_url( $base ); $query = []; parse_str( $parts['query'] ?? '', $query );
		$query = array_replace( $query, $args );
		return preg_replace( '/\?.*$/', '', $base ) . '?' . http_build_query( $query );
	}
	function add_action( $hook, $callback, $priority = 10, $accepted = 1 ): void { $GLOBALS['a10_actions'][ $hook ][] = $callback; }
	function add_filter( $hook, $callback, $priority = 10, $accepted = 1 ): void { $GLOBALS['a10_filters'][ $hook ][] = $callback; }
	function apply_filters( $hook, $value ) {
		foreach ( $GLOBALS['a10_filters'][ $hook ] ?? [] as $callback ) { $value = $callback( $value ); }
		return $value;
	}

	$addon_root = $argv[1];
	$a10_mode = $argv[2];
	$a10_case = json_decode( base64_decode( $argv[3], true ), true, 512, JSON_THROW_ON_ERROR );
	$config = json_decode( file_get_contents( $argv[4] ), true, 512, JSON_THROW_ON_ERROR );
	$a10_settings = $a10_case['settings'];
	$_GET = [ 'page' => $config['page'] ] + $a10_case['get'];
	$_POST = [];
	$a10_actions = $a10_filters = $a10_enqueues = $a10_localized = [];
	if ( 'jkopay' === $config['slug'] ) {
		define( 'YS_ECOMMERCE_URL', home_url( 'wp-content/plugins/ys-cart/' ) );
		define( 'YS_ECOMMERCE_VERSION', 'fixture-core' );
		define( 'YS_CART_JKOPAY_URL', home_url( 'wp-content/plugins/ys-cart-jkopay/' ) );
		define( 'YS_CART_JKOPAY_VERSION', 'fixture-addon' );
	}
	if ( 'core2' === $a10_mode ) {
		eval( 'namespace YangSheep\\Ecommerce\\Admin; final class YSAdminAssets {}' );
	} elseif ( 'missing-class' !== $a10_mode ) {
		eval( 'namespace YangSheep\\Ecommerce\\Admin; final class YSAdminAssets { public static function is_rebuilt_request(): bool { return $GLOBALS["a10_mode"] === "kh"; } }' );
	}
	$core_root = getenv( 'YS_CART_CORE_ROOT' );
	if ( false !== $core_root && is_file( $core_root . '/tests/Support/src-autoload.php' ) ) {
		require_once $core_root . '/tests/Support/src-autoload.php';
	}
	// 1.1.1：核心的後備 autoloader 不理會 is_callable／class_exists 觸發的載入（src-autoload.php 的 PROBES），
	// 設定頁用 is_callable 判斷中央文字元件時，探針裡永遠是「沒有」。重做頁（kh）只出現在 V3 核心上，V3 核心一定有
	// YSAdminTextPartial（3.0.0 起），所以 kh 模式先載入真的元件，與正式環境相同；core2／missing-class／v3-legacy 照舊不載。
	if ( 'kh' === $a10_mode && false !== $core_root && is_file( $core_root . '/src/Admin/Partials/YSAdminTextPartial.php' ) ) {
		require_once $core_root . '/src/Admin/Partials/YSAdminTextPartial.php';
	}
	// 同上：存檔結果用 class_exists／method_exists 看中央通知元件（YSAdminNoticePartial 與它的 feedback、line），
	// 正式環境的 autoload 會載入；V3 核心一定有這個元件，kh 與 v3-legacy（V3 核心、重做頁判斷為假）先載入真的元件。
	// core2／missing-class 照舊不載。
	if ( in_array( $a10_mode, [ 'kh', 'v3-legacy' ], true ) && false !== $core_root && is_file( $core_root . '/src/Admin/Partials/YSAdminNoticePartial.php' ) ) {
		require_once $core_root . '/src/Admin/Partials/YSAdminNoticePartial.php';
	}
	// 同上：執行環境用 method_exists( YSAdminUi::class, 'supports' ) 看核心有沒有能力名查詢，正式環境的 autoload 會載入
	// YSAdminUi（3.0.0 起都有 supports），探針的後備 autoloader 不會；kh 模式先載入真的 YSAdminUi，與正式環境相同。
	if ( 'kh' === $a10_mode && false !== $core_root && is_file( $core_root . '/src/Admin/Ui/YSAdminUi.php' ) ) {
		require_once $core_root . '/src/Admin/Ui/YSAdminUi.php';
	}
	// 外掛自己的 PSR-4 autoloader（同 ys-cart-newebpay.php）：設定頁用到的同包類別照正式環境由 autoload 載入。
	spl_autoload_register( static function ( string $name ) use ( $addon_root ): void {
		$prefix = 'YangSheep\\YSCartNewebpay\\';
		if ( 0 !== strpos( $name, $prefix ) ) {
			return;
		}
		$file = $addon_root . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	} );
	if ( 'newebpay' === $config['slug'] && ( $a10_case['provider_lifecycle'] ?? false ) ) {
		// Load the real lifecycle API only for the new cases. Existing fixtures exercise its absence.
		require_once $core_root . '/src/Core/Provider/YSProviderLifecycleState.php';
		define( 'YS_CART_NEWEBPAY_DIR', $addon_root . '/' );
		define( 'YS_CART_NEWEBPAY_VERSION', 'fixture-addon' );
		define( 'YS_CART_NEWEBPAY_BASENAME', 'ys-cart-newebpay/ys-cart-newebpay.php' );
	}
	if ( $a10_case['payment_lifecycle'] ?? false ) {
		// 1.1.2：設定頁用 method_exists() 看 YS CART 能不能把先前的付款入帳，正式環境的 autoload 會載入付款生命週期類別；
		// 只有指定的情境載入真的類別，其他情境照舊是「沒有」。
		require_once $core_root . '/src/Services/Payment/YSPaymentLifecycleService.php';
	}
	require $addon_root . '/' . $config['source'];
	$class = $config['class'];
	$class::register();
	if ( 'jkopay' === $config['slug'] ) { $class::enqueue_assets( 'toplevel_page_ys-provider-jkopay' ); }
	$routes = apply_filters( 'ys_ec_admin_kh_addon_routes', [ 'another-addon' => [ 'edit' ] ] );
	$status = 200;
	ob_start();
	try { $class::render_page(); } catch ( A10Denied $e ) { $status = $e->getCode(); }
	$html = ob_get_clean();
	$assets_class = class_exists( '\YangSheep\Ecommerce\Admin\YSAdminAssets', false );
	$request_method = $assets_class && method_exists( '\YangSheep\Ecommerce\Admin\YSAdminAssets', 'is_rebuilt_request' );
	echo json_encode( [ 'html' => $html, 'status' => $status, 'routes' => $routes, 'actions' => array_keys( $a10_actions ), 'mode' => $a10_mode, 'enqueues' => $a10_enqueues, 'localized' => $a10_localized, 'predicate_fixture' => [ $assets_class, $request_method, $request_method ? \YangSheep\Ecommerce\Admin\YSAdminAssets::is_rebuilt_request() : null ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
}
