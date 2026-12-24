<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

use YangSheep\Ecommerce\Utils\YSCrypto;
use YangSheep\Ecommerce\Utils\YSLogger;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayHttp::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayHttp.php';
}

final class YSNewebpayClient {
	/** 取消授權已受理、由金融機構批次處理（手冊 NDNF-1.1.9 4.4.2，p.63）。 */
	public const CANCEL_IN_BATCH = 'TRA20001';
	/** 這筆交易正在請款，請款完成後才能退款（手冊 NDNF-1.1.9 第 5 章，p.81）。 */
	public const CAPTURE_IN_PROGRESS = 'TRA10048';
	/** 電子錢包退款的 PaymentType（手冊 NDNF-1.1.9 4.6.1，p.74）。 */
	public const EWALLET_LINE_PAY = 'LINEPAY';

	private const MPG_TEST_URL           = 'https://ccore.newebpay.com/MPG/mpg_gateway';
	private const MPG_PROD_URL           = 'https://core.newebpay.com/MPG/mpg_gateway';
	private const QUERY_TEST_URL         = 'https://ccore.newebpay.com/API/QueryTradeInfo';
	private const QUERY_PROD_URL         = 'https://core.newebpay.com/API/QueryTradeInfo';
	private const CREDIT_CLOSE_TEST_URL  = 'https://ccore.newebpay.com/API/CreditCard/Close';
	private const CREDIT_CLOSE_PROD_URL  = 'https://core.newebpay.com/API/CreditCard/Close';
	private const CREDIT_CANCEL_TEST_URL = 'https://ccore.newebpay.com/API/CreditCard/Cancel';
	private const CREDIT_CANCEL_PROD_URL = 'https://core.newebpay.com/API/CreditCard/Cancel';
	private const EWALLET_REFUND_TEST_URL = 'https://ccore.newebpay.com/API/EWallet/refund';
	private const EWALLET_REFUND_PROD_URL = 'https://core.newebpay.com/API/EWallet/refund';

	/** 電子錢包退款申請完成（手冊 4.6，p.73）。 */
	private const EWALLET_REFUNDED = '1000';
	/** 電子錢包退款還沒有結果：1109 退款交易申請中、9000 網路連線失敗（手冊第 5 章，p.82）。不能當成沒有退款，重送會退兩次。 */
	private const EWALLET_UNCLEAR  = [ '1109', '9000' ];

	public const MPG_VERSION = '2.3';

	private string $merchant_id;
	private string $hash_key;
	private string $hash_iv;
	private bool $test_mode;
	private bool $debug_enabled;
	private int $last_http_status = 0;

	public function __construct( array $overrides = [] ) {
		$this->merchant_id   = (string) ( $overrides['merchant_id'] ?? YSNewebpaySettings::get( 'merchant_id', '' ) );
		$this->hash_key      = $this->decrypt_secret( (string) ( $overrides['hash_key'] ?? YSNewebpaySettings::get( 'hash_key', '' ) ) );
		$this->hash_iv       = $this->decrypt_secret( (string) ( $overrides['hash_iv'] ?? YSNewebpaySettings::get( 'hash_iv', '' ) ) );
		$this->test_mode     = '1' === (string) ( $overrides['test_mode'] ?? YSNewebpaySettings::get( 'test_mode', '1' ) );
		$this->debug_enabled = '1' === (string) ( $overrides['debug_enabled'] ?? YSNewebpaySettings::get( 'debug_enabled', '0' ) );
	}

	private function decrypt_secret( string $stored ): string {
		if ( '' === $stored ) {
			return '';
		}

		$decrypted = YSCrypto::decrypt_from_storage( $stored );
		return '' !== $decrypted ? $decrypted : $stored;
	}

	public function is_configured(): bool {
		return '' !== $this->merchant_id && '' !== $this->hash_key && '' !== $this->hash_iv;
	}

	/**
	 * @return array<int,string>
	 */
	public function get_missing_settings(): array {
		$missing = [];
		if ( '' === $this->merchant_id ) {
			$missing[] = 'merchant_id';
		}
		if ( '' === $this->hash_key ) {
			$missing[] = 'hash_key';
		}
		if ( '' === $this->hash_iv ) {
			$missing[] = 'hash_iv';
		}

		return $missing;
	}

	public function is_test_mode(): bool {
		return $this->test_mode;
	}

	public function get_last_http_status(): int {
		return $this->last_http_status;
	}

	public function get_mpg_url(): string {
		return $this->test_mode ? self::MPG_TEST_URL : self::MPG_PROD_URL;
	}

	public function get_query_url(): string {
		return $this->test_mode ? self::QUERY_TEST_URL : self::QUERY_PROD_URL;
	}

	/**
	 * @param array<string,mixed> $trade_data
	 * @return array{action_url:string,fields:array<string,string>}
	 */
	public function build_mpg_form( array $trade_data ): array {
		$trade_data['MerchantID']  = $this->merchant_id;
		$trade_data['RespondType'] = 'JSON';
		$trade_data['Version']     = self::MPG_VERSION;
		$trade_data['TimeStamp']   = (string) time();

		$trade_info = $this->encrypt_trade_info( $trade_data );
		$trade_sha  = $this->generate_trade_sha( $trade_info );

		return [
			'action_url' => $this->get_mpg_url(),
			'fields'     => [
				'MerchantID' => $this->merchant_id,
				'TradeInfo'  => $trade_info,
				'TradeSha'   => $trade_sha,
				'Version'    => self::MPG_VERSION,
				'EncryptType'=> '0',
			],
		];
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public function encrypt_trade_info( array $data ): string {
		return $this->encrypt( http_build_query( $data ) );
	}

	private function encrypt( string $payload ): string {
		$encrypted = openssl_encrypt(
			$payload,
			'AES-256-CBC',
			trim( $this->hash_key ),
			OPENSSL_RAW_DATA,
			trim( $this->hash_iv )
		);

		return false !== $encrypted ? bin2hex( $encrypted ) : '';
	}

	/**
	 * 解密藍新回傳的 TradeInfo。寫法照手冊 NDNF-1.1.9 4.1.4（p.24–25）：不讓 openssl 去補位，自己依最後一個位元組去掉。
	 * 藍新以 32 位元組為一塊補位，補的長度是 1～32；openssl 內建的去補位只認 AES 的 16，補 17 以上時會解不開。
	 */
	public function decrypt_trade_info( string $trade_info ): ?string {
		$binary = @hex2bin( trim( $trade_info ) );
		if ( false === $binary ) {
			return null;
		}

		$decrypted = openssl_decrypt(
			$binary,
			'AES-256-CBC',
			trim( $this->hash_key ),
			OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
			trim( $this->hash_iv )
		);
		if ( false === $decrypted || '' === $decrypted ) {
			return null;
		}

		$padding = ord( substr( $decrypted, -1 ) );
		if ( $padding < 1 || $padding > 32 || $padding > strlen( $decrypted )
			|| substr( $decrypted, -$padding ) !== str_repeat( chr( $padding ), $padding ) ) {
			return null;
		}

		return substr( $decrypted, 0, -$padding );
	}

	public function generate_trade_sha( string $trade_info ): string {
		return strtoupper( hash( 'sha256', 'HashKey=' . $this->hash_key . '&' . $trade_info . '&HashIV=' . $this->hash_iv ) );
	}

	public function verify_trade_sha( string $trade_info, string $trade_sha ): bool {
		if ( '' === $trade_info || '' === $trade_sha || '' === $this->hash_key || '' === $this->hash_iv ) {
			return false;
		}

		return hash_equals( $this->generate_trade_sha( $trade_info ), strtoupper( trim( $trade_sha ) ) );
	}

	/**
	 * @param array<string,mixed> $params
	 * @param bool|null           $signature_verified 回填外層 TradeSha 的驗章結果（true＝簽章正確，之後解密或解析失敗也算已驗章）。
	 * @param string|null         $reason             驗不過時回填原因，給日誌用；不含金鑰與送來的內容。
	 * @return array<string,mixed>|null
	 */
	public function verify_and_decode_callback( array $params, ?bool &$signature_verified = null, ?string &$reason = null ): ?array {
		$reason     = '';
		$trade_info = $params['TradeInfo'] ?? '';
		$trade_sha  = $params['TradeSha'] ?? '';
		$missing    = array_keys( array_filter(
			[ 'TradeInfo' => $trade_info, 'TradeSha' => $trade_sha ],
			static fn ( mixed $value ): bool => ! is_string( $value ) || '' === $value
		) );
		if ( [] !== $missing ) {
			$signature_verified = false;
			$reason             = '少欄位：' . implode( '、', $missing );
			return null;
		}

		$signature_verified = $this->verify_trade_sha( $trade_info, $trade_sha );
		if ( ! $signature_verified ) {
			$sender = $params['MerchantID'] ?? '';
			$reason = '雜湊不同（TradeSha）：送來的內容和外掛設定的 HashKey、HashIV 算不起來'
				. ( is_string( $sender ) && '' !== $sender && $sender !== $this->merchant_id ? '；送來的商店代號和外掛設定的也不同' : '' );
			return null;
		}

		$decrypted = $this->decrypt_trade_info( $trade_info );
		if ( null === $decrypted ) {
			$reason = '解密失敗（TradeInfo）';
			return null;
		}

		$decoded = self::decode_payload( $decrypted );
		if ( ! is_array( $decoded ) ) {
			$reason = '解密後的內容看不懂';
			return null;
		}

		$decoded['_raw_decrypted'] = $this->debug_enabled ? $decrypted : '';
		$decoded['_trade_sha']     = $trade_sha;

		if ( ! $this->verify_optional_check_code( $decoded ) ) {
			YSLogger::warning( 'newebpay', 'CheckCode verification failed', [
				'merchant_order_no' => self::extract_result_value( $decoded, 'MerchantOrderNo' ),
			] );
			$reason = '檢查碼不同（CheckCode）';
			return null;
		}

		return $decoded;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function decode_payload( string $payload ): ?array {
		$payload = trim( $payload );
		if ( '' === $payload ) {
			return null;
		}

		$json = json_decode( $payload, true );
		if ( is_array( $json ) ) {
			if ( isset( $json['Result'] ) && is_string( $json['Result'] ) ) {
				$result_json = json_decode( $json['Result'], true );
				if ( is_array( $result_json ) ) {
					$json['Result'] = $result_json;
				}
			}
			return $json;
		}

		$query = [];
		parse_str( $payload, $query );
		return is_array( $query ) && ! empty( $query ) ? $query : null;
	}

	public static function extract_result_value( array $payload, string $key, string $fallback = '' ): string {
		if ( isset( $payload['Result'] ) && is_array( $payload['Result'] ) && array_key_exists( $key, $payload['Result'] ) ) {
			return (string) $payload['Result'][ $key ];
		}
		if ( array_key_exists( $key, $payload ) ) {
			return (string) $payload[ $key ];
		}

		return $fallback;
	}

	public function generate_query_check_value( string $merchant_order_no, int $amount ): string {
		$input = 'IV=' . $this->hash_iv
			. '&Amt=' . $amount
			. '&MerchantID=' . $this->merchant_id
			. '&MerchantOrderNo=' . $merchant_order_no
			. '&Key=' . $this->hash_key;

		return strtoupper( hash( 'sha256', $input ) );
	}

	/**
	 * @param int $timeout HTTP 逾時秒數。預設 30（對帳器沿用）；退款前查詢傳 10，見 YSNewebpayGatewayBase。
	 * @return array{success:bool,data:array<string,mixed>|null,message:string}
	 */
	public function query_trade( string $merchant_order_no, int $amount, int $timeout = 30 ): array {
		$params = [
			'MerchantID'      => $this->merchant_id,
			'Version'         => '1.3',
			'RespondType'     => 'JSON',
			'CheckValue'      => $this->generate_query_check_value( $merchant_order_no, $amount ),
			'TimeStamp'       => (string) time(),
			'MerchantOrderNo' => $merchant_order_no,
			'Amt'             => (string) $amount,
		];

		return $this->post_form( $this->get_query_url(), $params, 'query_trade', $merchant_order_no, $timeout );
	}

	/**
	 * @return array{success:bool,data:array<string,mixed>|null,message:string}
	 */
	public function refund_credit_card( string $merchant_order_no, int $amount ): array {
		$data = [
			'RespondType'     => 'JSON',
			'Version'         => '1.1',
			'Amt'             => (string) $amount,
			'MerchantOrderNo' => $merchant_order_no,
			'TimeStamp'       => (string) time(),
			'IndexType'       => '1',
			'CloseType'       => '2',
		];

		return $this->post_encrypted_api(
			$this->test_mode ? self::CREDIT_CLOSE_TEST_URL : self::CREDIT_CLOSE_PROD_URL,
			$data,
			'refund_credit_card'
		);
	}

	/**
	 * 信用卡取消授權（CreditCard/Cancel，Version 1.0）。
	 *
	 * 只給「還沒請款、整筆退」用；呼叫端只在退款金額等於交易金額時呼叫，所以 Amt 就是授權金額。
	 * 送法與回應判讀和退款相同（MerchantID_＋PostData_；連線失敗、HTTP 非 2xx、缺 Status＝結果不明）。
	 * 藍新回 CANCEL_IN_BATCH 時是已受理，也算成功；回傳的 data.Status 分得出來。
	 *
	 * @return array{success:bool,data:array<string,mixed>|null,message:string}
	 */
	public function cancel_credit_card( string $merchant_order_no, int $amount ): array {
		$data = [
			'RespondType'     => 'JSON',
			'Version'         => '1.0',
			'Amt'             => (string) $amount,
			'MerchantOrderNo' => $merchant_order_no,
			'IndexType'       => '1',
			'TimeStamp'       => (string) time(),
		];

		return $this->post_encrypted_api(
			$this->test_mode ? self::CREDIT_CANCEL_TEST_URL : self::CREDIT_CANCEL_PROD_URL,
			$data,
			'cancel_credit_card',
			[ self::CANCEL_IN_BATCH ]
		);
	}

	/**
	 * 電子錢包退款（手冊 NDNF-1.1.9 4.6，p.69–76）。和其他 API 不同：內容用 JSON 加密，外層欄位是 UID_、EncryptData_、HashData_，
	 * 成功的代碼是 1000（手冊 p.84 也提醒這支要用 JSON）。
	 *
	 * @param string $payment_type 錢包種類（EWALLET_LINE_PAY）
	 * @return array{success:bool,data:array<string,mixed>|null,message:string}
	 */
	public function refund_ewallet( string $payment_type, string $merchant_order_no, int $amount ): array {
		$encrypted = $this->encrypt( (string) wp_json_encode( [
			'MerchantOrderNo' => $merchant_order_no,
			'Amount'          => (string) $amount,
			'TimeStamp'       => (string) time(),
			'PaymentType'     => $payment_type,
		] ) );
		if ( '' === $encrypted ) {
			return [
				'success' => false,
				'data'    => null,
				'message' => YSNewebpayHttp::NOT_ENCRYPTED,
			];
		}

		return $this->post_form(
			$this->test_mode ? self::EWALLET_REFUND_TEST_URL : self::EWALLET_REFUND_PROD_URL,
			[
				'UID_'         => $this->merchant_id,
				'Version_'     => '1.1',
				'EncryptData_' => $encrypted,
				'RespondType_' => 'JSON',
				'HashData_'    => $this->generate_trade_sha( $encrypted ),
			],
			'refund_ewallet',
			$merchant_order_no,
			30,
			[ self::EWALLET_REFUNDED ],
			self::EWALLET_UNCLEAR
		);
	}

	/**
	 * @param array<string,mixed> $data
	 * @param list<string>        $accepted SUCCESS 以外，也代表藍新已受理的代碼
	 * @return array{success:bool,data:array<string,mixed>|null,message:string}
	 */
	private function post_encrypted_api( string $url, array $data, string $context, array $accepted = [] ): array {
		$post_data = $this->encrypt_trade_info( $data );
		if ( '' === $post_data ) {
			return [
				'success' => false,
				'data'    => null,
				'message' => YSNewebpayHttp::NOT_ENCRYPTED,
			];
		}

		return $this->post_form(
			$url,
			[
				'MerchantID_' => $this->merchant_id,
				'PostData_'   => $post_data,
			],
			$context,
			(string) ( $data['MerchantOrderNo'] ?? '' ),
			30,
			$accepted
		);
	}

	/**
	 * 每一種沒有成功的結果都留一筆日誌：連線失敗、HTTP 非 2xx、回應看不懂、藍新回覆失敗。
	 *
	 * @param array<string,mixed> $params
	 * @param string              $merchant_order_no 只給日誌用
	 * @param list<string>        $accepted          SUCCESS 以外，也代表藍新已受理的代碼
	 * @param list<string>        $unclear           藍新有回覆，但還不知道有沒有成功的代碼（結果不明）
	 * @return array{success:bool,data:array<string,mixed>|null,message:string}
	 */
	private function post_form( string $url, array $params, string $context, string $merchant_order_no, int $timeout = 30, array $accepted = [], array $unclear = [] ): array {
		if ( ! $this->is_configured() ) {
			return [
				'success' => false,
				'data'    => null,
				'message' => YSNewebpayHttp::NOT_CONFIGURED,
			];
		}

		$response = wp_remote_post(
			$url,
			[
				'timeout'     => $timeout,
				'redirection' => 0,
				'user-agent'  => YSNewebpayHttp::user_agent(),
				'sslverify'   => true,
				'headers'     => [ 'Content-Type' => 'application/x-www-form-urlencoded' ],
				'body'        => http_build_query( $params ),
			]
		);
		$secrets = [ $this->hash_key, $this->hash_iv ];

		if ( is_wp_error( $response ) ) {
			$this->last_http_status = 0;
			YSLogger::error( 'newebpay', $context . ' HTTP error', [
				'merchant_order_no' => $merchant_order_no,
				'message'           => YSNewebpayHttp::redact( $response->get_error_message(), $secrets ),
			] );
			// 連線層失敗（timeout 等）＝結果不明——退款 caller 據此凍結而非重送。
			return [
				'success'       => false,
				'indeterminate' => true,
				'data'          => null,
				'message'       => $response->get_error_message(),
			];
		}

		$this->last_http_status = (int) wp_remote_retrieve_response_code( $response );
		$raw                    = (string) wp_remote_retrieve_body( $response );
		$data                   = json_decode( $raw, true );

		if ( ! is_array( $data ) ) {
			parse_str( $raw, $parsed );
			$data = is_array( $parsed ) ? $parsed : [];
		}

		$http_ok = ( $this->last_http_status >= 200 && $this->last_http_status < 300 );
		$answer  = [
			'merchant_order_no' => $merchant_order_no,
			'http_status'       => $this->last_http_status,
			'error_code'        => is_scalar( $data['Status'] ?? null ) ? (string) $data['Status'] : '',
		];
		if ( ! $http_ok ) {
			// HTTP 非 2xx＝伺服器層不確定（server 可能已收並處理）→ indeterminate。
			YSLogger::error( 'newebpay', $context . ' 沒有得到藍新的正常回應（HTTP ' . $this->last_http_status . '）', $answer + [
				'raw_head' => YSNewebpayHttp::log_head( $raw, $secrets ),
			] );
			return [
				'success'       => false,
				'indeterminate' => true,
				'data'          => $data,
				'message'       => (string) ( $data['Message'] ?? YSNewebpayHttp::unexplained( $this->last_http_status, '' ) ),
			];
		}

		// 2xx 但**不符成功 envelope**（body 無法解析成陣列／缺 Status 業務碼）＝
		// 無法判定藍新是否已處理 → indeterminate。舊版把「缺 Status」歸成 terminal，
		// 會解除凍結、允許再次退款＝重複退款風險。
		if ( ! is_array( $data ) || ! isset( $data['Status'] ) || '' === trim( (string) $data['Status'] ) ) {
			YSLogger::error( 'newebpay', $context . ' 回應不符 envelope（缺 Status）', $answer + [
				'raw_head' => YSNewebpayHttp::log_head( $raw, $secrets ),
			] );
			return [
				'success'       => false,
				'indeterminate' => true,
				'data'          => is_array( $data ) ? $data : [],
				'message'       => '藍新回應缺少 Status 業務碼（回應異常，結果未明）。',
			];
		}

		$status = strtoupper( (string) $data['Status'] );
		if ( in_array( $status, $accepted, true ) ) {
			YSLogger::info( 'newebpay', $context . ' 藍新已受理，尚待後續處理', $answer + [
				'message' => YSNewebpayHttp::redact( (string) ( $data['Message'] ?? '' ), $secrets ),
			] );
		} elseif ( in_array( $status, $unclear, true ) ) {
			$message = (string) ( $data['Message'] ?? '' );
			YSLogger::error( 'newebpay', $context . ' 藍新還沒有結果', $answer + [ 'message' => YSNewebpayHttp::redact( $message, $secrets ) ] );
			return [
				'success'       => false,
				'indeterminate' => true,
				'data'          => $data,
				'message'       => $message,
			];
		} elseif ( 'SUCCESS' !== $status ) {
			// HTTP 2xx 且 envelope 完整但業務碼非 SUCCESS＝provider 明確拒絕
			// （terminal，可安全重試）。
			$message = (string) ( $data['Message'] ?? YSNewebpayHttp::unexplained( $this->last_http_status, $status ) );
			$answer += [ 'message' => YSNewebpayHttp::redact( $message, $secrets ) ];
			// 查詢是排程的例行動作（顧客沒送出付款也會查無），記一般等級；退款、取消授權被拒記警告。
			if ( 'query_trade' === $context ) {
				YSLogger::info( 'newebpay', $context . ' 藍新回覆失敗', $answer );
			} else {
				YSLogger::warning( 'newebpay', $context . ' 藍新回覆失敗', $answer );
			}
			return [
				'success'       => false,
				'indeterminate' => false,
				'data'          => $data,
				'message'       => $message,
			];
		}

		return [
			'success' => true,
			'data'    => $data,
			'message' => '',
		];
	}

	private function verify_optional_check_code( array $payload ): bool {
		$check_code = self::extract_result_value( $payload, 'CheckCode' );
		if ( '' === $check_code ) {
			return true;
		}

		$fields = [
			'Amt'             => self::extract_result_value( $payload, 'Amt' ),
			'MerchantID'      => self::extract_result_value( $payload, 'MerchantID' ),
			'MerchantOrderNo' => self::extract_result_value( $payload, 'MerchantOrderNo' ),
			'TradeNo'         => self::extract_result_value( $payload, 'TradeNo' ),
		];
		ksort( $fields );

		$input = 'HashIV=' . $this->hash_iv . '&' . http_build_query( $fields ) . '&HashKey=' . $this->hash_key;
		$hash  = strtoupper( hash( 'sha256', $input ) );

		return hash_equals( $hash, strtoupper( $check_code ) );
	}
}
