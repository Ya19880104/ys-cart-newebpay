<?php
/**
 * 以合成的已解碼回應測試真實 Notify 與 Return 入口。驗章與核心效果使用程序內替身。
 * 用法：php -n tests/regression/v10121_notify_trade_status_contract.php [--root=<外掛私有根>]
 */

declare( strict_types = 1 );

namespace {
	final class NewebpayTestRedirect extends \RuntimeException {}

	final class NewebpayNotifyTest {
		public const ORDER_ID = 7;
		public const MERCHANT_ORDER_NO = 'YS7T1';
		public const TRADE_NO = 'fixture-provider-trade-7';
		public const NOW = '2026-01-01 12:01:00';

		public static array $order;
		public static array $decoded;
		public static array $seen;
		public static array $notify_actions;
		public static array $lifecycle_calls;
		public static array $paid_events;
		public static array $shipment_requests;
		public static int $detail_writes;
		public static bool $fail_completion_write;
		/** 站台 option 與寄出的信（外掛兩者都不該寫）。 */
		public static array $options;
		public static array $mails;
		/** 訂單事件（YSOrderAdmin::log_order_event_once 替身）。 */
		public static array $events;

		public static function reset( string $gateway ): void {
			self::$order = [
				'id'               => self::ORDER_ID,
				'order_number'     => self::MERCHANT_ORDER_NO,
				'status'           => 'pending',
				'total'            => 100.0,
				'gateway_id'       => $gateway,
				'payment_method'   => $gateway,
				'gateway_trade_no' => self::MERCHANT_ORDER_NO,
				'paid_at'          => null,
				'payment_detail'   => json_encode(
					[
						'newebpay_merchant_order_no' => self::MERCHANT_ORDER_NO,
						'fixture_prior_detail'       => 'preserved',
					],
					JSON_THROW_ON_ERROR
				),
			];
			self::$decoded = [];
			self::$seen = [];
			self::$notify_actions = [];
			self::$lifecycle_calls = [];
			self::$paid_events = [];
			self::$shipment_requests = [];
			self::$detail_writes = 0;
			self::$fail_completion_write = false;
			self::$options = [ 'admin_email' => 'owner@shop.test' ];
			self::$mails = [];
			self::$events = [];
		}

		/** 收款待核已拆：留著當「沒有寫收款待核 option」的斷言，一律該是空的。 @return list<array<string,mixed>> */
		public static function review_inbox(): array {
			$rows = [];
			foreach ( self::$options as $name => $value ) {
				if ( str_starts_with( (string) $name, 'ys_newebpay_payment_review_' ) ) {
					$rows[] = $value;
				}
			}
			return $rows;
		}

		public static function request( string $method, array $result, string $signature ): \WP_REST_Request {
			self::$decoded = [
				'Status' => 'SUCCESS',
				'Result' => [
					'MerchantOrderNo' => self::MERCHANT_ORDER_NO,
					'TradeNo'         => self::TRADE_NO,
					'PaymentType'     => $method,
				] + $result + [ 'Amt' => 100 ],
			];
			return new \WP_REST_Request( $signature );
		}

		public static function detail(): array {
			return json_decode( self::$order['payment_detail'], true, 512, JSON_THROW_ON_ERROR );
		}

		public static function historical_detail( string $type, string $action, string $pay_no, array $notes ): void {
			self::$order['gateway_trade_no'] = self::TRADE_NO;
			self::$order['payment_detail'] = json_encode( self::detail() + [
				'_ys_newebpay_trade_no'    => self::TRADE_NO,
				'_ys_newebpay_last_action' => $action,
				'newebpay_payment_type'    => $type,
				'payment_type'             => 'VACC' === $type ? 'atm' : 'cvs_code',
				'trade_no'                 => self::TRADE_NO,
				'gateway_trade_no'         => self::TRADE_NO,
				'trade_status'             => 'SUCCESS',
				'paid_amount'              => 100.0,
				'pay_no'                   => $pay_no,
				'notes'                    => $notes,
			], JSON_THROW_ON_ERROR );
		}
	}

	final class WP_REST_Request {
		public function __construct( private string $signature ) {}

		public function get_body(): string {
			return 'fixture';
		}

		public function get_params(): array {
			return [ 'TradeInfo' => 'fixture', 'TradeSha' => $this->signature ];
		}
	}

	final class WP_REST_Response {
		public function __construct( private mixed $data, private int $status ) {}

		public function get_status(): int {
			return $this->status;
		}

		public function get_data(): mixed {
			return $this->data;
		}
	}

	final class NewebpayTestWpdb {
		public string $prefix = 'fixture_';
		/** 與真 wpdb 相同的公開屬性（付款回呼查單直接讀寫這兩個）。 */
		public bool $ready = true;
		public string $last_error = '';

		public function query( mixed $query ): never {
			throw new \RuntimeException( '外掛不自己寫訂單表，付款明細一律交給 YS CART。' );
		}
	}

	function wp_json_encode( mixed $value ): string {
		return json_encode( $value, JSON_THROW_ON_ERROR );
	}

	function current_time( string $type ): string {
		return NewebpayNotifyTest::NOW;
	}

	function home_url( string $path ): string {
		return $path;
	}

	function add_query_arg( array $args, string $url ): string {
		return $url . '?' . http_build_query( $args );
	}

	function wp_safe_redirect( string $url ): never {
		throw new NewebpayTestRedirect( $url );
	}

	function do_action( string $hook, mixed ...$args ): void {
		if ( 'ys_newebpay_payment_status_changed' === $hook ) {
			NewebpayNotifyTest::$notify_actions[] = [ $args[0], $args[2], $args[3] ];
		}
	}

	function get_option( string $name, mixed $default = false ): mixed {
		return array_key_exists( $name, NewebpayNotifyTest::$options ) ? NewebpayNotifyTest::$options[ $name ] : $default;
	}

	function add_option( string $name, mixed $value = '', string $deprecated = '', mixed $autoload = null ): bool {
		if ( array_key_exists( $name, NewebpayNotifyTest::$options ) ) {
			return false;
		}
		NewebpayNotifyTest::$options[ $name ] = $value;
		return true;
	}

	function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
		NewebpayNotifyTest::$options[ $name ] = $value;
		return true;
	}

	function wp_mail( string|array $to, string $subject, string $message ): bool {
		NewebpayNotifyTest::$mails[] = [ $to, $subject ];
		return true;
	}
}

namespace YangSheep\Ecommerce\Admin {
	/** 與 Core 3.0.2 相同的簽名：同一個 (訂單, action, 冪等鍵) 只留一列；新寫或已存在都回 true。 */
	final class YSOrderAdmin {
		public static function log_order_event_once( int $order_id, string $action, string $idempotency_key, array $data = [] ): bool {
			foreach ( \NewebpayNotifyTest::$events as $event ) {
				if ( $order_id === $event['order_id'] && $action === $event['action'] && $idempotency_key === $event['key'] ) {
					return true;
				}
			}
			\NewebpayNotifyTest::$events[] = [ 'order_id' => $order_id, 'action' => $action, 'key' => $idempotency_key, 'data' => $data ];
			return true;
		}
	}
}

namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static function find( int $id ): ?object {
			return \NewebpayNotifyTest::ORDER_ID === $id ? (object) \NewebpayNotifyTest::$order : null;
		}

		public static function issue_tks_token( int $id ): void {}

		public static function generate_order_key( int $id, string $number ): string {
			return 'fixture';
		}
	}
}

namespace YangSheep\Ecommerce\Security {
	final class YSWebhookGuard {
		public static function verify_ip( string $context ): bool {
			return true;
		}

		/** 與 Core 相同：保留→處理有證據才 commit；已 commit 的重放才可回 200。 */
		public static function reserve( string $context, string $signature, int $reserve_ttl = 120 ): YSReplayReservation {
			$state = \NewebpayNotifyTest::$seen[ $context ][ $signature ] ?? null;
			if ( null !== $state ) {
				return new YSReplayReservation( 'committed' === $state ? 'committed_duplicate' : 'in_progress', null );
			}
			\NewebpayNotifyTest::$seen[ $context ][ $signature ] = 'reserved';
			return new YSReplayReservation( 'acquired', 'fixture-token' );
		}

		public static function commit_replay( string $context, string $signature, string $token, int $ttl_seconds = 600 ): bool {
			\NewebpayNotifyTest::$seen[ $context ][ $signature ] = 'committed';
			return true;
		}

		public static function release_replay( string $context, string $signature, string $token ): bool {
			unset( \NewebpayNotifyTest::$seen[ $context ][ $signature ] );
			return true;
		}
	}

	final class YSReplayReservation {
		public function __construct( private string $state, private ?string $token ) {}

		public function get_token(): ?string {
			return $this->token;
		}

		public function is_acquired(): bool {
			return 'acquired' === $this->state;
		}

		public function can_acknowledge(): bool {
			return 'committed_duplicate' === $this->state;
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function info( string $channel, string $message, array $context = [] ): void {}

		public static function warning( string $channel, string $message, array $context = [] ): void {}

		public static function error( string $channel, string $message, array $context = [] ): void {}
	}
}

namespace YangSheep\Ecommerce\DTOs {
	final class YSPaymentDetailDTO {
		private function __construct( public readonly array $data ) {}

		public static function from_legacy_array( array $data, string $gateway ): self {
			return new self( $data );
		}

		public function get_payment_label(): string {
			return match ( $this->data['payment_type'] ) {
				'atm' => 'ATM 虛擬帳號',
				'cvs_code' => '超商代碼',
			};
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	use \NewebpayNotifyTest as Test;
	use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;

	final class YSPaymentDetailResult {
		public const UPDATED  = 'updated';
		public const NO_OP    = 'no_op';
		public const ABORTED  = 'aborted';
		public const DB_ERROR = 'db_error';

		public function __construct( private string $outcome, private mixed $decision = null ) {}

		public function is_persisted(): bool {
			return in_array( $this->outcome, [ self::UPDATED, self::NO_OP ], true );
		}

		public function get_outcome(): string {
			return $this->outcome;
		}

		public function get_decision(): mixed {
			return $this->decision;
		}
	}

	/** 同 YS CART：mutator 收到最新明細與列；已有別的藍新交易編號時，說得出舊值才換；欄位和明細同一次寫。 */
	final class YSPaymentDetailStore {
		public const DEFAULT_MAX_ATTEMPTS = 5;
		public const SCALAR_CONFLICT      = 'scalar_conflict';

		public static function mutate( int $id, callable $mutator, int $max = 5, bool $guard = true, array $columns = [], ?string $status = null, array $compare = [], array $expected = [] ): YSPaymentDetailResult {
			$trade = (string) Test::$order['gateway_trade_no'];
			if ( isset( $columns['gateway_trade_no'] ) && ! in_array( $trade, [ '', $columns['gateway_trade_no'], $expected['gateway_trade_no'] ?? '' ], true ) ) {
				return new YSPaymentDetailResult( YSPaymentDetailResult::ABORTED, self::SCALAR_CONFLICT );
			}
			$row = [ 'payment_detail' => Test::$order['payment_detail'] ];
			foreach ( [ ...array_keys( $columns ), ...$compare ] as $column ) {
				$row[ $column ] = Test::$order[ $column ];
			}
			$decision = null;
			$next     = $mutator( Test::detail(), 1, $decision, (object) $row );
			if ( null === $next ) {
				return new YSPaymentDetailResult( YSPaymentDetailResult::ABORTED, $decision );
			}
			if ( $next === Test::detail() && $columns === array_intersect_key( Test::$order, $columns ) ) {
				return new YSPaymentDetailResult( YSPaymentDetailResult::NO_OP );
			}
			if ( Test::$fail_completion_write && isset( $next['_ys_newebpay_completed_trade_no'] ) ) {
				Test::$fail_completion_write = false;
				return new YSPaymentDetailResult( YSPaymentDetailResult::DB_ERROR );
			}
			Test::$order = [ 'payment_detail' => json_encode( $next, JSON_THROW_ON_ERROR ) ] + $columns + Test::$order;
			++Test::$detail_writes;
			return new YSPaymentDetailResult( YSPaymentDetailResult::UPDATED );
		}
	}

	final class YSPaymentLifecycleService {
		/**
		 * 照 Core transition_to 的 $options（31563cc8 :186-189、:341-348）：detail_patch 在最新明細上先套，columns 與狀態一起寫。
		 * 只有成功（applied、idempotent）才寫；金額不符拒收什麼都不寫。
		 */
		private static function apply_options( array $options, array $merge = [] ): void {
			$detail = Test::detail();
			if ( isset( $options['detail_patch'] ) && is_callable( $options['detail_patch'] ) ) {
				$patched = ( $options['detail_patch'] )( $detail );
				$detail  = is_array( $patched ) ? $patched : $detail;
			}
			Test::$order['payment_detail'] = json_encode( array_replace( $detail, $merge ), JSON_THROW_ON_ERROR );
			foreach ( is_array( $options['columns'] ?? null ) ? $options['columns'] : [] as $column => $value ) {
				if ( 'gateway_trade_no' !== $column || '' !== (string) $value ) {
					Test::$order[ $column ] = (string) $value;
				}
			}
		}

		// 回傳形狀同 Core 3.0.2 outcome()：success＝applied 或 idempotent；金額不符是業務拒絕（rejected、不可重試）。
		public static function mark_paid( int $id, YSPaymentDetailDTO $detail, string $source, ?callable $attempt_guard = null, array $options = [] ): array {
			Test::$lifecycle_calls[] = [ 'paid', $id, $source, $detail->data ];
			// 核心核對金額後才會合併明細，已在處理中的訂單也走同一守衛。
			if ( Test::$order['total'] !== $detail->data['paid_amount'] ) {
				return [ 'success' => false, 'retryable' => false, 'outcome' => 'rejected' ];
			}
			self::apply_options( $options, $detail->data );
			if ( in_array( Test::$order['status'], [ 'pending', 'offline_payment' ], true ) ) {
				Test::$order['status'] = 'processing';
				Test::$order['paid_at'] = Test::NOW;
				Test::$paid_events[] = $id;
				Test::$shipment_requests[] = $id;
				return [ 'success' => true, 'retryable' => false, 'outcome' => 'applied' ];
			}
			return [ 'success' => true, 'retryable' => false, 'outcome' => 'idempotent' ];
		}

		public static function mark_pending_offline( int $id, YSPaymentDetailDTO $detail, string $source, ?callable $attempt_guard = null, array $options = [] ): array {
			Test::$lifecycle_calls[] = [ 'offline', $id, $source, $detail->data ];
			if ( [] !== $options ) {
				self::apply_options( $options );
			}
			if ( 'pending' === Test::$order['status'] ) {
				Test::$order['status'] = 'offline_payment';
				return [ 'success' => true, 'retryable' => false, 'outcome' => 'applied' ];
			}
			return [ 'success' => true, 'retryable' => false, 'outcome' => 'idempotent' ];
		}
	}
}

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	final class YSNewebpayClient {
		public function is_configured(): bool {
			return true;
		}

		public function verify_and_decode_callback( array $params ): array {
			return \NewebpayNotifyTest::$decoded;
		}

		public static function extract_result_value( array $payload, string $key, string $fallback = '' ): string {
			$result = $payload['Result'] ?? null;
			if ( is_array( $result ) && array_key_exists( $key, $result ) ) {
				return (string) $result[ $key ];
			}
			return array_key_exists( $key, $payload ) ? (string) $payload[ $key ] : $fallback;
		}
	}

	final class YSNewebpaySettings {
		public static function get( string $name, string $default = '' ): string {
			return $default;
		}
	}
}

namespace {
	use NewebpayNotifyTest as Test;
	use YangSheep\YSCartNewebpay\Api\YSNewebpayCallbackController as Controller;

	$options = getopt( '', [ 'root:' ] );
	$root = $options['root'] ?? dirname( __DIR__, 2 );
	define( 'ABSPATH', __DIR__ . '/' );
	if ( is_readable( $root . '/src/Api/YSNewebpayInboundPolicy.php' ) ) {
		require_once $root . '/src/Api/YSNewebpayInboundPolicy.php';
	}
	require $root . '/src/Api/YSNewebpayCallbackController.php';
	require $root . '/src/Gateway/Newebpay/YSNewebpayWebhookHandler.php';
	$wpdb = new NewebpayTestWpdb();

	$pass = 0;
	$fail = 0;
	$check = static function ( string $id, bool $ok ) use ( &$pass, &$fail ): void {
		if ( $ok ) {
			++$pass;
		} else {
			++$fail;
		}
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $id . PHP_EOL;
	};

	$enter = static function ( string $entry, WP_REST_Request $request ): bool {
		if ( 'notify' === $entry ) {
			$response = Controller::handle_notify( $request );
			return 200 === $response->get_status() && 'OK' === $response->get_data();
		}
		try {
			Controller::handle_return( $request );
		} catch ( NewebpayTestRedirect $redirect ) {
			return '/thankyou/?order=7&key=fixture' === $redirect->getMessage();
		}
		return false;
	};

	$received_trade = static function ( string $key ): bool {
		$detail = Test::detail();
		return Test::TRADE_NO === Test::$order['gateway_trade_no']
			&& Test::TRADE_NO === ( $detail['_ys_newebpay_trade_no'] ?? '' )
			&& $key === ( $detail['_ys_newebpay_last_action'] ?? '' )
			&& 'preserved' === ( $detail['fixture_prior_detail'] ?? '' );
	};

	$call = static function ( int $offset, string $kind, string $source, string $pay_no = '' ): bool {
		[ $action, $id, $actual_source, $detail ] = Test::$lifecycle_calls[ $offset ] ?? [ null, null, null, [] ];
		return $kind === $action && Test::ORDER_ID === $id && $source === $actual_source
			&& Test::TRADE_NO === ( $detail['trade_no'] ?? '' )
			&& Test::TRADE_NO === ( $detail['gateway_trade_no'] ?? '' )
			&& 100.0 === ( $detail['paid_amount'] ?? null )
			&& $pay_no === ( $detail['pay_no'] ?? '' );
	};

	$take_number = [
		'VACC'    => [ 'ys_ec_newebpay_atm', [ 'CodeNo' => 'fixture-atm' ], 'fixture-atm' ],
		'CVS'     => [ 'ys_ec_newebpay_cvs', [ 'CodeNo' => 'fixture-cvs' ], 'fixture-cvs' ],
		'BARCODE' => [
			'ys_ec_newebpay_barcode',
			[ 'Barcode_1' => 'fixture-a', 'Barcode_2' => 'fixture-b', 'Barcode_3' => 'fixture-c' ],
			'fixture-a|fixture-b|fixture-c',
		],
	];
	$pay_time = '2026-01-01 12:00:00';
	$take_number_key = 'SUCCESS|SUCCESS|' . Test::TRADE_NO . '|';
	$issued_key = 'v2|pending_offline|' . Test::TRADE_NO;
	$paid_key   = 'v2|paid|' . Test::TRADE_NO;
	$effects = [ Test::ORDER_ID ];
	$completed_trade = static fn(): bool => Test::TRADE_NO === ( Test::detail()['_ys_newebpay_completed_trade_no'] ?? null );
	$historical_note = static function ( string $type, string $trade = Test::TRADE_NO, string $kind = 'success' ): array {
		$label = 'VACC' === $type ? 'ATM 虛擬帳號' : '超商代碼';
		return [ 'type' => $kind, 'note' => "付款成功 — 方式: {$label}, 交易編號: {$trade}", 'time' => Test::NOW ];
	};

	foreach ( [ 'notify', 'return' ] as $entry ) {
		$source = 'webhook_newebpay_' . $entry;
		$other = 'notify' === $entry ? 'return' : 'notify';
		foreach ( $take_number as $type => [ $gateway, $fields, $pay_no ] ) {
			$case = $entry . '/' . $type;
			Test::reset( $gateway );

			$request = Test::request( $type, $fields, 'fixture-take-number' );
			$received = $enter( $entry, $request );
			$check( 'A/' . $case, $received
				&& 'offline_payment' === Test::$order['status'] && null === Test::$order['paid_at']
				&& 1 === count( Test::$lifecycle_calls ) && $call( 0, 'offline', $source . '_pending', $pay_no )
				&& [] === Test::$paid_events && [] === Test::$shipment_requests
				&& [ [ Test::ORDER_ID, 'mark_pending_offline', 'pending_offline' ] ] === Test::$notify_actions
				// 1.1.0 ADD4：外掛交給 Core 前不寫；這份通知的明細鍵隨 Core 寫入，外掛只在 Core 證實後寫一次已處理標記。
				&& 1 === Test::$detail_writes && $received_trade( $issued_key ) );

			// 同入口的重送先被防重放擋下。另一入口仍會碰到外掛記下的已處理標記。
			$take_number_order = Test::$order;
			$repeat = $enter( $entry, $request );
			$from_other = $enter( $other, $request );
			$check( 'A-replay/' . $case, $repeat && $from_other && $take_number_order === Test::$order
				&& 'offline_payment' === Test::$order['status'] && null === Test::$order['paid_at']
				&& 1 === count( Test::$lifecycle_calls ) && $call( 0, 'offline', $source . '_pending', $pay_no )
				&& [] === Test::$paid_events && [] === Test::$shipment_requests
				&& 1 === count( Test::$notify_actions ) && 1 === Test::$detail_writes );

			// 在同一張單上接續收款。兩個入口的重送都不能再改已存的位元組。
			$was_offline = 'offline_payment' === Test::$order['status'] && null === Test::$order['paid_at']
				&& [] === Test::$paid_events && [] === Test::$shipment_requests;
			$request = Test::request( $type, [ 'PayTime' => $pay_time ] + $fields, 'fixture-paid-after-take-number' );
			$received = $enter( $entry, $request );
			$paid_order = Test::$order;
			$repeat = $enter( $entry, $request );
			$from_other = $enter( $other, $request );
			$check( 'B-same-order/' . $case, $was_offline && $received && $repeat && $from_other
				&& 'processing' === Test::$order['status'] && Test::NOW === Test::$order['paid_at']
				&& $paid_order === Test::$order && 2 === count( Test::$lifecycle_calls )
				&& $call( 0, 'offline', $source . '_pending', $pay_no ) && $call( 1, 'paid', $source, $pay_no )
				&& $effects === Test::$paid_events && $effects === Test::$shipment_requests
				&& [
					[ Test::ORDER_ID, 'mark_pending_offline', 'pending_offline' ],
					[ Test::ORDER_ID, 'mark_paid', 'paid' ],
				] === Test::$notify_actions
				&& 2 === Test::$detail_writes && $received_trade( $paid_key ) && $completed_trade() );

			$paid_evidence = [
				'pay-time'     => [ 'PayTime' => $pay_time ],
				'trade-status' => [ 'TradeStatus' => '1' ],
			];
			foreach ( $paid_evidence as $kind => $evidence ) {
				// 獨立建立已取號、尚未收款的舊單。取號格即使失敗也不能取代此正控制。
				Test::reset( $gateway );
				Test::$order['status'] = 'offline_payment';
				$detail = Test::detail();
				$detail['_ys_newebpay_trade_no'] = Test::TRADE_NO;
				$detail['_ys_newebpay_last_action'] = $take_number_key;
				Test::$order['payment_detail'] = json_encode( $detail, JSON_THROW_ON_ERROR );

				$request = Test::request( $type, $evidence + $fields, 'fixture-paid' );
				$received = $enter( $entry, $request );
				$repeat = $enter( $entry, $request );
				$from_other = $enter( $other, $request );
				$check( 'B/' . $kind . '/' . $case, $received && $repeat && $from_other
					&& 'processing' === Test::$order['status'] && Test::NOW === Test::$order['paid_at']
					&& 1 === count( Test::$lifecycle_calls ) && $call( 0, 'paid', $source, $pay_no )
					&& $effects === Test::$paid_events && $effects === Test::$shipment_requests
					&& [ [ Test::ORDER_ID, 'mark_paid', 'paid' ] ] === Test::$notify_actions
					&& 1 === Test::$detail_writes && $received_trade( $paid_key ) && $completed_trade() );
			}
		}

		foreach ( $take_number as $type => [ $gateway, $fields, $pay_no ] ) {
			$case = $entry . '/' . $type;
			Test::reset( $gateway );
			$issued = $enter( $entry, Test::request( $type, $fields, 'fixture-collision-issue' ) );
			$was_offline = 'offline_payment' === Test::$order['status'] && null === Test::$order['paid_at']
				&& $call( 0, 'offline', $source . '_pending', $pay_no )
				&& [] === Test::$paid_events && [] === Test::$shipment_requests && 1 === Test::$detail_writes;

			$paid_fields = [ 'TradeStatus' => 'SUCCESS' ] + $fields;
			$paid = $enter( $entry, Test::request( $type, $paid_fields, 'fixture-collision-paid' ) );
			$check( 'phase/issue-then-paid/' . $case, $issued && $was_offline && $paid
				&& 'processing' === Test::$order['status'] && Test::NOW === Test::$order['paid_at']
				&& Test::TRADE_NO === Test::$order['gateway_trade_no']
				&& 2 === count( Test::$lifecycle_calls ) && $call( 1, 'paid', $source, $pay_no )
				&& $effects === Test::$paid_events && $effects === Test::$shipment_requests
				&& [
					[ Test::ORDER_ID, 'mark_pending_offline', 'pending_offline' ],
					[ Test::ORDER_ID, 'mark_paid', 'paid' ],
				] === Test::$notify_actions && 2 === Test::$detail_writes && $completed_trade() );

			// 兩邊使用不同簽章，確保重送真的走到外掛自己的已處理判據。
			Test::reset( $gateway );
			$received = $enter( $entry, Test::request( $type, $paid_fields, 'fixture-first-paid' ) );
			$paid_order = Test::$order;
			$exact = $enter( $other, Test::request( $type, $paid_fields, 'fixture-other-entrance' ) );
			$with_time = $enter( $entry, Test::request( $type, [ 'TradeStatus' => '1', 'PayTime' => $pay_time ] + $fields, 'fixture-paid-with-time' ) );
			$alias = $enter( $other, Test::request( $type, [ 'TradeStatus' => 'PAID' ] + $fields, 'fixture-paid-alias' ) );
			$late_issue = $enter( $other, Test::request( $type, $fields, 'fixture-late-issue' ) );
			$after_late_issue = $enter( $entry, Test::request( $type, $paid_fields, 'fixture-replay-after-late-issue' ) );
			$check( 'phase/cross-entry-replay/' . $case, $received && $exact && $with_time && $alias && $late_issue && $after_late_issue
				&& $paid_order === Test::$order && 'processing' === Test::$order['status'] && Test::NOW === Test::$order['paid_at']
				&& 1 === count( Test::$lifecycle_calls ) && $call( 0, 'paid', $source, $pay_no )
				&& $effects === Test::$paid_events && $effects === Test::$shipment_requests
				&& [ [ Test::ORDER_ID, 'mark_paid', 'paid' ] ] === Test::$notify_actions && 1 === Test::$detail_writes && $completed_trade() );

			// 舊版核心成功註記和收款鍵一起作為前像。取號也曾寫入核心交易欄位。
			foreach ( [ 'settled' => Test::NOW, 'unpaid' => null, 'new-key-unpaid' => null ] as $state => $stored_paid_at ) {
				Test::reset( $gateway );
				Test::$order['status'] = 'settled' === $state ? 'shipped' : 'offline_payment';
				Test::$order['paid_at'] = $stored_paid_at;
				$key = match ( $state ) {
					'settled' => $take_number_key . $pay_time,
					'new-key-unpaid' => $paid_key,
					default => $take_number_key,
				};
				Test::historical_detail( $type, $key, $pay_no, 'settled' === $state ? [ $historical_note( $type ) ] : [] );
				$old_order = Test::$order;
				$received = $enter( $entry, Test::request( $type, $paid_fields, 'fixture-legacy-success' ) );
				$other_replay = $enter( $other, Test::request( $type, [ 'TradeStatus' => '1', 'PayTime' => $pay_time ] + $fields, 'fixture-legacy-replay-alias' ) );
				$check( 'phase/marker-' . $state . '/' . $case, $received && $other_replay && ( 'settled' === $state
					? $old_order === Test::$order && [] === Test::$lifecycle_calls && [] === Test::$notify_actions
						&& [] === Test::$paid_events && [] === Test::$shipment_requests && 0 === Test::$detail_writes
					: 'processing' === Test::$order['status'] && Test::NOW === Test::$order['paid_at']
						&& Test::TRADE_NO === Test::$order['gateway_trade_no']
						&& 1 === count( Test::$lifecycle_calls ) && $call( 0, 'paid', $source, $pay_no )
						&& $effects === Test::$paid_events && $effects === Test::$shipment_requests
						&& [ [ Test::ORDER_ID, 'mark_paid', 'paid' ] ] === Test::$notify_actions && 1 === Test::$detail_writes && $completed_trade() ) );
			}

			foreach ( [
				'take-key' => [ $take_number_key, [] ],
				'prewritten-paid-key' => [ $paid_key, [] ],
				'ambiguous-key-with-note' => [ $take_number_key, [ $historical_note( $type ) ] ],
				'paid-key-without-note' => [ $take_number_key . $pay_time, [] ],
				'similar-trade-note' => [ $take_number_key . $pay_time, [ $historical_note( $type, Test::TRADE_NO . '-other' ) ] ],
				'non-success-note' => [ $take_number_key . $pay_time, [ $historical_note( $type, Test::TRADE_NO, 'info' ) ] ],
			] as $variant => [ $key, $notes ] ) {
				Test::reset( $gateway );
				Test::$order['status'] = 'processing';
				Test::$order['paid_at'] = '2026-01-01 11:55:00';
				Test::historical_detail( $type, $key, $pay_no, $notes );
				$received = $enter( $entry, Test::request( $type, $paid_fields, 'fixture-generic-paid-at' ) );
				$after = Test::$order;
				$replay = $enter( $other, Test::request( $type, $paid_fields, 'fixture-generic-paid-at-replay' ) );
				// 訂單已是付款後狀態，Core 冪等（沒有改狀態），不發狀態變更 action。
				$check( 'proof/generic-paid-at/' . $variant . '/' . $case, $received && $replay
					&& '2026-01-01 11:55:00' === Test::$order['paid_at'] && $after === Test::$order
					&& 1 === count( Test::$lifecycle_calls ) && $call( 0, 'paid', $source, $pay_no )
					&& $completed_trade() && 1 === Test::$detail_writes
					&& [] === Test::$notify_actions
					&& [] === Test::$paid_events && [] === Test::$shipment_requests );
			}

			// 先送錯額：Core 拒絕入帳。已處理標記不再預寫；1.1.0 ADD3 起訂單的付款號碼欄（gateway_trade_no）不改，
			// 仍是綁定時寫的商店訂單編號（DEV 第 10 步）；1.1.0 ADD4 起訂單整列（含付款明細的 _ys_newebpay_trade_no 與藍新付款方式、時間）都不改。
			// 款項記在訂單事件（不記收款待核、不寄信、不發 mark_paid_rejected）才回已收到。通用流程補時間後，下一筆正確金額仍須核驗。
			Test::reset( $gateway );
			$pristine = Test::$order;
			$received = $enter( $entry, Test::request( $type, [ 'Amt' => 50 ] + $paid_fields, 'fixture-wrong-amount' ) );
			$event = Test::$events[0] ?? [];
			$blocked = $received && ! $completed_trade() && $pristine === Test::$order && 0 === Test::$detail_writes
				&& Test::MERCHANT_ORDER_NO === Test::$order['gateway_trade_no'] && ! array_key_exists( '_ys_newebpay_trade_no', Test::detail() )
				&& ! array_key_exists( '_ys_newebpay_last_action', Test::detail() )
				&& [] === Test::review_inbox() && 1 === count( Test::$events ) && Test::ORDER_ID === ( $event['order_id'] ?? null )
				&& 'newebpay_unapplied_paid' === ( $event['action'] ?? null ) && 'rejected' === ( $event['data']['meta']['reason'] ?? null ) && 50.0 === ( $event['data']['meta']['amount'] ?? null )
				&& [] === Test::$mails
				&& 'pending' === Test::$order['status'] && null === Test::$order['paid_at']
				&& 1 === count( Test::$lifecycle_calls ) && 50.0 === Test::$lifecycle_calls[0][3]['paid_amount']
				&& [] === Test::$notify_actions
				&& [] === Test::$paid_events && [] === Test::$shipment_requests;
			Test::$order['status'] = 'processing';
			Test::$order['paid_at'] = '2026-01-01 11:55:00';
			$received = $enter( $other, Test::request( $type, $paid_fields, 'fixture-correct-amount-after-rejection' ) );
			$after = Test::$order;
			$replay = $enter( $entry, Test::request( $type, $paid_fields, 'fixture-replay-after-correct-amount' ) );
			// 正確金額那次訂單已被改成處理中，Core 冪等，不發狀態變更 action；錯額那次也不發（訂單狀態沒變）。
			// Core 冪等時，付款號碼欄還是商店訂單編號，補上這份通知的交易編號。
			$check( 'proof/rejected-before-completion/' . $case, $blocked && $received && $replay && $after === Test::$order
				&& Test::TRADE_NO === Test::$order['gateway_trade_no']
				&& 2 === count( Test::$lifecycle_calls ) && $call( 1, 'paid', 'webhook_newebpay_' . $other, $pay_no )
				&& $completed_trade() && 100 === ( Test::detail()['paid_amount'] ?? null )
				&& [] === Test::$notify_actions && [] === Test::$paid_events && [] === Test::$shipment_requests
				&& 1 === count( Test::$events ) && [] === Test::$mails );

			// 附記失敗不改付款結果，重送仍由核心收斂。核心已送的效果不可重做。
			Test::reset( $gateway );
			Test::$fail_completion_write = true;
			$received = $enter( $entry, Test::request( $type, $paid_fields, 'fixture-completion-write-failed' ) );
			$first_applied = $received && ! $completed_trade() && 1 === count( Test::$lifecycle_calls )
				&& 'processing' === Test::$order['status'] && $effects === Test::$paid_events;
			$retry = $enter( $other, Test::request( $type, $paid_fields, 'fixture-completion-write-retry' ) );
			$after = Test::$order;
			$replay = $enter( $entry, Test::request( $type, $paid_fields, 'fixture-completion-write-replay' ) );
			// 第一次 Core 已改狀態（發一次）；標記沒寫成的重送走 Core 冪等，不再發。
			$check( 'proof/completion-write-failed/' . $case, $first_applied && $retry && $replay
				&& $after === Test::$order && $completed_trade()
				&& 2 === count( Test::$lifecycle_calls ) && $call( 1, 'paid', 'webhook_newebpay_' . $other, $pay_no )
				&& [ [ Test::ORDER_ID, 'mark_paid', 'paid' ] ] === Test::$notify_actions && $effects === Test::$paid_events && $effects === Test::$shipment_requests );
		}

		// 即時信用卡的既有成功判式保留，即使測試回應沒有付款時間或付款狀態。
		Test::reset( 'ys_ec_newebpay_credit' );
		$request = Test::request( 'CREDIT', [], 'fixture-credit' );
		$received = $enter( $entry, $request );
		$repeat = $enter( $entry, $request );
		$from_other = $enter( $other, $request );
		$check( 'credit/' . $entry, $received && $repeat && $from_other
			&& 'processing' === Test::$order['status'] && Test::NOW === Test::$order['paid_at']
			&& 1 === count( Test::$lifecycle_calls ) && $call( 0, 'paid', $source )
			&& $effects === Test::$paid_events && $effects === Test::$shipment_requests
			&& 1 === count( Test::$notify_actions ) && 1 === Test::$detail_writes
			&& $received_trade( $take_number_key ) );

		// 直接帶入升級前已寫好的標記，驗證不會重走商店的入帳入口。
		Test::reset( 'ys_ec_newebpay_atm' );
		Test::$order['status'] = 'shipped';
		Test::$order['paid_at'] = Test::NOW;
		$note = $historical_note( 'VACC' );
		$note['note'] .= ', 授權碼: fixture';
		Test::historical_detail( 'VACC', 'SUCCESS|1|' . Test::TRADE_NO . '|', '', [ $note ] );
		$before = Test::$order;
		$request = Test::request( 'VACC', [ 'PayTime' => $pay_time ], 'fixture-legacy' );
		$received = $enter( $entry, $request );
		$check( 'legacy-replay/' . $entry, $received
			&& $before === Test::$order && [] === Test::$lifecycle_calls
			&& [] === Test::$notify_actions && [] === Test::$paid_events && [] === Test::$shipment_requests
			&& 0 === Test::$detail_writes );
	}

	echo "REGRESSION v10121_notify_trade_status_contract PASS={$pass} FAIL={$fail}" . PHP_EOL;
	exit( 0 === $fail ? 0 : 1 );
}
