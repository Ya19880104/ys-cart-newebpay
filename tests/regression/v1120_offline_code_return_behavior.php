<?php
/**
 * 1.1.2：ATM、超商代碼、超商條碼取號後，本站要拿得到繳費資料。
 *
 * 跑外掛真碼（用戶端加解密、付款表單、回呼控制器、回呼處理、對帳器、條碼顯示）加 YS CART 真的付款生命週期與
 * YSOfflinePaymentInfo（感謝頁、會員訂單明細共用的繳費資訊）。訂單表是 YS CART 的
 * tests/regression/_v26999_payment_settlement_fixture.php（記憶體），另補外掛自己的付款明細 CAS 與付款編號索引兩種 SQL。
 *
 * 輸入照藍新《線上交易─幕前支付技術串接手冊》NDNF-1.1.9：加解密與單筆查詢用手冊的範例原文（p.19–25、p.57、p.59–60），
 * 取號回傳用 4.2.3（p.50–51）的欄位，密文用手冊範例的 HashKey、HashIV、商店代號加密，補位照藍新的 32 位元組。
 *
 *   V  解密：手冊範例解得回原文；補位 1～32 都解得開；補位壞掉、長度不對、不是十六進位都回 null。送出的加密維持手冊範例。
 *   F  付款表單：取號類付款方式帶 CustomerURL，其他不帶。
 *   T  取號回傳經過真的回傳入口（驗章、解密、找單、落帳、導頁）：訂單變等候付款、記下帳號／代碼／條碼／銀行／期限、
 *      導到這張單的感謝頁，YSOfflinePaymentInfo 讀得到；沒有入帳。
 *   K  重送、遲到、先前付款嘗試、已付款與已取消的單：不重複、不改壞。
 *   Q  瀏覽器沒回來時，付款對帳的查詢結果也補得回繳費資料。
 *   B  超商條碼：掃得到的 Code 39，只加在已經顯示這組代碼的頁面。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp -d extension_dir=<ext> -d extension=openssl -d extension=mbstring
 *       tests/regression/v1120_offline_code_return_behavior.php --core=<YS CART 根目錄> [--root=<外掛根目錄>]
 * 沒給 --core 時印 SKIP 並以 0 結束。
 */
declare( strict_types = 1 );

$opts   = getopt( '', [ 'core:', 'root:' ] );
$core   = is_string( $opts['core'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['core'] ), '/' ) : '';
$plugin = is_string( $opts['root'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['root'] ), '/' ) : str_replace( '\\', '/', dirname( __DIR__, 2 ) );
if ( '' === $core ) {
	echo "SKIP v1120 offline code return: --core not given\n";
	exit( 0 );
}
$creg = $core . '/tests/regression';
if ( ! is_file( $creg . '/_v26999_payment_settlement_fixture.php' ) || ! extension_loaded( 'openssl' ) || ! extension_loaded( 'mbstring' ) ) {
	fwrite( STDERR, "core fixture, openssl or mbstring missing\n" );
	exit( 2 );
}

final class NwRedirect extends RuntimeException {}

/** 外掛自己送出的兩種 SQL：付款明細 CAS、付款編號索引。其他交給夾具。 */
function nw_plugin_query( string $sql, array $args ): ?int {
	if ( 1 === preg_match( '/^UPDATE wp_ys_ec_orders SET payment_detail = %s((?:, `[a-z_]+` = %s)*) WHERE id = %d AND CAST\(payment_detail AS BINARY\) = CAST\(%s AS BINARY\)$/D', $sql, $match ) ) {
		preg_match_all( '/`([a-z_]+)`/', $match[1], $columns );
		$old = array_pop( $args );
		$id  = array_pop( $args );
		$row = \YangSheep\Ecommerce\Models\YSOrder::$rows[ $id ] ?? null;
		if ( null === $row || $old !== ( $row['payment_detail'] ?? null ) ) {
			return 0;
		}
		$row['payment_detail'] = array_shift( $args );
		foreach ( $columns[1] as $index => $column ) {
			$row[ $column ] = $args[ $index ];
		}
		\YangSheep\Ecommerce\Models\YSOrder::$rows[ $id ] = $row;
		return 1;
	}
	if ( str_starts_with( $sql, 'INSERT INTO wp_ys_ec_order_payment_reference_index ' ) ) {
		$GLOBALS['nw_index'][ $args[0] . '|' . $args[1] ] ??= $args[2];
		return 1;
	}
	return null;
}
/** @return list<object>|null */
function nw_index_lookup( string $sql, array $args ): ?array {
	if ( ! str_contains( $sql, 'FROM wp_ys_ec_order_payment_reference_index AS r' ) ) {
		return null;
	}
	$id = $GLOBALS['nw_index'][ $args[0] . '|' . $args[1] ] ?? null;
	return null === $id ? [] : [ (object) \YangSheep\Ecommerce\Models\YSOrder::$rows[ $id ] ];
}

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

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( mixed $text ): string { return esc_html( $text ); }
}
function absint( mixed $value ): int { return abs( (int) $value ); }
function is_email( mixed $value ): bool { return is_string( $value ) && str_contains( $value, '@' ); }
function rest_url( string $path = '' ): string { return 'https://shop.example/wp-json/' . ltrim( $path, '/' ); }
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
function wp_remote_post( string $url, array $args = [] ): mixed { $GLOBALS['nw_http'][] = [ $url, $args ]; return $GLOBALS['nw_http_response']; }
function wp_remote_retrieve_response_code( mixed $response ): int { return (int) ( $response['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( mixed $response ): string { return (string) ( $response['body'] ?? '' ); }

use YangSheep\Ecommerce\Email\YSEmailManager as Mail;
use YangSheep\Ecommerce\Models\YSOrder as O;
use YangSheep\Ecommerce\Services\Payment\YSOfflinePaymentInfo as Info;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService as Lifecycle;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult as Reconciled;
use YangSheep\YSCartNewebpay\Api\YSNewebpayCallbackController as Controller;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayBarcodeDisplay as Barcode;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayClient as Client;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentReconciler as Reconciler;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayWebhookHandler as H;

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
	foreach ( [ 'test_mode' => '1', 'merchant_id' => NW_MID, 'hash_key' => NW_KEY, 'hash_iv' => NW_IV ] as $key => $value ) {
		\YangSheep\Ecommerce\YSEcommerce::$settings[ 'ys_ec_newebpay_' . $key ] = $value;
	}
};
$reset();
$now    = (int) $GLOBALS['p_now'];
$client = new Client();

// ── V：加解密 ────────────────────────────────────────────────────────────────────────────────────────
$official_info = 'ee11d1501e6dc8433c75988258f2343d11f4d0a423be672e8e02aaf373c53c2363aeffdb4992579693277359b3e449ebe644d2075fdfbc10150b1c40e7d24cb215febefdb85b16a5cde449f6b06c58a5510d31e8d34c95284d459ae4b52afc1509c2800976a5c0b99ef24cfd28a2dfc8004215a0c98a1d3c77707773c2f2132f9a9a4ce3475cb888c2ad372485971876f8e2fec0589927544c3463d30c785c2d3bd947c06c8c33cf43e131f57939e1f7e3b3d8c3f08a84f34ef1a67a08efe177f1e663ecc6bedc7f82640a1ced807b548633cfa72d060864271ec79854ee2f5a170aa902000e7c61d1269165de330fce7d10663d1668c711571776365bfdcd7ddc915dcb90d31a9f27af9b79a443ca8302e508b0dbaac817d44cfc44247ae613075dde4ac960f1bdff4173b915e4344bc4567bd32e86be7d796e6d9b9cf20476e4996e98ccc315f1ed03a34139f936797d971f2a3f90bc18f8a155a290bcbcf04f4277171c305bf554f5cba243154b30082748a81f2e5aa432ef9950cc9668cd4330ef7c37537a6dcb5e6ef01b4eca9705e4b097cf6913ee96e81d0389e5f775';
$official_sha  = 'C80876AEBAC0036268C0E240E5BFF69C0470DE9606EEE083C5C8DD64FDB3347A';
$official_text = 'Status=SUCCESS&Message=%E6%8E%88%E6%AC%8A%E6%88%90%E5%8A%9F&MerchantID=MS127874575&Amt=30&TradeNo=23092714215835071&MerchantOrderNo=Vanespl_ec_1695795668&RespondType=String&IP=123.51.237.115&EscrowBank=HNCB&PaymentType=CREDIT&RespondCode=00&Auth=115468&Card6No=400022&Card4No=1111&Exp=2609&AuthBank=KGI&TokenUseStatus=0&InstFirst=0&InstEach=0&Inst=0&ECI=&PayTime=2023-09-27+14%3A21%3A59&PaymentMethod=CREDIT';
$signed        = null;
$decoded       = $client->verify_and_decode_callback( [ 'TradeInfo' => $official_info, 'TradeSha' => $official_sha ], $signed );
$check( true === $signed && $official_text === $client->decrypt_trade_info( $official_info ) && 'Vanespl_ec_1695795668' === ( $decoded['MerchantOrderNo'] ?? null ) && '授權成功' === ( $decoded['Message'] ?? null ),
	'V1 the manual example (p.23-25) verifies and decrypts to the plain text printed in the manual', [ $signed, $client->decrypt_trade_info( $official_info ) ] );

/** 照藍新：以 32 位元組為一塊補位，再加密。$pad 指定補位長度（1～32）時照指定的補。 */
$encrypt = static function ( string $plain, ?int $pad = null ): string {
	$pad ??= 32 - strlen( $plain ) % 32;
	return bin2hex( (string) openssl_encrypt( $plain . str_repeat( chr( $pad ), $pad ), 'AES-256-CBC', NW_KEY, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, NW_IV ) );
};
$broken = [];
for ( $pad = 1; $pad <= 32; ++$pad ) {
	$plain = 'Status=SUCCESS&TradeNo=' . str_repeat( '7', 64 - 23 - $pad );
	if ( $plain !== $client->decrypt_trade_info( $encrypt( $plain ) ) ) {
		$broken[] = $pad;
	}
}
$check( [] === $broken, 'V2 every padding length of a 32-byte block (1 to 32) decrypts', $broken );
$raw_encrypt = static fn ( string $block ): string => bin2hex( (string) openssl_encrypt( $block, 'AES-256-CBC', NW_KEY, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, NW_IV ) );
$bad = [
	'zero'         => $client->decrypt_trade_info( $raw_encrypt( str_repeat( 'a', 31 ) . chr( 0 ) ) ),
	'over 32'      => $client->decrypt_trade_info( $raw_encrypt( str_repeat( 'a', 15 ) . str_repeat( chr( 33 ), 33 ) ) ),
	'inconsistent' => $client->decrypt_trade_info( $raw_encrypt( str_repeat( 'a', 30 ) . chr( 3 ) . chr( 4 ) ) ),
	'longer'       => $client->decrypt_trade_info( $raw_encrypt( str_repeat( chr( 20 ), 16 ) ) ),
	'length'       => $client->decrypt_trade_info( substr( $official_info, 0, 60 ) ),
	'hex'          => $client->decrypt_trade_info( 'not-hex' ),
	'empty'        => $client->decrypt_trade_info( '' ),
];
$check( [] === array_filter( $bad, static fn ( mixed $value ): bool => null !== $value ), 'V3 broken padding, a broken length and text that is not hex decrypt to nothing', $bad );
$request_data = [ 'MerchantID' => NW_MID, 'RespondType' => 'String', 'TimeStamp' => '1695795410', 'Version' => '2.0', 'MerchantOrderNo' => 'Vanespl_ec_1695795410', 'Amt' => '30', 'ItemDesc' => 'test', 'NotifyURL' => 'https://webhook.site/d4db5ad1-2278-466a-9d66-78585c0dbadb' ];
$request_info = 'f79eac33c4f3245d58f17b544c5d38b09457a6d77e77bae6f10fcc7236fe153ccef1a80001c0746afc063a7570f80ad970d8a32c72332c9ec5547410188007876bdca2bafa52d07d31b6b183f2204d6e4feee6d245e286ab198cf95422ad5843c7696fc943cbb65979ad207607d4b5d97dac4a90ccd5e7a37adb7d7062e838be09d94e8c5dfa145c048e17feabe58c2e310792f0f50f5af32961ffb07ff6649ae1021ad558242551de5f09316e3182e198775e5d1ad5b66a70be290004de750fa85d86b0c2f087b40005d89e048be2ab6fd83f1c522494c093426a10a1f73fe4';
$check( $request_info === $client->encrypt_trade_info( $request_data ) && '84E4D9F96537E029F8450BE1E759080F9AF6995921B7F6F9AAFDDD2C36E7B287' === $client->generate_trade_sha( $request_info ),
	'V4 requests are still encrypted exactly as the manual example (p.19-21)', $client->encrypt_trade_info( $request_data ) );

// ── 訂單與回傳 ───────────────────────────────────────────────────────────────────────────────────────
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
/** 取號完成的回傳（手冊 4.2.3，p.50–51）。 */
$issued = static fn ( string $order_no, string $type, string $trade, array $fields, string $status = 'SUCCESS' ): array => [
	'Status' => $status, 'Message' => '取號成功',
	'Result' => $fields + [ 'MerchantID' => NW_MID, 'Amt' => 1000, 'TradeNo' => $trade, 'MerchantOrderNo' => $order_no, 'RespondType' => 'JSON', 'PaymentType' => $type, 'ExpireDate' => '2026-12-25', 'ExpireTime' => '235959' ],
];
$atm     = [ 'BankCode' => '012', 'CodeNo' => '9103522175887271' ];
$cvs     = [ 'CodeNo' => 'LLL22251222001' ];
$barcode = [ 'Barcode_1' => '151225C71', 'Barcode_2' => '1412200000000001', 'Barcode_3' => '122515000001000' ];
$paid_at_bank = static fn ( string $order_no, string $type, string $trade, array $fields = [] ): array => [
	'Status' => 'SUCCESS', 'Message' => '付款成功',
	'Result' => $fields + [ 'MerchantID' => NW_MID, 'Amt' => 1000, 'TradeNo' => $trade, 'MerchantOrderNo' => $order_no, 'RespondType' => 'JSON', 'PaymentType' => $type, 'PayTime' => '2026-12-23 09:15:00', 'EscrowBank' => 'HNCB' ],
];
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
$info_of  = static fn ( int $id ): array => (array) Info::from_order( O::find( $id ) );
$pickup   = static fn ( int $id ): array => [ O::$rows[ $id ]['cvs_store_id'], O::$rows[ $id ]['cvs_store_name'], O::$rows[ $id ]['cvs_store_addr'] ];
$moves    = static fn ( int $id ): int => count( array_filter( O::$transitions, static fn ( array $t ): bool => $id === $t['id'] ) );
$facts    = static fn ( int $id ): array => [ 'row' => array_diff_key( O::$rows[ $id ] ?? [], [ 'payment_detail' => 1 ] ), 'detail' => array_diff_key( p_detail_of( $id ), [ 'ys_payment_dispatch' => 1 ] ), 'moves' => $moves( $id ), 'mails' => count( Mail::$sent ), 'logs' => array_slice( \YangSheep\Ecommerce\Utils\YSLogger::$entries, -4 ) ];
$unpaid   = static fn ( int $id ): bool => null === O::$rows[ $id ]['paid_at'] && ! isset( p_detail_of( $id )['_ys_newebpay_completed_trade_no'] ) && ! isset( p_detail_of( $id )['_ys_newebpay_late_settlements'] ) && 0 === count( Mail::$sent );

// ── F：付款表單 ─────────────────────────────────────────────────────────────────────────────────────
$namespace = 'YangSheep\\YSCartNewebpay\\Gateway\\Newebpay\\YSNewebpay';
$form_of   = static function ( int $id, string $short, string $gateway ) use ( $namespace, $now, $client ): array {
	$attempt = [ 'id' => '', 'generation' => 1, 'nonce' => str_repeat( 'c', 32 ), 'provider' => 'newebpay', 'gateway_id' => $gateway, 'started_at' => p_site( $now ) ];
	$made    = Dispatch::make( $id, $attempt, $gateway );
	p_seed( $id, [ 'ys_payment_attempt' => $attempt, 'ys_payment_dispatch' => $made['record'] ], [ 'payment_method' => $gateway, 'gateway_id' => $gateway, 'gateway_trade_no' => '' ] );
	$class  = $namespace . $short . 'Gateway';
	$result = Dispatch::with_context( $made['token'], $id, $made['operation_key'], static fn (): array => ( new $class() )->process_payment( $id ) );
	$sent   = [];
	parse_str( (string) $client->decrypt_trade_info( (string) ( $result['form_data']['fields']['TradeInfo'] ?? '' ) ), $sent );
	return [ 'success' => $result['success'] ?? null, 'message' => $result['message'] ?? null ] + $sent;
};
$reset();
foreach ( [ 801 => [ 'Atm', 'ys_ec_newebpay_atm' ], 802 => [ 'Cvs', 'ys_ec_newebpay_cvs' ], 803 => [ 'Barcode', 'ys_ec_newebpay_barcode' ] ] as $id => [ $short, $gateway ] ) {
	$form = $form_of( $id, $short, $gateway );
	$url  = (string) ( $form['CustomerURL'] ?? '' );
	$check( true === $form['success'] && 'https://shop.example/wp-json/ys-ecommerce/v1/newebpay/return' === strtok( $url, '?' ) && strlen( $url ) <= 200 && ( $form['ReturnURL'] ?? '' ) !== ( $form['NotifyURL'] ?? '' ) && ! str_contains( (string) $form['NotifyURL'], '?' ),
		"F {$short}: the payment form asks newebpay to send the issued code back to this site (CustomerURL, p.30)", $form );
}
$others = [];
foreach ( [ 804 => [ 'Credit', 'ys_ec_newebpay_credit' ], 805 => [ 'Installment', 'ys_ec_newebpay_installment' ], 806 => [ 'LinePay', 'ys_ec_newebpay_linepay' ], 807 => [ 'ApplePay', 'ys_ec_newebpay_applepay' ] ] as $id => [ $short, $gateway ] ) {
	$form = $form_of( $id, $short, $gateway );
	$others[ $short ] = true === $form['success'] && ! array_key_exists( 'CustomerURL', $form );
}
$check( [ 'Credit' => true, 'Installment' => true, 'LinePay' => true, 'ApplePay' => true ] === $others, 'F other methods do not send CustomerURL (there is no code to issue)', $others );

// ── T：取號回傳 ──────────────────────────────────────────────────────────────────────────────────────
$reset();
$seed( 811, 'ys_ec_newebpay_atm' );
$t1_post = $post( $issued( $number( 811 ), 'VACC', '26122218000000811', $atm ) );
$t1_url  = $return( $t1_post );
$t1      = p_detail_of( 811 );
$check( $thankyou( 811 ) === $t1_url && [ 811 ] === O::$tks && 'offline_payment' === O::$rows[811]['status'] && 1 === $moves( 811 ) && $unpaid( 811 )
	&& '26122218000000811' === O::$rows[811]['gateway_trade_no'] && 'atm' === ( $t1['payment_type'] ?? null ) && 1 === count( $hooks ) && 'pending_offline' === ( $hooks[0][3] ?? null ),
	'T1 an ATM code comes back: the order waits for payment, nothing is recorded as paid, and the customer lands on this order', [ $t1_url, $facts( 811 ), $hooks ] );
$t1_info = $info_of( 811 );
$check( true === ( $t1_info['is_atm'] ?? null ) && '012' === ( $t1_info['bank_code'] ?? null ) && '台北富邦銀行' === ( $t1_info['bank_name'] ?? null ) && '9103522175887271' === ( $t1_info['pay_no'] ?? null )
	&& '2026-12-25 23:59:59' === ( $t1_info['expire_date'] ?? null ) && 1000.0 === ( $t1_info['amount'] ?? null ),
	'T2 the thank-you page and the member order page show the bank, the account, the deadline and the amount', $t1_info );
$seed( 812, 'ys_ec_newebpay_cvs' );
$t3_url  = $return( $post( $issued( $number( 812 ), 'CVS', '26122218000000812', $cvs + [ 'StoreType' => '1', 'StoreID' => 'PAY7777' ] ) ) );
$t3_info = $info_of( 812 );
$check( $thankyou( 812 ) === $t3_url && 'offline_payment' === O::$rows[812]['status'] && $unpaid( 812 ) && false === ( $t3_info['is_atm'] ?? null ) && 'LLL22251222001' === ( $t3_info['pay_no'] ?? null ) && '2026-12-25 23:59:59' === ( $t3_info['expire_date'] ?? null ),
	'T3 a CVS code comes back: the code and the deadline are shown, nothing is recorded as paid', [ $t3_url, $t3_info, $facts( 812 ) ] );
$check( [ 'PICKUP001', '取貨門市', '取貨地址' ] === $pickup( 812 ) && ! isset( p_detail_of( 812 )['newebpay_store']['store_id'] ) && ! isset( p_detail_of( 812 )['shipping']['store_id'] ) && ! isset( p_detail_of( 812 )['shipping']['store_type'] ),
	'T4 StoreType and StoreID on a CVS code notice never become the pickup store', [ $pickup( 812 ), p_detail_of( 812 )['shipping'] ?? null ] );
$seed( 813, 'ys_ec_newebpay_barcode' );
$t5_url  = $return( $post( $issued( $number( 813 ), 'BARCODE', '26122218000000813', $barcode ) ) );
$t5_info = $info_of( 813 );
$check( $thankyou( 813 ) === $t5_url && 'offline_payment' === O::$rows[813]['status'] && $unpaid( 813 ) && '151225C71|1412200000000001|122515000001000' === ( $t5_info['pay_no'] ?? null ) && '2026-12-25 23:59:59' === ( $t5_info['expire_date'] ?? null ),
	'T5 a barcode comes back: the three segments and the deadline are shown', [ $t5_url, $t5_info, $facts( 813 ) ] );
// 只看內容，不看從哪個網址送來。
$seed( 814, 'ys_ec_newebpay_atm' );
$t6 = $notify( $post( $issued( $number( 814 ), 'VACC', '26122218000000814', $atm ) ) );
$check( 200 === $t6 && 'offline_payment' === O::$rows[814]['status'] && $unpaid( 814 ), 'T6 the same code notice sent to the notify address is still only a code, not a payment', [ $t6, $facts( 814 ) ] );
$t7 = $return( $post( $paid_at_bank( $number( 814 ), 'VACC', '26122218000000814', [ 'PayBankCode' => '012', 'PayerAccount5Code' => '12345' ] ) ) );
$check( $thankyou( 814 ) === $t7 && 'processing' === O::$rows[814]['status'] && '26122218000000814' === ( p_detail_of( 814 )['_ys_newebpay_completed_trade_no'] ?? null ),
	'T7 a paid notice sent to the return address is a payment (the address never decides)', [ $t7, $facts( 814 ) ] );
$seed( 815, 'ys_ec_newebpay_cvs' );
$t8 = H::handle( 815, $issued( $number( 815 ), 'CVS', '26122218000000815', $cvs, 'CUSTOM' ) );
$check( 'offline_payment' === O::$rows[815]['status'] && true === $t8['ack'] && 'LLL22251222001' === ( $info_of( 815 )['pay_no'] ?? null ), 'T8 an issued code whose status is CUSTOM is an issued code', [ $t8, $facts( 815 ) ] );
$seed( 816, 'ys_ec_newebpay_cvs' );
$t9 = H::handle( 816, $issued( $number( 816 ), 'CVS', '26122218000000816', [], 'CUSTOM' ) );
$check( 'failed' === O::$rows[816]['status'] && $unpaid( 816 ), 'T9 CUSTOM without any code is still a failure', [ $t9, $facts( 816 ) ] );
$seed( 817, 'ys_ec_newebpay_atm' );
$t10 = $return( $post( [ 'Status' => 'MPG03009', 'Message' => '交易失敗', 'Result' => [ 'MerchantID' => NW_MID, 'MerchantOrderNo' => $number( 817 ), 'Amt' => 1000, 'PaymentType' => 'VACC' ] ] ) );
$check( $thankyou( 817 ) === $t10 && 'failed' === O::$rows[817]['status'] && [] === $info_of( 817 ), 'T10 a refused code request fails the order and brings the customer back to it', [ $t10, $facts( 817 ) ] );

// ── K：重送、遲到、先前付款嘗試 ────────────────────────────────────────────────────────────────────────────
$reset();
$seed( 821, 'ys_ec_newebpay_atm' );
$k1_post = $post( $issued( $number( 821 ), 'VACC', '26122218000000821', $atm ) );
$return( $k1_post );
$k1_row  = O::$rows[821];
$k1_urls = [ $return( $k1_post ), $return( $k1_post ) ];
$check( 'offline_payment' === $k1_row['status'] && $k1_row === O::$rows[821] && [ $thankyou( 821 ), $thankyou( 821 ) ] === $k1_urls && 1 === $moves( 821 ) && 1 === count( $hooks ),
	'K1 reloading or going back (the same post again) changes nothing and moves the order only once, so the payment mail is sent once', [ $k1_urls, $facts( 821 ), $hooks ] );
// 收款後遲到的取號回傳。
$k2_notify = $notify( $post( $paid_at_bank( $number( 821 ), 'VACC', '26122218000000821', [ 'PayBankCode' => '012', 'PayerAccount5Code' => '12345' ] ) ) );
$k2_row    = O::$rows[821];
$k2_url    = $return( $k1_post );
$check( 200 === $k2_notify && 'processing' === $k2_row['status'] && null !== $k2_row['paid_at'] && $k2_row === O::$rows[821] && $thankyou( 821 ) === $k2_url,
	'K2 the notify payment completes the order; a late code notice afterwards changes nothing', [ $k2_notify, $k2_url, $facts( 821 ) ] );
$k3_again = $notify( $post( $paid_at_bank( $number( 821 ), 'VACC', '26122218000000821', [ 'PayBankCode' => '012', 'PayerAccount5Code' => '12345' ] ) ) );
$check( 200 === $k3_again && $k2_row === O::$rows[821] && 2 === $moves( 821 ), 'K3 the payment notice sent twice is recorded once', $facts( 821 ) );
foreach ( [ 822 => 'cancelled', 823 => 'timeout' ] as $id => $status ) {
	$seed( $id, 'ys_ec_newebpay_atm', [ 'status' => $status ] );
	$row = O::$rows[ $id ];
	$url = $return( $post( $issued( $number( $id ), 'VACC', '26122218000000' . $id, $atm ) ) );
	$check( $row === O::$rows[ $id ] && 0 === $moves( $id ) && $thankyou( $id ) === $url && $unpaid( $id ), "K4 a code notice for a {$status} order changes nothing", [ $url, $facts( $id ) ] );
}
// 顧客已改用另一次付款：先前那一次的號碼只留 log。
$old_attempt = [ 'id' => '', 'generation' => 1, 'nonce' => str_repeat( 'a', 32 ), 'provider' => 'newebpay', 'gateway_id' => 'ys_ec_newebpay_atm', 'started_at' => p_site( $now - 7200 ) ];
$seed( 824, 'ys_ec_newebpay_credit', [], [ 'ys_payment_attempt_history' => [ [ 'attempt' => $old_attempt, 'fields' => [ 'mer_trade_no' => $old_no( 824 ), 'newebpay_merchant_order_no' => $old_no( 824 ), 'newebpay_operation_key' => Dispatch::operation_key( 824, $old_attempt ), 'newebpay_method' => 'atm', 'newebpay_test_mode' => '1', 'payment_provider' => 'newebpay' ], 'retired_at' => p_site( $now - 600 ) ] ] ] );
$k5_row = O::$rows[824];
$k5_url = $return( $post( $issued( $old_no( 824 ), 'VACC', '26122218000000824', $atm ) ) );
$check( $k5_row === O::$rows[824] && 0 === $moves( 824 ) && $thankyou( 824 ) === $k5_url && [] === $info_of( 824 ), 'K5 a code issued for an earlier attempt writes no payment data and does not pull the order back to waiting', [ $k5_url, $facts( 824 ) ] );
// 取號後按上一頁重送付款表單：藍新用同一個商店訂單編號回失敗。
$again = static fn ( string $order_no, string $code, string $message ): array => [ 'Status' => $code, 'Message' => $message, 'Result' => [ 'MerchantID' => NW_MID, 'MerchantOrderNo' => $order_no, 'Amt' => 1000 ] ];
$seed( 825, 'ys_ec_newebpay_atm' );
$return( $post( $issued( $number( 825 ), 'VACC', '26122218000000825', $atm ) ) );
$k6_row = O::$rows[825];
$k6     = [ H::handle( 825, $again( $number( 825 ), 'MPG03008', '已存在相同的商店訂單編號' ) ), H::handle( 825, $again( $number( 825 ), 'MPG03009', '交易失敗' ) ) ];
$check( 'offline_payment' === $k6_row['status'] && $k6_row === O::$rows[825] && [ true, true ] === array_column( $k6, 'ack' ) && '9103522175887271' === ( $info_of( 825 )['pay_no'] ?? null ),
	'K6 resubmitting the payment form after a code was issued does not fail the order; the account still shows', [ $k6, $facts( 825 ) ] );
$seed( 826, 'ys_ec_newebpay_atm' );
$k7_row = O::$rows[826];
$k7     = H::handle( 826, $again( $number( 826 ), 'MPG03008', '已存在相同的商店訂單編號' ) );
$check( $k7_row === O::$rows[826] && true === $k7['ack'], 'K7 a duplicate order number answer before the code reached this site does not fail the order either', [ $k7, $facts( 826 ) ] );
$seed( 827, 'ys_ec_newebpay_credit' );
$k8 = H::handle( 827, $again( $number( 827 ), 'MPG03009', '交易失敗' ) );
$check( 'failed' === O::$rows[827]['status'] && 'mark_failed' === $k8['action'], 'K8 a declined card still fails the order', [ $k8, $facts( 827 ) ] );

// ── Q：付款對帳 ──────────────────────────────────────────────────────────────────────────────────────
$reset();
$query = static fn ( string $order_no, string $type, string $trade, string $pay_info ): array => [
	'Status' => 'SUCCESS', 'Message' => '查詢成功',
	'Result' => [ 'MerchantID' => NW_MID, 'Amt' => 1000, 'TradeNo' => $trade, 'MerchantOrderNo' => $order_no, 'TradeStatus' => '0', 'PaymentType' => $type, 'CreateTime' => '2026-12-22 18:00:00', 'PayTime' => '0000-00-00 00:00:00', 'PayInfo' => $pay_info, 'ExpireDate' => '2026-12-25 23:59:59', 'OrderStatus' => 0 ],
];
foreach ( [
	831 => [ 'ys_ec_newebpay_atm', 'VACC', '(031)1234567890', '1234567890', '031' ],
	832 => [ 'ys_ec_newebpay_cvs', 'CVS', 'LLL22251222001', 'LLL22251222001', '' ],
	833 => [ 'ys_ec_newebpay_barcode', 'BARCODE', '151225C71,1412200000000001,122515000001000', '151225C71|1412200000000001|122515000001000', '' ],
	834 => [ 'ys_ec_newebpay_atm', 'VACC', '1234567890', '', '' ],
] as $id => [ $gateway, $type, $pay_info, $pay_no, $bank ] ) {
	$seed( $id, $gateway );
	$GLOBALS['nw_http_response'] = [ 'response' => [ 'code' => 200 ], 'body' => json_encode( $query( $number( $id ), $type, '26122218000000' . $id, $pay_info ) ) ];
	$result = ( new Reconciler() )->reconcile( O::find( $id ) );
	$moved  = null !== $result->get_detail() ? Lifecycle::mark_pending_offline( $id, $result->get_detail(), 'cron_payment_reconcile' ) : [];
	$shown  = $info_of( $id );
	$check( Reconciled::ACTION_OFFLINE_PENDING === $result->get_action() && true === ( $moved['success'] ?? null ) && 'offline_payment' === O::$rows[ $id ]['status'] && $pay_no === (string) ( $shown['pay_no'] ?? '' ) && $bank === (string) ( $shown['bank_code'] ?? '' )
		&& ( '' === $pay_no || '2026-12-25 23:59:59' === $shown['expire_date'] ),
		'Q ' . $type . ( '' === $pay_no ? ' in another format is not shown as a code' : ': the payment data from the trade query (PayInfo, p.57) fills in when the browser never came back' ), [ $result->get_action(), $moved, $shown ] );
}

// ── B：超商條碼 ──────────────────────────────────────────────────────────────────────────────────────
/** 解回 SVG 裡的 Code 39。字碼表是公開的 Code 39 編碼（九條線，寬＝1），與外掛的表分開寫。 */
$scan = static function ( string $svg ): string {
	$alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ-. $/+%*';
	$codes    = [ 0x034, 0x121, 0x061, 0x160, 0x031, 0x130, 0x070, 0x025, 0x124, 0x064, 0x109, 0x049, 0x148, 0x019, 0x118, 0x058, 0x00D, 0x10C, 0x04C, 0x01C, 0x103, 0x043, 0x142, 0x013, 0x112, 0x052, 0x007, 0x106, 0x046, 0x016, 0x181, 0x0C1, 0x1C0, 0x091, 0x190, 0x0D0, 0x085, 0x184, 0x0C4, 0x0A8, 0x0A2, 0x08A, 0x02A, 0x094 ];
	preg_match_all( '/M(\d+) 0h(\d+)v/', $svg, $bars, PREG_SET_ORDER );
	$lines = [];
	$end   = null;
	foreach ( $bars as [ , $x, $width ] ) {
		if ( null !== $end ) {
			$lines[] = (int) $x - $end;
		}
		$lines[] = (int) $width;
		$end     = (int) $x + (int) $width;
	}
	if ( [] === $lines || 9 !== count( $lines ) % 10 ) {
		return '?';
	}
	$narrow = min( $lines );
	$text   = '';
	foreach ( array_chunk( $lines, 10 ) as $character ) {
		$value = 0;
		foreach ( array_slice( $character, 0, 9 ) as $line ) {
			$value = $value * 2 + ( $line >= 2 * $narrow ? 1 : 0 );
		}
		$at    = array_search( $value, $codes, true );
		$text .= false === $at ? '?' : $alphabet[ $at ];
	}
	return $text;
};
if ( ! class_exists( Barcode::class ) ) {
	$check( false, 'B barcodes are drawn for the three segments', 'class missing' );
} else {
	$reset();
	$seed( 841, 'ys_ec_newebpay_barcode' );
	$return( $post( $issued( $number( 841 ), 'BARCODE', '26122218000000841', $barcode ) ) );
	$page        = Info::render_section( O::find( 841 ) );
	$_GET        = [ 'view' => '841' ];
	$with        = Barcode::append_to_shortcode( $page, 'ys_ec_dashboard' );
	preg_match_all( '/<svg.*?<\/svg>/s', $with, $drawn );
	$check( [ '*151225C71*', '*1412200000000001*', '*122515000001000*' ] === array_map( $scan, $drawn[0] ) && str_contains( $page, '151225C71|1412200000000001|122515000001000' )
		&& strpos( $with, '<svg' ) > strpos( $with, '</dl>' ) && $page === preg_replace( '/<div class="ys-newebpay-barcodes".*?<\/div><\/div><\/div>/s', '', $with ),
		'B1 the member order page gets three Code 39 barcodes that scan back to the three segments, and the rest of the page is untouched', [ array_map( $scan, $drawn[0] ), $with ] );
	$_GET = [ 'order' => '841' ];
	$thanks = '<dl><div><dt>繳費代碼</dt><dd><code>151225C71|1412200000000001|122515000001000</code></dd></div></dl><p>後面</p>';
	$check( 3 === substr_count( Barcode::append_to_shortcode( $thanks, 'ys_ec_thankyou' ), '<svg' ) && str_ends_with( Barcode::append_to_shortcode( $thanks, 'ys_ec_thankyou' ), '<p>後面</p>' ), 'B2 the thank-you page gets the same barcodes', Barcode::append_to_shortcode( $thanks, 'ys_ec_thankyou' ) );
	$untouched = [
		'another shortcode'  => $thanks === Barcode::append_to_shortcode( $thanks, 'ys_ec_cart' ),
		'no codes shown'     => '<p>請重新登入</p>' === Barcode::append_to_shortcode( '<p>請重新登入</p>', 'ys_ec_thankyou' ),
		'codes of another'   => '<dd>AAA|BBB|CCC</dd>' === Barcode::append_to_shortcode( '<dd>AAA|BBB|CCC</dd>', 'ys_ec_thankyou' ),
		'not text'           => null === Barcode::append_to_shortcode( null, 'ys_ec_thankyou' ),
	];
	$_GET                         = [ 'order' => [ '841' ] ];
	$untouched['array order id']  = $thanks === Barcode::append_to_shortcode( $thanks, 'ys_ec_thankyou' );
	$_GET                         = [ 'order' => '841' ];
	O::$rows[841]['gateway_id']   = 'ys_ec_payuni_cvs';
	$untouched['another gateway'] = $thanks === Barcode::append_to_shortcode( $thanks, 'ys_ec_thankyou' );
	$_GET                         = [];
	$check( ! in_array( false, $untouched, true ), 'B3 nothing is added where these codes are not already shown for a newebpay barcode order', $untouched );
	$check( '' === Barcode::render( [ '151225C71', '<script>', '122515000001000' ] ) && '' === Barcode::svg( 'abc' ) && '' === Barcode::svg( '' ) && '*A-Z .$/+%0*' === $scan( Barcode::svg( 'A-Z .$/+%0' ) ),
		'B4 characters Code 39 cannot carry draw nothing; every punctuation mark it has scans back', $scan( Barcode::svg( 'A-Z .$/+%0' ) ) );
}
$boot = (string) file_get_contents( $plugin . '/src/Plugin.php' );
$check( str_contains( $boot, "add_filter( 'do_shortcode_tag', [ \$this, 'append_payment_barcodes' ], 10, 2 );" ) && str_contains( $boot, 'return YSNewebpayBarcodeDisplay::append_to_shortcode( $output, $tag );' ), 'B5 the plugin hooks the barcodes onto the shortcode output' );

echo "SUMMARY pass={$pass} fail={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
