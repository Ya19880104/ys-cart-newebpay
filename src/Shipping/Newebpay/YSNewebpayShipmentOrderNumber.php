<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayLatePaid;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentAttempt;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayLatePaid::class, false ) ) {
	require_once dirname( __DIR__, 2 ) . '/Gateway/Newebpay/YSNewebpayLatePaid.php';
}

/**
 * 物流單送給藍新的商店訂單編號（MerchantOrderNo）。
 *
 * 先付款、只取貨的單（TradeType=3）要用付款時的編號：藍新《物流服務技術串接手冊》NDNSv1.0.0 寫金流訂單成立後才建立物流單，
 * 藍新實際的回覆也是這樣，送別的編號會回 1107「查無金流訂單資料」。重新建立時送同一個編號。
 * 貨到付款（TradeType=1）沒有先付款，用 YS CART 給的編號；重新建立時也沿用先前送過的那一個，見 YSNewebpayShipmentHistory。
 *
 * 顧客重新付款過時，用藍新實際收到錢的那一次，不是最後一次。看得出收到錢的紀錄：
 *   - YS CART 由先前那一次付款入帳的紀錄；
 *   - 目前這一次付款的藍新交易編號，和外掛記下的完成付款、或 YS CART 的付款成功備註相同；
 *   - 藍新說已付款、但沒有入帳到訂單的紀錄（店家之後把訂單改成已付款）。
 */
final class YSNewebpayShipmentOrderNumber {
	/** 藍新物流商店訂單編號：20 碼內英數（與 YS CART 物流特店交易編號上限相同）。 */
	public const PATTERN = '/^[A-Za-z0-9]{1,20}$/D';

	private const METHOD_PREFIX = 'ys_ec_newebpay_ship_';
	private const ATTEMPT_HISTORY = 'ys_payment_attempt_history';
	/** YS CART 3.0.6 起：訂單由先前那一次付款入帳。 */
	private const CREDITED_EARLIER = '_ys_retired_collection';

	/** filter `ys_ec_shipping_merchant_trade_no`：YS CART 建單前問要用哪個編號。別家物流、第一次建立的貨到付款、不是用藍新付款的原樣回傳。 */
	public static function for_core( $number, $order_id = 0, $shipping_method = '', $attempt = 0 ) {
		unset( $attempt );
		if ( ! is_string( $shipping_method ) || ! str_starts_with( $shipping_method, self::METHOD_PREFIX ) ) {
			return $number;
		}
		$paid = self::paid( (int) $order_id );
		$sent = $paid['cod'] ? YSNewebpayShipmentHistory::reusable( YSNewebpayShipmentHistory::numbers( (int) $order_id ) ) : $paid['number'];

		return 1 === preg_match( self::PATTERN, $sent ) ? $sent : $number;
	}

	/** 可以送出就回空字串；YS CART 這次給的編號不是付款時的編號時，回一句給店家看的原因。 */
	public static function refusal( int $order_id, string $granted ): string {
		$paid = self::paid( $order_id );
		if ( '' !== $paid['problem'] || '' === $paid['number'] || $paid['number'] === $granted ) {
			return $paid['problem'];
		}
		if ( ! defined( YSShippingDispatchAuthority::class . '::MERCHANT_TRADE_NO_FILTER' ) ) {
			return '這個版本的 YS CART 還不能用付款時的編號建立藍新物流單，沒有送出。請先把 YS CART 更新到 3.0.2.1.6 以上，再按一次建立。';
		}
		if ( 1 !== preg_match( self::PATTERN, $paid['number'] ) ) {
			return sprintf( '付款時送給藍新的編號 %s 超過 20 個字或有英文、數字以外的字，藍新物流不收，沒有送出。請改用其他物流方式出貨。', $paid['number'] );
		}

		return sprintf( '這張訂單付款時送給藍新的編號是 %1$s，YS CART 這次給物流單的是 %2$s，藍新會查不到付款，沒有送出。請改用其他物流方式出貨。', $paid['number'], $granted );
	}

	/**
	 * 這張訂單在藍新實際收到錢的那一次付款。
	 *
	 * @return array{number:string,trade_no:string,problem:string,by_newebpay:?bool,cod:bool} number 空字串＝照 YS CART 給的編號；
	 *         problem 不是空字串＝分不出是哪一次，不可以送出；by_newebpay null＝讀不到訂單，或是貨到付款（cod）。
	 */
	public static function paid( int $order_id ): array {
		$out = [ 'number' => '', 'trade_no' => '', 'problem' => '', 'by_newebpay' => null, 'cod' => false ];
		if ( $order_id <= 0 || ! class_exists( YSOrder::class ) ) {
			return $out;
		}
		if ( is_callable( [ YSOrder::class, 'forget' ] ) ) {
			YSOrder::forget( $order_id );
		}
		$order = YSOrder::find( $order_id );
		if ( ! is_object( $order ) || self::is_cod( $order ) ) {
			return [ 'cod' => is_object( $order ) ] + $out;
		}

		$detail = json_decode( (string) ( $order->payment_detail ?? '' ), true );
		$detail = is_array( $detail ) ? $detail : [];
		$number = YSNewebpayPaymentAttempt::current_number( $order_id, $order, $detail );
		$trade  = is_string( $detail['trade_no'] ?? null ) && $number !== $detail['trade_no'] ? $detail['trade_no'] : '';
		$out['by_newebpay'] = '' !== $number;

		$earlier = is_array( $detail[ self::CREDITED_EARLIER ] ?? null ) ? $detail[ self::CREDITED_EARLIER ] : [];
		if ( 'newebpay' === ( $earlier['provider'] ?? null ) && is_string( $earlier['reference'] ?? null ) && '' !== $earlier['reference'] ) {
			return [ 'number' => $earlier['reference'], 'trade_no' => (string) ( $earlier['trade_no'] ?? '' ), 'by_newebpay' => true ] + $out;
		}
		if ( '' !== $number && self::was_credited( $detail, $trade ) ) {
			return [ 'number' => $number, 'trade_no' => $trade ] + $out;
		}

		$received = self::received( $detail );
		if ( 1 === count( $received ) ) {
			return [ 'number' => (string) array_key_first( $received ), 'trade_no' => (string) reset( $received ), 'by_newebpay' => true ] + $out;
		}
		if ( count( $received ) > 1 ) {
			return [ 'problem' => sprintf( '藍新有兩次以上的付款都說收到錢（編號 %s），分不出這張訂單算哪一次，沒有送出。請到藍新後台核對，這張訂單先改用其他物流方式出貨。', implode( '、', array_keys( $received ) ) ) ] + $out;
		}
		if ( '' !== $number && [] !== self::other_attempts( $detail, $number ) ) {
			return [ 'problem' => '這張訂單送過兩次以上的藍新付款，付款紀錄裡沒有寫藍新收到的是哪一次，沒有送出。請到藍新後台核對，這張訂單先改用其他物流方式出貨。' ] + $out;
		}

		return [ 'number' => $number, 'trade_no' => $trade ] + $out;
	}

	public static function is_cod( object $order ): bool {
		return in_array( (string) ( $order->payment_method ?? $order->gateway_id ?? '' ), [ 'ys_ec_cod', 'cod' ], true );
	}

	/** 藍新還沒有給號碼時回「-」，當成沒有。 */
	public static function issued( mixed $value ): string {
		$value = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';

		return '-' === $value ? '' : $value;
	}

	/** 寄件／追蹤碼：LgsNo，還沒有就用 StorePrintNo，兩個都還沒有回空字串。 @param array<string,mixed> $data 藍新的回覆。 */
	public static function tracking( array $data ): string {
		$number = self::issued( $data['LgsNo'] ?? '' );

		return '' !== $number ? $number : self::issued( $data['StorePrintNo'] ?? '' );
	}

	/** 目前這一次付款的藍新交易編號真的入帳過。 @param array<string,mixed> $detail */
	private static function was_credited( array $detail, string $trade ): bool {
		if ( '' === $trade ) {
			return false;
		}
		if ( $trade === ( $detail['_ys_newebpay_completed_trade_no'] ?? null ) ) {
			return true;
		}
		foreach ( (array) ( $detail['notes'] ?? [] ) as $note ) {
			if ( is_array( $note ) && 'success' === ( $note['type'] ?? null ) && is_string( $note['note'] ?? null )
				&& 1 === preg_match( '/^付款成功.*交易編號: ' . preg_quote( $trade, '/' ) . '(?![A-Za-z0-9])/u', $note['note'] ) ) {
				return true;
			}
		}

		return false;
	}

	/** 藍新說已付款、但沒有入帳到訂單的：商店訂單編號 => 藍新交易編號。 @param array<string,mixed> $detail @return array<int|string,string> */
	private static function received( array $detail ): array {
		$out = [];
		foreach ( (array) ( $detail[ YSNewebpayLatePaid::RECORD_KEY ] ?? [] ) as $record ) {
			if ( is_array( $record ) && is_string( $record['mer_trade_no'] ?? null ) && '' !== $record['mer_trade_no'] ) {
				$out[ $record['mer_trade_no'] ] = (string) ( $record['trade_no'] ?? '' );
			}
		}
		foreach ( (array) ( $detail[ YSNewebpayPaymentAttempt::LATE_LEDGER_KEY ] ?? [] ) as $number => $rows ) {
			$row = is_array( $rows ) ? reset( $rows ) : null;
			$out[ $number ] ??= is_array( $row ) ? (string) ( $row['trade_no'] ?? '' ) : '';
		}

		return $out;
	}

	/** 這張訂單送過的其他藍新付款編號。 @param array<string,mixed> $detail @return list<string> */
	private static function other_attempts( array $detail, string $current ): array {
		$numbers = [];
		foreach ( (array) ( $detail[ self::ATTEMPT_HISTORY ] ?? [] ) as $item ) {
			$fields = is_array( $item ) && is_array( $item['fields'] ?? null ) ? $item['fields'] : [];
			// mer_trade_no 是各家金流共用的欄位，有藍新自己的鍵才算藍新的。
			$numbers[] = isset( $fields[ YSNewebpayPaymentAttempt::OPERATION_KEY ] ) ? ( $fields['mer_trade_no'] ?? '' ) : '';
			$numbers[] = $fields['newebpay_merchant_order_no'] ?? '';
		}
		if ( is_callable( [ YSPaymentMerchantTradeNo::class, 'entries' ] ) ) {
			foreach ( YSPaymentMerchantTradeNo::entries( $detail ) as $entry ) {
				$numbers[] = 'newebpay' === ( $entry['provider'] ?? '' ) ? ( $entry['number'] ?? '' ) : '';
			}
		}

		return array_values( array_unique( array_filter( $numbers, static fn ( $number ): bool => is_string( $number ) && '' !== $number && $current !== $number ) ) );
	}
}
