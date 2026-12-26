<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

use YangSheep\Ecommerce\YSEcommerce;

defined( 'ABSPATH' ) || exit;

/**
 * 每一種藍新超商取貨的最高金額與最高重量：預設值、能填的範圍、存檔，以及設定頁的欄位。
 *
 * 結帳頁、試算、送出訂單與訂閱每一期扣款前，都由 YS CART 問 YSNewebpayShipping::is_available()，上限只在那裡判斷；
 * 已經成立的訂單重新付款時不會再問。
 *
 * 最高金額照藍新的規定：《線上交易─幕前支付技術串接手冊》NDNF-1.1.9 的 MPG05008「訂單金額需小於 20,000 元」，
 * 《物流服務技術串接手冊》NDNSv1.0.0 的 2103、2104「超過 20000 元」；手冊沒有依超商或 C2C、B2C 分開。
 * 最高重量在藍新的手冊裡沒有規定，預設照外掛原本的數字；最多 100 公斤，免得把公克填成公斤。
 */
final class YSNewebpayShippingLimits {
	/** 最高金額（元），也是沒有設定時的上限。 */
	public const MAX_AMOUNT = 20000;
	/** 最高重量能填到多少（公斤）。 */
	private const MAX_WEIGHT = 100;
	/** 沒有設定時的最高重量（公斤）；沒有列在這裡的是 5 公斤。 */
	private const WEIGHTS = [
		'ys_ec_newebpay_ship_711_c2c' => 10.0,
		'ys_ec_newebpay_ship_711_b2c' => 10.0,
	];

	/** 目前的最高金額；沒有設定、或不是藍新收的金額時照 20,000 元。 */
	public static function amount( mixed $saved ): float {
		return is_numeric( $saved ) && (float) $saved > 0 ? min( (float) $saved, (float) self::MAX_AMOUNT ) : (float) self::MAX_AMOUNT;
	}

	/** 目前的最高重量；0 是不限制，沒有設定、或不是數字時照預設。 */
	public static function weight( string $method_id, mixed $saved ): float {
		return is_numeric( $saved ) && (float) $saved >= 0 ? (float) $saved : ( self::WEIGHTS[ $method_id ] ?? 5.0 );
	}

	/**
	 * 存「物流方式」分頁的上限。和目前的上限一樣就不寫；清空就回到預設；超出範圍的那一格不存、保留原本的值，其他照存。
	 * 欄位沒有送、或不是字串時不動。
	 *
	 * @param list<string> $method_ids
	 * @return list<string> 沒有存的設定鍵
	 */
	public static function save( array $method_ids ): array {
		$errors = [];
		foreach ( self::current( $method_ids ) as $key => [ $method_id, $limit, $current ] ) {
			if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
				continue;
			}
			$value = trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) );
			if ( ! self::accepts( $limit, $value ) ) {
				$errors[] = $key;
				continue;
			}
			$value   = '' === $value ? '' : (string) (float) $value;
			$becomes = 'max_amount' === $limit ? self::amount( $value ) : self::weight( $method_id, $value );
			if ( (string) $becomes !== $current ) {
				YSEcommerce::get_instance()->update_setting( $key, $value );
			}
		}

		return $errors;
	}

	/**
	 * 設定頁每一種運送方式的兩格，新舊兩版樣板共用。
	 *
	 * @param array<string,string> $labels 方式 ID => 名稱
	 * @param list<string>         $errors 上一次存檔沒有存的設定鍵
	 * @return array<string,list<array{name:string,label:string,unit:string,side:string,value:string,aria:string,min:string,max:string,step:string,error:string}>>
	 */
	public static function fields( array $labels, array $errors ): array {
		$fields = [];
		foreach ( self::current( array_keys( $labels ) ) as $key => [ $method_id, $limit, $current ] ) {
			$amount = 'max_amount' === $limit;
			$label  = $amount ? __( '最高金額', 'ys-cart-newebpay' ) : __( '最高重量', 'ys-cart-newebpay' );
			$error  = $amount ? __( '這一格沒有儲存。請填 1 到 20000 的整數。', 'ys-cart-newebpay' ) : __( '這一格沒有儲存。請填 0 到 100 的數字，最多兩位小數。', 'ys-cart-newebpay' );

			$fields[ $method_id ][] = [
				'name'  => $key,
				'label' => $label,
				'unit'  => $amount ? 'NT$' : __( '公斤', 'ys-cart-newebpay' ), // 藍新只收新台幣，不跟商店幣別走。
				'side'  => $amount ? 'prefix' : 'suffix',
				'value' => $current,
				'aria'  => $labels[ $method_id ] . $label,
				'min'   => $amount ? '1' : '0',
				'max'   => (string) ( $amount ? self::MAX_AMOUNT : self::MAX_WEIGHT ),
				'step'  => $amount ? '1' : 'any',
				'error' => in_array( $key, $errors, true ) ? $error : '',
			];
		}

		return $fields;
	}

	/**
	 * @param list<string> $method_ids
	 * @return array<string,array{0:string,1:string,2:string}> 設定鍵 => [ 方式 ID, 哪一種上限, 目前的上限 ]
	 */
	private static function current( array $method_ids ): array {
		$ec  = YSEcommerce::get_instance();
		$out = [];
		foreach ( $method_ids as $method_id ) {
			$amount = 'shipping_' . $method_id . '_max_amount';
			$weight = 'shipping_' . $method_id . '_max_weight';

			$out[ $amount ] = [ $method_id, 'max_amount', (string) self::amount( $ec->get_setting( $amount, '' ) ) ];
			$out[ $weight ] = [ $method_id, 'max_weight', (string) self::weight( $method_id, $ec->get_setting( $weight, '' ) ) ];
		}

		return $out;
	}

	private static function accepts( string $limit, string $value ): bool {
		if ( '' === $value ) {
			return true;
		}
		if ( 'max_amount' === $limit ) {
			return 1 === preg_match( '/^\d{1,5}$/D', $value ) && (int) $value >= 1 && (int) $value <= self::MAX_AMOUNT;
		}

		return 1 === preg_match( '/^\d{1,3}(?:\.\d{1,2})?$/D', $value ) && (float) $value <= self::MAX_WEIGHT;
	}
}
