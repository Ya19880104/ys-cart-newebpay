<?php
/**
 * 1.1.4：藍新沒有給結果時，店家看到的是中文，而且寫出下一步。
 *
 * 跑外掛真碼（物流用戶端、建單 requester、訂單頁的原因、測試連線），「上次建立物流單失敗」那一句再過 YS CART 真的 YSOrderAdmin。
 * 藍新的回應、訂單與設定是替身，不連線。
 *
 *   W1 建立物流單沒有得到結果（逾時、中斷、連不上、HTTP 狀態、看不懂、系統異常）：右下提示與訂單頁是同一句，寫發生什麼事與下一步。
 *   W2 1.1.3 以前寫進建單紀錄的英文，在訂單頁換成同樣的句子；別家物流的原因不動。
 *   W3 沒有選門市、沒有填 API 設定：寫要去哪裡補。
 *   W4 查詢貨態沒有得到回覆。
 *   W5 設定頁的「測試連線」。
 *   W6 顧客選門市回來時的停止頁、外掛列表的說明。
 *
 * 用法：php -n -d sys_temp_dir=<暫存夾> -d extension_dir=<ext> -d extension=openssl -d extension=mbstring
 *       tests/regression/v1140_merchant_wording_behavior.php --core=<YS CART 根目錄> [--root=<外掛根目錄>]
 * 沒給 --core 時印 SKIP 並以 0 結束。
 */
declare( strict_types = 1 );

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		public static array $settings = [];
		private static ?self $instance = null;
		public static function get_instance(): self { return self::$instance ??= new self(); }
		public function get_setting( string $key, mixed $default = null ): mixed { return self::$settings[ $key ] ?? $default; }
		public function update_setting( string $key, mixed $value ): bool { self::$settings[ $key ] = $value; return true; }
	}
}
namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static array $entries = [];
		public static function error( string $c, string $m, array $x = [] ): void { self::$entries[] = [ 'error', $c, $m, $x ]; }
		public static function warning( string $c, string $m, array $x = [] ): void { self::$entries[] = [ 'warning', $c, $m, $x ]; }
		public static function info( string $c, string $m, array $x = [] ): void { self::$entries[] = [ 'info', $c, $m, $x ]; }
		public static function debug( string $c, string $m, array $x = [] ): void { self::$entries[] = [ 'debug', $c, $m, $x ]; }
	}
	final class YSCrypto { public static function decrypt_from_storage( string $stored ): string { return $stored; } }
}
namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static ?object $order = null;
		public static function forget( int $id ): void {}
		public static function find( int $id ): ?object { return self::$order; }
	}
}
namespace YangSheep\YSCartNewebpay\Shipping\Newebpay {
	class YSNewebpayShipping {
		public function get_id(): string { return 'ys_ec_newebpay_ship_711_c2c'; }
		public function get_trade_type(): string { return '3'; }
		public function get_lgs_type(): string { return 'C2C'; }
		public function get_ship_type(): string { return '1'; }
	}
}
namespace {
	use YangSheep\Ecommerce\Admin\YSOrderAdmin;
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority as Authority;
	use YangSheep\Ecommerce\Utils\YSLogger as Log;
	use YangSheep\Ecommerce\YSEcommerce as Shop;
	use YangSheep\YSCartNewebpay\Admin\YSNewebpayOrderShipmentHint as Hint;
	use YangSheep\YSCartNewebpay\Api\Admin\YSNewebpayTestConnectionController as TestConnection;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipping;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShippingRequester;

	$opts = getopt( '', [ 'core:', 'root:' ] );
	$core = is_string( $opts['core'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['core'] ), '/' ) : '';
	$root = is_string( $opts['root'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['root'] ), '/' ) : str_replace( '\\', '/', dirname( __DIR__, 2 ) );
	if ( '' === $core ) {
		echo "SKIP v1140 merchant wording: --core not given\n";
		exit( 0 );
	}
	preg_match( "/define\(\s*'YS_ECOMMERCE_VERSION',\s*'([^']+)'/", (string) file_get_contents( $core . '/ys-cart.php' ), $version );
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_VERSION', $version[1] ?? '' );
	define( 'YS_CART_NEWEBPAY_VERSION', '1.1.4' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	/** 沒有先前的建單紀錄。 */
	$GLOBALS['wpdb'] = new class() {
		public string $prefix     = 'wp_';
		public string $last_error = '';
		public function prepare( string $sql, mixed ...$args ): string { return $sql; }
		public function get_results( string $sql ): array { return []; }
	};

	final class WP_Error {
		public function __construct( private string $code = '', private string $message = '' ) {}
		public function get_error_message(): string { return $this->message; }
	}
	final class WP_REST_Request {}
	final class WP_REST_Response {
		public function __construct( public mixed $data = null, public int $status = 200 ) {}
	}

	function __( string $text, string $domain = '' ): string { return $text; }
	function sanitize_text_field( mixed $v ): string { return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
	function sanitize_email( string $v ): string { return trim( $v ); }
	function is_email( string $v ): bool { return false !== filter_var( $v, FILTER_VALIDATE_EMAIL ); }
	function absint( mixed $v ): int { return abs( (int) $v ); }
	function rest_url( string $path = '' ): string { return 'https://shop.example/wp-json/' . $path; }
	function get_option( string $name, mixed $default = false ): mixed { return $default; }
	function current_time( string $type ): string { return '2026-12-29 10:00:00'; }
	function wp_json_encode( mixed $v, int $flags = 0 ): string|false { return json_encode( $v, $flags ); }
	function is_wp_error( mixed $v ): bool { return $v instanceof WP_Error; }
	function wp_remote_post( string $url, array $args = [] ): mixed { ++$GLOBALS['nw_calls']; return $GLOBALS['nw_reply']; }
	function wp_remote_retrieve_response_code( mixed $r ): int { return (int) ( $r['response']['code'] ?? 0 ); }
	function wp_remote_retrieve_body( mixed $r ): string { return (string) ( $r['body'] ?? '' ); }
	/** Plugin::init() 掛的那一個。 */
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { return 'ys_ec_shipment_failure_reason' === $hook ? Hint::failure_reason( $value, ...$args ) : $value; }

	spl_autoload_register( static function ( string $class ) use ( $root, $core ): void {
		foreach ( [ 'YangSheep\\YSCartNewebpay\\' => $root, 'YangSheep\\Ecommerce\\' => $core ] as $prefix => $base ) {
			$file = $base . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) {
				require_once $file;
			}
		}
	} );

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
		if ( $ok ) { ++$pass; echo "PASS {$label}\n"; return; }
		++$fail;
		echo "FAIL {$label} " . substr( (string) json_encode( $diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ), 0, 900 ) . "\n";
	};

	$reset = static function ( mixed $reply = null, string $paid_by = 'ys_ec_ecpay_credit' ): void {
		Shop::$settings       = [ 'ys_ec_newebpay_enabled' => '1', 'ys_ec_newebpay_test_mode' => '1', 'ys_ec_newebpay_merchant_id' => 'MS12345678', 'ys_ec_newebpay_hash_key' => str_repeat( 'k', 32 ), 'ys_ec_newebpay_hash_iv' => str_repeat( 'i', 16 ) ];
		Log::$entries         = [];
		$GLOBALS['nw_reply']  = $reply;
		$GLOBALS['nw_calls']  = 0;
		YSOrder::$order       = (object) [ 'id' => 57, 'payment_method' => $paid_by, 'payment_detail' => '{}', 'billing_email' => 'buyer@mail.example' ];
	};
	$reply     = static fn ( int $code, array|string $body ): array => [ 'response' => [ 'code' => $code ], 'body' => is_array( $body ) ? (string) json_encode( $body ) : $body ];
	$requester = static fn (): YSNewebpayShippingRequester => new YSNewebpayShippingRequester( new YSNewebpayShipping() );
	$order     = [ 'order_id' => 57, 'merchant_trade_no' => 'YS20260812001', 'receiver_name' => '王小明', 'receiver_phone' => '0912345678', 'receiver_store_id' => '123456', 'product_amount' => 1250, 'product_name' => '蛋糕' ];

	$same_number = defined( Authority::class . '::MERCHANT_TRADE_NO_FILTER' );
	$shown_by    = method_exists( YSOrderAdmin::class, 'shipment_failure_reason_for_display' ) ? new ReflectionMethod( YSOrderAdmin::class, 'shipment_failure_reason_for_display' ) : null;
	/** 訂單頁「上次建立物流單失敗：」後面那一句（YS CART 3.0.2.1.3 起才有這一行）。 */
	$shown = static fn ( string $note, string $provider = 'newebpay' ): string => null === $shown_by ? $note
		: (string) $shown_by->invoke( null, 57, (object) [ 'order_id' => 57, 'provider' => $provider, 'state' => 'indeterminate', 'note' => $note ] );
	echo 'MODE core=' . YS_ECOMMERCE_VERSION . ' same_number=' . ( $same_number ? 'yes' : 'no' ) . ' order_page_reason=' . ( null === $shown_by ? 'no' : 'yes' ) . "\n";

	// 重建時送同一個編號，藍新已經建好就接回；舊版 YS CART 換編號，接不回來，先看藍新後台。
	$next = $same_number ? '請按「重新建立物流單」：會用同一個編號，藍新已經建好的話就接回那一張，不會多建一張。' : '請先到藍新後台看有沒有這張物流單，沒有再重新建立。';
	$step = [ 'ys_ec_ecpay_credit' => $next, 'ys_ec_cod' => $next ];

	// ---- W1 建立物流單沒有得到結果。
	foreach ( [
		'逾時'                     => [ new WP_Error( 'http', 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received' ), '沒有收到藍新的回覆（連線逾時）。', true ],
		'逾時（不是 cURL）'        => [ new WP_Error( 'http', 'stream timeout' ), '沒有收到藍新的回覆（連線逾時）。', true ],
		'中斷'                     => [ new WP_Error( 'http', 'cURL error 56: Recv failure: Connection was reset' ), '沒有收到藍新的回覆（連線中斷）。', true ],
		'沒見過的連線錯誤'         => [ new WP_Error( 'http', 'Something odd happened' ), '沒有收到藍新的回覆（連線中斷）。', true ],
		'找不到主機'               => [ new WP_Error( 'http', 'cURL error 6: Could not resolve host: ccore.newebpay.com' ), '連不上藍新，這次沒有送出。請再建立一次。', false ],
		'連不上'                   => [ new WP_Error( 'http', 'cURL error 7: Failed to connect to ccore.newebpay.com port 443' ), '連不上藍新，這次沒有送出。請再建立一次。', false ],
		'憑證不對'                 => [ new WP_Error( 'http', 'cURL error 60: SSL certificate problem' ), '連不上藍新，這次沒有送出。請再建立一次。', false ],
		'網站設定擋下對外連線'     => [ new WP_Error( 'http', 'User has blocked requests through HTTP.' ), '連不上藍新，這次沒有送出。請再建立一次。', false ],
		'HTTP 403 一頁網頁'        => [ $reply( 403, '<html>403 Forbidden</html>' ), '藍新沒有正常回覆（HTTP 403）。', true ],
		'HTTP 503 空的'            => [ $reply( 503, '' ), '藍新沒有正常回覆（HTTP 503）。', true ],
		'HTTP 200 看不懂'          => [ $reply( 200, '<html>maintenance</html>' ), '藍新的回覆看不懂。', true ],
		'1115 藍新有說明'          => [ $reply( 200, [ 'Status' => '1115', 'Message' => '取寄貨單號失敗' ] ), '取寄貨單號失敗。', true ],
		'1108 說明自己有句點'      => [ $reply( 200, [ 'Status' => '1108', 'Message' => '系統異常。' ] ), '系統異常。', true ],
		'1115 沒有說明'            => [ $reply( 200, [ 'Status' => '1115', 'Message' => '' ] ), '藍新沒有說明原因（代碼 1115）。', true ],
	] as $case => [ $back, $what, $with_step ] ) {
		$wrong = [];
		foreach ( $step as $paid_by => $next ) {
			$reset( $back, $paid_by );
			$result   = $requester()->create_order( $order );
			$expected = $what . ( $with_step ? $next : '' );
			$message  = (string) ( $result['message'] ?? '' );
			if ( false !== $result['success'] || isset( $result['outcome'] ) || 1 !== $GLOBALS['nw_calls'] || $expected !== $message || $expected !== $shown( $message ) ) {
				$wrong[ $paid_by ] = [ $result, 'shown' => $shown( $message ), 'expected' => $expected ];
			}
		}
		$check( [] === $wrong, "W1 {$case}：{$what}", $wrong );
	}
	$reset( new WP_Error( 'http', 'cURL error 28: Operation timed out' ) );
	$requester()->create_order( $order );
	$check( str_contains( (string) json_encode( Log::$entries ), 'cURL error 28: Operation timed out' ), 'W1 連線錯誤的原文留在日誌', Log::$entries );
	$reset( $reply( 200, [ 'Status' => '1105', 'Message' => '' ] ) );
	$result = $requester()->create_order( $order );
	$check( 'provider_failed' === ( $result['outcome'] ?? null ) && '藍新沒有說明原因（代碼 1105）' === $result['message'], 'W1 藍新明確拒絕、沒有說明：寫出代碼，訂單照舊放開', $result );

	// ---- W2 1.1.3 以前寫下的英文。
	foreach ( [
		'NewebPay logistics API request failed.'           => [ '藍新沒有正常回覆。', true ],
		'cURL error 28: Operation timed out'               => [ '沒有收到藍新的回覆（連線逾時）。', true ],
		'cURL error 52: Empty reply from server'           => [ '沒有收到藍新的回覆（連線中斷）。', true ],
		'cURL error 7: Failed to connect'                  => [ '連不上藍新，這次沒有送出。請再建立一次。', false ],
		'NewebPay shipment requires selected CVS store.'   => [ '這張訂單沒有選取貨門市，沒有送出。請先在訂單選好門市，再建立物流單。', false ],
		'NewebPay logistics settings are incomplete.'      => [ '藍新 API 設定尚未完成，沒有送出。請到藍新設定頁填寫商店代號、HashKey、HashIV。', false ],
		'取貨人姓名長度過長'                               => [ '取貨人姓名長度過長', false ],
		'UserName is too long'                             => [ 'UserName is too long', false ],
	] as $note => [ $what, $with_step ] ) {
		if ( null === $shown_by ) {
			break;
		}
		$wrong = [];
		foreach ( $step as $paid_by => $next ) {
			$reset( null, $paid_by );
			$seen = $shown( $note );
			if ( $what . ( $with_step ? $next : '' ) !== $seen ) { $wrong[ $paid_by ] = $seen; }
		}
		$check( [] === $wrong, "W2 舊紀錄「{$note}」：{$what}", $wrong );
	}
	if ( null !== $shown_by ) {
		$reset();
		$others = [ $shown( 'cURL error 28: Operation timed out', 'ecpay' ), $shown( '門市已關閉', 'ecpay' ) ];
		$check( ! str_contains( implode( '', $others ), '藍新' ) && '門市已關閉' === $others[1], 'W2 別家物流的原因不動', $others );
		$check( 12 === Hint::failure_reason( 12, 57, (object) [ 'provider' => 'newebpay', 'note' => 'cURL error 28' ] ) && 'x' === Hint::failure_reason( 'x', 57, null ), 'W2 原因不是文字、沒有建單紀錄時原樣交回' );
	}

	// ---- W3 什麼都沒送。
	$reset();
	$result = $requester()->create_order( [ 'receiver_store_id' => '' ] + $order );
	$check( 'provider_failed' === ( $result['outcome'] ?? null ) && 0 === $GLOBALS['nw_calls'] && '這張訂單沒有選取貨門市，沒有送出。請先在訂單選好門市，再建立物流單。' === $result['message'], 'W3 沒有選門市：沒有送出，寫去哪裡選', $result );
	$reset();
	Shop::$settings['ys_ec_newebpay_hash_iv'] = '';
	$result = $requester()->create_order( $order );
	$check( 'provider_failed' === ( $result['outcome'] ?? null ) && 0 === $GLOBALS['nw_calls'] && '藍新 API 設定尚未完成，沒有送出。請到藍新設定頁填寫商店代號、HashKey、HashIV。' === $result['message'], 'W3 沒有填 API 設定：沒有送出，寫去哪裡填', $result );

	// ---- W4 查詢貨態。
	foreach ( [
		'逾時'     => [ new WP_Error( 'http', 'cURL error 28: Operation timed out' ), '沒有收到藍新的回覆（連線逾時）。請稍後再試。' ],
		'連不上'   => [ new WP_Error( 'http', 'cURL error 7: Failed to connect' ), '連不上藍新。請稍後再試。' ],
		'HTTP 502' => [ $reply( 502, 'Bad Gateway' ), '藍新沒有正常回覆（HTTP 502）。請稍後再試。' ],
		'查無'     => [ $reply( 200, [ 'Status' => '1109', 'Message' => '查無物流訂單資料' ] ), '查無物流訂單資料' ],
	] as $case => [ $back, $what ] ) {
		$reset( $back );
		$result = $requester()->query_status( '26122300000000033', [ 'order_id' => 57, 'merchant_trade_no' => 'YS20260812001', 'provider_trade_no' => '26122300000000033' ] );
		$check( false === $result['success'] && $what === $result['message'], "W4 查詢貨態{$case}：{$what}", $result );
	}

	// ---- W5 設定頁的「測試連線」：只看有沒有填，不送出。
	foreach ( [ '1' => '測試環境', '0' => '正式環境' ] as $mode => $name ) {
		$reset();
		Shop::$settings['ys_ec_newebpay_test_mode'] = (string) $mode;
		$answer = TestConnection::test_connection( new WP_REST_Request() );
		$check( 200 === $answer->status && true === $answer->data['success'] && "商店代號、HashKey、HashIV 都填了（{$name}）。這裡只看有沒有填；內容對不對，請用一筆測試訂單確認。" === $answer->data['message'] && 0 === $GLOBALS['nw_calls'], "W5 {$name}都填了", $answer );
	}
	$reset();
	Shop::$settings['ys_ec_newebpay_merchant_id'] = '';
	Shop::$settings['ys_ec_newebpay_hash_iv']     = '';
	$answer = TestConnection::test_connection( new WP_REST_Request() );
	$check( 400 === $answer->status && [ 'merchant_id', 'hash_iv' ] === $answer->data['missing'] && '還沒有填：商店代號、HashIV。填好、儲存之後再測試一次。' === $answer->data['message'], 'W5 沒有填的寫出是哪幾個', $answer );

	// ---- W6 只看原始碼：這幾句顧客或店家會直接看到。
	$source = (string) file_get_contents( $root . '/src/Shipping/Newebpay/YSNewebpayStoreSelector.php' );
	preg_match_all( "/wp_die\\( '([^']*)', '([^']*)'|<title>(?:<\\?php echo esc_html__\\( ')?([^<']+)/", $source, $stops, PREG_SET_ORDER );
	$plain = array_filter( $stops, static fn ( array $stop ): bool => [] !== array_filter( array_slice( $stop, 1 ), static fn ( string $words ): bool => '' !== $words && 1 !== preg_match( '/^[^A-Za-z]*$/', $words ) ) );
	$check( 5 === count( $stops ) && [] === $plain,'W6 選門市回來的停止頁與頁面標題都是中文', $stops );
	preg_match( '/^ \* Description: (.*)$/m', (string) file_get_contents( $root . '/ys-cart-newebpay.php' ), $about );
	$check( 1 === preg_match( '/\p{Han}/u', $about[1] ?? '' ), 'W6 外掛列表的說明是中文', $about );

	echo "RESULT pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
