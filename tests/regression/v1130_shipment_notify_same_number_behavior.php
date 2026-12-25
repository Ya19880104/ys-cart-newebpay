<?php
/**
 * 1.1.3：先付款的藍新超商取貨，重新建立時送的是同一個商店訂單編號，同一個編號可以有好幾張物流單。貨態通知要寫在沒有取消的那一張。
 * 這種物流單，藍新記的通知網址是付款時給的那一個，物流通知會送到付款通知的路由。
 *
 *   N1 先認沒有取消的那一張；取消的那張不動。通知沒有藍新交易編號、物流單號是「-」也一樣（藍新剛建好時就是這樣）。
 *   N2 「-」不蓋掉已經有的物流單號；重新取過號的新號碼照樣寫進去。
 *   N3 物流單號是先前取消那張的、或藍新交易編號不是這一張的：不套用。
 *   N4 沒有取消的有兩張：撞號，不套用。全部取消：照「物流單已取消」留紀錄，不推進。
 *   N6 物流單號寫進物流單時，訂單上的一起改（顧客看的是訂單上的）；店家自己填過的號碼不動；訂單寫不進去時回 500，重送補上。
 *   N5 付款通知的路由收到物流通知：照物流通知處理；簽章不對回 400；付款通知不會走到物流這邊。
 *
 * 用法：php -n … tests/regression/v1130_shipment_notify_same_number_behavior.php [--root=<外掛根>] [--core=<YS CART 根>] [--mode=stub|core]
 */

declare( strict_types = 1 );

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	/** 付款用戶端替身：設定沒填。付款通知走到這裡就回 503，表示沒有交給物流。 */
	final class YSNewebpayClient {
		public static int $asked = 0;
		public function is_configured(): bool { ++self::$asked; return false; }
	}
}

namespace {
	use YangSheep\YSCartNewebpay\Api\YSNewebpayCallbackController as PaymentRoute;
	use YangSheep\YSCartNewebpay\Api\YSNewebpayShippingNotifyController as ShippingRoute;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayClient;

	require dirname( __DIR__ ) . '/Support/shipping-notify-fixture.php';
	require_once $GLOBALS['ship_plugin_root'] . '/src/Api/YSNewebpayCallbackController.php';

	$mode  = $GLOBALS['ship_mode'];
	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail, $mode ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . "({$mode}) {$label}" . ( $ok ? '' : ' ' . json_encode( $diag, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR ) ) . "\n";
	};

	$label = static fn ( int $id, array $more = [] ): array => $more + [
		'id' => $id, 'order_id' => 7, 'provider' => 'newebpay', 'shipping_method' => 'ys_ec_newebpay_ship_711_c2c', 'merchant_trade_no' => 'EC1S1', 'provider_trade_no' => 'NWB7001',
		'tracking_number' => '', 'status' => 'created', 'status_code' => '', 'is_cancelled' => 0, 'status_detail' => null, 'status_updated_at' => null, 'updated_at' => '2026-12-23 09:00:00',
	];
	$gone  = [ 'is_cancelled' => 1, 'status' => 'cancelled' ];
	/** $current 是能寫的那一張（id 3），$others 是同一個編號的其他張；$notice 改通知的欄位，null 就是沒有那一欄；$on_order 是訂單上的物流單號。 */
	$boot  = static function ( array $current, array $others, array $notice = [], ?string $on_order = '' ) use ( $label ): WP_REST_Request {
		$GLOBALS['wpdb'] = new ShipWpdb();
		foreach ( [ 'valid' => true, 'order_missing' => false, 'label_writes' => 0, 'order_writes' => 0, 'number_writes' => 0, 'number_write_failures' => 0, 'verify_calls' => 0, 'hooks' => [], 'logs' => [], 'blocked_events' => [], 'callback_authority' => 'current', 'active_label_id' => 0 ] as $name => $value ) {
			ShipFixture::$$name = $value;
		}
		ShipFixture::new_request();
		ShipFixture::$label        = $label( 3, $current );
		ShipFixture::$other_labels = $others;
		ShipFixture::$order        = [
			'id' => 7, 'shipping_status' => 'preparing', 'shipping_status_detail' => '{}', 'shipping_provider' => 'newebpay', 'shipping_method_id' => 'ys_ec_newebpay_ship_711_c2c', 'cvs_store_id' => 'S1', 'tracking_number' => $on_order,
		];
		ShipFixture::$decoded = array_filter( $notice + [
			'MerchantOrderNo' => 'EC1S1', 'RetId' => '4', 'RetString' => '廠商出貨', 'EventTime' => '2026-12-23 10:00:00', 'LgsNo' => '-', 'TradeType' => '3', 'LgsType' => 'C2C', 'ShipType' => '1',
		], static fn ( mixed $value ): bool => null !== $value );
		return new WP_REST_Request( '', [ 'UID_' => 'MS1', 'EncryptData_' => 'enc', 'HashData_' => 'hash' ] );
	};
	$applied  = static fn (): bool => 'in_transit' === ShipFixture::$order['shipping_status'] && '4' === ShipFixture::$label['status_code'] && 1 === ShipFixture::$label_writes && 1 === count( ShipFixture::$hooks );
	$untouched = static fn (): bool => 'preparing' === ShipFixture::$order['shipping_status'] && 0 === ShipFixture::$label_writes && 0 === ShipFixture::$order_writes && [] === ShipFixture::$hooks;
	$diag     = static fn ( mixed $r = null ): array => [ $r instanceof WP_REST_Response ? [ $r->get_status(), $r->get_data() ] : $r, ShipFixture::$label, ShipFixture::$order, ShipFixture::$logs, ShipFixture::blocked_kinds() ];

	// ---- N1
	$r = ShippingRoute::handle_notify( $boot( [], [ $label( 2, $gone ) ] ) );
	$check( 200 === $r->get_status() && $applied() && '' === ShipFixture::$label['tracking_number'], 'N1 取消後重新建立（接回同一張）：通知寫在沒有取消的那一張，「-」不當成物流單號', $diag( $r ) );
	$r = ShippingRoute::handle_notify( $boot( [], [ $label( 2, $gone ), $label( 1, $gone ) ], [ 'TradeNo' => 'NWB7001', 'LgsNo' => 'D2662639' ] ) );
	$check( 200 === $r->get_status() && $applied() && 'D2662639' === ShipFixture::$label['tracking_number'], 'N1 先前取消過兩張：一樣認得，物流單號寫進去', $diag( $r ) );

	// ---- N2
	$r = ShippingRoute::handle_notify( $boot( [ 'tracking_number' => 'D2662639' ], [] ) );
	$check( 200 === $r->get_status() && $applied() && 'D2662639' === ShipFixture::$label['tracking_number'], 'N2 已經有物流單號，通知帶「-」：不蓋掉', $diag( $r ) );
	$r = ShippingRoute::handle_notify( $boot( [ 'tracking_number' => 'D2662639' ], [], [ 'LgsNo' => 'D9999999' ] ) );
	$check( 200 === $r->get_status() && $applied() && 'D9999999' === ShipFixture::$label['tracking_number'], 'N2 在藍新重新取過號：新的物流單號寫進去', $diag( $r ) );

	// ---- N3
	$r = ShippingRoute::handle_notify( $boot( [ 'tracking_number' => 'D2222222' ], [ $label( 2, $gone + [ 'tracking_number' => 'D1111111' ] ) ], [ 'LgsNo' => 'D1111111' ] ) );
	$check( 200 === $r->get_status() && $untouched() && 1 === ShipFixture::plugin_logs( 'error', '綁定不符' ), 'N3 通知的物流單號是先前取消的那張的：不套用、記錯誤', $diag( $r ) );
	$r = ShippingRoute::handle_notify( $boot( [ 'provider_trade_no' => 'NWB7002' ], [ $label( 2, $gone ) ], [ 'TradeNo' => 'NWB7001' ] ) );
	$check( 200 === $r->get_status() && $untouched() && 1 === ShipFixture::plugin_logs( 'error', '綁定不符' ), 'N3 通知的藍新交易編號不是這一張的：不套用、記錯誤', $diag( $r ) );

	// ---- N4
	$r = ShippingRoute::handle_notify( $boot( [], [ $label( 2 ) ] ) );
	$check( 200 === $r->get_status() && $untouched() && 1 === ShipFixture::plugin_logs( 'error', '撞號' ), 'N4 沒有取消的有兩張：不套用、記撞號', $diag( $r ) );
	$request = $boot( $gone, [ $label( 2, $gone ) ] );
	ShipFixture::$callback_authority = 'stale'; // YS CART 對已取消的物流單回的就是 stale。
	$r = ShippingRoute::handle_notify( $request );
	$check( 200 === $r->get_status() && $untouched() && [ 'stale_label' ] === ShipFixture::blocked_kinds(), 'N4 全部取消：不推進，照物流單已取消留紀錄', $diag( $r ) );

	// ---- N6
	$numbers = static fn (): array => [ ShipFixture::$label['tracking_number'], ShipFixture::$order['tracking_number'], ShipFixture::$number_writes ];
	foreach ( [
		'建立時給的是列印編號，之後換成物流單號：訂單一起改' => [ 'D26626391167', 'D26626391167', [ 'D2662639', 'D2662639', 1 ] ],
		'訂單上還沒有號碼：補上'                             => [ '', '', [ 'D2662639', 'D2662639', 1 ] ],
		'訂單上是空值（NULL）：補上'                         => [ '', null, [ 'D2662639', 'D2662639', 1 ] ],
		'訂單上已經是同一個：不多寫一次'                     => [ 'D2662639', 'D2662639', [ 'D2662639', 'D2662639', 0 ] ],
		'訂單上是店家自己填的別的號碼：不動'                 => [ 'D26626391167', 'MANUAL01', [ 'D2662639', 'MANUAL01', 0 ] ],
	] as $case => [ $on_label, $on_order, $expected ] ) {
		$r = ShippingRoute::handle_notify( $boot( [ 'tracking_number' => $on_label ], [], [ 'LgsNo' => 'D2662639' ], $on_order ) );
		$check( 200 === $r->get_status() && $applied() && $expected === $numbers(), 'N6 ' . $case, $diag( $r ) );
	}
	$r = ShippingRoute::handle_notify( $boot( [ 'tracking_number' => 'D26626391167' ], [], [], 'D26626391167' ) );
	$check( 200 === $r->get_status() && $applied() && [ 'D26626391167', 'D26626391167', 0 ] === $numbers(), 'N6 通知帶「-」：物流單和訂單的號碼都不動', $diag( $r ) );
	$request = $boot( [ 'tracking_number' => 'D26626391167' ], [], [ 'LgsNo' => 'D2662639' ], 'D26626391167' );
	ShipFixture::$number_write_failures = 1;
	$r = ShippingRoute::handle_notify( $request );
	$check( 500 === $r->get_status() && 0 === ShipFixture::$label_writes && [ 'D26626391167', 'D26626391167', 0 ] === $numbers(), 'N6 訂單寫不進去：回 500 讓藍新重送，這份通知不記成處理完', $diag( $r ) );
	$r = ShippingRoute::handle_notify( $request );
	$check( 200 === $r->get_status() && [ 'D2662639', 'D2662639', 1 ] === $numbers() && 1 === count( ShipFixture::$hooks ), 'N6 重送：物流單和訂單都補上，不重複推進', $diag( $r ) );

	// ---- N5
	$r = PaymentRoute::handle_notify( $boot( [], [ $label( 2, $gone ) ] ) );
	$check( 200 === $r->get_status() && $applied() && 1 === ShipFixture::$verify_calls && 0 === YSNewebpayClient::$asked, 'N5 付款通知的路由收到物流通知：照物流通知處理', $diag( $r ) );
	$request = $boot( [], [] );
	ShipFixture::$valid = false;
	$r = PaymentRoute::handle_notify( $request );
	$check( 400 === $r->get_status() && $untouched(), 'N5 付款通知的路由收到物流通知、簽章不對：400，什麼都不寫', $diag( $r ) );
	$request = $boot( [], [] );
	$request->params['TradeInfo'] = 'payment';
	$r = PaymentRoute::handle_notify( $request );
	$check( 503 === $r->get_status() && $untouched() && 0 === ShipFixture::$verify_calls && 1 === YSNewebpayClient::$asked, 'N5 付款通知（有 TradeInfo）不會走到物流', $diag( $r ) );

	echo "RESULT pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
