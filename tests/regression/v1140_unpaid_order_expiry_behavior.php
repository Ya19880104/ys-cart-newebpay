<?php
/**
 * 1.1.4：顧客到藍新沒有付成（付款失敗、取消），付款期限到了訂單要關得掉，不能一直停在待付款。
 *
 * 關單由 YS CART 做：對帳器說沒有付成，YS CART 核對金額、藍新交易編號都和訂單相同才收下；不收的訂單不會關。
 * 這裡跑外掛真碼（查詢、檢查碼、對帳器）加 YS CART 真的核對（YSCheckoutCompensationService::build_terminal_failure_claim()）。
 * 環境見 tests/Support/newebpay-payment-fixture.php。
 *
 * 用法：php -n -d sys_temp_dir=<暫存夾> -d extension_dir=<ext> -d extension=openssl -d extension=mbstring
 *       tests/regression/v1140_unpaid_order_expiry_behavior.php --core=<YS CART 根目錄> [--root=<外掛根目錄>]
 * 沒給 --core 時印 SKIP 並以 0 結束。
 */
declare( strict_types = 1 );

use YangSheep\Ecommerce\Models\YSOrder as O;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentReconciler as Reconciler;

require __DIR__ . '/../Support/newebpay-payment-fixture.php';

// YS CART 夾具的核對服務是替身；換個類別名稱載入真的那一份。
$compensation = str_replace( 'class YSCheckoutCompensationService', 'class NwCompensation', (string) file_get_contents( $core . '/src/Services/Checkout/YSCheckoutCompensationService.php' ), $renamed );
if ( 1 !== $renamed ) {
	throw new RuntimeException( 'YSCheckoutCompensationService drift: ' . $renamed );
}
eval( '?>' . $compensation );

/** 向藍新查這張單，把結果交給 YS CART 核對；回傳對帳器的答案、觀察值與 YS CART 收下的目標狀態（不收是 null）。 */
$ask = static function ( int $id, string $trade_status, int $amount = 1000 ) use ( $number, $client ): array {
	$trade = '26122218000000' . $id;
	$GLOBALS['nw_http_response'] = [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'Status' => 'SUCCESS', 'Message' => '查詢成功', 'Result' => [
		'MerchantID' => NW_MID, 'Amt' => $amount, 'TradeNo' => $trade, 'MerchantOrderNo' => $number( $id ), 'TradeStatus' => $trade_status, 'PaymentType' => 'CREDIT',
		'CreateTime' => '2026-12-23 09:15:00', 'PayTime' => '0000-00-00 00:00:00', 'RespondCode' => '05', 'Auth' => '',
		'CheckCode' => strtoupper( hash( 'sha256', 'HashIV=' . NW_IV . '&Amt=' . $amount . '&MerchantID=' . NW_MID . '&MerchantOrderNo=' . $number( $id ) . '&TradeNo=' . $trade . '&HashKey=' . NW_KEY ) ),
	] ] ) ];
	$order  = O::find( $id );
	$result = ( new Reconciler( $client ) )->reconcile( $order );
	$claim  = ( new ReflectionMethod( 'YangSheep\\Ecommerce\\Services\\Checkout\\NwCompensation', 'build_terminal_failure_claim' ) )->invoke( null, $order, $result );
	return [ $result->get_action(), $result->get_observation(), $claim['target_status'] ?? null ];
};
$unpaid = [ 'hold', [ 'return_state' => 'unpaid', 'kind' => 'unpaid' ], null ];

// ── A：信用卡、分期、LINE Pay、Apple Pay，訂單的交易編號欄是空的（1.1.3 起）─────────────────────────────────────
$id = 980;
foreach ( [ 'ys_ec_newebpay_credit', 'ys_ec_newebpay_installment', 'ys_ec_newebpay_linepay', 'ys_ec_newebpay_applepay' ] as $gateway ) {
	foreach ( [ '2' => 'failed', '3' => 'cancelled' ] as $trade_status => $what ) {
		$seed( ++$id, $gateway, [ 'gateway_trade_no' => '' ] );
		$got = $ask( $id, (string) $trade_status );
		$check( 'failed' === $got[0] && 'cancelled' === $got[2], "A {$gateway}: YS CART accepts the answer that the payment {$what}, so the order can be closed when the time is up", $got );
	}
}

// ── B：核對不過的，改回「沒有付款」，由 YS CART 照等候次數關單 ───────────────────────────────────────────────
$seed( 991, 'ys_ec_newebpay_credit', [ 'gateway_trade_no' => '', 'total' => '1000.40' ] );
$got = $ask( 991, '2' );
$check( $unpaid === $got, 'B1 an order total with decimals differs from the amount newebpay reports: the order waits as unpaid instead of getting stuck', $got );
foreach ( [ 992 => 'ys_ec_newebpay_atm', 993 => 'ys_ec_newebpay_credit' ] as $id => $gateway ) {
	$seed( $id, $gateway );
	$got = $ask( $id, '3' );
	$check( $unpaid === $got, "B2 {$gateway}: an order whose trade number column still holds the merchant order number waits as unpaid instead of getting stuck", $got );
}

// 1.1.5：YS CART 核對時，付款明細裡的兩個交易編號也算。留著別的編號（先前那一次的、舊版寫的）一樣改回「沒有付款」。
foreach ( [ 994 => 'trade_no', 995 => 'gateway_trade_no' ] as $id => $key ) {
	$seed( $id, 'ys_ec_newebpay_credit', [ 'gateway_trade_no' => '' ], [ $key => '26122218000000001' ] );
	$got = $ask( $id, '2' );
	$check( $unpaid === $got, "B3 the payment detail ({$key}) still holds another newebpay trade number: the order waits as unpaid instead of getting stuck", $got );
}
$seed( 996, 'ys_ec_newebpay_credit', [ 'gateway_trade_no' => '26122218000000996' ], [ 'trade_no' => '26122218000000996', 'gateway_trade_no' => '26122218000000996' ] );
$got = $ask( 996, '3' );
$check( 'failed' === $got[0] && 'cancelled' === $got[2], 'B4 every trade number on the order is the one newebpay reports: YS CART accepts the answer', $got );

echo "SUMMARY pass={$pass} fail={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
