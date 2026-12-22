<?php
/**
 * 未配置站的非字串驗章欄位，沿原失驗出口回 400／429 並計次。
 * 真 Client、真 Controller、--core 的真 YSInboundPermission；其餘為記憶體替身。
 * 只驗外層 HashData，非十六進位內容不進 AES；不執行 DB、HTTP 或供應商請求。
 * 用法：php -n -d sys_temp_dir=G:/tmp 本檔 --core=<固定 Core 匯出> [--root=<外掛根>]
 */
declare( strict_types = 1 );

namespace YangSheep\Ecommerce\Security {
	final class YSRateLimiter {
		public static array $calls = [];
		public static int $used = 0;
		public static function check( string $bucket, int $limit, int $window ): bool {
			self::$calls[] = [ $bucket, $limit, $window ];
			if ( self::$used >= $limit ) { return false; }
			++self::$used;
			return true;
		}
	}
	final class YSWebhookGuard {
		public static bool $allow = true;
		public static function verify_ip( string $context ): bool { return self::$allow; }
	}
}
namespace YangSheep\Ecommerce\Utils {
	final class YSCrypto {
		public static function decrypt_from_storage( string $stored ): string { return $stored; }
	}
	final class YSLogger {
		public static function warning( string $channel, string $message, array $context = [] ): void {}
		public static function error( string $channel, string $message, array $context = [] ): void {}
	}
}
namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	final class YSNewebpaySettings {
		public static array $settings = [];
		public static function get( string $key, string $default = '' ): string { return self::$settings[ $key ] ?? $default; }
	}
}
namespace {
	use YangSheep\Ecommerce\Security\YSInboundPermission;
	use YangSheep\Ecommerce\Security\YSRateLimiter;
	use YangSheep\Ecommerce\Security\YSWebhookGuard;
	use YangSheep\YSCartNewebpay\Api\YSNewebpayShippingNotifyController as Controller;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings as Settings;
	use YangSheep\YSCartNewebpay\Logistics\Newebpay\YSNewebpayLogisticsClient as Client;

	$options = getopt( '', [ 'root:', 'core:' ] );
	$root = rtrim( (string) ( $options['root'] ?? dirname( __DIR__, 2 ) ), '/\\' );
	$core = rtrim( (string) ( $options['core'] ?? '' ), '/\\' );
	if ( ! is_file( $core . '/src/Security/YSInboundPermission.php' ) ) {
		fwrite( STDERR, "usage: --core=<固定 Core 匯出> [--root=<外掛根>]\n" ); exit( 2 );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	require $core . '/src/Security/YSInboundPermission.php';
	require $root . '/src/Logistics/Newebpay/YSNewebpayLogisticsClient.php';
	if ( is_file( $root . '/src/Api/YSNewebpayInboundPolicy.php' ) ) {
		require $root . '/src/Api/YSNewebpayInboundPolicy.php';
	}
	require $root . '/src/Api/YSNewebpayShippingNotifyController.php';

	final class WP_REST_Request {
		private array $attributes = [];

		public function __construct( private array $params, private string $body = 'fixture', private string $media = 'application/x-www-form-urlencoded' ) {}
		public function get_params(): array { return $this->params; }
		public function get_body(): string { return $this->body; }
		public function get_content_type(): array { return [ 'value' => $this->media ]; }
		public function get_header( string $key ): string { return 'content-type' === $key ? $this->media : ''; }
		public function get_attributes(): array { return $this->attributes; }
		public function set_attributes( array $attributes ): void { $this->attributes = $attributes; }
	}
	final class WP_Error {
		public function __construct( private string $code, private string $message, private array $data ) {}
		public function get_error_data(): array { return $this->data; }
	}
	final class WP_REST_Response {
		public function __construct( private mixed $body, private int $status ) {}
		public function get_status(): int { return $this->status; }
	}
	final class MalformedStringableField {
		public static int $casts = 0;
		public function __toString(): string { ++self::$casts; return 'zz'; }
	}
	final class MalformedNoDatabase {
		public static int $calls = 0;
		public function __call( string $method, array $args ): never { ++self::$calls; throw new LogicException( 'Unexpected business database access.' ); }
	}
	$GLOBALS['wpdb'] = new MalformedNoDatabase();
	$effects = 0;
	function sanitize_key( string $value ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	// YS CART 3.0.6 的入站守衛用 __() 組錯誤訊息。
	function __( string $text, string $domain = 'default' ): string { return $text; }
	function wp_remote_post( mixed ...$args ): never { throw new LogicException( 'HTTP forbidden.' ); }
	function wp_remote_request( mixed ...$args ): never { throw new LogicException( 'HTTP forbidden.' ); }
	function do_action( mixed ...$args ): void { ++$GLOBALS['effects']; }
	function set_transient( mixed ...$args ): never { ++$GLOBALS['effects']; throw new LogicException( 'No replay or time lock is permitted.' ); }

	$pass = 0; $fail = 0;
	$check = static function ( string $cell, bool $ok, array $detail = [] ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $cell . ( $ok ? '' : ' ' . json_encode( $detail ) ) . PHP_EOL;
	};
	// 同時覆蓋記錄 warning，以及把未抑制 warning 轉成例外的現場處理器。
	$guarded = static function ( callable $callback, bool $strict = true ): array {
		$warnings = []; $escaped = null; $result = null;
		set_error_handler( static function ( int $severity, string $message ) use ( &$warnings, $strict ): bool {
			if ( 0 === ( error_reporting() & $severity ) ) { return false; }
			$warnings[] = $message;
			if ( $strict ) { throw new ErrorException( $message, 0, $severity ); }
			return true;
		} );
		try { $result = $callback(); } catch ( Throwable $error ) { $escaped = get_class( $error ); }
		finally { restore_error_handler(); }
		return [ $result, $warnings, $escaped ];
	};
	$dispatch = static function ( array $params, bool $strict = true, string $body = 'fixture', string $media = 'application/x-www-form-urlencoded' ) use ( $guarded ): array {
		return $guarded( static function () use ( $params, $body, $media ): int {
			$request = new WP_REST_Request( $params, $body, $media );
			$permission = Controller::notify_permission( $request );
			$response = true === $permission ? Controller::handle_notify( $request ) : $permission;
			return $response instanceof WP_Error ? (int) $response->get_error_data()['status'] : $response->get_status();
		}, $strict );
	};
	$expected = [ [ 'wh_in_newebpay_shipping_notify', 300, 60 ] ];
	$key = str_repeat( 'K', 32 ); $iv = str_repeat( 'I', 16 );
	$profiles = [
		'missing-both' => [],
		'missing-key' => [ 'hash_iv' => $iv ],
		'missing-iv' => [ 'hash_key' => $key ],
		'configured' => [ 'merchant_id' => 'SYNTHETIC', 'hash_key' => $key, 'hash_iv' => $iv ],
	];
	$resource = fopen( 'php://memory', 'r+' );
	$bad_types = [ 'array' => [ 'fixture' ], 'nested' => [ [ 'fixture' ] ], 'int' => 1, 'float' => 1.5, 'bool' => true, 'object' => new stdClass(), 'stringable' => new MalformedStringableField(), 'resource' => $resource ];
	foreach ( $profiles as $profile => $settings ) {
		Settings::$settings = $settings;
		$client = new Client();
		$valid = [ 'EncryptData_' => 'zz', 'HashData_' => $client->generate_hash_data( 'zz' ) ];
		foreach ( [ 'EncryptData_', 'HashData_', 'EncryptData', 'HashData' ] as $field ) {
			$alias = str_ends_with( $field, '_' ) ? $field : $field . '_';
			foreach ( $bad_types as $type => $value ) {
				$params = $valid;
				if ( ! str_ends_with( $field, '_' ) ) { unset( $params[ $alias ] ); }
				$params[ $field ] = $value;
				// primary 非字串不能悄悄改用合法 alias。
				if ( str_ends_with( $field, '_' ) ) { $params[ substr( $field, 0, -1 ) ] = $valid[ $field ]; }
				$verified = true;
				[ $decoded, $warnings, $escaped ] = $guarded( static function () use ( $client, $params, &$verified ) { return $client->verify_and_decode_callback( $params, $verified ); } );
				$check( 'K01/' . $profile . '/' . $field . '/' . $type, null === $decoded && false === $verified && [] === $warnings && null === $escaped, [ $verified, $warnings, $escaped ] );
				foreach ( [ false, true ] as $strict ) {
					YSRateLimiter::$calls = []; YSRateLimiter::$used = 0;
					[ $status, $warnings, $escaped ] = $dispatch( $params, $strict );
					$check( 'K02/' . $profile . '/' . $field . '/' . $type . ( $strict ? '/strict' : '/record' ), 400 === $status && $expected === YSRateLimiter::$calls && [] === $warnings && null === $escaped, [ $status, YSRateLimiter::$calls, $warnings, $escaped ] );
				}
			}
		}
		foreach ( [ [], [ 'EncryptData_' => '', 'HashData_' => '' ], [ 'EncryptData_' => 'zz', 'HashData_' => 'WRONG' ] ] as $i => $params ) {
			YSRateLimiter::$calls = []; YSRateLimiter::$used = 0;
			[ $status, $warnings, $escaped ] = $dispatch( $params );
			$check( 'K03/' . $profile . '/' . $i, 400 === $status && $expected === YSRateLimiter::$calls && [] === $warnings && null === $escaped );
		}
	}
	$check( 'K04/non-stringable-side-effect', 0 === MalformedStringableField::$casts );
	Settings::$settings = [];
	YSRateLimiter::$calls = []; YSRateLimiter::$used = 300;
	[ $status, $warnings, $escaped ] = $dispatch( [ 'EncryptData_' => 'zz', 'HashData_' => str_repeat( 'A', 64 ) ] );
	$outcome_api = method_exists( YSInboundPermission::class, 'record_verification_outcome' );
	$check( 'K10/well-formed-without-verifier-keeps-versioned-response',
		( $outcome_api ? 400 : 429 ) === $status && ( $outcome_api ? [] : $expected ) === YSRateLimiter::$calls
			&& [] === $warnings && null === $escaped );
	Settings::$settings = $profiles['configured']; $client = new Client();
	$valid = [ 'EncryptData_' => 'zz', 'HashData_' => $client->generate_hash_data( 'zz' ) ];
	foreach ( [
		'primary' => $valid,
		'alias' => [ 'EncryptData' => 'zz', 'HashData' => strtolower( $valid['HashData_'] ) ],
		'null-fallback' => [ 'EncryptData_' => null, 'HashData_' => null, 'EncryptData' => 'zz', 'HashData' => $valid['HashData_'] ],
		'primary-wins' => $valid + [ 'EncryptData' => [], 'HashData' => [] ],
	] as $label => $params ) {
		$verified = false;
		[ $decoded, $warnings, $escaped ] = $guarded( static function () use ( $client, $params, &$verified ) { return $client->verify_and_decode_callback( $params, $verified ); } );
		$check( 'K05/outer-signature/' . $label, null === $decoded && true === $verified && [] === $warnings && null === $escaped );
		YSRateLimiter::$calls = []; YSRateLimiter::$used = 300;
		[ $status, $warnings, $escaped ] = $dispatch( $params );
		$check( 'K06/verified-not-counted/' . $label, 400 === $status && [] === YSRateLimiter::$calls && [] === $warnings && null === $escaped );
	}
	// 第 300 次仍 400，第 301 次依原配額回 429，沒有例外繞過計數。
	Settings::$settings = []; YSRateLimiter::$calls = []; YSRateLimiter::$used = 0;
	$quota_ok = true;
	for ( $i = 1; $i <= 301; ++$i ) {
		[ $status, $warnings, $escaped ] = $dispatch( [ 'EncryptData_' => [], 'HashData_' => 'BAD' ] );
		$quota_ok = $quota_ok && ( $i <= 300 ? 400 : 429 ) === $status && [] === $warnings && null === $escaped;
	}
	$check( 'K07/malformed-budget-300-301', $quota_ok && 301 === count( YSRateLimiter::$calls ) && 300 === YSRateLimiter::$used );
	foreach ( [ [ 415, 'fixture', 'application/json', true ], [ 413, str_repeat( 'x', 65537 ), 'application/x-www-form-urlencoded', true ], [ 403, 'fixture', 'application/x-www-form-urlencoded', false ] ] as [ $want, $body, $media, $allow ] ) {
		YSRateLimiter::$calls = []; YSRateLimiter::$used = 0; YSWebhookGuard::$allow = $allow;
		[ $status, $warnings, $escaped ] = $dispatch( [ 'EncryptData_' => [] ], true, $body, $media );
		$check( 'K08/permission-' . $want, $want === $status && [] === YSRateLimiter::$calls && [] === $warnings && null === $escaped );
	}
	$check( 'K09/no-business-read-write-or-hook', 0 === MalformedNoDatabase::$calls && 0 === $effects );
	fclose( $resource );
	echo 'RESULT ' . $pass . ' passed / ' . $fail . " failed; true Client + Controller + Core permission; AES/DB/HTTP NOT_RUN\n";
	exit( $fail ? 1 : 0 );
}
