<?php
/**
 * 1.1.0：藍新信用卡退款先查請款狀態再分流（移植另一條線 1.0.15，
 * 原檔 tests/regression/v1015_credit_refund_route_contract.php @6de213d；內文的「1.0.15」照原樣保留）。
 *
 * 本線加的：
 *   - 沒有 OpenSSL 擴充時（本機 php -n）改用下方可逆的假加解密，只綁 HashKey／HashIV，不是 AES；
 *     有 OpenSSL 時照原檔用真的 AES-256-CBC。
 *   - P 組：查詢期間付款嘗試換了（D5：退款只送目前付款嘗試的號碼），不送退款也不送取消授權。
 *
 * 離線行為測試：載入外掛真的 YSNewebpayClient 與信用卡、分期、LINE Pay 閘道；
 * HTTP（wp_remote_post）、訂單模型、記錄器、金鑰解密、設定值都是記憶體替身。
 * 不連任何藍新端點，也不連資料庫。商店代號、HashKey、HashIV 都是測試假值。
 *
 * 分組：
 *   A  客戶端：取消授權（CreditCard/Cancel）的端點與欄位。
 *   B  閘道分流：依查詢回來的 CloseStatus 決定送退款、送取消授權或不送。
 *      CloseStatus 定義照藍新官方 Woo 外掛：0 未請款、1 等待提送請款、2 請款處理中、3 請款完成。
 *   C  冪等帳本：取消授權沿用「已成功直接回覆、結果未明凍結、落盤失敗不送」。
 *      B4-4（1.1.3）：查完才開始請款，藍新回 TRA10048（該交易正在請款狀態，手冊 NDNF-1.1.9 p.81）時，寫請店家明天再退（1.1.6 的句子）。
 *      B6b、B6c（1.1.3）：Apple Pay 是信用卡一次付清（手冊 p.57 註 1、p.65），走信用卡退款；LINE Pay 走電子錢包退款，
 *      藍新回「退款交易申請中」（1109）或「網路連線失敗」（9000）時結果不明，凍結、不重送。
 *      C3c、C3d（1.1.2）：取消授權回 TRA20001 是已受理、由金融機構批次處理（手冊 NDNF-1.1.9 4.4.2，p.63），不是拒絕。
 *   E  查詢期間別人寫入訂單：查完先清請求內快取再重讀、只加這次的退款紀錄；查詢逾時 10 秒。
 *      訂單替身照核心 YSOrder 的請求內快取（S1 自我檢查），掛勾改資料列等於另一個行程寫入。
 *   D  護欄：CloseStatus 3 送出的退款請求、帳本與回覆，和修改前完全相同。
 *   Z  護欄：查詢失敗、回應對不上或看不懂、設定不完整時，零退款、零取消授權。
 *   R  （1.1.6）沒有退款時，畫面、交給 YS CART 的 provider_response、訂單紀錄寫同一個原因和店家做得到的下一步；
 *      交給 YS CART 的句子不帶藍新的原文；YS CART 自己會寫訂單紀錄的版本，外掛不寫。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1100_credit_refund_route_contract.php [--plugin-root=<外掛根目錄>]
 *   沒給 --plugin-root 就測本檔所在的外掛；指到修改前的匯出樹可以看修前紅（D 組在修改前也要綠）。
 */

declare( strict_types = 1 );

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	// 本機 php -n 沒有 OpenSSL：用可逆的假加解密代替（綁 HashKey／HashIV，金鑰不對解不開）。有 OpenSSL 時不定義。
	if ( ! function_exists( 'openssl_encrypt' ) ) {
		if ( ! defined( 'OPENSSL_RAW_DATA' ) ) {
			define( 'OPENSSL_RAW_DATA', 1 );
		}
		function g3_fake_cipher_tag( string $key, string $iv ): string {
			return 'G3FAKEAES:' . substr( hash( 'sha256', $key . '|' . $iv ), 0, 16 ) . ':';
		}
		function openssl_encrypt( string $data, string $cipher, string $key, int $options = 0, string $iv = '' ): string|false {
			return g3_fake_cipher_tag( $key, $iv ) . base64_encode( $data );
		}
		function openssl_decrypt( string $data, string $cipher, string $key, int $options = 0, string $iv = '' ): string|false {
			$tag = g3_fake_cipher_tag( $key, $iv );
			if ( ! str_starts_with( $data, $tag ) ) {
				return false;
			}
			$plain = base64_decode( substr( $data, strlen( $tag ) ), true );

			return false === $plain ? false : $plain;
		}
	}

	// 本機 php -n 沒有 mbstring：WordPress 執行期一定有 mb_substr（wp-includes/compat.php 的 _mb_substr 後備），
	// 這裡照同樣語意（以 UTF-8 字元切）補一個。有 mbstring 時不定義。
	if ( ! function_exists( 'mb_substr' ) ) {
		function mb_substr( string $string, int $start, ?int $length = null, ?string $encoding = null ): string {
			preg_match_all( '/./us', $string, $chars );

			return implode( '', array_slice( $chars[0], $start, $length ) );
		}
	}

	$g3_options = getopt( '', [ 'plugin-root:' ] );
	define( 'G3_PLUGIN_ROOT', rtrim( (string) ( $g3_options['plugin-root'] ?? dirname( __DIR__, 2 ) ), '/\\' ) );

	// 測試假值：不是任何真實商店的代號或金鑰。
	const G3_MERCHANT_ID = 'G3FAKEMERCHANT';
	const G3_HASH_KEY    = 'G3fakeHashKey0123456789abcdefABC';
	const G3_HASH_IV     = 'G3fakeHashIV0123';
	const G3_ORDER_ID    = 501;
	const G3_ORDER_NO    = 'YS501T1762400000';
	const G3_TRADE_NO    = '25110612000000501';

	/** 共用替身狀態。 */
	final class G3 {
		/** @var array<string,string> */
		public static array $settings = [];
		/** @var list<array<string,mixed>> */
		public static array $requests = [];
		/** @var array<string,list<array<string,mixed>>> */
		public static array $script = [];
		/** @var array<int,array<string,mixed>> */
		public static array $rows = [];
		/** @var list<bool> 依序決定 YSOrder::update 成敗；用完一律成功。 */
		public static array $update_plan = [];
		public static int $updates = 0;
		/** @var list<array<string,mixed>> */
		public static array $logs = [];
		public static int $uuid = 0;
		/** @var array<string,callable> 收到某種請求時先執行（模擬同一時間別人寫入訂單）。 */
		public static array $hooks = [];
		/**
		 * @var array<int,object|null> 照核心 YSOrder 的請求內快取（f8d41613 src/Models/YSOrder.php:32、:155-170）：
		 * find() 查過就快取（查不到的 null 也快取）；forget() 清掉；update() 寫成功才清。
		 * 掛勾直接改 G3::$rows，等於另一個行程寫資料庫，清不到這裡的快取。
		 */
		public static array $order_cache = [];
		/** @var array<string,array{0:int,1:string,2:array<string,mixed>}> 訂單紀錄，照 YS CART 以去重鍵只留一筆。 */
		public static array $events = [];
		public static bool $events_throw = false;
	}

	function get_current_user_id(): int {
		return 7;
	}

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '' ) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}
	}

	function is_wp_error( mixed $thing ): bool {
		return $thing instanceof WP_Error;
	}

	function current_time( string $type ): string {
		return '2026-11-06 12:00:00';
	}

	function wp_generate_uuid4(): string {
		++G3::$uuid;
		return sprintf( '%08x-0000-4000-8000-%012x', G3::$uuid, G3::$uuid );
	}

	function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $value, $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, $depth );
	}

	function wp_remote_retrieve_response_code( mixed $response ): int|string {
		return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : '';
	}

	function wp_remote_retrieve_body( mixed $response ): string {
		return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
	}

	function g3_kind( string $url ): string {
		$map = [
			'/API/QueryTradeInfo'    => 'query',
			'/API/CreditCard/Close'  => 'close',
			'/API/CreditCard/Cancel' => 'cancel',
			'/API/EWallet/'          => 'ewallet',
		];
		foreach ( $map as $needle => $kind ) {
			if ( str_contains( $url, $needle ) ) {
				return $kind;
			}
		}

		return 'other';
	}

	/**
	 * HTTP 替身：記下每一次請求（含解開的 PostData_），依端點種類回預排的回應。
	 * 沒預排的請求回連線錯誤（WP_Error）。這裡不做任何網路連線。
	 */
	function wp_remote_post( string $url, array $args = [] ): array|WP_Error {
		$form = [];
		parse_str( (string) ( $args['body'] ?? '' ), $form );

		$post_raw = '';
		$post     = [];
		$hex      = (string) ( $form['PostData_'] ?? '' );
		if ( '' !== $hex && ctype_xdigit( $hex ) && 0 === strlen( $hex ) % 2 ) {
			$plain = openssl_decrypt( (string) hex2bin( $hex ), 'AES-256-CBC', G3_HASH_KEY, OPENSSL_RAW_DATA, G3_HASH_IV );
			if ( is_string( $plain ) ) {
				$post_raw = $plain;
				parse_str( $plain, $post );
			}
		}

		$kind           = g3_kind( $url );
		G3::$requests[] = [
			'url'      => $url,
			'kind'     => $kind,
			'timeout'  => $args['timeout'] ?? null,
			'form'     => $form,
			'post'     => $post,
			'post_raw' => $post_raw,
		];

		$hook = G3::$hooks[ $kind ] ?? null;
		if ( is_callable( $hook ) ) {
			$hook();
		}

		$queue               = G3::$script[ $kind ] ?? [];
		$next                = array_shift( $queue );
		G3::$script[ $kind ] = $queue;

		if ( ! is_array( $next ) ) {
			return new WP_Error( 'g3_unscripted', 'G3 test double: unscripted ' . $kind . ' request' );
		}
		if ( isset( $next['error'] ) ) {
			return new WP_Error( 'http_request_failed', (string) $next['error'] );
		}

		return [
			'response' => [ 'code' => (int) ( $next['code'] ?? 200 ) ],
			'body'     => array_key_exists( 'raw', $next )
				? (string) $next['raw']
				: (string) json_encode( $next['json'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
		];
	}
}

namespace YangSheep\Ecommerce\Gateways {
	interface YSGatewayInterface {}
}

namespace YangSheep\Ecommerce\Models {
	class YSOrder {
		public static function find( int $id ): ?object {
			if ( array_key_exists( $id, \G3::$order_cache ) ) {
				return \G3::$order_cache[ $id ];
			}
			$order                     = isset( \G3::$rows[ $id ] ) ? (object) \G3::$rows[ $id ] : null;
			\G3::$order_cache[ $id ] = $order;

			return $order;
		}

		public static function forget( int $id ): void {
			unset( \G3::$order_cache[ $id ] );
		}

		public static function update( int $id, array $data ): bool {
			++\G3::$updates;
			$ok = [] === \G3::$update_plan ? true : (bool) array_shift( \G3::$update_plan );
			if ( ! $ok || ! isset( \G3::$rows[ $id ] ) ) {
				return false;
			}
			\G3::$rows[ $id ] = array_merge( \G3::$rows[ $id ], $data );
			unset( \G3::$order_cache[ $id ] );

			return true;
		}
	}
}

namespace YangSheep\Ecommerce\Admin {
	class YSOrderAdmin {
		public static function log_order_event_once( int $order_id, string $action, string $idempotency_key, array $data = [] ): bool {
			if ( \G3::$events_throw ) {
				throw new \RuntimeException( 'G3 test double: order log is down' );
			}
			if ( $order_id <= 0 || '' === $action || strlen( $action ) > 50 || '' === $idempotency_key || strlen( $idempotency_key ) > 191 ) {
				return false;
			}
			\G3::$events[ $order_id . '|' . $action . '|' . $idempotency_key ] ??= [ $order_id, $action, $data ];

			return true;
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	class YSLogger {
		public static function error( mixed ...$args ): void {
			self::record( 'error', $args );
		}

		public static function warning( mixed ...$args ): void {
			self::record( 'warning', $args );
		}

		public static function info( mixed ...$args ): void {
			self::record( 'info', $args );
		}

		private static function record( string $level, array $args ): void {
			\G3::$logs[] = [
				'level'   => $level,
				'channel' => $args[0] ?? '',
				'message' => $args[1] ?? '',
				'context' => $args[2] ?? [],
			];
		}
	}

	class YSCrypto {
		public static function decrypt_from_storage( string $encrypted ): string {
			return '';
		}
	}

	class YSPriceHelper {
		/** 與核心預設（floor）相同。 */
		public static function round( float $amount ): int {
			return (int) floor( $amount );
		}
	}
}

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	final class YSNewebpaySettings {
		public static function get( string $key, string $default = '' ): string {
			return array_key_exists( $key, \G3::$settings ) ? (string) \G3::$settings[ $key ] : $default;
		}
	}
}

namespace {
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayClient;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayCreditGateway;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayInstallmentGateway;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayApplePayGateway;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayLinePayGateway;

	spl_autoload_register(
		static function ( string $class ): void {
			$prefix = 'YangSheep\\YSCartNewebpay\\';
			if ( ! str_starts_with( $class, $prefix ) ) {
				return;
			}
			$file = G3_PLUGIN_ROOT . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
		}
	);

	$pass  = 0;
	$fail  = 0;
	$check = static function ( string $id, string $label, bool $ok ) use ( &$pass, &$fail ): void {
		if ( $ok ) {
			++$pass;
		} else {
			++$fail;
		}
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $id . ' ' . $label . PHP_EOL;
	};

	/** 每格重設：替身狀態、設定值、訂單。覆寫值給 null 代表拿掉那個欄位。 */
	$reset = static function ( array $detail_overrides = [], array $row_overrides = [], array $settings = [] ): void {
		G3::$settings    = array_merge(
			[
				'merchant_id'   => G3_MERCHANT_ID,
				'hash_key'      => G3_HASH_KEY,
				'hash_iv'       => G3_HASH_IV,
				'test_mode'     => '1',
				'debug_enabled' => '0',
			],
			$settings
		);
		G3::$requests    = [];
		G3::$script      = [];
		G3::$update_plan = [];
		G3::$updates     = 0;
		G3::$logs        = [];
		G3::$uuid        = 0;
		G3::$hooks       = [];
		G3::$order_cache = [];
		G3::$events      = [];
		G3::$events_throw = false;

		$detail = array_merge(
			[
				'newebpay_merchant_order_no' => G3_ORDER_NO,
				'mer_trade_no'               => G3_ORDER_NO,
				'payment_provider'           => 'newebpay',
				'trade_no'                   => G3_TRADE_NO,
				'paid_amount'                => 1000,
			],
			$detail_overrides
		);
		foreach ( $detail as $key => $value ) {
			if ( null === $value ) {
				unset( $detail[ $key ] );
			}
		}

		G3::$rows = [
			G3_ORDER_ID => array_merge(
				[
					'id'               => G3_ORDER_ID,
					'status'           => 'processing',
					'total'            => '1000.00',
					'gateway_id'       => 'ys_ec_newebpay_credit',
					'gateway_trade_no' => G3_ORDER_NO,
					'payment_detail'   => (string) wp_json_encode( $detail ),
				],
				$row_overrides
			),
		];
	};

	/** 查詢成功的回應（欄位依藍新 QueryTradeInfo 的 Result；值是測試假值）。 */
	$query_ok = static function ( array $result_overrides = [] ): array {
		$result = array_merge(
			[
				'MerchantID'      => G3_MERCHANT_ID,
				'Amt'             => 1000,
				'TradeNo'         => G3_TRADE_NO,
				'MerchantOrderNo' => G3_ORDER_NO,
				'TradeStatus'     => '1',
				'PaymentType'     => 'CREDIT',
				'CloseAmt'        => '',
				'CloseStatus'     => '0',
				'BackBalance'     => '',
				'BackStatus'      => '0',
			],
			$result_overrides
		);
		foreach ( $result as $key => $value ) {
			if ( null === $value ) {
				unset( $result[ $key ] );
			}
		}

		return [
			'code' => 200,
			'json' => [
				'Status'  => 'SUCCESS',
				'Message' => '查詢成功',
				'Result'  => $result,
			],
		];
	};

	$mutation_ok       = [ 'code' => 200, 'json' => [ 'Status' => 'SUCCESS', 'Message' => '測試用成功', 'Result' => [ 'MerchantOrderNo' => G3_ORDER_NO ] ] ];
	$mutation_rejected = [ 'code' => 200, 'json' => [ 'Status' => 'TRA10027', 'Message' => '測試用拒絕' ] ];
	$transport_error   = [ 'error' => 'cURL error 28: Operation timed out' ];

	$gateway = static function ( string $method_key ): object {
		return match ( $method_key ) {
			'credit'  => new YSNewebpayCreditGateway(),
			'inst'    => new YSNewebpayInstallmentGateway(),
			'linepay' => new YSNewebpayLinePayGateway(),
			'applepay' => new YSNewebpayApplePayGateway(),
		};
	};
	/** 每一次沒有退款都檢查：三個地方同一個原因、寫得出下一步。違反的記在 $loose，R0 一起報。 */
	$loose    = [];
	$refusals = 0;
	$refund   = static function ( string $method_key, float $amount, string $request_id ) use ( $gateway, &$loose, &$refusals ): array {
		$result = $gateway( $method_key )->process_refund( G3_ORDER_ID, $amount, '測試退款', [ 'refund_request_id' => $request_id ] );
		if ( 'rejected_terminal' !== ( $result['outcome'] ?? '' ) || '找不到訂單。' === ( $result['message'] ?? '' ) ) {
			return $result;
		}
		++$refusals;
		$sentence = (string) ( $result['provider_response']['merchant_message'] ?? '' );
		$logged   = array_values( G3::$events )[ count( G3::$events ) - 1 ][2] ?? [];
		if ( ! str_ends_with( $sentence, '。' )
			|| 1 === preg_match( '/稍後|再試|重試|不確定|無法確認|可能|持久化|冪等|CloseStatus|測試用|。。/u', $sentence )
			|| 1 !== preg_match( '/「執行退款」|「只記錄，不送金流」|匯款/u', $sentence )
			|| ! str_starts_with( (string) ( $logged['message'] ?? '' ), '退款失敗。' . $sentence )
			|| [ 'admin', 7 ] !== [ $logged['actor'] ?? '', $logged['actor_id'] ?? 0 ] ) {
			$loose[ $request_id ] = [ $result, $logged ];
		}

		return $result;
	};
	/** 沒有退款時的整個回傳；$sentence 是交給 YS CART 的，$shown 是畫面的（沒給就同一句）。 */
	$refused = static fn ( string $sentence, string $code = '', string $shown = '' ): array => [
		'success'           => false,
		'outcome'           => 'rejected_terminal',
		'message'           => '' === $shown ? $sentence : $shown,
		'provider_response' => ( '' === $code ? [] : [ 'code' => $code ] ) + [ 'merchant_message' => $sentence ],
	];
	$kinds = static function (): array {
		return array_map( static fn ( array $request ): string => (string) $request['kind'], G3::$requests );
	};
	$sent = static function ( string $kind ): array {
		return array_values( array_filter( G3::$requests, static fn ( array $request ): bool => $kind === $request['kind'] ) );
	};
	$history = static function (): array {
		$detail = json_decode( (string) ( G3::$rows[ G3_ORDER_ID ]['payment_detail'] ?? '' ), true );
		$list   = is_array( $detail ) ? ( $detail['_ys_newebpay_refunds'] ?? [] ) : [];

		return is_array( $list ) ? array_values( $list ) : [];
	};
	$msg = static fn ( array $result ): string => (string) ( $result['message'] ?? '' );
	$val = static fn ( array $row, string $key ): string => is_scalar( $row[ $key ] ?? null ) ? (string) $row[ $key ] : '';

	// ── S：確認載入的是指定根目錄的外掛原始碼 ──
	$reset();
	$client_file = (string) ( new ReflectionClass( YSNewebpayClient::class ) )->getFileName();
	$root_real   = (string) realpath( G3_PLUGIN_ROOT );
	$check(
		'S0',
		'載入的是指定外掛根目錄的原始碼',
		'' !== $root_real && str_starts_with( strtolower( (string) realpath( $client_file ) ), strtolower( $root_real ) )
	);

	// S1：替身的訂單快取照核心語意。這格紅，E 組就驗不到請求內快取的問題。
	$reset();
	$first_read  = \YangSheep\Ecommerce\Models\YSOrder::find( G3_ORDER_ID );
	G3::$rows[ G3_ORDER_ID ]['payment_detail'] = '{"g3":"changed-by-another-process"}';
	$cached_read = \YangSheep\Ecommerce\Models\YSOrder::find( G3_ORDER_ID );
	\YangSheep\Ecommerce\Models\YSOrder::forget( G3_ORDER_ID );
	$fresh_read  = \YangSheep\Ecommerce\Models\YSOrder::find( G3_ORDER_ID );
	$check(
		'S1',
		'替身 YSOrder::find() 照核心快取：別的行程改了資料列，不 forget 讀到舊的，forget 後讀到新的',
		null !== $first_read
			&& $first_read === $cached_read
			&& $cached_read !== $fresh_read
			&& '{"g3":"changed-by-another-process"}' === (string) ( $fresh_read->payment_detail ?? '' )
	);

	// ── A：客戶端取消授權 ──
	$reset();
	$has_cancel = method_exists( YSNewebpayClient::class, 'cancel_credit_card' );
	$check( 'A1', '客戶端有取消授權方法 cancel_credit_card()', $has_cancel );
	if ( $has_cancel ) {
		G3::$script = [ 'cancel' => [ $mutation_ok ] ];
		$result     = ( new YSNewebpayClient() )->cancel_credit_card( G3_ORDER_NO, 1000 );
		$request    = G3::$requests[0] ?? [];
		$post       = $request['post'] ?? [];
		$post_keys  = array_keys( $post );
		sort( $post_keys );
		$check(
			'A2',
			'測試模式送到測試站 CreditCard/Cancel，外層只有 MerchantID_ 與 PostData_',
			1 === count( G3::$requests )
				&& 'https://ccore.newebpay.com/API/CreditCard/Cancel' === ( $request['url'] ?? '' )
				&& [ 'MerchantID_', 'PostData_' ] === array_keys( $request['form'] ?? [] )
				&& G3_MERCHANT_ID === $val( $request['form'] ?? [], 'MerchantID_' )
		);
		$check(
			'A3',
			'PostData 只有 Amt、IndexType、MerchantOrderNo、RespondType、TimeStamp、Version',
			[ 'Amt', 'IndexType', 'MerchantOrderNo', 'RespondType', 'TimeStamp', 'Version' ] === $post_keys
		);
		$check(
			'A4',
			'PostData 值：JSON、Version 1.0、Amt 1000、IndexType 1、商店訂單編號、TimeStamp 為 10 位數字',
			'JSON' === $val( $post, 'RespondType' )
				&& '1.0' === $val( $post, 'Version' )
				&& '1000' === $val( $post, 'Amt' )
				&& '1' === $val( $post, 'IndexType' )
				&& G3_ORDER_NO === $val( $post, 'MerchantOrderNo' )
				&& 1 === preg_match( '/^[0-9]{10}$/D', $val( $post, 'TimeStamp' ) )
		);
		$check( 'A5', '藍新回 SUCCESS 時回 success=true', true === ( $result['success'] ?? null ) );

		$reset( [], [], [ 'test_mode' => '0' ] );
		G3::$script = [ 'cancel' => [ $mutation_ok ] ];
		( new YSNewebpayClient() )->cancel_credit_card( G3_ORDER_NO, 1000 );
		$check(
			'A6',
			'正式模式送到正式站 CreditCard/Cancel（由替身攔下，不連線）',
			'https://core.newebpay.com/API/CreditCard/Cancel' === ( G3::$requests[0]['url'] ?? '' )
		);

		$reset();
		G3::$script = [ 'cancel' => [ $transport_error, [ 'code' => 502, 'raw' => 'Bad Gateway' ], $mutation_rejected ] ];
		$client     = new YSNewebpayClient();
		$timeout    = $client->cancel_credit_card( G3_ORDER_NO, 1000 );
		$http502    = $client->cancel_credit_card( G3_ORDER_NO, 1000 );
		$denied     = $client->cancel_credit_card( G3_ORDER_NO, 1000 );
		$check(
			'A7',
			'連線失敗、HTTP 非 2xx 標結果不明；2xx 但 Status 不是 SUCCESS 標明確拒絕',
			false === ( $timeout['success'] ?? null )
				&& true === ( $timeout['indeterminate'] ?? null )
				&& true === ( $http502['indeterminate'] ?? null )
				&& false === ( $denied['success'] ?? null )
				&& false === ( $denied['indeterminate'] ?? null )
		);
	} else {
		foreach ( [ 'A2', 'A3', 'A4', 'A5', 'A6', 'A7' ] as $id ) {
			$check( $id, '（沒有取消授權方法，無法驗）', false );
		}
	}

	// ── B：閘道分流 ──
	// B1：CloseStatus 0＋整筆 → 取消授權，不送退款。
	$reset();
	G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => '0' ] ) ], 'cancel' => [ $mutation_ok ], 'close' => [ $mutation_ok ] ];
	$result     = $refund( 'credit', 1000.0, 'req-b1' );
	$query      = $sent( 'query' )[0] ?? [];
	$cancel     = $sent( 'cancel' )[0] ?? [];
	$entry      = $history()[0] ?? [];
	$check( 'B1a', '信用卡 CloseStatus 0 整筆：先查詢，再送取消授權，沒有送退款', [ 'query', 'cancel' ] === $kinds() );
	$check(
		'B1b',
		'查詢帶商店訂單編號、交易金額 1000、Version 1.3',
		G3_ORDER_NO === $val( $query['form'] ?? [], 'MerchantOrderNo' )
			&& '1000' === $val( $query['form'] ?? [], 'Amt' )
			&& '1.3' === $val( $query['form'] ?? [], 'Version' )
	);
	$check(
		'B1c',
		'取消授權帶 Amt 1000、IndexType 1、Version 1.0、商店訂單編號',
		'1000' === $val( $cancel['post'] ?? [], 'Amt' )
			&& '1' === $val( $cancel['post'] ?? [], 'IndexType' )
			&& '1.0' === $val( $cancel['post'] ?? [], 'Version' )
			&& G3_ORDER_NO === $val( $cancel['post'] ?? [], 'MerchantOrderNo' )
	);
	$check(
		'B1d',
		'取消授權成功當退款成功回報，訊息說明改送取消授權',
		true === ( $result['success'] ?? null )
			&& G3_ORDER_NO === ( $result['transaction_id'] ?? '' )
			&& str_contains( $msg( $result ), '取消授權' )
	);
	$check(
		'B1e',
		'帳本記成功（done），並標 provider_action=cancel_auth',
		1 === count( $history() )
			&& 'done' === ( $entry['status'] ?? '' )
			&& true === ( $entry['success'] ?? null )
			&& 1000 === ( $entry['amount'] ?? null )
			&& 'cancel_auth' === ( $entry['provider_action'] ?? '' )
	);

	// B2：CloseStatus 0＋部分 → 不送，明確拒絕。
	$reset();
	G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => '0' ] ) ], 'cancel' => [ $mutation_ok ], 'close' => [ $mutation_ok ] ];
	$result     = $refund( 'credit', 400.0, 'req-b2' );
	$check( 'B2a', '信用卡 CloseStatus 0 部分退款：只查詢，零退款、零取消授權', [ 'query' ] === $kinds() );
	$check(
		'B2b',
		'回明確拒絕（rejected_terminal），訊息說要先請款或改整筆',
		false === ( $result['success'] ?? null )
			&& 'rejected_terminal' === ( $result['outcome'] ?? '' )
			&& str_contains( $msg( $result ), '先請款' )
			&& str_contains( $msg( $result ), '整筆' )
	);
	$check( 'B2c', '沒有送出就不寫帳本', 0 === G3::$updates && [] === $history() );

	// B3：CloseStatus 1（等待提送請款）、2（請款處理中）→ 不送、可重試，回固定的白話句。
	$capture_pending_message = '藍新正在處理今天的請款，現在還不能退款，款項沒有動。請明天再按一次「執行退款」。';
	foreach ( [ '1', '2' ] as $status ) {
		$reset();
		G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => $status ] ) ], 'cancel' => [ $mutation_ok ], 'close' => [ $mutation_ok ] ];
		$result     = $refund( 'credit', 1000.0, 'req-b3-' . $status );
		$check( 'B3a-' . $status, 'CloseStatus ' . $status . '：只查詢，零退款、零取消授權', [ 'query' ] === $kinds() );
		$check(
			'B3b-' . $status,
			'CloseStatus ' . $status . '：回可重試（rejected_terminal）與白話句，不寫帳本',
			$refused( $capture_pending_message ) === $result
				&& 0 === G3::$updates
				&& [] === $history()
		);
	}

	// B4：CloseStatus 3（請款完成）→ 先查詢，再照舊送退款（細節見 D 組）。
	$reset();
	G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => '3' ] ) ], 'cancel' => [ $mutation_ok ], 'close' => [ $mutation_ok ] ];
	$result     = $refund( 'credit', 1000.0, 'req-b4-3' );
	$check(
		'B4-3',
		'CloseStatus 3：先查詢，再照舊送退款（CloseType 2），不送取消授權',
		[ 'query', 'close' ] === $kinds() && true === ( $result['success'] ?? null )
	);

	// B4-4：查詢和送出之間開始請款。
	$in_capture = [ 'code' => 200, 'json' => [ 'Status' => 'TRA10048', 'Message' => '該交易正在請款狀態' ] ];
	foreach ( [ 'close' => '3', 'cancel' => '0' ] as $kind => $close_status ) {
		$reset();
		G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => $close_status ] ) ], 'close' => [ $in_capture ], 'cancel' => [ $in_capture ] ];
		$result     = $refund( 'credit', 1000.0, 'req-b4-4-' . $kind );
		$check(
			'B4-4-' . $kind,
			'藍新回 TRA10048：沒有退款，告訴店家明天再退',
			[ 'query', $kind ] === $kinds() && $refused( $capture_pending_message, 'TRA10048' ) === $result
		);
	}

	// B5：分期（inst）同樣分流。
	$reset( [], [ 'gateway_id' => 'ys_ec_newebpay_installment' ] );
	G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => '0' ] ) ], 'cancel' => [ $mutation_ok ], 'close' => [ $mutation_ok ] ];
	$result     = $refund( 'inst', 1000.0, 'req-b5a' );
	$check( 'B5a', '分期 CloseStatus 0 整筆：先查詢，再送取消授權', [ 'query', 'cancel' ] === $kinds() && true === ( $result['success'] ?? null ) );

	$reset( [], [ 'gateway_id' => 'ys_ec_newebpay_installment' ] );
	G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => '0' ] ) ], 'cancel' => [ $mutation_ok ], 'close' => [ $mutation_ok ] ];
	$result     = $refund( 'inst', 300.0, 'req-b5b' );
	$check( 'B5b', '分期 CloseStatus 0 部分：零退款、零取消授權，回明確拒絕', [ 'query' ] === $kinds() && 'rejected_terminal' === ( $result['outcome'] ?? '' ) );

	$reset( [], [ 'gateway_id' => 'ys_ec_newebpay_installment' ] );
	G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => '3' ] ) ], 'cancel' => [ $mutation_ok ], 'close' => [ $mutation_ok ] ];
	$result     = $refund( 'inst', 1000.0, 'req-b5c' );
	$check( 'B5c', '分期 CloseStatus 3：先查詢，再照舊送退款', [ 'query', 'close' ] === $kinds() && true === ( $result['success'] ?? null ) );

	$reset( [], [ 'gateway_id' => 'ys_ec_newebpay_installment' ] );
	G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => '2' ] ) ], 'cancel' => [ $mutation_ok ], 'close' => [ $mutation_ok ] ];
	$result     = $refund( 'inst', 1000.0, 'req-b5d' );
	$check(
		'B5d',
		'分期 CloseStatus 2：零退款、零取消授權，回白話句',
		[ 'query' ] === $kinds() && $refused( $capture_pending_message ) === $result
	);

	// B6：LINE Pay 不查詢，送電子錢包退款；成功代碼是 1000（手冊 p.73）。
	$reset( [], [ 'gateway_id' => 'ys_ec_newebpay_linepay' ] );
	G3::$script = [ 'ewallet' => [ [ 'code' => 200, 'json' => [ 'Status' => '1000', 'Message' => '退款申請完成' ] ] ] ];
	$result     = $refund( 'linepay', 1000.0, 'req-b6' );
	$check( 'B6', 'LINE Pay 退款不查詢、不取消授權，只送電子錢包退款；1000 是退款成功', [ 'ewallet' ] === $kinds() && true === ( $result['success'] ?? null ) && 'done' === ( $history()[0]['status'] ?? null ) );

	foreach ( [ '3' => 'close', '0' => 'cancel' ] as $close_status => $kind ) {
		$reset( [], [ 'gateway_id' => 'ys_ec_newebpay_applepay' ] );
		G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => (string) $close_status ] ) ], 'close' => [ $mutation_ok ], 'cancel' => [ $mutation_ok ] ];
		$result     = $refund( 'applepay', 1000.0, 'req-b6b-' . $kind );
		$check( 'B6b-' . $kind, 'Apple Pay 走信用卡的退款與取消授權，不送電子錢包退款', [ 'query', $kind ] === $kinds() && true === ( $result['success'] ?? null ) );
	}
	foreach ( [ '1109', '9000' ] as $code ) {
		$reset( [], [ 'gateway_id' => 'ys_ec_newebpay_linepay' ] );
		G3::$script = [ 'ewallet' => [ [ 'code' => 200, 'json' => [ 'Status' => $code, 'Message' => '測試用未定' ] ], $mutation_ok ] ];
		$result     = $refund( 'linepay', 1000.0, 'req-b6c-' . $code );
		$again      = $refund( 'linepay', 1000.0, 'req-b6c-' . $code );
		$check(
			'B6c-' . $code,
			'LINE Pay 退款還沒有結果：回結果不明，同一請求不重送',
			[ 'ewallet' ] === $kinds() && 'indeterminate' === ( $result['outcome'] ?? '' ) && 'indeterminate' === ( $again['outcome'] ?? '' ) && 'submitting' === ( $history()[0]['status'] ?? '' )
		);
	}
	$reset( [], [ 'gateway_id' => 'ys_ec_newebpay_linepay' ] );
	G3::$script = [ 'ewallet' => [ [ 'code' => 200, 'json' => [ 'Status' => '1105', 'Message' => '可退金額不足' ] ] ] ];
	$result     = $refund( 'linepay', 1000.0, 'req-b6d' );
	$check( 'B6d', 'LINE Pay 退款被明確拒絕：金流沒有動，可以再試', $refused( '藍新現在可以退的金額不夠，這次沒有退款。請到藍新後台看這筆交易還能退多少、帳戶餘額夠不夠，補足餘額或改小退款金額，再按一次「執行退款」。', '1105' ) === $result && 'failed' === ( $history()[0]['status'] ?? '' ) );

	// B7：查詢帶的金額：先用 paid_amount，沒有才照建單算法用訂單總額。
	$reset( [], [ 'total' => '1200.00' ] );
	G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => '3' ] ) ], 'close' => [ $mutation_ok ] ];
	$refund( 'credit', 200.0, 'req-b7a' );
	$check( 'B7a', '有 paid_amount 時，查詢帶 paid_amount（1000），不帶訂單總額（1200）', '1000' === $val( $sent( 'query' )[0]['form'] ?? [], 'Amt' ) );

	$reset( [ 'paid_amount' => null ], [ 'total' => '980.70' ] );
	G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => '3', 'Amt' => 980 ] ) ], 'close' => [ $mutation_ok ] ];
	$refund( 'credit', 200.0, 'req-b7b' );
	$check( 'B7b', '沒有 paid_amount 時，照建單算法用訂單總額（980.70 → 980）', '980' === $val( $sent( 'query' )[0]['form'] ?? [], 'Amt' ) );

	// B8：Result 是內容為 JSON 的字串時照樣判讀。
	$reset();
	G3::$script = [
		'query'  => [
			[
				'code' => 200,
				'json' => [
					'Status'  => 'SUCCESS',
					'Message' => '查詢成功',
					'Result'  => (string) json_encode( [ 'MerchantOrderNo' => G3_ORDER_NO, 'CloseStatus' => '0', 'Amt' => 1000 ] ),
				],
			],
		],
		'cancel' => [ $mutation_ok ],
		'close'  => [ $mutation_ok ],
	];
	$result     = $refund( 'credit', 1000.0, 'req-b8' );
	$check( 'B8', 'Result 是 JSON 字串（CloseStatus 0、整筆）：先查詢，再送取消授權', [ 'query', 'cancel' ] === $kinds() && true === ( $result['success'] ?? null ) );

	// ── C：冪等帳本 ──
	// C1：取消授權成功後，同一請求重送 → 直接回已處理，不查詢、不再送。
	$reset();
	G3::$script = [ 'query' => [ $query_ok() ], 'cancel' => [ $mutation_ok ] ];
	$refund( 'credit', 1000.0, 'req-c1' );
	G3::$requests = [];
	$again        = $refund( 'credit', 1000.0, 'req-c1' );
	$check(
		'C1',
		'取消授權成功後同一請求重送：零請求，回已處理',
		[] === G3::$requests && true === ( $again['success'] ?? null ) && '退款已處理。' === $msg( $again )
	);

	// C2：取消授權結果不明 → 凍結；同一請求重送 → 零請求、仍凍結。
	$reset();
	G3::$script = [ 'query' => [ $query_ok() ], 'cancel' => [ $transport_error ] ];
	$first      = $refund( 'credit', 1000.0, 'req-c2' );
	$entry      = $history()[0] ?? [];
	$check(
		'C2a',
		'取消授權連線失敗：回結果不明（indeterminate），帳本停在 submitting',
		'indeterminate' === ( $first['outcome'] ?? '' )
			&& 'submitting' === ( $entry['status'] ?? '' )
			&& 'cancel_auth' === ( $entry['provider_action'] ?? '' )
			&& str_contains( $msg( $first ), '取消授權' )
	);
	$frozen          = (string) ( $first['frozen_message'] ?? '' );
	$critical_tagged = [] !== array_filter(
		G3::$logs,
		static fn ( array $log ): bool => 'error' === $log['level']
			&& str_starts_with( (string) $log['message'], 'CRITICAL: 退款結果未明' )
			&& 'cancel_auth' === ( $log['context']['provider_action'] ?? '' )
	);
	$check(
		'C2c',
		'取消授權結果不明：另帶 frozen_message（寫明送的是取消授權、到藍新後台看什麼、怎麼核定），CRITICAL 日誌標 provider_action',
		str_contains( $frozen, '取消授權' )
			&& str_contains( $frozen, '藍新後台' )
			&& str_contains( $frozen, 'wp ys-cart refund-finalization resolve' )
			&& $critical_tagged
	);
	$check(
		'C2d',
		'frozen_message 用語：寫「沒有正常回覆結果」與「如果仍是授權成功」',
		str_contains( $frozen, '沒有正常回覆結果' ) && str_contains( $frozen, '如果仍是授權成功' )
	);
	G3::$requests = [];
	$again        = $refund( 'credit', 1000.0, 'req-c2' );
	$check( 'C2b', '同一請求重送：零請求（不查詢、不重送），維持凍結', [] === G3::$requests && 'indeterminate' === ( $again['outcome'] ?? '' ) );

	// C3：藍新明確拒絕取消授權 → 可重試，帳本記 failed。
	$reset();
	G3::$script = [ 'query' => [ $query_ok() ], 'cancel' => [ $mutation_rejected ] ];
	$result     = $refund( 'credit', 1000.0, 'req-c3' );
	$check(
		'C3',
		'藍新拒絕取消授權：回 rejected_terminal、帶藍新訊息，帳本記 failed',
		'rejected_terminal' === ( $result['outcome'] ?? '' )
			&& str_contains( $msg( $result ), '藍新拒絕取消授權（測試用拒絕，代碼 TRA10027）' )
			&& str_contains( (string) ( $result['provider_response']['merchant_message'] ?? '' ), '藍新拒絕取消授權（代碼 TRA10027）' )
			&& 'failed' === ( $history()[0]['status'] ?? '' )
	);

	// C3b：藍新原文自帶句點時，不出現「。。」。
	$reset();
	G3::$script = [ 'query' => [ $query_ok() ], 'cancel' => [ [ 'code' => 200, 'json' => [ 'Status' => 'TRA10027', 'Message' => '測試用拒絕。' ] ] ] ];
	$result     = $refund( 'credit', 1000.0, 'req-c3b' );
	$check(
		'C3b',
		'藍新拒絕原文以句點結尾：訊息不出現「。。」，仍帶原文',
		'rejected_terminal' === ( $result['outcome'] ?? '' )
			&& str_contains( $msg( $result ), '測試用拒絕' )
			&& ! str_contains( $msg( $result ), '。。' )
	);

	// C3c：藍新回 TRA20001（需由金融機構批次處理）→ 已受理，當退款成功回報；同一請求重送不再送。
	$batch = [ 'code' => 200, 'json' => [ 'Status' => 'TRA20001', 'Message' => '此交易取消授權，需由金融機構批次處理', 'Result' => [ 'MerchantOrderNo' => G3_ORDER_NO ] ] ];
	$reset();
	G3::$script    = [ 'query' => [ $query_ok() ], 'cancel' => [ $batch ] ];
	$result        = $refund( 'credit', 1000.0, 'req-c3c' );
	$entry         = $history()[0] ?? [];
	$batch_logs    = array_values( array_filter( G3::$logs, static fn ( array $log ): bool => 'TRA20001' === ( $log['context']['error_code'] ?? '' ) ) );
	G3::$requests  = [];
	$again         = $refund( 'credit', 1000.0, 'req-c3c' );
	$check(
		'C3c',
		'取消授權回 TRA20001：回成功、訊息寫由銀行批次處理、不說沒有退款；帳本記 done；日誌是一般等級；同一請求重送零請求',
		true === ( $result['success'] ?? null )
			&& G3_ORDER_NO === ( $result['transaction_id'] ?? '' )
			&& str_contains( $msg( $result ), '批次處理' )
			&& ! str_contains( $msg( $result ), '沒有退款' )
			&& 'done' === ( $entry['status'] ?? '' ) && true === ( $entry['success'] ?? null ) && 'cancel_auth' === ( $entry['provider_action'] ?? '' )
			&& [ 'info' ] === array_column( $batch_logs, 'level' )
			&& [] === G3::$requests && true === ( $again['success'] ?? null )
	);

	// C3d：這個代碼只定義在取消授權；退款（Close）收到時照舊是明確拒絕。
	$reset();
	G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => '3' ] ) ], 'close' => [ $batch ] ];
	$result     = $refund( 'credit', 1000.0, 'req-c3d' );
	$check(
		'C3d',
		'退款（Close）回 TRA20001：照舊是明確拒絕，帳本記 failed',
		'rejected_terminal' === ( $result['outcome'] ?? '' ) && 'failed' === ( $history()[0]['status'] ?? '' )
	);

	// C4：送出前帳本寫不進去 → 不送取消授權。
	$reset();
	G3::$script      = [ 'query' => [ $query_ok() ], 'cancel' => [ $mutation_ok ] ];
	G3::$update_plan = [ false ];
	$result          = $refund( 'credit', 1000.0, 'req-c4' );
	$check(
		'C4',
		'送出前帳本寫不進去：只查詢、不送取消授權，回「未送出藍新取消授權請求」',
		[ 'query' ] === $kinds() && 'rejected_terminal' === ( $result['outcome'] ?? '' ) && str_contains( $msg( $result ), '未送出藍新取消授權請求' )
	);

	// C5：取消授權成功但結果寫不回帳本 → 仍回成功並附警示。
	$reset();
	G3::$script      = [ 'query' => [ $query_ok() ], 'cancel' => [ $mutation_ok ] ];
	G3::$update_plan = [ true, false ];
	$result          = $refund( 'credit', 1000.0, 'req-c5' );
	$check(
		'C5',
		'取消授權已受理但結果寫不回帳本：仍回 success，訊息附警示，「藍新已受理取消授權」只出現一次',
		[ 'query', 'cancel' ] === $kinds()
			&& true === ( $result['success'] ?? null )
			&& str_contains( $msg( $result ), '本地退款紀錄更新失敗' )
			&& 1 === substr_count( $msg( $result ), '藍新已受理取消授權' )
	);

	// ── E：查詢期間別人寫入訂單 ──
	// 替身收到查詢請求時改寫訂單，模擬付款通知剛好在這段時間落盤。
	$concurrent_notify = static function (): void {
		$detail = json_decode( (string) G3::$rows[ G3_ORDER_ID ]['payment_detail'], true );
		$detail['_ys_newebpay_last_action'] = 'SUCCESS|1|' . G3_TRADE_NO . '|2026-11-06 12:00:05';
		$detail['_g3_concurrent_writer']    = 'notify-wrote-during-query';
		G3::$rows[ G3_ORDER_ID ]['payment_detail'] = (string) wp_json_encode( $detail );
	};
	$notify_fields_kept = static function (): bool {
		$detail = json_decode( (string) ( G3::$rows[ G3_ORDER_ID ]['payment_detail'] ?? '' ), true );

		return is_array( $detail )
			&& 'notify-wrote-during-query' === ( $detail['_g3_concurrent_writer'] ?? '' )
			&& str_starts_with( (string) ( $detail['_ys_newebpay_last_action'] ?? '' ), 'SUCCESS|1|' );
	};
	$inject_ledger_entry = static function ( array $entry ): callable {
		return static function () use ( $entry ): void {
			$detail                           = json_decode( (string) G3::$rows[ G3_ORDER_ID ]['payment_detail'], true );
			$detail['_ys_newebpay_refunds'][] = $entry;
			G3::$rows[ G3_ORDER_ID ]['payment_detail'] = (string) wp_json_encode( $detail );
		};
	};

	foreach ( [ [ '0', 'cancel' ], [ '3', 'close' ] ] as [ $status, $kind ] ) {
		$reset();
		G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => $status ] ) ], $kind => [ $mutation_ok ] ];
		G3::$hooks  = [ 'query' => $concurrent_notify ];
		$result     = $refund( 'credit', 1000.0, 'req-e1-' . $status );
		$check(
			'E1-' . $status,
			'CloseStatus ' . $status . '：查詢期間付款通知寫入的欄位，退款寫回後還在；這次的退款紀錄也寫上',
			[ 'query', $kind ] === $kinds()
				&& true === ( $result['success'] ?? null )
				&& $notify_fields_kept()
				&& 1 === count( $history() )
				&& 'done' === ( $history()[0]['status'] ?? '' )
		);
	}

	$reset();
	G3::$script = [ 'query' => [ $query_ok() ], 'cancel' => [ $mutation_ok ], 'close' => [ $mutation_ok ] ];
	G3::$hooks  = [
		'query' => $inject_ledger_entry(
			[
				'refund_order_id' => 'YS501RCONCURRENT',
				'signature'       => md5( G3_ORDER_ID . '_request_req-e2' ),
				'success'         => false,
				'status'          => 'submitting',
			]
		),
	];
	$result     = $refund( 'credit', 1000.0, 'req-e2' );
	$check(
		'E2',
		'查詢期間同一請求已被送出（submitting）：重讀後凍結，零退款、零取消授權',
		[ 'query' ] === $kinds() && 'indeterminate' === ( $result['outcome'] ?? '' )
	);

	$reset();
	G3::$script = [ 'query' => [ $query_ok() ], 'cancel' => [ $mutation_ok ], 'close' => [ $mutation_ok ] ];
	G3::$hooks  = [
		'query' => $inject_ledger_entry(
			[
				'refund_order_id' => 'YS501RCONCURRENT',
				'signature'       => md5( G3_ORDER_ID . '_request_req-e3' ),
				'success'         => true,
				'status'          => 'done',
			]
		),
	];
	$result     = $refund( 'credit', 1000.0, 'req-e3' );
	$check(
		'E3',
		'查詢期間同一請求已完成：重讀後直接回已處理，零退款、零取消授權',
		[ 'query' ] === $kinds()
			&& true === ( $result['success'] ?? null )
			&& '退款已處理。' === $msg( $result )
			&& 'YS501RCONCURRENT' === ( $result['transaction_id'] ?? '' )
	);

	$reset();
	G3::$script = [ 'query' => [ $query_ok() ], 'cancel' => [ $mutation_ok ] ];
	G3::$hooks  = [
		'query' => static function (): void {
			unset( G3::$rows[ G3_ORDER_ID ] );
		},
	];
	$result     = $refund( 'credit', 1000.0, 'req-e4' );
	$check(
		'E4',
		'查詢期間訂單不見了：不送、回找不到訂單',
		[ 'query' ] === $kinds() && 'rejected_terminal' === ( $result['outcome'] ?? '' ) && '找不到訂單。' === $msg( $result )
	);

	$reset();
	G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => '3' ] ) ], 'close' => [ $mutation_ok ] ];
	$refund( 'credit', 400.0, 'req-e5a' );
	$query_timeout = $sent( 'query' )[0]['timeout'] ?? null;
	$close_timeout = $sent( 'close' )[0]['timeout'] ?? null;
	$reset();
	G3::$script = [ 'query' => [ $query_ok() ], 'cancel' => [ $mutation_ok ] ];
	$refund( 'credit', 1000.0, 'req-e5b' );
	$cancel_timeout = $sent( 'cancel' )[0]['timeout'] ?? null;
	$reset();
	G3::$script = [ 'query' => [ $query_ok() ] ];
	( new YSNewebpayClient() )->query_trade( G3_ORDER_NO, 1000 );
	$default_timeout = G3::$requests[0]['timeout'] ?? null;
	$check(
		'E5',
		'退款前的查詢逾時 10 秒；退款、取消授權維持 30 秒；query_trade() 預設（對帳器用）仍 30 秒',
		10 === $query_timeout && 30 === $close_timeout && 30 === $cancel_timeout && 30 === $default_timeout
	);

	// ── P（本線加的）：查詢期間付款嘗試換了。D5 規則是退款只送目前付款嘗試的號碼；
	// 查詢前算出的號碼，重讀後已不是目前嘗試時，不送退款也不送取消授權，不寫帳本。──
	$repay_cases = [
		'P1' => [ '查詢期間顧客用藍新重付（號碼換新）', static function (): void {
			$detail                               = json_decode( (string) G3::$rows[ G3_ORDER_ID ]['payment_detail'], true );
			$detail['newebpay_merchant_order_no'] = 'YS501T1762499999';
			$detail['mer_trade_no']               = 'YS501T1762499999';
			G3::$rows[ G3_ORDER_ID ]['payment_detail'] = (string) wp_json_encode( $detail );
		} ],
		'P2' => [ '查詢期間顧客改用別家金流重付', static function (): void {
			G3::$rows[ G3_ORDER_ID ]['gateway_id'] = 'ys_ec_other_credit';
		} ],
	];
	foreach ( $repay_cases as $id => [ $label, $hook ] ) {
		foreach ( [ [ '0', 'cancel' ], [ '3', 'close' ] ] as [ $status, $kind ] ) {
			$reset();
			G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => $status ] ) ], $kind => [ $mutation_ok ] ];
			G3::$hooks  = [ 'query' => $hook ];
			$result     = $refund( 'credit', 1000.0, 'req-' . strtolower( $id ) . '-' . $status );
			$check(
				$id . '-' . $status,
				$label . '（CloseStatus ' . $status . '）：只查詢，零退款、零取消授權，回 rejected_terminal，不寫帳本',
				[ 'query' ] === $kinds()
					&& false === ( $result['success'] ?? null )
					&& 'rejected_terminal' === ( $result['outcome'] ?? '' )
					&& str_contains( $msg( $result ), '付款嘗試' )
					&& [] === $history()
			);
		}
	}

	// ── D：護欄，CloseStatus 3（請款完成）的退款路徑和修改前完全相同 ──
	// 期望值逐字取自修改前（71aa3c3）的 process_refund／refund_credit_card；在修改前的匯出樹上 D 組也要全綠。
	$golden_close_keys = [ 'RespondType', 'Version', 'Amt', 'MerchantOrderNo', 'TimeStamp', 'IndexType', 'CloseType' ];
	$golden_entry_keys = [ 'refund_order_id', 'amount', 'reason', 'refund_request_id', 'signature', 'success', 'status', 'message', 'requested_at' ];
	$golden_frozen     = '藍新退款結果未明（傳輸中斷或伺服器未回覆），為避免重複退款已凍結；請於藍新後台核對後人工核定。';
	foreach ( [ '3' ] as $status ) {
		$tag = 'D' . $status;

		$reset();
		G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => $status ] ) ], 'close' => [ $mutation_ok ] ];
		$result     = $refund( 'credit', 400.0, 'req-' . strtolower( $tag ) . 'a' );
		$close      = $sent( 'close' );
		$post       = $close[0]['post'] ?? [];
		$entry      = $history()[0] ?? [];
		$check(
			$tag . 'a',
			'CloseStatus ' . $status . ' 成功：回覆和修改前相同',
			[ 'success' => true, 'transaction_id' => G3_ORDER_NO, 'message' => '藍新退款請求已送出。' ] === $result
		);
		$check(
			$tag . 'b',
			'只送一次退款到測試站 CreditCard/Close，外層只有 MerchantID_ 與 PostData_，沒有取消授權',
			1 === count( $close )
				&& [] === $sent( 'cancel' )
				&& 'https://ccore.newebpay.com/API/CreditCard/Close' === ( $close[0]['url'] ?? '' )
				&& [ 'MerchantID_', 'PostData_' ] === array_keys( $close[0]['form'] ?? [] )
		);
		$check(
			$tag . 'c',
			'PostData 欄位、順序與值和修改前相同（Version 1.1、Amt 400、IndexType 1、CloseType 2）',
			$golden_close_keys === array_keys( $post )
				&& 'JSON' === $val( $post, 'RespondType' )
				&& '1.1' === $val( $post, 'Version' )
				&& '400' === $val( $post, 'Amt' )
				&& G3_ORDER_NO === $val( $post, 'MerchantOrderNo' )
				&& 1 === preg_match( '/^[0-9]{10}$/D', $val( $post, 'TimeStamp' ) )
				&& '1' === $val( $post, 'IndexType' )
				&& '2' === $val( $post, 'CloseType' )
		);
		$check(
			$tag . 'd',
			'帳本欄位和修改前相同（沒有多出欄位），記 done',
			$golden_entry_keys === array_keys( $entry )
				&& 'done' === ( $entry['status'] ?? '' )
				&& true === ( $entry['success'] ?? null )
				&& 400 === ( $entry['amount'] ?? null )
				&& '' === ( $entry['message'] ?? null )
		);

		$reset();
		G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => $status ] ) ], 'close' => [ $transport_error ] ];
		$result     = $refund( 'credit', 400.0, 'req-' . strtolower( $tag ) . 'e' );
		$check(
			$tag . 'e',
			'退款連線失敗：回覆和修改前相同（凍結），帳本停在 submitting',
			[ 'success' => false, 'outcome' => 'indeterminate', 'message' => $golden_frozen ] === $result
				&& 'submitting' === ( $history()[0]['status'] ?? '' )
		);

		$reset();
		G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => $status ] ) ], 'close' => [ [ 'code' => 500, 'raw' => 'Internal Server Error' ] ] ];
		$result     = $refund( 'credit', 400.0, 'req-' . strtolower( $tag ) . 'f' );
		$check(
			$tag . 'f',
			'退款 HTTP 500：回覆和修改前相同（凍結）',
			[ 'success' => false, 'outcome' => 'indeterminate', 'message' => $golden_frozen ] === $result
		);

		$reset();
		G3::$script = [ 'query' => [ $query_ok( [ 'CloseStatus' => $status ] ) ], 'close' => [ $mutation_rejected ] ];
		$result     = $refund( 'credit', 400.0, 'req-' . strtolower( $tag ) . 'g' );
		$check(
			$tag . 'g',
			'藍新拒絕退款、代碼不認得：畫面帶藍新訊息和代碼，交給 YS CART 的只有代碼；可重試，帳本記 failed',
			$refused(
				'藍新拒絕退款（代碼 TRA10027），這次沒有退款。請到藍新後台查這筆交易：還沒有退，就回到這裡再按一次「執行退款」；已經退了，就選「只記錄，不送金流」記錄下來。',
				'TRA10027',
				'藍新拒絕退款（測試用拒絕，代碼 TRA10027），這次沒有退款。請到藍新後台查這筆交易：還沒有退，就回到這裡再按一次「執行退款」；已經退了，就選「只記錄，不送金流」記錄下來。'
			) === $result
				&& 'failed' === ( $history()[0]['status'] ?? '' )
		);

		$reset();
		G3::$script      = [ 'query' => [ $query_ok( [ 'CloseStatus' => $status ] ) ], 'close' => [ $mutation_ok ] ];
		G3::$update_plan = [ false ];
		$result          = $refund( 'credit', 400.0, 'req-' . strtolower( $tag ) . 'h' );
		$check(
			$tag . 'h',
			'送出前帳本寫不進去：回「未送出藍新退款請求」，沒有送退款',
			$refused( '這次的退款紀錄沒有存進網站，所以未送出藍新退款請求，款項沒有動。請再按一次「執行退款」；還是一樣，請把系統日誌交給網站管理人員。' ) === $result
				&& [] === $sent( 'close' )
		);
	}

	// ── Z：護欄，查詢失敗、對不上或看不懂時零送出 ──
	// 每格：[說明, 查詢回應, 退款金額, 訊息必須含的字]。Z11～Z15 是後補的格，Z9 收緊成核對原因。
	$failed_query_with_result = static function ( string $close_status ): array {
		return [
			'code' => 200,
			'json' => [
				'Status'  => 'TRA10001',
				'Message' => '測試用拒絕查詢',
				'Result'  => [ 'MerchantOrderNo' => G3_ORDER_NO, 'CloseStatus' => $close_status, 'Amt' => 1000 ],
			],
		];
	};
	$z_cases = [
		'Z1'  => [ '查詢連線失敗', $transport_error, 1000.0, '沒有送出' ],
		'Z2'  => [ '查詢 HTTP 500', [ 'code' => 500, 'raw' => 'Internal Server Error' ], 1000.0, '沒有送出' ],
		'Z3'  => [ '查詢 2xx 但 Status 不是 SUCCESS', [ 'code' => 200, 'json' => [ 'Status' => 'TRA10001', 'Message' => '測試用查無資料' ] ], 1000.0, '沒有送出' ],
		'Z4'  => [ '查詢 2xx 但缺 Status', [ 'code' => 200, 'json' => [ 'Message' => '沒有 Status' ] ], 1000.0, '沒有送出' ],
		'Z5'  => [ '查詢成功但缺 Result', [ 'code' => 200, 'json' => [ 'Status' => 'SUCCESS', 'Message' => '查詢成功' ] ], 1000.0, '缺少交易資料' ],
		'Z6'  => [ '查詢成功但商店訂單編號對不上', $query_ok( [ 'MerchantOrderNo' => 'YS999T1' ] ), 1000.0, '對不上' ],
		'Z7'  => [ '查詢成功但缺 CloseStatus', $query_ok( [ 'CloseStatus' => null ] ), 1000.0, '看不懂' ],
		'Z8'  => [ '查詢成功但 CloseStatus 看不懂（9）', $query_ok( [ 'CloseStatus' => '9' ] ), 1000.0, '看不懂' ],
		'Z9'  => [ 'CloseStatus 0 但缺交易金額 Amt', $query_ok( [ 'CloseStatus' => '0', 'Amt' => null ] ), 1000.0, '沒有可用的交易金額' ],
		'Z11' => [ '查詢 Status 不是 SUCCESS，但帶了 CloseStatus 0、整筆的 Result', $failed_query_with_result( '0' ), 1000.0, '查不到藍新這筆交易的請款狀態' ],
		'Z12' => [ '查詢 Status 不是 SUCCESS，但帶了 CloseStatus 3 的 Result', $failed_query_with_result( '3' ), 1000.0, '查不到藍新這筆交易的請款狀態' ],
		'Z13' => [ 'CloseStatus 0、Amt 1000，退款 1200（大於交易金額）', $query_ok( [ 'CloseStatus' => '0', 'Amt' => 1000 ] ), 1200.0, '大於' ],
		'Z14' => [ 'CloseStatus 0、Amt 是 1000.5', $query_ok( [ 'CloseStatus' => '0', 'Amt' => '1000.5' ] ), 1000.0, '沒有可用的交易金額' ],
		'Z15' => [ 'CloseStatus 0、Amt 是 abc', $query_ok( [ 'CloseStatus' => '0', 'Amt' => 'abc' ] ), 1000.0, '沒有可用的交易金額' ],
	];
	foreach ( $z_cases as $id => [ $label, $response, $amount, $needle ] ) {
		$reset();
		G3::$script = [ 'query' => [ $response ], 'close' => [ $mutation_ok ], 'cancel' => [ $mutation_ok ] ];
		$result     = $refund( 'credit', $amount, 'req-' . strtolower( $id ) );
		$check(
			$id,
			$label . '：只查詢，零退款、零取消授權，回可重試並說明原因（' . $needle . '），不寫帳本',
			[ 'query' ] === $kinds()
				&& 'rejected_terminal' === ( $result['outcome'] ?? '' )
				&& str_contains( $msg( $result ), '沒有送出' )
				&& str_contains( $msg( $result ), $needle )
				&& 0 === G3::$updates
		);
	}

	$reset( [], [ 'gateway_id' => 'ys_ec_newebpay_installment' ] );
	G3::$script = [ 'query' => [ $transport_error ], 'close' => [ $mutation_ok ], 'cancel' => [ $mutation_ok ] ];
	$result     = $refund( 'inst', 1000.0, 'req-z10' );
	$check( 'Z10', '分期查詢連線失敗：零退款、零取消授權', [ 'query' ] === $kinds() && 'rejected_terminal' === ( $result['outcome'] ?? '' ) );

	// Z16：藍新設定不完整：不查詢、不送，回白話的「設定不完整」，不叫店家稍後再試。
	$reset( [], [], [ 'hash_key' => '' ] );
	G3::$script = [ 'query' => [ $query_ok() ], 'close' => [ $mutation_ok ], 'cancel' => [ $mutation_ok ] ];
	$result     = $refund( 'credit', 1000.0, 'req-z16' );
	$check(
		'Z16',
		'藍新設定不完整：零請求，回 rejected_terminal 與「設定不完整」，不寫帳本',
		[] === G3::$requests
			&& 'rejected_terminal' === ( $result['outcome'] ?? '' )
			&& str_contains( $msg( $result ), '設定不完整' )
			&& ! str_contains( $msg( $result ), '稍後再試' )
			&& 0 === G3::$updates
	);

	// ── R（1.1.6）：藍新拒絕時的句子、回傳與訂單紀錄。代碼照手冊 NDNF-1.1.9 第 79～82 頁 ──
	$refuse = static function ( string $kind, string $code, string $request_id, bool $keep = false ) use ( $reset, $refund, $query_ok ): array {
		if ( ! $keep ) {
			$reset( [], 'ewallet' === $kind ? [ 'gateway_id' => 'ys_ec_newebpay_linepay' ] : [] );
		}
		$answer     = [ 'code' => 200, 'json' => [ 'Status' => $code, 'Message' => '測試用原文！' ] ];
		G3::$script = 'query' === $kind
			? [ 'query' => [ $answer ] ]
			: [ 'query' => [ $query_ok( [ 'CloseStatus' => 'close' === $kind ? '3' : '0' ] ) ], $kind => [ $answer ] ];

		return $refund( 'ewallet' === $kind ? 'linepay' : 'credit', 1000.0, $request_id );
	};
	// [ 送的是什麼, 藍新的代碼, 句子裡的下一步 ]
	$known = [
		[ 'cancel', 'TRA10048', '請明天再按一次「執行退款」' ],
		[ 'cancel', 'TRA10095', '請明天再按一次「執行退款」' ],
		[ 'cancel', 'TRA20011', '請再按一次「執行退款」，系統會改送退款' ],
		[ 'close', 'TRA10047', '查撥款日，過了那一天再按一次' ],
		[ 'close', 'TRA10049', '到藍新後台看退款結果' ],
		[ 'close', 'TRA20027', '到藍新後台看退款結果' ],
		[ 'close', 'TRA10045', '到藍新後台看退款結果' ],
		[ 'close', 'TRA10036', '改好退款金額' ],
		[ 'close', 'TRA10039', '改好退款金額' ],
		[ 'close', 'TRA20028', '補足餘額或改小退款金額' ],
		[ 'close', 'TRA10029', '請用匯款等方式退給顧客' ],
		[ 'close', 'TRA10675', '把退款金額改成整筆金額' ],
		[ 'close', 'TRA10058', '把退款金額改成整筆金額' ],
		[ 'close', 'TRA10702', '請過一小時再按一次' ],
		[ 'close', 'TRA11002', '請過四小時再按一次' ],
		[ 'close', 'TRA10046', '請聯絡藍新客服處理' ],
		[ 'close', 'TRA10013', '請聯絡藍新客服開通' ],
		[ 'query', 'TRA10021', '收這筆款時用的那一組' ],
		[ 'query', 'TRA10071', '請過四小時再按一次' ],
		[ 'query', 'TRA10054', '到藍新後台複製正確的' ],
		[ 'ewallet', '1103', '收這筆款時用的那一組' ],
		[ 'ewallet', '1107', '請款完成後再按一次' ],
		[ 'ewallet', '1108', '把退款金額改成整筆金額' ],
		[ 'ewallet', '1116', '補足餘額或改小退款金額' ],
		[ 'ewallet', '4104', '到藍新後台複製正確的' ],
	];
	$wrong = [];
	foreach ( $known as [ $kind, $code, $step ] ) {
		$result = $refuse( $kind, $code, 'req-r1-' . $kind . '-' . $code );
		$event  = array_values( G3::$events )[0] ?? [];
		if ( $refused( $msg( $result ), $code ) !== $result || ! str_contains( $msg( $result ), $step ) || str_contains( $msg( $result ), '測試用' )
			|| 1 !== count( G3::$events ) || 'newebpay_refund_refused' !== ( $event[1] ?? '' ) || [ 'error_code' => $code ] !== ( $event[2]['meta'] ?? null )
			|| '退款失敗。' . $msg( $result ) . '藍新回覆的代碼是 ' . $code . '。' !== ( $event[2]['message'] ?? '' ) ) {
			$wrong[ $kind . ' ' . $code ] = $msg( $result );
		}
	}
	$check( 'R1', '手冊有寫的代碼：每一種都寫得出店家現在能做的下一步，不帶藍新原文；訂單紀錄記一筆，附代碼 ' . json_encode( $wrong, JSON_UNESCAPED_UNICODE ), [] === $wrong );

	// 同一個代碼在取消授權和退款的意思不同，或只對其中一種成立。
	$check(
		'R2',
		'TRA10047 在取消授權時不說「還沒有撥款」；TRA20011 只有取消授權時說「改送退款」',
		str_contains( $msg( $refuse( 'cancel', 'TRA10047', 'req-r2-a' ) ), '藍新拒絕取消授權（測試用原文，代碼 TRA10047）' )
			&& str_contains( $msg( $refuse( 'close', 'TRA20011', 'req-r2-b' ) ), '藍新拒絕退款（測試用原文，代碼 TRA20011）' )
	);

	$wrong = [];
	foreach ( [ 'cancel' => '藍新拒絕取消授權（', 'close' => '藍新拒絕退款（', 'ewallet' => '藍新拒絕退款（', 'query' => '這次沒有送出退款：查不到藍新這筆交易的請款狀態（' ] as $kind => $head ) {
		$result = $refuse( $kind, 'TRA99999', 'req-r3-' . $kind );
		$given  = (string) ( $result['provider_response']['merchant_message'] ?? '' );
		if ( ! str_starts_with( $msg( $result ), $head . '測試用原文，代碼 TRA99999）' ) || ! str_starts_with( $given, $head . '代碼 TRA99999）' )
			|| '退款失敗。' . $given !== ( array_values( G3::$events )[0][2]['message'] ?? '' ) ) {
			$wrong[ $kind ] = $result;
		}
	}
	$check( 'R3', '手冊沒有的代碼：畫面帶藍新原文與代碼，交給 YS CART 和訂單紀錄只寫一次代碼 ' . json_encode( $wrong, JSON_UNESCAPED_UNICODE ), [] === $wrong );

	$odd = $refuse( 'close', '<b>1</b>', 'req-r4' );
	$check( 'R4', '代碼的格式不對：不交出去，句子裡也沒有', ! str_contains( (string) json_encode( $odd['provider_response'] ?? [] ) . ( array_values( G3::$events )[0][2]['message'] ?? '<b>' ), '<' )
		&& ! array_key_exists( 'code', $odd['provider_response'] ?? [ 'code' => '' ] ) );

	$first = $refuse( 'cancel', 'TRA10048', 'req-r5-a' );
	$again = $refuse( 'cancel', 'TRA10048', 'req-r5-a', true );
	$same  = count( G3::$events );
	$refuse( 'cancel', 'TRA10048', 'req-r5-b', true );
	$check( 'R5', '同一次退款重送、原因一樣：訂單紀錄只有一筆；另外再退一次才有第二筆', $first === $again && 1 === $same && 2 === count( G3::$events ) );

	$reset();
	G3::$events_throw = true;
	G3::$script       = [ 'query' => [ $query_ok( [ 'CloseStatus' => '1' ] ) ] ];
	$result           = ( new YSNewebpayCreditGateway() )->process_refund( G3_ORDER_ID, 1000.0, '測試退款', [ 'refund_request_id' => 'req-r6' ] );
	$check( 'R6', '訂單紀錄寫不進去：退款的回覆不變', $refused( $capture_pending_message ) === $result );

	$reset();
	$zero = $refund( 'credit', 0.0, 'req-r7' );
	$check( 'R7', '退款金額 0 元：不送，說明要改金額', str_contains( $msg( $zero ), '1 元以上' ) );
	$check( 'R0', '每一次沒有退款（' . $refusals . ' 次）都有原因、下一步與訂單紀錄，沒有「稍後再試」這類的話 ' . json_encode( array_slice( $loose, 0, 3 ), JSON_UNESCAPED_UNICODE ), [] === $loose && $refusals > 60 );

	// YS CART 自己會寫的版本：這裡才定義那個方法，前面都是沒有的版本。
	eval( 'namespace YangSheep\\Ecommerce\\Handlers; final class YSRefundHandler { public static bool $writes = true; public static function logs_gateway_refusal(): bool { return self::$writes; } }' );
	$reset();
	G3::$script = [ 'query' => [ $query_ok() ], 'cancel' => [ $in_capture ] ];
	$result     = ( new YSNewebpayCreditGateway() )->process_refund( G3_ORDER_ID, 1000.0, '測試退款', [ 'refund_request_id' => 'req-r8' ] );
	$check( 'R8', 'YS CART 自己會寫訂單紀錄的版本：外掛不寫，原因照樣交出去', [] === G3::$events && $refused( $capture_pending_message, 'TRA10048' ) === $result );

	echo PHP_EOL . 'v1100 credit refund route contract: ' . $pass . ' PASS / ' . $fail . ' FAIL' . PHP_EOL;
	exit( $fail > 0 ? 1 : 0 );
}
