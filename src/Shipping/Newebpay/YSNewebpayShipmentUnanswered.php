<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayHttp;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayHttp::class, false ) ) {
	require_once dirname( __DIR__, 2 ) . '/Gateway/Newebpay/YSNewebpayHttp.php';
}

/**
 * 建立物流單沒有得到結果時給店家看的一句：發生什麼事，加上下一步。右下提示、建單紀錄與訂單頁都是同一句。
 */
final class YSNewebpayShipmentUnanswered {
	public const NO_STORE = '這張訂單沒有選取貨門市，沒有送出。請先在訂單選好門市，再建立物流單。';

	/** 1.1.3 以前寫進建單紀錄的英文句子。 */
	private const OLD_FAILED         = 'NewebPay logistics API request failed.';
	private const OLD_NO_STORE       = 'NewebPay shipment requires selected CVS store.';
	private const OLD_NOT_CONFIGURED = 'NewebPay logistics settings are incomplete.';

	/** @param string $what 發生什麼事：藍新的說明，或 YSNewebpayHttp 的句子。 */
	public static function sentence( string $what ): string {
		if ( YSNewebpayHttp::UNREACHABLE === $what ) {
			return $what . '，這次沒有送出。請再建立一次。';
		}

		return (string) preg_replace( '/[。．.\s]+$/u', '', $what ) . '。' . self::next_step();
	}

	/** 建單紀錄寫的是英文的連線錯誤或外掛以前的英文句子時，回中文的一句；其他回空字串。 */
	public static function from_old_note( string $note ): string {
		return match ( true ) {
			self::OLD_FAILED === $note         => self::sentence( '藍新沒有正常回覆' ),
			self::OLD_NO_STORE === $note       => self::NO_STORE,
			self::OLD_NOT_CONFIGURED === $note => YSNewebpayHttp::NOT_CONFIGURED,
			1 === preg_match( '/^[^\p{Han}]*(?:cURL error \d+|time[sd\s-]*out|http_request_failed)[^\p{Han}]*$/iu', $note ) => self::sentence( YSNewebpayHttp::connection_error( $note ) ),
			default                            => '',
		};
	}

	/** 再建立時送同一個編號，藍新已經建好就接回；YS CART 沒有讓外掛指定編號時（3.0.2）會換編號，接不回來。 */
	private static function next_step(): string {
		return defined( YSShippingDispatchAuthority::class . '::MERCHANT_TRADE_NO_FILTER' )
			? '請按「重新建立物流單」：會用同一個編號，藍新已經建好的話就接回那一張，不會多建一張。'
			: '請先到藍新後台看有沒有這張物流單，沒有再重新建立。';
	}
}
