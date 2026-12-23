<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\Services\Setup\YSPageResolver;
use YangSheep\YSCartNewebpay\Api\YSNewebpayInboundPolicy;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings;
use YangSheep\YSCartNewebpay\Logistics\Newebpay\YSNewebpayLogisticsClient;

defined( 'ABSPATH' ) || exit;

final class YSNewebpayStoreSelector {
	/** 選店回呼的入站額度（Plugin::store_callback_permission() 與驗章失敗計數共用）。 */
	public const INBOUND_RATE = [ 300, 60 ];
	private const METHOD_MAP = [
		'ys_ec_newebpay_ship_711_c2c'    => [ 'C2C', '1' ],
		'ys_ec_newebpay_ship_family_c2c' => [ 'C2C', '2' ],
		'ys_ec_newebpay_ship_hilife_c2c' => [ 'C2C', '3' ],
		'ys_ec_newebpay_ship_ok_c2c'     => [ 'C2C', '4' ],
		'ys_ec_newebpay_ship_711_b2c'    => [ 'B2C', '1' ],
	];
	/** 門市地圖的商店訂單編號＝這個前綴加上識別碼，回來時沒有額外資料也找得回是哪一次選門市。 */
	private const ORDER_NO_PREFIX = 'YSMAP';

	/** 每次選門市的識別碼：20 個英數字，隨機、不重複。藍新的額外資料欄（ExtraData）上限就是 20 字。 */
	public static function new_map_id(): string {
		return bin2hex( random_bytes( 10 ) );
	}

	/**
	 * 門市地圖的內層欄位。
	 *
	 * @return array<string,string>
	 */
	public static function map_request( string $shipping_id, string $map_id ): array {
		[ $lgs_type, $ship_type ] = self::METHOD_MAP[ $shipping_id ] ?? [ '', '' ];

		return [
			'LgsType'         => $lgs_type,
			'ShipType'        => $ship_type,
			'MerchantOrderNo' => self::ORDER_NO_PREFIX . $map_id,
			'TimeStamp'       => (string) time(),
			'ReturnURL'       => rest_url( 'ys-ecommerce/v1/newebpay/store-callback' ),
			'ExtraData'       => $map_id,
		];
	}

	/**
	 * @return array{action_url:string,fields:array<string,string>,temp_id:string}|false
	 */
	public static function build_map_form_data( string $shipping_id, string $cart_scope = 'default', string $return_url = '' ) {
		$shipping_id = sanitize_key( $shipping_id );
		if ( '' === $shipping_id || ! isset( self::METHOD_MAP[ $shipping_id ] ) ) {
			return false;
		}

		if ( ! YSNewebpaySettings::is_logistics_method_enabled( $shipping_id ) ) {
			return false;
		}

		$cart_scope = self::sanitize_cart_scope( $cart_scope );
		$return_url = self::sanitize_return_url( $return_url, $cart_scope );
		$temp_id    = self::new_map_id();
		$map        = self::map_request( $shipping_id, $temp_id );

		set_transient(
			'ys_ec_newebpay_map_' . $temp_id,
			[
				'shipping_id'       => $shipping_id,
				'merchant_order_no' => $map['MerchantOrderNo'],
				'lgs_type'          => $map['LgsType'],
				'ship_type'         => $map['ShipType'],
				'user_id'           => get_current_user_id(),
				'cart_scope'        => $cart_scope,
				'return_url'         => $return_url,
				'created_at'        => current_time( 'timestamp' ),
			],
			30 * MINUTE_IN_SECONDS
		);

		$client = new YSNewebpayLogisticsClient();
		if ( ! $client->is_configured() ) {
			return false;
		}

		$form            = $client->build_store_map_form( $map );
		$form['temp_id'] = $temp_id;

		return $form;
	}

	public static function handle_store_callback( \WP_REST_Request $request ): \WP_Error {
		$params             = $request->get_params();
		$client             = new YSNewebpayLogisticsClient();
		$signature_verified = false;
		$verification_valid = false;
		$data = $client->verify_and_decode_callback( $params, $signature_verified, $verification_valid );
		$rate_error = YSNewebpayInboundPolicy::report(
			$request, 'newebpay_store_callback', self::INBOUND_RATE, $signature_verified ? true : $verification_valid
		);
		if ( null !== $rate_error ) {
			return $rate_error;
		}
		if ( null === $data ) {
			YSLogger::error( 'newebpay_store', 'Store callback verification failed.' );
			wp_die( 'Invalid store callback.', 'NewebPay Store Callback', [ 'response' => 400 ] );
		}

		$temp_id           = sanitize_text_field( (string) ( $data['ExtraData'] ?? '' ) );
		$merchant_order_no = sanitize_text_field( (string) ( $data['MerchantOrderNo'] ?? '' ) );

		$map_data = '' !== $temp_id ? get_transient( 'ys_ec_newebpay_map_' . $temp_id ) : false;
		if ( ! is_array( $map_data ) && str_starts_with( $merchant_order_no, self::ORDER_NO_PREFIX ) ) {
			// 回來的資料沒有額外資料時，商店訂單編號裡也有同一個識別碼。
			$temp_id  = substr( $merchant_order_no, strlen( self::ORDER_NO_PREFIX ) );
			$map_data = get_transient( 'ys_ec_newebpay_map_' . $temp_id );
		}

		if ( ! is_array( $map_data ) ) {
			YSLogger::error( 'newebpay_store', 'Store callback transient not found.', [ 'temp_id' => $temp_id ] );
			wp_die( 'Store selection expired.', 'NewebPay Store Callback', [ 'response' => 400 ] );
		}

		$shipping_id = sanitize_key( (string) ( $map_data['shipping_id'] ?? '' ) );
		if ( '' === $shipping_id || ! YSNewebpaySettings::is_logistics_method_enabled( $shipping_id ) ) {
			YSLogger::warning( 'newebpay_store', 'Store callback rejected because shipping method is disabled.', [ 'shipping_id' => $shipping_id ] );
			wp_die( 'Shipping method disabled.', 'NewebPay Store Callback', [ 'response' => 403 ] );
		}

		$store_info = [
			'provider' => 'newebpay',
			'store_id'      => sanitize_text_field( (string) ( $data['StoreID'] ?? '' ) ),
			'store_name'    => sanitize_text_field( (string) ( $data['StoreName'] ?? '' ) ),
			'store_address' => sanitize_text_field( (string) ( $data['StoreAddr'] ?? '' ) ),
			'store_phone'   => sanitize_text_field( (string) ( $data['StoreTel'] ?? '' ) ),
			'lgs_type'      => sanitize_text_field( (string) ( $data['LgsType'] ?? $map_data['lgs_type'] ?? '' ) ),
			'ship_type'     => sanitize_text_field( (string) ( $data['ShipType'] ?? $map_data['ship_type'] ?? '' ) ),
			'shipping_id'   => $shipping_id,
			'cart_scope'    => self::sanitize_cart_scope( (string) ( $map_data['cart_scope'] ?? 'default' ) ),
			'return_url'    => self::sanitize_return_url(
				(string) ( $map_data['return_url'] ?? '' ),
				(string) ( $map_data['cart_scope'] ?? 'default' )
			),
			'selected_at'   => current_time( 'mysql' ),
		];

		set_transient( 'ys_ec_newebpay_store_' . $temp_id, $store_info, 30 * MINUTE_IN_SECONDS );
		delete_transient( 'ys_ec_newebpay_map_' . $temp_id );

		self::render_callback_page( $store_info );
	}

	private static function sanitize_cart_scope( string $scope ): string {
		$scope = sanitize_key( $scope );
		if ( '' === $scope || ! preg_match( '/^[a-z0-9_]{1,32}$/', $scope ) ) {
			return 'default';
		}

		return $scope;
	}

	private static function sanitize_return_url( string $return_url, string $cart_scope = 'default' ): string {
		$fallback = self::checkout_url();
		if ( 'default' !== $cart_scope ) {
			$fallback = add_query_arg( [ 'cart_scope' => $cart_scope ], $fallback );
		}

		$return_url = trim( $return_url );
		if ( '' === $return_url ) {
			return $fallback;
		}

		$return_url = wp_validate_redirect( esc_url_raw( $return_url ), $fallback );
		if ( 'default' !== $cart_scope ) {
			$return_url = add_query_arg( [ 'cart_scope' => $cart_scope ], $return_url );
		}

		return $return_url ?: $fallback;
	}

	private static function checkout_url(): string {
		if ( class_exists( YSPageResolver::class ) ) {
			return YSPageResolver::checkout_url();
		}

		return home_url( '/checkout/' );
	}

	/**
	 * @param array<string,string> $store_info
	 */
	private static function render_callback_page( array $store_info ): void {
		$json_data = wp_json_encode( $store_info, JSON_UNESCAPED_UNICODE );
		// 這個網址放進 script，不是 HTML 屬性：用 esc_url() 會把 & 變成 &#038;，第二個以後的參數就掉了。
		$checkout_url = esc_url_raw( $store_info['return_url'] ?? self::checkout_url() );
		// WordPress 的 REST 回應已先送 application/json 與 nosniff；不改成 text/html，瀏覽器會把這一頁當文字顯示，不執行 script。
		header( 'Content-Type: text/html; charset=UTF-8' );
		?>
		<!doctype html>
		<html>
		<head><meta charset="UTF-8"><title>NewebPay store selected</title></head>
		<body>
		<script>
		(function() {
			var storeData = <?php echo $json_data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>;
			storeData._timestamp = Date.now();
			var serialized = JSON.stringify(storeData);
			try {
				localStorage.setItem('ys_ec_selected_store', serialized);
			} catch (e) {
				try { sessionStorage.setItem('ys_ec_selected_store', serialized); } catch (e2) {}
			}
			if (window.opener) {
				window.opener.postMessage({
					type: 'ys_ec_store_selected',
					action: 'ys_ec_store_selected',
					provider: 'newebpay',
					data: storeData,
					store_id: storeData.store_id,
					store_name: storeData.store_name,
					store_address: storeData.store_address
				}, '<?php echo esc_url( home_url() ); ?>');
				window.close();
				return;
			}
			window.location.replace(<?php echo wp_json_encode( $checkout_url ); ?>);
		})();
		</script>
		</body>
		</html>
		<?php
		exit;
	}
}
