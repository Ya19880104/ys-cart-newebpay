<?php

namespace YangSheep\YSCartNewebpay\Api\Admin;

use YangSheep\Ecommerce\Api\Storefront\YSRouteRegistrar as StorefrontRouteRegistrar;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayClient;

defined( 'ABSPATH' ) || exit;

final class YSNewebpayTestConnectionController {
	private const FIELDS = [ 'merchant_id' => '商店代號', 'hash_key' => 'HashKey', 'hash_iv' => 'HashIV' ];

	public static function register_routes(): void {
		register_rest_route(
			// PHP 8.6 棄用名為 namespace 的類別常數，YS CART 新版改叫 REST_NAMESPACE；較舊的版本只有原本的名稱。
			defined( StorefrontRouteRegistrar::class . '::REST_NAMESPACE' )
				? StorefrontRouteRegistrar::REST_NAMESPACE
				: StorefrontRouteRegistrar::NAMESPACE,
			'/admin/newebpay/test-connection',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'test_connection' ],
				'permission_callback' => [ __CLASS__, 'permission_admin' ],
			]
		);
	}

	public static function permission_admin( \WP_REST_Request $request ) {
		if ( class_exists( \YangSheep\Ecommerce\Api\Admin\YSAdminRestAuth::class ) ) {
			return \YangSheep\Ecommerce\Api\Admin\YSAdminRestAuth::permission_admin( $request );
		}

		return current_user_can( 'manage_options' );
	}

	public static function test_connection( \WP_REST_Request $request ): \WP_REST_Response {
		unset( $request );

		$client = new YSNewebpayClient();
		if ( ! $client->is_configured() ) {
			$missing = $client->get_missing_settings();
			return new \WP_REST_Response(
				[
					'ok'      => false,
					'success' => false,
					'error'   => 'incomplete_config',
					'missing' => $missing,
					'message' => sprintf( '還沒有填：%s。填好、儲存之後再測試一次。', implode( '、', array_intersect_key( self::FIELDS, array_flip( $missing ) ) ) ),
				],
				400
			);
		}

		return new \WP_REST_Response(
			[
				'ok'          => true,
				'success'     => true,
				'test_mode'   => $client->is_test_mode(),
				'mpg_url'     => $client->get_mpg_url(),
				'query_url'   => $client->get_query_url(),
				'message'     => sprintf( '商店代號、HashKey、HashIV 都填了（%s）。這裡只看有沒有填；內容對不對，請用一筆測試訂單確認。', $client->is_test_mode() ? '測試環境' : '正式環境' ),
			],
			200
		);
	}
}
