<?php

namespace YangSheep\YSCartNewebpay\Logistics\Newebpay;

use YangSheep\Ecommerce\Utils\YSCrypto;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayHttp;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayHttp::class, false ) ) {
	require_once dirname( __DIR__, 2 ) . '/Gateway/Newebpay/YSNewebpayHttp.php';
}

/**
 * 藍新超商物流（物流服務技術串接手冊 NDNSv1.0.0）。
 *
 * 送出的內層資料照藍新提供的物流範例程式：表單欄位依序放進物件，值都是字串，用 json_encode 的預設寫法（中文是 \uXXXX、斜線是 \/），
 * AES-256-CBC 標準補位後轉十六進位，再算 HashData_。格式不同時藍新解不開，回 4104「加密資料有誤」。
 */
final class YSNewebpayLogisticsClient {
	private const TEST_BASE_URL = 'https://ccore.newebpay.com/API/Logistic/';
	private const PROD_BASE_URL = 'https://core.newebpay.com/API/Logistic/';

	public const API_VERSION = '1.0';

	/** 每一支 API 的內層欄位與順序，同範例程式的表單；不在表上的不送，沒有給的不送。 */
	private const REQUEST_FIELDS = [
		'storeMap'       => [ 'LgsType', 'ShipType', 'MerchantOrderNo', 'Version', 'TimeStamp', 'RespondType', 'UID_', 'ReturnURL', 'ExtraData', 'StoreName', 'StoreTel', 'StoreAddr', 'StoreID' ],
		'createShipment' => [ 'LgsType', 'TradeType', 'ShipType', 'MerchantOrderNo', 'Amt', 'Version', 'TimeStamp', 'RespondType', 'UID_', 'NotifyURL', 'ItemDesc', 'UserName', 'UserTel', 'UserEmail', 'StoreID' ],
		'getShipmentNo'  => [ 'MerchantOrderNo', 'Version', 'TimeStamp', 'RespondType', 'UID_' ],
		'printLabel'     => [ 'LgsType', 'ShipType', 'MerchantOrderNo', 'Version', 'TimeStamp', 'RespondType', 'UID_' ],
		'queryShipment'  => [ 'MerchantOrderNo', 'Version', 'TimeStamp', 'RespondType', 'UID_' ],
		'modifyShipment' => [ 'UID_', 'MerchantOrderNo', 'LgsType', 'ShipType', 'UserName', 'UserTel', 'UserEmail', 'StoreID', 'Version', 'TimeStamp', 'RespondType' ],
		'trace'          => [ 'MerchantOrderNo', 'Version', 'TimeStamp', 'RespondType', 'UID_' ],
	];

	private string $uid;
	private string $hash_key;
	private string $hash_iv;
	private bool $test_mode;
	private bool $debug_enabled;
	private int $last_http_status = 0;

	/**
	 * @param array<string,mixed> $overrides
	 */
	public function __construct( array $overrides = [] ) {
		$this->uid           = (string) ( $overrides['uid'] ?? $overrides['merchant_id'] ?? YSNewebpaySettings::get( 'merchant_id', '' ) );
		// 前後空白先去掉：加密與雜湊要用同一組金鑰。
		$this->hash_key      = trim( $this->decrypt_secret( (string) ( $overrides['hash_key'] ?? YSNewebpaySettings::get( 'hash_key', '' ) ) ) );
		$this->hash_iv       = trim( $this->decrypt_secret( (string) ( $overrides['hash_iv'] ?? YSNewebpaySettings::get( 'hash_iv', '' ) ) ) );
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
		return '' !== $this->uid && '' !== $this->hash_key && '' !== $this->hash_iv;
	}

	public function get_base_url(): string {
		return $this->test_mode ? self::TEST_BASE_URL : self::PROD_BASE_URL;
	}

	public function get_endpoint_url( string $api ): string {
		return $this->get_base_url() . ltrim( $api, '/' );
	}

	public function get_last_http_status(): int {
		return $this->last_http_status;
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array{action_url:string,fields:array<string,string>}
	 */
	public function build_store_map_form( array $payload ): array {
		return $this->build_foreground_form( 'storeMap', $payload );
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array{action_url:string,fields:array<string,string>}
	 */
	public function build_print_label_form( array $payload ): array {
		return $this->build_foreground_form( 'printLabel', $payload );
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array{action_url:string,fields:array<string,string>}
	 */
	public function build_foreground_form( string $api, array $payload ): array {
		return [
			'action_url' => $this->get_endpoint_url( $api ),
			'fields'     => $this->build_envelope( $api, $payload ),
		];
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array<string,string>
	 */
	public function build_envelope( string $api, array $payload ): array {
		$encrypt_data = $this->encrypt_payload( $this->request_fields( $api, $payload ) );

		return [
			'UID_'          => $this->uid,
			'EncryptData_'  => $encrypt_data,
			'HashData_'     => $this->generate_hash_data( $encrypt_data ),
			'Version_'      => self::API_VERSION,
			'RespondType_'  => 'JSON',
		];
	}

	/**
	 * 照 REQUEST_FIELDS 排好內層欄位，補上版本、回傳格式與商店代號；值一律是字串，多筆商店訂單編號是清單。
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,string|list<string>>
	 */
	private function request_fields( string $api, array $payload ): array {
		if ( ! isset( self::REQUEST_FIELDS[ $api ] ) ) {
			throw new \InvalidArgumentException( 'Unknown NewebPay logistics API: ' . $api );
		}

		$payload['Version']     = self::API_VERSION;
		$payload['RespondType'] = 'JSON';
		$payload['UID_']        = $this->uid;

		$fields = [];
		foreach ( self::REQUEST_FIELDS[ $api ] as $name ) {
			if ( ! isset( $payload[ $name ] ) ) {
				continue;
			}
			$fields[ $name ] = is_array( $payload[ $name ] )
				? array_values( array_map( 'strval', $payload[ $name ] ) )
				: (string) $payload[ $name ];
		}

		return $fields;
	}

	/**
	 * @param array<string,string|list<string>> $fields
	 */
	private function encrypt_payload( array $fields ): string {
		$encrypted = openssl_encrypt(
			(string) wp_json_encode( $fields ),
			'AES-256-CBC',
			$this->hash_key,
			OPENSSL_RAW_DATA,
			$this->hash_iv
		);

		return false !== $encrypted ? bin2hex( $encrypted ) : '';
	}

	public function decrypt_payload( string $encrypt_data ): ?array {
		$binary = @hex2bin( trim( $encrypt_data ) );
		if ( false === $binary ) {
			return null;
		}

		$decrypted = openssl_decrypt(
			$binary,
			'aes-256-cbc',
			$this->hash_key,
			OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
			$this->hash_iv
		);

		if ( false === $decrypted || '' === $decrypted ) {
			return null;
		}

		$decrypted = $this->strip_padding( $decrypted );
		if ( false === $decrypted || '' === $decrypted ) {
			return null;
		}

		$json = json_decode( $decrypted, true );
		if ( is_array( $json ) ) {
			return self::with_ret_id( $json );
		}

		$query = [];
		parse_str( $decrypted, $query );

		return ! empty( $query ) ? self::with_ret_id( $query ) : null;
	}

	/**
	 * 貨態代碼的欄位，手冊的欄位表印成 Retld（第四個字母是小寫的 L），附錄標題是 RetId；統一成 RetId，貨態歷程的每一筆也是。
	 *
	 * @param array<mixed> $data
	 * @return array<mixed>
	 */
	private static function with_ret_id( array $data ): array {
		foreach ( $data as $name => $value ) {
			if ( is_array( $value ) ) {
				$data[ $name ] = self::with_ret_id( $value );
			}
		}
		if ( isset( $data['Retld'] ) && ! isset( $data['RetId'] ) ) {
			$data['RetId'] = $data['Retld'];
			unset( $data['Retld'] );
		}

		return $data;
	}

	/**
	 * @return string|false
	 */
	private function strip_padding( string $value ) {
		$last = ord( substr( $value, -1 ) );
		if ( $last < 1 || $last > 32 ) {
			return false;
		}

		if ( substr( $value, -1 * $last ) !== str_repeat( chr( $last ), $last ) ) {
			return false;
		}

		return substr( $value, 0, strlen( $value ) - $last );
	}

	public function generate_hash_data( string $encrypt_data ): string {
		return strtoupper( hash( 'sha256', 'HashKey=' . $this->hash_key . '&' . $encrypt_data . '&HashIV=' . $this->hash_iv ) );
	}

	public function verify_hash_data( string $encrypt_data, string $hash_data ): bool {
		if ( '' === $encrypt_data || '' === $hash_data || '' === $this->hash_key || '' === $this->hash_iv ) {
			return false;
		}

		return hash_equals( $this->generate_hash_data( $encrypt_data ), strtoupper( trim( $hash_data ) ) );
	}

	/**
	 * @param array<string,mixed> $params
	 * @param bool|null           $signature_verified 回填外層 HashData 的驗章結果（true＝簽章正確，之後解密失敗也算已驗章）。
	 * @param bool|null           $verification_valid 給新入站契約的三態結果，null 表示未能驗章。
	 * @return array<string,mixed>|null
	 */
	public function verify_and_decode_callback( array $params, ?bool &$signature_verified = null, ?bool &$verification_valid = null ): ?array {
		$encrypt_data = $params['EncryptData_'] ?? $params['EncryptData'] ?? '';
		$hash_data    = $params['HashData_'] ?? $params['HashData'] ?? '';

		// REST 欄位可能是陣列；先拒絕非字串，避免轉型警告越過失驗計次出口。
		$signature_verified = false;
		$verification_valid = false;
		if ( ! is_string( $encrypt_data ) || ! is_string( $hash_data ) || '' === $encrypt_data
			|| 1 !== preg_match( '/\A[0-9a-f]{64}\z/i', trim( $hash_data ) ) ) {
			return null;
		}
		if ( '' === $this->hash_key || '' === $this->hash_iv ) {
			$verification_valid = null;
			return null;
		}

		$signature_verified = $this->verify_hash_data( $encrypt_data, $hash_data );
		$verification_valid = $signature_verified;
		if ( ! $signature_verified ) {
			return null;
		}

		$decoded = $this->decrypt_payload( $encrypt_data );
		if ( null === $decoded ) {
			return null;
		}

		if ( $this->debug_enabled ) {
			$decoded['_hash_data'] = $hash_data;
		}

		return $decoded;
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array{success:bool,data:array<string,mixed>|null,message:string,status:string,raw:array<string,mixed>|null}
	 */
	public function store_map( array $payload ): array {
		return $this->post_logistics( 'storeMap', $payload );
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array{success:bool,data:array<string,mixed>|null,message:string,status:string,raw:array<string,mixed>|null}
	 */
	public function create_shipment( array $payload ): array {
		return $this->post_logistics( 'createShipment', $payload );
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array{success:bool,data:array<string,mixed>|null,message:string,status:string,raw:array<string,mixed>|null}
	 */
	public function get_shipment_no( array $payload ): array {
		return $this->post_logistics( 'getShipmentNo', $payload );
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array{success:bool,data:array<string,mixed>|null,message:string,status:string,raw:array<string,mixed>|null}
	 */
	public function print_label( array $payload ): array {
		return $this->post_logistics( 'printLabel', $payload );
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array{success:bool,data:array<string,mixed>|null,message:string,status:string,raw:array<string,mixed>|null}
	 */
	public function query_shipment( array $payload ): array {
		return $this->post_logistics( 'queryShipment', $payload );
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array{success:bool,data:array<string,mixed>|null,message:string,status:string,raw:array<string,mixed>|null}
	 */
	public function modify_shipment( array $payload ): array {
		return $this->post_logistics( 'modifyShipment', $payload );
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array{success:bool,data:array<string,mixed>|null,message:string,status:string,raw:array<string,mixed>|null}
	 */
	public function trace( array $payload ): array {
		return $this->post_logistics( 'trace', $payload );
	}

	/**
	 * 由伺服器先向藍新開一次門市地圖，看藍新收不收這家商店的資料。
	 *
	 * 藍新拒絕時回的是錯誤代碼（顧客的瀏覽器會直接看到那段原始資料）；正常時是地圖網頁或轉址。
	 *   open     藍新沒有拒絕
	 *   refused  藍新回了錯誤代碼，或 HTTP 5xx
	 *   unknown  這台主機問不到（連不上、被擋下）；不代表顧客的瀏覽器開不了
	 *
	 * @param array<string,mixed> $payload
	 * @return array{state:string,code:string,message:string,http_status:int,raw_head:string}
	 */
	public function probe_store_map( array $payload, int $timeout = 10 ): array {
		$response = $this->send( 'storeMap', $payload, $timeout );
		if ( is_wp_error( $response ) ) {
			return [ 'state' => 'unknown', 'code' => '', 'message' => $response->get_error_message(), 'http_status' => 0, 'raw_head' => '' ];
		}

		$body = (string) wp_remote_retrieve_body( $response );
		$raw  = json_decode( $body, true );
		if ( ! is_array( $raw ) && str_starts_with( $body, 'Status=' ) ) {
			parse_str( $body, $raw );
		}
		$http = $this->last_http_status;
		$code = is_array( $raw ) ? self::text( $raw['Status'] ?? '' ) : '';
		if ( is_array( $raw ) && 'SUCCESS' !== strtoupper( $code ) ) {
			$state = 'refused';
		} elseif ( $http >= 500 ) {
			$state = 'refused';
		} else {
			$state = $http >= 200 && $http < 400 ? 'open' : 'unknown';
		}

		return [
			'state'       => $state,
			'code'        => $code,
			'message'     => is_array( $raw ) ? YSNewebpayHttp::redact( self::text( $raw['Message'] ?? '' ), [ $this->hash_key, $this->hash_iv ] ) : '',
			'http_status' => $http,
			'raw_head'    => YSNewebpayHttp::log_head( $body, [ $this->hash_key, $this->hash_iv ] ),
		];
	}

	/** 回應裡該是文字的欄位；不是單一值（例如陣列）時當作沒有。 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>|\WP_Error
	 */
	private function send( string $api, array $payload, int $timeout ) {
		$response = wp_remote_post(
			$this->get_endpoint_url( $api ),
			[
				'timeout'     => $timeout,
				'redirection' => 0,
				'user-agent'  => YSNewebpayHttp::user_agent(),
				'sslverify'   => true,
				'headers'     => [ 'Content-Type' => 'application/x-www-form-urlencoded' ],
				'body'        => http_build_query( $this->build_envelope( $api, $payload ) ),
			]
		);
		$this->last_http_status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

		return $response;
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array{success:bool,data:array<string,mixed>|null,message:string,status:string,http_status:int,raw:array<string,mixed>|null} http_status 是 0 代表沒有送出或沒有收到回應。
	 */
	private function post_logistics( string $api, array $payload ): array {
		if ( ! $this->is_configured() ) {
			return [
				'success'     => false,
				'data'        => null,
				'message'     => YSNewebpayHttp::NOT_CONFIGURED,
				'status'      => 'CONFIG_ERROR',
				'http_status' => 0,
				'raw'         => null,
			];
		}

		$response = $this->send( $api, $payload, 30 );
		if ( is_wp_error( $response ) ) {
			YSLogger::error( 'newebpay_logistics', $api . ' HTTP error', [ 'message' => $response->get_error_message() ] );

			return [
				'success'     => false,
				'data'        => null,
				'message'     => YSNewebpayHttp::connection_error( $response->get_error_message() ),
				'status'      => 'HTTP_ERROR',
				'http_status' => 0,
				'raw'         => null,
			];
		}

		$raw_body = (string) wp_remote_retrieve_body( $response );
		$raw      = json_decode( $raw_body, true );
		if ( $this->last_http_status < 200 || $this->last_http_status >= 300 ) {
			YSLogger::error( 'newebpay_logistics', $api . ' 沒有得到藍新的正常回應（HTTP ' . $this->last_http_status . '）', [
				'merchant_order_no' => is_scalar( $payload['MerchantOrderNo'] ?? null ) ? (string) $payload['MerchantOrderNo'] : '',
				'http_status'       => $this->last_http_status,
				'error_code'        => is_array( $raw ) && is_scalar( $raw['Status'] ?? null ) ? (string) $raw['Status'] : '',
				'raw_head'          => YSNewebpayHttp::log_head( $raw_body, [ $this->hash_key, $this->hash_iv ] ),
			] );
		}

		if ( ! is_array( $raw ) ) {
			parse_str( $raw_body, $parsed );
			$raw = is_array( $parsed ) ? $parsed : [];
		}

		$status  = strtoupper( self::text( $raw['Status'] ?? '' ) );
		$message = self::text( $raw['Message'] ?? '' );
		$data    = null;

		$encrypt_data = self::text( $raw['EncryptData_'] ?? $raw['EncryptData'] ?? '' );
		$hash_data    = self::text( $raw['HashData_'] ?? $raw['HashData'] ?? '' );
		if ( '' !== $encrypt_data && '' !== $hash_data ) {
			$data = $this->verify_and_decode_callback(
				[
					'EncryptData_' => $encrypt_data,
					'HashData_'    => $hash_data,
				]
			);
		}

		if ( null === $data && isset( $raw['Result'] ) && is_array( $raw['Result'] ) ) {
			$data = $raw['Result'];
		}

		$success = $this->last_http_status >= 200
			&& $this->last_http_status < 300
			&& in_array( $status, [ 'SUCCESS', 'OK' ], true );

		return [
			'success'     => $success,
			'data'        => $data,
			'message'     => $success ? '' : ( '' !== $message ? $message : YSNewebpayHttp::unexplained( $this->last_http_status, $status ) ),
			'status'      => '' !== $status ? $status : ( $success ? 'SUCCESS' : 'FAILED' ),
			'http_status' => $this->last_http_status,
			'raw'         => $raw,
		];
	}
}
