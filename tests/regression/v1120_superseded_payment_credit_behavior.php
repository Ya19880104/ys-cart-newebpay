<?php
/**
 * 1.1.2：藍新先前付款嘗試（舊代碼）收到的已付款，交給 YS CART 3.0.6 的 credit_superseded_payment() 入帳
 * （12-04「收到錢要繼續流程、不卡收單」）。
 *
 * 跑外掛真碼（回呼處理、付款嘗試歸屬、店家信、入帳分流）加 YS CART 真的付款生命週期（P_REAL_LIFECYCLE）。
 * 夾具是 YS CART 的 tests/regression/_v26999_payment_settlement_fixture.php（記憶體訂單表、付款明細 CAS、店家信替身），
 * 另補四件：訂單表的狀態轉換寫入一起送來的純量欄位並核對純量前像、生命週期讀單的欄位投影、閒置連線讀明細
 * （三件同 YS CART 的 v30600_superseded_payment_credit_behavior），以及 YSOrderAdmin::log_order_event_once()。
 *
 *   C  訂單還在等付款：舊代碼的已付款入帳成已付款（核心開新的一代、訂單列記這筆交易、進行中那一次移進歷史），
 *      不記遲到付款帳本、不寄藍新店家信，發一次付款狀態變更 action。訂單列記著進行中那一次的商店訂單編號（藍新建立交易時
 *      寫的）、訂單列是空的、進行中那一次是別家金流，都一樣入帳。入帳後退款送的是入帳那一筆的商店訂單編號（RF）。
 *   D  已關單、從沒收過款：恢復成已付款，核心寄一封恢復信，藍新不另寄。
 *   K  已關單、關單前收過款：一律交核心，核心回 duplicate（留紀錄、寄店家信），藍新只記帳本與訂單事件；同一筆重送核心回
 *      已處理的重播，藍新回收到、不再記、不再寄。
 *   X  核心不入帳、藍新照現行（遲到付款帳本＋訂單事件＋藍新店家信一封）：已付款又收到舊代碼（重複付款）、訂單列記的號碼
 *      不屬於這張單任何一次付款嘗試（unsupported）、付款嘗試歷史裡找不到那一次、那一次的環境（測試／正式）和現在不同、
 *      開著的單實收金額或幣別不符（核心留備註）、交給核心時那一次已經對不上（stale）、讀單之後被另一筆款付清（already_paid）。
 *   N  已關單而實收金額或幣別不符：核心留備註並寄店家信，藍新記帳本與訂單事件、不另寄。
 *   R  同一筆重送：入帳後重送不再入帳、不記帳本、不重寄；讀單之後被同一筆款付清（already_paid）也只回收到。
 *   E  核心沒有證實入帳：交給核心時丟例外、同時另一個請求先入帳（lost）、核心回 error，都不 ACK（讓藍新重送），不記帳本；
 *      重送就入帳或回收到。訂單在交給核心前被刪掉（rejected）：回收到、留警告日誌。
 *   O  YS CART 沒有 credit_superseded_payment()（3.0.5）：每一格都照現行，不 fatal。用 --core 指到 3.0.5 的目錄跑同一支。
 *
 * 期待值是含「訂單列記著已知付款嘗試的號碼不算已綁另一筆交易」的 YS CART 3.0.6；對沒有這條規則的 3.0.6 跑，C、D、K 那幾格會紅。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1120_superseded_payment_credit_behavior.php --core=<YS CART 根目錄> [--root=<外掛根目錄>]
 * 沒給 --core 時印 SKIP 並以 0 結束。
 */
declare( strict_types = 1 );

$opts   = getopt( '', [ 'core:', 'root:' ] );
$core   = is_string( $opts['core'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['core'] ), '/' ) : '';
$plugin = is_string( $opts['root'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['root'] ), '/' ) : str_replace( '\\', '/', dirname( __DIR__, 2 ) );
if ( '' === $core ) {
	echo "SKIP v1120 superseded payment credit: --core not given\n";
	exit( 0 );
}
$creg = $core . '/tests/regression';
if ( ! is_file( $creg . '/_v26999_payment_settlement_fixture.php' ) ) {
	fwrite( STDERR, "core fixture missing under {$creg}\n" );
	exit( 2 );
}
$lifecycle_src = (string) file_get_contents( $core . '/src/Services/Payment/YSPaymentLifecycleService.php' );
$core_credits  = str_contains( $lifecycle_src, 'public static function credit_superseded_payment(' );

require_once $creg . '/_payment_detail_json_fixture.php';
define( 'P_REAL_LIFECYCLE', true );
eval( <<<'PHP'
namespace YangSheep\Ecommerce\Services\Payment {
 final class YSPaymentEffects {
  public const KEY='_test_paid_effects'; public const PAID_EFFECTS=[];
  public const PAYUNI_CARD_RECOVERY='test_recovery'; public static array $plans=[];
  /** 指定訂單的付款成功收據（E 組的已處理重播格用；其他訂單沒有收據，同 YS CART 的替身）。 */
  public static array $receipts=[];
  public static function receipt_id(int $id,string $target,array $detail):string{return isset(self::$receipts[$id])?'r'.$id:'';}
  public static function plan_in_detail(array $detail,int $id,string $target,array $effects,?string $time=null):array{self::$plans[]=['id'=>$id,'target'=>$target,'generation'=>$detail['ys_payment_attempt']['generation']??null];return $detail;}
  public static function receipt(array $detail,string $id):array{return self::$receipts[(int)substr($id,1)]??[];}
 }
}
namespace YangSheep\Ecommerce\Bootstrap {
 final class YSOrderStatusEventRuntime {
  public static array $drained=[];
  public static function drain_order_now(int $id):array{self::$drained[]=$id;return ['success'=>true,'outcome'=>'drained','completed'=>0];}
 }
}
PHP );

$fixture = (string) file_get_contents( $creg . '/_v26999_payment_settlement_fixture.php' );
// 夾具在 YS CART 的測試目錄裡被 eval；這裡從外掛的測試目錄 eval，__DIR__ 改成夾具原本的目錄。
$fixture = str_replace( '__DIR__', var_export( $creg, true ), $fixture );
$seam = static function ( string $search, string $replace, string $label, bool $required ) use ( &$fixture ): void {
	$fixture = str_replace( $search, $replace, $fixture, $hits );
	if ( 1 !== $hits && $required ) {
		throw new RuntimeException( $label . ' fixture drift' );
	}
};
$read = <<<'PHP'
            if (1===preg_match('/^SELECT (status, payment_detail, total(?:, (?:gateway_id|payment_method|gateway_trade_no|customer_id|user_id|subscription_period_key|paid_at))*) FROM wp_ys_ec_orders WHERE id = %d$/D',$sql,$projection)
                &&1===count($args)&&is_int($args[0])) {
                $row=\YangSheep\Ecommerce\Models\YSOrder::$rows[$args[0]]??null;
                if(!is_array($row)){return null;}
                return (object)array_intersect_key($row,array_fill_keys(explode(', ',$projection[1]),true));
            }
PHP;
// 生命週期的三件只在 YS CART 有 credit_superseded_payment() 時必要（3.0.5 的夾具形狀不同，那一版不會走到生命週期）。
$seam( "\t\t\t\$expected = 'SELECT /* ys_refund_freeze_option_read */", $read . "\n\t\t\t\$expected = 'SELECT /* ys_refund_freeze_option_read */", 'lifecycle projection', $core_credits );
$seam( 'unset( $expected_total );', 'unset( $expected_total ); $p_extra = $extra; $p_pre = $expected_values;', 'transition columns', $core_credits );
$seam(
	"self::\$rows[ \$id ]['payment_detail'] = \$next_detail;",
	"foreach ( \$p_pre as \$p_k => \$p_v ) { \$p_now_v = \$row[ \$p_k ] ?? null; if ( ( null === \$p_v ? null : (string) \$p_v ) !== ( null === \$p_now_v ? null : (string) \$p_now_v ) ) { self::\$rows[ \$id ]['status'] = \$expected_status; return self::TRANSITION_LOST; } }\n\t\t\tself::\$rows[ \$id ]['payment_detail'] = \$next_detail; foreach ( \$p_extra as \$p_k => \$p_v ) { self::\$rows[ \$id ][ \$p_k ] = \$p_v; }",
	'transition write',
	$core_credits
);
$seam(
	"\t\tpublic static function read( int \$id, ?object \$db = null, ?array \$fence = null ): ?array {",
	"\t\tpublic static function idle_session_matches( object \$db, array \$fence ): bool { return \$fence === self::capture_idle_session( \$db ); }\n"
		. "\t\tpublic static function read_idle( int \$id, object \$db, array \$idle ): ?array { return self::idle_session_matches( \$db, \$idle ) ? self::read( \$id ) : null; }\n"
		. "\t\tpublic static function read( int \$id, ?object \$db = null, ?array \$fence = null ): ?array {",
	'idle read',
	$core_credits
);
// 外掛的帳本與「不認得號碼」都寫訂單事件（YS CART 3.0.2 起的 log_order_event_once()）；夾具只有 log_order_event()。
$seam(
	'public static function log_order_event( int $id, string $action, array $data = [] ): void { self::$events[] = [ $id, $action, $data ]; }',
	'public static function log_order_event( int $id, string $action, array $data = [] ): void { self::$events[] = [ $id, $action, $data ]; }'
		. "\n\t\tpublic static array \$once = [];"
		. "\n\t\tpublic static function log_order_event_once( int \$id, string \$action, string \$key, array \$data = [] ): bool { if ( isset( self::\$once[ \$id ][ \$key ] ) ) { return true; } self::\$once[ \$id ][ \$key ] = true; self::\$events[] = [ \$id, \$action, \$data + [ 'idempotency_key' => \$key ] ]; return true; }",
	'order event once',
	true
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

use YangSheep\Ecommerce\Admin\YSOrderAdmin as Admin;
use YangSheep\Ecommerce\Email\YSEmailManager as Mail;
use YangSheep\Ecommerce\Models\YSOrder as O;
use YangSheep\Ecommerce\Services\Order\YSOrderRefundEligibility as Eligibility;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService as Lifecycle;
use YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy as P;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayWebhookHandler as H;

$credits = method_exists( Lifecycle::class, 'credit_superseded_payment' );
echo 'MODE core=' . ( preg_match( '/\* Version:\s*(\S+)/', (string) file_get_contents( $core . '/ys-cart.php' ), $m ) ? $m[1] : '?' )
	. ' credit_superseded_payment=' . ( $credits ? 'yes' : 'no' ) . "\n";
if ( $credits !== $core_credits ) {
	throw new RuntimeException( 'core source and loaded class disagree about credit_superseded_payment' );
}

$pass  = 0;
$fail  = 0;
$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
	if ( $ok ) { ++$pass; echo "PASS {$label}\n"; return; }
	++$fail; echo "FAIL {$label} " . json_encode( $diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) . "\n";
};

p_reset();
$now   = (int) $GLOBALS['p_now'];
$hooks = [];
$reset = static function () use ( &$hooks ): void {
	p_reset();
	Admin::$once = [];
	$hooks       = [];
	$GLOBALS['p_actions'] = [
		'ys_newebpay_payment_status_changed' => static function ( ...$args ) use ( &$hooks ): void { $hooks[] = $args; },
	];
	\YangSheep\Ecommerce\YSEcommerce::$settings['ys_ec_newebpay_test_mode'] = '1';
};
$reset();

const NW_CREDIT = 'ys_ec_newebpay_credit';
const NW_ATM    = 'ys_ec_newebpay_atm';
$n1 = static fn ( int $id ): string => 'YS' . $id . 'T1700000000';
$n2 = static fn ( int $id ): string => 'YS' . $id . 'T1700000500';

/**
 * 一張藍新訂單：歷史裡是第 1 代信用卡（舊代碼 n1），目前是第 2 代（預設藍新 ATM，代碼 n2，派送已送出）。
 * 訂單列的 gateway_trade_no 預設照 1.1.1：進行中那一次是藍新時記它的商店訂單編號（建立交易時寫的），是別家（綠界）時空字串。
 *
 * @param array<string,mixed> $row
 * @param array<string,mixed> $o current: 'newebpay'｜'ecpay'；history_fields；no_history；detail
 */
$seed = static function ( int $id, array $row = [], array $o = [] ) use ( $now, $n1, $n2 ): void {
	$current  = (string) ( $o['current'] ?? 'newebpay' );
	$cur_gw   = 'ecpay' === $current ? 'ys_ec_ecpay_atm' : NW_ATM;
	$old      = [ 'id' => $n1( $id ), 'generation' => 1, 'nonce' => str_repeat( 'a', 32 ), 'provider' => 'newebpay', 'gateway_id' => NW_CREDIT, 'started_at' => p_site( $now - 7200 ) ];
	$new_id   = 'ecpay' === $current ? 'EC' . $id . 'N2' : $n2( $id );
	$new      = [ 'id' => $new_id, 'generation' => 2, 'nonce' => str_repeat( 'b', 32 ), 'provider' => $current, 'gateway_id' => $cur_gw, 'started_at' => p_site( $now - 3600 ) ];
	$dispatch = Dispatch::make( $id, $new, $cur_gw )['record'];
	$dispatch['state']        = 'submitted';
	$dispatch['submitted_at'] = $now - 3500;
	$history_fields = array_merge( [
		'mer_trade_no'               => $n1( $id ),
		'newebpay_merchant_order_no' => $n1( $id ),
		'newebpay_operation_key'     => Dispatch::operation_key( $id, $old ),
		'newebpay_method'            => 'credit',
		'newebpay_test_mode'         => '1',
		'newebpay_form_created_at'   => p_site( $now - 7200 ),
		'payment_provider'           => 'newebpay',
	], (array) ( $o['history_fields'] ?? [] ) );
	$detail = [
		'ys_payment_attempt'         => $new,
		'ys_payment_attempt_history' => ! empty( $o['no_history'] ) ? [] : [ [ 'attempt' => $old, 'fields' => $history_fields, 'retired_at' => p_site( $now - 3600 ) ] ],
		'ys_payment_dispatch'        => $dispatch,
	];
	if ( 'ecpay' === $current ) {
		$detail += [ 'mer_trade_no' => $new_id, 'ecpay_merchant_trade_no' => $new_id, 'payment_method' => $cur_gw ];
	} else {
		$detail += [
			'mer_trade_no'               => $n2( $id ),
			'newebpay_merchant_order_no' => $n2( $id ),
			'newebpay_operation_key'     => Dispatch::operation_key( $id, $new ),
			'newebpay_method'            => 'atm',
			'newebpay_test_mode'         => '1',
			'newebpay_form_created_at'   => p_site( $now - 3600 ),
			'payment_provider'           => 'newebpay',
		];
	}
	$detail = array_replace( $detail, (array) ( $o['detail'] ?? [] ) );
	p_seed( $id, $detail, array_merge( [
		'status' => 'pending', 'payment_method' => $cur_gw, 'gateway_id' => $cur_gw, 'gateway_trade_no' => 'ecpay' === $current ? '' : $n2( $id ),
		'currency' => 'TWD', 'paid_at' => null, 'total' => '1000.00',
	], $row ) );
};
/** 藍新已驗章的付款成功回呼（解密後的形狀）。 */
$paid = static fn ( string $number, string $trade, int $amount = 1000 ): array => [
	'Status'  => 'SUCCESS',
	'Message' => '授權成功',
	'Result'  => [
		'MerchantID' => 'MS100000001', 'Amt' => $amount, 'TradeNo' => $trade, 'MerchantOrderNo' => $number, 'PaymentType' => 'CREDIT',
		'RespondType' => 'JSON', 'PayTime' => '2026-12-22 10:00:00', 'IP' => '127.0.0.1', 'EscrowBank' => 'HNCB',
		'RespondCode' => '00', 'Auth' => '930637', 'Card6No' => '400022', 'Card4No' => '1111',
	],
];
$detail_of  = static fn ( int $id ): array => p_detail_of( $id );
$ledger     = static fn ( int $id, string $number ): int => count( (array) ( p_detail_of( $id )['_ys_newebpay_late_settlements'][ $number ] ?? [] ) );
$nw_mail    = static fn ( int $id ): int => count( array_filter( Mail::$sent, static fn ( array $m ): bool => 'admin_payment_settlement_unresolved' === $m[1] && $id === $m[2] ) );
$core_mail  = static fn ( int $id ): int => count( array_filter( Mail::$sent, static fn ( array $m ): bool => P::TEMPLATE_PAID_AFTER_CLOSE === $m[1] && $id === $m[2] ) );
$late_event = static fn ( int $id ): int => count( array_filter( Admin::$events, static fn ( array $e ): bool => $id === $e[0] && 'newebpay_late_settlement' === $e[1] ) );
$notes      = static fn ( int $id ): array => array_column( (array) ( p_detail_of( $id )['notes'] ?? [] ), 'note' );
$credit_notes = static fn ( int $id, string $trade ): int => count( array_filter( $notes( $id ), static fn ( string $n ): bool => str_contains( $n, '先前的付款嘗試' ) && str_contains( $n, $trade ) ) );
$transitions  = static fn ( int $id ): int => count( array_filter( O::$transitions, static fn ( array $t ): bool => $id === $t['id'] ) );
$hook_count   = static function ( int $id ) use ( &$hooks ): int { return count( array_filter( $hooks, static fn ( array $h ): bool => $id === ( $h[0] ?? null ) ) ); };
$generation   = static fn ( int $id ): mixed => p_detail_of( $id )['ys_payment_attempt']['generation'] ?? null;
/** 照現行：遲到付款帳本一筆、訂單事件一筆、藍新店家信一封，訂單沒被核心改動（沒有入帳事實、第 2 代還在）。 */
$kept = static function ( int $id, string $number, int $mails = 1 ) use ( $ledger, $late_event, $nw_mail, $generation ): bool {
	$d = p_detail_of( $id );
	return 1 === $ledger( $id, $number ) && 1 === $late_event( $id ) && $mails === $nw_mail( $id )
		&& 2 === $generation( $id ) && ! isset( $d['_ys_retired_collection'] );
};
$facts = static fn ( int $id ): array => [
	'row'     => array_intersect_key( O::$rows[ $id ] ?? [], array_flip( [ 'status', 'gateway_id', 'payment_method', 'gateway_trade_no', 'total', 'paid_at' ] ) ),
	'attempt' => p_detail_of( $id )['ys_payment_attempt'] ?? null,
	'ledger'  => p_detail_of( $id )['_ys_newebpay_late_settlements'] ?? null,
	'retired' => p_detail_of( $id )['_ys_retired_collection'] ?? null,
	'mails'   => array_map( static fn ( array $m ): string => $m[1] . '#' . $m[2], Mail::$sent ),
	'events'  => array_map( static fn ( array $e ): string => $e[1] . '#' . $e[0], Admin::$events ),
	'notes'   => array_slice( array_column( (array) ( p_detail_of( $id )['notes'] ?? [] ), 'note' ), -3 ),
];

/** 交給核心時（第 3 次讀單＝核心自己讀訂單；前兩次是回呼處理與入帳分流）先改動訂單，模擬讀單之後、核心讀單之前另一個請求動了它。 */
$at_core_read = static function ( int $id, callable $mutate ) use ( $credits ): void {
	$finds = 0;
	O::$on_find = static function ( int $fid ) use ( &$finds, $id, $mutate, $credits ): void {
		if ( $id !== $fid || ! $credits ) { return; }
		if ( 3 === ++$finds ) { $mutate(); }
	};
};
$warned = static fn ( string $needle ): int => count( array_filter( \YangSheep\Ecommerce\Utils\YSLogger::$entries, static fn ( array $e ): bool => 'warning' === $e[0] && str_contains( (string) $e[2], $needle ) ) );
/** 已關單、關單前收過款：核心回 duplicate（核心留紀錄並寄店家信），藍新只記帳本與訂單事件。 */
$duplicate_kept = static function ( int $id, string $number ) use ( $ledger, $late_event, $nw_mail, $core_mail, $generation ): bool {
	$d = p_detail_of( $id );
	return 1 === $ledger( $id, $number ) && 1 === $late_event( $id ) && 0 === $nw_mail( $id ) && 1 === $core_mail( $id )
		&& 2 === $generation( $id ) && ! isset( $d['_ys_retired_collection'] );
};

// ── C：訂單還在等付款，舊代碼付款成功 ─────────────────────────────────────────────────────────────
// 訂單列記著進行中那一次（藍新 ATM）的商店訂單編號（1.1.1 建立交易時寫的）。
$seed( 701 );
$c0_row = O::$rows[701]['gateway_trade_no'];
$c1 = H::handle( 701, $paid( $n1( 701 ), 'TNW701A' ) );
$d701 = $detail_of( 701 );
if ( $credits ) {
	$check( $n2( 701 ) === $c0_row && true === $c1['ack'] && 'superseded_credit' === $c1['action'] && 'processing' === O::$rows[701]['status']
		&& 'TNW701A' === O::$rows[701]['gateway_trade_no'] && NW_CREDIT === O::$rows[701]['gateway_id'] && NW_CREDIT === O::$rows[701]['payment_method'],
		'C1 an old code paid on an order still awaiting payment (row names the in-flight merchant order number) is credited: processing, the row names this transaction and the credit gateway', [ $c0_row, $c1, $facts( 701 ) ] );
	$attempt = $d701['ys_payment_attempt'] ?? [];
	$history = (array) ( $d701['ys_payment_attempt_history'] ?? [] );
	$voided  = end( $history );
	$check( 3 === ( $attempt['generation'] ?? null ) && 'newebpay' === ( $attempt['provider'] ?? null ) && NW_CREDIT === ( $attempt['gateway_id'] ?? null )
		&& $n1( 701 ) === ( $attempt['id'] ?? null ) && is_array( $voided ) && 2 === ( $voided['attempt']['generation'] ?? null )
		&& $n2( 701 ) === ( $voided['fields']['newebpay_merchant_order_no'] ?? null ) && $n2( 701 ) === ( $voided['fields']['mer_trade_no'] ?? null )
		&& isset( $voided['fields']['newebpay_operation_key'] )
		&& ! array_key_exists( 'newebpay_operation_key', $d701 ) && $n1( 701 ) === ( $d701['newebpay_merchant_order_no'] ?? null )
		&& $n1( 701 ) === ( $d701['mer_trade_no'] ?? null ) && 'credit' === ( $d701['newebpay_method'] ?? null ) && 'newebpay' === ( $d701['payment_provider'] ?? null ),
		'C2 a new generation names the credited code; the in-flight ATM attempt (and the number the row held) moves to history with its own newebpay keys', [ $attempt, $voided, array_intersect_key( $d701, array_flip( [ 'mer_trade_no', 'newebpay_merchant_order_no', 'newebpay_method', 'newebpay_operation_key', 'payment_provider' ] ) ) ] );
	$check( [ 'provider' => 'newebpay', 'reference' => $n1( 701 ), 'trade_no' => 'TNW701A', 'amount_minor' => 100000 ] === ( $d701['_ys_retired_collection'] ?? null )
		&& 1 === $credit_notes( 701, 'TNW701A' ),
		'C3 the core credit fact and one success note name the earlier code and this transaction', [ $d701['_ys_retired_collection'] ?? null, $notes( 701 ) ] );
	$check( 0 === $ledger( 701, $n1( 701 ) ) && 0 === $late_event( 701 ) && 0 === $nw_mail( 701 ) && 0 === $core_mail( 701 ),
		'C4 a credited payment is not recorded as a late payment and no merchant mail is sent', $facts( 701 ) );
	$check( 1 === $hook_count( 701 ) && 'superseded_credit' === ( $hooks[0][2] ?? null ) && 'paid' === ( $hooks[0][3] ?? null ),
		'C5 the payment status changed action fires once for the credit', $hooks );
} else {
	$check( true === $c1['ack'] && 'late_settlement_recorded' === $c1['action'] && 'pending' === O::$rows[701]['status'] && $kept( 701, $n1( 701 ) )
		&& $n2( 701 ) === O::$rows[701]['gateway_trade_no'] && 0 === $hook_count( 701 ),
		'O1 without the core credit API the old code paid is recorded as today (ledger, order event, one merchant mail), no fatal', [ $c1, $facts( 701 ) ] );
}
// R：同一筆重送。
$r1_transitions = $transitions( 701 );
$r1 = H::handle( 701, $paid( $n1( 701 ), 'TNW701A' ) );
if ( $credits ) {
	$check( true === $r1['ack'] && 'processing' === O::$rows[701]['status'] && 'TNW701A' === O::$rows[701]['gateway_trade_no']
		&& 3 === $generation( 701 ) && $r1_transitions === $transitions( 701 ) && 1 === $credit_notes( 701, 'TNW701A' )
		&& 0 === $ledger( 701, $n1( 701 ) ) && 0 === $nw_mail( 701 ) && 1 === $hook_count( 701 ),
		'R1 the same paid callback resent after the credit is acknowledged without a second credit, ledger, mail or action', [ $r1, $facts( 701 ), $hooks ] );
} else {
	$check( true === $r1['ack'] && $kept( 701, $n1( 701 ) ), 'O2 the resend on the old core records nothing twice and mails once', [ $r1, $facts( 701 ) ] );
}
// RF：入帳後退款打的是入帳那一筆（GatewayBase 退款讀 current_number() 與付款明細根層 trade_no；信用卡先送查詢）。
if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'v1120-test-auth-key-not-a-secret' );
}
if ( ! class_exists( 'WP_Error', false ) ) {
	eval( 'class WP_Error { public function __construct( private string $code = "", private string $message = "" ) {} public function get_error_code(): string { return $this->code; } public function get_error_message(): string { return $this->message; } }' );
}
if ( ! function_exists( 'is_wp_error' ) ) {
	eval( 'function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }' );
}
if ( ! function_exists( 'wp_remote_post' ) ) {
	eval( 'function wp_remote_post( string $url, array $args = [] ): array { $form = []; parse_str( (string) ( $args["body"] ?? "" ), $form ); $GLOBALS["v1120_http"][] = [ $url, $form ]; return [ "response" => [ "code" => 200 ], "body" => json_encode( [ "Status" => "TRA10021", "Message" => "test stop" ] ) ]; }' );
	eval( 'function wp_remote_retrieve_response_code( mixed $response ): int { return is_array( $response ) ? (int) ( $response["response"]["code"] ?? 0 ) : 0; }' );
	eval( 'function wp_remote_retrieve_body( mixed $response ): string { return is_array( $response ) ? (string) ( $response["body"] ?? "" ) : ""; }' );
}
if ( $credits ) {
	\YangSheep\Ecommerce\YSEcommerce::$settings['ys_ec_newebpay_merchant_id'] = 'MS100000001';
	\YangSheep\Ecommerce\YSEcommerce::$settings['ys_ec_newebpay_hash_key']    = str_repeat( 'k', 32 );
	\YangSheep\Ecommerce\YSEcommerce::$settings['ys_ec_newebpay_hash_iv']     = str_repeat( 'v', 16 );
	$GLOBALS['v1120_http'] = [];
	$rf_row    = O::find( 701 );
	$rf_number = \YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentAttempt::current_number( 701, $rf_row, $detail_of( 701 ) );
	try {
		$rf = ( new \YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayCreditGateway() )->process_refund( 701, 1000.0, 'v1120', [ 'refund_request_id' => 'rf701' ] );
	} catch ( Throwable $error ) {
		$rf = [ 'threw' => get_class( $error ) . ': ' . $error->getMessage() ];
	}
	$rf_query = $GLOBALS['v1120_http'][0][1] ?? [];
	$check( $n1( 701 ) === $rf_number && 'TNW701A' === ( $detail_of( 701 )['trade_no'] ?? null ) && 1 === count( $GLOBALS['v1120_http'] )
		&& str_contains( (string) ( $GLOBALS['v1120_http'][0][0] ?? '' ), 'QueryTradeInfo' ) && $n1( 701 ) === ( $rf_query['MerchantOrderNo'] ?? null )
		&& '1000' === ( $rf_query['Amt'] ?? null ) && false === ( $rf['success'] ?? null ),
		'RF1 a refund after the credit targets the credited payment: the current merchant order number is the credited code, the root trade is its TradeNo, and the refund query asks newebpay about that code', [ $rf_number, $detail_of( 701 )['trade_no'] ?? null, $GLOBALS['v1120_http'], $rf ] );
	foreach ( [ 'ys_ec_newebpay_merchant_id', 'ys_ec_newebpay_hash_key', 'ys_ec_newebpay_hash_iv' ] as $key ) {
		unset( \YangSheep\Ecommerce\YSEcommerce::$settings[ $key ] );
	}
}

// 訂單列是空的（進行中那一次還沒在訂單列記號碼）。
$reset();
$seed( 703, [ 'gateway_trade_no' => '' ] );
$c7 = H::handle( 703, $paid( $n1( 703 ), 'TNW703A' ) );
$check( true === $c7['ack'] && ( $credits
		? 'superseded_credit' === $c7['action'] && 'processing' === O::$rows[703]['status'] && 'TNW703A' === O::$rows[703]['gateway_trade_no'] && 0 === $ledger( 703, $n1( 703 ) )
		: $kept( 703, $n1( 703 ) ) ),
	$credits ? 'C7 an order whose row has no transaction number is credited the same way' : 'O7 an empty-row order on the old core: recorded as today', [ $c7, $facts( 703 ) ] );

// 進行中那一次是別家金流（綠界 ATM，訂單列空的）。
$reset();
$seed( 702, [], [ 'current' => 'ecpay' ] );
$c6 = H::handle( 702, $paid( $n1( 702 ), 'TNW702A' ) );
if ( $credits ) {
	$check( true === $c6['ack'] && 'processing' === O::$rows[702]['status'] && 'TNW702A' === O::$rows[702]['gateway_trade_no']
		&& NW_CREDIT === O::$rows[702]['gateway_id'] && 3 === $generation( 702 ) && 0 === $ledger( 702, $n1( 702 ) ) && 0 === $nw_mail( 702 ),
		'C6 the old newebpay code is credited when the in-flight attempt belongs to another gateway', [ $c6, $facts( 702 ) ] );
} else {
	$check( true === $c6['ack'] && $kept( 702, $n1( 702 ) ), 'O3 another-gateway in-flight order on the old core: recorded as today', [ $c6, $facts( 702 ) ] );
}

// ── D：已關單（逾時）、從沒收過款 ─────────────────────────────────────────────────────────────────
$reset();
$seed( 711, [ 'status' => 'timeout' ] );
$d1 = H::handle( 711, $paid( $n1( 711 ), 'TNW711A' ) );
if ( $credits ) {
	$restored = $detail_of( 711 )[ P::STATE_KEY ][ P::RESTORED_KEY ] ?? null;
	$check( true === $d1['ack'] && 'superseded_credit' === $d1['action'] && 'processing' === O::$rows[711]['status']
		&& 'TNW711A' === O::$rows[711]['gateway_trade_no'] && 3 === $generation( 711 ) && is_array( $restored ) && [] !== $restored,
		'D1 a closed order never paid is restored to paid by the old code payment', [ $d1, $facts( 711 ) ] );
	$check( 1 === $core_mail( 711 ) && 0 === $nw_mail( 711 ) && 0 === $ledger( 711, $n1( 711 ) ) && 1 === $hook_count( 711 ),
		'D2 the core sends its one restored-order mail; newebpay sends none and records no late payment', $facts( 711 ) );
} else {
	$check( true === $d1['ack'] && 'timeout' === O::$rows[711]['status'] && $kept( 711, $n1( 711 ) ) && 0 === $core_mail( 711 ),
		'O4 a closed order on the old core: recorded as today, not restored', [ $d1, $facts( 711 ) ] );
}
$d3 = H::handle( 711, $paid( $n1( 711 ), 'TNW711A' ) );
$check( true === $d3['ack'] && ( $credits
		? 1 === $core_mail( 711 ) && 0 === $nw_mail( 711 ) && 0 === $ledger( 711, $n1( 711 ) ) && 1 === $hook_count( 711 ) && 'processing' === O::$rows[711]['status']
		: $kept( 711, $n1( 711 ) ) ),
	'R2 the resent closed-order payment mails no one twice and records nothing new', [ $d3, $facts( 711 ) ] );

// ── K：已關單、關單前收過款（只取消、不退款）：一律交核心，核心回 duplicate ─────────────────────────────
$reset();
$seed( 722, [ 'status' => 'cancelled', 'gateway_trade_no' => 'TORIG722', 'paid_at' => p_site( $now - 5000 ) ] );
$k2_pre = Eligibility::original_payment_recorded( O::find( 722 ) );
$k2 = H::handle( 722, $paid( $n1( 722 ), 'TNW722A' ) );
$check( $k2_pre && true === $k2['ack'] && 'cancelled' === O::$rows[722]['status'] && 'TORIG722' === O::$rows[722]['gateway_trade_no'] && 0 === $hook_count( 722 )
	&& ( $credits ? $duplicate_kept( 722, $n1( 722 ) ) : $kept( 722, $n1( 722 ) ) && 0 === $core_mail( 722 ) ),
	$credits
		? 'K1 a closed order that was paid once goes to the core, which answers duplicate (its record and one merchant mail); newebpay keeps its ledger and event without a second mail'
		: 'O5 a closed order paid once on the old core: recorded as today (one newebpay mail)',
	[ $k2_pre, $k2, $facts( 722 ) ] );
$k2r = H::handle( 722, $paid( $n1( 722 ), 'TNW722A' ) );
$check( true === $k2r['ack'] && ( $credits
		? 'late_settlement_already_recorded' === $k2r['action'] && $duplicate_kept( 722, $n1( 722 ) )
			&& 1 === count( array_filter( $notes( 722 ), static fn ( string $n ): bool => str_contains( $n, 'TNW722A' ) ) )
		: $kept( 722, $n1( 722 ) ) ),
	$credits
		? 'K2 the same payment resent to the paid-once closed order: the core answers duplicate again without a second note or mail, newebpay finds it already recorded'
		: 'R5 the resend on the old core records and mails nothing twice',
	[ $k2r, $facts( 722 ) ] );

// K3 已處理的重播：已關單、關單前收過款，訂單記下的交易就是這筆，付款成功收據也在：核心回 idempotent（closed_receipt_replay）。
$reset();
$seed( 738, [ 'status' => 'cancelled', 'gateway_trade_no' => 'TNW738A', 'paid_at' => p_site( $now - 5000 ) ], [ 'detail' => [ 'trade_no' => 'TNW738A', 'gateway_trade_no' => 'TNW738A' ] ] );
\YangSheep\Ecommerce\Services\Payment\YSPaymentEffects::$receipts[738] = [ 'target' => 'processing', 'generation' => 2, 'effects' => [] ];
$k3r = H::handle( 738, $paid( $n1( 738 ), 'TNW738A' ) );
\YangSheep\Ecommerce\Services\Payment\YSPaymentEffects::$receipts = [];
$check( true === $k3r['ack'] && ( $credits
		? 'superseded_credit_idempotent' === $k3r['action'] && 0 === $ledger( 738, $n1( 738 ) ) && 0 === $nw_mail( 738 ) && 0 === $core_mail( 738 ) && 0 === $late_event( 738 )
		: $kept( 738, $n1( 738 ) ) ),
	$credits ? 'K3 a processed replay on a closed order (core idempotent, closed_receipt_replay) is acknowledged without ledger, event or mail' : 'O11 the same replay on the old core: recorded as today',
	[ $k3r, $facts( 738 ) ] );

// ── X：核心不入帳，藍新照現行 ─────────────────────────────────────────────────────────────────────
// X1 已付款（目前那一次付清）又收到舊代碼：重複付款（藍新不交核心）。
$reset();
$seed( 721, [ 'status' => 'processing', 'gateway_trade_no' => 'TCUR721', 'paid_at' => p_site( $now - 600 ) ] );
$k1 = H::handle( 721, $paid( $n1( 721 ), 'TNW721A' ) );
$check( true === $k1['ack'] && 'late_settlement_recorded' === $k1['action'] && $kept( 721, $n1( 721 ) )
	&& 'processing' === O::$rows[721]['status'] && 'TCUR721' === O::$rows[721]['gateway_trade_no'] && 0 === $hook_count( 721 ) && 0 === $core_mail( 721 ),
	'X1 a paid order receiving an old code payment is recorded as a duplicate payment (ledger, event, one mail)', [ $k1, $facts( 721 ) ] );
$k1r = H::handle( 721, $paid( $n1( 721 ), 'TNW721A' ) );
$check( true === $k1r['ack'] && $kept( 721, $n1( 721 ) ), 'R3 the duplicate resent records and mails nothing twice', [ $k1r, $facts( 721 ) ] );

// X2 訂單列記的號碼不屬於這張單任何一次付款嘗試：核心 unsupported（零寫入），藍新照現行。
$reset();
$seed( 723, [ 'gateway_trade_no' => 'TFOREIGN723' ] );
$k3 = H::handle( 723, $paid( $n1( 723 ), 'TNW723A' ) );
$check( true === $k3['ack'] && 'late_settlement_recorded' === $k3['action'] && $kept( 723, $n1( 723 ) ) && 'pending' === O::$rows[723]['status']
	&& 'TFOREIGN723' === O::$rows[723]['gateway_trade_no'] && 0 === $credit_notes( 723, 'TNW723A' ) && 0 === $hook_count( 723 ),
	'X2 an order whose row names a number no attempt of this order knows is not credited (unsupported): recorded as today with one newebpay mail', [ $k3, $facts( 723 ) ] );

// X3 歷史裡沒有那一次（號碼只在遲到付款帳本）。
$reset();
$seed( 724, [], [ 'no_history' => true, 'detail' => [ '_ys_newebpay_late_settlements' => [ $n1( 724 ) => [] ] ] ] );
$k4 = H::handle( 724, $paid( $n1( 724 ), 'TNW724A' ) );
$check( true === $k4['ack'] && $kept( 724, $n1( 724 ) ) && 'pending' === O::$rows[724]['status'] && 0 === $credit_notes( 724, 'TNW724A' ),
	'X3 a code the attempt history cannot prove is recorded as today (no core credit)', [ $k4, $facts( 724 ) ] );

// X4 那一次是正式環境，現在是測試環境。
$reset();
$seed( 725, [], [ 'history_fields' => [ 'newebpay_test_mode' => '0' ] ] );
$k5 = H::handle( 725, $paid( $n1( 725 ), 'TNW725A' ) );
$check( true === $k5['ack'] && $kept( 725, $n1( 725 ) ) && 'pending' === O::$rows[725]['status'],
	'X4 an old code from another environment (live vs test) is recorded as today', [ $k5, $facts( 725 ) ] );

// X5 開著的單，實收金額和應付不符（核心 amount_mismatch，留備註；還開著的單核心不寄信，藍新寄）。
$reset();
$seed( 726, [ 'total' => '900.00' ] );
$k6 = H::handle( 726, $paid( $n1( 726 ), 'TNW726A' ) );
$check( true === $k6['ack'] && $kept( 726, $n1( 726 ) ) && 'pending' === O::$rows[726]['status'] && 0 === $core_mail( 726 )
	&& ( ! $credits || 1 === count( array_filter( $notes( 726 ), static fn ( string $n ): bool => str_contains( $n, 'TNW726A' ) && str_contains( $n, '差額 100' ) ) ) ),
	'X5 an open order with a different amount due is not credited: the core notes the difference, recorded as today with one newebpay mail', [ $k6, $facts( 726 ) ] );

// X6 開著的單，幣別不同（核心 currency_mismatch，留備註）。
$reset();
$seed( 729, [ 'currency' => 'USD' ] );
$x6 = H::handle( 729, $paid( $n1( 729 ), 'TNW729A' ) );
$check( true === $x6['ack'] && $kept( 729, $n1( 729 ) ) && 'pending' === O::$rows[729]['status'] && 0 === $core_mail( 729 )
	&& ( ! $credits || 1 === count( array_filter( $notes( 729 ), static fn ( string $n ): bool => str_contains( $n, 'TNW729A' ) && str_contains( $n, 'USD' ) && str_contains( $n, 'TWD' ) ) ) ),
	'X6 an open order in another currency is not credited: the core notes both currencies, recorded as today with one newebpay mail', [ $x6, $facts( 729 ) ] );

// X7 交給核心時那一次已經對不上（讀單之後、核心 CAS 之前，那一筆歷史被改成別的付款方式）：核心判 stale，照現行。
$reset();
$seed( 728 );
$at_core_read( 728, static function (): void {
	$d = json_decode( (string) O::$rows[728]['payment_detail'], true );
	$d['ys_payment_attempt_history'][0]['attempt']['gateway_id'] = 'ys_ec_newebpay_webatm';
	O::$rows[728]['payment_detail'] = json_encode( $d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
} );
$k7 = H::handle( 728, $paid( $n1( 728 ), 'TNW728A' ) );
O::$on_find = null;
$check( true === $k7['ack'] && $kept( 728, $n1( 728 ) ) && 'pending' === O::$rows[728]['status'] && 0 === $credit_notes( 728, 'TNW728A' ),
	'X7 when the archived attempt no longer matches on the row the core locks, nothing is credited (stale) and it is recorded as today', [ $k7, $facts( 728 ) ] );

// X8 讀單之後、核心讀單之前，訂單被另一筆款付清（核心 already_paid，交易號不是這筆）：照現行記成重複付款。
$reset();
$seed( 732 );
$at_core_read( 732, static function () use ( $now ): void {
	O::$rows[732]['status']           = 'processing';
	O::$rows[732]['paid_at']          = p_site( $now - 60 );
	O::$rows[732]['gateway_trade_no'] = 'TCUR732';
} );
$x8 = H::handle( 732, $paid( $n1( 732 ), 'TNW732A' ) );
O::$on_find = null;
$check( true === $x8['ack'] && 'late_settlement_recorded' === $x8['action'] && $kept( 732, $n1( 732 ) ) && ( $credits ? 'TCUR732' : $n2( 732 ) ) === O::$rows[732]['gateway_trade_no'],
	'X8 an order paid by another payment between the reads (already_paid) records this one as a duplicate payment with one mail', [ $x8, $facts( 732 ) ] );

// R6 讀單之後、核心讀單之前，訂單被同一筆款付清（核心 already_paid，訂單列記的就是這筆）：只回收到。
$reset();
$seed( 733 );
$at_core_read( 733, static function () use ( $now ): void {
	O::$rows[733]['status']           = 'processing';
	O::$rows[733]['paid_at']          = p_site( $now - 60 );
	O::$rows[733]['gateway_trade_no'] = 'TNW733A';
} );
$r6 = H::handle( 733, $paid( $n1( 733 ), 'TNW733A' ) );
O::$on_find = null;
$check( true === $r6['ack'] && ( $credits
		? 'superseded_credit_replay' === $r6['action'] && 0 === $ledger( 733, $n1( 733 ) ) && 0 === $nw_mail( 733 ) && 0 === $hook_count( 733 )
		: $kept( 733, $n1( 733 ) ) ),
	$credits ? 'R6 an order paid by this same payment between the reads (already_paid, row names this trade) is only acknowledged' : 'O6 the same race on the old core: recorded as today',
	[ $r6, $facts( 733 ) ] );

// ── N：已關單而實收金額或幣別不符：核心留備註並寄店家信，藍新記帳本與事件、不另寄 ──────────────────────────
$reset();
$seed( 727, [ 'status' => 'timeout', 'total' => '1200.00' ] );
$n1r = H::handle( 727, $paid( $n1( 727 ), 'TNW727A' ) );
$check( true === $n1r['ack'] && 'timeout' === O::$rows[727]['status'] && 1 === $ledger( 727, $n1( 727 ) ) && 1 === $late_event( 727 )
	&& ( $credits ? 1 === $core_mail( 727 ) && 0 === $nw_mail( 727 ) : 0 === $core_mail( 727 ) && 1 === $nw_mail( 727 ) ),
	'N1 a closed order with a different amount due: the core mails the merchant once, newebpay records the payment without a second mail', [ $n1r, $facts( 727 ) ] );
$n2r = H::handle( 727, $paid( $n1( 727 ), 'TNW727A' ) );
$check( true === $n2r['ack'] && 1 === $ledger( 727, $n1( 727 ) ) && 1 === $late_event( 727 ) && 1 === $core_mail( 727 ) + $nw_mail( 727 ),
	'R4 the resent mismatched payment mails no one twice', [ $n2r, $facts( 727 ) ] );
$reset();
$seed( 734, [ 'status' => 'timeout', 'currency' => 'USD' ] );
$n3r = H::handle( 734, $paid( $n1( 734 ), 'TNW734A' ) );
$check( true === $n3r['ack'] && 'timeout' === O::$rows[734]['status'] && 1 === $ledger( 734, $n1( 734 ) ) && 1 === $late_event( 734 )
	&& ( $credits ? 1 === $core_mail( 734 ) && 0 === $nw_mail( 734 ) : 0 === $core_mail( 734 ) && 1 === $nw_mail( 734 ) ),
	'N2 a closed order in another currency: the core mails the merchant once, newebpay records the payment without a second mail', [ $n3r, $facts( 734 ) ] );

// ── E：核心沒有證實入帳 ────────────────────────────────────────────────────────────────────────────
// E1 交給核心時丟例外。
$reset();
$seed( 731 );
O::$before_transition = static function ( int $id ) use ( $credits ): void {
	if ( 731 === $id && $credits ) { throw new RuntimeException( 'simulated storage failure' ); }
};
try {
	$e1 = H::handle( 731, $paid( $n1( 731 ), 'TNW731A' ) );
} catch ( Throwable $error ) {
	$e1 = [ 'ack' => null, 'action' => 'threw ' . get_class( $error ) . ': ' . $error->getMessage() ];
}
O::$before_transition = null;
$check( $credits
		? false === $e1['ack'] && 'pending' === O::$rows[731]['status'] && 0 === $ledger( 731, $n1( 731 ) ) && 0 === $nw_mail( 731 ) && 2 === $generation( 731 )
		: true === $e1['ack'] && $kept( 731, $n1( 731 ) ),
	'E1 a failure while the core credits is not acknowledged (newebpay resends) and records no late payment', [ $e1, $facts( 731 ) ] );
$e2 = H::handle( 731, $paid( $n1( 731 ), 'TNW731A' ) );
$check( true === $e2['ack'] && ( $credits
		? 'superseded_credit' === $e2['action'] && 'processing' === O::$rows[731]['status'] && 0 === $ledger( 731, $n1( 731 ) )
		: $kept( 731, $n1( 731 ) ) ),
	'E2 the resend after the failure is credited', [ $e2, $facts( 731 ) ] );

// E3 同一份回呼同時到兩次：另一個請求在這一次的 UPDATE 之前先入帳，這一次核心回 lost。
$reset();
$seed( 735 );
$fired = false;
O::$before_transition = static function ( int $id ) use ( &$fired, $paid, $n1 ): void {
	if ( $fired || 735 !== $id ) { return; }
	$fired = true;
	$GLOBALS['v1120_inner'] = H::handle( 735, $paid( $n1( 735 ), 'TNW735A' ) );
};
$e3 = H::handle( 735, $paid( $n1( 735 ), 'TNW735A' ) );
O::$before_transition = null;
$e3r = H::handle( 735, $paid( $n1( 735 ), 'TNW735A' ) );
$check( $credits
		? true === ( $GLOBALS['v1120_inner']['ack'] ?? null ) && 'superseded_credit' === ( $GLOBALS['v1120_inner']['action'] ?? null )
			&& false === $e3['ack'] && 'superseded_credit_unconfirmed' === $e3['action'] && true === $e3r['ack'] && 'superseded_credit' !== $e3r['action']
			&& 'processing' === O::$rows[735]['status'] && 1 === $transitions( 735 ) && 0 === $ledger( 735, $n1( 735 ) ) && 0 === $nw_mail( 735 ) && 1 === $hook_count( 735 )
		: true === $e3['ack'] && true === $e3r['ack'] && $kept( 735, $n1( 735 ) ),
	$credits
		? 'E3 the loser of two simultaneous deliveries (lost) is not acknowledged; its resend is only acknowledged (one credit, no ledger, no mail)'
		: 'O8 two deliveries on the old core: recorded once',
	[ $e3, $GLOBALS['v1120_inner'] ?? null, $e3r, $facts( 735 ) ] );

// E4 核心回 error（這筆交易號超過 100 字，核心不收）：不 ACK、不記帳本。
$reset();
$seed( 736 );
$long_trade = 'T' . str_repeat( '7', 100 );
$e4 = H::handle( 736, $paid( $n1( 736 ), $long_trade ) );
$check( $credits
		? false === $e4['ack'] && 'superseded_credit_unconfirmed' === $e4['action'] && 'pending' === O::$rows[736]['status'] && 0 === $ledger( 736, $n1( 736 ) ) && 0 === $nw_mail( 736 )
		: true === $e4['ack'],
	$credits ? 'E4 a core error (the trade number is not one the core accepts) is not acknowledged and records nothing' : 'O9 the same payment on the old core is acknowledged as today',
	[ $e4, $facts( 736 ) ] );

// E5 讀單之後、核心讀單之前訂單被刪掉（核心 rejected）：回收到、留警告日誌，不記帳本。
$reset();
$seed( 737 );
$at_core_read( 737, static function (): void { unset( O::$rows[737] ); } );
$e5 = H::handle( 737, $paid( $n1( 737 ), 'TNW737A' ) );
O::$on_find = null;
$check( $credits
		? true === $e5['ack'] && 'superseded_credit_rejected' === $e5['action'] && ! isset( O::$rows[737] ) && 1 === $warned( 'YS CART 拒絕入帳' ) && 0 === $nw_mail( 737 )
		: true === $e5['ack'] && $kept( 737, $n1( 737 ) ),
	$credits ? 'E5 an order deleted before the core reads it (rejected) is acknowledged with a warning and nothing recorded' : 'O10 the same order on the old core: recorded as today',
	[ $e5, \YangSheep\Ecommerce\Utils\YSLogger::$entries ] );

echo "SUMMARY pass={$pass} fail={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
