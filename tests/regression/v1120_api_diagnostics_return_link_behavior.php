<?php
/**
 * 1.1.2：藍新的查詢、退款與物流要連得上，出錯時日誌與訂單紀錄看得出原因；付款失敗的顧客要回到自己的訂單。
 *
 * 跑外掛真碼，環境見 tests/Support/newebpay-payment-fixture.php。輸入照藍新《線上交易─幕前支付技術串接手冊》NDNF-1.1.9：
 * 單筆查詢用手冊的請求與回應範例原文（p.27、p.52–60），金鑰是手冊公開的示範商店。
 *
 *   H  查詢送出的欄位與檢查碼照手冊；所有連線都用外掛名稱與版本當識別；藍新前面的防護擋下 WordPress 預設識別時，
 *      退款不會因此送不出去；被擋、拒絕、看不懂的回應，日誌寫得出 HTTP 狀態碼、錯誤代碼與回應開頭，卡號、Email、電話、金鑰遮掉。
 *   N  付款通知驗不過時，日誌寫得出是少欄位、雜湊不同、解密失敗、內容看不懂還是檢查碼不同，不寫金鑰。
 *   R  回到本站：認不出藍新送來的內容時，用網址上這張單的訂單編號與訂單 key 導回訂單，不入帳、不改狀態；
 *      key 不對或沒有帶才回購物車；認得內容時以內容的訂單為準；網址不超過手冊的 200 字。
 *   L  物流連線用同一個識別，被擋時留日誌，回傳內容不變。
 *   M  付款對帳查不到結果時，訂單紀錄寫一次原因。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp -d extension_dir=<ext> -d extension=openssl -d extension=mbstring
 *       tests/regression/v1120_api_diagnostics_return_link_behavior.php --core=<YS CART 根目錄> [--root=<外掛根目錄>]
 * 沒給 --core 時印 SKIP 並以 0 結束。
 */
declare( strict_types = 1 );

use YangSheep\Ecommerce\Admin\YSOrderAdmin as Admin;
use YangSheep\Ecommerce\Models\YSOrder as O;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult as Reconciled;
use YangSheep\Ecommerce\Utils\YSLogger as Log;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayClient;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayCreditGateway;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentReconciler as Reconciler;
use YangSheep\YSCartNewebpay\Logistics\Newebpay\YSNewebpayLogisticsClient;

require __DIR__ . '/../Support/newebpay-payment-fixture.php';

$agent = 'YS-CART-NewebPay/' . YS_CART_NEWEBPAY_VERSION;

/** 送出的第幾筆連線：網址、表單欄位、連線識別。 */
$sent = static function (): array {
	return array_map( static function ( array $call ): array {
		parse_str( (string) ( $call[1]['body'] ?? '' ), $form );
		return [ 'url' => $call[0], 'form' => $form, 'agent' => $call[1]['user-agent'] ?? null ];
	}, $GLOBALS['nw_http'] );
};
$reply = static fn ( int $code, array|string $body ): array => [ 'response' => [ 'code' => $code ], 'body' => is_array( $body ) ? (string) json_encode( $body ) : $body ];
$logs  = static fn ( string $level = '' ): array => array_values( array_filter( Log::$entries, static fn ( array $entry ): bool => '' === $level || $level === $entry[0] ) );
$text  = static fn ( mixed $value ): string => (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
/** 藍新前面的防護：WordPress 預設的識別（外掛沒有自己帶時就是它）回 403 和一頁 HTML，其他照常回答。 */
$guarded = static fn ( callable $answer ): Closure => static function ( string $url, array $args ) use ( $answer, $reply ): array {
	$name = (string) ( $args['user-agent'] ?? 'WordPress/6.9; https://shop.example' );
	return str_starts_with( $name, 'WordPress/' ) || str_contains( $name, 'shop.example' )
		? $reply( 403, "<html>\r\n<head><title>403 Forbidden</title></head>\r\n<body>\r\n<center><h1>403 Forbidden</h1></center>\r\n</body>\r\n</html>\r\n" )
		: $answer( $url, $args );
};
/** 手冊 p.59–60 的查詢回應範例，換成要查的那一筆。 */
$manual_result = static fn ( array $change = [] ): array => [ 'Status' => 'SUCCESS', 'Message' => '查詢成功', 'Result' => $change + [
	'MerchantID' => NW_MID, 'Amt' => 30, 'TradeNo' => '23092714215835071', 'MerchantOrderNo' => 'Vanespl_ec_1695795668', 'TradeStatus' => '1', 'PaymentType' => 'CREDIT',
	'CreateTime' => '2023-09-27 14:21:59', 'PayTime' => '2023-09-27 14:21:59', 'FundTime' => '0000-00-00', 'CheckCode' => '79C5227AF869AE4F25FDF4E22B928D5B52E415D9905EC6912D7807E18C3FFACA',
	'RespondCode' => '00', 'Auth' => '115468', 'ECI' => null, 'CloseAmt' => null, 'CloseStatus' => '0', 'BackBalance' => '30', 'BackStatus' => '0', 'RespondMsg' => '授權成功',
	'Inst' => '0', 'InstFirst' => '0', 'InstEach' => '0', 'PaymentMethod' => 'CREDIT', 'Card6No' => '400022', 'Card4No' => '1111', 'AuthBank' => 'KGI',
] ];

// ── H：查詢與退款 ───────────────────────────────────────────────────────────────────────────────────
$GLOBALS['nw_http_response'] = $reply( 200, $manual_result() );
$h1      = ( new YSNewebpayClient() )->query_trade( 'Vanespl_ec_1695795668', 30 );
$h1_call = $sent()[0];
$h1_time = $h1_call['form']['TimeStamp'] ?? '';
unset( $h1_call['form']['TimeStamp'] );
$h1_data = 'Amt=30&MerchantID=MS127874575&MerchantOrderNo=Vanespl_ec_1695795668';
$check( 'https://ccore.newebpay.com/API/QueryTradeInfo' === $h1_call['url'] && 1 === preg_match( '/^\d{10}$/D', $h1_time )
	&& [ 'MerchantID' => NW_MID, 'Version' => '1.3', 'RespondType' => 'JSON', 'CheckValue' => strtoupper( hash( 'sha256', 'IV=' . NW_IV . '&' . $h1_data . '&Key=' . NW_KEY ) ), 'MerchantOrderNo' => 'Vanespl_ec_1695795668', 'Amt' => '30' ] == $h1_call['form']
	&& '79C5227AF869AE4F25FDF4E22B928D5B52E415D9905EC6912D7807E18C3FFACA' === strtoupper( hash( 'sha256', 'HashIV=' . NW_IV . '&' . $h1_data . '&TradeNo=23092714215835071&HashKey=' . NW_KEY ) )
	&& true === $h1['success'] && '0' === ( $h1['data']['Result']['CloseStatus'] ?? null ),
	'H1 the trade query sends the fields and the check value of the manual (p.27, p.52-54) and reads the answer printed in the manual (p.59-60)', [ $h1_call, $h1 ] );

$reset();
$GLOBALS['nw_http_response'] = $reply( 200, [ 'Status' => 'SUCCESS', 'Message' => 'ok', 'Result' => [] ] );
$h2 = new YSNewebpayClient();
$h2->query_trade( 'YS1T1', 100 );
$h2->refund_credit_card( 'YS1T1', 100 );
$h2->cancel_credit_card( 'YS1T1', 100 );
$h2->refund_ewallet( 'LINEPAY', 'YS1T1', 100 );
$h2_shipping = new YSNewebpayLogisticsClient();
$h2_shipping->create_shipment( [ 'MerchantOrderNo' => 'YS1T1' ] );
$h2_shipping->query_shipment( [ 'MerchantOrderNo' => 'YS1T1' ] );
$h2_calls = $sent();
$check( 6 === count( $h2_calls ) && [ $agent ] === array_values( array_unique( array_column( $h2_calls, 'agent' ) ) ) && 1 === preg_match( '#^YS-CART-NewebPay/\d+\.\d+\.\d+$#D', $agent ),
	'H2 the query, the refund, the cancellation, the wallet refund and the logistics calls all identify themselves as the plugin name and version, without the shop address', array_column( $h2_calls, 'agent', 'url' ) );

// 電子錢包退款（手冊 4.6，p.70–76）：JSON 加密，外層欄位和其他 API 不同。
$h8       = array_values( array_filter( $h2_calls, static fn ( array $call ): bool => str_contains( $call['url'], 'EWallet' ) ) )[0];
$h8_plain = (string) $client->decrypt_trade_info( (string) ( $h8['form']['EncryptData_'] ?? '' ) );
$h8_keys  = array_keys( $h8['form'] );
sort( $h8_keys );
$check( 'https://ccore.newebpay.com/API/EWallet/refund' === $h8['url'] && [ 'EncryptData_', 'HashData_', 'RespondType_', 'UID_', 'Version_' ] === $h8_keys
	&& [ NW_MID, '1.1', 'JSON' ] === [ $h8['form']['UID_'], $h8['form']['Version_'], $h8['form']['RespondType_'] ]
	&& 1 === preg_match( '/^\{"MerchantOrderNo":"YS1T1","Amount":"100","TimeStamp":"\d{10}","PaymentType":"LINEPAY"\}$/D', $h8_plain )
	&& strtoupper( hash( 'sha256', 'HashKey=' . NW_KEY . '&' . $h8['form']['EncryptData_'] . '&HashIV=' . NW_IV ) ) === $h8['form']['HashData_'],
	'H8 the wallet refund sends the address, the outer fields, the JSON content and the hash of the manual (p.70-76)', [ $h8, $h8_plain ] );

/** 一張用藍新信用卡付清、收過款的訂單。 */
$paid_order = static function ( int $id ) use ( $seed, $number, $now ): void {
	$seed( $id, 'ys_ec_newebpay_credit', [ 'status' => 'processing', 'paid_at' => p_site( $now - 60 ), 'gateway_trade_no' => '26122218000000' . $id ], [ 'trade_no' => '26122218000000' . $id, 'paid_amount' => 1000 ] );
};
foreach ( [ 901 => [ '3', 100.0, 'CreditCard/Close', '100', 'a part of a captured payment' ], 902 => [ '0', 1000.0, 'CreditCard/Cancel', '1000', 'a whole payment that is not captured yet' ] ] as $id => [ $close, $amount, $endpoint, $amt, $what ] ) {
	$reset();
	$paid_order( $id );
	$GLOBALS['nw_http_response'] = $guarded( static fn ( string $url, array $args ): array => $reply( 200, str_contains( $url, 'QueryTradeInfo' )
		? $manual_result( [ 'Amt' => 1000, 'TradeNo' => '26122218000000' . $id, 'MerchantOrderNo' => $number( $id ), 'CloseStatus' => $close, 'CloseAmt' => '3' === $close ? '1000' : null, 'BackBalance' => '1000', 'CheckCode' => '' ] )
		: [ 'Status' => 'SUCCESS', 'Message' => '成功', 'Result' => [ 'MerchantID' => NW_MID, 'Amt' => (int) $amount, 'TradeNo' => '26122218000000' . $id, 'MerchantOrderNo' => $number( $id ) ] ] ) );
	$refund = ( new YSNewebpayCreditGateway() )->process_refund( $id, $amount, 'v1120', [ 'refund_request_id' => 'h3-' . $id ] );
	$calls  = $sent();
	$fields = [];
	parse_str( (string) $client->decrypt_trade_info( (string) ( $calls[1]['form']['PostData_'] ?? '' ) ), $fields );
	$check( true === $refund['success'] && 2 === count( $calls ) && str_ends_with( $calls[0]['url'], '/API/QueryTradeInfo' ) && str_ends_with( $calls[1]['url'], '/API/' . $endpoint )
		&& $amt === ( $fields['Amt'] ?? null ) && $number( $id ) === ( $fields['MerchantOrderNo'] ?? null ) && '1' === ( $fields['IndexType'] ?? null ) && ( '3' === $close ? '2' : null ) === ( $fields['CloseType'] ?? null ),
		"H3 refunding {$what} goes through ({$endpoint}) even though newebpay turns away the WordPress default identity", [ $refund, $calls, $fields ] );
}

// 被擋：HTTP 403 加一頁 HTML。
$reset();
$GLOBALS['nw_http_response'] = $reply( 403, "<html>\r\n<head><title>403 Forbidden</title></head>\r\n" . str_repeat( '<p>blocked</p>', 60 ) );
$h4     = ( new YSNewebpayClient() )->query_trade( 'YS903T1700000500', 1000 );
$h4_log = $logs( 'error' )[0] ?? [];
$h4_ctx = $h4_log[3] ?? [];
$check( false === $h4['success'] && true === ( $h4['indeterminate'] ?? null ) && 1 === count( $logs() ) && str_contains( (string) ( $h4_log[2] ?? '' ), 'query_trade' ) && 403 === ( $h4_ctx['http_status'] ?? null )
	&& 'YS903T1700000500' === ( $h4_ctx['merchant_order_no'] ?? null ) && str_starts_with( (string) ( $h4_ctx['raw_head'] ?? '' ), '<html>' ) && str_contains( (string) ( $h4_ctx['raw_head'] ?? '' ), '403 Forbidden' )
	&& 200 >= mb_strlen( (string) ( $h4_ctx['raw_head'] ?? '' ) ) && 1 !== preg_match( '/[\x00-\x1F]/', (string) ( $h4_ctx['raw_head'] ?? '' ) ),
	'H4 a query turned away by HTTP 403 leaves one error log with the status, the order number and the first 200 characters of the answer', [ $h4, $logs() ] );

// 遮罩：先遮再取前 200 字，跨過 200 字邊界的內容也不會露出半截。
$secret_body = 'card 4000221234561111 / 4000-2212-3456-1111 mail buyer.name@shop-mail.example buyer%40mail.example tel 0912345678 +886912345678 key ' . NW_KEY . ' iv ' . NW_IV . ' end';
$leaks       = [ '4000221234561111', '4000-2212-3456-1111', '34561111', 'buyer', 'mail.example', '0912345678', '912345678', NW_KEY, NW_IV, substr( NW_KEY, 0, 12 ), substr( NW_IV, 0, 8 ) ];
$shown       = [];
foreach ( [ 'blocked' => [ 502, $secret_body ], 'at the edge' => [ 502, str_repeat( 'x', 185 ) . ' ' . NW_KEY . ' 4000221234561111' ],
	'no Status' => [ 200, [ 'Result' => [ 'Card6No' => '400022', 'Card4No' => '1111', 'PayerAccount5Code' => '54321', 'Email' => 'buyer@mail.example', 'Phone' => '0912345678', 'PostData' => NW_KEY ] ] ],
	'refused' => [ 200, [ 'Status' => 'TRA10675', 'Message' => '金額不符 buyer@mail.example 4000221234561111' ] ] ] as $name => [ $code, $body ] ) {
	$reset();
	$GLOBALS['nw_http_response'] = $reply( $code, $body );
	( new YSNewebpayClient() )->refund_credit_card( 'YS904T1700000500', 1000 );
	( new YSNewebpayLogisticsClient() )->create_shipment( [ 'MerchantOrderNo' => 'YS904T1700000500' ] );
	$shown[ $name ] = $text( $logs() );
}
$found = [];
foreach ( $shown as $name => $line ) {
	foreach ( 'no Status' === $name ? array_merge( $leaks, [ '400022', '"1111', '1111"', '54321' ] ) : $leaks as $leak ) {
		if ( str_contains( $line, $leak ) ) {
			$found[] = $name . ': ' . $leak;
		}
	}
}
$check( [] === $found && str_contains( $shown['blocked'], '"raw_head"' ) && str_contains( $shown['blocked'], 'mail' ) && str_contains( $shown['no Status'], '"raw_head"' ) && str_contains( $shown['refused'], 'TRA10675' ),
	'H5 card numbers, mail addresses, phone numbers and the keys never reach the log, whole or cut in half', [ $found, $shown ] );

// 藍新明確回絕：錯誤代碼進日誌。查詢是例行動作，記一般等級；退款被拒記警告。
$reset();
$GLOBALS['nw_http_response'] = $reply( 200, [ 'Status' => 'TRA10021', 'Message' => '查無該筆交易', 'Result' => [] ] );
$h6_query  = ( new YSNewebpayClient() )->query_trade( 'YS905T1700000500', 1000 );
$h6_refund = ( new YSNewebpayClient() )->refund_credit_card( 'YS905T1700000500', 1000 );
$h6_logs   = $logs();
$check( [ false, false ] === [ $h6_query['success'], $h6_query['indeterminate'] ?? null ] && [ false, false ] === [ $h6_refund['success'], $h6_refund['indeterminate'] ?? null ] && 2 === count( $h6_logs )
	&& [ 'info', 'warning' ] === array_column( $h6_logs, 0 ) && [ 'TRA10021', 'TRA10021' ] === array_map( static fn ( array $e ): mixed => $e[3]['error_code'] ?? null, $h6_logs )
	&& [ 'YS905T1700000500', 'YS905T1700000500' ] === array_map( static fn ( array $e ): mixed => $e[3]['merchant_order_no'] ?? null, $h6_logs ) && [ 200, 200 ] === array_map( static fn ( array $e ): mixed => $e[3]['http_status'] ?? null, $h6_logs )
	&& str_contains( $text( $h6_logs ), '查無該筆交易' ),
	'H6 a query or a refund newebpay refuses leaves its error code, its message and the order number in the log', [ $h6_query, $h6_refund, $h6_logs ] );
$reset();
$GLOBALS['nw_http_response'] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
$h7 = ( new YSNewebpayClient() )->query_trade( 'YS906T1700000500', 1000 );
$check( true === ( $h7['indeterminate'] ?? null ) && 1 === count( $logs( 'error' ) ) && 'YS906T1700000500' === ( $logs( 'error' )[0][3]['merchant_order_no'] ?? null ) && str_contains( $text( $logs() ), 'timed out' ),
	'H7 a connection that never reached newebpay is logged with the order number and the reason', [ $h7, $logs() ] );

// 外掛自己給的說明是中文：退款沒有成功時店家會看到。
$said = [];
foreach ( [
	'no keys'  => [ new YSNewebpayClient( [ 'merchant_id' => '', 'hash_key' => '', 'hash_iv' => '' ] ), null, '藍新 API 設定尚未完成，沒有送出。請到藍新設定頁填寫商店代號、HashKey、HashIV。' ],
	'HTTP 502' => [ new YSNewebpayClient(), $reply( 502, 'Bad Gateway' ), '藍新沒有正常回覆（HTTP 502）' ],
	'no words' => [ new YSNewebpayClient(), $reply( 200, [ 'Status' => 'TRA10675' ] ), '藍新沒有說明原因（代碼 TRA10675）' ],
] as $name => [ $asks, $answer, $expected ] ) {
	$reset();
	$GLOBALS['nw_http_response'] = $answer;
	$message = $asks->query_trade( 'YS907T1700000500', 1000 )['message'];
	if ( $expected !== $message ) { $said[ $name ] = $message; }
}
$check( [] === $said, 'H9 without keys, without a proper answer or without a reason, the caller gets one Chinese sentence', $said );

// ── N：付款通知驗不過的原因 ──────────────────────────────────────────────────────────────────────────
$payload = [ 'Status' => 'SUCCESS', 'Message' => '授權成功', 'Result' => [ 'MerchantID' => NW_MID, 'Amt' => 1000, 'TradeNo' => '26122218000000911', 'MerchantOrderNo' => $number( 911 ), 'PaymentType' => 'CREDIT', 'PayTime' => '2026-12-22 19:01:08' ] ];
$good    = $post( $payload );
/** 密文換掉、雜湊照新的密文算對。 */
$signed_as = static fn ( string $info ): array => [ 'TradeInfo' => $info, 'TradeSha' => $client->generate_trade_sha( $info ) ] + $good;
$bad_pad   = bin2hex( (string) openssl_encrypt( str_repeat( 'a', 31 ) . chr( 0 ), 'AES-256-CBC', NW_KEY, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, NW_IV ) );
foreach ( [
	'missing TradeInfo'  => [ array_diff_key( $good, [ 'TradeInfo' => 1 ] ), '少欄位：TradeInfo' ],
	'missing TradeSha'   => [ [ 'TradeSha' => '' ] + $good, '少欄位：TradeSha' ],
	'missing both'       => [ [ 'Status' => 'SUCCESS' ], '少欄位：TradeInfo、TradeSha' ],
	'array TradeInfo'    => [ [ 'TradeInfo' => [ 'x' ] ] + $good, '少欄位：TradeInfo' ],
	'another hash'       => [ [ 'TradeSha' => str_repeat( 'A', 64 ) ] + $good, '雜湊不同（TradeSha）' ],
	'another shop'       => [ [ 'TradeSha' => str_repeat( 'A', 64 ), 'MerchantID' => 'MS999999999' ] + $good, '商店代號' ],
	'broken padding'     => [ $signed_as( $bad_pad ), '解密失敗（TradeInfo）' ],
	'nothing inside'     => [ $signed_as( $encrypt( '   ' ) ), '內容看不懂' ],
	'another CheckCode'  => [ $post( [ 'Result' => $payload['Result'] + [ 'CheckCode' => str_repeat( 'B', 64 ) ] ] + $payload ), '檢查碼不同（CheckCode）' ],
] as $name => [ $params, $reason ] ) {
	$reset();
	$seed( 911, 'ys_ec_newebpay_credit' );
	$row    = O::$rows[911];
	$status = $notify( $params );
	$lines  = array_values( array_filter( $logs(), static fn ( array $entry ): bool => 'Notify verification failed' === $entry[2] ) );
	$check( 400 === $status && $row === O::$rows[911] && 1 === count( $lines ) && str_contains( (string) ( $lines[0][3]['reason'] ?? '' ), $reason )
		&& ! str_contains( $text( $logs() ), NW_KEY ) && ! str_contains( $text( $logs() ), NW_IV ) && ! str_contains( $text( $logs() ), substr( $good['TradeInfo'], 0, 40 ) ),
		"N {$name}: the notice is refused and the log says why ({$reason})", [ $status, $logs() ] );
}
$reset();
$seed( 911, 'ys_ec_newebpay_credit' );
$check( 200 === $notify( $good ) && 'processing' === O::$rows[911]['status'] && [] === array_filter( $logs(), static fn ( array $entry ): bool => str_contains( $entry[2], 'verification failed' ) ),
	'N the same notice untouched is accepted and leaves no such line', [ O::$rows[911]['status'], $logs() ] );

// ── R：回到本站 ─────────────────────────────────────────────────────────────────────────────────────
$return_url = 'https://shop.example/wp-json/ys-ecommerce/v1/newebpay/return';
$link       = static fn ( int $id ): array => [ 'order' => (string) $id, 'key' => O::generate_order_key( $id, 'P' . $id ) ];
/** 付款表單送給藍新的網址。 */
$form_of = static function ( int $id, string $short, string $gateway ) use ( $now, $client ): array {
	$attempt = [ 'id' => '', 'generation' => 1, 'nonce' => str_repeat( 'c', 32 ), 'provider' => 'newebpay', 'gateway_id' => $gateway, 'started_at' => p_site( $now ) ];
	$made    = Dispatch::make( $id, $attempt, $gateway );
	p_seed( $id, [ 'ys_payment_attempt' => $attempt, 'ys_payment_dispatch' => $made['record'] ], [ 'payment_method' => $gateway, 'gateway_id' => $gateway, 'gateway_trade_no' => '' ] );
	$class  = 'YangSheep\\YSCartNewebpay\\Gateway\\Newebpay\\YSNewebpay' . $short . 'Gateway';
	$result = Dispatch::with_context( $made['token'], $id, $made['operation_key'], static fn (): array => ( new $class() )->process_payment( $id ) );
	$fields = [];
	parse_str( (string) $client->decrypt_trade_info( (string) ( $result['form_data']['fields']['TradeInfo'] ?? '' ) ), $fields );
	return $fields;
};
$reset();
$r1_card = $form_of( 921, 'Credit', 'ys_ec_newebpay_credit' );
$r1_atm  = $form_of( 922, 'Atm', 'ys_ec_newebpay_atm' );
$check( $return_url . '?' . http_build_query( $link( 921 ) ) === ( $r1_card['ReturnURL'] ?? null ) && $return_url . '?' . http_build_query( $link( 922 ) ) === ( $r1_atm['ReturnURL'] ?? null )
	&& $r1_atm['ReturnURL'] === ( $r1_atm['CustomerURL'] ?? null ) && 'https://shop.example/wp-json/ys-ecommerce/v1/newebpay/notify' === ( $r1_card['NotifyURL'] ?? null )
	&& strlen( $r1_card['ReturnURL'] ) <= 200 && $thankyou( 921 ) === ( $r1_card['ClientBackURL'] ?? null ),
	'R1 the return address carries the order and its key (the same pair as the thank-you page); the notify address does not', [ $r1_card, $r1_atm ] );
$r2_long = [];
foreach ( [ 'long' => 'https://' . str_repeat( 'a', 63 ) . '.' . str_repeat( 'b', 63 ) . '.example/wp-json/', 'plain' => 'https://shop.example/?rest_route=/' ] as $name => $root ) {
	$GLOBALS['nw_rest_root'] = $root;
	$form                    = $form_of( 'long' === $name ? 923 : 924, 'Atm', 'ys_ec_newebpay_atm' );
	$r2_long[ $name ]        = [ $form['ReturnURL'] ?? null, $form['CustomerURL'] ?? null ];
	$r2_root[ $name ]        = $root . 'ys-ecommerce/v1/newebpay/return';
}
unset( $GLOBALS['nw_rest_root'] );
$check( [ $r2_root['long'], $r2_root['long'] ] === $r2_long['long'] && strlen( $r2_root['long'] ) <= 200
	&& [ $r2_root['plain'] . '&' . http_build_query( $link( 924 ) ), $r2_root['plain'] . '&' . http_build_query( $link( 924 ) ) ] === $r2_long['plain'],
	'R2 an address that would pass the 200 characters of the manual (p.30) goes out without the pair; a site without pretty links keeps its own query', $r2_long );

// 認不出內容：帶著正確的訂單編號與 key，回到那張單；不入帳、不改狀態、不發登入用的憑證。
foreach ( [
	'unreadable'  => [ 'Status' => 'SUCCESS', 'MerchantID' => NW_MID, 'TradeInfo' => 'zz', 'TradeSha' => 'zz' ],
	'broken'      => $signed_as( $bad_pad ),
	'empty'       => [],
	'plain paid'  => [ 'Status' => 'SUCCESS', 'MerchantOrderNo' => $number( 931 ), 'Amt' => '1000', 'TradeNo' => 'FAKE', 'PayTime' => '2026-12-22 19:01:08' ],
	'other order' => $post( [ 'Result' => [ 'MerchantOrderNo' => 'YS999999T1700000500' ] + $payload['Result'] ] + $payload ),
] as $name => $params ) {
	$reset();
	$seed( 931, 'ys_ec_newebpay_credit' );
	$row = O::$rows[931];
	$url = $return( $params + $link( 931 ) );
	$check( $thankyou( 931 ) === $url && $row === O::$rows[931] && 0 === $moves( 931 ) && [] === O::$tks && [] === $hooks && [] === Admin::$events,
		"R3 {$name} content with the pair of this order: the customer lands on this order and nothing about it changes", [ $url, O::$tks, $moves( 931 ), $logs() ] );
}
$check( [ 'Return verification failed' ] === array_values( array_unique( array_map( static function ( array $params ) use ( $reset, $seed, $return, $link, $logs ): string {
	$reset();
	$seed( 931, 'ys_ec_newebpay_credit' );
	$return( $params + $link( 931 ) );
	$last = $logs( 'warning' );
	return 1 === count( $last ) && '' !== (string) ( $last[0][3]['reason'] ?? '' ) ? $last[0][2] : 'none';
}, [ [ 'TradeInfo' => 'zz', 'TradeSha' => 'zz' ], $signed_as( $bad_pad ) ] ) ) ), 'R4 the log says why the content could not be read', $logs() );
$r5 = [];
foreach ( [
	'wrong key'     => [ 'key' => str_repeat( '0', 32 ) ],
	'key of other'  => [ 'key' => $link( 932 )['key'] ],
	'empty key'     => [ 'key' => '' ],
	'array key'     => [ 'key' => [ $link( 931 )['key'] ] ],
	'array order'   => [ 'order' => [ '931' ] ],
	'signed order'  => [ 'order' => '-931' ],
	'padded order'  => [ 'order' => '931 ' ],
	'unknown order' => [ 'order' => '939' ],
] as $name => $change ) {
	$reset();
	$seed( 931, 'ys_ec_newebpay_credit' );
	$seed( 932, 'ys_ec_newebpay_credit' );
	$r5[ $name ] = $return( $change + $link( 931 ) );
}
$reset();
$seed( 931, 'ys_ec_newebpay_credit' );
$r5['only the number'] = $return( [ 'order' => '931' ] );
$r5['nothing']         = $return( [] );
$check( [ 'https://shop.example/cart/' ] === array_values( array_unique( $r5 ) ) && [] === O::$tks, 'R5 without the matching key the customer goes to the cart as before; the order number alone opens nothing', $r5 );
$reset();
$seed( 931, 'ys_ec_newebpay_credit' );
$seed( 933, 'ys_ec_newebpay_credit' );
$r6_row = O::$rows[933];
$r6     = $return( $post( [ 'Status' => 'MPG03009', 'Message' => '交易失敗', 'Result' => [ 'MerchantID' => NW_MID, 'MerchantOrderNo' => $number( 931 ), 'Amt' => 1000, 'PaymentType' => 'CREDIT', 'TradeNo' => '26122218000000931', 'Auth' => '930637', 'RespondCode' => '05', 'Card6No' => '431195', 'Card4No' => '2222' ] ] ) + $link( 933 ) );
$check( $thankyou( 931 ) === $r6 && 'failed' === O::$rows[931]['status'] && null === O::$rows[931]['paid_at'] && $r6_row === O::$rows[933] && [ 931 ] === O::$tks,
	'R6 a declined card newebpay names itself: that order fails and is the one shown, whatever the address carried', [ $r6, O::$rows[931]['status'], O::$tks ] );
$failed = p_detail_of( 931 );
$notes  = array_column( (array) ( $failed['notes'] ?? [] ), 'note' );
$check( in_array( '藍新通知付款沒有成功：交易失敗（MPG03009）。', $notes, true ) && [] === preg_grep( '/NewebPay|payment failed/i', $notes ), 'R7 the order log says in Chinese what newebpay answered to the declined card', $notes );
$check( '' === (string) ( $failed['auth_code'] ?? '' ) && '2222' === ( $failed['card_4no'] ?? null ) && '26122218000000931' === ( $failed['trade_no'] ?? null ), 'R8 a declined card has no authorization code to show; the card and the trade number stay', $failed );
$return( $post( [ 'Status' => 'SUCCESS', 'Message' => '授權成功', 'Result' => [ 'MerchantID' => NW_MID, 'MerchantOrderNo' => $number( 933 ), 'Amt' => 1000, 'PaymentType' => 'CREDIT', 'TradeNo' => '26122218000000933', 'Auth' => '930637', 'PayTime' => '2026-12-22 19:01:08', 'RespondCode' => '00', 'Card6No' => '431195', 'Card4No' => '2222' ] ] ) );
$check( 'processing' === O::$rows[933]['status'] && '930637' === ( p_detail_of( 933 )['auth_code'] ?? null ), 'R9 a paid card keeps its authorization code', p_detail_of( 933 ) );
$said = [];
foreach ( [
	'nothing said'  => [ '', '藍新通知付款沒有成功（MPG03009）。' ],
	'long and odd'  => [ "卡號 4311-9522-2222-2222\n<b>" . str_repeat( '長', 200 ), null ],
] as $name => [ $message, $expected ] ) {
	$reset();
	$seed( 931, 'ys_ec_newebpay_credit' );
	$return( $post( [ 'Status' => 'MPG03009', 'Message' => $message, 'Result' => [ 'MerchantID' => NW_MID, 'MerchantOrderNo' => $number( 931 ), 'Amt' => 1000, 'PaymentType' => 'CREDIT' ] ] ) );
	$line = array_values( preg_grep( '/^藍新通知付款沒有成功/u', array_column( (array) ( p_detail_of( 931 )['notes'] ?? [] ), 'note' ) ) )[0] ?? '';
	if ( null === $expected ? ( '' === $line || str_contains( $line, '4311' ) || 1 === preg_match( '/[\x00-\x1F<>]/', $line ) || mb_strlen( $line ) > 120 || ! str_ends_with( $line, '（MPG03009）。' ) ) : $expected !== $line ) { $said[ $name ] = $line; }
}
$check( [] === $said, 'R10 the line stays short and carries no card number, control characters or tags', $said );

// ── L：物流 ─────────────────────────────────────────────────────────────────────────────────────────
$reset();
$GLOBALS['nw_http_response'] = $guarded( static fn (): array => $reply( 200, [ 'Status' => 'SUCCESS', 'Message' => '建立成功', 'Result' => [ 'LgsNo' => 'LGS1' ] ] ) );
$l1 = ( new YSNewebpayLogisticsClient() )->create_shipment( [ 'MerchantOrderNo' => 'YS941T1700000500' ] );
$check( true === $l1['success'] && [] === $logs(), 'L1 creating a shipment goes through where the WordPress default identity is turned away', [ $l1, $logs() ] );
$reset();
$GLOBALS['nw_http_response'] = $reply( 403, '<html><head><title>403 Forbidden</title></head></html>' );
$l2     = ( new YSNewebpayLogisticsClient() )->create_shipment( [ 'MerchantOrderNo' => 'YS941T1700000500' ] );
$l2_log = $logs( 'error' )[0] ?? [];
$check( [ 'success' => false, 'data' => null, 'message' => '藍新沒有正常回覆（HTTP 403）', 'status' => 'FAILED', 'http_status' => 403 ] === array_diff_key( $l2, [ 'raw' => 1 ] )
	&& 1 === count( $logs() ) && 'newebpay_logistics' === ( $l2_log[1] ?? null ) && str_contains( (string) ( $l2_log[2] ?? '' ), 'createShipment' ) && 403 === ( $l2_log[3]['http_status'] ?? null )
	&& 'YS941T1700000500' === ( $l2_log[3]['merchant_order_no'] ?? null ) && str_contains( (string) ( $l2_log[3]['raw_head'] ?? '' ), '403 Forbidden' ),
	'L2 a logistics call turned away leaves one error log; the caller gets back what it got before, and the HTTP status', [ $l2, $logs() ] );

// ── M：付款對帳查不到結果 ────────────────────────────────────────────────────────────────────────────
$events = static fn ( int $id ): array => array_values( array_filter( Admin::$events, static fn ( array $e ): bool => $id === $e[0] && 'newebpay_query_failed' === $e[1] ) );
foreach ( [
	951 => [ $reply( 403, '<html>403 Forbidden</html>' ), 'HTTP 403' ],
	952 => [ $reply( 200, [ 'Status' => 'TRA10021', 'Message' => '查無該筆交易', 'Result' => [] ] ), '查無該筆交易（TRA10021）' ],
	953 => [ new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), '連線' ],
	954 => [ $reply( 200, 'maintenance' ), '看不懂' ],
] as $id => [ $answer, $why ] ) {
	$reset();
	$seed( $id, 'ys_ec_newebpay_atm' );
	$row                         = O::$rows[ $id ];
	$GLOBALS['nw_http_response'] = $answer;
	$first   = ( new Reconciler() )->reconcile( O::find( $id ) );
	$second  = ( new Reconciler() )->reconcile( O::find( $id ) );
	$message = (string) ( $events( $id )[0][2]['message'] ?? '' );
	$check( [ Reconciled::ACTION_ERROR, Reconciled::ACTION_ERROR ] === [ $first->get_action(), $second->get_action() ] && $row === O::$rows[ $id ] && 1 === count( $events( $id ) )
		&& str_contains( $message, $why ) && str_contains( $message, $number( $id ) ) && ! str_contains( $message, '<html>' ) && 'system' === ( $events( $id )[0][2]['actor'] ?? null ),
		"M {$id}: the order log says once why newebpay gave no answer ({$why}); the order itself is untouched", [ $first->get_action(), $events( $id ) ] );
}
$reset();
$seed( 955, 'ys_ec_newebpay_atm' );
$GLOBALS['nw_http_response'] = $reply( 403, '<html>403 Forbidden</html>' );
( new Reconciler() )->reconcile( O::find( 955 ) );
$GLOBALS['nw_http_response'] = $reply( 200, [ 'Status' => 'TRA10021', 'Message' => '查無該筆交易', 'Result' => [] ] );
( new Reconciler() )->reconcile( O::find( 955 ) );
$check( 2 === count( $events( 955 ) ), 'M 955: another reason is a line of its own', $events( 955 ) );
$reset();
$seed( 956, 'ys_ec_newebpay_atm' );
$GLOBALS['nw_http_response'] = $reply( 200, $manual_result( [ 'Amt' => 1000, 'TradeNo' => '26122218000000956', 'MerchantOrderNo' => $number( 956 ), 'TradeStatus' => '1', 'PaymentType' => 'VACC' ] ) );
$m_paid = ( new Reconciler() )->reconcile( O::find( 956 ) );
$check( Reconciled::ACTION_PAID === $m_paid->get_action() && '向藍新查詢：已付款。' === $m_paid->get_message() && [] === Admin::$events, 'M 956: an answered query writes no such line', [ $m_paid->get_action(), Admin::$events ] );
$asked = static function ( int $id, string $gateway, array $result ) use ( $reset, $seed, $reply, $manual_result, $number ): array {
	$reset();
	$seed( $id, $gateway, [ 'gateway_trade_no' => '' ] );
	$GLOBALS['nw_http_response'] = $reply( 200, $manual_result( $result + [ 'Amt' => 1000, 'TradeNo' => '26122218000000' . $id, 'MerchantOrderNo' => $number( $id ) ] ) );
	$answer = ( new Reconciler() )->reconcile( O::find( $id ) );
	return [ $answer->get_action(), $answer->get_detail()?->to_array() ?? [] ];
};
[ $m_card, $m_card_detail ]       = $asked( 957, 'ys_ec_newebpay_credit', [ 'TradeStatus' => '1' ] );
[ $m_declined, $m_declined_detail ] = $asked( 958, 'ys_ec_newebpay_credit', [ 'TradeStatus' => '2' ] );
[ , $m_barcode_detail ]           = $asked( 959, 'ys_ec_newebpay_barcode', [ 'TradeStatus' => '0', 'PaymentType' => 'BARCODE' ] );
$check( Reconciled::ACTION_PAID === $m_card && '115468' === ( $m_card_detail['auth_code'] ?? null ) && Reconciled::ACTION_FAILED === $m_declined && '' === (string) ( $m_declined_detail['auth_code'] ?? '' ) && '1111' === ( $m_declined_detail['card_4no'] ?? null )
	&& ! in_array( $m_barcode_detail['payment_type'] ?? '', [ '', 'cvs_code' ], true ), 'M 957-959: a query follows the same rules: the authorization code only with a payment, and a barcode is not a CVS code', [ $m_card, $m_card_detail, $m_declined, $m_declined_detail, $m_barcode_detail ] );

echo "SUMMARY pass={$pass} fail={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
