<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

use YangSheep\Ecommerce\Models\YSOrder;

defined( 'ABSPATH' ) || exit;

/**
 * 顧客從藍新回到本站的網址。
 *
 * 認得藍新送來的內容時，導去內容指明的那張訂單。認不出內容（解不開、少欄位）時，用網址上的訂單編號與訂單 key 把顧客帶回
 * 自己的訂單，不會落到空的購物車。這一組只用來導頁：不入帳、不改狀態、不發看訂單用的憑證；訂單編號要配對得上 key 才算數。
 */
final class YSNewebpayReturnLink {
	/** 手冊 NDNF-1.1.9 p.30：ReturnURL、CustomerURL 最長 200 字。 */
	private const URL_MAX_LENGTH = 200;

	/** 感謝頁網址，帶訂單編號與訂單 key。 */
	public static function thankyou_url( object $order ): string {
		return add_query_arg( self::pair( $order ), home_url( '/thankyou/' ) );
	}

	/**
	 * 送給藍新的 ReturnURL、CustomerURL：回傳入口加上這張單的訂單編號與訂單 key（和感謝頁同一組）。
	 * 產不出 key，或加上之後超過長度時，用不帶參數的入口。
	 */
	public static function return_url( object $order ): string {
		$entry = rest_url( 'ys-ecommerce/v1/newebpay/return' );
		$pair  = self::pair( $order );
		if ( '' === $pair['key'] ) {
			return $entry;
		}
		$url = add_query_arg( $pair, $entry );

		return strlen( $url ) <= self::URL_MAX_LENGTH ? $url : $entry;
	}

	/**
	 * 網址上的訂單編號與 key 指的那張訂單；沒有帶、格式不對或 key 對不上時回 null。
	 *
	 * @param array<string,mixed> $params
	 */
	public static function order_from( array $params ): ?object {
		$order_id = $params['order'] ?? null;
		$key      = $params['key'] ?? null;
		if ( ! is_string( $order_id ) || 1 !== preg_match( '/^[1-9][0-9]{0,17}$/D', $order_id )
			|| ! is_string( $key ) || '' === $key || ! is_callable( [ YSOrder::class, 'verify_order_key' ] )
			|| true !== YSOrder::verify_order_key( (int) $order_id, $key ) ) {
			return null;
		}
		$order = YSOrder::find( (int) $order_id );

		return is_object( $order ) ? $order : null;
	}

	/** @return array{order:int,key:string} */
	private static function pair( object $order ): array {
		$order_id = (int) ( $order->id ?? 0 );

		return [
			'order' => $order_id,
			'key'   => method_exists( YSOrder::class, 'generate_order_key' )
				? (string) YSOrder::generate_order_key( $order_id, (string) ( $order->order_number ?? '' ) )
				: '',
		];
	}
}
