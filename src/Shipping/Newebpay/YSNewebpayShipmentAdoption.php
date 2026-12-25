<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

use YangSheep\Ecommerce\Handlers\YSShippingHandler;

defined( 'ABSPATH' ) || exit;

/**
 * 用編號向藍新查回來的那一張物流單，能不能接回這張訂單。兩種時候用：建單時藍新回「編號已經有物流單」（1103／1116）；
 * 貨到付款再建立時，送出前先查上一次的編號。
 *
 *   ADOPT    就是這張訂單的，接回來、照建立成功處理。
 *   REFUSE   看得懂、但不是這張訂單要的（門市、收件人、金額不同，已取消、已退貨、已取貨）：放開訂單，店家改完再按一次。
 *            取貨不付款再按時送的還是付款的編號，藍新不會多建一張。
 *   UNCLEAR  查詢沒有回覆、解不開、少了要核對的欄位：不當成沒有建立，訂單照舊鎖住。
 *            貨到付款少了要核對的欄位時是 REFUSE：編號換得了新的，請店家核對後再決定，不會一直停在同一個編號。
 */
final class YSNewebpayShipmentAdoption {
	public const ADOPT   = 'adopt';
	public const REFUSE  = 'refuse';
	public const UNCLEAR = 'unclear';

	public const DUPLICATE_CODES = [ '1103', '1116' ];

	/** 手冊附錄的貨態代碼：還在出貨的（0_2 物流單號過期，可以重新取號）。 */
	private const OPEN_STATUS = [ '0_1', '0_2', '1', '2', '3', '4', '5', '11' ];
	/** 已取消、已取貨、退貨或賠償。 */
	private const ENDED_STATUS = [ '0_3', '6', '-1', '-2', '-3', '-4', '-5', '-6', '-7', '-9', '-10', '-11', '10', '12', '13', '14', '15', '16' ];

	/** 藍新查無這個編號的物流單。 @param array<string,mixed> $answer YSNewebpayLogisticsClient::query_shipment() 的回傳。 */
	public static function not_found( array $answer ): bool {
		return empty( $answer['success'] ) && 200 === (int) ( $answer['http_status'] ?? 0 ) && '1109' === (string) ( $answer['status'] ?? '' );
	}

	/**
	 * @param array<string,mixed> $answer     YSNewebpayLogisticsClient::query_shipment() 的回傳。
	 * @param array<string,mixed> $sent       這次建單的欄位；MerchantOrderNo 是查詢的那個編號。
	 * @param string              $paid_trade 取貨不付款：那一次付款的藍新交易編號。
	 * @return array{0:string,1:string} [ 結果, 給店家看的原因 ]
	 */
	public static function check( array $answer, array $sent, string $paid_trade, int $order_id ): array {
		$cod  = '1' === (string) $sent['TradeType'];
		$data = is_array( $answer['data'] ?? null ) ? $answer['data'] : [];
		$get  = static fn ( string $key ): string => is_scalar( $data[ $key ] ?? null ) ? trim( (string) $data[ $key ] ) : '';
		if ( self::not_found( $answer ) ) {
			return [ self::REFUSE, '用這個編號向藍新查詢，藍新回查無物流訂單資料。' . self::next_step( $cod ) ];
		}
		$trade = $get( 'TradeNo' );
		if ( empty( $answer['success'] ) || $sent['MerchantOrderNo'] !== $get( 'MerchantOrderNo' ) || '' === YSNewebpayShipmentOrderNumber::issued( $trade ) ) {
			return self::unclear( '向藍新查詢那張物流單，沒有得到看得懂的結果。' );
		}

		if ( (string) $sent['TradeType'] !== $get( 'TradeType' ) ) {
			return [ self::REFUSE, '那張物流單和這張訂單，一張是取貨時付款、一張是先付款。' . self::next_step( $cod ) ];
		}
		foreach ( [ 'LgsType' => '物流方式', 'ShipType' => '物流方式', 'StoreID' => '取貨門市' ] as $key => $label ) {
			if ( (string) $sent[ $key ] !== $get( $key ) ) {
				$store = 'StoreID' === $key && '' !== $get( 'StoreID' ) ? sprintf( '（藍新那張是 %s）', sanitize_text_field( trim( $get( 'StoreName' ) . ' ' . $get( 'StoreID' ) ) ) ) : '';
				return [ self::REFUSE, "那張物流單的{$label}和訂單不同{$store}。" . self::next_step( $cod, "請把訂單的{$label}改成和藍新那張相同，再按一次建立。" ) ];
			}
		}
		if ( '3' === $get( 'Type' ) || in_array( $get( 'RetId' ), self::ENDED_STATUS, true ) ) {
			return [ self::REFUSE, sprintf( '那張物流單已經結束（%s），不能再用。', '' !== $get( 'RetString' ) ? sanitize_text_field( $get( 'RetString' ) ) : '退貨件' ) . self::next_step( $cod ) ];
		}

		$name = YSNewebpayRecipientName::clean( $get( 'UserName' ) );
		$tel  = $get( 'UserTel' );
		if ( '1' !== $get( 'Type' ) || ! in_array( $get( 'RetId' ), self::OPEN_STATUS, true ) || '' === $name || '' === $tel
			|| 1 === preg_match( '/[*＊○●]/u', $name . $tel ) || 1 !== preg_match( '/^\d{1,9}$/D', $get( 'collectionAmt' ) ) ) {
			$why = '藍新回的物流單資料不完整，核對不了是不是這張訂單的。';
			return $cod ? [ self::REFUSE, $why . self::next_step( true ) ] : self::unclear( $why );
		}
		if ( $sent['UserName'] !== $name || $sent['UserTel'] !== preg_replace( '/[^0-9]/', '', $tel ) ) {
			return [ self::REFUSE, '藍新那張單上的收件人和訂單不同。' . self::next_step( $cod, '請到藍新後台看那張單的收件人姓名與手機，把訂單改成相同，再按一次建立。' ) ];
		}
		$collect = $cod ? (int) $sent['Amt'] : 0;
		if ( $collect !== (int) $get( 'collectionAmt' ) ) {
			return [ self::REFUSE, sprintf( '藍新那張單的代收金額是 %1$d 元，這張訂單要代收 %2$d 元。', (int) $get( 'collectionAmt' ), $collect ) . self::next_step( $cod ) ];
		}
		if ( ! $cod && $paid_trade !== $trade ) {
			return [ self::REFUSE, '那張物流單的藍新交易編號和這張訂單的付款不同。' . self::next_step( $cod ) ];
		}

		$used = self::used_by( $trade, $order_id );
		if ( null === $used ) {
			return self::unclear( '讀不到物流單資料，核對不了那張物流單有沒有別的訂單在用。' );
		}
		return $used ? [ self::REFUSE, '那張物流單已經在另一張物流單紀錄上。' . self::next_step( $cod ) ] : [ self::ADOPT, '' ];
	}

	/** 藍新交易編號已經在別的訂單、或這張訂單還沒取消的物流單上；null＝讀不到。只在這張訂單已取消的物流單上可以接回。 */
	private static function used_by( string $trade, int $order_id ): ?bool {
		global $wpdb;
		$table = YSShippingHandler::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE provider = %s AND provider_trade_no = %s AND ( order_id <> %d OR ( is_cancelled = 0 AND status <> 'cancelled' ) ) LIMIT 1", 'newebpay', $trade, $order_id ) );
		return '' !== (string) ( $wpdb->last_error ?? '' ) || ! is_array( $rows ) ? null : [] !== $rows;
	}

	/** @return array{0:string,1:string} */
	private static function unclear( string $why ): array {
		return [ self::UNCLEAR, $why . '請稍後按「重新建立物流單」，會用同一個編號再查一次，不會多建立一張。' ];
	}

	/** 取貨不付款只能用付款的編號，換不了新的；貨到付款請店家核對過，5 分鐘後再按會用新的編號（YSNewebpayShipmentHistory）。 */
	public static function next_step( bool $cod, string $fix = '這一次付款在藍新不能再建立另一張，請到藍新後台處理那張物流單，或改用其他物流方式出貨。' ): string {
		return $cod ? '請先到藍新後台核對那張物流單；確定不用它了，5 分鐘後再按一次建立，會用新的編號另外建立。' : $fix;
	}
}
