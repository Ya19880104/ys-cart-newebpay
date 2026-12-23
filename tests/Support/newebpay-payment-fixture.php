<?php
/**
 * 藍新付款測具共用的環境：外掛真碼（用戶端、付款表單、回呼控制器與處理、對帳器）加 YS CART 真的付款生命週期。
 *
 * 訂單表是 YS CART 的 tests/regression/_v26999_payment_settlement_fixture.php（記憶體），另補外掛自己的付款明細 CAS
 * 與付款編號索引兩種 SQL。呼叫端用 --core=<YS CART 根目錄> 指定核心，--root=<外掛根目錄> 指定要測的外掛（沒給就是這一份）。
 * 沒給 --core 時印 SKIP 並以 0 結束。
 *
 * 給呼叫端的變數：$core、$plugin、$check、$pass、$fail、$reset、$now、$client、$hooks，以及
 *   $encrypt  照藍新 32 位元組補位加密；$post 藍新 form post 的欄位；
 *   $seed     一張用藍新付款、表單已送出的訂單；$number／$old_no 目前與先前那一次的商店訂單編號；
 *   $return   顧客的瀏覽器帶著藍新的內容回到本站，回傳導去的網址；$notify 付款通知，回傳 HTTP 狀態碼；
 *   $thankyou 這張單的感謝頁網址；$moves 這張單轉過幾次狀態。
 * wp_remote_post 的回應放在 $GLOBALS['nw_http_response']：陣列、WP_Error，或收 ( 網址, 參數 ) 的 Closure。
 * REST 網址的前段可用 $GLOBALS['nw_rest_root'] 換掉。
 * add_filter()／add_action() 掛的東西照優先順序真的呼叫；什麼都沒掛時和 YS CART 夾具的替身一樣（濾鏡原樣回傳）。
 */

$opts   = getopt( '', [ 'core:', 'root:' ] );
$core   = is_string( $opts['core'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['core'] ), '/' ) : '';
$plugin = is_string( $opts['root'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['root'] ), '/' ) : str_replace( '\\', '/', dirname( __DIR__, 2 ) );
if ( '' === $core ) {
	echo 'SKIP ' . basename( (string) ( $_SERVER['argv'][0] ?? '' ), '.php' ) . ": --core not given\n";
	exit( 0 );
}
$creg = $core . '/tests/regression';
if ( ! is_file( $creg . '/_v26999_payment_settlement_fixture.php' ) || ! extension_loaded( 'openssl' ) || ! extension_loaded( 'mbstring' ) ) {
	fwrite( STDERR, "core fixture, openssl or mbstring missing\n" );
	exit( 2 );
}

final class NwRedirect extends RuntimeException {}

require_once __DIR__ . '/newebpay-plugin-sql.php';
require_once $creg . '/_payment_detail_json_fixture.php';
define( 'P_REAL_LIFECYCLE', true );
eval( <<<'PHP'
namespace YangSheep\Ecommerce\Services\Payment {
 final class YSPaymentEffects {
  public const KEY='_test_paid_effects'; public const PAID_EFFECTS=[];
  public const PAYUNI_CARD_RECOVERY='test_recovery';
  public static function receipt_id(int $id,string $target,array $detail):string{return '';}
  public static function plan_in_detail(array $detail,int $id,string $target,array $effects,?string $time=null):array{return $detail;}
  public static function receipt(array $detail,string $id):array{return [];}
 }
}
namespace YangSheep\Ecommerce\Bootstrap {
 final class YSOrderStatusEventRuntime {
  public static array $drained=[];
  public static function drain_order_now(int $id):array{self::$drained[]=$id;return ['success'=>true,'outcome'=>'drained','completed'=>0];}
 }
}
namespace YangSheep\Ecommerce\Security {
 final class YSInboundPermission {}
 final class YSRateLimiter { public static function check(string $action,int $limit,int $window):bool{return true;} }
 final class YSWebhookGuard { public static function verify_ip(string $provider):bool{return true;} }
}
PHP );

$fixture = (string) file_get_contents( $creg . '/_v26999_payment_settlement_fixture.php' );
$fixture = str_replace( '__DIR__', var_export( $creg, true ), $fixture );
$seam    = static function ( string $search, string $replace, string $label ) use ( &$fixture ): void {
	$fixture = str_replace( $search, $replace, $fixture, $hits );
	if ( 1 !== $hits ) {
		throw new RuntimeException( $label . ' fixture drift: ' . $hits );
	}
};
$seam( "\t\t\t\$expected = 'SELECT /* ys_refund_freeze_option_read */", <<<'PHP'
            if (1===preg_match('/^SELECT (status, payment_detail, total(?:, (?:gateway_id|payment_method|gateway_trade_no|customer_id|user_id|subscription_period_key|paid_at))*) FROM wp_ys_ec_orders WHERE id = %d$/D',$sql,$projection)
                &&1===count($args)&&is_int($args[0])) {
                $row=\YangSheep\Ecommerce\Models\YSOrder::$rows[$args[0]]??null;
                if(!is_array($row)){return null;}
                return (object)array_intersect_key($row,array_fill_keys(explode(', ',$projection[1]),true));
            }
PHP
		. "\n\t\t\t\$expected = 'SELECT /* ys_refund_freeze_option_read */", 'lifecycle projection' );
$seam(
	"\t\tpublic static function read( int \$id, ?object \$db = null, ?array \$fence = null ): ?array {",
		"\t\tpublic static function idle_session_matches( object \$db, array \$fence ): bool { return \$fence === self::capture_idle_session( \$db ); }\n"
			. "\t\tpublic static function read_idle( int \$id, object \$db, array \$idle ): ?array { return self::idle_session_matches( \$db, \$idle ) ? self::read( \$id ) : null; }\n"
			. "\t\tpublic static function read( int \$id, ?object \$db = null, ?array \$fence = null ): ?array {",
	'idle read'
);
// YS CART 把純量欄位和狀態寫在同一句，第一次轉成已付款時同一句記付款時間；夾具沒有這兩件。
$seam( '?string $expected_total = null, array $expected_values = [] ): string {', '?string $expected_total = null, array $expected_values = [] ): string { $nw_extra = $extra;', 'transition columns' );
$seam( "self::\$rows[ \$id ]['payment_detail'] = \$next_detail;",
	"self::\$rows[ \$id ]['payment_detail'] = \$next_detail; foreach ( \$nw_extra as \$nw_k => \$nw_v ) { self::\$rows[ \$id ][ \$nw_k ] = \$nw_v; } if ( 'processing' === \$status && null === ( \$row['paid_at'] ?? null ) ) { self::\$rows[ \$id ]['paid_at'] = \\current_time( 'mysql' ); }", 'transition write' );
$seam( "public static function table(): string { return 'wp_ys_ec_orders'; }",
	"public static function table(): string { return 'wp_ys_ec_orders'; }\n"
		. "\t\tpublic static array \$tks = [];\n"
		. "\t\tpublic static function update( int \$id, array \$data ): bool { if ( ! isset( self::\$rows[ \$id ] ) ) { return false; } self::\$rows[ \$id ] = \$data + self::\$rows[ \$id ]; return true; }\n"
		. "\t\tpublic static function generate_order_key( int \$id, string \$number ): string { return md5( 'nw-test|' . \$id . '|' . \$number ); }\n"
		. "\t\tpublic static function verify_order_key( int \$id, string \$key ): bool { \$o = self::\$rows[ \$id ] ?? null; return null !== \$o && hash_equals( self::generate_order_key( \$id, (string) \$o['order_number'] ), \$key ); }\n"
		. "\t\tpublic static function issue_tks_token( int \$id ): void { self::\$tks[] = \$id; }", 'order key' );
$seam( "\t\t\t\$fence = \$this->refund_session_sql();", "\t\t\t\$nw_rows = \\nw_plugin_query( \$sql, \$args ); if ( null !== \$nw_rows ) { return \$nw_rows; }\n\t\t\t\$fence = \$this->refund_session_sql();", 'plugin query' );
$seam( "\t\t\t\$rows = array_values( YSOrder::\$rows );", "\t\t\t\$nw_found = \\nw_index_lookup( \$sql, \$args ); if ( null !== \$nw_found ) { return \$nw_found; }\n\t\t\t\$rows = array_values( YSOrder::\$rows );", 'index lookup' );
$seam(
	'public static function log_order_event( int $id, string $action, array $data = [] ): void { self::$events[] = [ $id, $action, $data ]; }',
	'public static function log_order_event( int $id, string $action, array $data = [] ): void { self::$events[] = [ $id, $action, $data ]; }'
		. "\n\t\tpublic static array \$once = [];"
		. "\n\t\tpublic static function log_order_event_once( int \$id, string \$action, string \$key, array \$data = [] ): bool { if ( isset( self::\$once[ \$id ][ \$key ] ) ) { return true; } self::\$once[ \$id ][ \$key ] = true; self::\$events[] = [ \$id, \$action, \$data ]; return true; }",
	'order event once'
);
// YS CART 夾具的濾鏡是空的、付款明細替身不寫純量欄位；這兩件會影響重付要不要開放，照產品補上。
$seam( 'function apply_filters( string $name, mixed $value, mixed ...$args ): mixed { unset( $name, $args ); return $value; }',
	'function apply_filters( string $name, mixed $value, mixed ...$args ): mixed { foreach ( \nw_hooks_of( $name ) as [ $nw_cb, $nw_n ] ) { $value = $nw_cb( ...array_slice( [ $value, ...$args ], 0, $nw_n ) ); } return $value; }', 'filters' );
$seam( 'if ( is_callable( $cb ) ) { $cb( ...$args ); } }',
	'if ( is_callable( $cb ) ) { $cb( ...$args ); } foreach ( \nw_hooks_of( $name ) as [ $nw_cb, $nw_n ] ) { $nw_cb( ...array_slice( $args, 0, $nw_n ) ); } }', 'actions' );
$seam( 'unset( $guard, $columns, $expected_values, $db, $fence, $idle, $compare );',
	'unset( $guard, $expected_values, $db, $fence, $idle, $compare ); if ( "" === (string) ( $columns["gateway_trade_no"] ?? "" ) ) { unset( $columns["gateway_trade_no"] ); }', 'store columns' );
$seam( '$next = $mutator( $detail, $attempt, $decision, (object) $row );',
	'$nw_trade = (string) ( $row["gateway_trade_no"] ?? "" ); if ( isset( $columns["gateway_trade_no"] ) && "" !== $nw_trade && $nw_trade !== (string) $columns["gateway_trade_no"] ) { return YSPaymentDetailResult::make( YSPaymentDetailResult::ABORTED, self::SCALAR_CONFLICT ); }'
		. ' $next = $mutator( $detail, $attempt, $decision, (object) $row );', 'store trade owner' );
$seam( 'if ( $next === $detail ) {',
	'if ( $next === $detail && [] === array_diff_assoc( array_map( "strval", $columns ), array_map( "strval", array_intersect_key( $row, $columns ) ) ) ) {', 'store no-op' );
$seam( '++self::$writes;', 'foreach ( $columns as $nw_c => $nw_cv ) { YSOrder::$rows[ $id ][ $nw_c ] = (string) $nw_cv; } ++self::$writes;', 'store column write' );
eval( '?>' . $fixture );
require_once $core . '/tests/Support/src-autoload.php';
require_once p_src( 'Utils/YSPriceHelper.php' );
require_once p_src( 'Enums/YSOrderStatus.php' );
require_once p_src( 'Services/Payment/YSPaymentLifecycleService.php' );
require_once p_src( 'Handlers/YSCheckoutHandler.php' );

spl_autoload_register( static function ( string $class ) use ( $plugin ): void {
	$prefix = 'YangSheep\\YSCartNewebpay\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = $plugin . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
} );

defined( 'AUTH_KEY' ) || define( 'AUTH_KEY', 'v1120-test-auth-key-not-a-secret' );
preg_match( "/define\( 'YS_ECOMMERCE_VERSION', '([^']+)' \)/", (string) file_get_contents( $core . '/ys-cart.php' ), $version );
defined( 'YS_ECOMMERCE_VERSION' ) || define( 'YS_ECOMMERCE_VERSION', $version[1] ?? '0' );
preg_match( "/define\( 'YS_CART_NEWEBPAY_VERSION', '([^']+)' \)/", (string) file_get_contents( $plugin . '/ys-cart-newebpay.php' ), $version );
define( 'YS_CART_NEWEBPAY_VERSION', $version[1] ?? '' );
define( 'YS_CART_NEWEBPAY_DIR', $plugin . '/' );
define( 'YS_CART_NEWEBPAY_BASENAME', 'ys-cart-newebpay/ys-cart-newebpay.php' );

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( mixed $text ): string { return esc_html( $text ); }
}
/** add_filter()／add_action() 掛在這個名稱上的東西，照優先順序。 @return list<array{0:callable,1:int}> */
function nw_hooks_of( string $name ): array {
	$hooks = $GLOBALS['nw_hooks'][ $name ] ?? [];
	ksort( $hooks );
	return array_merge( ...array_values( $hooks ) );
}
function add_filter( string $name, callable $callback, int $priority = 10, int $accepted = 1 ): bool { $GLOBALS['nw_hooks'][ $name ][ $priority ][] = [ $callback, $accepted ]; return true; }
function add_action( string $name, callable $callback, int $priority = 10, int $accepted = 1 ): bool { return add_filter( $name, $callback, $priority, $accepted ); }
function has_action( string $name, mixed $callback = false ): bool { return [] !== nw_hooks_of( $name ); }
function absint( mixed $value ): int { return abs( (int) $value ); }
function wp_generate_uuid4(): string { return '00000000-0000-4000-8000-' . str_pad( (string) ( $GLOBALS['nw_uuid'] = ( $GLOBALS['nw_uuid'] ?? 0 ) + 1 ), 12, '0', STR_PAD_LEFT ); }
function is_email( mixed $value ): bool { return is_string( $value ) && str_contains( $value, '@' ); }
function rest_url( string $path = '' ): string { return ( $GLOBALS['nw_rest_root'] ?? 'https://shop.example/wp-json/' ) . ltrim( $path, '/' ); }
function add_query_arg( array $args, string $url ): string { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args ); }
function wp_safe_redirect( string $url ): void { throw new NwRedirect( $url ); }
final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}
function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
final class WP_REST_Request {
	public function __construct( private array $params ) {}
	public function get_params(): array { return $this->params; }
	public function get_param( string $key ): mixed { return $this->params[ $key ] ?? null; }
	public function get_body(): string { return http_build_query( $this->params ); }
	public function get_header( string $name ): ?string { return null; }
}
final class WP_REST_Response {
	public function __construct( private mixed $data = null, private int $status = 200 ) {}
	public function get_data(): mixed { return $this->data; }
	public function get_status(): int { return $this->status; }
}
function wp_remote_post( string $url, array $args = [] ): mixed { $GLOBALS['nw_http'][] = [ $url, $args ]; $nw_reply = $GLOBALS['nw_http_response']; return $nw_reply instanceof Closure ? $nw_reply( $url, $args ) : $nw_reply; }
function wp_remote_retrieve_response_code( mixed $response ): int { return (int) ( $response['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( mixed $response ): string { return (string) ( $response['body'] ?? '' ); }

use YangSheep\Ecommerce\Models\YSOrder as O;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
use YangSheep\YSCartNewebpay\Api\YSNewebpayCallbackController as Controller;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayClient as Client;

echo 'MODE core=' . YS_ECOMMERCE_VERSION . "\n";

$pass  = 0;
$fail  = 0;
$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
	if ( $ok ) { ++$pass; echo "PASS {$label}\n"; return; }
	++$fail; echo "FAIL {$label} " . json_encode( $diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) . "\n";
};

// 手冊範例的商店（p.19–25）：公開在手冊裡的示範金鑰。
const NW_MID = 'MS127874575';
const NW_KEY = 'Fs5cX1TGqYM2PpdbE14a9H83YQSQF5jn';
const NW_IV  = 'C6AcmfqJILwgnhIP';

$hooks = [];
$reset = static function () use ( &$hooks ): void {
	p_reset();
	\YangSheep\Ecommerce\Admin\YSOrderAdmin::$once = [];
	$hooks = [];
	O::$tks = [];
	$GLOBALS['nw_index'] = [];
	$GLOBALS['nw_http']  = [];
	$GLOBALS['p_actions'] = [ 'ys_newebpay_payment_status_changed' => static function ( ...$args ) use ( &$hooks ): void { $hooks[] = $args; } ];
	foreach ( [ 'enabled' => '1', 'test_mode' => '1', 'merchant_id' => NW_MID, 'hash_key' => NW_KEY, 'hash_iv' => NW_IV ] as $key => $value ) {
		\YangSheep\Ecommerce\YSEcommerce::$settings[ 'ys_ec_newebpay_' . $key ] = $value;
	}
};
$reset();
$now    = (int) $GLOBALS['p_now'];
$client = new Client();

/** 照藍新：以 32 位元組為一塊補位，再加密。$pad 指定補位長度（1～32）時照指定的補。 */
$encrypt = static function ( string $plain, ?int $pad = null ): string {
	$pad ??= 32 - strlen( $plain ) % 32;
	return bin2hex( (string) openssl_encrypt( $plain . str_repeat( chr( $pad ), $pad ), 'AES-256-CBC', NW_KEY, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, NW_IV ) );
};
$number = static fn ( int $id ): string => 'YS' . $id . 'T1700000500';
$old_no = static fn ( int $id ): string => 'YS' . $id . 'T1700000000';
/** 一張用藍新付款、表單已送出的訂單。 */
$seed = static function ( int $id, string $gateway, array $row = [], array $extra = [] ) use ( $now, $number ): void {
	$attempt  = [ 'id' => '', 'generation' => 2, 'nonce' => str_repeat( 'b', 32 ), 'provider' => 'newebpay', 'gateway_id' => $gateway, 'started_at' => p_site( $now - 600 ) ];
	$dispatch = [ 'state' => 'submitted', 'submitted_at' => $now - 500 ] + Dispatch::make( $id, $attempt, $gateway )['record'];
	p_seed( $id, $extra + [
		'ys_payment_attempt' => $attempt, 'ys_payment_dispatch' => $dispatch, 'mer_trade_no' => $number( $id ), 'newebpay_merchant_order_no' => $number( $id ),
		'newebpay_operation_key' => Dispatch::operation_key( $id, $attempt ), 'newebpay_method' => substr( $gateway, 15 ), 'newebpay_test_mode' => '1',
		'newebpay_form_created_at' => p_site( $now - 500 ), 'payment_provider' => 'newebpay',
	], $row + [
		'status' => 'pending', 'payment_method' => $gateway, 'gateway_id' => $gateway, 'gateway_trade_no' => $number( $id ), 'currency' => 'TWD', 'paid_at' => null, 'total' => '1000.00',
		'cvs_store_id' => 'PICKUP001', 'cvs_store_name' => '取貨門市', 'cvs_store_addr' => '取貨地址',
	] );
};
/** 藍新 form post 的欄位；補位長度固定 25，openssl 內建的去補位解不開。 */
$post = static function ( array $payload ) use ( $encrypt, $client ): array {
	$plain = (string) json_encode( $payload );
	while ( 25 !== 32 - strlen( $plain ) % 32 ) {
		$plain .= ' ';
	}
	$info = $encrypt( $plain );
	return [ 'Status' => $payload['Status'], 'MerchantID' => NW_MID, 'Version' => '2.3', 'TradeInfo' => $info, 'TradeSha' => $client->generate_trade_sha( $info ) ];
};
/** 顧客的瀏覽器帶著藍新的內容回到本站；回傳導去的網址。 */
$return = static function ( array $params ): string {
	try {
		$response = Controller::handle_return( new WP_REST_Request( $params ) );
		return 'no redirect ' . get_class( $response );
	} catch ( NwRedirect $redirect ) {
		return $redirect->getMessage();
	}
};
$notify   = static fn ( array $params ): int => Controller::handle_notify( new WP_REST_Request( $params ) )->get_status();
$thankyou = static fn ( int $id ): string => 'https://shop.example/thankyou/?order=' . $id . '&key=' . O::generate_order_key( $id, 'P' . $id );
$moves    = static fn ( int $id ): int => count( array_filter( O::$transitions, static fn ( array $t ): bool => $id === $t['id'] ) );
