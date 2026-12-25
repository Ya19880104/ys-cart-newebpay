<?php
/**
 * 1.1.3：藍新拒絕建立物流單之後，店家改完收件人就能重新建立。
 *
 * 跑外掛真碼（物流用戶端、建單 requester、收件人姓名、訂單頁提示、升級處理）。藍新的回應與 YS CART 是替身，不連線。
 * YS CART 收到 outcome=provider_failed 才會放開這張訂單；沒有帶就當作結果不明，收件資料不能改、也不會自動重送。
 *
 *   A  藍新的回覆：有錯誤代碼、確定沒有建立的，回 provider_failed；逾時、看不懂、可能已經建立的，不回。
 *      「這個編號已經有物流單」（1103／1116）另外查詢一次，查詢的回覆也看不懂時照樣不回。
 *   B  收件人姓名：超過藍新的上限（中文算 2、英文和數字算 1，合計 10）時不送出；沒有超過的整個名字照送。
 *      收件人電話：不是 10 碼數字時不送出；是 10 碼就照送，不看開頭（手冊只寫手機號碼、長度 10）。
 *   C  訂單頁：按「建立物流單」時要顯示的句子，與「上次建立物流單失敗」的原因。
 *   D  升級前就停住的訂單：建單紀錄寫的是藍新的拒絕原因才放開，其他的不動；只整理一次。
 *   E  以上都有掛進 YS CART。
 *
 * 用法：php -n -d sys_temp_dir=<暫存夾> -d extension_dir=<ext> -d extension=openssl -d extension=mbstring
 *       tests/regression/v1130_shipment_refusal_behavior.php [--root=<外掛根目錄>]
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
	final class YSOrder { public static function find( int $id ): ?object { return null; } }
}
namespace YangSheep\Ecommerce\Handlers {
	final class YSShippingHandler { public static function table(): string { return 'wp_ys_ec_shipping_labels'; } }
}
namespace YangSheep\Ecommerce\Services\Shipping {
	/** 放開建單的規則照 YS CART：只收 indeterminate，說明是空字串時保留原本的，放開後訂單不再被鎖。 */
	final class YSShippingDispatchAuthority {
		public static array $resolved = [];
		public static function table(): string { return 'wp_ys_ec_shipping_label_attempts'; }
		public static function with_order_serialization( int $order_id, callable $fn ): array {
			if ( in_array( $order_id, $GLOBALS['wpdb']->busy, true ) ) { return [ 'guard' => false, 'result' => null ]; }
			return [ 'guard' => true, 'result' => $fn() ];
		}
		public static function label_callback_authority( int $order_id, int $label_id ): string { return 'current'; }
		public static function newest_active_label_id( int $order_id ): ?int { return array_key_exists( $order_id, $GLOBALS['wpdb']->active_labels ) ? $GLOBALS['wpdb']->active_labels[ $order_id ] : 0; }
		public static function resolve_indeterminate( string $operation_key, string $resolution, string $note, array $evidence = [] ): bool {
			foreach ( $GLOBALS['wpdb']->attempts as $id => $row ) {
				if ( $row['operation_key'] !== $operation_key || 'indeterminate' !== $row['state'] || 'not_created' !== $resolution ) { continue; }
				$GLOBALS['wpdb']->attempts[ $id ]['state'] = 'terminal_failed';
				$GLOBALS['wpdb']->attempts[ $id ]['note']  = '' !== $note ? $note : $row['note'];
				self::$resolved[] = $operation_key;
				return true;
			}
			return false;
		}
	}
	final class YSShippingPipelineService {
		public static function advance_from_carrier_status( int $order_id, string $status ): array { return [ 'success' => true ]; }
	}
	/** 收件資料讀不出來時 YS CART 回空字串。 */
	final class YSOrderDestination {
		public static function resolve( object $order ): array { return [ 'source' => 'legacy', 'recipient_name' => (string) ( $order->shipping_name ?? '' ), 'recipient_phone' => (string) ( $order->shipping_phone ?? '' ) ]; }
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
	use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority as Authority;
	use YangSheep\Ecommerce\Utils\YSLogger as Log;
	use YangSheep\Ecommerce\YSEcommerce as Shop;
	use YangSheep\YSCartNewebpay\Admin\YSNewebpayOrderShipmentHint as Hint;
	use YangSheep\YSCartNewebpay\Plugin;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipmentRefusal as Refusal;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipping;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShippingRequester;

	$opts = getopt( '', [ 'root:' ] );
	$root = rtrim( str_replace( '\\', '/', (string) ( $opts['root'] ?? dirname( __DIR__, 2 ) ) ), '/' );
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_VERSION', '3.0.2' );
	define( 'YS_CART_NEWEBPAY_VERSION', '1.1.3' );
	define( 'YS_CART_NEWEBPAY_URL', 'https://shop.example/wp-content/plugins/ys-cart-newebpay/' );

	final class WP_Error {
		public function __construct( private string $code = '', private string $message = '' ) {}
		public function get_error_message(): string { return $this->message; }
	}
	final class NwWpdb {
		public string $last_error = '';
		public array $attempts = [];
		public array $active_labels = [];
		public array $busy = [];
		public bool $broken = false;
		public int $reads = 0;
		public function prepare( string $sql, mixed ...$args ): array { return [ $sql, $args ]; }
		public function get_results( array $query ): ?array {
			++$this->reads;
			$this->last_error = $this->broken ? 'gone away' : '';
			if ( $this->broken ) { return null; }
			if ( 1 !== preg_match( '/^SELECT \* FROM wp_ys_ec_shipping_label_attempts WHERE provider = %s AND state = %s AND id > %d ORDER BY id ASC LIMIT (\d+)$/D', $query[0], $m ) ) { throw new \RuntimeException( 'unexpected SQL ' . $query[0] ); }
			[ $provider, $state, $after ] = $query[1];
			ksort( $this->attempts );
			$rows = array_filter( $this->attempts, static fn ( array $r ): bool => $provider === $r['provider'] && $state === $r['state'] && $r['id'] > $after );
			return array_map( static fn ( array $r ): object => (object) $r, array_slice( array_values( $rows ), 0, (int) $m[1] ) );
		}
	}
	$wpdb = new NwWpdb();
	$GLOBALS['nw'] = [];

	function __( string $text, string $domain = '' ): string { return $text; }
	function sanitize_text_field( mixed $v ): string { return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
	function sanitize_email( string $v ): string { return trim( $v ); }
	function is_email( string $v ): bool { return false !== filter_var( $v, FILTER_VALIDATE_EMAIL ); }
	function absint( mixed $v ): int { return abs( (int) $v ); }
	function rest_url( string $path = '' ): string { return 'https://shop.example/wp-json/' . $path; }
	function get_option( string $name, mixed $default = false ): mixed { return $default; }
	function wp_json_encode( mixed $v, int $flags = 0 ): string|false { return json_encode( $v, $flags ); }
	function is_wp_error( mixed $v ): bool { return $v instanceof WP_Error; }
	function wp_remote_post( string $url, array $args = [] ): mixed { $GLOBALS['nw']['http'][] = [ $url, $args ]; return $GLOBALS['nw']['reply']; }
	function wp_remote_retrieve_response_code( mixed $r ): int { return (int) ( $r['response']['code'] ?? 0 ); }
	function wp_remote_retrieve_body( mixed $r ): string { return (string) ( $r['body'] ?? '' ); }
	function wp_doing_ajax(): bool { return $GLOBALS['nw']['ajax']; }
	function current_user_can( string $cap ): bool { return $GLOBALS['nw']['can']; }
	function wp_enqueue_script( string $handle, string $src = '', array $deps = [], mixed $ver = false, mixed $footer = false ): void { $GLOBALS['nw']['scripts'][ $handle ] = [ $src, $deps, $ver, $footer ]; }
	function wp_localize_script( string $handle, string $name, array $data ): bool { $GLOBALS['nw']['data'][ $handle ] = [ $name, $data ]; return true; }
	function add_action( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): bool { $GLOBALS['nw']['hooks'][ $hook ][] = [ $callback, $args ]; return true; }
	function add_filter( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): bool { return add_action( $hook, $callback, $priority, $args ); }

	spl_autoload_register( static function ( string $class ) use ( $root ): void {
		$prefix = 'YangSheep\\YSCartNewebpay\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) { require_once $file; }
		}
	} );

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
		if ( $ok ) { ++$pass; echo "PASS {$label}\n"; return; }
		++$fail;
		echo "FAIL {$label} " . substr( (string) json_encode( $diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ), 0, 900 ) . "\n";
	};
	$cell = static function ( string $label, callable $body ) use ( $check ): void {
		try { $body(); } catch ( \Throwable $e ) { $check( false, $label, [ get_class( $e ), $e->getMessage(), basename( $e->getFile() ) . ':' . $e->getLine() ] ); }
	};

	$key   = str_repeat( 'k', 32 );
	$iv    = str_repeat( 'i', 16 );
	$reset = static function () use ( $key, $iv ): void {
		Shop::$settings = [ 'ys_ec_newebpay_enabled' => '1', 'ys_ec_newebpay_test_mode' => '1', 'ys_ec_newebpay_merchant_id' => 'MS12345678', 'ys_ec_newebpay_hash_key' => $key, 'ys_ec_newebpay_hash_iv' => $iv ];
		Log::$entries = [];
		Authority::$resolved = [];
		$GLOBALS['wpdb'] = new NwWpdb();
		$GLOBALS['nw'] = [ 'http' => [], 'reply' => null, 'ajax' => false, 'can' => true, 'scripts' => [], 'data' => [], 'hooks' => [] ];
	};
	$reply  = static fn ( int $code, array|string $body ): array => [ 'response' => [ 'code' => $code ], 'body' => is_array( $body ) ? (string) json_encode( $body ) : $body ];
	$sealed = static function ( array $inner ) use ( $key, $iv ): array {
		$text = bin2hex( (string) openssl_encrypt( (string) json_encode( $inner ), 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv ) );
		return [ 'EncryptData' => $text, 'HashData' => strtoupper( hash( 'sha256', 'HashKey=' . $key . '&' . $text . '&HashIV=' . $iv ) ) ];
	};
	$number = 'YSL0123456789ABCDEF0';
	$order  = [
		'order_id' => 57, 'merchant_trade_no' => $number, 'receiver_name' => '王小明', 'receiver_phone' => '0912345678', 'receiver_email' => 'buyer@mail.example',
		'receiver_store_id' => '123456', 'product_amount' => 1250, 'product_name' => '蛋糕',
	];
	$requester = static fn (): YSNewebpayShippingRequester => new YSNewebpayShippingRequester( new YSNewebpayShipping() );
	/** 建一次單，回 [ 結果, 送了幾次, 送出去的內容 ]。 */
	$create = static function ( mixed $back, array $more = [] ) use ( $reset, $requester, $order, $key, $iv ): array {
		$reset();
		$GLOBALS['nw']['reply'] = $back;
		$result = $requester()->create_order( $more + $order );
		parse_str( (string) ( $GLOBALS['nw']['http'][0][1]['body'] ?? '' ), $form );
		$sent = json_decode( (string) openssl_decrypt( (string) @hex2bin( (string) ( $form['EncryptData_'] ?? '' ) ), 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv ), true );
		return [ $result, count( $GLOBALS['nw']['http'] ), is_array( $sent ) ? $sent : [] ];
	};
	$released = static fn ( array $result ): bool => false === ( $result['success'] ?? null ) && 'provider_failed' === ( $result['outcome'] ?? null );
	$unknown  = static fn ( array $result ): bool => false === ( $result['success'] ?? null ) && 'provider_failed' !== ( $result['outcome'] ?? null );

	// ── A：藍新的回覆 ─────────────────────────────────────────────────────────────────────────────────
	// 四位數字的代碼與說明照手冊；「取貨人姓名長度過長」是藍新實際回過的說明，手冊沒有，這裡的 LGS 代碼是舉例。
	$refusals = [
		'1101' => '新增物流訂單失敗', '1102' => '查無合作商店', '1104' => '無啟用對應物流商服務', '1105' => '門市資訊有誤或空白', '1106' => '不允許 IP', '1107' => '查無金流訂單資料', '1114' => '預付費用餘額不足',
		'2100' => '資料格式錯誤', '2101' => '版本錯誤', '2102' => 'UID_ 不可為空', '2103' => '超商取貨付款的金額限 20000 元內', '2104' => '超商取貨不付款的金額限 20000 元內',
		'4104' => '加密資料有誤，請確認 Hash_Key 與 Hash_IV 是否正確', 'LGS10021' => '取貨人姓名長度過長',
	];
	$cell( 'A1', static function () use ( $check, $create, $reply, $released, $refusals ): void {
		$wrong = [];
		foreach ( $refusals as $code => $said ) {
			[ $result, $sent ] = $create( $reply( 200, [ 'Status' => (string) $code, 'Message' => $said, 'UID' => 'MS12345678', 'EncryptData' => '', 'HashData' => '' ] ) );
			if ( ! $released( $result ) || 1 !== $sent || $said !== $result['message'] ) { $wrong[ $code ] = $result; }
		}
		$check( [] === $wrong, 'A1 newebpay answers with an error code and made nothing: YS CART is told so, with the words of newebpay', $wrong );
	} );
	$cell( 'A2', static function () use ( $check, $create, $reply, $unknown ): void {
		$wrong = [];
		foreach ( [
			'1103' => '已存在相同的商店訂單編號', '1108' => '系統異常，無法查詢物流訂單資料', '1109' => '查無物流訂單資料', '1110' => '系統異常，無法修改物流訂單資料', '1111' => '該筆物流單狀態已無法修改內容',
			'1112' => '修改物流單失敗', '1113' => '系統異常，無法查詢物流貨態歷程資料', '1115' => '取寄貨單號失敗', '1116' => '該交易已建立寄貨單資訊',
			'9001' => '系統忙碌，請稍後再試', '9002' => '連線逾時', '9003' => '訂單處理中', '9004' => '商店訂單編號重複',
		] as $code => $said ) {
			[ $result, $sent ] = $create( $reply( 200, [ 'Status' => (string) $code, 'Message' => $said ] ) );
			$taken = in_array( (string) $code, [ '1103', '1116' ], true );
			if ( ! $unknown( $result ) || ( $taken ? 2 : 1 ) !== $sent || ! str_starts_with( $result['message'], $taken ? '藍新說這個編號已經有物流單。' : $said . '。請先到藍新後台看有沒有這張物流單' ) ) { $wrong[ $code ] = [ $result, $sent ]; }
		}
		// 代碼本身就說不準：說明是空的也一樣。
		foreach ( [ '1103', '1115', '1116' ] as $code ) {
			[ $result ] = $create( $reply( 200, [ 'Status' => $code, 'Message' => '' ] ) );
			if ( ! $unknown( $result ) ) { $wrong[ $code . ' without words' ] = $result; }
		}
		$check( [] === $wrong, 'A2 a code that leaves room for an existing shipment stays "result unknown"', $wrong );
	} );
	$cell( 'A3', static function () use ( $check, $create, $reply, $unknown, $sealed, $number ): void {
		$name  = [ 'Status' => 'LGS10021', 'Message' => '取貨人姓名長度過長' ];
		$wrong = [];
		foreach ( [
			'timed out'                   => new WP_Error( 'http', 'cURL error 28: Operation timed out' ),
			'HTTP 500 with a code'        => $reply( 500, $name ),
			'HTTP 403 with a code'        => $reply( 403, $name ),
			'HTTP 302'                    => $reply( 302, $name ),
			'HTTP 502 page'               => $reply( 502, '<html>Bad Gateway</html>' ),
			'nothing'                     => $reply( 200, '' ),
			'plain text'                  => $reply( 200, 'maintenance 1101' ),
			'words without a code'        => $reply( 200, [ 'Message' => '取貨人姓名長度過長' ] ),
			'a status that is no code'    => $reply( 200, [ 'Status' => 'FAILED', 'Message' => '取貨人姓名長度過長' ] ),
			'a status of the wrong type'  => $reply( 200, [ 'Status' => [ '1101' ], 'Message' => 'x' ] ),
			'a code with a trade number'  => $reply( 200, $name + $sealed( [ 'MerchantOrderNo' => $number, 'TradeNo' => '26122300000000057' ] ) ),
			'a code with a store number'  => $reply( 200, $name + $sealed( [ 'LgsNo' => 'F123456789' ] ) ),
			'accepted, for another order' => $reply( 200, [ 'Status' => 'SUCCESS' ] + $sealed( [ 'MerchantOrderNo' => 'YSLAAAAAAAAAAAAAAAA0', 'TradeNo' => '26122300000000058' ] ) ),
		] as $case => $back ) {
			[ $result ] = $create( $back );
			if ( ! $unknown( $result ) ) { $wrong[ $case ] = $result; }
		}
		$check( [] === $wrong, 'A3 no answer, an answer nobody can read, or one that carries a shipment number stays "result unknown"', $wrong );
		[ $result ] = $create( $reply( 200, [ 'Status' => 'SUCCESS' ] + $sealed( [ 'MerchantOrderNo' => $number ] ) ) );
		$check( true === $result['success'] && '' === $result['provider_trade_no'] && ! isset( $result['outcome'] ), 'A4 accepted without a trade number is left to YS CART as before', $result );
	} );
	$cell( 'A5', static function () use ( $check, $reset, $requester, $order, $released ): void {
		$reset();
		Shop::$settings['ys_ec_newebpay_hash_key'] = '';
		$result = $requester()->create_order( $order );
		$check( $released( $result ) && [] === $GLOBALS['nw']['http'] && 1 === preg_match( '/\p{Han}/u', $result['message'] ) && 0 === preg_match( '/NewebPay|settings/i', $result['message'] ),
			'A5 without API settings nothing is sent: nothing was made, and the reason is in Chinese', $result );
	} );
	$cell( 'A6', static function () use ( $check, $create, $reply, $number, $key, $iv ): void {
		$logged = [];
		foreach ( [ 'LGS10021' => '取貨人姓名長度過長', '1115' => '取寄貨單號失敗' ] as $code => $said ) {
			$create( $reply( 200, [ 'Status' => (string) $code, 'Message' => $said ] ) );
			$errors = array_values( array_filter( Log::$entries, static fn ( array $e ): bool => 'error' === $e[0] ) );
			$text   = (string) json_encode( Log::$entries, JSON_UNESCAPED_UNICODE );
			$logged[ $code ] = 1 === count( $errors ) && (string) $code === ( $errors[0][3]['error_code'] ?? null ) && $number === ( $errors[0][3]['merchant_order_no'] ?? null ) && 200 === ( $errors[0][3]['http_status'] ?? null )
				&& str_contains( $text, $said ) && ! str_contains( $text, $key ) && ! str_contains( $text, $iv );
		}
		$check( [ 'LGS10021' => true, '1115' => true ] === $logged, 'A6 the log keeps the code newebpay answered with, next to the order number', [ $logged, Log::$entries ] );
	} );

	// 手冊沒有列的代碼：說明是空的、像是藍新那邊出狀況、或帶回來的加密資料解不開，都可能已經建立。
	$unreadable = [ 'EncryptData' => str_repeat( 'ab', 32 ), 'HashData' => str_repeat( '0', 64 ) ];
	$cell( 'A7', static function () use ( $check, $create, $reply, $unknown, $sealed, $number, $unreadable ): void {
		$name  = [ 'Status' => 'LGS10021', 'Message' => '取貨人姓名長度過長' ];
		$other = static fn ( mixed $said ): array => [ 'Status' => 'LGS10099', 'Message' => $said ];
		$wrong = [];
		foreach ( [
			'no words'                     => $other( '' ),
			'500 in English'               => [ 'Status' => '500', 'Message' => 'Internal Server Error' ],
			'database trouble'             => $other( '資料庫異常' ),
			'gateway timeout'              => $other( 'Gateway Timeout' ),
			'sealed data nobody can read'  => $name + $unreadable,
			'words left out'               => [ 'Status' => 'LGS10099' ],
			'words are null'               => $other( null ),
			'words are a list'             => $other( [ '取貨人姓名長度過長' ] ),
			'only spaces'                  => $other( " \u{3000} " ),
			'only a dash'                  => $other( '-' ),
			'timeout, alone'               => $other( '連線 TIMEOUT' ),
			'timed out'                    => $other( 'Connection timed out' ),
			'busy'                         => $other( 'Server is Busy' ),
			'busy, in Chinese'             => $other( '伺服器忙碌中' ),
			'error, alone'                 => $other( 'DB ERROR' ),
			'bad gateway'                  => [ 'Status' => '502', 'Message' => 'Bad Gateway' ],
			'service unavailable'          => [ 'Status' => '503', 'Message' => 'Service Unavailable' ],
			'sealed data without its hash' => $name + [ 'EncryptData' => $unreadable['EncryptData'] ],
			'sealed data under the other name' => $name + [ 'EncryptData_' => $unreadable['EncryptData'], 'HashData_' => $unreadable['HashData'] ],
			'sealed data of the wrong type' => $name + [ 'EncryptData' => [ 'x' ] ],
			'unreadable next to a result'  => $name + $unreadable + [ 'Result' => [ 'MerchantOrderNo' => $number ] ],
		] as $case => $body ) {
			[ $result, $sent ] = $create( $reply( 200, $body ) );
			if ( ! $unknown( $result ) || 1 !== $sent || '' === $result['message'] ) { $wrong[ $case ] = $result; }
		}
		$check( [] === $wrong, 'A7 a code the manual does not list, without a clear reason, stays "result unknown"', $wrong );
	} );
	$cell( 'A8', static function () use ( $check, $create, $reply, $released, $sealed, $number, $unreadable ): void {
		$wrong = [];
		foreach ( [
			'unlisted, a clear reason'           => [ 'Status' => 'LGS10021', 'Message' => '取貨人姓名長度過長' ],
			'unlisted, readable, no shipment'    => [ 'Status' => 'LGS10021', 'Message' => '取貨人姓名長度過長' ] + $sealed( [ 'MerchantOrderNo' => $number, 'TradeNo' => '' ] ),
			'unlisted, a clear reason in English' => [ 'Status' => 'LGS10022', 'Message' => 'UserName is too long' ],
			'listed, no words'                   => [ 'Status' => '1105', 'Message' => '' ],
			// 金鑰不對時藍新解不開送出的資料（4104），它回的資料這裡也解不開；這張單沒有建立。
			'listed, sealed with another key'    => [ 'Status' => '4104', 'Message' => '加密資料有誤，請確認 Hash_Key 與 Hash_IV 是否正確' ] + $unreadable,
			'listed 2105'                        => [ 'Status' => '2105', 'Message' => '' ],
			'listed 2106'                        => [ 'Status' => '2106', 'Message' => '' ],
			'listed 4101'                        => [ 'Status' => '4101', 'Message' => '' ],
			'listed 4103'                        => [ 'Status' => '4103', 'Message' => '' ],
		] as $case => $body ) {
			[ $result ] = $create( $reply( 200, $body ) );
			if ( ! $released( $result ) ) { $wrong[ $case ] = $result; }
		}
		$check( [] === $wrong, 'A8 a clear reason, or a code the manual lists, is still a refusal', $wrong );
	} );

	// ── B：收件人姓名 ─────────────────────────────────────────────────────────────────────────────────
	$say       = '收件人姓名超過長度，藍新不收（中文最多 5 個字，英文和數字最多 10 個）。請先改短再建立。';
	$say_phone = '收件人電話要 10 碼數字，請到訂單上方改收件資料後再建立。';
	$preflight = static function ( string $name, string $phone = '0912345678' ) use ( $reset, $requester, $order ): string {
		$reset();
		try { $requester()->preflight( [ 'receiver_name' => $name, 'receiver_phone' => $phone ] + $order ); return ''; } catch ( \Throwable $e ) { return $e->getMessage(); }
	};
	// 藍新實測：中文 5 個字、英文和數字 10 個收，多一個就回 2100。
	$too_long = [ '歐陽王小明君', '【YS測試】D收件', str_repeat( '王', 20 ), str_repeat( 'a', 11 ), 'Christopher Alexander', 'YSA測試收件', '王小·明歐陽', "\u{20BB7}\u{20BB7}\u{20BB7}\u{20BB7}\u{20BB7}\u{20BB7}" ];
	$fits     = [ '王小明', '歐陽王小明', 'YS測試收', 'YS測試收件', str_repeat( 'a', 10 ), '0123456789', 'Chen Ming', '', '  歐陽王小明  ' ];
	$cell( 'B1', static function () use ( $check, $preflight, $create, $reply, $released, $say, $too_long ): void {
		$wrong = [];
		foreach ( $too_long as $name ) {
			$told = $preflight( $name );
			[ $result, $sent ] = $create( $reply( 200, [ 'Status' => 'SUCCESS' ] ), [ 'receiver_name' => $name ] );
			if ( $say !== $told || 0 !== $sent || ! $released( $result ) || $told !== $result['message'] ) { $wrong[ $name ] = [ $told, $sent, $result ]; }
		}
		$check( [] === $wrong, 'B1 a name newebpay does not take is not sent; the sentence says both limits', $wrong );
	} );
	$cell( 'B2', static function () use ( $check, $preflight, $create, $reply, $fits ): void {
		$wrong = [];
		foreach ( $fits as $name ) {
			[ , $sent, $asked ] = $create( $reply( 200, [ 'Status' => 'SUCCESS' ] ), [ 'receiver_name' => $name ] );
			if ( '' !== $preflight( $name ) || 1 !== $sent || trim( $name ) !== ( $asked['UserName'] ?? null ) ) { $wrong[ $name ] = [ $preflight( $name ), $sent, $asked ]; }
		}
		$check( [] === $wrong, 'B2 a name that fits is sent as it is', $wrong );
	} );

	$cell( 'B3', static function () use ( $check, $preflight, $create, $reply, $released, $say, $say_phone ): void {
		$wrong = [];
		foreach ( [ '', '12345', '091234567', '09123456789', '+886912345678', '0912-345-67', '沒有' ] as $phone ) {
			$told = $preflight( '王小明', $phone );
			[ $result, $sent ] = $create( $reply( 200, [ 'Status' => 'SUCCESS' ] ), [ 'receiver_phone' => $phone ] );
			if ( $say_phone !== $told || 0 !== $sent || ! $released( $result ) || $told !== $result['message'] ) { $wrong[ $phone ] = [ $told, $sent, $result ]; }
		}
		$check( [] === $wrong, 'B3 a phone number that is not 10 digits is not sent; the sentence says where to change it', $wrong );
		$check( $say . $say_phone === $preflight( '歐陽王小明君', '12345' ), 'B4 a name and a phone number that are both wrong are told at once', $preflight( '歐陽王小明君', '12345' ) );
	} );
	$cell( 'B5', static function () use ( $check, $preflight, $create, $reply ): void {
		$wrong = [];
		foreach ( [ '0912345678' => '0912345678', '0912-345-678' => '0912345678', ' 0912 345 678 ' => '0912345678', '(02)2345-6789' => '0223456789' ] as $phone => $digits ) {
			[ , $sent, $asked ] = $create( $reply( 200, [ 'Status' => 'SUCCESS' ] ), [ 'receiver_phone' => (string) $phone ] );
			if ( '' !== $preflight( '王小明', (string) $phone ) || 1 !== $sent || $digits !== ( $asked['UserTel'] ?? null ) ) { $wrong[ $phone ] = [ $preflight( '王小明', (string) $phone ), $sent, $asked ]; }
		}
		$check( [] === $wrong, 'B5 a phone number of 10 digits is sent as digits, whatever it begins with', $wrong );
	} );

	// ── C：訂單頁 ─────────────────────────────────────────────────────────────────────────────────────
	$cell( 'C1', static function () use ( $check, $reset, $say, $say_phone ): void {
		$seen = [];
		foreach ( [
			'long name'      => [ 'shipping_method_id' => 'ys_ec_newebpay_ship_711_c2c', 'shipping_name' => '【YS測試】D收件', 'shipping_phone' => '0912345678' ],
			'short phone'    => [ 'shipping_method_id' => 'ys_ec_newebpay_ship_711_c2c', 'shipping_name' => '王小明', 'shipping_phone' => '12345' ],
			'name that fits' => [ 'shipping_method_id' => 'ys_ec_newebpay_ship_711_c2c', 'shipping_name' => '王小明', 'shipping_phone' => '0912-345-678' ],
			'other carrier'  => [ 'shipping_method_id' => 'ys_ec_ecpay_ship_711_c2c', 'shipping_name' => '【YS測試】D收件' ],
			'no carrier'     => [ 'shipping_name' => '【YS測試】D收件' ],
		] as $case => $fields ) {
			$reset();
			Hint::enqueue( (object) ( $fields + [ 'id' => 57 ] ) );
			$seen[ $case ] = [ $GLOBALS['nw']['scripts'], $GLOBALS['nw']['data'] ];
		}
		$handle = 'ys-ec-newebpay-order-shipment';
		$check( [ $handle => [ YS_CART_NEWEBPAY_URL . 'assets/js/admin/newebpay-order-shipment.js', [], '1.1.3', true ] ] === $seen['long name'][0] && [ $handle => [ 'ysNewebpayOrderShipment', [ 'refusal' => $say ] ] ] === $seen['long name'][1],
			'C1 the order page gets the sentence when the name of this order is too long', $seen['long name'] );
		$check( [ $handle => [ 'ysNewebpayOrderShipment', [ 'refusal' => $say_phone ] ] ] === $seen['short phone'][1], 'C1 so it does when the phone number is not 10 digits', $seen['short phone'] );
		unset( $seen['long name'], $seen['short phone'] );
		$check( [ [ [], [] ] ] === array_values( array_unique( array_values( $seen ), SORT_REGULAR ) ), 'C2 other orders get nothing', $seen );
	} );
	$cell( 'C3', static function () use ( $check, $say ): void {
		$ours  = (object) [ 'provider' => 'newebpay' ];
		$other = (object) [ 'provider' => 'ecpay' ];
		$got   = [ Hint::failure_reason( '前置驗證未通過：' . $say, 57, $ours ), Hint::failure_reason( '取貨人姓名長度過長', 57, $ours ), Hint::failure_reason( '前置驗證未通過：x', 57, $other ), Hint::failure_reason( null, 57, $ours ), Hint::failure_reason( '前置驗證未通過：x', 57, null ) ];
		$check( [ $say, '取貨人姓名長度過長', '前置驗證未通過：x', null, '前置驗證未通過：x' ] === $got, 'C3 the reason under "last time" is the sentence itself; reasons of other carriers are left alone', $got );
	} );

	// ── D：升級前就停住的訂單 ─────────────────────────────────────────────────────────────────────────
	$row  = static fn ( int $id, string $note, array $more = [] ): array => $more + [ 'id' => $id, 'order_id' => 1000 + $id, 'operation_key' => 'op' . $id, 'provider' => 'newebpay', 'state' => 'indeterminate', 'note' => $note, 'label_id' => null, 'provider_trade_no' => null ];
	$fill = static function ( array $rows ): void { foreach ( $rows as $r ) { $GLOBALS['wpdb']->attempts[ $r['id'] ] = $r; } };
	$cell( 'D1', static function () use ( $check, $reset, $row, $fill, $refusals ): void {
		$reset();
		$notes = array_values( $refusals );
		$fill( array_map( static fn ( int $i ): array => $row( $i + 1, $notes[ $i ] ), array_keys( $notes ) ) );
		// 說明的空白和手冊印的不一樣也認得。
		$fill( [ $row( 40, ' 加密資料有誤，請確認Hash_Key與Hash_IV是否正確' ), $row( 41, '不允許IP' ) ] );
		$before = $GLOBALS['wpdb']->attempts;
		Refusal::release_recorded();
		$after = $GLOBALS['wpdb']->attempts;
		$check( [ 'terminal_failed' ] === array_values( array_unique( array_column( $after, 'state' ) ) ) && array_column( $before, 'note' ) === array_column( $after, 'note' ),
			'D1 an order that stopped because newebpay refused is opened again, and its reason stays', array_filter( $after, static fn ( array $r ): bool => 'terminal_failed' !== $r['state'] ) );
	} );
	$cell( 'D2', static function () use ( $check, $reset, $row, $fill ): void {
		$reset();
		$fill( [
			$row( 1, 'cURL error 28: Operation timed out' ), $row( 2, 'NewebPay logistics API request failed.' ), $row( 3, '' ), $row( 4, '已存在相同的商店訂單編號' ), $row( 5, '取寄貨單號失敗' ), $row( 6, '該交易已建立寄貨單資訊' ),
			$row( 7, '系統異常，無法查詢物流訂單資料' ), $row( 8, '藍新回覆的商店訂單編號與送出的不同，建單結果不明，請到藍新後台核對。' ), $row( 9, 'missing provider_trade_no' ), $row( 10, '新增物流訂單失敗，系統異常' ),
			$row( 11, '取貨人姓名長度過長', [ 'label_id' => 9 ] ), $row( 12, '取貨人姓名長度過長', [ 'provider_trade_no' => 'P1' ] ), $row( 13, '取貨人姓名長度過長' ), $row( 14, '取貨人姓名長度過長' ), $row( 15, '取貨人姓名長度過長' ),
			$row( 16, '取貨人姓名長度過長', [ 'provider' => 'ecpay' ] ), $row( 17, '取貨人姓名長度過長', [ 'state' => 'submitted' ] ), $row( 18, '最後一筆：取貨人姓名長度過長' ), $row( 19, '取貨人姓名長度過長', [ 'operation_key' => '' ] ),
		] );
		$GLOBALS['wpdb']->active_labels = [ 1013 => 88, 1014 => null ];
		$GLOBALS['wpdb']->busy          = [ 1015 ];
		$before = $GLOBALS['wpdb']->attempts;
		Refusal::release_recorded();
		$check( $before === $GLOBALS['wpdb']->attempts && [] === Authority::$resolved, 'D2 an unknown result, an order with a shipment, one that cannot be read or is being worked on, and other carriers are not touched', array_diff_assoc( array_column( $GLOBALS['wpdb']->attempts, 'state', 'id' ), array_column( $before, 'state', 'id' ) ) );
	} );
	$cell( 'D3', static function () use ( $check, $reset, $row, $fill ): void {
		$reset();
		$fill( [ $row( 1, '取貨人姓名長度過長' ) ] );
		$GLOBALS['wpdb']->broken = true;
		Refusal::release_recorded();
		$GLOBALS['wpdb']->broken = false;
		$first = Authority::$resolved;
		Refusal::release_recorded();
		$second = Authority::$resolved;
		$reads  = $GLOBALS['wpdb']->reads;
		$fill( [ $row( 2, '取貨人姓名長度過長' ) ] );
		Refusal::release_recorded();
		$check( [ [], [ 'op1' ], [ 'op1' ], $reads ] === [ $first, $second, Authority::$resolved, $GLOBALS['wpdb']->reads ], 'D3 a failed read is tried again; once everything is looked through, the table is not read again', [ $first, $second, Authority::$resolved, $reads ] );

		$reset();
		$fill( array_map( static fn ( int $i ): array => $row( $i, 0 === $i % 2 ? '取貨人姓名長度過長' : 'timed out' ), range( 1, 130 ) ) );
		$steps = [];
		for ( $i = 0; $i < 6; $i++ ) { Refusal::release_recorded(); $steps[] = count( Authority::$resolved ); }
		$check( 65 === end( $steps ) && $steps[0] < 65 && 5 > $GLOBALS['wpdb']->reads, 'D4 many orders are done in a few page loads, none is left out', [ $steps, $GLOBALS['wpdb']->reads ] );
	} );
	$cell( 'D5', static function () use ( $check, $reset, $row, $fill ): void {
		$seen = [];
		foreach ( [ 'ajax' => [ true, true ], 'not a manager' => [ false, false ] ] as $case => [ $ajax, $can ] ) {
			$reset();
			$fill( [ $row( 1, '取貨人姓名長度過長' ) ] );
			$GLOBALS['nw']['ajax'] = $ajax;
			$GLOBALS['nw']['can']  = $can;
			Refusal::release_recorded();
			$seen[ $case ] = $GLOBALS['wpdb']->reads;
		}
		$check( [ 'ajax' => 0, 'not a manager' => 0 ] === $seen, 'D5 it runs on an admin page opened by a manager, not in the background requests', $seen );
	} );

	// ── E：掛進 YS CART ───────────────────────────────────────────────────────────────────────────────
	$cell( 'E1', static function () use ( $check, $reset ): void {
		$reset();
		Plugin::instance()->init();
		$hooks = $GLOBALS['nw']['hooks'];
		$check( in_array( [ [ Refusal::class, 'release_recorded' ], 1 ], $hooks['admin_init'] ?? [], true ) && in_array( [ [ Hint::class, 'enqueue' ], 1 ], $hooks['ys_ec_admin_order_detail_sidebar_before_timeline'] ?? [], true )
			&& in_array( [ [ Hint::class, 'failure_reason' ], 3 ], $hooks['ys_ec_shipment_failure_reason'] ?? [], true ), 'E1 the order page, the reason and the upgrade step are connected', array_keys( $hooks ) );
	} );

	echo "RESULT pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
