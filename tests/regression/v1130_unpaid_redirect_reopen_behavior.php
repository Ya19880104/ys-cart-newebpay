<?php
/**
 * 1.1.3：顧客選了藍新、到付款頁沒付就離開，過 YS CART 的等候時間（15 分鐘）要能重新付款；已經收到錢的不能被放行。
 *
 * 跑外掛真碼（Plugin::init() 掛的濾鏡、付款表單、回呼控制器與處理、對帳結果、先前付款入帳）加 YS CART 真的
 * YSPaymentDispatch（重付要不要開放）、YSPaymentLateSuccess（晚到付款的紀錄、拒絕重付、店家信）與付款生命週期。
 * 環境見 tests/Support/newebpay-payment-fixture.php。
 *
 *   A  信用卡、分期、LINE Pay、Apple Pay：表單交給顧客後 15 分鐘內不能重付、頁面寫還要等幾分鐘；滿 15 分鐘開放。
 *   B  不會被錯放：ATM／超商代碼／條碼、1.1.2 以前建立的訂單（訂單的交易編號欄已有商店訂單編號）、
 *      以前記過先前付款的訂單、別家金流。
 *   C  已付款但金額不符：留 YS CART 讀得到的紀錄、不再開放重付、YS CART 寄店家信一封；同一筆重送不多記、不多寄。
 *   D  開放重付之後，先前那個編號才付款：YS CART 3.0.6 直接入帳；沒有入帳入口的版本留紀錄、不再開放重付。
 *      訂單已付款後又收到先前的付款、號碼不屬於這張訂單的付款，也留紀錄；YS CART 自己記過的不重複記。
 *   F  沒有入帳的同一筆付款，店家只收到一封信：YS CART 有晚到付款的入口（3.0.5 起）由它寄，之後訂單由另一筆付清也不再寄；
 *      沒有人接的時候才寄藍新自己的信。紀錄或「已通知」寫不進去時不寄、不回收到，重送時補上。
 *   E  付款成功後訂單的交易編號欄有藍新交易編號（通知、付款對帳兩種），後台付款資訊看得到；先前記過的同一筆後來入帳了，
 *      不再算另一筆錢。
 *
 * 用法：php -n -d sys_temp_dir=<暫存夾> -d extension_dir=<ext> -d extension=openssl -d extension=mbstring
 *       tests/regression/v1130_unpaid_redirect_reopen_behavior.php --core=<YS CART 根目錄> [--root=<外掛根目錄>]
 * 沒給 --core 時印 SKIP 並以 0 結束。
 */
declare( strict_types = 1 );

use YangSheep\Ecommerce\Admin\YSOrderAdmin as Admin;
use YangSheep\Ecommerce\Email\YSEmailManager as Mail;
use YangSheep\Ecommerce\Models\YSOrder as O;
use YangSheep\Ecommerce\Services\Payment\YSOrderPaymentReferences as References;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore as Store;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLateSuccess as Late;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService as Lifecycle;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayLatePaid;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentReconciler as Reconciler;

require __DIR__ . '/../Support/newebpay-payment-fixture.php';

\YangSheep\YSCartNewebpay\Plugin::instance()->init();
Late::register();
$credits = method_exists( Lifecycle::class, 'credit_superseded_payment' );

const NW_REDIRECT = [
	'Credit'      => 'ys_ec_newebpay_credit',
	'Installment' => 'ys_ec_newebpay_installment',
	'LinePay'     => 'ys_ec_newebpay_linepay',
	'ApplePay'    => 'ys_ec_newebpay_applepay',
];
const NW_CODE = [ 'Atm' => 'ys_ec_newebpay_atm', 'Cvs' => 'ys_ec_newebpay_cvs', 'Barcode' => 'ys_ec_newebpay_barcode' ];

/** 結帳送出藍新付款：建立付款表單、記送出、把付款頁交給顧客。回傳有沒有成功。 */
$checkout = static function ( int $id, string $short, string $gateway, array $detail = [] ) use ( $now ): bool {
	$attempt = [ 'id' => '', 'generation' => 2, 'nonce' => str_repeat( 'c', 32 ), 'provider' => 'newebpay', 'gateway_id' => $gateway, 'started_at' => p_site( $now ) ];
	$made    = Dispatch::make( $id, $attempt, $gateway );
	p_seed( $id, $detail + [ 'ys_payment_attempt' => $attempt, 'ys_payment_dispatch' => $made['record'] ],
		[ 'payment_method' => $gateway, 'gateway_id' => $gateway, 'gateway_trade_no' => '', 'currency' => 'TWD', 'paid_at' => null ] );
	$class  = 'YangSheep\\YSCartNewebpay\\Gateway\\Newebpay\\YSNewebpay' . $short . 'Gateway';
	$result = Dispatch::with_context( $made['token'], $id, $made['operation_key'], static fn (): array => ( new $class() )->process_payment( $id ) );
	return true === ( $result['success'] ?? null )
		&& Dispatch::mark_submitted( $id, $made['token'] )
		&& Dispatch::claim_payable_handoff( $id, $made['token'], $made['operation_key'] );
};
/** 付款頁交給顧客之後第 $seconds 秒，會員中心與重付入口看到的。 */
$after = static function ( int $id, int $seconds ): array {
	$detail = p_detail_of( $id );
	$column = O::$rows[ $id ]['gateway_trade_no'];
	$record = $detail['ys_payment_dispatch'];
	$at     = max( (int) ( $record['payable_handoff']['claimed_at'] ?? 0 ), (int) ( $record['submitted_at'] ?? 0 ) ) + $seconds;
	$view   = Dispatch::repay_availability( $detail, $id, $at, (string) O::$rows[ $id ]['gateway_id'], $column );
	return [
		'open'    => Dispatch::UNPAID_TERMINAL_ALLOWED === Dispatch::repay_interlock( $detail, $id, $column, $at ) && true === $view['actionable'] && ! Late::present( $detail ),
		'message' => $view['message'],
		'wait'    => $view['retry_after'] ?? null,
		'column'  => $column,
		'late'    => Late::repay_refusal( $detail ),
	];
};
$sent_no  = static fn ( int $id ): string => (string) ( p_detail_of( $id )['mer_trade_no'] ?? '' );
$paid     = static fn ( string $order_no, string $trade, int $amount = 1000, string $type = 'CREDIT' ): array => [
	'Status' => 'SUCCESS', 'Message' => '授權成功',
	'Result' => [ 'MerchantID' => NW_MID, 'Amt' => $amount, 'TradeNo' => $trade, 'MerchantOrderNo' => $order_no, 'RespondType' => 'JSON', 'PaymentType' => $type, 'PayTime' => '2026-12-23 09:15:00', 'RespondCode' => '00', 'EscrowBank' => 'HNCB' ],
];
$records  = static fn ( int $id ): array => Late::records( p_detail_of( $id ) );
/** 店家信：YS CART 寄的，和藍新自己寄的（「收到的情況」那一格開頭是「收到藍新付款通知」）。 */
$mails    = static fn ( int $id, bool $core ): int => count( array_filter( Mail::$sent, static fn ( array $mail ): bool => 'admin_payment_settlement_unresolved' === $mail[1] && $id === $mail[2] && $core !== str_starts_with( (string) ( $mail[3]['last_observation'] ?? '' ), '收到藍新付款通知' ) ) );
$day      = 86400;
$facts    = static fn ( int $id ): array => [ 'row' => array_diff_key( O::$rows[ $id ] ?? [], [ 'payment_detail' => 1 ] ), 'detail' => array_diff_key( p_detail_of( $id ), [ 'ys_payment_dispatch' => 1 ] ), 'mails' => count( Mail::$sent ), 'logs' => array_slice( \YangSheep\Ecommerce\Utils\YSLogger::$entries, -3 ) ];

// ── A：沒付就離開，15 分鐘後開放 ─────────────────────────────────────────────────────────────────────
$reset();
$id = 900;
foreach ( NW_REDIRECT as $short => $gateway ) {
	++$id;
	$made  = $checkout( $id, $short, $gateway );
	$early = $after( $id, 899 );
	$due   = $after( $id, 900 );
	$check( $made && '' !== $sent_no( $id ) && false === $early['open'] && 1 === $early['wait'] && str_contains( $early['message'], '還沒付款的話，1 分鐘後' ),
		"A {$short}: until 15 minutes have passed the customer cannot pay again and is told how long to wait", [ $made, $early ] );
	$check( true === $due['open'], "A {$short}: a customer who left the payment page unpaid can pay again after 15 minutes", $due );
}
$check( '' === (string) $after( 901, 0 )['column'] && $sent_no( 901 ) === ( p_detail_of( 901 )['newebpay_merchant_order_no'] ?? null ) && 'newebpay' === ( p_detail_of( 901 )['payment_provider'] ?? null ),
	'A5 the merchant order number stays bound in the payment detail; the order trade number column waits for the real trade number', $facts( 901 ) );

// ── B：不會被錯放 ───────────────────────────────────────────────────────────────────────────────────
$id = 910;
foreach ( NW_CODE as $short => $gateway ) {
	++$id;
	$made = $checkout( $id, $short, $gateway );
	$late = $after( $id, $day );
	$check( $made && $sent_no( $id ) === $late['column'] && false === $late['open'] && null === $late['wait'], "B {$short}: a payment by code is never reopened by time", [ $made, $late ] );
}
// 1.1.2 以前（1.0.0 起每一版）建立付款時就把商店訂單編號寫進訂單的交易編號欄。
$id = 920;
foreach ( NW_REDIRECT as $short => $gateway ) {
	++$id;
	$seed( $id, $gateway );
	$detail = p_detail_of( $id );
	$record = $detail['ys_payment_dispatch'];
	$detail['ys_payment_dispatch']['payable_handoff'] = [ 'nonce' => str_repeat( 'd', 32 ), 'operation_key' => $record['operation_key'], 'claimed_at' => $record['submitted_at'], 'kind' => 'provider' ];
	O::$rows[ $id ]['payment_detail'] = json_encode( $detail );
	$late = $after( $id, $day );
	$check( $number( $id ) === $late['column'] && false === $late['open'] && null === $late['wait'], "B {$short}: an order whose payment was created by 1.1.2 or earlier is not reopened by time", $late );
}
$ledger = [ $old_no( 931 ) => [ 'TNW931' => [ 'trade_no' => 'TNW931', 'amount' => 1000 ] ] ];
foreach ( [ 931 => [ '_ys_newebpay_late_settlements' => $ledger ], 932 => [ '_ys_newebpay_unapplied_notices' => [ 'newebpay_unapplied_paid:x' => true ] ] ] as $id => $extra ) {
	$made = $checkout( $id, 'Credit', 'ys_ec_newebpay_credit', $extra );
	$late = $after( $id, $day );
	$check( $made && $sent_no( $id ) === $late['column'] && false === $late['open'], 'B an order that already holds an unsettled newebpay payment recorded by an earlier version is not reopened by time (' . key( $extra ) . ')', [ $made, $late ] );
}
// 訂單的交易編號欄已有別的值：不蓋、也不產付款表單。
$owned = static function ( int $target ): void { if ( 933 === $target ) { O::$rows[933]['gateway_trade_no'] = 'OTHER933'; } };
Store::$before_mutate = $owned;
$made = $checkout( 933, 'Credit', 'ys_ec_newebpay_credit' );
Store::$before_mutate = null;
$check( ! $made && 'OTHER933' === O::$rows[933]['gateway_trade_no'] && ! isset( p_detail_of( 933 )['newebpay_merchant_order_no'] ), 'B an order whose trade number column belongs to something else gets no payment form', $facts( 933 ) );
$declared = static fn ( mixed $value,string $provider, string $gateway ): mixed => apply_filters( 'ys_ec_redirect_late_success_recorded', $value, $provider, $gateway );
$others   = [];
foreach ( [ 'ys_ec_newebpay_barcode', 'ys_ec_newebpay_unknown', '' ] as $gateway ) {
	$others[ 'newebpay|' . $gateway ] = $declared( false, 'newebpay', $gateway );
}
$others['ecpay']           = $declared( false, 'ecpay', 'ys_ec_ecpay_credit' );
$others['ecpay|newebpay']  = $declared( false, 'ecpay', 'ys_ec_newebpay_credit' );
$check( [] === array_filter( $others ) && true === $declared( true, 'ecpay', 'ys_ec_ecpay_credit' )
	&& [] === array_filter( [ ...array_values( NW_REDIRECT ), NW_CODE['Atm'], NW_CODE['Cvs'] ], static fn ( string $gateway ): bool => true !== $declared( false, 'newebpay', $gateway ) ),
	'B the four newebpay methods paid on the spot, ATM and convenience store codes are declared; barcodes and other providers keep what they had', $others );

// ── C：已付款但金額不符 ─────────────────────────────────────────────────────────────────────────────
$reset();
$checkout( 941, 'Credit', 'ys_ec_newebpay_credit' );
$c1  = $notify( $post( $paid( $sent_no( 941 ), 'TNW941', 900 ) ) );
$c1a = $after( 941, $day );
$check( 200 === $c1 && 'pending' === O::$rows[941]['status'] && false === $c1a['open'] && null !== $c1a['late'] && str_contains( (string) ( $c1a['late']['facts'] ?? '' ), '900 TWD' ),
	'C1 money received with another amount: the order is not reopened and the customer is told a payment was received', [ $c1, $c1a, $facts( 941 ) ] );
$c1r = $records( 941 );
$check( 1 === count( $c1r ) && 'TNW941' === $c1r[0]['trade_no'] && $sent_no( 941 ) === $c1r[0]['mer_trade_no'] && 900.0 === (float) $c1r[0]['amount'] && 'TWD' === $c1r[0]['currency'] && '' !== $c1r[0]['at'],
	'C2 YS CART can read which payment it was: trade number, merchant order number, amount and time', $c1r );
$check( 1 === $mails( 941, true ) && 0 === $mails( 941, false ), 'C3 the store gets one letter from YS CART', array_map( static fn ( array $mail ): array => [ $mail[1], $mail[2], array_keys( $mail[3] ) ], Mail::$sent ) );
$c4 = $notify( $post( $paid( $sent_no( 941 ), 'TNW941', 900 ) ) );
$check( 200 === $c4 && 1 === count( $records( 941 ) ) && 1 === $mails( 941, true ), 'C4 the same notice sent again records nothing more and sends no second letter', [ $c4, $records( 941 ), count( Mail::$sent ) ] );
// 紀錄寫不進去：不回收到，讓藍新重送，重送時補上。
$checkout( 942, 'Credit', 'ys_ec_newebpay_credit' );
$blocked = static function ( int $target ): void { if ( 942 === $target ) { Store::$fail_writes = true; } };
Store::$before_mutate = $blocked;
$c5 = $notify( $post( $paid( $sent_no( 942 ), 'TNW942', 900 ) ) );
Store::$before_mutate = null;
Store::$fail_writes   = false;
$c5r = $records( 942 );
$c5b = $notify( $post( $paid( $sent_no( 942 ), 'TNW942', 900 ) ) );
$check( 200 !== $c5 && [] === $c5r && 200 === $c5b && 1 === count( $records( 942 ) ), 'C5 when the record cannot be written the notice is not acknowledged, and the resend writes it', [ $c5, $c5r, $c5b, $records( 942 ) ] );
// 已關單而金額不符：YS CART 自己留紀錄、寄店家信，這裡不重複。
$checkout( 943, 'Credit', 'ys_ec_newebpay_credit' );
O::$rows[943]['status'] = 'timeout';
$c6 = $notify( $post( $paid( $sent_no( 943 ), 'TNW943', 900 ) ) );
$check( 200 === $c6 && 'timeout' === O::$rows[943]['status'] && [] === $records( 943 ) && 0 === $mails( 943, true ) + $mails( 943, false ), 'C6 a closed order with another amount is left to the record and the letter YS CART already makes', [ $c6, $facts( 943 ) ] );

// ── D：先前那個編號後來才付款 ────────────────────────────────────────────────────────────────────────
/** 顧客已重新付款：先前那一次（信用卡）在歷史裡，目前這一次的付款頁也交給了顧客。 */
$repaid = static function ( int $id, array $row = [], array $extra = [] ) use ( $seed, $now, $old_no ): void {
	$old = [ 'id' => '', 'generation' => 1, 'nonce' => str_repeat( 'a', 32 ), 'provider' => 'newebpay', 'gateway_id' => 'ys_ec_newebpay_credit', 'started_at' => p_site( $now - 7200 ) ];
	$seed( $id, 'ys_ec_newebpay_credit', $row + [ 'gateway_trade_no' => '' ], $extra + [ 'ys_payment_attempt_history' => [ [
		'attempt'    => $old,
		'fields'     => [ 'mer_trade_no' => $old_no( $id ), 'newebpay_merchant_order_no' => $old_no( $id ), 'newebpay_method' => 'credit', 'newebpay_test_mode' => '1', 'payment_provider' => 'newebpay' ],
		'retired_at' => p_site( $now - 600 ),
	] ] ] );
	$detail = p_detail_of( $id );
	$record = $detail['ys_payment_dispatch'];
	$detail['ys_payment_dispatch']['payable_handoff'] = [ 'nonce' => str_repeat( 'd', 32 ), 'operation_key' => $record['operation_key'], 'claimed_at' => $record['submitted_at'], 'kind' => 'provider' ];
	O::$rows[ $id ]['payment_detail'] = json_encode( $detail );
};
$reset();
$repaid( 951 );
$d0 = $after( 951, 900 );
$d1 = $notify( $post( $paid( $old_no( 951 ), 'TNW951' ) ) );
$check( true === $d0['open'], 'D0 the payment made after reopening can itself be reopened when it is also left unpaid', $d0 );
if ( $credits ) {
	$check( 200 === $d1 && 'processing' === O::$rows[951]['status'] && 'TNW951' === O::$rows[951]['gateway_trade_no'] && [] === $records( 951 ) && 0 === count( Mail::$sent ),
		'D1 the earlier number is paid later: YS CART credits the order, nothing is left to check', [ $d1, $facts( 951 ) ] );
} else {
	$d1a = $after( 951, $day );
	$check( 200 === $d1 && 'pending' === O::$rows[951]['status'] && 1 === count( $records( 951 ) ) && 'TNW951' === $records( 951 )[0]['trade_no'] && $old_no( 951 ) === $records( 951 )[0]['mer_trade_no'] && false === $d1a['open'] && null !== $d1a['late'],
		'D1 the earlier number is paid later on a YS CART that cannot credit it: the payment is recorded and the order is not reopened', [ $d1, $d1a, $facts( 951 ) ] );
	$check( 1 === $mails( 951, true ) && 0 === $mails( 951, false ), 'D1b the store gets one letter from YS CART', count( Mail::$sent ) );
	$notify( $post( $paid( $old_no( 951 ), 'TNW951' ) ) );
	$check( 1 === count( $records( 951 ) ) && 1 === count( Mail::$sent ), 'D1c the same notice again records nothing more', [ $records( 951 ), count( Mail::$sent ) ] );
}
// 先前記過帳本、但那時還沒有 YS CART 讀得到的紀錄（1.1.2 記的）：重送時補上。
$repaid( 952, [], [ '_ys_newebpay_late_settlements' => [ $old_no( 952 ) => [ 'TNW952' => [ 'trade_no' => 'TNW952', 'amount' => 1000 ] ] ],
	'_ys_newebpay_unapplied_notices' => [ 'newebpay_late_paid:' . hash( 'sha256', $old_no( 952 ) . '|TNW952' ) => true ] ] );
$d2_before = count( Mail::$sent );
$d2 = $notify( $post( $paid( $old_no( 952 ), 'TNW952' ) ) );
$check( 200 === $d2 && 'pending' === O::$rows[952]['status'] && 1 === count( $records( 952 ) ) && 0 === count( Mail::$sent ) - $d2_before, 'D2 a payment an earlier version already reported gets the readable record when it is sent again, without a second letter', [ $d2, $facts( 952 ) ] );
// 訂單已由目前的付款完成，先前的編號又付款：重複付款。
$reset();
$repaid( 953, [ 'status' => 'processing', 'gateway_trade_no' => 'TNW953B', 'paid_at' => p_site( $now - 60 ) ] );
$d3 = $notify( $post( $paid( $old_no( 953 ), 'TNW953A' ) ) );
$check( 200 === $d3 && 'TNW953B' === O::$rows[953]['gateway_trade_no'] && [ 'TNW953A' ] === array_column( $records( 953 ), 'trade_no' ) && 1 === $mails( 953, true ) && 0 === $mails( 953, false ), 'D3 a second payment on a paid order is recorded for the store to check', [ $d3, $facts( 953 ) ] );
// 號碼不是這張訂單目前或先前的付款。
$repaid( 954 );
$d4 = \YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayWebhookHandler::handle( 954, $paid( 'YS954T1600000000', 'TNW954' ) );
$check( true === $d4['ack'] && [ 'TNW954' ] === array_column( $records( 954 ), 'trade_no' ) && false === $after( 954, $day )['open'], 'D4 a payment whose number the order no longer knows is recorded and stops the reopening', [ $d4, $facts( 954 ) ] );
if ( $credits ) {
	// 關單前收過款：YS CART 自己留紀錄並寄信，這裡只記帳本。
	$repaid( 955, [ 'status' => 'cancelled', 'gateway_trade_no' => 'TNW955B', 'paid_at' => p_site( $now - 900 ) ] );
	$d5 = $notify( $post( $paid( $old_no( 955 ), 'TNW955A' ) ) );
	$check( 200 === $d5 && [] === $records( 955 ) && isset( p_detail_of( 955 )['_ys_newebpay_late_settlements'][ $old_no( 955 ) ]['TNW955A'] ), 'D5 a payment YS CART already recorded and reported is not recorded twice', [ $d5, $facts( 955 ) ] );
}

// ── E：付款成功後的交易編號 ─────────────────────────────────────────────────────────────────────────
$reset();
$checkout( 961, 'Credit', 'ys_ec_newebpay_credit' );
$e1 = $notify( $post( $paid( $sent_no( 961 ), 'TNW961' ) ) );
$check( 200 === $e1 && 'processing' === O::$rows[961]['status'] && 'TNW961' === O::$rows[961]['gateway_trade_no'] && [] === $records( 961 ), 'E1 a paid notice puts the newebpay trade number on the order', [ $e1, $facts( 961 ) ] );
$order_paid = static fn ( int $id ): mixed => do_action( 'ys_ec_order_paid', $id, p_detail_of( $id ) );
/** 付款對帳：藍新的查詢結果交給 YS CART 記成已付款，再發已付款事件（YS CART 提交後發的那一個）。 */
$reconcile = static function ( int $id, string $trade ) use ( $client, $paid, $sent_no, $order_paid ): string {
	$data = $paid( $sent_no( $id ), $trade );
	$data['Result'] += [ 'TradeStatus' => '1' ];
	$data['Result']['CheckCode'] = strtoupper( hash( 'sha256', 'HashIV=' . NW_IV . '&Amt=1000&MerchantID=' . NW_MID . '&MerchantOrderNo=' . $sent_no( $id ) . '&TradeNo=' . $trade . '&HashKey=' . NW_KEY ) );
	$GLOBALS['nw_http_response'] = [ 'response' => [ 'code' => 200 ], 'body' => json_encode( $data ) ];
	$result = ( new Reconciler( $client ) )->reconcile( O::find( $id ) );
	if ( null !== $result->get_detail() ) {
		Lifecycle::mark_paid( $id, $result->get_detail(), 'cron_payment_reconcile' );
		$order_paid( $id );
	}
	return $result->get_action();
};
$checkout( 962, 'Credit', 'ys_ec_newebpay_credit' );
$e2     = $reconcile( 962, 'TNW962' );
$e2rows = is_callable( [ References::class, 'for_order' ] ) ? References::for_order( O::find( 962 ) ) : null;
$check( 'paid' === $e2 && 'processing' === O::$rows[962]['status'] && 'TNW962' === O::$rows[962]['gateway_trade_no'], 'E2 a payment found by the reconciliation query also puts the newebpay trade number on the order', [ $e2, $facts( 962 ) ] );
$check( null === $e2rows || [ 'TNW962', $sent_no( 962 ) ] === array_column( $e2rows, 'value' ), 'E3 the store sees both numbers in the payment information', $e2rows );
// 金額不符先記了一筆，店家改好訂單金額後同一筆付款入帳：不再算另一筆錢。
$checkout( 963, 'Credit', 'ys_ec_newebpay_credit' );
$notify( $post( $paid( $sent_no( 963 ), 'TNW963', 900 ) ) );
$e4_before = count( $records( 963 ) );
$e4_mails  = count( Mail::$sent );
O::$rows[963]['total'] = '900.00';
$e4 = $notify( $post( $paid( $sent_no( 963 ), 'TNW963', 900 ) ) );
$order_paid( 963 );
$check( 1 === $e4_before && 200 === $e4 && 'processing' === O::$rows[963]['status'] && [] === $records( 963 ) && $e4_mails === count( Mail::$sent ), 'E4 when the same payment is credited later, it is no longer reported as another payment', [ $e4_before, $e4, $e4_mails, count( Mail::$sent ), $facts( 963 ) ] );
// 別筆的紀錄不受影響；不是藍新的單、還沒有交易編號的單不動。
$repaid( 964, [ 'status' => 'processing', 'gateway_trade_no' => 'TNW964B', 'paid_at' => p_site( $now - 60 ) ], [ 'trade_no' => 'TNW964B', 'gateway_trade_no' => 'TNW964B' ] );
$notify( $post( $paid( $old_no( 964 ), 'TNW964A' ) ) );
$order_paid( 964 );
$check( [ 'TNW964A' ] === array_column( $records( 964 ), 'trade_no' ) && 'TNW964B' === O::$rows[964]['gateway_trade_no'], 'E5 another payment keeps its record after the order is paid', $facts( 964 ) );
// 記過、店家信還沒由 YS CART 寄的同一筆入帳：在 YS CART 寄信之前就標成同一筆，不會寄出「另外收到一筆錢」。
$repaid( 967, [ 'status' => 'processing', 'gateway_trade_no' => 'TNW967', 'paid_at' => p_site( $now - 60 ) ], [ 'trade_no' => 'TNW967', 'gateway_trade_no' => 'TNW967',
	'_ys_newebpay_late_paid' => [ [ 'trade_no' => 'TNW967', 'mer_trade_no' => $number( 967 ), 'amount' => 1000, 'currency' => 'TWD', 'kind' => 'unknown_attempt', 'detected_at' => time(), 'entry' => 'TNW967' ] ] ] );
$e7_before = count( $records( 967 ) );
$order_paid( 967 );
$check( 1 === $e7_before && [] === $records( 967 ) && 0 === $mails( 967, true ), 'E7 the same payment is settled before YS CART looks for payments to report', [ $e7_before, $facts( 967 ) ] );
p_seed( 965, [ 'trade_no' => 'EC965', 'mer_trade_no' => 'M965', 'payment_method' => 'ys_ec_ecpay_credit' ], [ 'status' => 'processing', 'payment_method' => 'ys_ec_ecpay_credit', 'gateway_id' => 'ys_ec_ecpay_credit', 'gateway_trade_no' => '', 'paid_at' => p_site( $now ) ] );
$checkout( 966, 'Credit', 'ys_ec_newebpay_credit' );
$e6_raw = [ O::$rows[965], O::$rows[966] ];
$order_paid( 965 );
$order_paid( 966 );
$check( $e6_raw === [ O::$rows[965], O::$rows[966] ], 'E6 orders of another gateway and orders without a newebpay trade number are left alone', [ O::$rows[965], O::$rows[966] ] );

// ── F：同一筆付款只寄一封 ───────────────────────────────────────────────────────────────────────────
/** 提到這個藍新交易編號的店家信，不分誰寄、用哪個範本。 */
$letters = static fn ( int $id, string $trade ): int => count( array_filter( Mail::$sent, static fn ( array $mail ): bool => $id === $mail[2] && str_contains( (string) json_encode( $mail[3], JSON_UNESCAPED_UNICODE ), $trade ) ) );
$settle  = static function ( int $id ) use ( $notify, $post, $paid, $sent_no, $order_paid ): int {
	$code = $notify( $post( $paid( $sent_no( $id ), 'TNW' . $id . 'B' ) ) );
	$order_paid( $id );
	return $code;
};
$reset();
foreach ( [ 971 => 900, 972 => $credits ? 900 : 1000 ] as $id => $amount ) {
	$repaid( $id );
	$f = [ $notify( $post( $paid( $old_no( $id ), 'TNW' . $id . 'A', $amount ) ) ), $letters( $id, 'TNW' . $id . 'A' ), $settle( $id ), $notify( $post( $paid( $old_no( $id ), 'TNW' . $id . 'A', $amount ) ) ), $letters( $id, 'TNW' . $id . 'A' ) ];
	$check( [ 200, 1, 200, 200, 1 ] === $f && 'processing' === O::$rows[ $id ]['status'] && 0 === $mails( $id, false ), "F1 {$amount}: an earlier payment that was not credited is reported once, also after the order is paid by the current payment", [ $f, $facts( $id ) ] );
}
$repaid( 973 );
\YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayWebhookHandler::handle( 973, $paid( 'YS973T1600000000', 'TNW973A' ) );
$f2 = $letters( 973, 'TNW973A' );
$settle( 973 );
$check( 1 === $f2 && 1 === $letters( 973, 'TNW973A' ), 'F2 a payment whose number the order no longer knows is reported once, also after the order is paid', [ $f2, $facts( 973 ) ] );
$repaid( 974, [ 'status' => 'processing', 'gateway_trade_no' => 'TNW974B', 'paid_at' => p_site( $now - 60 ) ] );
$notify( $post( $paid( $old_no( 974 ), 'TNW974A' ) ) );
$order_paid( 974 );
$check( 1 === $letters( 974, 'TNW974A' ), 'F3 a second payment is reported once even when the paid event of the order arrives after it', $facts( 974 ) );
if ( $credits ) {
	$repaid( 978 );
	$f6_no = $sent_no( 978 );
	$notify( $post( $paid( $old_no( 978 ), 'TNW978A' ) ) );
	$order_paid( 978 );
	$f6 = [ O::$rows[978]['status'], count( Mail::$sent ), $notify( $post( $paid( $f6_no, 'TNW978B' ) ) ), $notify( $post( $paid( $f6_no, 'TNW978B' ) ) ) ];
	$order_paid( 978 );
	$check( 'processing' === $f6[0] && [ 200, 200 ] === array_slice( $f6, 2 ) && 1 === $letters( 978, 'TNW978B' ) && $f6[1] + 1 === count( Mail::$sent ), 'F6 the earlier payment was credited and the current one is paid too: the store gets one letter, about the second payment', [ $f6, $facts( 978 ) ] );
}
// YS CART 沒有人接的時候（3.0.4 以前）：寄藍新自己的信，不會一封都沒有。
$recorded_hooks = $GLOBALS['nw_hooks'][ Late::RECORDED_ACTION ];
unset( $GLOBALS['nw_hooks'][ Late::RECORDED_ACTION ] );
$repaid( 975 );
$notify( $post( $paid( $old_no( 975 ), 'TNW975A', 900 ) ) );
$notify( $post( $paid( $old_no( 975 ), 'TNW975A', 900 ) ) );
$check( 1 === $mails( 975, false ) && 0 === $mails( 975, true ), 'F4 when YS CART has nobody to send the letter, newebpay sends its own, once', $facts( 975 ) );
$GLOBALS['nw_hooks'][ Late::RECORDED_ACTION ] = $recorded_hooks;
// 紀錄、「已通知」各有一次寫不進去：不回收到、不寄；重送時補上，剛好一封。
foreach ( [ 976 => '_ys_newebpay_late_settlements', 977 => YSNewebpayLatePaid::RECORD_KEY ] as $id => $after ) {
	$repaid( $id );
	$hits = 0;
	Store::$before_mutate = static function ( int $target ) use ( $id, $after, &$hits ): void { if ( $id === $target && ! empty( p_detail_of( $id )[ $after ] ) ) { Store::$fail_writes = 1 === ++$hits; } };
	$f5 = [ $notify( $post( $paid( $old_no( $id ), 'TNW' . $id . 'A', 900 ) ) ), $letters( $id, 'TNW' . $id . 'A' ) ];
	Store::$before_mutate = null;
	Store::$fail_writes   = false;
	$f5[] = $notify( $post( $paid( $old_no( $id ), 'TNW' . $id . 'A', 900 ) ) );
	$f5[] = $letters( $id, 'TNW' . $id . 'A' );
	$f5[] = $notify( $post( $paid( $old_no( $id ), 'TNW' . $id . 'A', 900 ) ) );
	$f5[] = $letters( $id, 'TNW' . $id . 'A' );
	$check( 200 !== $f5[0] && [ 0, 200, 1, 200, 1 ] === array_slice( $f5, 1 ) && 1 === count( $records( $id ) ), "F5 nothing is sent while the order cannot be written after {$after}; the resend sends the one letter", [ $f5, $facts( $id ) ] );
}

echo "SUMMARY pass={$pass} fail={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
