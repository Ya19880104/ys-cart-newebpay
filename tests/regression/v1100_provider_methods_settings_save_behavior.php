<?php
/**
 * Exercise the real admin save and render entry points with each supported core API.
 * --addon-root=... runs the same assertions against an unmodified or mutated export.
 */

declare(strict_types=1);

use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings;

const CREDIT = 'ys_ec_newebpay_credit';
const CVS = 'ys_ec_newebpay_cvs';
const INSTALLMENT = 'ys_ec_newebpay_installment';
const PICKUP = 'ys_ec_newebpay_ship_711_c2c';
const PROVIDER = 'ys_newebpay';
const METHOD_FAILURE_TEXT = '未能儲存藍新付款或物流方式。請重新載入本頁後再試。';
const API_FAILURE_TEXT = '未能儲存藍新啟用狀態，這次的 API 設定都沒有儲存。請重新載入本頁後再試。';
const SPECIAL_TRANSLATION = '無法儲存 <付款> & 物流';
const SPECIAL_TRANSLATION_ESCAPED = '無法儲存 &lt;付款&gt; &amp; 物流';

final class ProviderSettingsCore {
	public static array $options = [];
	public static array $state = [];
	public static array $trace = [];
	public static bool $reject = false;
	public static bool $wrong_owner = false;
	public static array $notices = [];
	public static array $native_notices = [];
	public static array $translations = [];
	public static array $translation_overrides = [];
	public static bool $rebuilt = false;
	public static bool $inside_shell = false;
	public static bool $provider_enabled = true;
	public static bool $provider_reject = false;
	/** @var list<array{bool,int}> 供應商開關的讀取：是否 fresh、讀取當下 trace 已有幾筆 */
	public static array $provider_reads = [];

	public static function reset( bool $reject = false ): void {
		self::$provider_enabled = true;
		self::$provider_reject = false;
		self::$provider_reads = [];
		self::$translation_overrides = [];
		self::$native_notices = [];
		self::$options = [ 'ys_ec_newebpay_inst_flag' => '3', 'ys_ec_newebpay_enabled' => '1' ];
		self::$state = [
			'payment' => [
				CREDIT => [ 'enabled' => false, 'provider_id' => PROVIDER, 'order' => 8 ],
				CVS => [ 'enabled' => false, 'provider_id' => PROVIDER, 'order' => 9 ],
				INSTALLMENT => [ 'enabled' => false, 'provider_id' => PROVIDER, 'order' => 10 ],
				'concurrent_provider' => [ 'enabled' => true, 'provider_id' => 'another_provider', 'order' => 11, 'note' => 'preserve extension data' ],
			],
			'shipping' => [
				PICKUP => [ 'enabled' => true, 'provider_id' => PROVIDER, 'order' => 12 ],
			],
		];
		self::$trace = [];
		self::$notices = [];
		self::$translations = [];
		self::$reject = $reject;
		self::$wrong_owner = false;
	}
}

trait ProviderSettingsLifecycleReads {
	public static function is_provider_enabled( string $id, ?array $manifest = null, bool $fresh = false ): bool {
		ProviderSettingsCore::$provider_reads[] = [ $fresh, count( ProviderSettingsCore::$trace ) ];
		return ProviderSettingsCore::$provider_enabled;
	}

	public static function get_methods_state( string $domain, bool $fresh = false ): array {
		ProviderSettingsCore::$trace[] = [ 'read', $domain, $fresh ];
		return ProviderSettingsCore::$state[ $domain ];
	}

	public static function truthy( mixed $value ): bool {
		return (bool) $value;
	}
}

trait ProviderSettingsLegacyWrite {
	public static function update_methods_state( string $domain, array $state ): bool {
		ProviderSettingsCore::$trace[] = [ 'old', $domain, $state ];
		if ( ProviderSettingsCore::$reject ) {
			return false;
		}
		ProviderSettingsCore::$state[ $domain ] = $state;
		return true;
	}
}

// 新版核心的供應商開關回 bool；初始化方式列的 CAS 沒中或寫入失敗時回 false，開關不動。
trait ProviderSettingsProviderBoolWrite {
	public static function set_provider_enabled( string $id, bool $enabled, ?array $manifest = null ): bool {
		ProviderSettingsCore::$trace[] = [ 'provider', $id, $enabled ];
		if ( ProviderSettingsCore::$provider_reject ) {
			return false;
		}
		ProviderSettingsCore::$provider_enabled = $enabled;
		return true;
	}
}

// 較早的核心版本，供應商開關回 void；寫入沒落地時呼叫端只能讀回核對。
trait ProviderSettingsProviderVoidWrite {
	public static function set_provider_enabled( string $id, bool $enabled, ?array $manifest = null ): void {
		ProviderSettingsCore::$trace[] = [ 'provider', $id, $enabled ];
		if ( ! ProviderSettingsCore::$provider_reject ) {
			ProviderSettingsCore::$provider_enabled = $enabled;
		}
	}
}

trait ProviderSettingsMethodsWrite {
	public static function set_provider_methods_enabled( string $domain, string $provider, array $changes ): bool {
		ProviderSettingsCore::$trace[] = [ 'new', $domain, $provider, $changes ];
		if ( ProviderSettingsCore::$reject ) {
			return false;
		}
		foreach ( $changes as $method => $enabled ) {
			$row = ProviderSettingsCore::$state[ $domain ][ $method ] ?? [];
			ProviderSettingsCore::$state[ $domain ][ $method ] = array_replace(
				$row,
				[ 'enabled' => $enabled, 'provider_id' => $provider ]
			);
		}
		return true;
	}
}

final class ProviderSettingsBothApis {
	use ProviderSettingsLifecycleReads, ProviderSettingsLegacyWrite, ProviderSettingsMethodsWrite, ProviderSettingsProviderBoolWrite;
}

// 與新版核心同形：只有新版方式寫入口，沒有 update_methods_state。
final class ProviderSettingsNewOnlyApi {
	use ProviderSettingsLifecycleReads, ProviderSettingsMethodsWrite, ProviderSettingsProviderBoolWrite;
}

final class ProviderSettingsOldBoolApi {
	use ProviderSettingsLifecycleReads, ProviderSettingsLegacyWrite, ProviderSettingsProviderBoolWrite;
}

final class ProviderSettingsOldVoidApi {
	use ProviderSettingsLifecycleReads, ProviderSettingsProviderVoidWrite;

	public static function update_methods_state( string $domain, array $state ): void {
		ProviderSettingsCore::$trace[] = [ 'old', $domain, $state ];
		if ( ! ProviderSettingsCore::$reject ) {
			if ( ProviderSettingsCore::$wrong_owner ) {
				$state[ CREDIT ]['provider_id'] = 'another_provider';
			}
			ProviderSettingsCore::$state[ $domain ] = $state;
		}
	}
}

final class ProviderSettingsNeitherApi {
	use ProviderSettingsLifecycleReads;
}

final class ProviderSettingsEcommerce {
	public static function get_instance(): self {
		return new self();
	}

	public function get_setting( string $key, mixed $default = '' ): mixed {
		return ProviderSettingsCore::$options[ $key ] ?? $default;
	}

	public function update_setting( string $key, string $value ): bool {
		ProviderSettingsCore::$trace[] = [ 'option', $key, $value ];
		ProviderSettingsCore::$options[ $key ] = $value;
		return true;
	}
}

final class ProviderSettingsCrypto {
	public static function encrypt_for_storage( string $value ): string {
		return 'enc:' . $value;
	}
}

final class ProviderSettingsAllowlist {
	public const FAILURE_RESULTS = [ 'failed' ];

	public static function merge( string $key, string $method, bool $prepend ): string {
		ProviderSettingsCore::$trace[] = [ 'merge', $key, $method, $prepend ];
		return 'updated';
	}
}

final class ProviderSettingsApp {
	public static function open( string $title, string $crumb ): void {
		ProviderSettingsCore::$inside_shell = true;
	}

	public static function close(): void {
		ProviderSettingsCore::$inside_shell = false;
	}
}

final class ProviderSettingsNotice {
	public static function render( array $notice ): void {
		ProviderSettingsCore::$notices[] = [ $notice, ProviderSettingsCore::$inside_shell ];
		echo esc_html( $notice['text'] );
	}
}

final class ProviderSettingsAssets {
	public static function is_rebuilt_request(): bool {
		return ProviderSettingsCore::$rebuilt;
	}
}

final class ProviderSettingsLayout {
	public static function stack_open(): void {}
	public static function stack_close(): void {}
}

final class ProviderSettingsNav {
	public static function render( array $tabs ): void {}
}

final class ProviderSettingsForm {
	public static function render( array $form ): void {
		// The error must be exposed by the page flow before the form body renders.
	}
}

final class ProviderSettingsPlugin {
	public static function manifest(): array {
		return [ 'id' => PROVIDER ];
	}
}

final class ProviderSettingsUrls {
	public static function notify_url(): string { return rest_url( 'notify' ); }
	public static function return_url(): string { return rest_url( 'return' ); }
}

final class ProviderSettingsRedirect extends RuntimeException {}
final class ProviderSettingsRejected extends RuntimeException {}

function current_user_can( string $capability ): bool { return 'manage_options' === $capability; }
function check_admin_referer( string $action ): void {
	if ( 'ys_ec_newebpay_save_settings' !== $action ) {
		throw new ProviderSettingsRejected( 'unexpected nonce action' );
	}
}
function wp_unslash( string $value ): string { return stripslashes( $value ); }
function sanitize_key( string $value ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
function sanitize_text_field( string $value ): string { return trim( strip_tags( $value ) ); }
function admin_url( string $path ): string { return 'https://example.test/wp-admin/' . $path; }
function rest_url( string $path ): string { return 'https://example.test/wp-json/' . $path; }
function wp_get_referer(): string { return admin_url( 'admin.php?page=ys-provider-newebpay&saved=1&ys_ec_newebpay_saved=1' ); }
function add_query_arg( array|string $args, mixed $value, ?string $url = null ): string {
	if ( is_string( $args ) ) {
		$args = [ $args => $value ];
	} else {
		$url = $value;
	}
	[ $base, $query ] = array_pad( explode( '?', $url, 2 ), 2, '' );
	parse_str( $query, $present );
	// 照 WordPress：false 是拿掉這個參數。
	return $base . '?' . http_build_query( array_filter( array_replace( $present, $args ), static fn( mixed $item ): bool => false !== $item ) );
}
function wp_safe_redirect( string $url ): never { throw new ProviderSettingsRedirect( $url ); }
function wp_die( string $message, mixed $title = '', array $args = [] ): never { throw new ProviderSettingsRejected( $message ); }
function esc_html( string $value ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( string $value ): string { return esc_html( $value ); }
function esc_url( string $value ): string { return esc_html( $value ); }
function __( string $message, string $domain ): string {
	ProviderSettingsCore::$translations[] = [ $message, $domain ];
	return ProviderSettingsCore::$translation_overrides[ $message ] ?? $message;
}
function esc_html__( string $message, string $domain ): string { return esc_html( __( $message, $domain ) ); }
function esc_html_e( string $message, string $domain ): void { echo esc_html__( $message, $domain ); }
function esc_attr_e( string $message, string $domain ): void { esc_html_e( $message, $domain ); }
function wp_nonce_field( string $action ): void {}
function checked( string $expected, string $actual ): void {
	if ( $expected === $actual ) {
		echo 'checked="checked"';
	}
}
if ( ! function_exists( 'mb_substr' ) ) {
	function mb_substr( string $value, int $offset, int $length ): string {
		// The installment input has already been filtered to ASCII digits and commas.
		return substr( $value, $offset, $length );
	}
}

function submit_provider_settings( array $fields ): array {
	$_POST = $fields;
	try {
		YSNewebpaySettings::handle_save();
	} catch ( ProviderSettingsRedirect $redirect ) {
		parse_str( (string) parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $query );
		return $query;
	} catch ( ProviderSettingsRejected $rejected ) {
		return [ 'rejected' => $rejected->getMessage() ];
	} catch ( Error $error ) {
		return [ 'error' => $error->getMessage() ];
	}
	return [];
}

function check_provider_settings( string $label, bool $passed ): void {
	++$GLOBALS['assertions'][ $passed ? 'pass' : 'fail' ];
	echo ( $passed ? 'PASS' : 'FAIL' ) . ' ' . $label . PHP_EOL;
}

function side_effects(): array {
	return array_values( array_filter( ProviderSettingsCore::$trace, static fn( array $entry ): bool => 'read' !== $entry[0] ) );
}

function check_failure_notice( array $query, string $label, bool $rebuilt ): void {
	$before = side_effects();
	$_GET = $query;
	ProviderSettingsCore::$rebuilt = $rebuilt;
	ProviderSettingsCore::$notices = [];
	ProviderSettingsCore::$translations = [];
	ob_start();
	try {
		YSNewebpaySettings::render_page();
	} finally {
		$html = ob_get_clean();
	}
	$notices = ProviderSettingsCore::$notices;
	[ $notice, $inside_shell ] = $notices[0] ?? [ [], false ];
	$text = $notice['text'] ?? '';
	check_provider_settings(
		$label . ' renders one nonempty central danger notice inside the admin shell',
		1 === count( $notices ) && 'danger' === ( $notice['tone'] ?? null ) && $inside_shell && '' !== $text
	);
	check_provider_settings(
		$label . ' translates failure text in the add-on domain and omits stale success',
		in_array( [ $text, 'ys-cart-newebpay' ], ProviderSettingsCore::$translations, true )
		&& ! str_contains( $html, '設定已儲存。' )
		&& $before === side_effects()
	);
}

/** @return array{string,list<array{array<string,mixed>,bool}>} 頁面 HTML 與中央通知 */
function render_provider_settings( array $query, bool $rebuilt ): array {
	$_GET = $query;
	ProviderSettingsCore::$rebuilt = $rebuilt;
	ProviderSettingsCore::$notices = [];
	ProviderSettingsCore::$native_notices = [];
	ProviderSettingsCore::$translations = [];
	ob_start();
	try {
		YSNewebpaySettings::render_page();
	} finally {
		$html = ob_get_clean();
	}
	return [ $html, ProviderSettingsCore::$notices ];
}

function notices_with_tone( array $notices, string $tone ): array {
	return array_values( array_filter( $notices, static fn( array $notice ): bool => $tone === ( $notice[0]['tone'] ?? null ) ) );
}

// 成功轉址（saved=1）或只帶舊旗標時，頁面只出成功提示，不出任何錯誤通知。
function check_success_render( array $query, string $label, bool $rebuilt ): void {
	$before = side_effects();
	[ $html, $notices ] = render_provider_settings( $query, $rebuilt );
	$success = $rebuilt
		? 1 === count( notices_with_tone( $notices, 'success' ) )
		: str_contains( $html, 'ys-ec-notice-success' );
	check_provider_settings(
		$label . ' renders no danger notice after a successful save',
		[] === notices_with_tone( $notices, 'danger' ) && [] === ProviderSettingsCore::$native_notices
		&& ! str_contains( $html, '未能儲存' )
	);
	check_provider_settings(
		$label . ' keeps the saved notice',
		$success && str_contains( $html, '設定已儲存。' ) && $before === side_effects()
	);
}

// API 分頁的供應商開關沒寫成時，頁面要說明是啟用狀態沒存成，不能沿用方式的文案。
function check_api_failure_render( array $query, string $label, bool $rebuilt ): void {
	$before = side_effects();
	[ $html, $notices ] = render_provider_settings( $query, $rebuilt );
	$danger = notices_with_tone( $notices, 'danger' );
	[ $notice, $inside_shell ] = $danger[0] ?? [ [], false ];
	check_provider_settings(
		$label . ' renders one central danger notice for the provider switch first inside the admin shell',
		1 === count( $danger ) && $inside_shell && API_FAILURE_TEXT === ( $notice['text'] ?? null )
		&& ( $notices[0] ?? null ) === $danger[0]
	);
	check_provider_settings(
		$label . ' translates the provider failure in the add-on domain and omits stale success',
		in_array( [ API_FAILURE_TEXT, 'ys-cart-newebpay' ], ProviderSettingsCore::$translations, true )
		&& ! str_contains( $html, '設定已儲存。' ) && $before === side_effects()
	);
}

$shapes = [
	'both' => ProviderSettingsBothApis::class,
	'new-only' => ProviderSettingsNewOnlyApi::class,
	'old-bool' => ProviderSettingsOldBoolApi::class,
	'old-void' => ProviderSettingsOldVoidApi::class,
	'none' => ProviderSettingsNeitherApi::class,
	// 舊核心沒有中央通知元件時，錯誤改走 WordPress 原生通知。
	'no-partial' => ProviderSettingsOldVoidApi::class,
];
$options = getopt( '', [ 'shape:', 'addon-root:' ] );
$addon_root = $options['addon-root'] ?? dirname( __DIR__, 2 );
$shape = $options['shape'] ?? null;

if ( null === $shape ) {
	$failed = false;
	foreach ( array_keys( $shapes ) as $leg ) {
		echo '[' . $leg . ']' . PHP_EOL;
		$process = proc_open(
			[ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), __FILE__, '--shape=' . $leg, '--addon-root=' . $addon_root ],
			[ 0 => STDIN, 1 => STDOUT, 2 => STDERR ],
			$pipes,
			null,
			null,
			[ 'bypass_shell' => true, 'create_no_window' => true ]
		);
		$failed = ! is_resource( $process ) || 0 !== proc_close( $process ) || $failed;
	}
	exit( $failed ? 1 : 0 );
}

if ( ! isset( $shapes[ $shape ] ) ) {
	fwrite( STDERR, "Unknown lifecycle API shape.\n" );
	exit( 2 );
}

define( 'ABSPATH', __DIR__ );
$GLOBALS['assertions'] = [ 'pass' => 0, 'fail' => 0 ];
class_alias( $shapes[ $shape ], '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' );
$fakes = [
	ProviderSettingsEcommerce::class => '\YangSheep\Ecommerce\YSEcommerce',
	ProviderSettingsAllowlist::class => '\YangSheep\Ecommerce\Services\Checkout\YSCheckoutAllowlistMerge',
	ProviderSettingsApp::class => '\YangSheep\Ecommerce\Admin\YSAdminApp',
	ProviderSettingsAssets::class => '\YangSheep\Ecommerce\Admin\YSAdminAssets',
	ProviderSettingsNotice::class => '\YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial',
	ProviderSettingsLayout::class => '\YangSheep\Ecommerce\Admin\Partials\YSAdminLayoutPartial',
	ProviderSettingsNav::class => '\YangSheep\Ecommerce\Admin\Partials\YSAdminNavTabsPartial',
	ProviderSettingsForm::class => '\YangSheep\Ecommerce\Admin\Partials\YSAdminFormPartial',
	ProviderSettingsCrypto::class => '\YangSheep\Ecommerce\Utils\YSCrypto',
	ProviderSettingsPlugin::class => '\YangSheep\YSCartNewebpay\Plugin',
	ProviderSettingsUrls::class => '\YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayCallbackControllerProxy',
];
if ( 'no-partial' === $shape ) {
	unset( $fakes[ ProviderSettingsNotice::class ] );
	// WordPress 原生通知把訊息原樣放進 HTML，呼叫端要先跳脫。
	function wp_admin_notice( string $message, array $args = [] ): void {
		ProviderSettingsCore::$native_notices[] = [ $message, $args ];
		echo $message;
	}
}
foreach ( $fakes as $fake => $class ) {
	class_alias( $fake, $class );
}
require $addon_root . '/src/Gateway/Newebpay/YSNewebpaySettings.php';

$payment = [
	'ys_ec_newebpay_tab' => 'payment',
	'ys_ec_newebpay_credit_enabled' => '1',
	'ys_ec_newebpay_cvs_enabled' => '1',
];
$shipping = [ 'ys_ec_newebpay_tab' => 'shipping' ];
$installment = [
	'ys_ec_newebpay_tab' => 'installment',
	'ys_ec_newebpay_installment_enabled' => '1',
	'ys_ec_newebpay_inst_flag' => '6,12',
	'ys_ec_newebpay_credit_enabled' => '1',
];
$api = [
	'ys_ec_newebpay_tab' => 'api',
	'ys_ec_newebpay_enabled' => '1',
	'ys_ec_newebpay_test_mode' => '1',
	'ys_ec_newebpay_merchant_id' => ' NEW123 ',
	'ys_ec_newebpay_hash_key' => 'KEY',
	'ys_ec_newebpay_hash_iv' => 'IV',
];
$api_off = array_diff_key( $api, [ 'ys_ec_newebpay_enabled' => true ] );
$api_writes = [
	[ 'option', 'ys_ec_newebpay_test_mode', '1' ],
	[ 'option', 'ys_ec_newebpay_merchant_id', 'NEW123' ],
	[ 'option', 'ys_ec_newebpay_hash_key', 'enc:KEY' ],
	[ 'option', 'ys_ec_newebpay_hash_iv', 'enc:IV' ],
];
$legacy_saved_only = [ 'page' => 'ys-provider-newebpay', 'tab' => 'payment', 'ys_ec_newebpay_saved' => '1' ];

if ( 'none' === $shape ) {
	ProviderSettingsCore::reset();
	$query = submit_provider_settings( $payment );
	check_provider_settings( 'no writers saves payment via local options without a snapshot', '1' === ( $query['saved'] ?? null )
		&& '1' === ( ProviderSettingsCore::$options['ys_ec_newebpay_credit_enabled'] ?? null )
		&& '1' === ( ProviderSettingsCore::$options['ys_ec_newebpay_cvs_enabled'] ?? null ) );
	$rendered = YSNewebpaySettings::get_settings_for_render();
	check_provider_settings( 'no writers renders the local method values and no core snapshot', '1' === $rendered['credit_enabled']
		&& ! isset( $rendered['payment_snapshot'] ) && ! isset( $rendered['shipping_snapshot'] )
		&& ProviderSettingsCore::$trace === side_effects() );
	$saved_only = array_diff_key( $query, [ 'ys_ec_newebpay_saved' => true ] );
	check_success_render( $saved_only, 'no writers saved=1 original template', false );
	check_success_render( $saved_only, 'no writers saved=1 rebuilt template', true );
	check_success_render( $legacy_saved_only, 'no writers legacy saved flag original template', false );
	check_success_render( $legacy_saved_only, 'no writers legacy saved flag rebuilt template', true );

	ProviderSettingsCore::reset();
	$query = submit_provider_settings( $api_off );
	// 沒有供應商生命週期的舊 YS CART：開關只在外掛設定裡、不影響設定頁註冊，關閉後照原本導回 API 分頁、帶 saved=1（1.1.0 ADD3 起有生命週期的才改導到供應商管理頁）。
	check_provider_settings( 'no writers saves the provider switch in the local option before the other API settings',
		'1' === ( $query['saved'] ?? null ) && 'api' === ( $query['tab'] ?? null ) && ! isset( $query['ys_ec_newebpay_disabled'] )
		&& array_merge( [ [ 'option', 'ys_ec_newebpay_enabled', '0' ] ], $api_writes ) === side_effects() );

	ProviderSettingsCore::reset();
	$ship_option = 'shipping_' . PICKUP . '_enabled';
	$query = submit_provider_settings( $shipping + [ $ship_option => '1' ] );
	check_provider_settings( 'no writers saves shipping directly and never merges payment', '1' === ( $query['saved'] ?? null )
		&& [ [ 'option', $ship_option, '1' ] ] === side_effects() );

	ProviderSettingsCore::reset();
	$query = submit_provider_settings( $installment );
	check_provider_settings( 'no writers saves installment settings without touching the payment tab', '1' === ( $query['saved'] ?? null )
		&& '1' === ( ProviderSettingsCore::$options['ys_ec_newebpay_installment_enabled'] ?? null )
		&& '6,12' === ProviderSettingsCore::$options['ys_ec_newebpay_inst_flag']
		&& ! isset( ProviderSettingsCore::$options['ys_ec_newebpay_credit_enabled'] ) );
} elseif ( 'no-partial' === $shape ) {
	$payment['ys_ec_newebpay_payment_snapshot'] = 'cvs_enabled,inst_enabled';

	ProviderSettingsCore::reset( true );
	$query = submit_provider_settings( $payment );
	ProviderSettingsCore::$translation_overrides = [ METHOD_FAILURE_TEXT => SPECIAL_TRANSLATION ];
	[ $html ] = render_provider_settings( $query, false );
	check_provider_settings( 'without the central notice partial the WordPress error notice escapes the method failure once',
		'0' === ( $query['saved'] ?? null )
		&& [ [ SPECIAL_TRANSLATION_ESCAPED, [ 'type' => 'error' ] ] ] === ProviderSettingsCore::$native_notices
		&& in_array( [ METHOD_FAILURE_TEXT, 'ys-cart-newebpay' ], ProviderSettingsCore::$translations, true )
		&& ! str_contains( $html, '設定已儲存。' ) );

	ProviderSettingsCore::reset();
	ProviderSettingsCore::$provider_enabled = false;
	ProviderSettingsCore::$provider_reject = true;
	$query = submit_provider_settings( $api );
	[ $html ] = render_provider_settings( $query, false );
	check_provider_settings( 'without the central notice partial the WordPress error notice names the provider switch failure',
		'0' === ( $query['saved'] ?? null ) && [ [ API_FAILURE_TEXT, [ 'type' => 'error' ] ] ] === ProviderSettingsCore::$native_notices
		&& in_array( [ API_FAILURE_TEXT, 'ys-cart-newebpay' ], ProviderSettingsCore::$translations, true )
		&& ! str_contains( $html, '設定已儲存。' ) );

	ProviderSettingsCore::reset();
	$query = submit_provider_settings( $payment );
	check_success_render( array_diff_key( $query, [ 'ys_ec_newebpay_saved' => true ] ), 'without the central notice partial saved=1', false );
	check_success_render( $legacy_saved_only, 'without the central notice partial legacy saved flag', false );
} else {
	$payment['ys_ec_newebpay_payment_snapshot'] = 'cvs_enabled,inst_enabled';
	$shipping['ys_ec_newebpay_shipping_snapshot'] = PICKUP;
	$installment['ys_ec_newebpay_payment_snapshot'] = '';
	$uses_new_writer = in_array( $shape, [ 'both', 'new-only' ], true );

	ProviderSettingsCore::reset();
	$original = ProviderSettingsCore::$state;
	$query = submit_provider_settings( $payment );
	$effects = side_effects();
	$expected = $original['payment'];
	$expected[ CREDIT ]['enabled'] = true;
	$writer = $uses_new_writer ? [ 'new', 'payment', PROVIDER, [ CREDIT => true ] ] : [ 'old', 'payment', $expected ];
	check_provider_settings( 'payment selects the expected writer, domain, provider and changed IDs', $writer === ( $effects[0] ?? null ) );
	check_provider_settings( 'payment preserves sibling method, installment, and concurrent provider', $expected === ProviderSettingsCore::$state['payment'] );
	check_provider_settings( 'payment merges only explicit newly enabled method after the core write', [
		$writer, [ 'merge', 'gateway_enabled_list', CREDIT, false ],
	] === $effects && '1' === ( $query['saved'] ?? null ) );
	// 成功轉址後的頁面只出成功提示，不能同時出錯誤通知。
	$saved_only = array_diff_key( $query, [ 'ys_ec_newebpay_saved' => true ] );
	check_success_render( $saved_only, 'saved=1 original template', false );
	check_success_render( $saved_only, 'saved=1 rebuilt template', true );
	check_success_render( $legacy_saved_only, 'legacy saved flag original template', false );
	check_success_render( $legacy_saved_only, 'legacy saved flag rebuilt template', true );

	ProviderSettingsCore::reset();
	$original = ProviderSettingsCore::$state;
	$query = submit_provider_settings( $shipping );
	$expected = $original['shipping'];
	$expected[ PICKUP ]['enabled'] = false;
	$writer = $uses_new_writer ? [ 'new', 'shipping', PROVIDER, [ PICKUP => false ] ] : [ 'old', 'shipping', $expected ];
	check_provider_settings( 'shipping toggles the disabled method via its domain without payment or option writes',
		[ $writer ] === side_effects() && $expected === ProviderSettingsCore::$state['shipping'] && '1' === ( $query['saved'] ?? null ) );

	ProviderSettingsCore::reset();
	$query = submit_provider_settings( $installment );
	$effects = side_effects();
	check_provider_settings( 'installment saves its periods only after the write and never edits the credit row',
		'1' === ( $query['saved'] ?? null ) && 'option' !== ( $effects[0][0] ?? null )
		&& true === ProviderSettingsCore::$state['payment'][ INSTALLMENT ]['enabled']
		&& false === ProviderSettingsCore::$state['payment'][ CREDIT ]['enabled']
		&& '6,12' === ProviderSettingsCore::$options['ys_ec_newebpay_inst_flag'] );

	ProviderSettingsCore::reset();
	$query = submit_provider_settings( [
		'ys_ec_newebpay_tab' => 'payment',
		'ys_ec_newebpay_cvs_enabled' => '1',
		'ys_ec_newebpay_payment_snapshot' => 'cvs_enabled',
	] );
	check_provider_settings( 'unchanged submitted methods do not call either core API or merge', [] === side_effects() && '1' === ( $query['saved'] ?? null ) );

	foreach ( [ 'payment' => $payment, 'shipping' => $shipping, 'installment' => $installment ] as $tab => $fields ) {
		ProviderSettingsCore::reset( true );
		$before = ProviderSettingsCore::$options;
		$before_state = ProviderSettingsCore::$state;
		$query = submit_provider_settings( $fields );
		$effects = side_effects();
		check_provider_settings( $tab . ' reports core refusal through the error redirect', '0' === ( $query['saved'] ?? null ) && $tab === ( $query['tab'] ?? null ) );
		check_provider_settings( $tab . ' refusal does not fall back, write options, or merge the checkout list',
			1 === count( $effects ) && ( $uses_new_writer ? 'new' : 'old' ) === $effects[0][0]
			&& $before === ProviderSettingsCore::$options && $before_state === ProviderSettingsCore::$state );
		if ( 'payment' === $tab ) {
			check_failure_notice( $query + [ 'tab' => $tab ], 'original template', false );
			check_failure_notice( $query + [ 'tab' => $tab ], 'rebuilt template', true );
		}
	}
	if ( 'old-void' === $shape ) {
		ProviderSettingsCore::reset();
		ProviderSettingsCore::$wrong_owner = true;
		$before = ProviderSettingsCore::$options;
		$query = submit_provider_settings( $payment );
		$effects = side_effects();
		check_provider_settings( 'old void rejects a correctly enabled method returned under a different provider',
			'0' === ( $query['saved'] ?? null ) && true === ProviderSettingsCore::$state['payment'][ CREDIT ]['enabled']
			&& 'another_provider' === ProviderSettingsCore::$state['payment'][ CREDIT ]['provider_id']
			&& 1 === count( $effects ) && 'old' === $effects[0][0] && $before === ProviderSettingsCore::$options );
		check_provider_settings( 'old void reads the changed payment state fresh after the write',
			[ [ 'read', 'payment', true ], $effects[0] ?? null, [ 'read', 'payment', true ] ] === ProviderSettingsCore::$trace );
	}
	if ( ! $uses_new_writer ) {
		// 舊寫入口一次補多個缺少的列時，每列各拿下一個排序號。
		ProviderSettingsCore::reset();
		unset( ProviderSettingsCore::$state['payment'][ CREDIT ], ProviderSettingsCore::$state['payment'][ CVS ] );
		$query = submit_provider_settings( [
			'ys_ec_newebpay_tab' => 'payment',
			'ys_ec_newebpay_credit_enabled' => '1',
			'ys_ec_newebpay_cvs_enabled' => '1',
			'ys_ec_newebpay_payment_snapshot' => '',
		] );
		$state = ProviderSettingsCore::$state['payment'];
		check_provider_settings( 'legacy writer gives each missing method row its own next order',
			'1' === ( $query['saved'] ?? null )
			&& [ 'order' => 12, 'enabled' => true, 'provider_id' => PROVIDER ] === ( $state[ CREDIT ] ?? null )
			&& [ 'order' => 13, 'enabled' => true, 'provider_id' => PROVIDER ] === ( $state[ CVS ] ?? null ) );
	}

	// 錯誤文字交給中央通知時不先跳脫，由通知元件跳脫一次。
	ProviderSettingsCore::reset();
	ProviderSettingsCore::$translation_overrides = [ METHOD_FAILURE_TEXT => SPECIAL_TRANSLATION ];
	[ $html, $notices ] = render_provider_settings( [ 'page' => 'ys-provider-newebpay', 'tab' => 'payment', 'saved' => '0' ], true );
	check_provider_settings( 'translated failure text reaches the central notice raw and is escaped once',
		SPECIAL_TRANSLATION === ( $notices[0][0]['text'] ?? null ) && str_contains( $html, SPECIAL_TRANSLATION_ESCAPED )
		&& ! str_contains( $html, '&amp;amp;' ) );

	// API 分頁先寫供應商開關；核心沒寫成就不寫其餘 API 設定，並以錯誤通知說明。
	ProviderSettingsCore::reset();
	ProviderSettingsCore::$provider_enabled = false;
	$query = submit_provider_settings( $api );
	check_provider_settings( 'api enables the provider through the core before writing the other API settings',
		'1' === ( $query['saved'] ?? null ) && 'api' === ( $query['tab'] ?? null )
		&& array_merge( [ [ 'provider', PROVIDER, true ] ], $api_writes ) === side_effects()
		&& true === ProviderSettingsCore::$provider_enabled );
	if ( 'old-void' === $shape ) {
		check_provider_settings( 'api old void reads the provider switch fresh before and after the write',
			[ [ true, 0 ], [ true, 1 ] ] === ProviderSettingsCore::$provider_reads );
	}
	$saved_only = array_diff_key( $query, [ 'ys_ec_newebpay_saved' => true ] );
	check_success_render( $saved_only, 'api saved=1 original template', false );
	check_success_render( $saved_only, 'api saved=1 rebuilt template', true );

	ProviderSettingsCore::reset();
	ProviderSettingsCore::$provider_enabled = false;
	ProviderSettingsCore::$provider_reject = true;
	$before = ProviderSettingsCore::$options;
	$query = submit_provider_settings( $api );
	check_provider_settings( 'api reports a provider switch the core did not save through the error redirect',
		'0' === ( $query['saved'] ?? null ) && 'api' === ( $query['tab'] ?? null ) );
	check_provider_settings( 'api keeps the provider off and writes no other API setting when enabling fails',
		[ [ 'provider', PROVIDER, true ] ] === side_effects() && $before === ProviderSettingsCore::$options
		&& false === ProviderSettingsCore::$provider_enabled );
	check_api_failure_render( $query, 'api original template', false );
	check_api_failure_render( $query, 'api rebuilt template', true );

	ProviderSettingsCore::reset();
	ProviderSettingsCore::$provider_reject = true;
	$before = ProviderSettingsCore::$options;
	$query = submit_provider_settings( $api_off );
	check_provider_settings( 'api keeps the provider on and writes no other API setting when disabling fails',
		'0' === ( $query['saved'] ?? null ) && [ [ 'provider', PROVIDER, false ] ] === side_effects()
		&& $before === ProviderSettingsCore::$options && true === ProviderSettingsCore::$provider_enabled );

	ProviderSettingsCore::reset();
	$query = submit_provider_settings( $api_off );
	// 1.1.0 ADD3（DEV 第 17 步）起：關閉成功後 YS CART 不再註冊藍新設定頁，改導到供應商管理頁並帶「已停用」旗標（不帶 saved）。
	check_provider_settings( 'api disables the provider through the core before writing the other API settings',
		'ys-ec-providers' === ( $query['page'] ?? null ) && '1' === ( $query['ys_ec_provider_updated'] ?? null )
		&& '1' === ( $query['ys_ec_newebpay_disabled'] ?? null ) && ! isset( $query['saved'] ) && ! isset( $query['tab'] )
		&& array_merge( [ [ 'provider', PROVIDER, false ] ], $api_writes ) === side_effects()
		&& false === ProviderSettingsCore::$provider_enabled );

	ProviderSettingsCore::reset();
	ProviderSettingsCore::$provider_reject = true;
	$query = submit_provider_settings( $api );
	check_provider_settings( 'api skips an unchanged provider switch and still saves the other API settings',
		'1' === ( $query['saved'] ?? null ) && $api_writes === side_effects() );
}

/**
 * 渲染設定頁並收集 PHP 警告。
 *
 * @return array{string,list<array{array<string,mixed>,bool}>,list<string>,?string} 頁面 HTML、中央通知、警告、例外
 */
function render_provider_settings_capturing_warnings( array $query, bool $rebuilt ): array {
	$warnings = [];
	set_error_handler( static function ( int $no, string $str ) use ( &$warnings ): bool {
		$warnings[] = $no . ':' . $str;
		return true;
	} );
	$thrown  = null;
	$html    = '';
	$notices = [];
	try {
		[ $html, $notices ] = render_provider_settings( $query, $rebuilt );
	} catch ( \Throwable $error ) {
		$thrown = get_class( $error ) . ':' . $error->getMessage();
	}
	restore_error_handler();
	return [ $html, $notices, $warnings, $thrown ];
}

// saved 是陣列時不警告，也不出錯誤或成功通知。
foreach ( 'no-partial' === $shape ? [ false ] : [ false, true ] as $array_saved_rebuilt ) {
	ProviderSettingsCore::reset();
	[ $html, $notices, $warnings, $thrown ] = render_provider_settings_capturing_warnings(
		[ 'page' => 'ys-provider-newebpay', 'tab' => 'api', 'saved' => [ '0' ] ],
		$array_saved_rebuilt
	);
	check_provider_settings( 'array saved parameter renders without warning, error or success notice ' . ( $array_saved_rebuilt ? 'rebuilt' : 'original' ),
		null === $thrown && [] === $warnings
		&& [] === notices_with_tone( $notices, 'danger' ) && [] === notices_with_tone( $notices, 'success' )
		&& [] === ProviderSettingsCore::$native_notices
		&& ! str_contains( $html, '未能儲存' ) && ! str_contains( $html, '設定已儲存。' ) );
}

// tab 是陣列時不警告，改當預設的 API 分頁（以 API 專用失敗文案為證）。
foreach ( 'no-partial' === $shape ? [ false ] : [ false, true ] as $array_tab_rebuilt ) {
	foreach ( [ [ 'payment' ], [ 'shipping', 'api' ], [] ] as $array_tab ) {
		ProviderSettingsCore::reset();
		[ $html, $notices, $warnings, $thrown ] = render_provider_settings_capturing_warnings(
			[ 'page' => 'ys-provider-newebpay', 'tab' => $array_tab, 'saved' => '0' ],
			$array_tab_rebuilt
		);
		$danger = notices_with_tone( $notices, 'danger' );
		$shown  = 'no-partial' === $shape
			? [ [ API_FAILURE_TEXT, [ 'type' => 'error' ] ] ] === ProviderSettingsCore::$native_notices
			: 1 === count( $danger ) && API_FAILURE_TEXT === ( $danger[0][0]['text'] ?? null );
		check_provider_settings( 'array tab parameter ' . json_encode( $array_tab ) . ' renders without warning as the default API tab ' . ( $array_tab_rebuilt ? 'rebuilt' : 'original' ),
			null === $thrown && [] === $warnings && $shown && ! str_contains( $html, '設定已儲存。' ) );
	}
}

// 沒帶 tab 時頁面落在 API 分頁（以 API 專用失敗文案為證），單獨鎖住預設值，不只靠陣列 tab 的格間接證明。
foreach ( 'no-partial' === $shape ? [ false ] : [ false, true ] as $missing_tab_rebuilt ) {
	ProviderSettingsCore::reset();
	[ $html, $notices, $warnings, $thrown ] = render_provider_settings_capturing_warnings(
		[ 'page' => 'ys-provider-newebpay', 'saved' => '0' ],
		$missing_tab_rebuilt
	);
	$danger = notices_with_tone( $notices, 'danger' );
	$shown  = 'no-partial' === $shape
		? [ [ API_FAILURE_TEXT, [ 'type' => 'error' ] ] ] === ProviderSettingsCore::$native_notices
		: 1 === count( $danger ) && API_FAILURE_TEXT === ( $danger[0][0]['text'] ?? null );
	check_provider_settings( 'missing tab parameter renders as the default API tab ' . ( $missing_tab_rebuilt ? 'rebuilt' : 'original' ),
		null === $thrown && [] === $warnings && $shown && ! str_contains( $html, '設定已儲存。' ) );
}

/**
 * 送出存檔並收集 PHP 警告，順便帶回寫入軌跡與設定值。
 *
 * @return array{array<string,mixed>,list<string>,list<array<int,mixed>>,array<string,mixed>} 轉址參數、警告、寫入、設定
 */
function submit_provider_settings_capturing_warnings( array $fields ): array {
	ProviderSettingsCore::reset();
	ProviderSettingsCore::$provider_enabled = false;
	$warnings = [];
	set_error_handler( static function ( int $no, string $str ) use ( &$warnings ): bool {
		$warnings[] = $no . ':' . $str;
		return true;
	} );
	try {
		$query = submit_provider_settings( $fields );
	} finally {
		restore_error_handler();
	}
	return [ $query, $warnings, side_effects(), ProviderSettingsCore::$options ];
}

// 存檔時 tab 沒帶或不是字串：不警告、不丟錯，照 API 分頁存，轉址、寫入與設定都和明確送 tab=api 相同。
$api_control = submit_provider_settings_capturing_warnings( $api );
check_provider_settings( 'api control submit saves without warning', [] === $api_control[1] && '1' === ( $api_control[0]['saved'] ?? null ) && 'api' === ( $api_control[0]['tab'] ?? null ) );
foreach ( [ 'missing' => null, 'list' => [ 'payment' ], 'empty' => [], 'nested' => [ [ 'shipping' ] ] ] as $tab_label => $tab_value ) {
	$fields = array_diff_key( $api, [ 'ys_ec_newebpay_tab' => true ] );
	if ( null !== $tab_value ) {
		$fields['ys_ec_newebpay_tab'] = $tab_value;
	}
	$result = submit_provider_settings_capturing_warnings( $fields );
	check_provider_settings( 'save with ' . $tab_label . ' tab parameter falls back to the API tab without warning',
		[] === $result[1] && ! isset( $result[0]['error'] ) && $api_control[0] === $result[0] && $api_control[2] === $result[2] && $api_control[3] === $result[3] );
}

// 商店代號、HashKey、HashIV 不是字串時：不警告、不丟錯、不寫這一欄，其餘 API 設定照存（和沒送這一欄相同）。
foreach ( [ 'merchant_id', 'hash_key', 'hash_iv' ] as $api_field ) {
	$api_key = 'ys_ec_newebpay_' . $api_field;
	$without = submit_provider_settings_capturing_warnings( array_diff_key( $api, [ $api_key => true ] ) );
	check_provider_settings( 'api control without ' . $api_field . ' saves the other API settings without warning',
		[] === $without[1] && '1' === ( $without[0]['saved'] ?? null )
		&& array_values( array_filter( $api_control[2], static fn( array $entry ): bool => $api_key !== ( $entry[1] ?? null ) ) ) === $without[2] );
	foreach ( [ 'list' => [ 'X' ], 'empty' => [], 'nested' => [ [ 'X' ] ] ] as $value_label => $value ) {
		$result = submit_provider_settings_capturing_warnings( array_replace( $api, [ $api_key => $value ] ) );
		check_provider_settings( 'save with ' . $value_label . ' ' . $api_field . ' skips that field without warning',
			[] === $result[1] && ! isset( $result[0]['error'] ) && $without[0] === $result[0] && $without[2] === $result[2] && $without[3] === $result[3] );
	}
}

// 分期期數不是字串時：不警告、不丟錯、不寫期數，分期開關照存（和沒送期數相同）。
// 每種核心形狀都帶空的付款快照，讓分期開關一定寫成、程式一定走到期數那段。
$installment = $installment + [ 'ys_ec_newebpay_payment_snapshot' => '' ];
$installment_without = submit_provider_settings_capturing_warnings( array_diff_key( $installment, [ 'ys_ec_newebpay_inst_flag' => true ] ) );
check_provider_settings( 'installment control without periods saves the switch and keeps the stored periods without warning',
	[] === $installment_without[1] && '1' === ( $installment_without[0]['saved'] ?? null )
	&& '3' === ( $installment_without[3]['ys_ec_newebpay_inst_flag'] ?? null ) );
foreach ( [ 'list' => [ '6,12' ], 'empty' => [], 'nested' => [ [ '6' ] ] ] as $value_label => $value ) {
	$result = submit_provider_settings_capturing_warnings( array_replace( $installment, [ 'ys_ec_newebpay_inst_flag' => $value ] ) );
	check_provider_settings( 'save with ' . $value_label . ' installment periods keeps the stored periods without warning',
		[] === $result[1] && ! isset( $result[0]['error'] ) && $installment_without[0] === $result[0]
		&& $installment_without[2] === $result[2] && $installment_without[3] === $result[3] );
}

// 載入後台資源時 page 參數不是字串：不警告、不當成藍新頁面；字串照舊判斷（對照格證明這條路會載入）。
if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( string $handle, string $src = '', array $deps = [], mixed $ver = false, mixed $args = [] ): void {
		$GLOBALS['provider_settings_enqueued'][] = $handle;
	}
}
if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( string $handle, string $name, array $data ): bool { return true; }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( string $url ): string { return $url; }
}
if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( string $action ): string { return 'fixture-' . $action; }
}
defined( 'YS_CART_NEWEBPAY_URL' ) || define( 'YS_CART_NEWEBPAY_URL', 'https://example.test/wp-content/plugins/ys-cart-newebpay/' );
defined( 'YS_CART_NEWEBPAY_VERSION' ) || define( 'YS_CART_NEWEBPAY_VERSION', 'fixture' );
$enqueue_with_page = static function ( mixed $page ): array {
	$GLOBALS['provider_settings_enqueued'] = [];
	$_GET = [ 'page' => $page ];
	$warnings = [];
	set_error_handler( static function ( int $no, string $str ) use ( &$warnings ): bool {
		$warnings[] = $no . ':' . $str;
		return true;
	} );
	$thrown = null;
	try {
		YSNewebpaySettings::enqueue_assets( 'toplevel_page_other' );
	} catch ( \Throwable $error ) {
		$thrown = get_class( $error ) . ':' . $error->getMessage();
	} finally {
		restore_error_handler();
	}
	return [ $GLOBALS['provider_settings_enqueued'], $warnings, $thrown ];
};
$page_string = $enqueue_with_page( 'ys-provider-newebpay' );
check_provider_settings( 'string page parameter on another hook still enqueues the test-connection script',
	[ 'ys-ec-newebpay-test-connection' ] === $page_string[0] && [] === $page_string[1] && null === $page_string[2] );
foreach ( [ 'list' => [ 'ys-provider-newebpay' ], 'empty' => [] ] as $page_label => $page_value ) {
	$page_array = $enqueue_with_page( $page_value );
	check_provider_settings( $page_label . ' page parameter enqueues nothing without warning',
		[] === $page_array[0] && [] === $page_array[1] && null === $page_array[2] );
}

printf( "%d PASS / %d FAIL\n", $GLOBALS['assertions']['pass'], $GLOBALS['assertions']['fail'] );
exit( $GLOBALS['assertions']['fail'] ? 1 : 0 );
