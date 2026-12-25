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
	 * @param string $context  'admin'＝在後台訂單頁更換門市；結帳頁是空字串
	 * @param int    $order_id 後台更換門市的那一張訂單；不知道時是 0
	 * @return array{action_url:string,fields:array<string,string>,temp_id:string}|false
	 */
	public static function build_map_form_data( string $shipping_id, string $cart_scope = 'default', string $return_url = '', string $context = '', int $order_id = 0 ) {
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
				'context'           => $context,
				'order_id'          => $order_id,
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
			wp_die( '沒有讀到選擇的門市，請回到結帳頁重新選擇。', '選擇取貨門市', [ 'response' => 400 ] );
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
			wp_die( '選擇門市的時間過了，請回到結帳頁重新選擇。', '選擇取貨門市', [ 'response' => 400 ] );
		}

		$shipping_id = sanitize_key( (string) ( $map_data['shipping_id'] ?? '' ) );
		if ( '' === $shipping_id || ! YSNewebpaySettings::is_logistics_method_enabled( $shipping_id ) ) {
			YSLogger::warning( 'newebpay_store', 'Store callback rejected because shipping method is disabled.', [ 'shipping_id' => $shipping_id ] );
			wp_die( '這個取貨方式目前沒有開放，請回到結帳頁改選其他物流方式。', '選擇取貨門市', [ 'response' => 403 ] );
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

		if ( 'admin' === ( $map_data['context'] ?? '' ) ) {
			self::render_order_page( $store_info, (int) ( $map_data['order_id'] ?? 0 ) );
		}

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
	 * 後台訂單頁更換門市，選完回來的那一頁：把門市和訂單編號交給原本的訂單頁。
	 *
	 * 同一個分頁這時可能已經換成別張訂單，那一張不可以收下。YS CART 3.0.7 起訂單頁會核對訂單編號、收下之後回覆，
	 * 這裡等到回覆才說完成。之前的版本不核對也不回覆，所以先看那一頁現在是不是同一張訂單，不是就不送。
	 *
	 * @param array<string,string> $store_info
	 */
	private static function render_order_page( array $store_info, int $order_id ): void {
		$has_store = '' !== $store_info['store_id'];
		$replies   = defined( 'YS_ECOMMERCE_VERSION' ) && version_compare( (string) YS_ECOMMERCE_VERSION, '3.0.7', '>=' );
		$json_data = wp_json_encode( ( $order_id > 0 ? [ 'order_id' => $order_id ] : [] ) + $store_info, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );

		$done        = __( '門市選擇完成，正在關閉視窗...', 'ys-cart-newebpay' );
		$not_changed = __( '門市沒有改成功，請回訂單頁再選一次。', 'ys-cart-newebpay' );
		$no_reply    = __( '沒有收到訂單頁的回覆。請回訂單頁看目前的取貨門市；還沒有換的話，請再選一次。', 'ys-cart-newebpay' );
		// WordPress 的 REST 回應已先送 application/json 與 nosniff；不改成 text/html，瀏覽器會把這一頁當文字顯示，不執行 script。
		header( 'Content-Type: text/html; charset=UTF-8' );
		?>
		<!doctype html>
		<html>
		<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?php echo esc_html__( '更換取貨門市', 'ys-cart-newebpay' ); ?></title></head>
		<body>
		<p id="ys-ec-store-result" role="status"><?php echo esc_html__( '處理中…', 'ys-cart-newebpay' ); ?></p>
		<script>
		(function() {
			var store = <?php echo $json_data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>;
			var orderId = <?php echo (int) $order_id; ?>;
			var hasStore = <?php echo $has_store ? 'true' : 'false'; ?>;
			var replies = <?php echo $replies ? 'true' : 'false'; ?>;
			var site = <?php echo wp_json_encode( home_url() ); ?>;
			var line = document.getElementById('ys-ec-store-result');
			var orderPage = window.opener;

			function say(text) { line.textContent = text; }
			function sameOrder() {
				try {
					return orderId === 0 || Number(new URLSearchParams(orderPage.location.search).get('id')) === orderId;
				} catch (e) {
					return false; // 那一頁已經換到別的網站，讀不到網址。
				}
			}

			if (!hasStore || !orderPage || orderPage.closed || (!replies && !sameOrder())) {
				say(<?php echo wp_json_encode( $not_changed ); ?>);
				return;
			}

			if (replies) {
				var waiting = setTimeout(function() { say(<?php echo wp_json_encode( $no_reply ); ?>); }, 3000);
				window.addEventListener('message', function(e) {
					if (e.source !== orderPage || e.origin !== window.location.origin || !e.data || e.data.action !== 'ys_ec_store_received') { return; }
					clearTimeout(waiting);
					say(<?php echo wp_json_encode( $done ); ?>);
					setTimeout(function() { window.close(); }, 1500);
				});
			}
			orderPage.postMessage({ type: 'ys_ec_store_selected', action: 'ys_ec_store_selected', provider: 'newebpay', data: store }, site);
			if (!replies) { window.close(); }
		})();
		</script>
		</body>
		</html>
		<?php
		exit;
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
		<head><meta charset="UTF-8"><title>已選擇門市</title></head>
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
