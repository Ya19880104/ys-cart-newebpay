<?php

declare(strict_types=1);

$root = dirname( __DIR__, 2 );
$pass = 0;
$fail = 0;

function v109_read( string $relative ): string {
	global $root;
	$path = $root . '/' . ltrim( $relative, '/\\' );
	if ( ! is_file( $path ) ) {
		fwrite( STDERR, "Missing required file: {$relative}\n" );
		exit( 1 );
	}

	return (string) file_get_contents( $path );
}

function v109_check( string $label, bool $ok ): void {
	global $pass, $fail;
	if ( $ok ) {
		echo "[PASS] {$label}\n";
		++$pass;
		return;
	}

	echo "[FAIL] {$label}\n";
	++$fail;
}

$controller = str_replace( "\r\n", "\n", v109_read( 'src/Api/YSNewebpayCallbackController.php' ) );

echo "## NewebPay callback exact order lookup contract\n";

// 付款通知改用型別化查單 lookup_order_by_merchant_order_no()（分清找到、乾淨查無、讀錯），導回仍用 find_order_by_merchant_order_no()（只回找到的單）。
v109_check(
	'MerchantOrderNo decoded from signed payload still drives notify and return lookup',
	substr_count( $controller, "extract_result_value( \$decoded, 'MerchantOrderNo' )" ) >= 2
		&& str_contains( $controller, '$lookup            = self::lookup_order_by_merchant_order_no( $merchant_order_no );' )
		&& str_contains( $controller, '$order             = self::find_order_by_merchant_order_no( $merchant_order_no );' )
);

// 1.0.14 起：號碼帶訂單 ID 時只讀那一張，交給付款嘗試歸屬判斷，不得退到別張單。不是那張單的嘗試（UNKNOWN）算乾淨查無並帶訂單 ID。
v109_check(
	'Pattern-derived order id is read alone and must belong to a current or previous NewebPay attempt of that order',
	str_contains( $controller, "preg_match( '/^YS(\\d+)T\\d+\$/D', \$merchant_order_no, \$matches )" )
		&& str_contains( $controller, '$found    = self::find_order_checked( $order_id );' )
		&& str_contains( $controller, 'return $order_id === (int) ( $order->id ?? 0 ) && YSNewebpayPaymentAttempt::UNKNOWN !== self::attempt_of( $order, $merchant_order_no )' )
		&& str_contains( $controller, ": [ 'status' => self::LOOKUP_MISSING, 'order_id_hint' => \$order_id ];" )
		&& str_contains( $controller, 'YSNewebpayPaymentAttempt::classify(' )
		&& ! str_contains( $controller, 'order_has_merchant_order_no' )
);

// 舊核心只能識別帶訂單 ID 的號碼。新核心可讀取已保存的精確編號，兩邊都不得查別家金流專用欄位。
v109_check(
	'Old core keeps the ID branch, and new core gates the exact reference lookup',
	str_contains( $controller, "if ( 1 !== preg_match( '/^YS(\\d+)T\\d+\$/D', \$merchant_order_no, \$matches ) ) {\n\t\t\treturn [ 'status' => self::LOOKUP_MISSING, 'order_id_hint' => 0 ];\n\t\t}" )
		&& str_contains( $controller, "\$indexed_core = is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] );" )
		&& str_contains( $controller, "YSPaymentMerchantTradeNo::find_issued_order( 'newebpay', \$merchant_order_no )" )
		&& ! str_contains( $controller, 'payuni_mer_trade_no = %s' )
		&& ! str_contains( $controller, 'shopline_reference_id' )
		&& ! str_contains( $controller, 'find_by_number( $merchant_order_no )' )
		&& ! str_contains( $controller, 'payment_detail LIKE' )
		&& ! str_contains( $controller, '$wpdb->esc_like( $merchant_order_no )' )
		&& ! str_contains( $controller, 'get_results(' )
		&& ! str_contains( $controller, 'get_col(' )
		&& ! str_contains( $controller, 'JSON_EXTRACT(' )
		&& ! str_contains( $controller, 'JSON_CONTAINS(' )
);

echo "REGRESSION v109_callback_exact_order_lookup PASS={$pass} FAIL={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
