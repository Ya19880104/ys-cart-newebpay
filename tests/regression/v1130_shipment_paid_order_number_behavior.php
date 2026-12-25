<?php
/**
 * 1.1.3：先付款的藍新超商取貨，物流單送付款時的商店訂單編號；藍新說編號已經有物流單時，用同一個編號查回來接回訂單。
 *
 * 跑 YS CART 真的建單授權（YSShippingHandler、YSShippingDispatchAuthority）加外掛真的 requester 與物流用戶端（加解密、驗章都是真的）。
 * 資料庫是 YS CART 自己的 tests/regression/_shipping_c_fixture.php；藍新的回覆是替身，欄位照手冊與測試環境實際的查詢回覆。不連線。
 *
 *   A 編號：貨到付款照 YS CART 給的；先付款的送藍新實際收到錢的那一次付款的編號，重建也是；分不出來、編號藍新不收、YS CART 沒有照給時，
 *     送出前擋下並寫原因，訂單不鎖住。
 *   B 接回：1103／1116 用同一個編號查一次，是這張訂單的就接回；對不上放開訂單；看不懂維持鎖住；不另外送第二次建單。
 *   C 取貨人電子信箱：送顧客的，沒有、格式不對或超過 50 字送店家的。
 *   D 收件人姓名長度：半形算 1、其他算 2，合計最多 10。
 *   E YS CART 沒有編號掛點（3.0.2）：先付款的送出前擋下，寫先更新 YS CART；貨到付款再按一次時先查上一次的編號，藍新有就不建立第二張。
 *   F 貨到付款再按一次（1.1.4）：先用上一次的編號查，已經建好就接回，沒有才用同一個編號送；請店家核對過的才換新編號。
 *     1.1.5：請店家核對之後 5 分鐘內再按，再寫一次同一句，不換新編號、不送建單。1.1.4 已經請店家核對過的照舊，再按就建立。
 *
 * 用法：php -n … tests/regression/v1130_shipment_paid_order_number_behavior.php --core=<YS CART 根目錄> [--root=<外掛根目錄>]
 * 沒給 --core 時印 SKIP 並以 0 結束。需要 openssl、mbstring。
 */
declare( strict_types = 1 );

use YangSheep\Ecommerce\Admin\YSOrderAdmin;
use YangSheep\Ecommerce\Handlers\YSShippingHandler;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Shipping\YSOrderDestinationRevision;
use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority as Authority;
use YangSheep\Ecommerce\Shipping\YSShippingRegistry;
use YangSheep\Ecommerce\Utils\YSCrypto;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\YSEcommerce;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipmentOrderNumber as OrderNumber;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipping711C2C;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShippingRequester;

$opts = getopt( '', [ 'core:', 'root:' ] );
$core = is_string( $opts['core'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['core'] ), '/' ) : '';
$root = is_string( $opts['root'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['root'] ), '/' ) : str_replace( '\\', '/', dirname( __DIR__, 2 ) );
if ( '' === $core ) {
	echo "SKIP v1130 shipment paid order number: --core not given\n";
	exit( 0 );
}

define( 'YS_SHIPPING_LABEL_CONTRACT_LIBRARY_ONLY', true );
define( 'YS_ECOMMERCE_ENCRYPTION_KEY', str_repeat( 'e', 32 ) );
require $core . '/tests/regression/_shipping_c_fixture.php';

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_message(): string { return $this->message; }
}
$stubs = [
	'__'                               => 'string $t, string $d = ""): string { return $t; }',
	'is_wp_error'                      => 'mixed $v = null): bool { return $v instanceof WP_Error; }',
	'wp_remote_post'                   => 'string $u, array $a = []): mixed { return nw_reply( $u, $a ); }',
	'wp_remote_retrieve_response_code' => 'mixed $r): int { return (int) ( $r["response"]["code"] ?? 0 ); }',
	'wp_remote_retrieve_body'          => 'mixed $r): string { return (string) ( $r["body"] ?? "" ); }',
	'rest_url'                         => 'string $p = ""): string { return "https://shop.example/wp-json/" . $p; }',
	'is_email'                         => 'string $v): bool { return false !== filter_var( $v, FILTER_VALIDATE_EMAIL ); }',
	'sanitize_email'                   => 'string $v): string { return trim( $v ); }',
	'absint'                           => 'mixed $v): int { return abs( (int) $v ); }',
	'wp_doing_ajax'                    => '): bool { return false; }',
	'current_user_can'                 => 'string $c, ...$a): bool { return true; }',
	'wp_generate_password'             => 'int $n = 12, bool $s = true): string { return str_repeat( "p", $n ); }',
	'set_transient'                    => 'string $k, mixed $v, int $t = 0): bool { $GLOBALS["nw_transient"][ $k ] = $v; return true; }',
];
foreach ( $stubs as $name => $rest ) {
	if ( ! function_exists( $name ) ) {
		eval( 'function ' . $name . '( ' . $rest );
	}
}
/** 藍新的回覆：$GLOBALS['nw_reply'][ API ] 是陣列、WP_Error 或收送出欄位的 Closure；送出的記在 $GLOBALS['nw_sent']。 */
function nw_reply( string $url, array $args ): mixed {
	$api    = basename( $url );
	$fields = nw_open( (string) $args['body'] );
	$GLOBALS['nw_sent'][] = [ $api, $fields ];
	$reply = $GLOBALS['nw_reply'][ $api ] ?? new WP_Error( 'http', 'no reply set for ' . $api );
	return $reply instanceof Closure ? $reply( $fields ) : $reply;
}
const NW_KEY = 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';
const NW_IV  = 'iiiiiiiiiiiiiiii';
function nw_open( string $body ): array {
	parse_str( $body, $form );
	return (array) json_decode( (string) openssl_decrypt( (string) hex2bin( (string) $form['EncryptData_'] ), 'AES-256-CBC', NW_KEY, OPENSSL_RAW_DATA, NW_IV ), true );
}
spl_autoload_register( static function ( string $class ) use ( $root ): void {
	$prefix = 'YangSheep\\YSCartNewebpay\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
} );

/** YS CART 的替身只認得自己的 SQL；補上外掛查物流單的兩句（接回前看藍新交易編號有沒有在用、列印），和查這張訂單建單紀錄的一句。 */
final class NwWpdb extends M5Wpdb {
	public bool $used_fails     = false;
	public bool $attempts_fails = false;
	public function get_results( string $sql ) {
		if ( 1 === preg_match( "/^SELECT \* FROM wp_ys_ec_shipping_label_attempts WHERE order_id = (\d+) AND provider = '(\w+)' ORDER BY id ASC$/D", $sql, $m ) ) {
			$this->last_error = $this->attempts_fails ? 'read failed' : '';
			$rows = array_filter( $this->rows['wp_ys_ec_shipping_label_attempts'], static fn ( array $r ): bool => (int) $m[1] === (int) $r['order_id'] && $m[2] === $r['provider'] );
			return $this->attempts_fails ? null : array_map( static fn ( array $r ): object => (object) $r, array_values( $rows ) );
		}
		$labels = $this->rows['wp_ys_ec_shipping_labels'];
		$live   = static fn ( array $r ): bool => 0 === (int) ( $r['is_cancelled'] ?? 0 ) && 'cancelled' !== (string) ( $r['status'] ?? '' );
		if ( 1 === preg_match( "/^SELECT \* FROM wp_ys_ec_shipping_labels WHERE provider = '(\w+)' AND provider_trade_no = '(\w+)' AND \( order_id <> (\d+) OR \( is_cancelled = 0 AND status <> 'cancelled' \) \) LIMIT 1$/D", $sql, $m ) ) {
			$this->last_error = $this->used_fails ? 'read failed' : '';
			$rows = array_filter( $labels, static fn ( array $r ): bool => $m[1] === $r['provider'] && $m[2] === $r['provider_trade_no'] && ( (int) $m[3] !== (int) $r['order_id'] || $live( $r ) ) );
			return $this->used_fails ? null : array_map( static fn ( array $r ): object => (object) $r, array_slice( array_values( $rows ), 0, 1 ) );
		}
		if ( 1 === preg_match( "/^SELECT \* FROM wp_ys_ec_shipping_labels WHERE provider = '(\w+)' AND provider_trade_no = '(\w+)' AND shipping_method = '(\w+)' AND is_cancelled = 0 AND status != 'cancelled' ORDER BY id DESC LIMIT 2$/D", $sql, $m ) ) {
			$this->last_error = '';
			$rows = array_filter( $labels, static fn ( array $r ): bool => $m[1] === $r['provider'] && $m[2] === $r['provider_trade_no'] && $m[3] === $r['shipping_method'] && $live( $r ) );
			return array_map( static fn ( array $r ): object => (object) $r, array_slice( array_reverse( array_values( $rows ) ), 0, 2 ) );
		}
		return parent::get_results( $sql );
	}
}

$pass  = 0;
$fail  = 0;
$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
	if ( $ok ) { ++$pass; echo "PASS {$label}\n"; return; }
	++$fail; echo "FAIL {$label} " . json_encode( $diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) . "\n";
};

const NW_ORDER_NO = 'YS20260812001';
const NW_TRADE    = '26122300000000033';
const NW_CARD     = 'ys_ec_newebpay_credit';

$shop = ( new ReflectionClass( YSEcommerce::class ) )->newInstanceWithoutConstructor();
( new ReflectionProperty( YSEcommerce::class, 'instance' ) )->setValue( null, $shop );
$settings = [
	'ys_ec_newebpay_enabled' => '1', 'ys_ec_newebpay_test_mode' => '1', 'ys_ec_newebpay_merchant_id' => 'MS12345678',
	'ys_ec_newebpay_hash_key' => YSCrypto::encrypt_for_storage( NW_KEY ), 'ys_ec_newebpay_hash_iv' => YSCrypto::encrypt_for_storage( NW_IV ),
	'ys_ec_newebpay_refused_shipments_seen' => 'done',
];

/** 改訂單欄位（記憶體、已提交的資料、快取一起）。 */
$set = static function ( array $fields ): void {
	$db = $GLOBALS['wpdb'];
	foreach ( $fields as $field => $value ) {
		YSOrder::$order->{$field} = $value;
		$db->rows['wp_ys_ec_orders'][0][ $field ] = $value;
	}
	M5Server::$durable = $db->rows;
	YSOrder::reset_cache();
};
/** 用藍新付款、第 $generation 次、編號 $number、藍新交易編號 $trade 入帳的付款明細。 */
$paid = static fn ( string $number, string $trade = NW_TRADE, array $more = [] ): array => $more + [
	'ys_payment_attempt'               => [ 'id' => '', 'generation' => 1, 'nonce' => str_repeat( 'b', 32 ), 'provider' => 'newebpay', 'gateway_id' => NW_CARD, 'started_at' => '2026-08-12 09:00:00' ],
	'mer_trade_no'                     => $number,
	'newebpay_merchant_order_no'       => $number,
	'trade_no'                         => $trade,
	'_ys_newebpay_completed_trade_no'  => $trade,
];
/** 先前那一次藍新付款，移進付款嘗試歷史的樣子。 */
$before = static fn ( string $number ): array => [ [ 'attempt' => [ 'id' => '', 'generation' => 0, 'provider' => 'newebpay', 'gateway_id' => NW_CARD ], 'fields' => [ 'mer_trade_no' => $number, 'newebpay_merchant_order_no' => $number, 'newebpay_operation_key' => 'k' ] ] ];
/** 一張藍新 7-ELEVEN C2C 訂單；$detail 是 null 時貨到付款。 */
$order = static function ( ?array $detail, array $fields = [] ) use ( $settings, $set ): NwWpdb {
	m5_boot( NwWpdb::class );
	( new ReflectionProperty( YSEcommerce::class, 'settings_cache' ) )->setValue( null, [ 'wp_ys_ec_settings' => $settings ] );
	$GLOBALS['nw_sent']      = [];
	$GLOBALS['nw_reply']     = [];
	$GLOBALS['nw_transient'] = [];
	YSOrderAdmin::$events    = [];
	$GLOBALS['wpdb']->option_values['admin_email'] = 'shop@store.example';
	$method = new YSNewebpayShipping711C2C();
	$fake   = new FakeMethod( $method->get_id() );
	$fake->provider = 'newebpay';
	YSShippingRegistry::$method = $fake;
	$GLOBALS['ys_requester'] = new YSNewebpayShippingRequester( $method );
	// Plugin::init() 掛的那一個；1.1.3 以前沒有。
	$GLOBALS['ys_filter_overrides'] = class_exists( OrderNumber::class ) ? [ 'ys_ec_shipping_merchant_trade_no' => [ OrderNumber::class, 'for_core' ] ] : [];
	$GLOBALS['ys_has_filter']       = array_keys( $GLOBALS['ys_filter_overrides'] );
	$set( $fields + [
		'shipping_method_id' => $method->get_id(), 'billing_name' => '王小明', 'billing_email' => 'buyer@mail.example',
		'payment_method' => null === $detail ? 'ys_ec_cod' : NW_CARD, 'gateway_id' => null === $detail ? '' : NW_CARD,
		'payment_detail' => (string) json_encode( $detail ?? new stdClass() ),
	] );
	return $GLOBALS['wpdb'];
};

$json   = static fn ( int $code, array|string $body ): array => [ 'response' => [ 'code' => $code ], 'body' => is_array( $body ) ? (string) json_encode( $body, JSON_UNESCAPED_UNICODE ) : $body ];
$sealed = static function ( array $data ) use ( $json ): array {
	$text = bin2hex( (string) openssl_encrypt( (string) json_encode( $data, JSON_UNESCAPED_UNICODE ), 'AES-256-CBC', NW_KEY, OPENSSL_RAW_DATA, NW_IV ) );
	return $json( 200, [ 'Status' => 'SUCCESS', 'EncryptData' => $text, 'HashData' => strtoupper( hash( 'sha256', 'HashKey=' . NW_KEY . '&' . $text . '&HashIV=' . NW_IV ) ) ] );
};
/** 建立成功；LgsNo、StorePrintNo 剛建好時藍新回「-」。 */
$made    = static fn ( string $trade = NW_TRADE, array $more = [] ): Closure => static fn ( array $sent ): array => $sealed( $more + [ 'MerchantOrderNo' => $sent['MerchantOrderNo'], 'TradeNo' => $trade, 'LgsNo' => '-', 'StorePrintNo' => '-' ] );
$refused = static fn ( string $code, string $message ): array => $json( 200, [ 'Status' => $code, 'Message' => $message ] );
$taken   = $refused( '1116', '該交易已建立寄貨單資訊' );
$timeout = new WP_Error( 'http', 'cURL error 28: Operation timed out' );
/** 查詢的回覆：藍新測試環境對剛建好的物流單實際回的欄位與型別。值給 null 就是沒有那一欄。 */
$found = static fn ( array $over = [] ): Closure => static fn ( array $sent ): array => $sealed( array_filter( $over + [
	'MerchantID' => 'MS12345678', 'LgsType' => 'C2C', 'MerchantOrderNo' => $sent['MerchantOrderNo'], 'TradeNo' => NW_TRADE, 'LgsNo' => '-', 'StorePrintNo' => '-', 'collectionAmt' => '0',
	'TradeType' => 3, 'Type' => 1, 'ShopDate' => '2026-12-23', 'UserName' => '王小明', 'UserTel' => '0987654321', 'UserEmail' => 'other@mail.example', 'StoreID' => '896539',
	'StoreName' => '經貿', 'Amt' => '270', 'ShipType' => '1', 'RetId' => '0_1', 'RetString' => '訂單未處理',
], static fn ( mixed $value ): bool => null !== $value ) );

$press = static function (): array { YSOrder::reset_cache(); return YSShippingHandler::create_shipping_label( 42 ); };
/** 訂單頁的「重新建立物流單」：先放掉結果不明的那一次，再建立。 */
$again = static function () use ( $press ): array {
	$active = Authority::active_attempt( 42 );
	$freed  = is_object( $active ) && Authority::resolve_indeterminate( (string) $active->operation_key, 'not_created', '店家按了重新建立物流單' );
	return [ 'freed' => $freed ] + $press();
};
$sent   = static fn ( string $api ): array => array_values( array_map( static fn ( array $s ): array => $s[1], array_filter( $GLOBALS['nw_sent'], static fn ( array $s ): bool => $api === $s[0] ) ) );
$builds = static fn (): array => array_column( $sent( 'createShipment' ), 'MerchantOrderNo' );
$labels = static fn (): array => array_map( static fn ( array $l ): array => [ $l['merchant_trade_no'], $l['provider_trade_no'], (string) $l['tracking_number'], (int) ( $l['is_cancelled'] ?? 0 ) ], $GLOBALS['wpdb']->rows['wp_ys_ec_shipping_labels'] );
$state  = static fn (): string => (string) ( end( $GLOBALS['wpdb']->rows['wp_ys_ec_shipping_label_attempts'] )['state'] ?? '' );
/** 訂單放開了：沒有占著的建單，收件人改得了。 */
$free   = static function (): bool {
	YSOrder::reset_cache();
	return null === Authority::active_attempt( 42 ) && ( ! method_exists( YSOrderDestinationRevision::class, 'recipient_refusal' ) || null === YSOrderDestinationRevision::recipient_refusal( YSOrder::find( 42 ) ) );
};
$locked = static fn (): bool => 'indeterminate' === $state() && null !== Authority::active_attempt( 42 );
$diag   = static fn ( mixed ...$more ): array => [ $more, 'sent' => $GLOBALS['nw_sent'], 'labels' => $labels(), 'state' => $state(), 'log' => array_column( YSLogger::$lines, 'message' ) ];

/** 貨到付款、藍新已經有的那張。 */
const NW_COD = [ 'TradeType' => 1, 'collectionAmt' => '1000', 'TradeNo' => '26122300000000044' ];
$none    = $refused( '1109', '查無物流訂單資料' );
$calls   = static fn (): array => array_map( static fn ( array $s ): string => str_replace( 'Shipment', '', $s[0] ) . ' ' . $s[1]['MerchantOrderNo'], $GLOBALS['nw_sent'] );
$last    = static fn (): array => end( $GLOBALS['wpdb']->rows['wp_ys_ec_shipping_label_attempts'] ) ?: [];
/**
 * 過了 $seconds 秒：這張訂單的建單紀錄都變成那麼久以前的。
 * YS CART 用資料庫的時鐘寫建單紀錄（替身裡比網站的時鐘快 3 分 4 秒），先對齊再往前移，秒數才準。
 */
$wait = static function ( int $seconds ): void {
	$db = $GLOBALS['wpdb'];
	foreach ( $db->rows['wp_ys_ec_shipping_label_attempts'] as &$row ) {
		foreach ( [ 'created_at', 'updated_at' ] as $column ) {
			$row[ $column ] = gmdate( 'Y-m-d H:i:s', (int) strtotime( min( $row[ $column ], current_time( 'mysql' ) ) . ' UTC' ) - $seconds );
		}
	}
	unset( $row );
	M5Server::$durable = $db->rows;
};
/** 貨到付款、第一次沒有收到回覆；接著藍新的建單回 $create、查詢回 $query。 */
$unheard = static function ( mixed $query, mixed $create = null ) use ( $order, $timeout, $made, $press ): void {
	$order( null );
	$GLOBALS['nw_reply'] = [ 'createShipment' => $timeout ];
	$press();
	$GLOBALS['nw_sent']  = [];
	$GLOBALS['nw_reply'] = [ 'createShipment' => $create ?? $made( NW_COD['TradeNo'] ), 'queryShipment' => $query ];
};

$hook = defined( Authority::class . '::MERCHANT_TRADE_NO_FILTER' );
echo 'MODE core=' . YS_ECOMMERCE_VERSION . ' merchant_trade_no_filter=' . ( $hook ? 'yes' : 'no' ) . "\n";

if ( ! $hook ) {
	// ---- E YS CART 沒有編號掛點。
	$order( $paid( NW_ORDER_NO ) );
	$GLOBALS['nw_reply'] = [ 'createShipment' => $made() ];
	$r = $press();
	$check( false === $r['success'] && [] === $GLOBALS['nw_sent'] && $free() && str_contains( (string) $r['message'], '請先把 YS CART 更新到 3.0.2.1.6 以上，再按一次建立。' ), 'E1 先付款：什麼都沒送、訂單沒有鎖住，寫先更新 YS CART', $diag( $r ) );
	$order( null );
	$GLOBALS['nw_reply'] = [ 'createShipment' => $made() ];
	$r = $press();
	$check( true === $r['success'] && 1 === count( $calls() ) && '1' === $sent( 'createShipment' )[0]['TradeType'], 'E2 貨到付款照常建立', $diag( $r ) );
	/** 3.0.2 自己編的第幾次的編號。 */
	$wire = static fn ( int $attempt ): string => Authority::merchant_trade_no( 42, 'ys_ec_newebpay_ship_711_c2c', $attempt );
	$unheard( $found( NW_COD ) );
	$r = $again();
	$check( true === $r['freed'] && false === $r['success'] && [ 'query ' . $wire( 1 ) ] === $calls() && $free() && [] === $labels()
		&& '藍新已經有編號 ' . $wire( 1 ) . ' 的物流單，內容和這張訂單相同，沒有另外建立。這個版本的 YS CART 不能接回，請把 YS CART 更新到 3.0.2.1.6 以上，再按一次建立，就會接回那一張。' === $r['message'], 'E3 貨到付款、上一次的編號在藍新有物流單：不建立第二張，寫更新 YS CART 之後接回', $diag( $r ) );
	$r = $press();
	$check( false === $r['success'] && [] === $builds() && [] === $labels(), 'E3 沒有更新就再按：還是不建立第二張', $diag( $r ) );
	$unheard( $none );
	$r = $again();
	$check( true === $r['success'] && [ 'query ' . $wire( 1 ), 'create ' . $wire( 2 ) ] === $calls() && $wire( 2 ) === $labels()[0][0], 'E4 貨到付款、藍新查無上一次的編號：照常建立', $diag( $r ) );
	foreach ( [ '沒有回覆' => $timeout, '系統異常' => $refused( '1108', '系統異常，無法查詢' ) ] as $case => $query ) {
		$unheard( $query );
		$r = $again();
		$check( false === $r['success'] && [ 'query ' . $wire( 1 ) ] === $calls() && $locked() && str_contains( (string) $r['message'], '請先到藍新後台看有沒有這張物流單，沒有再重新建立。' ), "E5 貨到付款、查詢{$case}：沒有送出，訂單維持鎖住", $diag( $r ) );
	}
	$unheard( $found( [ 'StoreID' => '111111' ] + NW_COD ) );
	$r = $again();
	$check( false === $r['success'] && [ 'query ' . $wire( 1 ) ] === $calls() && $free() && str_contains( (string) $r['message'], '再按一次建立，會用新的編號另外建立。' ), 'E6 貨到付款、藍新那張門市不同：不送，請店家核對', $diag( $r ) );
	$wait( 300 );
	$r = $press();
	$check( true === $r['success'] && $wire( 3 ) === $labels()[0][0] && 1 === count( $builds() ), 'E6 核對過再按一次：用新的編號建立', $diag( $r ) );
	echo "RESULT pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}

// ---- A 編號。
$order( null );
$GLOBALS['nw_reply'] = [ 'createShipment' => $refused( '2100', '資料格式錯誤' ) ];
$press();
$GLOBALS['nw_reply'] = [ 'createShipment' => $made() ];
$r = $press();
$check( false === $r['success'] && [ 'create ' . NW_ORDER_NO, 'query ' . NW_ORDER_NO ] === $calls() && [ '1' ] === array_column( $sent( 'createShipment' ), 'TradeType' ), 'A1 貨到付款：第一次送訂單編號，不先查；再按一次先用同一個編號查', $diag( $r ) );

$order( $paid( NW_ORDER_NO ) );
$GLOBALS['nw_reply'] = [ 'createShipment' => $refused( '2100', '資料格式錯誤' ) ];
$first = $press();
$check( false === $first['success'] && $free(), 'A2 先付款：藍新不收，訂單放開', $diag( $first ) );
$set( [ 'billing_name' => '王明' ] );
$GLOBALS['nw_reply'] = [ 'createShipment' => $made() ];
$r = $press();
$check( true === $r['success'] && [ NW_ORDER_NO, NW_ORDER_NO ] === $builds() && [ '3', '3' ] === array_column( $sent( 'createShipment' ), 'TradeType' ) && '王明' === $sent( 'createShipment' )[1]['UserName'], 'A2 改完收件人再按一次，送的還是付款時的編號', $diag( $r ) );
$check( [ [ NW_ORDER_NO, NW_TRADE, '', 0 ] ] === $labels(), 'A2 物流單記下同一個編號與藍新交易編號；藍新還沒給物流單號（「-」）時是空的', $diag() );

foreach ( [
	'付款沒付成、再付一次才成功'                       => [ $paid( NW_ORDER_NO . 'S1', NW_TRADE, [ 'ys_payment_attempt_history' => $before( NW_ORDER_NO ) ] ), NW_ORDER_NO . 'S1' ],
	'YS CART 3.0.5.1 以前的付款編號'                   => [ $paid( 'YS42T1700000500' ), 'YS42T1700000500' ],
	'付款編號前面有網站代號'                           => [ $paid( 'AB' . NW_ORDER_NO ), 'AB' . NW_ORDER_NO ],
	'只有付款成功備註、沒有外掛自己的完成記號'         => [ [ 'notes' => [ [ 'type' => 'success', 'note' => '付款成功 — 方式: 藍新信用卡, 交易編號: ' . NW_TRADE . ', 金額: NT$1,000' ] ], '_ys_newebpay_completed_trade_no' => null ] + $paid( NW_ORDER_NO . 'S1', NW_TRADE, [ 'ys_payment_attempt_history' => $before( NW_ORDER_NO ) ] ), NW_ORDER_NO . 'S1' ],
	'先前那一次晚到，YS CART 用它入帳'                 => [ $paid( NW_ORDER_NO . 'S1', '', [ '_ys_retired_collection' => [ 'provider' => 'newebpay', 'reference' => NW_ORDER_NO, 'trade_no' => NW_TRADE, 'amount_minor' => 100000 ] ] ), NW_ORDER_NO ],
	'兩次都付成功：以入帳到訂單的那一次為準'           => [ $paid( NW_ORDER_NO . 'S1', NW_TRADE, [ '_ys_newebpay_late_paid' => [ [ 'mer_trade_no' => NW_ORDER_NO, 'trade_no' => '26122300000000001' ] ] ] ), NW_ORDER_NO . 'S1' ],
	'藍新收到先前那一次、沒有自動入帳，店家改成已付款' => [ $paid( NW_ORDER_NO . 'S1', '', [ '_ys_newebpay_completed_trade_no' => null, '_ys_newebpay_late_paid' => [ [ 'mer_trade_no' => NW_ORDER_NO, 'trade_no' => NW_TRADE ] ] ] ), NW_ORDER_NO ],
	'同上，只記在遲到付款帳本（1.1.2 以前的紀錄）'     => [ $paid( NW_ORDER_NO . 'S1', '', [ '_ys_newebpay_completed_trade_no' => null, '_ys_newebpay_late_settlements' => [ 'YS42T1700000000' => [ 'k' => [ 'trade_no' => NW_TRADE ] ] ] ] ), 'YS42T1700000000' ],
] as $case => [ $detail, $number ] ) {
	$order( $detail );
	$GLOBALS['nw_reply'] = [ 'createShipment' => $made() ];
	$r = $press();
	$check( true === $r['success'] && [ $number ] === $builds() && [ [ $number, NW_TRADE, '', 0 ] ] === $labels(), 'A3 ' . $case . '：送 ' . $number, $diag( $r ) );
}

$not_sent = static function ( array $detail, string $label, string ...$says ) use ( $order, $made, $press, $free, $check, $diag ): void {
	$order( $detail );
	$GLOBALS['nw_reply'] = [ 'createShipment' => $made() ];
	$r  = $press();
	$ok = false === $r['success'] && [] === $GLOBALS['nw_sent'] && $free();
	foreach ( $says as $text ) {
		$ok = $ok && str_contains( (string) $r['message'], $text );
	}
	$check( $ok, 'A4 ' . $label . '：沒有送出、訂單沒有鎖住、寫出原因', $diag( $r ) );
};
$unpaid = [ '_ys_newebpay_completed_trade_no' => null ];
$not_sent( $paid( NW_ORDER_NO . 'S2', '', $unpaid + [ '_ys_newebpay_late_paid' => [ [ 'mer_trade_no' => NW_ORDER_NO, 'trade_no' => '1' ], [ 'mer_trade_no' => NW_ORDER_NO . 'S1', 'trade_no' => '2' ] ] ] ), '藍新有兩次說收到錢、都沒有入帳', NW_ORDER_NO . '、' . NW_ORDER_NO . 'S1', '分不出這張訂單算哪一次' );
$not_sent( $paid( NW_ORDER_NO . 'S1', '', $unpaid + [ 'ys_payment_attempt_history' => $before( NW_ORDER_NO ) ] ), '送過兩次付款、沒有收到錢的紀錄（店家直接改成已付款）', '付款紀錄裡沒有寫藍新收到的是哪一次' );
$not_sent( $paid( 'AB' . NW_ORDER_NO . '000S12' ), '付款編號 21 個字', 'AB' . NW_ORDER_NO . '000S12', '藍新物流不收' );
$not_sent( $paid( NW_ORDER_NO . '_2' ), '付款編號有底線', '藍新物流不收' );

$order( $paid( NW_ORDER_NO . 'S1' ) );
$GLOBALS['ys_filter_overrides'] = [ 'ys_ec_shipping_merchant_trade_no' => static fn ( $number ) => $number ];
$GLOBALS['nw_reply'] = [ 'createShipment' => $made() ];
$r = $press();
$check( false === $r['success'] && [] === $GLOBALS['nw_sent'] && $free() && str_contains( (string) $r['message'], '付款時送給藍新的編號是 ' . NW_ORDER_NO . 'S1，YS CART 這次給物流單的是 ' . NW_ORDER_NO ), 'A5 YS CART 這次給的不是付款編號：沒有送出，寫出兩個編號', $diag( $r ) );

$order( $paid( NW_ORDER_NO . 'S1' ) );
$check( class_exists( OrderNumber::class ) && 'X1' === OrderNumber::for_core( 'X1', 42, 'ys_ec_ecpay_ship_unimart_c2c', 1 ) && 'X1' === OrderNumber::for_core( 'X1', 42, 'ys_ec_payuni_ship_711', 1 ) && NW_ORDER_NO . 'S1' === OrderNumber::for_core( 'X1', 42, 'ys_ec_newebpay_ship_ok_c2c', 1 ), 'A6 別家物流的編號原樣交回' );

$nothing = $refused( '1107', '查無金流訂單資料' );
$order( [ 'trade_no' => '2612230001' ], [ 'payment_method' => 'ys_ec_ecpay_credit', 'gateway_id' => 'ys_ec_ecpay_credit' ] );
$GLOBALS['nw_reply'] = [ 'createShipment' => $nothing ];
$r = $press();
$check( false === $r['success'] && [ NW_ORDER_NO ] === $builds() && $free() && str_contains( (string) $r['message'], '查無金流訂單資料。這張訂單不是用藍新付款，藍新不能建立取貨不付款的物流單，請改用其他物流方式出貨。' ), 'A7 別家金流付款的單，藍新回 1107：寫藍新的原因與下一步，訂單放開', $diag( $r ) );
$order( $paid( NW_ORDER_NO, '', $unpaid ) );
$GLOBALS['nw_reply'] = [ 'createShipment' => $nothing ];
$r = $press();
$check( false === $r['success'] && [ NW_ORDER_NO ] === $builds() && $free() && str_contains( (string) $r['message'], '查無金流訂單資料。藍新還沒有這張訂單的付款，請先到藍新後台確認顧客已經付款，再按一次建立。' ), 'A7 用藍新付款、藍新還沒有收到：寫下一步，訂單放開', $diag( $r ) );

// ---- B 接回。
foreach ( [ '1103' => '商店訂單編號已存在', '1116' => '該交易已建立寄貨單資訊' ] as $code => $message ) {
	$order( $paid( NW_ORDER_NO . 'S1', NW_TRADE, [ 'ys_payment_attempt_history' => $before( NW_ORDER_NO ) ] ) );
	$GLOBALS['nw_reply'] = [ 'createShipment' => $timeout ];
	$press();
	$stuck = $locked();
	$twice = $press();
	$check( $stuck && false === $twice['success'] && 1 === count( $GLOBALS['nw_sent'] ), "B1 {$code}：沒有收到回覆時訂單鎖住，直接再按不會送第二次", $diag( $stuck, $twice ) );
	$GLOBALS['nw_reply'] = [ 'createShipment' => $refused( (string) $code, $message ), 'queryShipment' => $found() ];
	$r = $again();
	$events = array_values( array_filter( YSOrderAdmin::$events, static fn ( array $e ): bool => 'newebpay_shipment_adopted' === $e['action'] ) );
	$check( true === $r['freed'] && true === $r['success'] && [ [ NW_ORDER_NO . 'S1', NW_TRADE, '', 0 ] ] === $labels()
		&& [ 'createShipment', 'createShipment', 'queryShipment' ] === array_column( $GLOBALS['nw_sent'], 0 ) && NW_ORDER_NO . 'S1' === $sent( 'queryShipment' )[0]['MerchantOrderNo'],
		"B1 {$code}：按「重新建立物流單」就接回同一張，查一次、沒有另外建立，物流單號「-」是空的", $diag( $r ) );
	$check( 1 === count( $events ) && str_contains( (string) $events[0]['data']['message'], NW_TRADE ), "B1 {$code}：訂單紀錄寫接回哪一張", YSOrderAdmin::$events );
}
// 接回之後：查詢用同一個編號，列印也是。
$label = $GLOBALS['wpdb']->rows['wp_ys_ec_shipping_labels'][0];
$GLOBALS['nw_reply'] = [ 'queryShipment' => $found( [ 'RetId' => '1', 'LgsNo' => 'D2662639', 'StorePrintNo' => 'D26626391167' ] ) ];
$q = $GLOBALS['ys_requester']->query_status( NW_TRADE, [ 'order_id' => 42, 'merchant_trade_no' => $label['merchant_trade_no'], 'provider_trade_no' => $label['provider_trade_no'] ] );
$check( true === $q['success'] && 'D2662639' === $q['tracking_no'] && NW_ORDER_NO . 'S1' === $sent( 'queryShipment' )[1]['MerchantOrderNo'], 'B2 接回之後查得到貨態', $diag( $q ) );
$printed = $GLOBALS['ys_requester']->get_print_url( [ NW_TRADE ] );
$form    = $GLOBALS['nw_transient'][ $printed ] ?? [];
$check( '' !== $printed && [ NW_ORDER_NO . 'S1' ] === ( nw_open( http_build_query( $form['fields'] ?? [ 'EncryptData_' => '' ] ) )['MerchantOrderNo'] ?? null ), 'B2 接回之後列印送同一個編號', $diag( $printed ) );

/** 藍新說編號已經有物流單、查回來的是 $query：按一次「建立物流單」。 */
$answer = static function ( array|WP_Error|Closure $query, ?array $detail = null, array $fields = [], ?Closure $then = null ) use ( $order, $paid, $taken, $press ): array {
	$order( [] === $detail ? null : ( $detail ?? $paid( NW_ORDER_NO ) ), $fields );
	$then && $then();
	$GLOBALS['nw_reply'] = [ 'createShipment' => $taken, 'queryShipment' => $query ];
	return $press();
};
$once = static fn (): bool => [ 'createShipment', 'queryShipment' ] === array_column( $GLOBALS['nw_sent'], 0 );
$rejects = static function ( string $label, array $r, string $why ) use ( $check, $once, $free, $labels, $diag ): void {
	$check( false === $r['success'] && $once() && $free() && [] === array_filter( $labels(), static fn ( array $l ): bool => 0 === $l[3] && NW_ORDER_NO === $l[0] ) && str_contains( (string) $r['message'], '藍新說這個編號已經有物流單。' ) && str_contains( (string) $r['message'], $why ),
		'B3 ' . $label . '：不接、訂單放開、寫出原因', $diag( $r ) );
};
$rejects( '門市不同', $answer( $found( [ 'StoreID' => '111111', 'StoreName' => '別家' ] ) ), '取貨門市和訂單不同（藍新那張是 別家 111111）' );
$rejects( '沒有門市', $answer( $found( [ 'StoreID' => null ] ) ), '取貨門市和訂單不同' );
$rejects( '超商不同', $answer( $found( [ 'ShipType' => '2' ] ) ), '物流方式和訂單不同' );
$rejects( '寄件方式不同', $answer( $found( [ 'LgsType' => 'B2C' ] ) ), '物流方式和訂單不同' );
$rejects( '那張是取貨付款', $answer( $found( [ 'TradeType' => 1, 'collectionAmt' => '1000' ] ) ), '一張是取貨時付款、一張是先付款' );
$rejects( '沒有回取貨方式', $answer( $found( [ 'TradeType' => null ] ) ), '一張是取貨時付款、一張是先付款' );
$rejects( '姓名不同', $answer( $found( [ 'UserName' => '王大明' ] ) ), '藍新那張單上的收件人和訂單不同。請到藍新後台看那張單的收件人姓名與手機，把訂單改成相同，再按一次建立。' );
$rejects( '手機不同', $answer( $found( [ 'UserTel' => '0911222333' ] ) ), '藍新那張單上的收件人和訂單不同' );
$rejects( '退貨件', $answer( $found( [ 'Type' => 3, 'RetString' => null ] ) ), '那張物流單已經結束（退貨件）' );
foreach ( [ '0_3', '6', '-1', '-2', '-3', '-4', '-5', '-6', '-7', '-9', '-10' ] as $ret ) {
	$rejects( '貨態 ' . $ret . ' 已經結束', $answer( $found( [ 'RetId' => $ret, 'RetString' => '結束' . $ret ] ) ), '那張物流單已經結束（結束' . $ret . '），不能再用' );
}
$rejects( '取貨不付款、那張要代收 100 元', $answer( $found( [ 'collectionAmt' => '100' ] ) ), '代收金額是 100 元，這張訂單要代收 0 元' );
$rejects( '藍新交易編號和付款的不同', $answer( $found( [ 'TradeNo' => '26122300000000099' ] ) ), '藍新交易編號和這張訂單的付款不同' );
$rejects( '藍新查無（1109）', $answer( $refused( '1109', '查無物流訂單資料' ) ), '藍新回查無物流訂單資料' );
$add_label = static fn ( array $row ): Closure => static function () use ( $row ): void {
	$db = $GLOBALS['wpdb'];
	$gone = 1 === ( $row['is_cancelled'] ?? 0 );
	$db->rows['wp_ys_ec_shipping_labels'][] = $row + [ 'id' => 900, 'order_id' => 77, 'shipping_method' => 'ys_ec_newebpay_ship_711_c2c', 'provider' => 'newebpay', 'merchant_trade_no' => 'OTHER1', 'provider_trade_no' => NW_TRADE, 'tracking_number' => '', 'status' => 'created', 'is_cancelled' => 0, 'created_at' => '2026-08-12 09:00:00' ];
	$db->rows['wp_ys_ec_shipping_label_attempts'][] = [
		'id' => 900, 'order_id' => 77, 'shipping_method' => 'ys_ec_newebpay_ship_711_c2c', 'provider' => 'newebpay', 'operation_key' => 'other-77', 'attempt' => 1, 'owner' => 'w', 'merchant_trade_no' => 'OTHER1',
		'provider_trade_no' => NW_TRADE, 'state' => $gone ? 'terminal_cancelled' : 'created', 'active_order_key' => $gone ? null : 'o:77', 'label_id' => 900,
	];
	$db->rows['wp_ys_ec_shipping_dispatch_guards'][] = [ 'order_id' => 77, 'active_attempt_id' => $gone ? 0 : 900 ];
	M5Server::$durable = $db->rows;
};
$rejects( '藍新交易編號在別張訂單的物流單上', $answer( $found(), null, [], $add_label( [] ) ), '那張物流單已經在另一張物流單紀錄上' );
$rejects( '藍新交易編號在別張訂單已取消的物流單上', $answer( $found(), null, [], $add_label( [ 'is_cancelled' => 1, 'status' => 'cancelled' ] ) ), '那張物流單已經在另一張物流單紀錄上' );

$unclear = static function ( string $label, array $r ) use ( $check, $once, $locked, $labels, $diag ): void {
	$check( false === $r['success'] && $once() && $locked() && [] === $labels(), 'B4 ' . $label . '：不接、訂單維持鎖住', $diag( $r ) );
};
$unclear( '查詢沒有回覆', $answer( $timeout ) );
$unclear( '查詢回 1108 系統異常', $answer( $refused( '1108', '系統異常，無法查詢' ) ) );
$unclear( '查詢回看不懂的內容', $answer( $json( 200, '<html>' ) ) );
$unclear( '查詢回 HTTP 500', $answer( $json( 500, [ 'Status' => '1109', 'Message' => '查無物流訂單資料' ] ) ) );
$unclear( '回的是另一個編號', $answer( $found( [ 'MerchantOrderNo' => 'OTHER1' ] ) ) );
foreach ( [ 'MerchantOrderNo', 'TradeNo', 'UserName', 'UserTel', 'collectionAmt', 'RetId', 'Type' ] as $gone ) {
	$unclear( '少了 ' . $gone, $answer( $found( [ $gone => null ] ) ) );
}
$unclear( 'TradeNo 是「-」', $answer( $found( [ 'TradeNo' => '-' ] ) ) );
$unclear( '姓名有遮字', $answer( $found( [ 'UserName' => '王*明' ] ) ) );
$unclear( '手機有遮字', $answer( $found( [ 'UserTel' => '0987***321' ] ) ) );
$unclear( '代收金額看不懂', $answer( $found( [ 'collectionAmt' => 'NT$0' ] ) ) );
$unclear( '貨態代碼不在手冊上', $answer( $found( [ 'RetId' => '99' ] ) ) );
$unclear( '讀不到物流單資料', $answer( $found(), null, [], static function (): void { $GLOBALS['wpdb']->used_fails = true; } ) );

// 對不上 → 照句子改成相同 → 再按一次接回，只有一張。
$r = $answer( $found( [ 'UserName' => '王大明' ] ) );
$set( [ 'billing_name' => '王大明' ] );
$r = $press();
$check( true === $r['success'] && [ [ NW_ORDER_NO, NW_TRADE, '', 0 ] ] === $labels() && [ NW_ORDER_NO, NW_ORDER_NO ] === $builds(), 'B5 收件人改成和藍新那張相同，再按一次就接回，只有一張', $diag( $r ) );
$r = $answer( $found( [ 'RetId' => '0_2', 'RetString' => '物流單號已過期' ] ) );
$check( true === $r['success'] && str_contains( (string) ( YSOrderAdmin::$events[0]['data']['message'] ?? '' ), '物流單號已過期，請到藍新後台重新取號。' ), 'B5 物流單號過期的可以接回，訂單紀錄寫要重新取號', $diag( $r, YSOrderAdmin::$events ) );
$r = $answer( $found( [ 'Amt' => '99999', 'UserEmail' => '' ] ) );
$check( true === $r['success'], 'B5 訂單金額那一欄與電子信箱不拿來擋', $diag( $r ) );

// 同一張訂單先前那張在本站取消過（藍新那張還在）：可以接回，兩筆紀錄、一張有效。
$db = $order( $paid( NW_ORDER_NO ) );
$GLOBALS['nw_reply'] = [ 'createShipment' => $made() ];
$press();
$db->rows['wp_ys_ec_shipping_labels'][0]['is_cancelled'] = 1;
$db->rows['wp_ys_ec_shipping_labels'][0]['status']       = 'cancelled';
foreach ( $db->rows['wp_ys_ec_shipping_label_attempts'] as &$row ) {
	$row['state']            = 'terminal_cancelled';
	$row['active_order_key'] = null;
}
unset( $row );
foreach ( $db->rows['wp_ys_ec_shipping_dispatch_guards'] ?? [] as $i => $guard ) {
	$db->rows['wp_ys_ec_shipping_dispatch_guards'][ $i ]['active_attempt_id'] = 0;
}
M5Server::$durable = $db->rows;
$GLOBALS['nw_reply'] = [ 'createShipment' => $taken, 'queryShipment' => $found() ];
$r = $press();
$check( true === $r['success'] && [ [ NW_ORDER_NO, NW_TRADE, '', 1 ], [ NW_ORDER_NO, NW_TRADE, '', 0 ] ] === $labels(), 'B6 在本站取消過的同一張，再建立時接回', $diag( $r ) );

// 貨到付款：金額相同才接回。
$cod = [ 'TradeType' => 1, 'collectionAmt' => '1000', 'TradeNo' => '26122300000000044' ];
$r = $answer( $found( $cod ), [] );
$check( true === $r['success'] && $once() && [ [ NW_ORDER_NO, '26122300000000044', '', 0 ] ] === $labels(), 'B7 貨到付款、代收金額相同：接回', $diag( $r ) );
$r = $answer( $found( [ 'collectionAmt' => '270' ] + $cod ), [] );
$check( false === $r['success'] && $once() && $free() && [] === $labels() && str_contains( (string) $r['message'], '代收金額是 270 元，這張訂單要代收 1000 元' ) && str_contains( (string) $r['message'], '請先到藍新後台核對那張物流單' ), 'B7 貨到付款、代收金額不同：不接，寫出兩個金額與下一步', $diag( $r ) );
$unclear( '貨到付款、查詢沒有回覆', $answer( $timeout, [] ) );

// ---- F 貨到付款再按一次。
$same = '。請按「重新建立物流單」：會用同一個編號，藍新已經建好的話就接回那一張，不會多建一張。';
$new  = '請先到藍新後台核對那張物流單；確定不用它了，5 分鐘後再按一次建立，會用新的編號另外建立。';
$unheard( $found( NW_COD ) );
$note = $last()['note'];
$r    = $again();
$event = array_values( array_filter( YSOrderAdmin::$events, static fn ( array $e ): bool => 'newebpay_shipment_adopted' === $e['action'] ) );
$check( '沒有收到藍新的回覆（連線逾時）' . $same === $note, 'F1 貨到付款沒有收到回覆：寫再按一次會怎麼做', $note );
$check( true === $r['freed'] && true === $r['success'] && [ 'query ' . NW_ORDER_NO ] === $calls() && [ [ NW_ORDER_NO, NW_COD['TradeNo'], '', 0 ] ] === $labels() && NW_ORDER_NO === $last()['merchant_trade_no'], 'F1 藍新已經建好：查一次就接回，沒有再送建單', $diag( $r ) );
$check( 1 === count( $event ) && str_contains( (string) $event[0]['data']['message'], NW_COD['TradeNo'] ), 'F1 訂單紀錄寫接回哪一張', YSOrderAdmin::$events );

$unheard( $none );
$r = $again();
$check( true === $r['success'] && [ 'query ' . NW_ORDER_NO, 'create ' . NW_ORDER_NO ] === $calls() && [ [ NW_ORDER_NO, NW_COD['TradeNo'], '', 0 ] ] === $labels(), 'F2 藍新查無：用同一個編號送', $diag( $r ) );

foreach ( [
	'門市不同'         => [ [ 'StoreID' => '111111', 'StoreName' => '別家' ], '那張物流單的取貨門市和訂單不同（藍新那張是 別家 111111）。' ],
	'代收金額不同'     => [ [ 'collectionAmt' => '270' ], '藍新那張單的代收金額是 270 元，這張訂單要代收 1000 元。' ],
	'已經取消'         => [ [ 'RetId' => '0_3', 'RetString' => '訂單已取消' ], '那張物流單已經結束（訂單已取消），不能再用。' ],
	'姓名有遮字'       => [ [ 'UserName' => '王*明' ], '藍新回的物流單資料不完整，核對不了是不是這張訂單的。' ],
	'沒有回代收金額'   => [ [ 'collectionAmt' => null ], '藍新回的物流單資料不完整，核對不了是不是這張訂單的。' ],
] as $case => [ $over, $why ] ) {
	$unheard( $found( $over + NW_COD ) );
	$r = $again();
	$check( false === $r['success'] && [ 'query ' . NW_ORDER_NO ] === $calls() && $free() && '藍新已經有編號 ' . NW_ORDER_NO . ' 的物流單。' . $why . $new === $r['message'], "F3 {$case}：不送，寫哪裡不同與下一步，訂單放開", $diag( $r ) );
	$said = $r['message'];
	$r = $press();
	$check( false === $r['success'] && [ 'query ' . NW_ORDER_NO, 'query ' . NW_ORDER_NO ] === $calls() && $free() && [] === $labels() && $said === $r['message'], "F3 {$case}：馬上再按，再寫一次同一句，不送", $diag( $r ) );
	$wait( 300 );
	$r = $press();
	$check( true === $r['success'] && [ 'query ' . NW_ORDER_NO, 'query ' . NW_ORDER_NO, 'query ' . NW_ORDER_NO, 'create ' . NW_ORDER_NO . 'S3' ] === $calls() && NW_ORDER_NO . 'S3' === $labels()[0][0], "F3 {$case}：核對過再按一次，用新的編號建立", $diag( $r ) );
}

$unheard( $found( [ 'UserName' => '王大明' ] + NW_COD ) );
$again();
$set( [ 'billing_name' => '王大明' ] );
$r = $press();
$check( false === $r['success'] && [] === $builds() && '藍新已經有編號 ' . NW_ORDER_NO . ' 的物流單，內容和這張訂單相同，沒有另外建立。再按一次建立，就會接回那一張。' === $r['message'], 'F4 請店家核對之後，訂單改成和藍新那張相同：不建立第二張', $diag( $r ) );
$r = $press();
$check( true === $r['success'] && [] === $builds() && [ [ NW_ORDER_NO, NW_COD['TradeNo'], '', 0 ] ] === $labels(), 'F4 再按一次就接回', $diag( $r ) );

foreach ( [ '沒有回覆' => [ $timeout, '沒有收到藍新的回覆（連線逾時）' . $same ], 'HTTP 500' => [ $json( 500, '' ), '藍新沒有正常回覆（HTTP 500）' . $same ], '連不上' => [ new WP_Error( 'http', 'cURL error 7: Failed to connect' ), '連不上藍新，這次沒有送出。請再建立一次。' ] ] as $case => [ $query, $says ] ) {
	$unheard( $query );
	$r = $again();
	$check( false === $r['success'] && [ 'query ' . NW_ORDER_NO ] === $calls() && $locked() && $says === $r['message'], "F5 查詢{$case}：沒有送建單，訂單維持鎖住", $diag( $r ) );
	$GLOBALS['nw_reply']['queryShipment'] = $found( NW_COD );
	$r = $again();
	$check( true === $r['success'] && [] === $builds() && NW_ORDER_NO === $labels()[0][0], "F5 查詢{$case}之後再按一次：接回", $diag( $r ) );
}

$unheard( $refused( '1108', '系統異常，無法查詢' ) );
$r = $again();
$check( true === $r['success'] && [ 'query ' . NW_ORDER_NO, 'create ' . NW_ORDER_NO ] === $calls(), 'F6 查詢的回覆看不出有沒有：用同一個編號送，藍新已經有就會擋', $diag( $r ) );
$unheard( $refused( '1108', '系統異常，無法查詢' ), $refused( '1103', '商店訂單編號已存在' ) );
$r = $again();
$check( false === $r['success'] && [ 'query ' . NW_ORDER_NO, 'create ' . NW_ORDER_NO, 'query ' . NW_ORDER_NO ] === $calls() && $locked() && [] === $labels() && str_contains( (string) $r['message'], '會用同一個編號再查一次，不會多建立一張。' ), 'F6 藍新說編號已經有了、查不出內容：維持鎖住，再按還是同一個編號', $diag( $r ) );
$unheard( $none, $refused( '1103', '商店訂單編號已存在' ) );
$again();
$GLOBALS['nw_reply']['createShipment'] = $made( NW_COD['TradeNo'] );
$wait( 300 );
$r = $press();
$check( true === $r['success'] && NW_ORDER_NO . 'S2' === $labels()[0][0], 'F6 藍新說編號已經有了、又查無：請店家核對後，再按用新的編號，不會一直停在同一個', $diag( $r ) );

$unheard( $found( NW_COD ) );
$GLOBALS['wpdb']->attempts_fails = true;
$r = $again();
$check( false === $r['success'] && [] === $GLOBALS['nw_sent'] && $free() && '讀不到這張訂單先前的建單紀錄，沒有送出。請再按一次建立。' === $r['message'], 'F7 讀不到建單紀錄：什麼都沒送', $diag( $r ) );
$GLOBALS['wpdb']->attempts_fails = false;
$r = $press();
$check( true === $r['success'] && [ 'query ' . NW_ORDER_NO ] === $calls() && NW_ORDER_NO === $labels()[0][0], 'F7 讀得到之後再按：照樣用上一次的編號查、接回', $diag( $r ) );

$unheard( $found( NW_COD ) );
( new ReflectionProperty( YSEcommerce::class, 'settings_cache' ) )->setValue( null, [ 'wp_ys_ec_settings' => [ 'ys_ec_newebpay_hash_iv' => '' ] + $settings ] );
$GLOBALS['ys_requester'] = new YSNewebpayShippingRequester( new YSNewebpayShipping711C2C() );
$r = $again();
$check( false === $r['success'] && [] === $GLOBALS['nw_sent'] && $free() && '藍新 API 設定尚未完成，沒有送出。請到藍新設定頁填寫商店代號、HashKey、HashIV。' === $r['message'], 'F7 API 設定被清掉：什麼都沒送，寫去哪裡填', $diag( $r ) );

// 1.1.3 以前每次換編號，兩個都沒有收到結果，藍新有的是後面那一個。
$unheard( $none, $timeout );
$own = $GLOBALS['ys_filter_overrides'];
$GLOBALS['ys_filter_overrides'] = [ 'ys_ec_shipping_merchant_trade_no' => static fn ( $number ) => $number ];
$again();
$GLOBALS['ys_filter_overrides'] = $own;
$two = $builds();
$GLOBALS['nw_sent']  = [];
$GLOBALS['nw_reply'] = [ 'createShipment' => $made(), 'queryShipment' => static fn ( array $asked ): array => NW_ORDER_NO . 'S1' === $asked['MerchantOrderNo'] ? $found( NW_COD )( $asked ) : $none ];
$first  = $again();
$second = $press();
$check( [ NW_ORDER_NO . 'S1' ] === $two && false === $first['success'] && true === $second['success'] && [] === $builds() && [ [ NW_ORDER_NO . 'S1', NW_COD['TradeNo'], '', 0 ] ] === $labels(), 'F8 先前送過兩個編號，藍新有的是後面那一個：接回那一張，沒有再送建單', $diag( $two, $first, $second ) );

// YS CART 沒有照外掛給的編號（訂單放掉過舊單時）。
$unheard( $found( NW_COD ) );
$GLOBALS['ys_filter_overrides'] = [ 'ys_ec_shipping_merchant_trade_no' => static fn ( $number ) => $number ];
$r = $again();
$check( false === $r['success'] && [] === $builds() && $free() && '藍新已經有編號 ' . NW_ORDER_NO . ' 的物流單，內容和這張訂單相同，但 YS CART 這次給的是另一個編號，不能接回。' . $new === $r['message'], 'F9 YS CART 給的是另一個編號：不建立第二張，請店家核對', $diag( $r ) );
$wait( 300 );
$r = $press();
$check( true === $r['success'] && NW_ORDER_NO . 'S2' === $labels()[0][0] && [ 'query ' . NW_ORDER_NO, 'create ' . NW_ORDER_NO . 'S2' ] === $calls(), 'F9 核對過再按一次：用新的編號建立，不會一直停住', $diag( $r ) );
// 1.1.4 寫下的句子沒有「5 分鐘後」，請店家直接再按。更新之後照原本的句子走，不再請店家多按幾次。
$before_115 = static function (): void {
	$db = $GLOBALS['wpdb'];
	foreach ( $db->rows['wp_ys_ec_shipping_label_attempts'] as &$row ) {
		$row['note'] = str_replace( '5 分鐘後再按一次建立', '再按一次建立', (string) $row['note'] );
	}
	unset( $row );
	M5Server::$durable = $db->rows;
};
foreach ( [ 'YS CART 給的是另一個編號' => [ [], true, [] ], '藍新那張門市不同' => [ [ 'StoreID' => '111111' ], false, [ 'query ' . NW_ORDER_NO ] ] ] as $case => [ $over, $own_number, $asks ] ) {
	$unheard( $found( $over + NW_COD ) );
	$keep = $GLOBALS['ys_filter_overrides'];
	if ( $own_number ) {
		$GLOBALS['ys_filter_overrides'] = [ 'ys_ec_shipping_merchant_trade_no' => static fn ( $number ) => $number ];
	}
	$again();
	$before_115();
	$GLOBALS['nw_sent'] = [];
	$r = $press();
	$GLOBALS['ys_filter_overrides'] = $keep;
	$check( true === $r['success'] && 1 === count( $builds() ) && NW_ORDER_NO !== $labels()[0][0] && [ ...$asks, 'create ' . $builds()[0] ] === $calls(), "F12 1.1.4 已經請店家核對過（{$case}）：更新後再按一次，用新的編號建立", $diag( $r ) );
}

// 5 分鐘從第一次請店家核對起算：中途再按不會往後延。
$unheard( $found( [ 'StoreID' => '111111' ] + NW_COD ) );
$said = $again()['message'];
$wait( 200 );
$f11 = [ $press()['message'] ];
$wait( 99 );
$f11[] = $press()['message'];
$check( [ $said, $said ] === $f11 && [] === $builds() && $free(), 'F11 請店家核對之後 200 秒、299 秒再按：都是同一句，不送', $diag( $said, $f11 ) );
$wait( 1 );
$r = $press();
$check( true === $r['success'] && 1 === count( $builds() ) && NW_ORDER_NO !== $labels()[0][0], 'F11 滿 300 秒再按：用新的編號建立，中途按過的不往後延', $diag( $r ) );
// 剛請店家核對過、這次藍新查不到或沒有回覆：一樣不送，訂單不鎖住。
foreach ( [ '沒有回覆' => $timeout, '查無' => $none, '系統異常' => $refused( '1108', '系統異常，無法查詢' ) ] as $case => $query ) {
	$unheard( $found( [ 'StoreID' => '111111' ] + NW_COD ) );
	$said = $again()['message'];
	$GLOBALS['nw_reply']['queryShipment'] = $query;
	$r = $press();
	$check( false === $r['success'] && [] === $builds() && $free() && $said === $r['message'], "F11 5 分鐘內再按、查詢{$case}：同一句，不送，訂單沒有鎖住", $diag( $said, $r ) );
}
// 藍新說編號已經有了、查無（請店家核對）的那一種。
$unheard( $none, $refused( '1103', '商店訂單編號已存在' ) );
$said = $again()['message'];
$GLOBALS['nw_reply']['createShipment'] = $made( NW_COD['TradeNo'] );
$GLOBALS['nw_sent'] = [];
$r = [ $press()['message'] ];
$wait( 299 );
$r[] = $press()['message'];
$check( [ $said, $said ] === $r && [] === $builds() && $free(), 'F11 藍新說編號已經有了、又查無：5 分鐘內再按是同一句，不送', $diag( $said, $r ) );
$wait( 1 );
$r = $press();
$check( true === $r['success'] && 1 === count( $builds() ) && NW_ORDER_NO !== $labels()[0][0], 'F11 同上，滿 300 秒：用新的編號建立', $diag( $r ) );
// YS CART 給的是另一個編號的那一種。
$unheard( $found( NW_COD ) );
$own = $GLOBALS['ys_filter_overrides'];
$GLOBALS['ys_filter_overrides'] = [ 'ys_ec_shipping_merchant_trade_no' => static fn ( $number ) => $number ];
$said = $again()['message'];
$r    = $press();
$GLOBALS['ys_filter_overrides'] = $own;
$check( false === $r['success'] && [] === $builds() && $free() && $said === $r['message'], 'F11 YS CART 給的是另一個編號：5 分鐘內再按是同一句，不送', $diag( $said, $r ) );

// 建好、店家取消過的物流單：用新的編號另外建立，不接回取消的那一張。
$db = $order( null );
$GLOBALS['nw_reply'] = [ 'createShipment' => $made( NW_COD['TradeNo'] ), 'queryShipment' => $found( NW_COD ) ];
$press();
$db->rows['wp_ys_ec_shipping_labels'][0]['is_cancelled'] = 1;
$db->rows['wp_ys_ec_shipping_labels'][0]['status']       = 'cancelled';
foreach ( $db->rows['wp_ys_ec_shipping_label_attempts'] as &$row ) {
	$row['state']            = 'terminal_cancelled';
	$row['active_order_key'] = null;
}
unset( $row );
foreach ( $db->rows['wp_ys_ec_shipping_dispatch_guards'] ?? [] as $i => $guard ) {
	$db->rows['wp_ys_ec_shipping_dispatch_guards'][ $i ]['active_attempt_id'] = 0;
}
M5Server::$durable = $db->rows;
$GLOBALS['nw_reply']['createShipment'] = $made( '26122300000000055' );
$r = $press();
$check( true === $r['success'] && [ 'create ' . NW_ORDER_NO, 'create ' . NW_ORDER_NO . 'S1' ] === $calls(), 'F10 取消過的物流單：用新的編號建立，不查也不接回舊的', $diag( $r ) );
$check( NW_ORDER_NO . 'S9' === OrderNumber::for_core( NW_ORDER_NO . 'S9', 42, 'ys_ec_ecpay_ship_unimart_c2c', 1 ), 'F10 別家物流的編號原樣交回' );

// ---- C 取貨人電子信箱。
$long = static fn ( int $length ): string => str_repeat( 'a', $length - 13 ) . '@mail.example';
foreach ( [
	'有顧客信箱'       => [ 'buyer@mail.example', 'buyer@mail.example' ],
	'沒有'             => [ '', 'shop@store.example' ],
	'格式不對'         => [ 'not-an-email', 'shop@store.example' ],
	'剛好 50 字'       => [ $long( 50 ), $long( 50 ) ],
	'51 字，不截短'    => [ $long( 51 ), 'shop@store.example' ],
] as $case => [ $email, $expected ] ) {
	$order( $paid( NW_ORDER_NO ), [ 'billing_email' => $email ] );
	$GLOBALS['nw_reply'] = [ 'createShipment' => $made(), 'modifyShipment' => $sealed( [ 'MerchantOrderNo' => NW_ORDER_NO ] ) ];
	$press();
	$GLOBALS['ys_requester']->modify_order( NW_ORDER_NO, [ 'order_id' => 42, 'receiver_name' => '王小明', 'receiver_phone' => '0987654321', 'receiver_store_id' => '896539' ] );
	$check( [ $expected ] === array_column( $sent( 'createShipment' ), 'UserEmail' ) && [ $expected ] === array_column( $sent( 'modifyShipment' ), 'UserEmail' ), 'C ' . $case . '：建立與修改都送 ' . $expected, $diag( strlen( $email ) ) );
}

// ---- D 收件人姓名長度。
foreach ( [ '王小明陳大', 'ABCDEFGHIJ', 'YS測試收', 'YS測試收件', 'Li Ming Wu' ] as $name ) {
	$order( $paid( NW_ORDER_NO ), [ 'billing_name' => $name ] );
	$GLOBALS['nw_reply'] = [ 'createShipment' => $made() ];
	$r = $press();
	$check( true === $r['success'] && [ $name ] === array_column( $sent( 'createShipment' ), 'UserName' ), 'D 「' . $name . '」送出', $diag( $r ) );
}
foreach ( [ '王小明陳大文', 'ABCDEFGHIJK', 'YSA測試收件', '王小明‧陳大', '𠮷𠮷𠮷𠮷𠮷𠮷' ] as $name ) {
	$order( $paid( NW_ORDER_NO ), [ 'billing_name' => $name ] );
	$GLOBALS['nw_reply'] = [ 'createShipment' => $made() ];
	$r = $press();
	$check( false === $r['success'] && [] === $GLOBALS['nw_sent'] && $free() && str_contains( (string) $r['message'], '收件人姓名超過長度，藍新不收（中文最多 5 個字，英文和數字最多 10 個）。請先改短再建立。' ), 'D 「' . $name . '」不送出、訂單沒有鎖住', $diag( $r ) );
}
$set( [ 'billing_name' => '王小明' ] );
$r = $press();
$check( true === $r['success'] && 1 === count( $builds() ), 'D 改短之後按一次就建好', $diag( $r ) );

echo "RESULT pass={$pass} fail={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
