<?php
/**
 * J-09：已驗章的藍新回呼不經過任何限流計數，只有驗章失敗或無法驗章的請求才計數。
 *
 * 移植自 fix/newebpay-ratelimit-wiring-1122（e279ba87）的 tests/regression/v1016_newebpay_verified_rate_limit_behavior.php，
 * 改成本分支的控制器（付款回呼依落盤證據回應、物流通知依處理結果回應）。真的控制器、真的 YS CART 入站 permission
 * （--core 匯出的 src/Security/YSInboundPermission.php），計數器、訂單、藍新驗章是記憶體替身。
 *
 * 四條路由：付款通知（300／60）、付款完成導回（600／60）、物流通知（300／60）、選店回呼（300／60）。
 * - 主程序（modern）：YS CART 有 check_failed_verification() 與 rate_limit_failed_verification_only 選項（3.0.2 起）。
 * - 子程序 --guard=legacy：YS CART 的入站 permission 沒有這兩個介面（照 3.0.2 之前的 build() 寫的替身）。
 *   付款通知仍要先驗章（通知不設時間鎖）：外掛不用這個 build()，自己擋大小、內容類型與 IP，不計數；
 *   驗章失敗才由外掛用同一個計數桶與門檻計數。其餘三條路由維持驗章前計數。
 * - 子程序 --guard=none：YS CART 沒有入站 permission 層，只跑付款通知：一樣先驗章、驗章失敗才計數。
 * - 子程序 --guard=client：不用藍新驗章替身，載入外掛真的 YSNewebpayClient、YSNewebpayLogisticsClient，
 *   確認 verify_and_decode_callback() 回填的驗章結果（簽章對、內容解不開時要回 true）。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1014_j09_verified_rate_limit_contract.php --core=<YS CART 匯出> [--root=<外掛根>] [--guard=legacy|none|client]
 */
declare( strict_types = 1 );

namespace {
	$j09_options = getopt( '', [ 'root:', 'core:', 'guard:' ] );
	$GLOBALS['j09_root']  = rtrim( str_replace( '\\', '/', (string) ( $j09_options['root'] ?? dirname( __DIR__, 2 ) ) ), '/' );
	$GLOBALS['j09_core']  = rtrim( str_replace( '\\', '/', (string) ( $j09_options['core'] ?? '' ) ), '/' );
	$GLOBALS['j09_guard'] = (string) ( $j09_options['guard'] ?? 'modern' );
	if ( ! in_array( $GLOBALS['j09_guard'], [ 'modern', 'legacy', 'none', 'client' ], true )
		|| ( 'modern' === $GLOBALS['j09_guard'] && ! is_file( $GLOBALS['j09_core'] . '/src/Security/YSInboundPermission.php' ) ) ) {
		fwrite( STDERR, "usage: --core=<YS CART 匯出（含 src/Security/YSInboundPermission.php）> [--root=<外掛根>] [--guard=legacy|none|client]\n" );
		exit( 2 );
	}
}

namespace YangSheep\Ecommerce\Security {
	final class YSRateLimiter {
		public static array $calls = [];
		public static array $used = [];

		public static function check( string $bucket, int $limit = 30, int $window = 60, bool $bypass_shared_source = false, ?string $identity = null ): bool {
			self::$calls[] = [ $bucket, $limit, $window ];
			$used = self::$used[ $bucket ] ?? 0;
			if ( $used >= $limit ) {
				return false;
			}
			self::$used[ $bucket ] = $used + 1;
			return true;
		}
	}

	final class YSWebhookGuard {
		public static bool $blocked = false;

		public static function verify_ip( string $context ): bool {
			return ! self::$blocked;
		}
	}

	if ( 'legacy' === $GLOBALS['j09_guard'] ) {
		/** 3.0.2 之前的入站 permission：沒有 rate_limit_failed_verification_only 與 check_failed_verification()，一律在驗章前計數。 */
		final class YSInboundPermission {
			public static function build( string $context, array $opts = [] ): callable {
				$opts = array_merge( [ 'body_max_bytes' => 262144, 'rate_limit' => [ 100, 60 ], 'allowed_types' => [ 'application/json', 'application/x-www-form-urlencoded' ], 'verify_ip' => true ], $opts );
				return static function ( \WP_REST_Request $request ) use ( $context, $opts ) {
					if ( strlen( (string) $request->get_body() ) > max( 1, (int) $opts['body_max_bytes'] ) ) {
						return new \WP_Error( 'ys_ec_body_too_large', 'Request body is too large.', [ 'status' => 413 ] );
					}
					$types = array_values( array_filter( array_map( 'strtolower', (array) $opts['allowed_types'] ) ) );
					if ( [] !== $types && ! in_array( strtolower( (string) ( $request->get_content_type()['value'] ?? '' ) ), $types, true ) ) {
						return new \WP_Error( 'ys_ec_unsupported_media_type', 'Unsupported media type.', [ 'status' => 415 ] );
					}
					[ $limit, $window ] = (array) $opts['rate_limit'];
					if ( ! YSRateLimiter::check( 'wh_in_' . sanitize_key( $context ), (int) $limit, (int) $window ) ) {
						return new \WP_Error( 'ys_ec_rate_limited', 'Too many requests.', [ 'status' => 429 ] );
					}
					if ( ! empty( $opts['verify_ip'] ) && ! YSWebhookGuard::verify_ip( $context ) ) {
						return new \WP_Error( 'ys_ec_ip_blocked', 'IP not allowed.', [ 'status' => 403 ] );
					}
					return true;
				};
			}
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function warning( string $channel, string $message, array $context = [] ): void { \J09::$logs[] = $message; }
		public static function error( string $channel, string $message, array $context = [] ): void { \J09::$logs[] = $message; }
		public static function info( string $channel, string $message, array $context = [] ): void { \J09::$logs[] = $message; }
	}

	/** --guard=client 用：金鑰以明文傳入，解不開就照原字串用。 */
	final class YSCrypto {
		public static function decrypt_from_storage( string $stored ): string { return ''; }
	}
}

namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static function find( int $id ): ?object {
			if ( 42 !== $id ) { throw new \LogicException( 'Unexpected order lookup ' . $id ); }
			++\J09::$order_reads;
			return (object) [
				'id'             => 42,
				'order_number'   => 'YS42T1',
				'payment_method' => 'ys_ec_newebpay_credit',
				'gateway_id'     => 'ys_ec_newebpay_credit',
				'payment_detail' => '{"mer_trade_no":"YS42T1"}',
			];
		}
		public static function forget( int $id ): void {}
		public static function table(): string { return 'wp_ys_ec_orders'; }
		public static function generate_order_key( int $id, string $number ): string { return 'fixture-key'; }
		public static function issue_tks_token( int $id ): void { ++\J09::$issued; }
	}
}

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	if ( 'client' !== $GLOBALS['j09_guard'] ) {
		final class YSNewebpayClient {
			public function is_configured(): bool { return \J09::$configured; }
			public function verify_and_decode_callback( array $params, ?bool &$signature_verified = null ): ?array {
				return \J09::verify( $params, $signature_verified, [ 'MerchantOrderNo' => 'YS42T1', 'Status' => 'SUCCESS' ] );
			}
			public static function extract_result_value( array $decoded, string $key ): string { return (string) ( $decoded[ $key ] ?? '' ); }
		}
	}

	final class YSNewebpayWebhookHandler {
		public static function handle( int $id, array $decoded, string $source ): array {
			\J09::$settlements[] = [ $id, $decoded['MerchantOrderNo'], $source ];
			return [ 'ack' => true, 'success' => true ];
		}
		public static function handle_unmatched( array $decoded, int $hint, string $source ): array {
			\J09::$unmatched[] = [ $decoded['MerchantOrderNo'] ?? '', $source ];
			return [ 'ack' => true ];
		}
	}

	final class YSNewebpaySettings {
		public static function is_logistics_method_enabled( string $id ): bool { return 'ys_ec_newebpay_ship_711_c2c' === $id; }
	}
}

namespace YangSheep\YSCartNewebpay\Logistics\Newebpay {
	if ( 'client' !== $GLOBALS['j09_guard'] ) {
		final class YSNewebpayLogisticsClient {
			public function is_configured(): bool { return true; }
			public function verify_and_decode_callback( array $params, ?bool &$signature_verified = null, ?bool &$verification_valid = null ): ?array {
				if ( 'unknown' === ( $params['fixture'] ?? '' ) ) {
					$signature_verified = false;
					$verification_valid = null;
					return null;
				}
				$verification_valid = false;
				// 物流通知不帶商店訂單編號：驗章通過就走「缺 MerchantOrderNo」的 200；選店回呼沒有暫存的選店 context，走「選店逾時」的 400。
				return \J09::verify( $params, $signature_verified, [ 'ExtraData' => 'fixture-map', 'StoreID' => '711001' ] );
			}
		}
	}
}

namespace {
	use YangSheep\Ecommerce\Security\YSInboundPermission;
	use YangSheep\Ecommerce\Security\YSRateLimiter;
	use YangSheep\Ecommerce\Security\YSWebhookGuard;
	use YangSheep\YSCartNewebpay\Api\YSNewebpayCallbackController;
	use YangSheep\YSCartNewebpay\Api\YSNewebpayShippingNotifyController;
	use YangSheep\YSCartNewebpay\Plugin;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayStoreSelector;

	final class J09 {
		public static array $routes = [];
		public static array $settlements = [];
		public static array $unmatched = [];
		public static array $transients = [];
		public static array $logs = [];
		public static int $order_reads = 0;
		public static int $issued = 0;
		public static int $verifications = 0;
		public static bool $configured = true;

		public static function verify( array $params, ?bool &$signature_verified, array $decoded ): ?array {
			++self::$verifications;
			$kind = $params['fixture'] ?? 'missing';
			$signature_verified = in_array( $kind, [ 'valid', 'signed_bad_payload' ], true );
			return 'valid' === $kind ? $decoded : null;
		}
	}

	final class WP_REST_Request {
		private array $attributes = [];

		public function __construct( private array $params, private string $body = 'synthetic-body', private string $type = 'application/x-www-form-urlencoded' ) {}
		public function get_params(): array { return $this->params; }
		public function get_param( string $key ): mixed { return $this->params[ $key ] ?? null; }
		public function get_body(): string { return $this->body; }
		public function get_content_type(): array { return [ 'value' => $this->type ]; }
		public function get_header( string $key ): string { return 'content-type' === $key ? $this->type : ''; }
		public function get_attributes(): array { return $this->attributes; }
		public function set_attributes( array $attributes ): void { $this->attributes = $attributes; }
	}

	final class WP_REST_Response {
		public function __construct( private mixed $body = null, private int $status = 200 ) {}
		public function get_status(): int { return $this->status; }
		public function get_data(): mixed { return $this->body; }
	}

	final class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): array { return $this->data; }
	}

	final class J09Terminal extends \RuntimeException {
		public function __construct( public readonly int $status, string $message ) { parent::__construct( $message ); }
	}

	function register_rest_route( string $namespace, string $route, array $definition ): bool { J09::$routes[ $namespace . $route ] = $definition; return true; }
	function sanitize_key( string $value ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) ); }
	// YS CART 3.0.6 的入站守衛用 __() 組錯誤訊息。
	function __( string $text, string $domain = 'default' ): string { return $text; }
	function sanitize_text_field( string $value ): string { return trim( strip_tags( $value ) ); }
	function home_url( string $path = '' ): string { return 'https://fixture.invalid' . $path; }
	function rest_url( string $path = '' ): string { return 'https://fixture.invalid/wp-json/' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function wp_safe_redirect( string $url ): never { throw new J09Terminal( 302, $url ); }
	function wp_die( string $message, string $title = '', array $args = [] ): never { throw new J09Terminal( (int) ( $args['response'] ?? 500 ), $message ); }
	function get_transient( string $key ): mixed { return J09::$transients[ $key ] ?? false; }
	function set_transient( string $key, mixed $value, int $ttl ): bool { J09::$transients[ $key ] = $value; return true; }
	function delete_transient( string $key ): bool { unset( J09::$transients[ $key ] ); return true; }
	function current_time( string $kind ): string { return '2026-12-04 00:00:00'; }
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }

	$GLOBALS['wpdb'] = new class() {
		public string $last_error = '';
		/** 與真 wpdb 相同的公開屬性（付款回呼查單直接讀它）。 */
		public bool $ready = true;
		public string $options = 'wp_options';
		public function esc_like( string $value ): string { return addcslashes( $value, '_%\\' ); }
		public function prepare( string $query, mixed ...$args ): string { return $query; }
		public function get_results( string $query, mixed $output = null ): array { return []; }
	};

	$root = $GLOBALS['j09_root'];
	define( 'ABSPATH', $root . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'ARRAY_A', 'ARRAY_A' );
	if ( 'modern' === $GLOBALS['j09_guard'] ) {
		require $GLOBALS['j09_core'] . '/src/Security/YSInboundPermission.php';
	}
	spl_autoload_register( static function ( string $class ) use ( $root ): void {
		$prefix = 'YangSheep\\YSCartNewebpay\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	} );

	if ( 'client' === $GLOBALS['j09_guard'] ) {
		// J09-10：真的藍新驗章類別回填的驗章結果。控制器只在 false 時計數，所以「簽章對、內容解不開」一定要回 true。
		// 測具以 php -n 跑、沒有 openssl：內容用解不開的十六進位字串（hex2bin 先失敗，不會呼叫 openssl），只驗外層簽章這一段。
		$keys  = [ 'merchant_id' => 'MS1', 'hash_key' => str_repeat( 'k', 32 ), 'hash_iv' => str_repeat( 'v', 16 ), 'test_mode' => '1', 'debug_enabled' => '0' ];
		$pay   = new \YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayClient( $keys );
		$ship  = new \YangSheep\YSCartNewebpay\Logistics\Newebpay\YSNewebpayLogisticsClient( $keys );
		$cases = [
			'pay_signed_bad'  => [ $pay, [ 'TradeInfo' => 'zz', 'TradeSha' => $pay->generate_trade_sha( 'zz' ) ], true, false ],
			'pay_wrong_sig'   => [ $pay, [ 'TradeInfo' => 'zz', 'TradeSha' => 'BAD' ], false, false ],
			'pay_missing'     => [ $pay, [], false, false ],
			'ship_signed_bad' => [ $ship, [ 'EncryptData_' => 'zz', 'HashData_' => $ship->generate_hash_data( 'zz' ) ], true, false ],
			'ship_wrong_sig'  => [ $ship, [ 'EncryptData_' => 'zz', 'HashData_' => 'BAD' ], false, false ],
			'ship_missing'    => [ $ship, [], false, false ],
		];
		$seen = [];
		$ok   = true;
		foreach ( $cases as $name => [ $client, $params, $expect_verified, $expect_data ] ) {
			$verified = null;
			$data     = $client->verify_and_decode_callback( $params, $verified );
			$seen[ $name ] = [ $verified, is_array( $data ) ];
			$ok = $ok && $expect_verified === $verified && $expect_data === is_array( $data );
		}
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . 'J09-10 (client) 真的藍新驗章類別：簽章對（含內容解不開）回填 true，簽章錯或缺簽章回填 false'
			. ( $ok ? '' : '：' . json_encode( $seen ) ) . PHP_EOL;
		echo 'guard=client pass=' . ( $ok ? 1 : 0 ) . ' fail=' . ( $ok ? 0 : 1 ) . PHP_EOL;
		exit( $ok ? 0 : 1 );
	}

	$modern = method_exists( YSInboundPermission::class, 'check_failed_verification' );
	$trusted_outcomes = method_exists( YSInboundPermission::class, 'record_verification_outcome' );
	YSNewebpayCallbackController::register_routes();
	YSNewebpayShippingNotifyController::register_routes();
	// 選店回呼的路由定義與 Plugin::register_public_routes() 相同（那裡另外要物流方式開著，這裡直接登記）。
	register_rest_route( 'ys-ecommerce/v1', '/newebpay/store-callback', [
		'methods'             => 'POST',
		'callback'            => [ YSNewebpayStoreSelector::class, 'handle_store_callback' ],
		'permission_callback' => [ Plugin::class, 'store_callback_permission' ],
	] );

	/** WordPress 的順序：permission 先、callback 後；permission 回 WP_Error 就不進 callback。 */
	function j09_dispatch( string $route, string $kind, string $body = 'body', string $type = 'application/x-www-form-urlencoded', ?WP_REST_Request $request = null ): array {
		$params     = 'missing' === $kind ? [] : [ 'fixture' => $kind, 'TradeInfo' => 'synthetic', 'TradeSha' => 'synthetic' ];
		$request  ??= new WP_REST_Request( $params, $body, $type );
		$definition = J09::$routes[ 'ys-ecommerce/v1/newebpay/' . $route ];
		try {
			$permission = ( $definition['permission_callback'] )( $request );
			$result     = true === $permission ? ( $definition['callback'] )( $request ) : $permission;
		} catch ( J09Terminal $terminal ) {
			return [ $terminal->status, $terminal->getMessage() ];
		}
		if ( $result instanceof WP_REST_Response ) {
			return [ $result->get_status(), $result->get_data() ];
		}
		if ( $result instanceof WP_Error ) {
			return [ (int) ( $result->get_error_data()['status'] ?? 0 ), $result->get_error_code() ];
		}
		return [ 0, 'unexpected ' . get_debug_type( $result ) ];
	}

	function j09_reset(): void {
		YSRateLimiter::$calls = []; YSRateLimiter::$used = []; YSWebhookGuard::$blocked = false;
		J09::$configured = true; J09::$order_reads = 0; J09::$verifications = 0; J09::$issued = 0;
		J09::$settlements = []; J09::$unmatched = []; J09::$transients = []; J09::$logs = [];
	}

	$guard = $GLOBALS['j09_guard'];
	$pass = 0; $fail = 0;
	$check = static function ( string $cell, bool $ok, string $label, string $detail = '' ) use ( &$pass, &$fail, $guard ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $cell . ' (' . $guard . ') ' . $label . ( $ok || '' === $detail ? '' : '：' . $detail ) . PHP_EOL;
	};
	$quota_error = [ 429, 'ys_ec_rate_limited' ];
	// [ context, 額度, 一般的驗章失敗回應, 驗章通過時的回應 ]
	$routes = [
		'notify'          => [ 'newebpay_notify', 300, [ 400, [ 'Status' => 'FAILED', 'Message' => 'Invalid callback.' ] ], [ 200, 'OK' ] ],
		'return'          => [ 'newebpay_return', 600, [ 302, home_url( '/cart/' ) ], [ 302, home_url( '/thankyou/' ) . '?order=42&key=fixture-key' ] ],
		'shipping-notify' => [ 'newebpay_shipping_notify', 300, [ 400, 'Invalid callback.' ], [ 200, 'OK' ] ],
		'store-callback'  => [ 'newebpay_store_callback', 300, [ 400, 'Invalid store callback.' ], [ 400, 'Store selection expired.' ] ],
	];
	$effects = static function ( string $route, int $times ): bool {
		return match ( $route ) {
			'notify'          => $times === count( J09::$settlements ) && $times === J09::$order_reads,
			'return'          => $times === count( J09::$settlements ) && $times === J09::$issued,
			'shipping-notify' => $times === count( array_filter( J09::$logs, static fn( string $m ): bool => 'Shipping notify without MerchantOrderNo.' === $m ) ),
			'store-callback'  => $times === count( array_filter( J09::$logs, static fn( string $m ): bool => 'Store callback transient not found.' === $m ) ),
		};
	};

	// 沒有入站 permission 層的 YS CART（none）只測付款通知；其餘三條路由在那種 YS CART 上的行為不在這支測具的範圍。
	if ( 'none' === $guard ) {
		$routes = [ 'notify' => $routes['notify'] ];
	}

	foreach ( $routes as $route => [ $context, $limit, $ordinary_failure, $ordinary_success ] ) {
		$bucket = 'wh_in_' . $context;
		// 付款通知不論 YS CART 版本都先驗章、只計驗章失敗；其餘路由在沒有新介面的 YS CART 上維持驗章前計數。
		$verify_first = $modern || 'notify' === $route;

		j09_reset();
		$result = j09_dispatch( $route, 'valid' );
		$check( 'J09-1', $ordinary_success === $result && ( $verify_first ? [] : [ [ $bucket, $limit, 60 ] ] ) === YSRateLimiter::$calls && $effects( $route, 1 ),
			$route . ' 驗章通過的一份：' . ( $verify_first ? '不計數' : '舊 YS CART 照舊在驗章前計一次' ) . '、照常處理',
			json_encode( [ $result, YSRateLimiter::$calls ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );

		j09_reset();
		$failures_ok = true;
		for ( $i = 0; $i < $limit; ++$i ) {
			$failures_ok = $ordinary_failure === j09_dispatch( $route, 0 === $i ? 'missing' : 'bad' ) && $failures_ok;
		}
		$limited = j09_dispatch( $route, 'bad' );
		$check( 'J09-2', $failures_ok && $quota_error === $limited && array_fill( 0, $limit + 1, [ $bucket, $limit, 60 ] ) === YSRateLimiter::$calls
			&& [ $bucket => $limit ] === YSRateLimiter::$used && [] === J09::$settlements,
			$route . ' 驗章失敗（含缺簽章）照原本的錯誤回應，每份計一次，額度用完第 ' . ( $limit + 1 ) . ' 份回 429',
			json_encode( [ $failures_ok, $limited, count( YSRateLimiter::$calls ) ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );

		$calls_before  = YSRateLimiter::$calls;
		$verify_before = J09::$verifications;
		J09::$settlements = []; J09::$order_reads = 0; J09::$issued = 0; J09::$logs = [];
		$all = true;
		for ( $i = 0; $i < 3; ++$i ) {
			$all = ( $verify_first ? $ordinary_success : $quota_error ) === j09_dispatch( $route, 'valid' ) && $all;
		}
		$check( 'J09-3', $all && ( $verify_first ? $calls_before : array_fill( 0, $limit + 4, [ $bucket, $limit, 60 ] ) ) === YSRateLimiter::$calls
			&& [ $bucket => $limit ] === YSRateLimiter::$used
			&& ( $verify_first ? $verify_before + 3 === J09::$verifications && $effects( $route, 3 ) : $verify_before === J09::$verifications && $effects( $route, 0 ) ),
			$route . ' 失敗額度已用完時再來三份驗章通過的：' . ( $verify_first ? '都照常處理、不計數' : '舊 YS CART 照舊在驗章前擋下 429、不驗章' ),
			json_encode( [ $all, count( YSRateLimiter::$calls ), J09::$verifications - $verify_before ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );

		$calls_before = YSRateLimiter::$calls;
		$check( 'J09-4', $quota_error === j09_dispatch( $route, 'bad' ) && [ ...$calls_before, [ $bucket, $limit, 60 ] ] === YSRateLimiter::$calls,
			$route . ' 之後再來一份驗章失敗的仍回 429' );

		if ( $verify_first ) {
			$calls_before = YSRateLimiter::$calls;
			$check( 'J09-5', $ordinary_failure === j09_dispatch( $route, 'signed_bad_payload' ) && $calls_before === YSRateLimiter::$calls,
				$route . ' 簽章對、內容解不開：照原本的錯誤回應、不計數' );
		}
		if ( $trusted_outcomes ) {
			j09_reset();
			$request = new WP_REST_Request( [ 'fixture' => 'bad', 'TradeInfo' => 'synthetic', 'TradeSha' => 'synthetic' ] );
			$first = j09_dispatch( $route, 'bad', request: $request );
			$same_request = j09_dispatch( $route, 'bad', request: $request );
			$new_request = j09_dispatch( $route, 'bad' );
			$check( 'NW-01', $ordinary_failure === $first && $first === $same_request && $first === $new_request
				&& [ [ $bucket, $limit, 60 ], [ $bucket, $limit, 60 ] ] === YSRateLimiter::$calls && $effects( $route, 0 ),
				$route . ' 由 Core 按實際請求去重，新請求仍依原額度計一次' );

			j09_reset();
			J09::$configured = false;
			YSRateLimiter::$used[ $bucket ] = $limit;
			$unknown_result = 'notify' === $route
				? [ 503, [ 'Status' => 'FAILED', 'Message' => 'NewebPay is not configured.' ] ]
				: $ordinary_failure;
			$check( 'NW-02', $unknown_result === j09_dispatch( $route, 'unknown' )
				&& [] === YSRateLimiter::$calls && $effects( $route, 0 ),
				$route . ' 無法驗章保留回應，而且不扣已用滿的失驗桶' );
		}
	}

	j09_reset();
	J09::$configured = false;
	$check( 'J09-6', [ 503, [ 'Status' => 'FAILED', 'Message' => 'NewebPay is not configured.' ] ] === j09_dispatch( 'notify', 'valid' )
		&& 0 === J09::$verifications && 0 === J09::$order_reads
		&& ( $trusted_outcomes ? [] : [ [ 'wh_in_newebpay_notify', 300, 60 ] ] ) === YSRateLimiter::$calls,
		'付款通知：藍新沒設定好回 503，不驗章、不找單，舊版沿用原計次' );
	YSRateLimiter::$used['wh_in_newebpay_notify'] = 300;
	$unconfigured = [ 503, [ 'Status' => 'FAILED', 'Message' => 'NewebPay is not configured.' ] ];
	$check( 'J09-7', ( $trusted_outcomes ? $unconfigured : $quota_error ) === j09_dispatch( 'notify', 'valid' )
		&& 0 === J09::$verifications && 0 === J09::$order_reads,
		'付款通知：沒設定好且額度用完，新版仍回 503，舊版沿用 429' );

	j09_reset();
	if ( 'none' === $guard ) {
		// 沒有入站 permission 層：大小與 IP 由付款通知的 handler 在驗章前擋，一樣不計數、不驗章。
		$size_result = j09_dispatch( 'notify', 'valid', str_repeat( 'x', 65537 ) );
		$check( 'J09-8', [ 413, [ 'Status' => 'FAILED', 'Message' => 'Body too large.' ] ] === $size_result && [] === YSRateLimiter::$calls && 0 === J09::$verifications,
			'付款通知：超過 65536 位元組回 413，不計數、不驗章', json_encode( $size_result, JSON_UNESCAPED_UNICODE ) );
		YSWebhookGuard::$blocked = true;
		$ip_result = j09_dispatch( 'notify', 'valid' );
		$check( 'J09-9', [ 403, [ 'Status' => 'FAILED', 'Message' => 'IP not allowed.' ] ] === $ip_result && [] === YSRateLimiter::$calls && 0 === J09::$verifications,
			'付款通知：IP 不在白名單回 403，不計數、不驗章', json_encode( $ip_result, JSON_UNESCAPED_UNICODE ) );
		j09_reset();
		YSRateLimiter::$used['newebpay_shipping_notify'] = 300;
		$ok_ship = j09_dispatch( 'shipping-notify', 'valid' );
		$calls_ship = YSRateLimiter::$calls;
		$bad_ship = j09_dispatch( 'shipping-notify', 'bad' );
		$check( 'NW-03', [ 200, 'OK' ] === $ok_ship && [] === $calls_ship
			&& [ 429, 'Too many requests.' ] === $bad_ship && [ [ 'newebpay_shipping_notify', 300, 60 ] ] === YSRateLimiter::$calls,
			'沒有 Core permission 時，物流備援桶在驗章後才檢查失驗' );
		echo sprintf( 'guard=%s pass=%d fail=%d', $guard, $pass, $fail ) . PHP_EOL;
		exit( $fail > 0 ? 1 : 0 );
	}
	$sizes_ok = true;
	foreach ( array_keys( $routes ) as $route ) {
		$sizes_ok = [ 413, 'ys_ec_body_too_large' ] === j09_dispatch( $route, 'valid', str_repeat( 'x', 65537 ) ) && $sizes_ok;
		if ( 'return' !== $route ) {
			$sizes_ok = [ 415, 'ys_ec_unsupported_media_type' ] === j09_dispatch( $route, 'valid', 'body', 'application/json' ) && $sizes_ok;
		}
	}
	$check( 'J09-8', $sizes_ok && [] === YSRateLimiter::$calls && 0 === J09::$verifications, '四條路由仍在 permission 擋 65536 位元組上限與內容類型，不計數、不驗章' );
	YSWebhookGuard::$blocked = true;
	$ip_ok = true;
	foreach ( [ 'notify', 'shipping-notify' ] as $route ) {
		$ip_ok = [ 403, 'ys_ec_ip_blocked' ] === j09_dispatch( $route, 'valid' ) && $ip_ok;
	}
	$check( 'J09-9', $ip_ok && 0 === J09::$verifications, '付款通知與物流通知仍在驗章前檢查 IP 白名單' );

	$summary = sprintf( 'guard=%s pass=%d fail=%d', $guard, $pass, $fail );
	if ( 'modern' === $guard ) {
		$child_fail = 0;
		foreach ( [ 'legacy', 'none', 'client' ] as $child ) {
			$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', __FILE__, '--root=' . $root, '--guard=' . $child ];
			$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
			$out     = (string) stream_get_contents( $pipes[1] );
			$err     = (string) stream_get_contents( $pipes[2] );
			$code    = proc_close( $process );
			$lines   = preg_split( '/\r\n|\n|\r/', rtrim( $out ) ) ?: [ '' ];
			$tail    = (string) array_pop( $lines );
			foreach ( $lines as $line ) {
				echo $line . PHP_EOL;
			}
			if ( '' !== $err ) {
				echo '[FAIL] J09-0 (' . $child . ') 子程序 stderr：' . str_replace( [ "\r", "\n" ], ' ', $err ) . PHP_EOL;
				$code = 1;
			}
			if ( 0 !== $code ) {
				++$child_fail;
			}
			$summary .= '; ' . $child . ' exit=' . $code . ' ' . $tail;
		}
		echo 'REGRESSION v1014_j09_verified_rate_limit_contract ' . $summary . PHP_EOL;
		exit( $fail > 0 || 0 !== $child_fail ? 1 : 0 );
	}
	echo $summary . PHP_EOL;
	exit( $fail > 0 ? 1 : 0 );
}
