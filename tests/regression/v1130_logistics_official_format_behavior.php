<?php
/**
 * 1.1.3：藍新超商物流七支 API 的送出與回傳格式，照藍新《物流服務技術串接手冊》（NDNSv1.0.0）與藍新提供的物流範例程式。
 *
 * 跑外掛真碼（物流用戶端、選門市、建單 requester、設定頁）。藍新的回應是替身，不連線。
 *
 *   V  對照值：手冊第 5 章的雜湊範例；tests/fixtures/logistics-official-format/vectors.json 是用 PHP 以外的程式算的，
 *      這裡再用官方範例程式的做法（storeMapAPI.php、createShipmentAPI.php、getShipmentNoAPI.php、printLabelAPI.php、
 *      queryShipmentAPI.php、modifyShipmentAPI.php、traceAPI.php 七支相同）算一次，兩邊要逐字相同。
 *   W  送出：同一組輸入，外掛送出去的「加密前 JSON、加密後字串、雜湊、外層欄位、網址」和官方範例逐字相同。
 *   P  外掛自己組的資料：選門市、建單、列印、查詢、取寄件代碼、修改、追蹤，欄位名稱與順序照官方表單，值都是字串；
 *      額外資料 20 字以內、不重複，而且找得回是哪一次選門市。
 *   R  回傳：七支的回應與貨態通知照手冊的欄位解得開；查詢回來的貨態代碼交得到 YS CART。
 *      選完門市回來的那一頁由外掛自己輸出：先送 text/html 再送內容，瀏覽器才會執行裡面的 script。
 *   M  門市地圖開不起來：顧客看到的是一句中文，不是藍新的原始資料；店家在日誌與設定頁看得到藍新的代碼。
 *   B  後台訂單頁更換門市：地圖記得是替哪一張訂單開的，回來時把訂單編號一起交給訂單頁。
 *   O  以前留下的物流單：查詢與列印不會出錯。
 *   S  設定頁「物流方式」分頁印得出那行紅字（給 --core 才跑）。
 *
 * 用法：php -n -d sys_temp_dir=<暫存夾> -d extension_dir=<ext> -d extension=openssl -d extension=mbstring
 *       tests/regression/v1130_logistics_official_format_behavior.php [--root=<外掛根目錄>] [--core=<YS CART 根目錄>]
 */
declare( strict_types = 1 );

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		public static array $settings = [];
		public static int $writes = 0;
		private static ?self $instance = null;
		public static function get_instance(): self { return self::$instance ??= new self(); }
		public function get_setting( string $key, mixed $default = null ): mixed { return self::$settings[ $key ] ?? $default; }
		public function update_setting( string $key, mixed $value ): bool { ++self::$writes; self::$settings[ $key ] = $value; return true; }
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
		public static function find( int $id ): ?object { return null; }
	}
}
namespace YangSheep\Ecommerce\Handlers {
	final class YSShippingHandler { public static function table(): string { return 'wp_ys_ec_shipping_labels'; } }
}
namespace YangSheep\Ecommerce\Services\Setup {
	final class YSPageResolver { public static function checkout_url(): string { return 'https://shop.example/checkout/'; } }
}
namespace YangSheep\Ecommerce\Services\Shipping {
	final class YSShippingDispatchAuthority {
		public static function with_order_serialization( int $order_id, callable $fn ): array { return [ 'guard' => true, 'result' => $fn() ]; }
		public static function label_callback_authority( int $order_id, int $label_id ): string { return 'current'; }
	}
	final class YSShippingPipelineService {
		public static function advance_from_carrier_status( int $order_id, string $status ): array { return [ 'success' => true ]; }
	}
}
namespace YangSheep\Ecommerce\Api\Storefront {
	final class YSRestResponder {
		public static function success( string $code, string $message, $data = null ): \WP_REST_Response { return new \WP_REST_Response( [ 'success' => true, 'code' => $code, 'message' => $message, 'data' => $data ], 200 ); }
		public static function error( string $code, string $message, int $status = 400, $data = null ): \WP_REST_Response { return new \WP_REST_Response( [ 'success' => false, 'code' => $code, 'message' => $message, 'data' => $data ], $status ); }
	}
}
namespace YangSheep\YSCartNewebpay\Shipping\Newebpay {
	/** 命令列讀不到送出的標頭，在外掛的命名空間裡記下來。 */
	function header( string $line ): void { $GLOBALS['nw']['headers'][] = [ $line, (string) ob_get_contents() ]; }
	class YSNewebpayShipping {
		public function get_id(): string { return 'ys_ec_newebpay_ship_711_c2c'; }
		public function get_trade_type(): string { return '3'; }
		public function get_lgs_type(): string { return 'C2C'; }
		public function get_ship_type(): string { return '1'; }
	}
}
namespace {
	use YangSheep\Ecommerce\Utils\YSLogger as Log;
	use YangSheep\Ecommerce\YSEcommerce as Shop;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings as Settings;
	use YangSheep\YSCartNewebpay\Logistics\Newebpay\YSNewebpayLogisticsClient as Client;
	use YangSheep\YSCartNewebpay\Plugin;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipping;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShippingRequester;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayStoreMapCheck as Check;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayStoreSelector as Selector;

	$opts = getopt( '', [ 'root:', 'core:', 'order-page:' ] );
	$root = rtrim( str_replace( '\\', '/', (string) ( $opts['root'] ?? dirname( __DIR__, 2 ) ) ), '/' );
	$core = rtrim( str_replace( '\\', '/', (string) ( $opts['core'] ?? '' ) ), '/' );
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	// --order-page=<YS CART 版本>：只印出後台更換門市回來的那一頁（子程序用）。
	define( 'YS_ECOMMERCE_VERSION', (string) ( $opts['order-page'] ?? '3.0.6' ) );
	define( 'YS_CART_NEWEBPAY_VERSION', '1.1.3' );

	final class PageDrawn extends \RuntimeException {}
	final class PageStopped extends \RuntimeException {}
	final class WP_Error {
		public function __construct( private string $code = '', private string $message = '' ) {}
		public function get_error_message(): string { return $this->message; }
	}
	final class WP_REST_Request {
		public function __construct( private array $params, private array $headers = [] ) {}
		public function get_header( string $key ): ?string { return $this->headers[ $key ] ?? null; }
		public function get_params(): array { return $this->params; }
		public function get_body(): string { return http_build_query( $this->params ); }
	}
	final class WP_REST_Response {
		public function __construct( private mixed $data = null, private int $status = 200 ) {}
		public function get_data(): mixed { return $this->data; }
		public function get_status(): int { return $this->status; }
	}
	final class NwWpdb {
		public string $last_error = '';
		public string $options = 'wp_options';
		public array $labels = [];
		public function prepare( string $sql, mixed ...$args ): array { return [ $sql, $args ]; }
		public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }
		public function get_results( array $query, string $output = 'OBJECT' ): array {
			if ( ! str_contains( $query[0], 'wp_ys_ec_shipping_labels' ) ) { return []; }
			return array_values( array_map( static fn ( array $l ): object => (object) $l, array_filter( $this->labels, static fn ( array $l ): bool => $l['provider_trade_no'] === $query[1][1] ) ) );
		}
	}
	$wpdb = new NwWpdb();
	$GLOBALS['nw'] = [ 'http' => [], 'reply' => null, 'transients' => [], 'uuid' => 0, 'can' => false ];

	function __( string $text, string $domain = '' ): string { return $text; }
	function esc_html__( string $text, string $domain = '' ): string { return esc_html( $text ); }
	function esc_html( mixed $v ): string { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' ); }
	/** 選完門市回來的頁面：先算要回去的網址，最後才印本站網址；印到本站網址時停下，門市資料與標頭都已送出。 */
	function esc_url_raw( string $url ): string { return $GLOBALS['nw']['back_to'] = $url; }
	/** 和 WordPress 一樣把 & 換成 &#038;（只適合放在 HTML 屬性，放進 script 網址會斷在 #）。 */
	function esc_url( string $url ): string {
		if ( home_url() === $url ) { throw new PageDrawn( (string) $GLOBALS['nw']['back_to'] ); }
		return $GLOBALS['nw']['back_to'] = str_replace( '&', '&#038;', $url );
	}
	function sanitize_text_field( mixed $v ): string { return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
	function sanitize_key( mixed $v ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
	function sanitize_email( string $v ): string { return trim( $v ); }
	function is_email( string $v ): bool { return false !== filter_var( $v, FILTER_VALIDATE_EMAIL ); }
	function absint( mixed $v ): int { return abs( (int) $v ); }
	function rest_url( string $path = '' ): string { return 'https://shop.example/wp-json/' . $path; }
	function wp_parse_url( string $url, int $part = -1 ): mixed { return parse_url( $url, $part ); }
	function admin_url( string $path = '' ): string { return 'https://shop.example/wp-admin/' . $path; }
	function home_url( string $path = '' ): string { return 'https://shop.example' . $path; }
	function get_option( string $name, mixed $default = false ): mixed { return 'admin_email' === $name ? 'owner@shop.example' : $default; }
	function wp_json_encode( mixed $v, int $flags = 0 ): string|false { return json_encode( $v, $flags ); }
	function current_time( string $type ): string|int { return 'timestamp' === $type ? time() : '2026-12-23 12:00:00'; }
	function get_current_user_id(): int { return 0; }
	function current_user_can( string $cap ): bool { return $GLOBALS['nw']['can']; }
	function wp_generate_uuid4(): string { return sprintf( '%08d-0000-4000-8000-000000000000', ++$GLOBALS['nw']['uuid'] ); }
	function wp_generate_password( int $length = 12, bool $special = true, bool $extra = false ): string { return substr( bin2hex( random_bytes( $length ) ), 0, $length ); }
	function set_transient( string $key, mixed $value, int $ttl = 0 ): bool { $GLOBALS['nw']['transients'][ $key ] = $value; $GLOBALS['nw']['ttl'][ $key ] = $ttl; return true; }
	function get_transient( string $key ): mixed { return $GLOBALS['nw']['transients'][ $key ] ?? false; }
	function delete_transient( string $key ): bool { unset( $GLOBALS['nw']['transients'][ $key ] ); return true; }
	function maybe_unserialize( mixed $v ): mixed { return $v; }
	function wp_validate_redirect( string $url, string $fallback ): string { return str_starts_with( $url, 'https://shop.example/' ) ? $url : $fallback; }
	/** 和 WordPress 一樣，同名的參數換掉、不重複加。 */
	function add_query_arg( array $args, string $url ): string {
		[ $base, $query ] = explode( '?', $url, 2 ) + [ 1 => '' ];
		parse_str( $query, $have );
		return $base . '?' . http_build_query( array_replace( $have, $args ) );
	}
	function wp_die( string $message = '', string $title = '', array $args = [] ): void { throw new PageStopped( $message ); }
	function is_wp_error( mixed $v ): bool { return $v instanceof WP_Error; }
	function wp_remote_post( string $url, array $args = [] ): mixed {
		$GLOBALS['nw']['http'][] = [ $url, $args ];
		return $GLOBALS['nw']['reply'] instanceof Closure ? $GLOBALS['nw']['reply']( $url, $args ) : $GLOBALS['nw']['reply'];
	}
	function wp_remote_retrieve_response_code( mixed $r ): int { return (int) ( $r['response']['code'] ?? 0 ); }
	function wp_remote_retrieve_body( mixed $r ): string { return (string) ( $r['body'] ?? '' ); }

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
	/** 一格出例外不影響後面的格。 */
	$cell = static function ( string $label, callable $body ) use ( $check ): void {
		try { $body(); } catch ( \Throwable $e ) { $check( false, $label, [ get_class( $e ), $e->getMessage(), basename( $e->getFile() ) . ':' . $e->getLine() ] ); }
	};

	$vectors = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/logistics-official-format/vectors.json' ), true, 512, JSON_THROW_ON_ERROR );
	$key     = $vectors['key'];
	$iv      = $vectors['iv'];
	$uid     = $vectors['uid'];
	$apis    = $vectors['apis'];
	$method  = 'ys_ec_newebpay_ship_711_c2c';
	$ok_mart = 'ys_ec_newebpay_ship_ok_c2c';

	$reset = static function () use ( $key, $iv, $uid, $method, $ok_mart ): void {
		Shop::$settings = [
			'ys_ec_newebpay_enabled' => '1', 'ys_ec_newebpay_test_mode' => '1', 'ys_ec_newebpay_merchant_id' => $uid, 'ys_ec_newebpay_hash_key' => $key, 'ys_ec_newebpay_hash_iv' => $iv,
			'shipping_' . $method . '_enabled' => '1', 'shipping_' . $ok_mart . '_enabled' => '1',
		];
		Shop::$writes = 0;
		Log::$entries = [];
		$GLOBALS['nw'] = [ 'http' => [], 'reply' => [ 'response' => [ 'code' => 200 ], 'body' => '' ], 'transients' => [], 'uuid' => 0, 'can' => false ];
		$GLOBALS['wpdb']->labels = [];
	};
	$reset();

	/** 官方範例程式：整包表單 json_encode，AES-256-CBC（標準補位），轉十六進位，再算雜湊。 */
	$official = static function ( array $form, string $key, string $iv ): array {
		$data   = json_encode( $form );
		$edata  = bin2hex( (string) openssl_encrypt( $data, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv ) );
		$hashs  = 'HashKey=' . $key . '&' . $edata . '&HashIV=' . $iv;
		return [ 'json' => $data, 'encrypt' => $edata, 'hash' => strtoupper( hash( 'sha256', $hashs ) ) ];
	};
	/** 藍新那一端解開我們送出的內容：標準補位，解不開就是空字串。 */
	$open = static fn ( string $encrypt ): string => (string) openssl_decrypt( (string) @hex2bin( $encrypt ), 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
	/** 藍新的回應：外層欄位照手冊，內層照範例程式的做法加密；$pad32 用 32 位元組補位（官方 return_url.php 解的就是這一種）。 */
	$answer = static function ( array $inner, string $status = 'SUCCESS', string $message = '', bool $pad32 = false ) use ( $official, $uid, $key, $iv ): array {
		$box = $official( $inner, $key, $iv );
		if ( $pad32 ) {
			$pad            = 32 - strlen( $box['json'] ) % 32;
			$box['encrypt'] = bin2hex( (string) openssl_encrypt( $box['json'] . str_repeat( chr( $pad ), $pad ), 'AES-256-CBC', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv ) );
			$box['hash']    = strtoupper( hash( 'sha256', 'HashKey=' . $key . '&' . $box['encrypt'] . '&HashIV=' . $iv ) );
		}
		return [ 'Status' => $status, 'Message' => $message, 'UID' => $uid, 'Version' => '1.0', 'EncryptData' => $box['encrypt'], 'HashData' => $box['hash'], 'Encoding' => '' ];
	};
	$reply = static fn ( int $code, array|string $body ): array => [ 'response' => [ 'code' => $code ], 'body' => is_array( $body ) ? (string) json_encode( $body ) : $body ];
	$sent  = static function ( int $index = 0 ) use ( $open ): array {
		$call = $GLOBALS['nw']['http'][ $index ] ?? [ '', [] ];
		parse_str( (string) ( $call[1]['body'] ?? '' ), $form );
		return [ 'url' => $call[0], 'form' => $form, 'json' => $open( (string) ( $form['EncryptData_'] ?? '' ) ) ];
	};
	$client    = static fn (): Client => new Client();
	$requester = static fn (): YSNewebpayShippingRequester => new YSNewebpayShippingRequester( new YSNewebpayShipping() );
	$logged    = static fn ( string $level = '' ): array => array_values( array_filter( Log::$entries, static fn ( array $e ): bool => '' === $level || $level === $e[0] ) );
	$text      = static fn ( mixed $v ): string => (string) json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

	// ── V：對照值 ─────────────────────────────────────────────────────────────────────────────────────
	$check( '5C6C504A2F2B2E3EB5CA80998F626307ACD327AC6DCE4FF84F86B021988B2576'
		=== ( new Client( [ 'uid' => 'x', 'hash_key' => '12345678901234567890123456789012', 'hash_iv' => '12345678' ] ) )->generate_hash_data( 'AAAABBBBCCCCDDDD' ),
		'V1 the hash example of the manual (chapter 5)' );
	$wrong = [];
	foreach ( $apis as $api => $vector ) {
		if ( [ 'json' => $vector['json'], 'encrypt' => $vector['encrypt'], 'hash' => $vector['hash'] ] !== $official( $vector['form'], $key, $iv ) ) { $wrong[] = $api; }
	}
	$check( 7 === count( $apis ) && [] === $wrong, 'V2 the stored vectors are what the official sample programs produce, for all seven APIs', $wrong );

	// ── W：同一組輸入，外掛送出去的要和官方範例逐字相同 ───────────────────────────────────────────────
	$calls = [ 'createShipment' => 'create_shipment', 'getShipmentNo' => 'get_shipment_no', 'queryShipment' => 'query_shipment', 'modifyShipment' => 'modify_shipment', 'trace' => 'trace', 'storeMap' => 'store_map', 'printLabel' => 'print_label' ];
	foreach ( $apis as $api => $vector ) {
		$cell( "W {$api}", static function () use ( $api, $vector, $calls, $check, $reset, $client, $sent, $uid, $open ): void {
			$reset();
			// 給的順序打亂、金額給數字、不給固定欄位：順序、型別與固定欄位由外掛照官方表單補好。
			$input = array_reverse( array_diff_key( $vector['form'], [ 'Version' => 1, 'RespondType' => 1, 'UID_' => 1 ] ), true );
			if ( isset( $input['Amt'] ) ) { $input['Amt'] = (int) $input['Amt']; }
			$input['TimeStamp'] = (int) $input['TimeStamp'];
			$client()->{$calls[ $api ]}( $input );
			$got   = $sent();
			$outer = [ 'UID_' => $uid, 'Version_' => '1.0', 'RespondType_' => 'JSON', 'EncryptData_' => $vector['encrypt'], 'HashData_' => $vector['hash'] ];
			$form  = $got['form'];
			ksort( $form );
			ksort( $outer );
			$check( $vector['json'] === $got['json'], "W {$api}: the text before encryption is the official one", [ $got['json'], $vector['json'] ] );
			$check( $outer === $form && 'https://ccore.newebpay.com/API/Logistic/' . $api === $got['url'], "W {$api}: the address, the outer fields, the encrypted text and the hash are the official ones", $got );
			if ( in_array( $api, [ 'storeMap', 'printLabel' ], true ) ) {
				// 瀏覽器送的表單和伺服器送的是同一份內容。
				$page   = 'storeMap' === $api ? $client()->build_store_map_form( $input ) : $client()->build_print_label_form( $input );
				$fields = $page['fields'];
				ksort( $fields );
				$check( $outer === $fields && $got['url'] === $page['action_url'], "W {$api}: the form the browser submits is the same", $page );
			}
		} );
	}
	$cell( 'W key with spaces', static function () use ( $check, $apis, $key, $iv, $uid ): void {
		$form = ( new Client( [ 'uid' => $uid, 'hash_key' => " {$key} ", 'hash_iv' => "{$iv}\n", 'test_mode' => '0' ] ) )->build_print_label_form( $apis['printLabel']['form'] );
		$check( $apis['printLabel']['encrypt'] === $form['fields']['EncryptData_'] && $apis['printLabel']['hash'] === $form['fields']['HashData_'] && 'https://core.newebpay.com/API/Logistic/printLabel' === $form['action_url'],
			'W a key pasted with spaces around it gives the same text and the same hash; the live address is core.newebpay.com', $form );
	} );

	// ── P：外掛自己組的資料 ───────────────────────────────────────────────────────────────────────────
	$cell( 'P store map', static function () use ( $check, $reset, $method, $open, $uid ): void {
		$reset();
		$first  = Selector::build_map_form_data( $method, 'default', 'https://shop.example/checkout/' );
		$second = Selector::build_map_form_data( $method, 'default', 'https://shop.example/checkout/' );
		$one    = json_decode( $open( (string) $first['fields']['EncryptData_'] ), true ) ?: [];
		$two    = json_decode( $open( (string) $second['fields']['EncryptData_'] ), true ) ?: [];
		$check( [ 'LgsType', 'ShipType', 'MerchantOrderNo', 'Version', 'TimeStamp', 'RespondType', 'UID_', 'ReturnURL', 'ExtraData' ] === array_keys( $one )
			&& [ 'C2C', '1', '1.0', 'JSON', $uid, 'https://shop.example/wp-json/ys-ecommerce/v1/newebpay/store-callback' ] === [ $one['LgsType'], $one['ShipType'], $one['Version'], $one['RespondType'], $one['UID_'], $one['ReturnURL'] ]
			&& 1 === preg_match( '/^\d{10}$/D', $one['TimeStamp'] ), 'P1 the store map request has the fields of the official form, in its order', $one );
		$extra = (string) ( $one['ExtraData'] ?? '' );
		$no    = (string) ( $one['MerchantOrderNo'] ?? '' );
		$check( 1 === preg_match( '/^[0-9A-Za-z]{16,20}$/D', $extra ) && 1 === preg_match( '/^[0-9A-Za-z]{1,30}$/D', $no ) && str_contains( $no, $extra ) && $extra !== ( $two['ExtraData'] ?? '' ) && $no !== ( $two['MerchantOrderNo'] ?? '' )
			&& $extra === $first['temp_id'], 'P2 the extra data is at most 20 characters, never repeats, and the order number carries it too', [ $extra, $no, $two ] );
		$saved = get_transient( 'ys_ec_newebpay_map_' . $extra );
		$check( is_array( $saved ) && $method === ( $saved['shipping_id'] ?? null ) && $no === ( $saved['merchant_order_no'] ?? null ), 'P3 the 20 characters lead back to this store selection', $saved );
	} );
	$order = [
		'order_id' => 57, 'merchant_trade_no' => 'YSL0123456789ABCDEF0', 'receiver_name' => '王小明', 'receiver_phone' => '0912-345-678', 'receiver_email' => 'buyer@mail.example',
		'receiver_store_id' => '123456', 'product_amount' => 1250, 'product_name' => '蛋糕／草莓 6入/盒',
	];
	$cell( 'P create', static function () use ( $check, $reset, $requester, $sent, $answer, $reply, $order ): void {
		$reset();
		$GLOBALS['nw']['reply'] = $reply( 200, $answer( [ 'MerchantID' => 'MS12345678', 'Amt' => 1250, 'MerchantOrderNo' => $order['merchant_trade_no'], 'TradeNo' => '26122300000000057', 'LgsType' => 'C2C', 'ShipType' => '1', 'StoreID' => '123456', 'TradeType' => '3' ], 'SUCCESS', '建立成功' ) );
		$result = $requester()->create_order( $order );
		$json   = $sent()['json'];
		$data   = json_decode( $json, true ) ?: [];
		unset( $data['TimeStamp'] );
		$check( [ 'LgsType' => 'C2C', 'TradeType' => '3', 'ShipType' => '1', 'MerchantOrderNo' => 'YSL0123456789ABCDEF0', 'Amt' => '1250', 'Version' => '1.0', 'RespondType' => 'JSON', 'UID_' => 'MS12345678',
			'NotifyURL' => 'https://shop.example/wp-json/ys-ecommerce/v1/newebpay/shipping-notify', 'ItemDesc' => '蛋糕／草莓 6入/盒', 'UserName' => '王小明', 'UserTel' => '0912345678', 'UserEmail' => 'buyer@mail.example', 'StoreID' => '123456' ] === $data
			&& str_contains( $json, '\u738b\u5c0f\u660e' ) && str_contains( $json, '6\u5165\/\u76d2' ), 'P4 a shipment is created with the fields of the official form, in its order, every value as text', [ $json, $data ] );
		$check( true === ( $result['success'] ?? null ) && '26122300000000057' === ( $result['provider_trade_no'] ?? null ) && '' === ( $result['tracking_no'] ?? null ) && 'created' === ( $result['status'] ?? null ),
			'R2 the answer of creating a shipment: the newebpay trade number is kept, the label is "created" (the answer has no status of its own)', $result );
	} );
	$label = static fn ( string $trade, string $merchant, int $order_id = 57 ): array => [ 'id' => 9, 'order_id' => $order_id, 'provider' => 'newebpay', 'shipping_method' => 'ys_ec_newebpay_ship_711_c2c', 'provider_trade_no' => $trade, 'merchant_trade_no' => $merchant, 'is_cancelled' => 0, 'status' => 'created' ];
	$cell( 'P print', static function () use ( $check, $reset, $requester, $open, $label ): void {
		$reset();
		$GLOBALS['wpdb']->labels = [ $label( 'P1', 'YSL0123456789ABCDEF0' ), $label( 'P2', 'YSLAAAAAAAAAAAAAAAA0' ) ];
		$print = get_transient( $requester()->get_print_url( [ 'P1', 'P2' ] ) );
		$json  = $open( (string) ( $print['fields']['EncryptData_'] ?? '' ) );
		$check( 1 === preg_match( '/^\{"LgsType":"C2C","ShipType":"1","MerchantOrderNo":\["YSL0123456789ABCDEF0","YSLAAAAAAAAAAAAAAAA0"\],"Version":"1\.0","TimeStamp":"\d{10}","RespondType":"JSON","UID_":"MS12345678"\}$/D', $json ),
			'P5 labels are printed with the order numbers as a list, not as text', $json );
	} );
	$cell( 'P others', static function () use ( $check, $reset, $requester, $sent ): void {
		$reset();
		$requester()->get_shipment_no( [ 'YSL0123456789ABCDEF0', '', 'YSLAAAAAAAAAAAAAAAA0' ] );
		$requester()->query_status( 'P1', [ 'merchant_trade_no' => 'YSL0123456789ABCDEF0', 'order_id' => 57, 'provider_trade_no' => 'P1' ] );
		$requester()->trace( 'YSL0123456789ABCDEF0' );
		$requester()->modify_order( 'YSL0123456789ABCDEF0', [ 'receiver_name' => '王小明', 'receiver_phone' => '0912345678', 'receiver_email' => 'buyer@mail.example', 'receiver_store_id' => '123456' ] );
		$tail = ',"Version":"1.0","TimeStamp":"T","RespondType":"JSON","UID_":"MS12345678"}';
		$got  = array_map( static fn ( int $i ): string => (string) preg_replace( '/"TimeStamp":"\d{10}"/', '"TimeStamp":"T"', $sent( $i )['json'] ), [ 0, 1, 2, 3 ] );
		$check( [
			'{"MerchantOrderNo":["YSL0123456789ABCDEF0","YSLAAAAAAAAAAAAAAAA0"]' . $tail,
			'{"MerchantOrderNo":"YSL0123456789ABCDEF0"' . $tail,
			'{"MerchantOrderNo":"YSL0123456789ABCDEF0"' . $tail,
			'{"UID_":"MS12345678","MerchantOrderNo":"YSL0123456789ABCDEF0","LgsType":"C2C","ShipType":"1","UserName":"\u738b\u5c0f\u660e","UserTel":"0912345678","UserEmail":"buyer@mail.example","StoreID":"123456","Version":"1.0","TimeStamp":"T","RespondType":"JSON"}',
		] === $got, 'P6 shipment numbers, the query, the history and the change of receiver use the official fields', $got );
	} );

	// ── R：回傳 ───────────────────────────────────────────────────────────────────────────────────────
	$store = [ 'LgsType' => 'C2C', 'ShipType' => '1', 'MerchantOrderNo' => '', 'StoreName' => '台北門市', 'StoreTel' => '02-12345678', 'StoreAddr' => '台北市信義區信義路五段 7 號', 'StoreID' => '123456', 'ExtraData' => '' ];
	foreach ( [ 'R1a with the extra data' => false, 'R1b with only the order number' => true ] as $label_text => $no_extra ) {
		$cell( $label_text, static function () use ( $label_text, $no_extra, $check, $reset, $method, $open, $answer, $store ): void {
			$reset();
			$form  = Selector::build_map_form_data( $method, 'cold', 'https://shop.example/checkout/?step=2' );
			$asked = json_decode( $open( (string) $form['fields']['EncryptData_'] ), true ) ?: [];
			$back  = $answer( [ 'MerchantOrderNo' => $asked['MerchantOrderNo'] ?? '', 'ExtraData' => $no_extra ? '' : ( $asked['ExtraData'] ?? '' ) ] + $store, 'SUCCESS', '', true );
			// WordPress 的 REST 回應已先送這兩個標頭。
			$GLOBALS['nw']['headers'] = [ [ 'Content-Type: application/json; charset=UTF-8', '' ], [ 'X-Content-Type-Options: nosniff', '' ] ];
			ob_start();
			try { Selector::handle_store_callback( new WP_REST_Request( $back ) ); $end = 'returned'; } catch ( PageDrawn $e ) { $end = $e->getMessage(); } catch ( PageStopped $e ) { $end = 'stopped: ' . $e->getMessage(); }
			$page  = (string) ob_get_clean();
			$types = array_values( array_filter( $GLOBALS['nw']['headers'], static fn ( array $h ): bool => 1 === preg_match( '/^content-type:/i', $h[0] ) ) );
			$check( [ 'Content-Type: text/html; charset=UTF-8', '' ] === array_map( 'trim', end( $types ) ) && str_contains( $page, '<!doctype html>' ) && str_contains( $page, '"store_id":"123456"' ),
				$label_text . ': the page after choosing a store is sent as text/html, before any of its content', [ $types, substr( $page, 0, 200 ) ] );
			$saved = get_transient( 'ys_ec_newebpay_store_' . $form['temp_id'] );
			$check( 'https://shop.example/checkout/?step=2&cart_scope=cold' === $end && is_array( $saved ) && [ '123456', '台北門市', '台北市信義區信義路五段 7 號', '02-12345678', $method ] === [ $saved['store_id'], $saved['store_name'], $saved['store_address'], $saved['store_phone'], $saved['shipping_id'] ]
				&& false === get_transient( 'ys_ec_newebpay_map_' . $form['temp_id'] ), $label_text . ': the chosen store comes back to the page it was chosen from', [ $end, $saved ] );
		} );
	}
	$cell( 'R1c', static function () use ( $check, $root ): void {
		$pages = $bare = [];
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			foreach ( 'php' === $file->getExtension() ? preg_split( '/\bfunction\s+(?=\w+\s*\()/', (string) file_get_contents( (string) $file ) ) : [] as $body ) {
				if ( 1 !== preg_match( '/<!doctype|<html/i', $body, $html, PREG_OFFSET_CAPTURE ) ) { continue; }
				$pages[] = $file->getFilename() . ':' . strtok( $body, '(' );
				$sent_at = strpos( $body, "\theader( 'Content-Type: text/html; charset=UTF-8' );" );
				if ( false === $sent_at || $sent_at > $html[0][1] ) { $bare[] = end( $pages ); }
			}
		}
		$check( [] === $bare && in_array( 'YSNewebpayStoreSelector.php:render_callback_page', $pages, true ), 'R1c every page the plugin prints by itself sends text/html first', [ $pages, $bare ] );
	} );
	$cell( 'R3 to R7', static function () use ( $check, $reset, $client, $requester, $answer, $reply, $official, $key, $iv ): void {
		$ask = [ 'merchant_trade_no' => 'YSL0123456789ABCDEF0', 'order_id' => 57, 'provider_trade_no' => 'P1' ];
		$row = [ 'MerchantID' => 'MS12345678', 'LgsType' => 'C2C', 'TradeNo' => 'P1', 'MerchantOrderNo' => 'YSL0123456789ABCDEF0', 'Amt' => 1250, 'ItemDesc' => '蛋糕', 'NotifyURL' => 'https://shop.example/', 'LgsNo' => 'F123456789', 'StorePrintNo' => 'S1',
			'collectionAmt' => 0, 'TradeType' => '3', 'Type' => '1', 'ShopDate' => '2026-12-23', 'UserName' => '王小明', 'UserTel' => '0912345678', 'UserEmail' => 'buyer@mail.example', 'StoreID' => '123456', 'ShipType' => '1', 'StoreName' => '台北門市' ];

		$reset();
		$lists = [ 'SUCCESS' => [ [ 'MerchantOrderNo' => 'YSL0123456789ABCDEF0', 'ErrorCode' => 'SUCCESS', 'LgsNo' => 'F123456789', 'StorePrintNo' => 'S1', 'ShipType' => '1', 'LgsType' => 'C2C' ] ], 'ERROR' => [ [ 'MerchantOrderNo' => 'YSLAAAAAAAAAAAAAAAA0', 'ErrorCode' => '2101' ] ] ];
		$GLOBALS['nw']['reply'] = $reply( 200, $answer( $lists ) );
		$got = $requester()->get_shipment_no( [ 'YSL0123456789ABCDEF0', 'YSLAAAAAAAAAAAAAAAA0' ] );
		$check( true === $got['success'] && $lists === $got['data'], 'R3 shipment numbers: both lists of the answer are read', $got );

		foreach ( [ 'RetId' => false, 'Retld' => true ] as $name => $pad32 ) {
			// 手冊的欄位表把 RetId 印成 Retld（第四個字母是小寫 L），兩種都要讀得到。
			$reset();
			$GLOBALS['nw']['reply'] = $reply( 200, $answer( $row + [ $name => '5', 'RetString' => '商品已送達門市' ], 'SUCCESS', '查詢成功', $pad32 ) );
			$got = $requester()->query_status( 'P1', $ask );
			$raw = is_array( $got['data'] ?? null ) ? $got['data'] : [];
			// YS CART 按「查詢狀態」時，從 data 的這三欄依序讀貨態代碼。
			$seen = $raw['ShipStatus'] ?? $raw['LogisticsStatus'] ?? $raw['Status'] ?? '';
			$check( true === ( $got['success'] ?? null ) && '5' === $got['status'] && '商品已送達門市' === $got['status_text'] && 'F123456789' === $got['tracking_no'] && '5' === $seen,
				"R4 the query answer ({$name}): the status code, its text and the shipment number are read, and YS CART finds the status code", $got );
		}
		$reset();
		$GLOBALS['nw']['reply'] = $reply( 200, $answer( $row ) );
		$got = $requester()->query_status( 'P1', $ask );
		$raw = is_array( $got['data'] ?? null ) ? $got['data'] : [];
		$check( true === ( $got['success'] ?? null ) && '' === $got['status'] && '' === ( $raw['ShipStatus'] ?? $raw['LogisticsStatus'] ?? $raw['Status'] ?? '' ), 'R4 a query answer without a status code does not become the status "SUCCESS"', $got );

		$reset();
		$GLOBALS['nw']['reply'] = $reply( 200, $answer( [ 'LgsType' => 'C2C', 'MerchantOrderNo' => 'YSL0123456789ABCDEF0', 'LgsNo' => 'F123456789', 'TradeType' => '3', 'ShipType' => '1',
			'History' => [ [ 'Retld' => '1', 'RetString' => '訂單處理中', 'EventTime' => '2026-12-23 10:00:00' ], [ 'RetId' => '5', 'RetString' => '商品已送達門市', 'EventTime' => '2026-12-24 10:00:00' ] ] ] ) );
		$got = $requester()->trace( 'YSL0123456789ABCDEF0' );
		$check( true === $got['success'] && [ '1', '5' ] === array_column( $got['data']['History'] ?? [], 'RetId' ) && [ '訂單處理中', '商品已送達門市' ] === array_column( $got['data']['History'] ?? [], 'RetString' ), 'R5 the shipment history is read, one line after another', $got );

		$reset();
		$GLOBALS['nw']['reply'] = $reply( 200, $answer( [ 'MerchantID' => 'MS12345678', 'MerchantOrderNo' => 'YSL0123456789ABCDEF0', 'ShipType' => '1', 'LgsType' => 'C2C' ], 'SUCCESS', '修改成功' ) );
		$got = $requester()->modify_order( 'YSL0123456789ABCDEF0', [] );
		$check( true === $got['success'] && 'YSL0123456789ABCDEF0' === ( $got['data']['MerchantOrderNo'] ?? null ), 'R6 the answer of changing the receiver is read', $got );

		$notice = [ 'LgsType' => 'C2C', 'MerchantOrderNo' => 'YSL0123456789ABCDEF0', 'LgsNo' => 'F123456789', 'TradeType' => '3', 'ShipType' => '1', 'Retld' => '6', 'RetString' => '買家已取貨', 'EventTime' => '2026-12-25 10:00:00' ];
		$box    = $official( $notice, $key, $iv );
		$got    = $client()->verify_and_decode_callback( [ 'UID_' => 'MS12345678', 'Version_' => '1.0', 'EncryptData_' => $box['encrypt'], 'HashData_' => $box['hash'] ] );
		$check( is_array( $got ) && [ '6', '買家已取貨', 'F123456789', '2026-12-25 10:00:00' ] === [ $got['RetId'] ?? null, $got['RetString'], $got['LgsNo'], $got['EventTime'] ], 'R7 the status notice is verified and read, with the status code under the name the handler uses', $got );
		$got = $client()->verify_and_decode_callback( [ 'UID_' => 'MS12345678', 'Version_' => '1.0', 'EncryptData_' => $box['encrypt'], 'HashData_' => str_repeat( 'A', 64 ) ], $verified );
		$check( null === $got && false === $verified, 'R9 a notice with the wrong hash is refused, even when its data can be opened', [ $got, $verified ] );
	} );
	$cell( 'R8 refused', static function () use ( $check, $reset, $requester, $reply, $order ): void {
		$reset();
		$GLOBALS['nw']['reply'] = $reply( 200, [ 'Status' => '4104', 'Message' => '加密資料有誤', 'EncryptData' => [], 'HashData' => null ] );
		$got = $requester()->create_order( $order );
		$check( false === ( $got['success'] ?? null ) && '加密資料有誤' === ( $got['message'] ?? null ), 'R8 a refused shipment is a failure with the words of newebpay, whatever the other fields hold', $got );
	} );

	// ── M：門市地圖開不起來 ───────────────────────────────────────────────────────────────────────────
	$customer = '目前無法開啟門市地圖，請改用其他送貨方式，或稍後再試。';
	$plugin   = Plugin::instance();
	$ask_map  = static fn ( string $id, array $more = [] ): array => ( static fn ( WP_REST_Response $r ): array => $r->get_data() + [ 'http' => $r->get_status() ] )( $plugin->newebpay_map_url( new WP_REST_Request( [ 'shipping_id' => $id ] + $more ) ) );
	$notes    = static fn (): array => class_exists( Check::class ) ? Check::store_notes() : [ 'class missing' ];
	$cell( 'M1', static function () use ( $check, $reset, $reply, $ask_map, $method, $customer, $logged, $text, $notes, $sent, $key, $iv ): void {
		$reset();
		$GLOBALS['nw']['reply'] = $reply( 200, [ 'Status' => '4104', 'Message' => '加密資料有誤，請確認Hash_Key與Hash_IV是否正確', 'UID' => 'MS12345678' ] );
		$got = $ask_map( $method );
		$check( false === $got['success'] && $customer === $got['message'] && null === $got['data'] && ! str_contains( $text( $got ), '4104' ) && 400 === $got['http'], 'M1 newebpay refuses the map: the customer reads one plain sentence, no raw answer and no form', $got );
		$errors = $logged( 'error' );
		$check( 1 === count( $errors ) && str_contains( $errors[0][2], '7-ELEVEN C2C 超商取貨' ) && str_contains( $errors[0][2], '藍新回覆 4104，請到藍新後台確認有沒有開通超商物流' ) && str_contains( $errors[0][2], '加密資料有誤' )
			&& ! str_contains( $text( $errors ), $key ) && ! str_contains( $text( $errors ), $iv ), 'M2 the log says which code newebpay answered and what to check, without the keys', $errors );
		$check( 1 === count( $notes() ) && str_contains( $notes()[0], '7-ELEVEN C2C 超商取貨' ) && str_contains( $notes()[0], '藍新回覆 4104，請到藍新後台確認有沒有開通超商物流' ), 'M3 the settings page gets the same line', $notes() );
		$asked = json_decode( $sent()['json'], true ) ?: [];
		$saved = array_filter( array_keys( $GLOBALS['nw']['transients'] ), static fn ( string $k ): bool => str_contains( $k, (string) ( $asked['ExtraData'] ?? '-' ) ) );
		$check( str_ends_with( $sent()['url'], '/storeMap' ) && 10 >= ( $GLOBALS['nw']['http'][0][1]['timeout'] ?? 99 ) && 0 === ( $GLOBALS['nw']['http'][0][1]['redirection'] ?? null ) && '' !== ( $asked['ExtraData'] ?? '' ) && [] === $saved,
			'M4 the site asked newebpay first, with a number of its own that no store selection uses', [ $asked, $saved ] );
	} );
	$cell( 'M5', static function () use ( $check, $reset, $reply, $ask_map, $method, $customer, $notes ): void {
		$wrong = [];
		foreach ( [
			'no such shop'   => [ $reply( 200, [ 'Status' => '1102', 'Message' => '查無合作商店' ] ), '藍新回覆 1102，' ],
			'not opened'     => [ $reply( 200, [ 'Status' => 1104, 'Message' => '無啟用對應物流商服務' ] ), '藍新回覆 1104，' ],
			'HTTP 400 JSON'  => [ $reply( 400, [ 'Status' => '1106', 'Message' => '不允許 IP' ] ), '藍新回覆 1106，' ],
			'as a form'      => [ $reply( 200, 'Status=1108&Message=%E7%B3%BB%E7%B5%B1%E7%95%B0%E5%B8%B8' ), '藍新回覆 1108，' ],
			'HTTP 502'       => [ $reply( 502, '<html>Bad Gateway</html>' ), 'HTTP 502' ],
		] as $name => [ $answer, $say ] ) {
			$reset();
			$GLOBALS['nw']['reply'] = $answer;
			$got = $ask_map( $method );
			if ( $customer !== $got['message'] || null !== $got['data'] || 1 !== count( $notes() ) || ! str_contains( $notes()[0], $say ) ) { $wrong[ $name ] = [ $got, $notes() ]; }
		}
		$check( [] === $wrong, 'M5 every other code, and a broken answer of newebpay, goes the same way', $wrong );
	} );
	$cell( 'M6', static function () use ( $check, $reset, $reply, $ask_map, $method, $ok_mart, $notes, $open, $logged ): void {
		$wrong = [];
		foreach ( [ 'map page' => $reply( 200, '<!doctype html><form action="https://map.example/">' ), 'redirect' => $reply( 302, '' ), 'success' => $reply( 200, [ 'Status' => 'SUCCESS' ] ) ] as $name => $answer ) {
			$reset();
			$GLOBALS['nw']['reply'] = $answer;
			$got  = $ask_map( $method );
			$json = json_decode( $open( (string) ( $got['data']['fields']['EncryptData_'] ?? '' ) ), true ) ?: [];
			if ( true !== $got['success'] || ! is_array( get_transient( 'ys_ec_newebpay_map_' . ( $json['ExtraData'] ?? '' ) ) ) || [] !== $notes() || [] !== $logged() ) { $wrong[ $name ] = [ $got, $notes(), $logged() ]; }
		}
		$check( [] === $wrong, 'M6 when newebpay opens the map the browser gets the form as before, and nothing is logged', $wrong );

		$reset();
		$GLOBALS['nw']['reply'] = $reply( 200, [ 'Status' => '1104', 'Message' => '無啟用對應物流商服務' ] );
		$ask_map( $method );
		$ask_map( $ok_mart );
		$both = $notes();
		$GLOBALS['nw']['transients'] = [];
		$GLOBALS['nw']['reply']      = $reply( 302, '' );
		$opened = $ask_map( $method );
		$left   = $notes();
		$check( 2 === count( $both ) && true === $opened['success'] && 1 === count( $left ) && str_contains( $left[0], 'OK mart' ), 'M7 once the map of one method opens again only its own line goes away', [ $both, $left ] );
		unset( \YangSheep\Ecommerce\YSEcommerce::$settings[ 'shipping_' . $ok_mart . '_enabled' ] );
		$check( [] === $notes(), 'M8 a method that is turned off is not listed', $notes() );
	} );
	$cell( 'M9', static function () use ( $check, $reset, $reply, $ask_map, $method, $notes, $logged ): void {
		$wrong = [];
		foreach ( [ 'no connection' => new WP_Error( 'http', 'cURL error 28: timed out' ), 'turned away' => $reply( 403, '<html>403 Forbidden</html>' ) ] as $name => $answer ) {
			$reset();
			$GLOBALS['nw']['reply'] = $answer;
			$got = $ask_map( $method );
			if ( true !== $got['success'] || [] !== $notes() || 1 !== count( $logged() ) ) { $wrong[ $name ] = [ $got, $notes(), $logged() ]; }
		}
		$check( [] === $wrong, 'M9 when only this server cannot ask, the customer still gets the map; one line is logged', $wrong );
	} );
	$cell( 'M10', static function () use ( $check, $reset, $reply, $ask_map, $method, $customer ): void {
		$reset();
		$GLOBALS['nw']['reply'] = $reply( 302, '' );
		$ask_map( $method );
		$ask_map( $method );
		$good = count( $GLOBALS['nw']['http'] );
		$reset();
		$GLOBALS['nw']['reply'] = $reply( 200, [ 'Status' => '4104', 'Message' => 'x' ] );
		$first  = $ask_map( $method );
		$second = $ask_map( $method );
		$bad    = count( $GLOBALS['nw']['http'] );
		$ttl    = max( array_values( array_filter( $GLOBALS['nw']['ttl'] ?? [], static fn ( string $k ): bool => ! str_starts_with( $k, 'ys_ec_newebpay_map_' ) || str_contains( $k, 'check' ), ARRAY_FILTER_USE_KEY ) ) ?: [ 0 ] );
		$check( [ 1, 1 ] === [ $good, $bad ] && $customer === $first['message'] && $customer === $second['message'] && 0 < $ttl && 60 >= $ttl, 'M10 customers pressing the button again do not make the site ask newebpay every time; a refusal is asked again within a minute', [ $good, $bad, $ttl ] );
	} );
	$cell( 'M11', static function () use ( $check, $reset, $reply, $ask_map, $method, $customer, $logged ): void {
		$seen = [];
		foreach ( [ 'admin' => [ true, 'admin' ], 'visitor saying admin' => [ false, 'admin' ], 'admin on the shop page' => [ true, '' ] ] as $name => [ $can, $context ] ) {
			$reset();
			$GLOBALS['nw']['can']   = $can;
			$GLOBALS['nw']['reply'] = $reply( 200, [ 'Status' => '4104', 'Message' => '加密資料有誤' ] );
			$seen[ $name ] = $ask_map( $method, [ 'context' => $context ] )['message'];
		}
		$check( str_contains( $seen['admin'], '藍新回覆 4104，請到藍新後台確認有沒有開通超商物流' ) && $customer === $seen['visitor saying admin'] && $customer === $seen['admin on the shop page'], 'M11 only a manager changing the store in the order page reads the code', $seen );

		$reset();
		\YangSheep\Ecommerce\YSEcommerce::$settings['ys_ec_newebpay_hash_iv'] = '';
		$got = $ask_map( $method );
		$GLOBALS['nw']['can'] = true;
		$admin = $ask_map( $method, [ 'context' => 'admin' ] );
		$check( $customer === $got['message'] && null === $got['data'] && [] === $GLOBALS['nw']['http'] && 1 <= count( $logged( 'error' ) ) && str_contains( $logged( 'error' )[0][2], '設定' ) && str_contains( $admin['message'], '設定' ),
			'M12 missing API settings: the customer reads the same sentence, the log and the manager read the reason', [ $got, $admin, $logged() ] );
	} );
	$cell( 'M13', static function () use ( $check, $reset, $reply, $ask_map, $method, $notes ): void {
		$reset();
		$GLOBALS['nw']['reply'] = $reply( 200, [ 'Status' => '4104<b>', 'Message' => '<script>x</script>' . str_repeat( '長', 300 ) ] );
		$ask_map( $method );
		$check( 1 === count( $notes() ) && ! str_contains( $notes()[0], '<' ) && 260 > mb_strlen( $notes()[0] ), 'M13 what newebpay says is cleaned and kept short', $notes() );
		$writes = \YangSheep\Ecommerce\YSEcommerce::$writes;
		$GLOBALS['nw']['transients'] = [];
		$ask_map( $method );
		$check( 1 === $writes && 1 === \YangSheep\Ecommerce\YSEcommerce::$writes, 'M14 the same refusal again does not write the setting again', [ $writes, \YangSheep\Ecommerce\YSEcommerce::$writes ] );
		$asked = count( $GLOBALS['nw']['http'] );
		\YangSheep\Ecommerce\YSEcommerce::$settings['ys_ec_newebpay_hash_key'] = str_repeat( 'k', 32 );
		$after = $notes();
		$GLOBALS['nw']['reply'] = $reply( 302, '' );
		$got = $ask_map( $method );
		$check( [] === $after && true === $got['success'] && $asked + 1 === count( $GLOBALS['nw']['http'] ), 'M15 once the API settings change the old line is gone and the next customer is asked anew', [ $after, $got['success'], $asked ] );
	} );

	// ── B：後台訂單頁更換門市 ─────────────────────────────────────────────────────────────────────────
	$order_page = 'https://shop.example/wp-admin/admin.php?page=ys-ec-orders&action=view&id=57';
	/** 在後台訂單頁按「重選超商」：回 [ 地圖記住的資料, 選完門市交回來的資料 ]。 */
	$from_order = static function ( array $body, string $referer ) use ( $reset, $reply, $answer, $store, $method, $plugin, $open ): array {
		$reset();
		$GLOBALS['nw']['reply'] = $reply( 302, '' );
		$form  = $plugin->newebpay_map_url( new WP_REST_Request( [ 'shipping_id' => $method ] + $body, '' === $referer ? [] : [ 'referer' => $referer ] ) )->get_data()['data'];
		$asked = json_decode( $open( (string) ( $form['fields']['EncryptData_'] ?? '' ) ), true ) ?: [];
		$saved = get_transient( 'ys_ec_newebpay_map_' . ( $asked['ExtraData'] ?? '' ) );
		return [ is_array( $saved ) ? $saved : [], $answer( [ 'MerchantOrderNo' => $asked['MerchantOrderNo'] ?? '', 'ExtraData' => $asked['ExtraData'] ?? '' ] + $store, 'SUCCESS', '', true ) ];
	};
	if ( isset( $opts['order-page'] ) ) {
		Selector::handle_store_callback( new WP_REST_Request( $from_order( [ 'context' => 'admin' ], $order_page )[1] ) );
		exit( 3 );
	}
	$cell( 'B1', static function () use ( $check, $from_order, $order_page ): void {
		$kept = [];
		foreach ( [
			'the page it was sent from'      => [ [ 'context' => 'admin' ], $order_page ],
			'the number in the request wins' => [ [ 'context' => 'admin', 'order_id' => '61' ], $order_page ],
			'another admin page'             => [ [ 'context' => 'admin' ], 'https://shop.example/wp-admin/admin.php?page=ys-ec-subscriptions&action=view&id=57' ],
			'no page, no number'             => [ [ 'context' => 'admin' ], '' ],
			'an odd number'                  => [ [ 'context' => 'admin' ], 'https://shop.example/wp-admin/admin.php?page=ys-ec-orders&id[]=57' ],
			'the checkout page'              => [ [], 'https://shop.example/checkout/?page=ys-ec-orders&id=57' ],
		] as $case => [ $body, $referer ] ) {
			$saved         = $from_order( $body, $referer )[0];
			$kept[ $case ] = [ $saved['context'] ?? '', $saved['order_id'] ?? 0 ];
		}
		$check( [ 'the page it was sent from' => [ 'admin', 57 ], 'the number in the request wins' => [ 'admin', 61 ], 'another admin page' => [ 'admin', 0 ], 'no page, no number' => [ 'admin', 0 ], 'an odd number' => [ 'admin', 0 ], 'the checkout page' => [ '', 0 ] ] === $kept,
			'B1 the map opened in the order page remembers which order it is for; the checkout page has none', $kept );
	} );
	$cell( 'B2', static function () use ( $check, $root ): void {
		$pages = [];
		foreach ( [ '3.0.5', '3.0.6', '3.0.7' ] as $version ) {
			$process = proc_open( [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), '-d', 'extension_dir=' . ini_get( 'extension_dir' ), '-d', 'extension=openssl', '-d', 'extension=mbstring', __FILE__, '--root=' . $root, '--order-page=' . $version ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $root, null, [ 'bypass_shell' => true ] );
			$out     = (string) stream_get_contents( $pipes[1] );
			$err     = (string) stream_get_contents( $pipes[2] );
			$pages[ $version ] = [ proc_close( $process ), $err, $out, 1 === preg_match( '/\bvar store = (\{.*\});/', $out, $m ) ? json_decode( $m[1], true ) : null, 1 === preg_match( '/\bvar replies = (true|false);/', $out, $m ) ? $m[1] : '' ];
		}
		$wrong = array_filter( $pages, static fn ( array $p ): bool => 0 !== $p[0] || '' !== $p[1] || 57 !== ( $p[3]['order_id'] ?? null ) || '123456' !== ( $p[3]['store_id'] ?? null ) || '台北門市' !== ( $p[3]['store_name'] ?? null )
			|| ! str_contains( $p[2], 'var orderId = 57;' ) || [] !== array_filter( [ '門市選擇完成，正在關閉視窗...', '門市沒有改成功，請回訂單頁再選一次。', '沒有收到訂單頁的回覆。請回訂單頁看目前的取貨門市；還沒有換的話，請再選一次。' ], static fn ( string $said ): bool => ! str_contains( $p[2], 'say(' . json_encode( $said ) . ')' ) ) || str_contains( $p[2], 'ys_ec_selected_store' ) || str_contains( $p[2], 'location.replace' ) );
		$check( [] === $wrong, 'B2 the page after choosing a store hands the store and the order number to the order page', $wrong );
		$check( [ '3.0.5' => 'false', '3.0.6' => 'false', '3.0.7' => 'true' ] === array_map( static fn ( array $p ): string => $p[4], $pages ), 'B3 only from YS CART 3.0.7 on it waits for the answer of the order page', array_map( static fn ( array $p ): string => $p[4], $pages ) );
	} );

	// ── O：以前留下的物流單 ───────────────────────────────────────────────────────────────────────────
	$cell( 'O', static function () use ( $check, $reset, $requester, $reply, $answer, $label, $open, $sent ): void {
		$reset();
		$none = $requester()->query_status( '', [ 'merchant_trade_no' => '', 'order_id' => 57, 'provider_trade_no' => '' ] );
		$half = $requester()->query_status( 'P1', [ 'merchant_trade_no' => '', 'order_id' => 57, 'provider_trade_no' => 'P1' ] );
		$check( false === $none['success'] && false === $half['success'] && '' !== $none['message'] && [] === $GLOBALS['nw']['http'], 'O1 a label without numbers: the query says so and asks nothing', [ $none, $half ] );
		$GLOBALS['wpdb']->labels = [ $label( 'P1', '' ) ];
		$check( [ '', '', '' ] === [ $requester()->get_print_url( [ 'P1' ] ), $requester()->get_print_url( [ '' ] ), $requester()->get_print_url( [ 'P404' ] ) ], 'O2 a label that cannot be matched prints nothing and raises nothing' );

		$reset();
		$old = 'YSL60T1700000000';
		$GLOBALS['wpdb']->labels = [ $label( $old, '', 60 ) ];
		$print = get_transient( $requester()->get_print_url( [ $old ] ) );
		$GLOBALS['nw']['reply'] = $reply( 200, $answer( [ 'MerchantOrderNo' => $old, 'TradeNo' => 'P60', 'LgsNo' => 'F60', 'RetId' => '6', 'RetString' => '買家已取貨' ] ) );
		$query = $requester()->query_status( $old, [ 'merchant_trade_no' => '', 'order_id' => 60, 'provider_trade_no' => $old ] );
		$check( str_contains( $open( (string) ( $print['fields']['EncryptData_'] ?? '' ) ), '"MerchantOrderNo":["' . $old . '"]' ) && str_starts_with( $sent()['json'], '{"MerchantOrderNo":"' . $old . '"' ) && true === $query['success'] && '6' === $query['status'],
			'O3 a label made by an old version is printed and queried with its own number, in the official format', [ $print, $query ] );

		$wrong = [];
		foreach ( [ 'refused' => $reply( 200, [ 'Status' => '2101', 'Message' => '查無此訂單' ] ), 'plain text' => $reply( 200, 'maintenance' ), 'nothing' => $reply( 200, '' ), 'odd types' => $reply( 200, [ 'Status' => [ 'x' ], 'Message' => [ 'y' ], 'EncryptData' => 5 ] ),
			'broken text' => $reply( 200, [ 'Status' => 'SUCCESS', 'EncryptData' => 'zz', 'HashData' => str_repeat( 'A', 64 ) ] ), 'offline' => new WP_Error( 'http', 'timed out' ) ] as $name => $back ) {
			$GLOBALS['nw']['reply'] = $back;
			$got = $requester()->query_status( $old, [ 'merchant_trade_no' => '', 'order_id' => 60, 'provider_trade_no' => $old ] );
			if ( false !== ( $got['success'] ?? null ) || ! is_string( $got['message'] ?? null ) || '' === $got['message'] ) { $wrong[ $name ] = $got; }
		}
		$check( [] === $wrong, 'O4 whatever comes back for an old label, the query ends as a failure with a message', $wrong );
	} );

	// ── S：設定頁 ─────────────────────────────────────────────────────────────────────────────────────
	if ( '' !== $core ) {
		$cell( 'S settings page', static function () use ( $check, $root, $core, $reset, $reply, $ask_map, $method ): void {
			$reset();
			$GLOBALS['nw']['reply'] = $reply( 200, [ 'Status' => '4104', 'Message' => '加密資料有誤' ] );
			$ask_map( $method );
			$with    = Shop::$settings;
			$fixture = $root . '/tests/fixtures/unify-a10/legacy.json';
			$draw    = static function ( string $mode, string $tab, array $settings ) use ( $root, $core, $fixture ): string {
				$case = base64_encode( (string) json_encode( [ 'id' => 'map-line', 'settings' => $settings, 'get' => [ 'tab' => $tab ] ] ) );
				$env  = getenv();
				$env['YS_CART_CORE_ROOT'] = $core;
				$process = proc_open( [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), $root . '/tests/Support/unify-a10-render-probe.php', $root, $mode, $case, $fixture ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $root, $env, [ 'bypass_shell' => true ] );
				$out  = (string) stream_get_contents( $pipes[1] );
				$err  = (string) stream_get_contents( $pipes[2] );
				proc_close( $process );
				return '' === $err ? (string) ( json_decode( $out, true )['html'] ?? $out ) : 'child error: ' . $err . $out;
			};
			$say     = '7-ELEVEN C2C 超商取貨的門市地圖開不起來：藍新回覆 4104，請到藍新後台確認有沒有開通超商物流';
			$without = array_diff_key( $with, [ 'ys_ec_newebpay_store_map_errors' => 1 ] );
			$new     = $draw( 'kh', 'shipping', $with );
			$old     = $draw( 'v3-legacy', 'shipping', $with );
			$check( 1 === substr_count( $new, $say ) && 1 === preg_match( '~<div class="[^"]*ysca-notice-line[^"]*text-danger-emphasis[^"]*"[^>]*role="alert"[^>]*>' . $say . '~u', $new ) && strpos( $new, $say ) < strpos( $new, 'shipping_' . $method . '_enabled' ),
				'S1 the logistics tab shows the red line above the switches', substr( $new, 0, 700 ) );
			$check( 1 === substr_count( $old, $say ) && str_contains( $old, 'ys-ec-notice' ), 'S2 so does the older admin page', substr( $old, 0, 700 ) );
			$check( ! str_contains( $draw( 'kh', 'api', $with ), $say ) && ! str_contains( $draw( 'kh', 'shipping', $without ), '門市地圖開不起來' ) && ! str_contains( $draw( 'v3-legacy', 'shipping', $without ), '門市地圖開不起來' ), 'S3 other tabs, and shops whose map opens, show nothing' );
			$todo  = '請把這個網址提供給藍新客服登記，配送中、到店的狀態才會自動更新；沒有登記時，可以在訂單頁按「查詢狀態」。';
			$wrong = [];
			foreach ( [ 'kh', 'v3-legacy' ] as $mode ) {
				$page = $draw( $mode, 'callbacks', $with );
				$url  = strpos( $page, 'newebpay/shipping-notify' );
				if ( 1 !== substr_count( $page, $todo ) || false === $url || strpos( $page, $todo ) < $url ) { $wrong[ $mode ] = substr( $page, -700 ); }
			}
			$check( [] === $wrong, 'S4 below the address for shipping notices the page says who has to be given it, and what to do without', $wrong );
		} );
	}

	echo "RESULT pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
