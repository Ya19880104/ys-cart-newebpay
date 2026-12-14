<?php
declare( strict_types=1 );

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentMerchantTradeNo {
		public static array $result = [ 'state' => 'missing', 'order' => null ];
		public static array $calls = [];
		public static function for_issue(): string { return ''; }
		public static function find_issued_order( string $provider, string $reference ): array {
			self::$calls[] = [ $provider, $reference ];
			return self::$result;
		}
		public static function issued( array $detail, string $provider, string $reference ): bool {
			return ( $detail['reserved_without_index'] ?? null ) === $reference;
		}
		public static function index_issued_reference( int $order_id, string $provider, string $reference ): bool { return true; }
	}
}
namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static array $rows = [];
		public static array $reads = [];
		public static function table(): string { return 'test_orders'; }
		public static function find_checked( int $id ): array {
			self::$reads[] = $id;
			return isset( self::$rows[ $id ] ) ? [ 'status' => 'found', 'order' => self::$rows[ $id ] ] : [ 'status' => 'missing' ];
		}
	}
}
namespace {
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo as Core;
	use YangSheep\YSCartNewebpay\Api\YSNewebpayCallbackController as Lookup;

	define( 'ABSPATH', __DIR__ );
	require dirname( __DIR__, 2 ) . '/src/Gateway/Newebpay/YSNewebpayPaymentAttempt.php';
	require dirname( __DIR__, 2 ) . '/src/Api/YSNewebpayCallbackController.php';

	$wpdb = new class {
		public bool $ready = true;
		public string $last_error = '';
		public int $json = 0;
		public function prepare( string $sql, mixed ...$args ): string { return $sql; }
		public function get_col( string $sql ): array { ++$this->json; return [ 8 ]; }
	};
	$failed = 0;
	$check = static function ( string $label, bool $passed ) use ( &$failed ): void {
		echo ( $passed ? 'PASS ' : 'FAIL ' ) . $label . "\n";
		$failed += (int) ! $passed;
	};
	$row = static fn( int $id, string $number ): object => (object) [
		'id' => $id, 'gateway_id' => 'ys_ec_newebpay_credit', 'payment_method' => 'ys_ec_newebpay_credit',
		'payment_detail' => json_encode( [ 'newebpay_merchant_order_no' => $number ] ),
	];
	$legacy = 'YS8T1234567890';
	$modern = 'EC_008S1';
	YSOrder::$rows[8] = $row( 8, $legacy );
	$modern_row = $row( 16, $modern );
	$check( 'Legacy embedded ID uses a single primary-key read without JSON.', YSOrder::$rows[8] === Lookup::find_order_by_merchant_order_no( $legacy ) && [ 8 ] === YSOrder::$reads && 0 === $wpdb->json );
	YSOrder::$reads = [];
	Core::$result = [ 'state' => 'found', 'order' => $modern_row ];
	$check( 'New reference uses the core index exactly and does not read legacy candidates.', $modern_row === Lookup::find_order_by_merchant_order_no( $modern ) && in_array( [ 'newebpay', $modern ], Core::$calls, true ) && [] === YSOrder::$reads && 0 === $wpdb->json );
	$check( 'New core lookup still rejects a mismatched returned alias.', null === Lookup::find_order_by_merchant_order_no( strtolower( $modern ) ) );
	Core::$result = [ 'state' => 'error', 'order' => null ];
	$check( 'An index error is retryable and does not scan historical JSON.', 'error' === Lookup::lookup_order_by_merchant_order_no( $modern )['status'] && 0 === $wpdb->json );
	Core::$result = [ 'state' => 'missing', 'order' => null ];
	$check( 'Missing nonlegacy reference remains missing without scanning.', 'missing' === Lookup::lookup_order_by_merchant_order_no( $modern )['status'] && 0 === $wpdb->json );
	YSOrder::$rows[8]->payment_detail = json_encode( [ 'newebpay_merchant_order_no' => $legacy, 'reserved_without_index' => $legacy ] );
	$check( 'A reservation missing its index does not fall through the embedded ID path.', 'reference_not_indexed' === ( Lookup::lookup_order_by_merchant_order_no( $legacy )['error'] ?? null ) );
	$settings = file_get_contents( dirname( __DIR__, 2 ) . '/src/Gateway/Newebpay/YSNewebpaySettings.php' );
	$check( 'Unsupported core uses a single muted compatibility line.',
		1 === substr_count( $settings, '編號統一需要核心 3.0.6，目前沿用舊格式。' )
			&& str_contains( $settings, "if ( ! is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] ) ) {" )
			&& str_contains( $settings, "YSAdminTextPartial::render( [ 'text' => \$text, 'tag' => 'p', 'tone' => 'muted' ] );" ) );
	exit( $failed > 0 ? 1 : 0 );
}
