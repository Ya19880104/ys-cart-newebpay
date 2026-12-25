<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

use YangSheep\Ecommerce\Enums\YSPaymentType;

defined( 'ABSPATH' ) || exit;

/**
 * 藍新取號結果裡的繳費資料：ATM 的銀行代碼與帳號、超商代碼、超商條碼三段、繳費期限；以及「繳費了沒有」看哪些欄位。
 *
 * 欄位照藍新《線上交易─幕前支付技術串接手冊》NDNF-1.1.9：
 *   - 取號完成的回傳（4.2.3，p.50–51）：BankCode、CodeNo、Barcode_1～3、ExpireDate（yyyy-mm-dd）、ExpireTime（His，例 235959）。
 *   - 單筆交易查詢（4.3.2 註 2，p.57）：PayInfo（代碼；三段條碼用逗號連接；ATM 是「(銀行代碼)帳號」）、ExpireDate（yyyy-mm-dd hh:mm:ss）。
 */
final class YSNewebpayPayCode {
	/** 交易狀態（TradeStatus）：還沒有付款（手冊 4.3.2）。 */
	public const NOT_PAID = '0';

	/** ATM 帳號、超商代碼，或三段條碼（用 | 連接）；沒有就回空字串。 */
	public static function pay_no( array $payload ): string {
		// 付款通知裡的付款人帳號末五碼（PayerAccount5Code）不是繳費帳號，不拿來當代碼，免得付款後蓋掉原本的帳號。
		foreach ( [ 'CodeNo', 'PaymentNo' ] as $key ) {
			$value = YSNewebpayClient::extract_result_value( $payload, $key );
			if ( '' !== $value ) {
				return $value;
			}
		}

		$barcodes = [];
		foreach ( [ 'Barcode_1', 'Barcode_2', 'Barcode_3' ] as $key ) {
			$barcodes[] = YSNewebpayClient::extract_result_value( $payload, $key );
		}
		$barcodes = array_filter( $barcodes, static fn ( string $item ): bool => '' !== $item );
		if ( [] !== $barcodes ) {
			return implode( '|', $barcodes );
		}

		return self::query_pay_info( $payload )['pay_no'];
	}

	/** ATM 的銀行代碼；其他付款方式是空字串。 */
	public static function bank_code( array $payload ): string {
		$bank_code = YSNewebpayClient::extract_result_value( $payload, 'BankCode' );

		return '' !== $bank_code ? $bank_code : self::query_pay_info( $payload )['bank_code'];
	}

	/**
	 * 繳費期限，整理成 YS CART 讀得懂的「Y-m-d H:i:s」；藍新沒給時間就只回日期（YS CART 當成那天 23:59:59）。
	 * 不是文件寫的格式就照藍新給的原字顯示。
	 */
	public static function expire_at( array $payload ): string {
		$date = trim( YSNewebpayClient::extract_result_value( $payload, 'ExpireDate' ) );
		$time = trim( YSNewebpayClient::extract_result_value( $payload, 'ExpireTime' ) );
		if ( 1 !== preg_match( '/^(\d{4})[-\/]?(\d{2})[-\/]?(\d{2})(?:[ T](\d{2}):?(\d{2}):?(\d{2}))?$/D', $date, $day ) ) {
			return trim( $date . ' ' . $time );
		}

		$clock = array_slice( $day, 4 );
		if ( [] === $clock && 1 === preg_match( '/^(\d{2}):?(\d{2}):?(\d{2})$/D', $time, $matches ) ) {
			$clock = array_slice( $matches, 1 );
		}

		return $day[1] . '-' . $day[2] . '-' . $day[3] . ( [] !== $clock ? ' ' . implode( ':', $clock ) : '' );
	}

	/**
	 * 超商條碼交給 YS CART 的付款類型。YS CART 沒有「超商條碼」這一類；收到它不認得的類型時，訂單紀錄寫訂單的付款方式名稱
	 * （藍新超商條碼）。YS CART 3.0.5 起才會這樣寫，更早的版本會寫成「未知」，所以沿用 cvs_code。
	 */
	public static function barcode_payment_type(): string {
		return is_callable( [ YSPaymentType::class, 'is_known' ] ) ? 'cvs_barcode' : 'cvs_code';
	}

	/** 交易狀態寫明已付款（單筆交易查詢的 TradeStatus：1 付款成功）。 */
	public static function is_trade_paid( array $payload ): bool {
		return in_array( YSNewebpayClient::extract_result_value( $payload, 'TradeStatus' ), [ '1', 'SUCCESS', 'PAID' ], true );
	}

	/**
	 * 付款時間（PayTime）讀得出日期才算收款證據。空白、全零（藍新查詢未付款的交易時就是 0000-00-00 00:00:00）
	 * 與讀不懂的內容都不算。日期寫法放寬（分隔符號、有沒有時間都可以），不會漏掉真的付款。
	 */
	public static function is_pay_time( string $value ): bool {
		return 1 === preg_match( '/^(\d{4})[-\/.]?(\d{2})[-\/.]?(\d{2})/', trim( $value ), $day )
			&& (int) $day[1] >= 2000 && checkdate( (int) $day[2], (int) $day[3], (int) $day[1] );
	}

	/**
	 * 查詢回應的 PayInfo。ATM 的內容不是「(銀行代碼)帳號」時當成沒有，免得把帳號顯示成超商代碼。
	 *
	 * @return array{pay_no:string,bank_code:string}
	 */
	private static function query_pay_info( array $payload ): array {
		$info = trim( YSNewebpayClient::extract_result_value( $payload, 'PayInfo' ) );
		$none = [ 'pay_no' => '', 'bank_code' => '' ];
		if ( '' === $info ) {
			return $none;
		}

		switch ( strtoupper( YSNewebpayClient::extract_result_value( $payload, 'PaymentType' ) ) ) {
			case 'VACC':
				return 1 === preg_match( '/^\(\s*(\d{3,7})\s*\)\s*(\d+)$/D', $info, $matches )
					? [ 'pay_no' => $matches[2], 'bank_code' => $matches[1] ]
					: $none;
			case 'BARCODE':
				$segments = array_filter( array_map( 'trim', explode( ',', $info ) ), static fn ( string $item ): bool => '' !== $item );
				return [ 'pay_no' => implode( '|', $segments ), 'bank_code' => '' ];
			case 'CVS':
				return [ 'pay_no' => $info, 'bank_code' => '' ];
			default:
				return $none;
		}
	}
}
