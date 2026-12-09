<?php
/**
 * X-1：藍新物流通知不設時間鎖、依處理結果回 200／500、已取消（含舊式本機取消旗標）不推進也不覆寫物流單。
 *
 * 移植自 fix/ship-cancel-terminal-guard-1122（3e6cb47）的 tests/regression/v1016_shipping_notify_nolock_contract.php，
 * 改成本分支的物流單身分（D4：商店號 merchant_trade_no 或舊外掛號 YSL{訂單ID}T{秒} 的 provider_trade_no；不退回用訂單 ID、
 * 付款欄或追蹤碼找單）。依據：本專案的通知規則（通知不設時間鎖、用訂單狀態 CAS 去重）。
 * 藍新物流通知的回應與重送規則沒有一手規格；
 * 「可重送的失敗回 500、成功與永久結果回 200」是本專案自訂的。
 *
 * 格（沿用 3e6cb47 的編號；拿掉或改寫的在格旁註明）：
 * A：第一次處理失敗後重送要能成功推進（hook 只發一次）。B：成功後再重送冪等，不呼叫 check_replay。C：簽章錯拒絕。
 * D：兩份同時到只推進一次。E：晚到的舊通知不倒退。F：永久結果 200、可重送結果 500。G：通知識別與 D4 不退回。
 * H：管線拒絕的通知。I：亂序取捨。J：核心 3.0.2 hook 至少一次。K：讀訂單時資料庫暫時出錯回 500。
 * M：取消守門（3e6cb47 的 87246b3／3e6cb47）。L：YS CART 3.0.2 之前（缺物流權威介面）不處理、回 200。
 * X1：本次補的紅格（重放鍵不存在、失敗回 500、舊式本機取消不覆寫）；X1-12 是後來補的（核心裡已有這份通知的已提交鍵，仍要處理）。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1014_x1_shipping_notify_terminal_contract.php [--root=<外掛根>] [--core=<核心匯出>] [--mode=stub|core|legacy]
 * 沒給 --mode 時是主程序：有 --core 跑 core，否則跑 stub；另以子程序跑其餘模式（core 時跑 stub 與 legacy，stub 時跑 legacy），全部綠才 exit 0。
 */

declare( strict_types = 1 );

require dirname( __DIR__ ) . '/Support/shipping-notify-fixture.php';

$controller = 'YangSheep\\YSCartNewebpay\\Api\\YSNewebpayShippingNotifyController';
$mode       = $GLOBALS['ship_mode'];
$legacy     = 'legacy' === $mode;
$pass = 0; $fail = 0; $cells = []; $notes = [];
$check = static function ( string $cell, string $label, bool $ok ) use ( &$pass, &$fail, &$cells, $mode ): void {
	$cells[ $cell ] = ( $cells[ $cell ] ?? true ) && $ok;
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $cell . ' (' . $mode . ') ' . $label . PHP_EOL;
};

$boot = static function ( string $ret_id = '4', string $event_time = '2026-11-21 10:00:00', string $signature = 'HASH-1' ): WP_REST_Request {
	global $wpdb;
	$wpdb = new ShipWpdb();
	ShipFixture::$valid = true; ShipFixture::$order_missing = false; ShipFixture::$other_labels = [];
	ShipFixture::$label_lookup_errors = 0; ShipFixture::$legacy_lookup_errors = 0; ShipFixture::$label_write_failures = 0;
	ShipFixture::$order_write_failures = 0; ShipFixture::$order_write_throws = 0; ShipFixture::$on_label_write = null; ShipFixture::$on_order_write = null;
	ShipFixture::$pipeline_results = []; ShipFixture::$label_writes = 0; ShipFixture::$order_writes = 0; ShipFixture::$label_reads = 0;
	ShipFixture::$order_finds = 0; ShipFixture::$verify_calls = 0; ShipFixture::$replay_calls = 0; ShipFixture::$pipeline_calls = 0;
	ShipFixture::$replay_seen = []; ShipFixture::$hooks = []; ShipFixture::$logs = []; ShipFixture::new_request();
	ShipFixture::$after_label_write = null; ShipFixture::$after_order_write = null; ShipFixture::$on_hook = null; ShipFixture::$on_serialized = null;
	ShipFixture::$order_find_errors = 0; ShipFixture::$hook_marks = 0;
	ShipFixture::$pipeline_extra = []; ShipFixture::$callback_authority = 'current'; ShipFixture::$active_label_id = 0; ShipFixture::$authority_calls = 0;
	ShipFixture::$serialization_available = true; ShipFixture::$serialization_depth = 0; ShipFixture::$serialization_calls = 0;
	ShipFixture::$blocked_events = []; ShipFixture::$blocked_write_available = true;
	ShipFixture::$label = [
		'id' => 3, 'order_id' => 7, 'provider' => 'newebpay', 'shipping_method' => 'ys_ec_newebpay_ship_711_c2c',
		'merchant_trade_no' => 'YS7G1', 'provider_trade_no' => 'NWB7001', 'tracking_number' => null,
		'status' => '1', 'status_code' => '1', 'is_cancelled' => 0, 'status_detail' => '{"ret_id":"1","event_time":"2026-11-21 09:00:00"}',
		'status_updated_at' => '2026-11-21 09:00:00', 'updated_at' => '2026-11-21 09:00:00',
	];
	ShipFixture::$order = [
		'id' => 7, 'shipping_status' => 'preparing', 'shipping_status_detail' => '{}', 'shipping_provider' => 'newebpay',
		'shipping_method_id' => 'ys_ec_newebpay_ship_711_c2c', 'cvs_store_id' => 'S1', 'gateway_trade_no' => '', 'tracking_number' => '',
	];
	ShipFixture::$decoded = [
		'MerchantOrderNo' => 'YS7G1', 'TradeNo' => 'NWB7001', 'RetId' => $ret_id, 'RetString' => 'fixture status ' . $ret_id, 'EventTime' => $event_time,
		'LgsNo' => 'LGS-1', 'TradeType' => '1', 'LgsType' => 'C2C', 'ShipType' => '1',
	];
	return new WP_REST_Request( '', [ 'UID_' => 'MS1', 'EncryptData_' => 'enc-' . $signature, 'HashData_' => $signature ] );
};
// 1.0.13 以前外掛自編的號：物流單的 provider_trade_no 是舊號、merchant_trade_no 沒填；通知不帶藍新交易編號。
$legacy_number = static function (): void {
	ShipFixture::$label['merchant_trade_no'] = '';
	ShipFixture::$label['provider_trade_no'] = 'YSL7T1';
	ShipFixture::$decoded['MerchantOrderNo'] = 'YSL7T1';
	unset( ShipFixture::$decoded['TradeNo'] );
};
$send = static function ( WP_REST_Request $request ) use ( $controller ): WP_REST_Response {
	ShipFixture::new_request();
	try {
		return $controller::handle_notify( $request );
	} catch ( \Throwable $error ) {
		return new WP_REST_Response( 'ESCAPED:' . $error->getMessage(), 0 );
	}
};
$hooks     = static fn(): int => count( ShipFixture::$hooks );
$label_ret = static fn(): string => (string) ( ShipFixture::label_detail()['ret_id'] ?? '' );
$marked    = static fn(): bool => [] !== ( ShipFixture::label_detail()['processed_events'] ?? [] );
$state     = static fn(): string => (string) ShipFixture::$order['shipping_status'];
$advanced  = static fn(): bool => 'in_transit' === $state();
$hook_ok   = static fn( int $n ): bool => $n === count( ShipFixture::$hooks );
// 真核心有發布收據，可證明重送已派發。沒有收據的混合替身以至少一次為準。
$cas_core  = method_exists( 'YangSheep\\Ecommerce\\Models\\YSOrder', 'compare_and_set_shipping_status' );
$all_published = static function (): bool {
	$states = array_map( static fn( mixed $t ): string => is_array( $t ) ? (string) ( $t['hook_state'] ?? '' ) : '', ShipFixture::order_history() );
	return [] !== $states && [] === array_diff( $states, [ 'published' ] );
};

if ( $legacy ) {
	// L（本分支）：YS CART 3.0.2 之前沒有物流權威介面，外掛不處理物流通知，回 200 並記 error（README「相容性」）。
	$request = $boot(); ShipFixture::$valid = false; $r = $send( $request );
	$check( 'C1', '簽章錯：400、不找物流單列、不寫入', 400 === $r->get_status() && 0 === ShipFixture::$label_reads && 0 === ShipFixture::$label_writes && 0 === ShipFixture::$order_writes );
	$request = $boot(); $before = ShipFixture::$label; $r = $send( $request ); $again = $send( $request );
	$check( 'L1', '缺物流權威介面：兩次都 200、不找物流單、不寫物流單與訂單、記 error（3.0.2）、不呼叫 check_replay',
		200 === $r->get_status() && 200 === $again->get_status() && 0 === ShipFixture::$label_reads && $before === ShipFixture::$label
		&& 0 === ShipFixture::$order_writes && 2 === ShipFixture::plugin_logs( 'error', '3.0.2' ) && 0 === ShipFixture::$replay_calls );
} elseif ( 'partial' === $mode ) {
	// X1-10：YS CART 只有部分 3.0.2 介面（物流權威缺 newest_active_label_id）時，
	// 不可呼叫到不存在的方法（變成 Error、回 500 讓藍新一直重送）；和缺物流權威介面一樣不處理，回 200 並記 error。
	$request = $boot(); $before = ShipFixture::$label; $r = $send( $request ); $again = $send( $request );
	$check( 'X1-10', '缺 newest_active_label_id 的 YS CART：兩次都 200、不找物流單、不寫物流單與訂單、記 error（3.0.2）',
		200 === $r->get_status() && 200 === $again->get_status() && 0 === ShipFixture::$label_reads && $before === ShipFixture::$label
		&& 0 === ShipFixture::$order_writes && 0 === ShipFixture::$serialization_calls && 2 === ShipFixture::plugin_logs( 'error', '3.0.2' ) );
} else {
	// A：第一次處理失敗後重送，要能成功推進。
	$request = $boot(); ShipFixture::$order_write_failures = 1; $first = $send( $request );
	$check( 'A1', '管線寫入未落盤：回 500、物流單列不動、沒有已處理標記、不發 hook', 500 === $first->get_status() && 'preparing' === $state() && '1' === $label_ret() && ! $marked() && 0 === $hooks() );
	$again = $send( $request );
	$check( 'A1', '同一份重送：200、推進到運送中、物流單列記 RetId 4、寫已處理標記、hook 恰好一次', 200 === $again->get_status() && $advanced() && '4' === $label_ret() && $marked() && 1 === $hooks() );

	$request = $boot(); ShipFixture::$label_write_failures = 1; $first = $send( $request );
	// hook 確認後才寫物流單標記。沒有收據的混合替身重送可再派發同一事件。
	$check( 'A2', '管線已推進、物流單列寫入失敗：回 500、沒有已處理標記；hook 已發一次', 500 === $first->get_status() && $advanced() && ! $marked() && 1 === $hooks() );
	$again = $send( $request );
	$check( 'A2', '同一份重送：200、補寫物流單列與標記、依收據決定是否補發 hook、訂單只推進一次', 200 === $again->get_status() && '4' === $label_ret() && $marked() && ( $cas_core ? 1 : 2 ) === $hooks() && 1 === ShipFixture::$order_writes && 1 === count( ShipFixture::order_history() ) );

	$request = $boot(); ShipFixture::$order_write_throws = 1; $first = $send( $request );
	$check( 'A3', '處理中丟例外：回 500、例外不穿出、不發 hook', 500 === $first->get_status() && 'preparing' === $state() && ! $marked() && 0 === $hooks() );
	$again = $send( $request );
	$check( 'A3', '同一份重送：200、推進、hook 恰好一次', 200 === $again->get_status() && $advanced() && $marked() && 1 === $hooks() );

	$request = $boot(); ShipFixture::$label_lookup_errors = 1; $first = $send( $request );
	$check( 'A4', '找物流單列的查詢失敗：回 500、不推進', 500 === $first->get_status() && 'preparing' === $state() && 0 === ShipFixture::$order_writes );
	$again = $send( $request );
	$check( 'A4', '查詢恢復後重送：200、推進', 200 === $again->get_status() && $advanced() && $marked() );

	// A5（改寫）：3e6cb47 的 A5 是「沒有物流單、找訂單的後備查詢失敗」；本分支不退回找訂單，改成舊外掛號第二道查詢失敗。
	$request = $boot(); $legacy_number(); ShipFixture::$legacy_lookup_errors = 1; $first = $send( $request );
	$again = $send( $request );
	$check( 'A5', '舊外掛號（YSL7T1）的物流單查詢失敗：回 500、不推進；恢復後重送 200、推進', 500 === $first->get_status() && 200 === $again->get_status() && $advanced() && $marked() && 1 === ShipFixture::$order_writes );

	if ( 'stub' === $mode ) {
		foreach ( [ null, 'invalid', [], [ 'success' => 'true' ], [ 'success' => 1 ], [ 'success' => false, 'persisted' => false, 'from' => 'preparing', 'to' => 'in_transit' ], [ 'success' => false, 'from' => '', 'to' => 'in_transit' ] ] as $value ) {
			$request = $boot(); ShipFixture::$pipeline_results = [ $value ]; $r = $send( $request );
			$check( 'A6', '管線回傳 ' . json_encode( $value ) . '：回 500、物流單列不動、不發 hook', 500 === $r->get_status() && 0 === ShipFixture::$label_writes && ! $marked() && 0 === $hooks() );
		}
		$request = $boot(); ShipFixture::$pipeline_results = [ new RuntimeException( 'fixture pipeline exception' ) ]; $r = $send( $request );
		$check( 'A6', '管線丟例外：回 500、例外不穿出', 500 === $r->get_status() && 0 === ShipFixture::$label_writes );
	}

	// B：成功後再重送，冪等、不重複寫。
	$request = $boot(); $first = $send( $request );
	$label_writes = ShipFixture::$label_writes; $order_writes = ShipFixture::$order_writes;
	$again = $send( $request );
	$check( 'B1', '成功後同一份重送：兩次都 200、第二次不寫物流單列、不寫訂單、hook 仍只有一次', 200 === $first->get_status() && 200 === $again->get_status() && $label_writes === ShipFixture::$label_writes && $order_writes === ShipFixture::$order_writes && $hook_ok( 1 ) && 2 === ShipFixture::$verify_calls );
	ShipFixture::$replay_seen = []; $later = $send( $request );
	$check( 'B2', '超過 10 分鐘後重送（舊重放鍵已過期）：200、仍不寫、不再發 hook', 200 === $later->get_status() && $label_writes === ShipFixture::$label_writes && $order_writes === ShipFixture::$order_writes && $hook_ok( 1 ) );
	$check( 'B3', '不設時間鎖：沒有呼叫 check_replay', 0 === ShipFixture::$replay_calls );
	$check( 'B4', '已處理標記只在成功後才寫：成功後物流單列帶標記', $marked() && '4' === $label_ret() );
	$request = $boot(); ShipFixture::$label['status_detail'] = null; $first = $send( $request ); $again = $send( $request );
	$check( 'B5', '物流單列 status_detail 原本是 NULL：200、寫入 RetId 4 與標記；重送不再寫', 200 === $first->get_status() && 200 === $again->get_status() && '4' === $label_ret() && $marked() && 1 === ShipFixture::$label_writes );

	// C：簽章錯，拒絕。
	$request = $boot(); ShipFixture::$valid = false; $r = $send( $request );
	$check( 'C1', '簽章錯：400、不找物流單列、不找訂單、不寫入、不發 hook', 400 === $r->get_status() && 0 === ShipFixture::$label_reads && 0 === ShipFixture::$order_finds && 0 === ShipFixture::$label_writes && 0 === ShipFixture::$order_writes && 0 === $hooks() && 1 === ShipFixture::$verify_calls );
	ShipFixture::$valid = true; $r = $send( $request );
	$check( 'C2', '簽章錯那一份沒有消耗任何東西：之後同一份正確的通知照常推進', 200 === $r->get_status() && $advanced() && '4' === $label_ret() );

	// D：兩份同時到。
	$request = $boot(); $inner = null;
	ShipFixture::$on_label_write = static function () use ( $send, $request, &$inner ): void { $inner = $send( $request ); };
	$outer = $send( $request );
	$check( 'D1', '第二份在第一份寫物流單列之前到：兩份都 200、物流單列只寫一次、訂單只推進一次、hook 依收據去重', 200 === $outer->get_status() && 200 === $inner?->get_status() && 1 === ShipFixture::$label_writes && 1 === ShipFixture::$order_writes && ( $cas_core ? 1 : 2 ) === $hooks() && $advanced() );

	$request = $boot(); $inner = null;
	ShipFixture::$on_order_write = static function () use ( $send, $request, &$inner ): void { $inner = $send( $request ); };
	$outer = $send( $request );
	$check( 'D2', '第二份在第一份寫訂單之前到：兩份都 200、物流單列只寫一次、hook 依收據去重、訂單只推進一次、歷程只有一筆', 200 === $outer->get_status() && 200 === $inner?->get_status() && 1 === ShipFixture::$label_writes && ( $cas_core ? 1 : 2 ) === $hooks() && $advanced() && 1 === ShipFixture::$order_writes && 1 === count( ShipFixture::order_history() ) );

	// 另一份同狀態通知先寫完：原通知的 hook 已發出，但自己的標記未落盤，因此回 500。
	$request = $boot( '4', '2026-11-21 10:00:00', 'HASH-D3A' ); $inner = null;
	ShipFixture::$on_label_write = static function () use ( $send, &$inner ): void {
		$saved = ShipFixture::$decoded;
		ShipFixture::$decoded['RetId'] = '3'; ShipFixture::$decoded['RetString'] = 'fixture status 3'; ShipFixture::$decoded['EventTime'] = '2026-11-21 10:30:00';
		$inner = $send( new WP_REST_Request( '', [ 'UID_' => 'MS1', 'EncryptData_' => 'enc-HASH-D3B', 'HashData_' => 'HASH-D3B' ] ) );
		ShipFixture::$decoded = $saved;
	};
	$outer = $send( $request ); $outer_hooks = $hooks(); $label_after_race = ShipFixture::$label['status'];
	$again = $send( $request );
	$check( 'D3', '不同的通知搶先寫物流單列：先到的那份回 500、物流單列不被它蓋回（hook 已發一次）；重送 200、hook 依收據去重、物流單列仍是 3', 500 === $outer->get_status() && 200 === $inner?->get_status() && '3' === $label_after_race && 1 === $outer_hooks && 200 === $again->get_status() && '3' === ShipFixture::$label['status'] && ( $cas_core ? 1 : 2 ) === $hooks() && 2 === ShipFixture::$label_writes && 1 === ShipFixture::$order_writes );

	// E：晚到的舊通知不會倒退。
	$request = $boot( '4', '2026-11-21 10:00:00', 'HASH-OLD' );
	ShipFixture::$label['status'] = '5'; ShipFixture::$label['status_code'] = '5';
	ShipFixture::$label['status_detail'] = '{"ret_id":"5","event_time":"2026-11-21 10:30:00"}';
	ShipFixture::$order['shipping_status'] = 'arrived_at_store';
	$r = $send( $request );
	$check( 'E1', '已到店後才收到較舊的運送中：200、物流單列仍是 5、訂單仍是已到店、不發 hook、寫一筆 transition warning', 200 === $r->get_status() && '5' === ShipFixture::$label['status'] && '5' === $label_ret() && 'arrived_at_store' === $state() && 0 === $hooks() && 1 === ShipFixture::warnings( 'transition' ) );
	$request = $boot( '2', '2026-11-21 09:30:00', 'HASH-OLD2' );
	ShipFixture::$label['status'] = '4'; ShipFixture::$label['status_code'] = '4';
	ShipFixture::$label['status_detail'] = '{"ret_id":"4","event_time":"2026-11-21 10:30:00"}';
	ShipFixture::$order['shipping_status'] = 'in_transit';
	$before = ShipFixture::$label;
	$r = $send( $request );
	$check( 'E2', '同一個管線狀態、較舊的 RetId 2 晚到：200、物流單列一個欄位都不寫、不發 hook', 200 === $r->get_status() && 0 === ShipFixture::$label_writes && $before === ShipFixture::$label && 0 === $hooks() );
	$request = $boot( '6', '2026-11-21 11:00:00', 'HASH-NEW' );
	ShipFixture::$label['status'] = '5'; ShipFixture::$label['status_detail'] = '{"ret_id":"5","event_time":"2026-11-21 10:30:00"}';
	ShipFixture::$order['shipping_status'] = 'arrived_at_store';
	$r = $send( $request );
	$check( 'E3', '較新的已取貨照常推進：200、物流單列 6、訂單已取貨', 200 === $r->get_status() && '6' === ShipFixture::$label['status'] && 'delivered' === $state() && $hook_ok( 1 ) );
	$request = $boot( '4', '2026-11-21 10:00:00', 'HASH-E4A' ); ShipFixture::$label_write_failures = 1; $first = $send( $request );
	ShipFixture::$decoded['RetId'] = '3'; ShipFixture::$decoded['RetString'] = 'fixture status 3'; ShipFixture::$decoded['EventTime'] = '2026-11-21 10:30:00';
	$newer = $send( new WP_REST_Request( '', [ 'UID_' => 'MS1', 'EncryptData_' => 'enc-HASH-E4B', 'HashData_' => 'HASH-E4B' ] ) );
	ShipFixture::$decoded['RetId'] = '4'; ShipFixture::$decoded['RetString'] = 'fixture status 4'; ShipFixture::$decoded['EventTime'] = '2026-11-21 10:00:00';
	$again = $send( $request ); $label_writes = ShipFixture::$label_writes; $once_more = $send( $request );
	$check( 'E4', '較舊的通知在較新的同狀態通知之後重送：200、物流單列仍是 3、依收據決定是否再發 hook、再送不寫', 500 === $first->get_status() && 200 === $newer->get_status() && 200 === $again->get_status() && 200 === $once_more->get_status() && '3' === ShipFixture::$label['status'] && '3' === ShipFixture::$label['status_code'] && '2026-11-21 10:30:00' === ( ShipFixture::label_detail()['event_time'] ?? '' ) && 2 === $label_writes && $label_writes === ShipFixture::$label_writes && ( $cas_core ? 1 : 2 ) === $hooks() && 1 === ShipFixture::$order_writes );

	// F：永久結果與可重送結果。
	$request = $boot(); ShipFixture::$label = null; $r = $send( $request );
	$check( 'F1', '找不到物流單：200、寫 warning、不問管線、不寫入', 200 === $r->get_status() && 0 === ShipFixture::$pipeline_calls && 0 === ShipFixture::$order_writes && 1 === ShipFixture::warnings( 'not found' ) );
	// F5：有物流單、它指向的訂單確實不存在、沒有資料庫錯誤：永久結果。新號與舊外掛號都跑。
	foreach ( [ 'new', 'legacy' ] as $kind ) {
		$request = $boot();
		if ( 'legacy' === $kind ) { $legacy_number(); }
		ShipFixture::$order_missing = true; $first = $send( $request ); $again = $send( $request );
		$check( 'F5', '有物流單（' . $kind . '）、它的訂單確實不存在、沒有資料庫錯誤：200、寫「找不到單」warning、不問管線、不寫入、不發 hook；重送仍 200', 200 === $first->get_status() && 200 === $again->get_status() && 2 === ShipFixture::warnings( 'not found' ) && 0 === ShipFixture::$pipeline_calls && 0 === ShipFixture::$order_writes && 0 === ShipFixture::$label_writes && 0 === $hooks() );
	}
	$request = $boot(); ShipFixture::$decoded['MerchantOrderNo'] = ''; $r = $send( $request );
	$check( 'F2', '缺商店訂單編號：200、寫 warning、不找單、不寫入', 200 === $r->get_status() && 0 === ShipFixture::$label_reads && 0 === ShipFixture::$order_writes && 1 === ShipFixture::warnings( 'MerchantOrderNo' ) );
	$request = $boot( 'ZZ' ); $r = $send( $request );
	$check( 'F3', '對照不到的狀態碼：200、寫 warning、訂單不動、不發 hook', 200 === $r->get_status() && 'preparing' === $state() && 1 === ShipFixture::warnings( 'map' ) && 0 === $hooks() );
	$request = $boot( '4', '2026-11-21 11:00:00' ); ShipFixture::$order['shipping_status'] = 'delivered'; $r = $send( $request );
	$check( 'F4', '已取貨的單收到較新的運送中（管線拒絕）：200、寫 warning、訂單不動、不發 hook、物流單記下這份的原始狀態 4', 200 === $r->get_status() && 'delivered' === $state() && '4' === ShipFixture::$label['status'] && 1 === ShipFixture::warnings( 'transition' ) && 0 === $hooks() );

	// G1（改寫）：3e6cb47 的 G1 是「沒有物流單、用後備找到訂單推進」；D4 不退回，改成同號付款欄、追蹤碼與舊號裡的訂單 ID 都不能用來推進。
	foreach ( [ 'new', 'legacy' ] as $kind ) {
		$request = $boot();
		if ( 'legacy' === $kind ) { $legacy_number(); }
		ShipFixture::$label = null;
		ShipFixture::$order['gateway_trade_no'] = (string) ShipFixture::$decoded['MerchantOrderNo'];
		ShipFixture::$order['tracking_number']  = 'LGS-1';
		$r = $send( $request );
		$check( 'G1', '沒有物流單（' . $kind . '），訂單付款欄、追蹤碼或舊號裡的訂單 ID 對得上：200、記找不到、不問管線、不寫訂單、不發 hook', 200 === $r->get_status() && 0 === ShipFixture::$pipeline_calls && 0 === ShipFixture::$order_writes && 'preparing' === $state() && 0 === $hooks() && 1 === ShipFixture::warnings( 'not found' ) );
	}
	$request = $boot( '1', '2026-11-21 10:00:00', 'HASH-G2A' ); ShipFixture::$order['shipping_status'] = 'order_placed'; $first = $send( $request );
	ShipFixture::$decoded['RetId'] = '4'; ShipFixture::$decoded['RetString'] = 'fixture status 4';
	$second = $send( new WP_REST_Request( '', [ 'UID_' => 'MS1', 'EncryptData_' => 'enc-HASH-G2B', 'HashData_' => 'HASH-G2B' ] ) );
	$check( 'G2', 'EventTime、LgsNo 相同、RetId 不同（1 與 4）的兩份通知都要處理：兩份 200、訂單推進到運送中、物流單記 4、訂單寫兩次', 200 === $first->get_status() && 200 === $second->get_status() && 'in_transit' === $state() && '4' === $label_ret() && 2 === ShipFixture::$order_writes && $hook_ok( 2 ) );
	$request = $boot( '3', '2026-11-21 10:30:00', 'HASH-G3' );
	ShipFixture::$label['status'] = '4'; ShipFixture::$label['status_code'] = '4';
	ShipFixture::$label['status_detail'] = '{"ret_id":"4","event_time":"2026-11-21 10:30:00"}';
	ShipFixture::$order['shipping_status'] = 'in_transit';
	$r = $send( $request );
	$check( 'G3', '同一個管線狀態、事件時間相同的另一份通知：200、後到的覆寫物流單（狀態、狀態碼、RetId 都是 3）、不發 hook', 200 === $r->get_status() && '3' === ShipFixture::$label['status'] && '3' === ShipFixture::$label['status_code'] && '3' === $label_ret() && 'in_transit' === $state() && 0 === $hooks() );
	$request = $boot( '4', '2026-11-21 10:00:00', 'HASH-G4A' ); $first = $send( $request );
	ShipFixture::$decoded['EventTime'] = '2026-11-21 10:30:00';
	$second = $send( new WP_REST_Request( '', [ 'UID_' => 'MS1', 'EncryptData_' => 'enc-HASH-G4B', 'HashData_' => 'HASH-G4B' ] ) );
	$check( 'G4', 'RetId、LgsNo 相同、EventTime 不同的兩份通知都要處理：兩份 200、物流單寫兩次、事件時間更新成 10:30、訂單在運送中', 200 === $first->get_status() && 200 === $second->get_status() && 2 === ShipFixture::$label_writes && '2026-11-21 10:30:00' === ( ShipFixture::label_detail()['event_time'] ?? '' ) && '4' === $label_ret() && 'in_transit' === $state() && $hook_ok( 1 ) );

	// H：管線拒絕的通知。
	$request = $boot( '-1', '2026-11-21 11:00:00', 'HASH-H1' );
	ShipFixture::$label['status'] = '6'; ShipFixture::$label['status_code'] = '6';
	ShipFixture::$label['status_detail'] = '{"ret_id":"6","event_time":"2026-11-21 10:30:00"}';
	ShipFixture::$order['shipping_status'] = 'delivered';
	$r = $send( $request ); $label_writes = ShipFixture::$label_writes; $after_first = ShipFixture::$label;
	$again = $send( $request );
	$check( 'H1', '被拒絕、但較新的通知：200、寫 warning、訂單不動、不發 hook；物流單記下原始狀態 -1 與事件時間，不記處理標記', 200 === $r->get_status() && 'delivered' === $state() && 0 === $hooks() && '-1' === $after_first['status'] && '-1' === $after_first['status_code'] && '-1' === ( json_decode( (string) $after_first['status_detail'], true )['ret_id'] ?? '' ) && '2026-11-21 11:00:00' === ( json_decode( (string) $after_first['status_detail'], true )['event_time'] ?? '' ) && [] === ( json_decode( (string) $after_first['status_detail'], true )['processed_events'] ?? [] ) && 1 === $label_writes );
	$check( 'H1', '同一份重送：200、再問一次管線（第二筆 warning）、物流單不再寫、訂單不動', 200 === $again->get_status() && 2 === ShipFixture::warnings( 'transition' ) && $label_writes === ShipFixture::$label_writes && $after_first === ShipFixture::$label && 'delivered' === $state() && 0 === $hooks() );
	$request = $boot( '-1', '2026-11-21 10:00:00', 'HASH-H2' );
	ShipFixture::$label['status'] = '6'; ShipFixture::$label['status_code'] = '6';
	ShipFixture::$label['status_detail'] = '{"ret_id":"6","event_time":"2026-11-21 11:00:00"}';
	ShipFixture::$order['shipping_status'] = 'delivered';
	$before = ShipFixture::$label; $r = $send( $request );
	$check( 'H2', '被拒絕、而且是舊通知：200、寫 warning、物流單一個欄位都不寫、訂單不動、不發 hook', 200 === $r->get_status() && 1 === ShipFixture::warnings( 'transition' ) && 0 === ShipFixture::$label_writes && $before === ShipFixture::$label && 'delivered' === $state() && 0 === $hooks() );
	$request = $boot( '-1', '2026-11-21 11:00:00', 'HASH-H3' ); $inner = null;
	ShipFixture::$label['status'] = '6'; ShipFixture::$label['status_code'] = '6';
	ShipFixture::$label['status_detail'] = '{"ret_id":"6","event_time":"2026-11-21 10:30:00"}';
	ShipFixture::$order['shipping_status'] = 'delivered';
	ShipFixture::$on_label_write = static function () use ( $send, $request, &$inner ): void { $inner = $send( $request ); };
	$outer = $send( $request );
	$check( 'H3', '被拒絕但較新的通知兩份同時到：兩份都 200、物流單只寫一次、記下 -1、訂單不動、不發 hook', 200 === $outer->get_status() && 200 === $inner?->get_status() && 1 === ShipFixture::$label_writes && '-1' === ShipFixture::$label['status'] && 'delivered' === $state() && 0 === $hooks() );

	// I1：物流單記 EventTime 最新的原始貨態（被拒絕的也記）；晚到、被接受的較舊通知照常推進、發 hook，物流單只補處理標記。
	$request = $boot( '1', '2026-11-21 11:00:00', 'HASH-I1A' );
	ShipFixture::$label['status'] = '4'; ShipFixture::$label['status_code'] = '4';
	ShipFixture::$label['status_detail'] = '{"ret_id":"4","event_time":"2026-11-21 10:00:00"}';
	ShipFixture::$order['shipping_status'] = 'in_transit';
	$rejected = $send( $request );
	ShipFixture::$decoded['RetId'] = '5'; ShipFixture::$decoded['RetString'] = 'fixture status 5'; ShipFixture::$decoded['EventTime'] = '2026-11-21 10:50:00';
	$accepted = $send( new WP_REST_Request( '', [ 'UID_' => 'MS1', 'EncryptData_' => 'enc-HASH-I1B', 'HashData_' => 'HASH-I1B' ] ) );
	$check( 'I1', '被拒絕的較新倒退碼 1（11:00）後晚到被接受的 5（10:50）：兩份 200、訂單到店、hook 恰好一次；物流單仍是 1、只帶 5 的處理標記', 200 === $rejected->get_status() && 200 === $accepted->get_status() && 'arrived_at_store' === $state() && 1 === $hooks() && '1' === ShipFixture::$label['status'] && '1' === $label_ret() && '2026-11-21 11:00:00' === ( ShipFixture::label_detail()['event_time'] ?? '' ) && 1 === count( (array) ( ShipFixture::label_detail()['processed_events'] ?? [] ) ) && 1 === ShipFixture::warnings( 'transition' ) );

	if ( $cas_core ) {
		// J1：核心回 already_applied 附 hook_event 時要照契約補發。
		$request = $boot( '4', '2026-11-21 10:00:00', 'HASH-J1A' );
		ShipFixture::$after_order_write = static function (): void { throw new RuntimeException( 'fixture process died after the order CAS' ); };
		$first = $send( $request );
		ShipFixture::$decoded['RetId'] = '5'; ShipFixture::$decoded['RetString'] = 'fixture status 5'; ShipFixture::$decoded['EventTime'] = '2026-11-21 10:30:00';
		$newer = $send( new WP_REST_Request( '', [ 'UID_' => 'MS1', 'EncryptData_' => 'enc-HASH-J1B', 'HashData_' => 'HASH-J1B' ] ) );
		ShipFixture::$decoded['RetId'] = '4'; ShipFixture::$decoded['RetString'] = 'fixture status 4'; ShipFixture::$decoded['EventTime'] = '2026-11-21 10:00:00';
		$again = $send( $request ); $hooks_after_again = $hooks(); $once_more = $send( $request );
		$check( 'J1', '核心回 already_applied 附 hook_event：重送 200、補發 A 的 hook（共 2 次）、history 都標 published、不寫管線拒絕 warning、物流單仍是 5、補記 A 的標記；再送不再發', 500 === $first->get_status() && 200 === $newer->get_status() && 200 === $again->get_status() && 2 === $hooks_after_again && $all_published() && 0 === ShipFixture::warnings( 'transition' ) && '5' === ShipFixture::$label['status'] && '2026-11-21 10:30:00' === ( ShipFixture::label_detail()['event_time'] ?? '' ) && 2 === count( (array) ( ShipFixture::label_detail()['processed_events'] ?? [] ) ) && 'arrived_at_store' === $state() && 200 === $once_more->get_status() && 2 === $hooks() );

		$request = $boot();
		ShipFixture::$after_label_write = static function (): void { throw new RuntimeException( 'fixture process died after the label write' ); };
		$first = $send( $request ); $first_hooks = $hooks();
		$again = $send( $request ); $once_more = $send( $request );
		$check( 'J2', '物流單與標記落盤後行程中止：第一次 500，但 hook 已發一次、核心已標 published；重送 200、hook 仍一次', 500 === $first->get_status() && 1 === $first_hooks && 200 === $again->get_status() && 200 === $once_more->get_status() && 1 === $hooks() && $all_published() && $marked() );

		$request = $boot(); $inner = null; $inner_hooks = -1;
		ShipFixture::$after_label_write = static function () use ( $send, $request, &$inner, &$inner_hooks ): void { $inner = $send( $request ); $inner_hooks = count( ShipFixture::$hooks ); };
		$outer = $send( $request );
		$check( 'J3', '處理中的重複請求：回 200 的那一刻 hook 已發完；兩份都 200、hook 恰好一次、物流單只寫一次', 200 === $outer->get_status() && 200 === $inner?->get_status() && 1 === $inner_hooks && 1 === $hooks() && 1 === ShipFixture::$label_writes && $all_published() );

		$request = $boot();
		ShipFixture::$on_hook = static function (): void { ShipFixture::$order_write_throws = 1; };
		$first = $send( $request ); $first_marked = $marked(); $first_hooks = $hooks();
		$again = $send( $request ); $label_writes = ShipFixture::$label_writes; $once_more = $send( $request );
		$check( 'J4', 'hook 發布丟例外：第一次 500、沒有標記；重送 200、照至少一次再發（共 2 次）、核心標 published、記標記；再送不再發、不再寫', 500 === $first->get_status() && ! $first_marked && 1 === $first_hooks && 200 === $again->get_status() && 2 === $hooks() && $all_published() && $marked() && 200 === $once_more->get_status() && $label_writes === ShipFixture::$label_writes );
	}

	// K：讀訂單時資料庫暫時出錯，YSOrder::find() 回 null；不能當成找不到單回 200。新號與舊外掛號都跑（3e6cb47 的 K2 是後備找單，本分支沒有）。
	foreach ( [ 'K1' => 'new', 'K3' => 'legacy' ] as $cell => $kind ) {
		$request = $boot();
		if ( 'legacy' === $kind ) { $legacy_number(); }
		ShipFixture::$order_find_errors = 1; $first = $send( $request ); $first_order_writes = ShipFixture::$order_writes;
		$again = $send( $request );
		$check( $cell, '有物流單（' . $kind . '）、讀訂單時資料庫出錯：回 500、不寫找不到單 warning、不推進；重送 200、推進、記標記', 500 === $first->get_status() && 0 === $first_order_writes && 0 === ShipFixture::warnings( 'not found' ) && 200 === $again->get_status() && $advanced() && $marked() );
	}

	if ( 'stub' === $mode ) {
		$request = $boot();
		ShipFixture::$label['status'] = ShipFixture::$label['status_code'] = 'cancelled';
		ShipFixture::$label['is_cancelled'] = 1;
		ShipFixture::$order['shipping_status'] = 'label_cancelled';
		ShipFixture::$pipeline_results = [ [ 'success' => false, 'blocked' => 'label_cancelled', 'from' => 'label_cancelled', 'to' => 'in_transit' ] ];
		$before = ShipFixture::$label;
		$r = $send( $request );
		$check( 'M1', '核心明確擋下已取消通知：200 OK、取消物流單逐欄不動、不發 hook、不走一般拒絕或無法對照分支',
			200 === $r->get_status() && 'OK' === $r->get_data() && $before === ShipFixture::$label && 0 === ShipFixture::$label_writes
			&& 0 === $hooks() && 0 === ShipFixture::warnings( 'transition rejected' ) && 0 === ShipFixture::warnings( 'could not be mapped' ) );

		$request = $boot();
		ShipFixture::$serialization_available = false;
		$r = $send( $request );
		$check( 'M2', '訂單序列化鎖取不到：500、不推進、不寫物流單、不發 hook',
			500 === $r->get_status() && 1 === ShipFixture::$serialization_calls && 0 === ShipFixture::$pipeline_calls
			&& 0 === ShipFixture::$label_writes && 0 === $hooks() );

		$request = $boot();
		$r = $send( $request );
		$extra = ShipFixture::$pipeline_extra;
		$check( 'M3', '有效的物流單在鎖內用共用判定，推進帶入原事件識別、藍新身分與物流單 id',
			200 === $r->get_status() && ShipFixture::$authority_calls > 0 && 3 === ( $extra['label_id'] ?? null )
			&& 'newebpay' === ( $extra['provider'] ?? null ) && '4' === ( $extra['provider_code'] ?? null )
			&& preg_match( '/\A[a-f0-9]{64}\z/', (string) ( $extra['event_id'] ?? '' ) ) === 1 );

		foreach ( [ [ 1, '1' ], [ 0, 'cancelled' ] ] as [ $cancel_flag, $cancel_status ] ) {
			$request = $boot();
			ShipFixture::$on_label_write = static function () use ( $cancel_flag, $cancel_status ): void {
				ShipFixture::$label['status'] = ShipFixture::$label['status_code'] = $cancel_status;
				ShipFixture::$label['is_cancelled'] = $cancel_flag;
			};
			$r = $send( $request );
			$check( 'M4', '前像 JSON 未變但取消旗標或狀態已寫入，物流單 UPDATE 擋住覆寫（' . $cancel_flag . '/' . $cancel_status . '）',
				$cancel_status === ShipFixture::$label['status'] && $cancel_status === ShipFixture::$label['status_code']
				&& $cancel_flag === ShipFixture::$label['is_cancelled'] && 0 === ShipFixture::$label_writes );
		}

		$request = $boot();
		ShipFixture::$callback_authority = 'stale';
		ShipFixture::$label['status'] = ShipFixture::$label['status_code'] = 'cancelled';
		ShipFixture::$label['is_cancelled'] = 1;
		$historical = [ 'order_id' => 7, 'from' => 'preparing', 'to' => 'in_transit', 'reason' => 'newebpay_shipping_notify', 'extra' => [], 'event_id' => str_repeat( 'a', 64 ) ];
		$applied = [ 'success' => false, 'already_applied' => true, 'from' => 'label_cancelled', 'to' => 'in_transit' ];
		ShipFixture::$pipeline_results = [ $applied + [ 'hook_event' => $historical ], $applied ];
		$hook_depth = null;
		ShipFixture::$on_hook = static function () use ( &$hook_depth ): void { $hook_depth = ShipFixture::$serialization_depth; };
		$before = ShipFixture::$label;
		$r = $send( $request );
		$again = $send( $request );
		$check( 'M5', '舊物流單已落盤通知只在鎖外補發歷史 hook 一次，不更新任何物流欄位',
			200 === $r->get_status() && 200 === $again->get_status() && 0 === $hook_depth && 1 === $hooks()
			&& $before === ShipFixture::$label && 0 === ShipFixture::$label_writes && [] === ShipFixture::$blocked_events );

		$request = $boot( '65535' );
		ShipFixture::$callback_authority = 'stale';
		ShipFixture::$blocked_write_available = false;
		$before = ShipFixture::$label;
		$r = $send( $request );
		$has_no_record = [] === ShipFixture::$blocked_events;
		ShipFixture::$blocked_write_available = true;
		$again = $send( $request );
		$once_more = $send( $request );
		$check( 'M6', '舊單貨態無對照仍走拒絕記錄，記錄未落盤回 500，重送 200 且同 event_id 只存一次',
			500 === $r->get_status() && $has_no_record && 200 === $again->get_status() && 200 === $once_more->get_status()
			&& [ [ 7, 'unmapped', 'stale_label', '65535' ] ] === array_values( ShipFixture::$blocked_events )
			&& $before === ShipFixture::$label && 0 === ShipFixture::$order_writes && 0 === $hooks() );

		// M7（改寫）：3e6cb47 的 M7 是「沒有物流單列但訂單有有效物流單，用 reject_unbound_label 記拒絕」；D4 對不到物流單就不碰訂單。
		$request = $boot();
		ShipFixture::$label = null;
		ShipFixture::$active_label_id = 8;
		$r = $send( $request );
		$check( 'M7', '沒有對應物流單列：200、記找不到、不問管線、不記拒絕紀錄、不寫訂單',
			200 === $r->get_status() && 0 === ShipFixture::$pipeline_calls && 0 === ShipFixture::$order_writes
			&& 0 === $hooks() && [] === ShipFixture::$blocked_events && 1 === ShipFixture::warnings( 'not found' ) );

		$request = $boot();
		ShipFixture::$callback_authority = 'error';
		$r = $send( $request );
		$check( 'M8', '共用身分判定讀取失敗：回 500、不當永久結果、不推進、不寫物流',
			500 === $r->get_status() && 1 === ShipFixture::$authority_calls && 0 === ShipFixture::$pipeline_calls
			&& 0 === ShipFixture::$label_writes && 0 === $hooks() && [] === ShipFixture::$blocked_events );

		$request = $boot( '65535' );
		ShipFixture::$active_label_id = 8;
		$before = ShipFixture::$label;
		$r = $send( $request );
		$check( 'M13', '舊單的權威替身仍指向舊編號時，無法對照貨態也須依目前有效單攔下',
			200 === $r->get_status() && $before === ShipFixture::$label && 0 === ShipFixture::$label_writes
			&& 0 === $hooks() && [ [ 7, 'unmapped', 'stale_label', '65535' ] ] === array_values( ShipFixture::$blocked_events ) );

		// M14：3e6cb47 另有「沒有物流單」那一半；本分支對不到物流單就不碰訂單（M7），只留有物流單的。
		$request = $boot( '65535' );
		ShipFixture::$order['shipping_status'] = 'label_cancelled';
		$before = ShipFixture::$label;
		$r = $send( $request );
		$check( 'M14', '未對照的取消訂單貨態也要先記錄並成功回覆（有物流單）',
			200 === $r->get_status() && $before === ShipFixture::$label && 0 === ShipFixture::$label_writes
			&& 0 === $hooks() && [ [ 7, 'unmapped', 'label_cancelled', '65535' ] ] === array_values( ShipFixture::$blocked_events ) );
	}

	if ( $cas_core && $GLOBALS['ship_callback_guard'] ) {
		$request = $boot();
		ShipFixture::$after_order_write = static function (): void { throw new RuntimeException( 'fixture stopped after pipeline persistence' ); };
		$first = $send( $request );
		ShipFixture::$label['status'] = ShipFixture::$label['status_code'] = 'cancelled';
		ShipFixture::$label['is_cancelled'] = 1;
		ShipFixture::$callback_authority = 'stale';
		ShipFixture::$order['shipping_status'] = 'label_cancelled';
		$hook_depth = null;
		ShipFixture::$on_hook = static function () use ( &$hook_depth ): void { $hook_depth = ShipFixture::$serialization_depth; };
		$before = ShipFixture::$label;
		$again = $send( $request );
		$once_more = $send( $request );
		$check( 'M9', '編號有效期間已落盤，取消後重送仍由真核心找回歷史，鎖外補發一次且取消物流不動',
			500 === $first->get_status() && 200 === $again->get_status() && 200 === $once_more->get_status()
			&& $before === ShipFixture::$label && 0 === ShipFixture::$label_writes && 1 === ShipFixture::$order_writes
			&& 'label_cancelled' === $state() && 0 === $hook_depth && 1 === $hooks() && $all_published()
			&& [] === ShipFixture::$blocked_events );

		// M10（3e6cb47：無物流單列時已落盤的通知）：本分支對不到物流單就不推進，沒有這條路，拿掉。

		$request = $boot();
		ShipFixture::$label['status'] = ShipFixture::$label['status_code'] = 'cancelled';
		ShipFixture::$label['is_cancelled'] = 1;
		ShipFixture::$callback_authority = 'stale';
		ShipFixture::$order['shipping_status'] = 'label_cancelled';
		ShipFixture::$blocked_write_available = false;
		$before = ShipFixture::$label;
		$first = $send( $request );
		$not_recorded = [] === ShipFixture::$blocked_events;
		ShipFixture::$blocked_write_available = true;
		$again = $send( $request );
		$once_more = $send( $request );
		$record = array_values( ShipFixture::$blocked_events )[0] ?? [];
		$meta = $record[2]['meta'] ?? [];
		$check( 'M11', '真核心拒絕通知：記錄未落盤回 500；重送兩次 200、同事件一筆、無歷程與 hook',
			500 === $first->get_status() && $not_recorded && 200 === $again->get_status() && 200 === $once_more->get_status()
			&& 1 === count( ShipFixture::$blocked_events ) && 'shipping_callback_blocked' === ( $record[1] ?? null )
			&& 3 === ( $meta['label_id'] ?? null ) && 'label_cancelled' === ( $meta['blocked'] ?? null )
			&& 'in_transit' === ( $meta['to'] ?? null ) && 'newebpay' === ( $meta['provider'] ?? null ) && '4' === ( $meta['provider_code'] ?? null )
			&& $before === ShipFixture::$label && 0 === ShipFixture::$label_writes && 0 === ShipFixture::$order_writes
			&& [] === ShipFixture::order_history() && 0 === $hooks() );

		$request = $boot();
		ShipFixture::$on_hook = static function (): void { ShipFixture::$active_label_id = 8; };
		$before = ShipFixture::$label;
		$r = $send( $request );
		$check( 'M12', 'hook 發布後即使舊權威還沒換，真核心歷史事件可留，重取鎖時物理新單擋住舊單投影',
			200 === $r->get_status() && $before === ShipFixture::$label && 0 === ShipFixture::$label_writes
			&& 1 === ShipFixture::$order_writes && 1 === $hooks() && $all_published()
			&& [] === ShipFixture::$blocked_events );
	}

	// ── X1：本次補的紅格 ──────────────────────────────────────────────
	// X1-01 重放鍵不存在：原始碼不用 YSWebhookGuard／check_replay；同一份通知 10 分鐘內再送來照內容處理。
	$source = (string) file_get_contents( $GLOBALS['ship_plugin_root'] . '/src/Api/YSNewebpayShippingNotifyController.php' );
	$request = $boot(); ShipFixture::$label_lookup_errors = 1; $first = $send( $request ); $again = $send( $request );
	$check( 'X1-01', '不設重放鍵：控制器原始碼不含 check_replay 與 YSWebhookGuard；同一份通知第一次查詢失敗回 500、隨即重送照內容推進並記標記，全程沒呼叫 check_replay',
		! str_contains( $source, 'check_replay' ) && ! str_contains( $source, 'YSWebhookGuard' )
		&& 500 === $first->get_status() && 200 === $again->get_status() && $advanced() && $marked() && 0 === ShipFixture::$replay_calls );

	// X1-12：這份通知的簽章在核心已有已提交的重放鍵，
	// 但通知沒有處理到。來源有二：1.0.13 以前的 check_replay 先記鍵再處理、處理失敗；或核心 check_replay 提交鍵之後才丟例外。
	// 舊控制器遇到這把鍵直接回 200、不處理，藍新就不再重送。本版要照內容處理，不讀也不清這把鍵。
	$replay_key = 'newebpay_shipping_notify|HASH-1';
	$request = $boot(); ShipFixture::$replay_seen[ $replay_key ] = true; $r = $send( $request );
	$ok = 200 === $r->get_status() && $advanced() && '4' === $label_ret() && $marked() && 1 === $hooks() && 0 === ShipFixture::$replay_calls
		&& [ $replay_key => true ] === ShipFixture::$replay_seen;
	$check( 'X1-12', '簽章已有已提交的重放鍵（舊版留下或核心提交後丟例外）：200、推進到運送中、物流單記 RetId 4 與處理標記、hook 恰好一次、沒呼叫 check_replay、鍵原樣留著', $ok );
	if ( ! $ok ) {
		echo sprintf( '  NOTE X1-12 status=%d state=%s ret_id=%s marked=%s hooks=%d replay_calls=%d', $r->get_status(), $state(), $label_ret(), $marked() ? 'yes' : 'no', $hooks(), ShipFixture::$replay_calls ) . PHP_EOL;
	}
	$request = $boot(); ShipFixture::$replay_seen[ $replay_key ] = true; ShipFixture::$label_lookup_errors = 1;
	$first = $send( $request ); $again = $send( $request );
	$ok = 500 === $first->get_status() && 200 === $again->get_status() && $advanced() && $marked() && 1 === $hooks() && 0 === ShipFixture::$replay_calls;
	$check( 'X1-12', '同上、第一次查物流單出錯：回 500（不是 200）；藍新重送同一份照內容推進並記標記、hook 恰好一次、沒呼叫 check_replay', $ok );
	if ( ! $ok ) {
		echo sprintf( '  NOTE X1-12 first=%d again=%d state=%s marked=%s hooks=%d replay_calls=%d', $first->get_status(), $again->get_status(), $state(), $marked() ? 'yes' : 'no', $hooks(), ShipFixture::$replay_calls ) . PHP_EOL;
	}

	// X1-02 失敗回 500，恢復後重送 200。
	$failures = [
		'讀物流權威失敗'       => static function (): void { ShipFixture::$callback_authority = 'error'; },
		'取不到訂單序列化'     => static function (): void { ShipFixture::$serialization_available = false; },
		'序列化內物流單改到別張訂單' => static function (): void { ShipFixture::$on_serialized = static function (): void { ShipFixture::$label['order_id'] = 8; }; },
		'物流單寫入失敗'       => static function (): void { ShipFixture::$label_write_failures = 1; },
	];
	foreach ( $failures as $case => $arrange ) {
		$request = $boot(); $arrange(); $first = $send( $request );
		$first_label_writes = ShipFixture::$label_writes;
		ShipFixture::$callback_authority = 'current'; ShipFixture::$serialization_available = true; ShipFixture::$label['order_id'] = 7;
		$again = $send( $request );
		$check( 'X1-02', $case . '：第一次回 500 且物流單沒有寫成；恢復後同一份重送 200、推進、記標記、依收據確認 hook',
			500 === $first->get_status() && 0 === $first_label_writes && 200 === $again->get_status() && $advanced() && $marked() && ( ! $cas_core && '物流單寫入失敗' === $case ? 2 : 1 ) === $hooks() );
	}

	// X1-03 舊式本機取消（只有物流單 is_cancelled／status，沒有嘗試列，核心權威仍回 current；訂單不是 label_cancelled）：
	// 不推進訂單、不覆寫物流單狀態欄，交核心記一筆 stale_label 拒絕紀錄後回 200；重送仍 200、紀錄不重複。
	foreach ( [ [ 1, '1' ], [ 0, 'cancelled' ], [ 1, 'cancelled' ] ] as [ $cancel_flag, $cancel_status ] ) {
		$request = $boot();
		ShipFixture::$label['is_cancelled'] = $cancel_flag;
		ShipFixture::$label['status'] = ShipFixture::$label['status_code'] = $cancel_status;
		$before = ShipFixture::$label;
		$r = $send( $request ); $again = $send( $request );
		$check( 'X1-03', '舊式本機取消（is_cancelled=' . $cancel_flag . '、status=' . $cancel_status . '）、權威 current：兩次 200、物流單逐欄不動、訂單不推進、不發 hook、拒絕紀錄恰好一筆 stale_label',
			200 === $r->get_status() && 200 === $again->get_status() && $before === ShipFixture::$label && 0 === ShipFixture::$label_writes
			&& 'preparing' === $state() && 0 === ShipFixture::$order_writes && 0 === $hooks() && [ 'stale_label' ] === ShipFixture::blocked_kinds() );
	}

	// X1-04 舊式本機取消、訂單已是 label_cancelled：拒絕紀錄 label_cancelled，物流單與訂單都不動。
	$request = $boot();
	ShipFixture::$label['is_cancelled'] = 1; ShipFixture::$label['status'] = ShipFixture::$label['status_code'] = 'cancelled';
	ShipFixture::$order['shipping_status'] = 'label_cancelled';
	$before = ShipFixture::$label;
	$r = $send( $request );
	$check( 'X1-04', '舊式本機取消且訂單 label_cancelled：200、物流單逐欄不動、訂單仍 label_cancelled、拒絕紀錄 label_cancelled',
		200 === $r->get_status() && $before === ShipFixture::$label && 0 === ShipFixture::$label_writes && 'label_cancelled' === $state()
		&& 0 === ShipFixture::$order_writes && 0 === $hooks() && [ 'label_cancelled' ] === ShipFixture::blocked_kinds() );

	// X1-05 舊式本機取消、狀態碼對照不到：仍記拒絕紀錄、不寫物流單；拒絕紀錄寫不進去回 500，恢復後 200。
	$request = $boot( '65535' );
	ShipFixture::$label['is_cancelled'] = 1; ShipFixture::$label['status'] = ShipFixture::$label['status_code'] = 'cancelled';
	ShipFixture::$blocked_write_available = false;
	$before = ShipFixture::$label;
	$first = $send( $request );
	ShipFixture::$blocked_write_available = true;
	$again = $send( $request );
	$check( 'X1-05', '舊式本機取消、對照不到的狀態碼：拒絕紀錄寫不進去回 500；恢復後 200；物流單逐欄不動、訂單不動、拒絕紀錄一筆 stale_label',
		500 === $first->get_status() && 200 === $again->get_status() && $before === ShipFixture::$label && 0 === ShipFixture::$label_writes
		&& 'preparing' === $state() && 0 === ShipFixture::$order_writes && [ 'stale_label' ] === ShipFixture::blocked_kinds() );

	// X1-06 通知等鎖時舊式本機取消先落盤：鎖內重判，不覆寫取消、不推進。
	$request = $boot();
	ShipFixture::$on_serialized = static function (): void {
		ShipFixture::$label['is_cancelled'] = 1;
		ShipFixture::$label['status'] = ShipFixture::$label['status_code'] = 'cancelled';
	};
	$r = $send( $request );
	$check( 'X1-06', '通知排在舊式本機取消之後拿到鎖：200、物流單仍是取消（旗標 1、狀態 cancelled）、沒有寫入、訂單不推進、拒絕紀錄 stale_label',
		200 === $r->get_status() && 1 === ShipFixture::$label['is_cancelled'] && 'cancelled' === ShipFixture::$label['status'] && 0 === ShipFixture::$label_writes
		&& 'preparing' === $state() && 0 === ShipFixture::$order_writes && 0 === $hooks() && [ 'stale_label' ] === ShipFixture::blocked_kinds() );

	// X1-07 突變驗證後補：物流流程已推進、物流單沒寫成（500），之後舊式本機取消（權威仍 current、訂單沒改），同一份通知重送：
	// 只確認或補發 hook，不寫取消的物流單、回 200。外掛自己的「不是目前有效單」判斷要擋在寫物流單之前，不能等條件式寫入 0 列再回 500。
	$request = $boot(); ShipFixture::$label_write_failures = 1; $first = $send( $request );
	ShipFixture::$label['is_cancelled'] = 1; ShipFixture::$label['status'] = ShipFixture::$label['status_code'] = 'cancelled';
	$before = ShipFixture::$label;
	$again = $send( $request ); $hooks_after_again = $hooks(); $once_more = $send( $request );
	// 真核心可讀回 published。沒有收據的混合替身只補發，從不更新取消物流單。
	$check( 'X1-07', '已推進、物流單沒寫成，之後舊式本機取消再重送：第一次 500；重送兩次都 200、依收據確認或補發 hook、取消的物流單逐欄不動、訂單只推進一次',
		500 === $first->get_status() && 200 === $again->get_status() && 200 === $once_more->get_status() && ( $cas_core ? 1 : 2 ) === $hooks_after_again
		&& ( $cas_core ? 1 : 3 ) === $hooks()
		&& $before === ShipFixture::$label && 0 === ShipFixture::$label_writes && 1 === ShipFixture::$order_writes && $advanced() );

	// X1-08 突變驗證後補：有效物流單、訂單已是 label_cancelled、狀態碼對照不到：外掛自己要攔下記 label_cancelled，不能當成一般的對照不到去寫物流單。
	$request = $boot( '65535' );
	ShipFixture::$order['shipping_status'] = 'label_cancelled';
	$before = ShipFixture::$label;
	$r = $send( $request );
	$check( 'X1-08', '訂單 label_cancelled、有效物流單、對照不到的狀態碼：200、物流單逐欄不動、拒絕紀錄 label_cancelled、不寫 could not be mapped warning',
		200 === $r->get_status() && $before === ShipFixture::$label && 0 === ShipFixture::$label_writes
		&& [ 'label_cancelled' ] === ShipFixture::blocked_kinds() && 0 === ShipFixture::warnings( 'could not be mapped' ) );

	if ( 'stub' === $mode ) {
		// X1-09 突變驗證後補：外掛判 current，但核心在推進時回 blocked（核心的判斷為準）：不寫物流單、不發 hook、回 200。
		$request = $boot();
		ShipFixture::$pipeline_results = [ [ 'success' => false, 'blocked' => 'stale_label', 'from' => 'preparing', 'to' => 'in_transit' ] ];
		$before = ShipFixture::$label;
		$r = $send( $request );
		$check( 'X1-09', '核心回 blocked（外掛判 current）：200、物流單逐欄不動、不發 hook、不寫 transition warning',
			200 === $r->get_status() && $before === ShipFixture::$label && 0 === ShipFixture::$label_writes && 0 === $hooks()
			&& 0 === ShipFixture::warnings( 'transition' ) );

		// X1-11：控制器呼叫的每個 YS CART 物流／訂單靜態方法，都列在 core_ready() 的 method_exists 清單；
		// 發布與補發預覽各由 method_exists 守住。
		// 1.1.0：YSOrder::forget 在 core_ready() 改用 is_callable（舊核心 private forget 時 method_exists 仍回 true），也算在清單。
		$source = (string) file_get_contents( $GLOBALS['ship_plugin_root'] . '/src/Api/YSNewebpayShippingNotifyController.php' );
		$ready  = 1 === preg_match( '/function core_ready\(\): bool \{(.*?)\n\t\}/s', $source, $ready_match ) ? $ready_match[1] : '';
		preg_match_all( '/\b(YSShippingHandler|YSOrder|YSShippingDispatchAuthority|YSShippingPipelineService)::([a-z_]+)\(/', $source, $calls, PREG_SET_ORDER );
		$unguarded = [];
		foreach ( $calls as [ , $class, $method ] ) {
			$exists   = "method_exists( {$class}::class, '{$method}' )";
			$callable = "is_callable( [ {$class}::class, '{$method}' ] )";
			$optional = match ( $method ) {
				'publish_advance_hook' => str_contains( $source, '$two_stage = ' . $exists ),
				'recover_pending_hook' => str_contains( $source, '$can_recover = ' . $exists )
					&& str_contains( $source, '$can_recover && is_int( $order_id ) && is_string( $event_id )' ),
				default => false,
			};
			if ( ! str_contains( $ready, $exists ) && ! str_contains( $ready, $callable ) && ! $optional ) {
				$unguarded[] = $class . '::' . $method;
			}
		}
		$unguarded = array_values( array_unique( $unguarded ) );
		$check( 'X1-11', '控制器呼叫的 YS CART 物流與訂單方法都在 core_ready() 檢查（或呼叫前另有 method_exists）：' . ( [] === $unguarded ? '全部有' : '缺 ' . implode( '、', $unguarded ) ),
			'' !== $ready && count( $calls ) >= 8 && [] === $unguarded );
	}
}

$summary = sprintf( 'mode=%s pass=%d fail=%d', $mode, $pass, $fail );
$child_fail = 0;
if ( ! $GLOBALS['ship_mode_given'] ) {
	// 主程序：其餘模式用子程序跑（類別定義在同一程序裡不能換）。
	$others = 'core' === $mode ? [ 'stub', 'legacy', 'partial' ] : [ 'legacy', 'partial' ];
	foreach ( $others as $other ) {
		$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', __FILE__, '--root=' . $GLOBALS['ship_plugin_root'], '--mode=' . $other ];
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$out     = (string) stream_get_contents( $pipes[1] );
		$err     = (string) stream_get_contents( $pipes[2] );
		$code    = proc_close( $process );
		// 不用 \R：沒有 u 旗標時 \R 也吃 0x85，會把 UTF-8 中文切斷。
		$lines   = preg_split( '/\r\n|\n|\r/', rtrim( $out ) ) ?: [];
		$tail    = (string) array_pop( $lines );
		foreach ( $lines as $line ) {
			echo $line . PHP_EOL;
		}
		if ( '' !== $err ) {
			echo '[FAIL] SUB-' . $other . ' stderr ' . str_replace( [ "\r", "\n" ], ' ', $err ) . PHP_EOL;
			++$child_fail;
		}
		if ( 0 !== $code ) {
			++$child_fail;
		}
		$summary .= sprintf( '; %s exit=%d %s', $other, $code, $tail );
	}
	echo 'REGRESSION v1014_x1_shipping_notify_terminal_contract ' . $summary . PHP_EOL;
	exit( 0 === $fail && 0 === $child_fail ? 0 : 1 );
}

echo $summary . PHP_EOL;
exit( 0 === $fail ? 0 : 1 );
