<?php
/**
 * 1.1.5：ATM、超商代碼取號之後的宣告，以及繳費期限、刷卡交易秒數。
 *
 * 跑外掛真碼（Plugin::init() 掛的濾鏡、付款表單、回呼控制器與處理）加 YS CART 真的付款生命週期。
 * 環境見 tests/Support/newebpay-payment-fixture.php。
 *
 *   H  告訴 YS CART 兩件事（YS CART 3.0.7 起才會問；之前的版本沒有人問，不影響）：
 *      哪些付款方式給繳費號碼，過期就能關單；哪一筆只取了號碼、還沒有繳。條碼兩個都不說：繳費後 2～3 天才通知。
 *   S  取號通知寫進付款明細的交易狀態是「未付款」，真的付款之後才是成功。
 *   O  換了付款方式之後，舊的繳費號碼又被繳：入帳，或留 YS CART 讀得到的紀錄，不會什麼都沒有。
 *   L  送給藍新的繳費期限（ExpireDate）與交易有效秒數（TradeLimit）。
 *
 * 用法：php -n -d sys_temp_dir=<暫存夾> -d extension_dir=<ext> -d extension=openssl -d extension=mbstring
 *       tests/regression/v1150_payment_codes_and_limits_behavior.php --core=<YS CART 根目錄> [--root=<外掛根目錄>]
 * 沒給 --core 時印 SKIP 並以 0 結束。
 */
declare( strict_types = 1 );

use YangSheep\Ecommerce\Models\YSOrder as O;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLateSuccess as Late;
use YangSheep\Ecommerce\YSEcommerce;

require __DIR__ . '/../Support/newebpay-payment-fixture.php';

\YangSheep\YSCartNewebpay\Plugin::instance()->init();
Late::register();

$facts  = static fn ( int $id ): array => [ 'row' => array_diff_key( O::$rows[ $id ] ?? [], [ 'payment_detail' => 1 ] ), 'detail' => array_diff_key( p_detail_of( $id ), [ 'ys_payment_dispatch' => 1 ] ) ];
$result = static fn ( string $order_no, string $type, string $trade, array $fields ): array => [
	'Status' => 'SUCCESS', 'Message' => '成功',
	'Result' => $fields + [ 'MerchantID' => NW_MID, 'Amt' => 1000, 'TradeNo' => $trade, 'MerchantOrderNo' => $order_no, 'RespondType' => 'JSON', 'PaymentType' => $type ],
];
const NW_ISSUED = [
	'ys_ec_newebpay_atm'     => [ 'VACC', [ 'BankCode' => '012', 'CodeNo' => '9103522175887271', 'ExpireDate' => '2026-12-25', 'ExpireTime' => '235959' ] ],
	'ys_ec_newebpay_cvs'     => [ 'CVS', [ 'CodeNo' => 'LLL22251222001', 'ExpireDate' => '2026-12-25', 'ExpireTime' => '235959' ] ],
	'ys_ec_newebpay_barcode' => [ 'BARCODE', [ 'Barcode_1' => '151225C71', 'Barcode_2' => '1412200000000001', 'Barcode_3' => '122515000001000', 'ExpireDate' => '2026-12-25', 'ExpireTime' => '235959' ] ],
];

// ── H：宣告 ─────────────────────────────────────────────────────────────────────────────────────────
$codes = static fn ( mixed $ids ): mixed => apply_filters( 'ys_ec_offline_code_payment_methods', $ids );
$check( [ 'ys_ec_payuni_atm', 'ys_ec_newebpay_atm', 'ys_ec_newebpay_cvs' ] === $codes( [ 'ys_ec_payuni_atm' ] ), 'H1 ATM and convenience store codes are listed as methods with a payment deadline; the barcode is not', $codes( [ 'ys_ec_payuni_atm' ] ) );
$check( [ 'ys_ec_newebpay_cvs', 'ys_ec_newebpay_atm' ] === $codes( [ 'ys_ec_newebpay_cvs', 'ys_ec_newebpay_atm' ] ), 'H1 nothing is listed twice when YS CART already has them', $codes( [ 'ys_ec_newebpay_cvs', 'ys_ec_newebpay_atm' ] ) );
$check( null === $codes( null ) && 'x' === $codes( 'x' ), 'H1 a value that is not a list is handed back as it came', [ $codes( null ), $codes( 'x' ) ] );

$unpaid = static fn ( array $detail, string $provider, string $gateway, mixed $value = false ): mixed => apply_filters( 'ys_ec_payment_code_unpaid', $value, $detail, $provider, $gateway );
$id     = 1100;
foreach ( NW_ISSUED as $gateway => [ $type, $fields ] ) {
	$reset();
	$seed( ++$id, $gateway );
	$before = $unpaid( p_detail_of( $id ), 'newebpay', $gateway );
	$code   = $notify( $post( $result( $number( $id ), $type, '26122218000' . $id, $fields ) ) );
	$issued = p_detail_of( $id );
	$said   = $unpaid( $issued, 'newebpay', $gateway );
	$check( false === $before && 200 === $code && 'offline_payment' === O::$rows[ $id ]['status'] && '' !== (string) ( $issued['pay_no'] ?? '' ) && ( 'ys_ec_newebpay_barcode' !== $gateway ) === $said,
		"H2 {$gateway}: a payment that only has a code is " . ( 'ys_ec_newebpay_barcode' === $gateway ? 'not declared (the notice comes days after paying)' : 'declared as not paid yet, but not before the code exists' ), [ $before, $code, $said, $facts( $id ) ] );
	$check( '0' === ( $issued['trade_status'] ?? null ), "S1 {$gateway}: the issued code is stored as not paid (0), not as a successful trade", $issued['trade_status'] ?? null );

	$code = $notify( $post( $result( $number( $id ), $type, '26122218000' . $id, [ 'PayTime' => '2026-12-23 09:15:00' ] ) ) );
	$paid = p_detail_of( $id );
	$check( 200 === $code && 'processing' === O::$rows[ $id ]['status'] && 'SUCCESS' === ( $paid['trade_status'] ?? null ) && '' !== (string) ( $paid['pay_no'] ?? '' ) && false === $unpaid( $paid, 'newebpay', $gateway ),
		"S2 {$gateway}: after the customer pays, the trade status is successful and the payment is no longer declared as unpaid", [ $code, $facts( $id ) ] );
}
$held = [ 'pay_no' => '9103522175887271', 'trade_status' => '0' ];
$same = [
	'another provider'                 => $unpaid( $held, 'ecpay', 'ys_ec_newebpay_atm' ),
	'another gateway'                  => $unpaid( $held, 'newebpay', 'ys_ec_newebpay_credit' ),
	'no code'                          => $unpaid( [ 'pay_no' => '' ] + $held, 'newebpay', 'ys_ec_newebpay_atm' ),
	'code issued before the upgrade'   => $unpaid( [ 'trade_status' => 'SUCCESS' ] + $held, 'newebpay', 'ys_ec_newebpay_atm' ),
	'paid, or an unknown state'        => $unpaid( [ 'trade_status' => '1' ] + $held, 'newebpay', 'ys_ec_newebpay_atm' ),
	'credited by the plugin'           => $unpaid( $held + [ '_ys_newebpay_completed_trade_no' => '1' ], 'newebpay', 'ys_ec_newebpay_atm' ),
];
$check( [] === array_filter( $same, static fn ( mixed $value ): bool => false !== $value ), 'H3 everything else keeps the value it came with', $same );
$check( true === $unpaid( $held, 'newebpay', 'ys_ec_newebpay_atm' ) && true === $unpaid( [ 'pay_no' => 'LLL1' ], 'newebpay', 'ys_ec_newebpay_cvs' ) && true === $unpaid( [], 'other', 'x', true ), 'H3 a stored code without a payment result is unpaid, and a true value from others is kept' );

// ── O：舊的繳費號碼又被繳 ───────────────────────────────────────────────────────────────────────────────
$id = 1110;
foreach ( [ 'ys_ec_newebpay_atm', 'ys_ec_newebpay_cvs' ] as $gateway ) {
	foreach ( [ 'pending', 'processing' ] as $status ) {
		$reset();
		$seed( ++$id, 'ys_ec_newebpay_credit', [ 'status' => $status, 'gateway_trade_no' => 'pending' === $status ? '' : 'TNOW' . $id, 'paid_at' => 'pending' === $status ? null : p_site( $now - 60 ) ], [ 'ys_payment_attempt_history' => [ [
			'attempt'    => [ 'id' => '', 'generation' => 1, 'nonce' => str_repeat( 'a', 32 ), 'provider' => 'newebpay', 'gateway_id' => $gateway, 'started_at' => p_site( $now - 7200 ) ],
			'fields'     => [ 'mer_trade_no' => $old_no( $id ), 'newebpay_merchant_order_no' => $old_no( $id ), 'newebpay_method' => substr( $gateway, 15 ), 'newebpay_test_mode' => '1', 'payment_provider' => 'newebpay', 'pay_no' => '9103522175887271' ],
			'retired_at' => p_site( $now - 600 ),
		] ] ] );
		$code    = $notify( $post( $result( $old_no( $id ), NW_ISSUED[ $gateway ][0], 'TOLD' . $id, [ 'PayTime' => '2026-12-23 09:15:00' ] ) ) );
		$credited = 'pending' === $status && 'processing' === O::$rows[ $id ]['status'] && 'TOLD' . $id === O::$rows[ $id ]['gateway_trade_no'];
		$recorded = in_array( 'TOLD' . $id, array_column( Late::records( p_detail_of( $id ) ), 'trade_no' ), true );
		$check( 200 === $code && $credited !== $recorded, "O {$gateway}: the old code is paid after the customer changed the payment method (order {$status}): credited, or left as a record YS CART can read", [ $code, $credited, $recorded, $facts( $id ) ] );
	}
}

// ── L：送給藍新的期限 ─────────────────────────────────────────────────────────────────────────────────
$settings = static function ( array $values ): void {
	foreach ( $values as $key => $value ) {
		YSEcommerce::$settings[ 'ys_ec_newebpay_' . $key ] = $value;
	}
};
$id      = 1120;
$form_of = static function ( string $short, string $gateway ) use ( &$id, $now, $client ): array {
	++$id;
	$attempt = [ 'id' => '', 'generation' => 1, 'nonce' => str_repeat( 'c', 32 ), 'provider' => 'newebpay', 'gateway_id' => $gateway, 'started_at' => p_site( $now ) ];
	$made    = Dispatch::make( $id, $attempt, $gateway );
	p_seed( $id, [ 'ys_payment_attempt' => $attempt, 'ys_payment_dispatch' => $made['record'] ], [ 'payment_method' => $gateway, 'gateway_id' => $gateway, 'gateway_trade_no' => '' ] );
	$class = 'YangSheep\\YSCartNewebpay\\Gateway\\Newebpay\\YSNewebpay' . $short . 'Gateway';
	$form  = Dispatch::with_context( $made['token'], $id, $made['operation_key'], static fn (): array => ( new $class() )->process_payment( $id ) );
	parse_str( (string) $client->decrypt_trade_info( (string) ( $form['form_data']['fields']['TradeInfo'] ?? '' ) ), $sent );
	return $sent;
};
const NW_LIMIT_CODES = [ 'Atm' => [ 'ys_ec_newebpay_atm', 'atm_expire_days' ], 'Cvs' => [ 'ys_ec_newebpay_cvs', 'cvs_expire_days' ], 'Barcode' => [ 'ys_ec_newebpay_barcode', 'barcode_expire_days' ] ];
$day = static fn ( int $days ): string => wp_date( 'Ymd', time() + $days * DAY_IN_SECONDS );
foreach ( NW_LIMIT_CODES as $short => [ $gateway, $key ] ) {
	$reset();
	$sent = [];
	foreach ( [ 'not set' => null, '1' => '1', '30' => '30', '179' => '179', '180' => '180', 'stored 400' => '400', 'stored 0' => '0' ] as $case => $value ) {
		null === $value || $settings( [ $key => $value ] );
		$form          = $form_of( $short, $gateway );
		$sent[ $case ] = $form['ExpireDate'] ?? null;
		$sent['limit'] = ( $sent['limit'] ?? false ) || isset( $form['TradeLimit'] );
	}
	// 藍新把取號那天算第 1 天，最多 180 天（手冊第 30 頁）：最晚送到 179 天後的那一天。
	$check( [ 'not set' => $day( 3 ), 'limit' => false, '1' => $day( 1 ), '30' => $day( 30 ), '179' => $day( 179 ), '180' => $day( 179 ), 'stored 400' => $day( 179 ), 'stored 0' => $day( 1 ) ] == $sent,
		"L1 {$short}: the deadline follows the setting, stays 3 days when never set, and never exceeds what newebpay accepts", $sent );
}
foreach ( [ 'Credit' => 'ys_ec_newebpay_credit', 'Installment' => 'ys_ec_newebpay_installment', 'ApplePay' => 'ys_ec_newebpay_applepay', 'LinePay' => 'ys_ec_newebpay_linepay' ] as $short => $gateway ) {
	$reset();
	$sent = [];
	foreach ( [ 'not set' => null, 'blank' => '', '60' => '60', '900' => '900', 'stored 59' => '59', 'stored text' => 'abc' ] as $case => $value ) {
		null === $value || $settings( [ 'credit_trade_seconds' => $value ] );
		$sent[ $case ] = $form_of( $short, $gateway )['TradeLimit'] ?? null;
	}
	$card = 'LinePay' !== $short;
	$check( [ 'not set' => null, 'blank' => null, '60' => $card ? '60' : null, '900' => $card ? '900' : null, 'stored 59' => null, 'stored text' => null ] === $sent,
		"L2 {$short}: the time limit is " . ( $card ? 'sent only when it is set to 60-900 seconds' : 'never sent for a method that is not a card' ), $sent );
}

echo "SUMMARY pass={$pass} fail={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
