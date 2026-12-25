<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

defined( 'ABSPATH' ) || exit;

/**
 * 藍新物流收件人電話（UserTel）。
 *
 * 藍新《物流服務技術串接手冊》NDNSv1.0.0 第 16 頁「5.2 建立物流寄貨單」：取件人手機號碼，Varchar(10)，必填。
 * 藍新收的是剛好 10 碼數字；手冊沒有寫要用哪幾碼開頭，所以只看碼數，不看開頭。
 */
final class YSNewebpayRecipientPhone {
	private const LENGTH = 10;

	/** 送給藍新的寫法：只留數字。 */
	public static function clean( string $phone ): string {
		return (string) preg_replace( '/[^0-9]/', '', $phone );
	}

	/** 藍新收得下就回空字串；不是 10 碼時回一句給店家看的話。 */
	public static function refusal( string $phone ): string {
		return self::LENGTH === strlen( self::clean( $phone ) ) ? '' : __( '收件人電話要 10 碼數字，請到訂單上方改收件資料後再建立。', 'ys-cart-newebpay' );
	}
}
