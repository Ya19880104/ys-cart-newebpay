<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

defined( 'ABSPATH' ) || exit;

/**
 * 信用卡退款前，依藍新交易查詢（QueryTradeInfo）回來的請款狀態決定要送什麼。
 *
 * 純函式，沒有 I/O；輸入是 YSNewebpayClient::query_trade() 的回傳。
 *
 * CloseStatus 的意思照藍新官方 WooCommerce 外掛（Newebpay Payment 1.0.12，nwpOthersAPI.php 的
 * credit_close_refund()）：0 未請款、1 等待提送請款、2 請款處理中、3 請款完成。
 *
 * - CloseStatus 0：退款金額等於查詢回來的交易金額 → 取消授權（CreditCard/Cancel）；
 *   少於交易金額 → 不送，請店家先請款再部分退款，或改成整筆退款。
 * - CloseStatus 1、2 → 不送，請店家等請款完成再試。
 * - CloseStatus 3 → 退款（CreditCard/Close CloseType=2），照原本的退款送法。
 * - 查詢沒成功、回應缺資料、商店訂單編號對不上、狀態看不懂 → 不送（可重試）。不猜。
 */
final class YSNewebpayCreditRefundRouter {
	public const ROUTE_REFUND      = 'refund';
	public const ROUTE_CANCEL_AUTH = 'cancel_auth';
	public const ROUTE_NONE        = 'none';

	/** CloseStatus 1、2（請款還沒完成）時給店家的話。 */
	public const CAPTURE_PENDING_MESSAGE = '藍新還在處理請款，請款完成後才能退款，請稍後再試。';

	/**
	 * @param array<string,mixed> $query YSNewebpayClient::query_trade() 的回傳。
	 * @return array{route:string,reason:string,close_status:string,message:string}
	 */
	public static function decide( array $query, string $merchant_order_no, int $refund_amount ): array {
		if ( empty( $query['success'] ) ) {
			return self::none(
				! empty( $query['indeterminate'] ) ? 'QUERY_UNCONFIRMED' : 'QUERY_REJECTED',
				'',
				'這次沒有送出退款：查不到藍新這筆交易的請款狀態' . self::query_failure_detail( $query ) . '。請稍後再試；一直失敗請到藍新後台查這筆交易。'
			);
		}

		$row = self::result_row( $query );
		if ( null === $row ) {
			return self::none( 'RESULT_MISSING', '', '這次沒有送出退款：藍新的查詢回應缺少交易資料。請稍後再試；一直失敗請到藍新後台查這筆交易。' );
		}

		if ( self::scalar( $row, 'MerchantOrderNo' ) !== $merchant_order_no ) {
			return self::none( 'ORDER_MISMATCH', '', '這次沒有送出退款：藍新回覆的交易和這張訂單對不上（商店訂單編號不同）。請到藍新後台確認這筆交易後再試。' );
		}

		$close_status = self::scalar( $row, 'CloseStatus' );
		switch ( $close_status ) {
			case '0':
				return self::not_captured( $row, $refund_amount );
			case '1':
			case '2':
				return self::none( 'CAPTURE_PENDING', $close_status, self::CAPTURE_PENDING_MESSAGE );
			case '3':
				return [
					'route'        => self::ROUTE_REFUND,
					'reason'       => 'CLOSE_STATUS_' . $close_status,
					'close_status' => $close_status,
					'message'      => '',
				];
		}

		return self::none(
			'' === $close_status ? 'CLOSE_STATUS_MISSING' : 'CLOSE_STATUS_UNKNOWN',
			$close_status,
			'這次沒有送出退款：藍新回覆的請款狀態看不懂（CloseStatus＝' . self::display_token( $close_status ) . '）。請到藍新後台確認這筆交易後再試。'
		);
	}

	/**
	 * CloseStatus 0（未請款）：只有整筆能取消授權；交易金額看不到就不送。
	 *
	 * @param array<string,mixed> $row
	 * @return array{route:string,reason:string,close_status:string,message:string}
	 */
	private static function not_captured( array $row, int $refund_amount ): array {
		$amt = self::scalar( $row, 'Amt' );
		if ( 1 !== preg_match( '/^[0-9]{1,10}$/D', $amt ) || (int) $amt < 1 ) {
			return self::none( 'AUTH_AMOUNT_MISSING', '0', '這次沒有送出退款：藍新顯示這筆交易還沒請款，但查詢回應沒有可用的交易金額，無法確認是不是整筆。請到藍新後台確認這筆交易後再試。' );
		}

		$authorized = (int) $amt;
		if ( $refund_amount === $authorized ) {
			return [
				'route'        => self::ROUTE_CANCEL_AUTH,
				'reason'       => 'NOT_CAPTURED_FULL',
				'close_status' => '0',
				'message'      => '',
			];
		}

		if ( $refund_amount < $authorized ) {
			return self::none( 'PARTIAL_BEFORE_CAPTURE', '0', '這次沒有送出退款：藍新這筆交易還沒請款，還沒請款只能整筆取消授權，不能部分退款。要部分退款，請先請款，等請款完成後再退；或改成整筆退款（系統會改送取消授權）。' );
		}

		return self::none( 'AMOUNT_OVER_AUTH', '0', '這次沒有送出退款：退款金額大於藍新這筆交易的金額。請確認退款金額後再試。' );
	}

	/**
	 * @return array{route:string,reason:string,close_status:string,message:string}
	 */
	private static function none( string $reason, string $close_status, string $message ): array {
		return [
			'route'        => self::ROUTE_NONE,
			'reason'       => $reason,
			'close_status' => $close_status,
			'message'      => $message,
		];
	}

	/**
	 * 查詢回應的 Result（物件，或內容是 JSON 的字串）；拿不到就回 null。
	 *
	 * @param array<string,mixed> $query
	 * @return array<string,mixed>|null
	 */
	private static function result_row( array $query ): ?array {
		$data = is_array( $query['data'] ?? null ) ? $query['data'] : [];
		$row  = $data['Result'] ?? null;
		if ( is_string( $row ) ) {
			$decoded = json_decode( $row, true );
			$row     = is_array( $decoded ) ? $decoded : null;
		}

		return is_array( $row ) && [] !== $row ? $row : null;
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private static function scalar( array $row, string $key ): string {
		$value = $row[ $key ] ?? null;

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * 查詢失敗時附在訊息裡的短說明；只放藍新回的 Status／Message，不放回應原文。
	 *
	 * @param array<string,mixed> $query
	 */
	private static function query_failure_detail( array $query ): string {
		if ( ! empty( $query['indeterminate'] ) ) {
			return '（連線失敗或藍新沒有正常回覆）';
		}

		$data    = is_array( $query['data'] ?? null ) ? $query['data'] : [];
		$status  = is_scalar( $data['Status'] ?? null ) ? (string) $data['Status'] : '';
		$message = is_scalar( $query['message'] ?? null ) ? (string) $query['message'] : '';
		$text    = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', trim( $status . ' ' . $message ) ) );

		return '' === $text ? '' : '（' . mb_substr( $text, 0, 80 ) . '）';
	}

	private static function display_token( string $value ): string {
		if ( '' === $value ) {
			return '空白';
		}

		return 1 === preg_match( '/^[0-9A-Za-z_-]{1,16}$/D', $value ) ? $value : '格式不對';
	}
}
