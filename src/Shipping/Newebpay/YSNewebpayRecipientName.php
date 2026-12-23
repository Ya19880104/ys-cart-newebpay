<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

defined( 'ABSPATH' ) || exit;

/**
 * 藍新物流收件人姓名（UserName）的長度。
 *
 * 藍新《物流服務技術串接手冊》NDNSv1.0.0 第 16 頁「5.2 建立物流寄貨單」只寫 Varchar(20)，沒有寫中文和英數怎麼算。
 * 藍新測試環境實際的回覆：中文 5 個字收、6 個字不收；英文和數字 10 個收、11 個不收；中英混合時中文算 2、英數算 1，合計 10 收、11 不收
 * （不收時回 2100「資料格式錯誤」）。所以半形的英文、數字、空白、標點每個算 1，其他（中文、全形符號、間隔號、罕用字）每個算 2，合計最多 10。
 */
final class YSNewebpayRecipientName {
	private const MAX_LENGTH = 10;

	/** 送給藍新的寫法。 */
	public static function clean( string $name ): string {
		return sanitize_text_field( $name );
	}

	/** 藍新收得下就回空字串；太長時回一句給店家看的話。 */
	public static function refusal( string $name ): string {
		$name   = self::clean( $name );
		$length = mb_strlen( $name, 'UTF-8' ) + (int) preg_match_all( '/[^\x00-\x7F]/u', $name );

		return $length <= self::MAX_LENGTH ? '' : __( '收件人姓名超過長度，藍新不收（中文最多 5 個字，英文和數字最多 10 個）。請先改短再建立。', 'ys-cart-newebpay' );
	}
}
