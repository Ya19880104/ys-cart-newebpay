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

$controller = v109_read( 'src/Api/YSNewebpayCallbackController.php' );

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
		&& str_contains( $controller, "return YSNewebpayPaymentAttempt::UNKNOWN !== self::attempt_of( \$found['order'], \$merchant_order_no )" )
		&& str_contains( $controller, ": [ 'status' => self::LOOKUP_MISSING, 'order_id_hint' => \$order_id ];" )
		&& str_contains( $controller, 'YSNewebpayPaymentAttempt::classify(' )
		&& ! str_contains( $controller, 'order_has_merchant_order_no' )
);

// 1.1.0 ADD3（DEV 第 11b 步）：解析不出訂單 ID 的號碼不是本外掛發的（一律是 YS{ID}T{秒}），直接乾淨查無、不查資料庫。
// 不得查 payuni_mer_trade_no 等 YS CART 查找欄（Core 3.0.2.1 的老站訂單表沒有，查了回 Unknown column、付款通知變 500），也不得退回全表 JSON 掃描。
v109_check(
	'Numbers without an order id are a clean miss without any database query; no lookup-column or JSON fallback',
	str_contains( $controller, "if ( ! preg_match( '/^YS(\\d+)T\\d+\$/D', \$merchant_order_no, \$matches ) ) {\n\t\t\treturn [ 'status' => self::LOOKUP_MISSING, 'order_id_hint' => 0 ];\n\t\t}" )
		&& ! str_contains( $controller, 'payuni_mer_trade_no = %s' )
		&& ! str_contains( $controller, 'shopline_reference_id' )
		&& ! str_contains( $controller, 'JSON_EXTRACT' )
		&& ! str_contains( $controller, 'find_by_number( $merchant_order_no )' )
		&& ! str_contains( $controller, 'payment_detail LIKE' )
		&& ! str_contains( $controller, '$wpdb->esc_like( $merchant_order_no )' )
		&& ! str_contains( $controller, 'get_results(' )
);

echo "REGRESSION v109_callback_exact_order_lookup PASS={$pass} FAIL={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
