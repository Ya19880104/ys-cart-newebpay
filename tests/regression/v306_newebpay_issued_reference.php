<?php
declare( strict_types=1 );

namespace YangSheep\Ecommerce\Gateways {
	interface YSGatewayInterface {}
}

namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static array $rows = [];
		public static function table(): string { return 'test_orders'; }
		public static function find_checked( int $id ): array {
			return isset( self::$rows[ $id ] ) ? [ 'status' => 'found', 'order' => self::$rows[ $id ] ] : [ 'status' => 'missing' ];
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSPriceHelper {
		public static function round( float $amount ): float { return $amount; }
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentDispatch {
		public static string $key = 'operation-1';
		public static function current_order_id(): int { return 8; }
		public static function current_operation_key(): string { return self::$key; }
		public static function operation_key( int $id, array $attempt ): string { return $attempt['operation']; }
	}
	final class YSPaymentDetailStore {
		public const STALE = 'stale';
		public const DEFAULT_MAX_ATTEMPTS = 3;
		public static ?object $row = null;
		public static array $detail = [];
		public static function mutate( int $id, callable $change, int $attempts, bool $strict, array $columns, string $status, array $compare ): object {
			$decision = null;
			$next = $change( self::$detail, 1, $decision, self::$row );
			if ( is_array( $next ) ) {
				self::$detail = $next;
			}
			return new class( is_array( $next ) ) {
				public function __construct( private bool $success ) {}
				public function is_persisted(): bool { return $this->success; }
			};
		}
	}
}

namespace {
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
	use YangSheep\YSCartNewebpay\Api\YSNewebpayCallbackController as Callback;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayGatewayBase;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentAttempt as Attempt;

	define( 'ABSPATH', __DIR__ );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	$core = getenv( 'YS_CORE_ROOT' );
	if ( ! is_string( $core ) || ! is_file( $core . '/src/Services/Payment/YSPaymentMerchantTradeNo.php' ) ) {
		throw new RuntimeException( 'Set YS_CORE_ROOT to the paired core worktree.' );
	}
	require $core . '/src/Services/Payment/YSPaymentAttempt.php';
	require $core . '/src/Services/Payment/YSPaymentDetailJson.php';
	require $core . '/src/Services/Payment/YSPaymentMerchantTradeNo.php';
	$src = dirname( __DIR__, 2 ) . '/src/';
	require $src . 'Gateway/Newebpay/YSNewebpayPaymentAttempt.php';
	require $src . 'Gateway/Newebpay/YSNewebpayGatewayBase.php';
	require $src . 'Api/YSNewebpayCallbackController.php';
	function get_option( string $name, string $default ): string { return $GLOBALS['fixture_store_prefix'] ?? $default; }

	$failures = 0;
	$check = static function ( string $label, bool $actual ) use ( &$failures ): void {
		echo ( $actual ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
		$failures += (int) ! $actual;
	};
	$gateway = new class extends YSNewebpayGatewayBase {
		protected string $gateway_id = 'ys_ec_newebpay_credit';
		protected string $method_key = 'credit';
		protected function get_mpg_options(): array { return []; }
	};
	$gateway_id = $gateway->get_id();
	$row = (object) [ 'id' => 8, 'gateway_id' => $gateway_id, 'payment_method' => $gateway_id, 'total' => '100', 'order_number' => 'EC_31' ];
	YSPaymentDetailStore::$row = $row;
	$attempt = static fn( int $generation, string $key ): array => [
		'provider' => 'newebpay', 'gateway_id' => $gateway_id, 'generation' => $generation,
		'id' => '', 'nonce' => 'fixture', 'operation' => $key,
	];
	YSPaymentDetailStore::$detail['ys_payment_attempt'] = $attempt( 8, 'operation-1' );
	$reserve = new ReflectionMethod( $gateway, 'reserve_order_number' );
	$issue = static fn( string $number = 'EC_31' ): array => $reserve->invoke( $gateway, 8, $number, 100, 'YS8T1234567890' );
	$wpdb = new class {
		public string $prefix = 'test_';
		public bool $ready = true;
		public string $last_error = '';
		public bool $writable = true;
		public bool $readable = true;
		public array $references = [];
		private array $args = [];
		public function prepare( string $sql, mixed ...$args ): string {
			$this->args = $args;
			return $sql;
		}
		public function query( string $sql ): int|false {
			if ( ! $this->writable ) {
				$this->last_error = 'fixture write failed';
				return false;
			}
			if ( ! str_contains( $sql, 'INSERT INTO test_ys_ec_order_payment_reference_index' ) || ! str_contains( $sql, 'WHERE id = %d' ) ) {
				throw new RuntimeException( 'Reference reservation should use one order ID.' );
			}
			[ $provider, $number, $id ] = $this->args;
			if ( ! YSPaymentMerchantTradeNo::issued( YSPaymentDetailStore::$detail, $provider, $number ) ) {
				return 0;
			}
			$this->references[ $provider . ':' . $number ] ??= $id;
			return 1;
		}
		public function get_results( string $sql ): ?array {
			if ( ! $this->readable ) {
				$this->last_error = 'fixture read failed';
				return null;
			}
			if ( ! str_contains( $sql, 'FROM test_ys_ec_order_payment_reference_index' ) || str_contains( $sql, 'JSON_' ) ) {
				throw new RuntimeException( 'Reference lookup should only use the index.' );
			}
			[ $provider, $number ] = $this->args;
			$id = $this->references[ $provider . ':' . $number ] ?? null;
			return null === $id ? [] : [ (object) ( [ 'id' => $id, 'payment_detail' => json_encode( YSPaymentDetailStore::$detail ) ] + (array) YSPaymentDetailStore::$row ) ];
		}
	};
	$wpdb->writable = false;
	$check( 'An index write failure does not release a number for the payment form.', '' === $issue()['number'] );
	$wpdb->writable = true;
	$check( 'first actual issue ignores skipped generations and preserves underscore', 'EC_31' === $issue()['number'] );
	$GLOBALS['fixture_store_prefix'] = 'N';
	$check( 'same operation preserves saved reference after changing the prefix', 'EC_31' === $issue()['number'] );
	YSPaymentDispatch::$key = 'operation-2';
	$check( 'stale operation cannot reserve', '' === $issue()['number'] );
	YSPaymentDetailStore::$detail['ys_payment_attempt'] = $attempt( 10, 'operation-2' );
	$check( 'new issued reference uses S1 and current prefix', 'NEC_31S1' === $issue()['number'] );
	$check( 'changed order number cannot reserve', '' === $issue( 'OTHER' )['number'] );
	YSPaymentDispatch::$key = 'operation-3';
	YSPaymentDetailStore::$detail['ys_payment_attempt'] = $attempt( 11, 'operation-3' );
	$row->order_number = str_repeat( 'X', 31 );
	$check( 'overlong reference selects the former format', [ 'number' => 'YS8T1234567890', 'fallback' => true ] === $issue( $row->order_number ) );
	$check( 'fallback is persisted for exact callback lookup', YSPaymentMerchantTradeNo::issued( YSPaymentDetailStore::$detail, 'newebpay', 'YS8T1234567890' ) );

	$row->payment_detail = json_encode( YSPaymentDetailStore::$detail );
	YSOrder::$rows[8] = $row;
	$check( 'original prefix and fallback locate the original row', 'found' === Callback::lookup_order_by_merchant_order_no( 'EC_31' )['status'] && 'found' === Callback::lookup_order_by_merchant_order_no( 'YS8T1234567890' )['status'] );
	$check( 'stored prior reference cannot match the current attempt', Attempt::RETIRED === Attempt::classify( 8, $row, YSPaymentDetailStore::$detail, 'EC_31' ) );
	$check( 'there is no matching reference under another case', 'missing' === Callback::lookup_order_by_merchant_order_no( 'ec_31' )['status'] );
	$wpdb->readable = false;
	$check( 'Reference index read failure retains the callback retry outcome.', 'error' === Callback::lookup_order_by_merchant_order_no( 'EC_31' )['status'] );
	exit( $failures ? 1 : 0 );
}
