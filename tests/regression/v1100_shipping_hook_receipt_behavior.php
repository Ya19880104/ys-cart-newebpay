<?php
/**
 * Shipping hook confirmation at the NewebPay notify entry point.
 *
 * Run with --mode=core --core=<source export>, or --mode=legacy.
 */
declare( strict_types=1 );

require dirname( __DIR__ ) . '/Support/shipping-notify-fixture.php';

use YangSheep\YSCartNewebpay\Api\YSNewebpayShippingNotifyController as Notify;

$fail = 0;
$checks = 0;
$check = static function ( string $name, bool $ok ) use ( &$checks, &$fail ): void {
	++$checks;
	$fail += (int) ! $ok;
	echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $name . PHP_EOL;
};
$boot = static function (): WP_REST_Request {
	global $wpdb;
	$wpdb = new ShipWpdb();
	ShipFixture::$order_cache = [];
	ShipFixture::$on_order_find = null;
	ShipFixture::$on_hook = null;
	ShipFixture::$order_find_errors = 0;
	ShipFixture::$label_write_failures = 0;
	ShipFixture::$hooks = ShipFixture::$logs = ShipFixture::$blocked_events = [];
	ShipFixture::$label_writes = ShipFixture::$order_writes = 0;
	ShipFixture::$label = [
		'id' => 3, 'order_id' => 7, 'provider' => 'newebpay', 'shipping_method' => 'ys_ec_newebpay_ship_711_c2c',
		'merchant_trade_no' => 'YS7G1', 'provider_trade_no' => 'NWB7001', 'tracking_number' => null,
		'status' => '1', 'status_code' => '1', 'is_cancelled' => 0, 'status_detail' => '{}',
	];
	ShipFixture::$order = [
		'id' => 7, 'shipping_status' => 'preparing', 'shipping_status_detail' => '{}',
		'shipping_provider' => 'newebpay', 'shipping_method_id' => 'ys_ec_newebpay_ship_711_c2c', 'cvs_store_id' => 'S1',
	];
	ShipFixture::$decoded = [
		'MerchantOrderNo' => 'YS7G1', 'TradeNo' => 'NWB7001', 'RetId' => '4',
		'EventTime' => '2026-11-21 10:00:00', 'LgsNo' => 'LGS-1',
	];
	return new WP_REST_Request( '', [ 'UID_' => 'MS1', 'EncryptData_' => 'fixture', 'HashData_' => 'fixture' ] );
};
$send = static function ( WP_REST_Request $request ): int {
	ShipFixture::new_request();
	return Notify::handle_notify( $request )->get_status();
};
$marked = static fn(): bool => [] !== ( ShipFixture::label_detail()['processed_events'] ?? [] );
$history_state = static fn(): string => (string) ( ShipFixture::order_history()[0]['hook_state'] ?? '' );
$unavailable = static function (): void {
	if ( 0 === ShipFixture::$serialization_depth && [] !== ShipFixture::order_history() ) {
		ShipFixture::$on_order_find = null;
		ShipFixture::$order_find_errors = 1;
	}
};

if ( 'legacy' === $GLOBALS['ship_mode'] ) {
	$request = $boot();
	$check( 'legacy without shipping authority keeps its safe compatibility ACK', 200 === $send( $request )
		&& 0 === ShipFixture::$label_writes && 0 === ShipFixture::$order_writes && [] === ShipFixture::$hooks && ! $marked() );
} elseif ( $GLOBALS['ship_core_cas'] ) {
	$request = $boot();
	ShipFixture::$on_order_find = $unavailable;
	$code = $send( $request );
	$check( 'publish read failure is retriable and logged before any label CAS', 500 === $code && ! $marked()
		&& 0 === ShipFixture::$label_writes && [] === ShipFixture::$hooks && 'pending' === $history_state()
		&& 1 === ShipFixture::plugin_logs( 'error' ) );
	$check( 'published retry is marked only after dispatch outside the serialization', 200 === $send( $request )
		&& $marked() && 1 === ShipFixture::$label_writes && 1 === count( ShipFixture::$hooks )
		&& 1 === ShipFixture::$order_writes && 'published' === $history_state() );

	// 核心契約：轉換落盤後 listener 的例外只是提醒，不回滾也不要求物流商重送。自動路徑一般發布，Core 照樣標 published。
	$request = $boot();
	ShipFixture::$on_hook = static function (): void { throw new RuntimeException( 'fixture hook listener interrupted dispatch' ); };
	$code = $send( $request );
	$check( 'listener exception is advisory: Core marks published, marker is written and the notify is acknowledged', 200 === $code && $marked()
		&& 1 === ShipFixture::$label_writes && 1 === count( ShipFixture::$hooks ) && 1 === ShipFixture::$order_writes
		&& 'published' === $history_state() && 0 === ShipFixture::plugin_logs( 'error' ) );
	$check( 'resend after a listener exception neither dispatches again nor rewrites the label', 200 === $send( $request )
		&& $marked() && 1 === count( ShipFixture::$hooks ) && 1 === ShipFixture::$label_writes && 1 === ShipFixture::$order_writes
		&& 'published' === $history_state() );

	// listener 每次派發都丟例外，同一份通知送三次。
	$request = $boot();
	$always = null;
	$always = static function () use ( &$always ): void {
		ShipFixture::$on_hook = $always; // 夾具派發前會清掉掛鉤；重新掛上，讓每一次派發都丟例外。
		throw new RuntimeException( 'fixture listener fails on every dispatch' );
	};
	ShipFixture::$on_hook = $always;
	$codes = [ $send( $request ), $send( $request ), $send( $request ) ];
	ShipFixture::$on_hook = null;
	$check( 'listener failing on every dispatch: three deliveries all 200, hook dispatched exactly once, marker written once',
		[ 200, 200, 200 ] === $codes && 1 === count( ShipFixture::$hooks ) && $marked() && 1 === ShipFixture::$label_writes
		&& 1 === ShipFixture::$order_writes && 'published' === $history_state() );

	$request = $boot();
	ShipFixture::$label_write_failures = 1;
	$code = $send( $request );
	$check( 'published order is not enough to ACK a failed label CAS', 500 === $code && ! $marked()
		&& 'published' === $history_state() && 1 === count( ShipFixture::$hooks ) );
	$check( 'exact durable receipt permits retry without duplicate hook', 200 === $send( $request )
		&& $marked() && 1 === count( ShipFixture::$hooks ) && 1 === ShipFixture::$label_writes );

	$request = $boot();
	ShipFixture::$on_order_find = static function (): void {
		if ( 0 !== ShipFixture::$serialization_depth || [] === ShipFixture::order_history() ) {
			return;
		}
		ShipFixture::$on_order_find = null;
		$detail = json_decode( ShipFixture::$order['shipping_status_detail'], true, 512, JSON_THROW_ON_ERROR );
		$detail['history'][0]['from'] = 'order_placed';
		$detail['history'][0]['hook_state'] = 'published';
		ShipFixture::$order['shipping_status_detail'] = wp_json_encode( $detail );
	};
	$check( 'mismatched durable receipt never authorizes marker', 500 === $send( $request )
		&& ! $marked() && [] === ShipFixture::$hooks && 0 === ShipFixture::$label_writes );

	// 收據只差目的狀態（to）：同一個 event_id 已發布、order／from 都相符，但 to 不同，也不能當成這次的發布證據。
	$request = $boot();
	ShipFixture::$on_order_find = static function (): void {
		if ( 0 !== ShipFixture::$serialization_depth || [] === ShipFixture::order_history() ) {
			return;
		}
		ShipFixture::$on_order_find = null;
		$detail = json_decode( ShipFixture::$order['shipping_status_detail'], true, 512, JSON_THROW_ON_ERROR );
		$detail['history'][0]['to'] = 'delivered' === ( $detail['history'][0]['to'] ?? null ) ? 'in_transit' : 'delivered';
		$detail['history'][0]['hook_state'] = 'published';
		ShipFixture::$order['shipping_status_detail'] = wp_json_encode( $detail );
	};
	$check( 'durable receipt with a different target state never authorizes marker', 500 === $send( $request )
		&& ! $marked() && [] === ShipFixture::$hooks && 0 === ShipFixture::$label_writes );

	$request = $boot();
	ShipFixture::$on_order_find = static function (): void {
		if ( 0 !== ShipFixture::$serialization_depth || [] === ShipFixture::order_history() ) {
			return;
		}
		ShipFixture::$on_order_find = null;
		$detail = json_decode( ShipFixture::$order['shipping_status_detail'], true, 512, JSON_THROW_ON_ERROR );
		unset( $detail['history'][0]['hook_state'] );
		ShipFixture::$order['shipping_status_detail'] = wp_json_encode( $detail );
	};
	// 升級前沒有 hook_state 的歷程：一般發布認它（至少一次），派發一次、標 published 後 ACK。
	$check( 'untagged pre-upgrade history is dispatched once, marked and acknowledged', 200 === $send( $request )
		&& $marked() && 1 === count( ShipFixture::$hooks ) && 1 === ShipFixture::$label_writes && 'published' === $history_state() );
	$check( 'resend after untagged history was published does not dispatch again', 200 === $send( $request )
		&& 1 === count( ShipFixture::$hooks ) && 1 === ShipFixture::$label_writes );

	$request = $boot();
	ShipFixture::$order['shipping_status'] = 'in_transit';
	$check( 'same state with no deferred event retains normal acknowledgement', 200 === $send( $request )
		&& $marked() && 0 === ShipFixture::$order_writes && [] === ShipFixture::$hooks );
} else {
	fwrite( STDERR, "Select --mode=core with a Core CAS export, or --mode=legacy.\n" );
	exit( 2 );
}

printf( "shipping hook receipt %d/%d failed\n", $fail, $checks );
exit( $fail > 0 ? 1 : 0 );
