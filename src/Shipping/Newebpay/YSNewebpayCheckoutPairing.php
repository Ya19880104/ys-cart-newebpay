<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

use YangSheep\Ecommerce\Gateways\YSGatewayRegistry;
use YangSheep\Ecommerce\Services\Checkout\YSCheckoutAvailabilityService;
use YangSheep\Ecommerce\Services\Subscription\YSSubscriptionRenewalPaymentMode;

defined( 'ABSPATH' ) || exit;

/**
 * 結帳頁：藍新超商取貨配得上的付款方式。
 *
 * 取貨不付款的物流單要對得到同一個編號的藍新付款；不是用藍新付款、或應付 0 元的訂單，藍新回 1107「查無金流訂單資料」，建不起來。
 * 貨到付款是另一種物流單（取貨付款），不用先付款。所以選了藍新超商取貨，只留藍新的付款方式和貨到付款。
 *
 * 需要 YS CART 3.0.6：之前的版本不告訴外掛顧客選了哪一種運送方式，清單照舊，建立物流單時才由藍新回原因。
 */
final class YSNewebpayCheckoutPairing {
	private const SHIPPING_PREFIX = 'ys_ec_newebpay_ship_';
	private const PAYMENT_PREFIX  = 'ys_ec_newebpay_';
	private const COD             = 'ys_ec_cod';

	/** 正在判斷有沒有可用的付款方式。YS CART 列付款方式時會再列一次運送方式，不擋會一直繞。 */
	private static bool $asking = false;

	/** filter `ys_ec_available_payment_gateways`：只移除，不加回。 @return mixed */
	public static function payments( $cards, $shipping_method = '' ) {
		if ( ! is_array( $cards ) || ! self::is_ours( $shipping_method ) ) {
			return $cards;
		}
		$cod = isset( $cards[ self::COD ] ) && YSCheckoutAvailabilityService::is_cod_allowed_for_shipping_method( $shipping_method );

		return array_filter( $cards, static fn ( $id ): bool => str_starts_with( (string) $id, self::PAYMENT_PREFIX ) || ( $cod && self::COD === $id ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * filter `ys_ec_available_shipping_methods`：篩完一個付款方式都不剩的藍新超商取貨不列；商品和運費都是 0 元的也不列。
	 * 優惠券、購物金折抵成 0 元的這裡看不到，由 zero_payment() 在送出時擋。
	 *
	 * @param mixed $cart_items  3.0.6 起；沒有時原樣回傳。
	 * @param mixed $order_total 商品小計（折扣前、不含運費）。
	 * @return mixed
	 */
	public static function shippings( $methods, $cart_items = null, $order_total = null ) {
		if ( self::$asking || ! is_array( $methods ) || ! is_array( $cart_items ) || [] === array_filter( array_keys( $methods ), self::is_ours( ... ) ) ) {
			return $methods;
		}
		[ $prepaid, $cod ] = self::open_payments( $cart_items );
		// YS CART 只是問運費時會給空的品項與小計 0，那不是 0 元的訂單。
		$free = [] !== $cart_items && is_numeric( $order_total ) && (float) $order_total <= 0;
		foreach ( $methods as $id => $method ) {
			if ( self::is_ours( $id ) && ( ( ! $prepaid && ! ( $cod && ! empty( $method['supports_cod'] ) ) ) || ( $free && (float) ( $method['cost'] ?? 0 ) <= 0 ) ) ) {
				unset( $methods[ $id ] );
			}
		}

		return $methods;
	}

	/** filter `ys_ec_validate_store_selection`：$is_zero_payment 是 YS CART 算好的應付總額（含運費、優惠券、購物金）為 0 元。 @return mixed */
	public static function zero_payment( $errors, $data = [], $shipping_method = '', $payment_method = '', $is_zero_payment = false ) {
		unset( $data, $payment_method );
		if ( is_array( $errors ) && true === $is_zero_payment && self::is_ours( $shipping_method ) ) {
			$errors[] = __( '這張訂單不用付款，請改選其他運送方式。', 'ys-cart-newebpay' );
		}

		return $errors;
	}

	/** filter `ys_ec_shipping_method_setup_note`：物流設置那一列說明為什麼現在不會出現在結帳頁。 @return mixed */
	public static function setup_note( $note, $shipping_method = '' ) {
		if ( ! self::is_ours( $shipping_method ) ) {
			return $note;
		}
		[ $prepaid, $cod ] = self::open_payments( [] );
		if ( $prepaid || ( $cod && YSCheckoutAvailabilityService::is_cod_allowed_for_shipping_method( $shipping_method ) ) ) {
			return $note;
		}

		return [
			'text'      => __( '要開啟藍新付款，或在貨到付款勾選這一種，結帳頁才會出現。', 'ys-cart-newebpay' ),
			'link_text' => __( '前往金流設置', 'ys-cart-newebpay' ),
			'href'      => admin_url( 'admin.php?page=ys-ec-payment-setup' ),
		];
	}

	/**
	 * 現在結帳選得到的：[ 有藍新的付款方式, 有貨到付款 ]。訂閱商品不能貨到付款；藍新不自動續扣，要店家開放人工續約才選得到。
	 *
	 * @param array<int|string,mixed> $cart_items
	 * @return array{0:bool,1:bool}
	 */
	private static function open_payments( array $cart_items ): array {
		self::$asking = true;
		try {
			$ids = array_map( 'strval', array_keys( YSGatewayRegistry::get_available( [ 'cart_items' => $cart_items ] ) ) );
		} finally {
			self::$asking = false;
		}
		$prepaid = [] !== array_filter( $ids, static fn ( string $id ): bool => str_starts_with( $id, self::PAYMENT_PREFIX ) );
		foreach ( $cart_items as $item ) {
			if ( is_array( $item ) && ! empty( $item['is_subscription'] ) ) {
				return [ $prepaid && YSSubscriptionRenewalPaymentMode::manual_renewal_available(), false ];
			}
		}

		return [ $prepaid, in_array( self::COD, $ids, true ) ];
	}

	private static function is_ours( $shipping_method ): bool {
		return is_string( $shipping_method ) && str_starts_with( $shipping_method, self::SHIPPING_PREFIX );
	}
}
