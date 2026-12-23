<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\YSEcommerce;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayShipmentOrderNumber::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayShipmentOrderNumber.php';
}

/**
 * 藍新有沒有明確拒絕建立這張物流單。
 *
 * 明確拒絕＝沒有建立，YS CART 放開這張訂單，店家改完資料就能重新建立；其他的失敗一律當作結果不明，YS CART 不會自動重送。
 *
 * 藍新《物流服務技術串接手冊》NDNSv1.0.0 第 17 頁寫明「若建立失敗，則回傳錯誤代碼」。代碼表在第 30～31 頁，逐條分類：
 *   明確拒絕  1101 新增物流訂單失敗、1102 查無合作商店、1104 無啟用對應物流商服務、1105 門市資訊有誤或空白、1106 不允許 IP、
 *             1107 查無金流訂單資料、1114 預付費用餘額不足、2100 資料格式錯誤、2101 版本錯誤、2102 UID_ 不可為空、
 *             2103／2104 超過 20000 元、2105／2106／4101／4103 超過筆數、4104 IP 限制使用／雜湊不符／加密資料有誤
 *   結果不明  1103 商店訂單編號已存在、1116 已建立寄貨單資訊（另外查詢，見 YSNewebpayShipmentAdoption）、1115 取寄貨單號失敗、
 *             1108／1110／1113 系統異常、1109／1111／1112 是查詢與修改物流單的代碼
 *   表上沒有的代碼看說明：寫得清楚的（例如「取貨人姓名長度過長」）才是明確拒絕，見 is_clear_reason()
 */
final class YSNewebpayShipmentRefusal {
	private const REFUSED_CODES = [ '1101', '1102', '1104', '1105', '1106', '1107', '1114', '2100', '2101', '2102', '2103', '2104', '2105', '2106', '4101', '4103', '4104' ];
	private const UNSURE_CODES  = [ '1103', '1108', '1109', '1110', '1111', '1112', '1113', '1115', '1116' ];
	/** 說明裡有這些字，不論代碼都當作結果不明；升級時看舊紀錄也用這一組。 */
	private const UNSURE_WORDS = '/系統|逾時|稍後|處理中|已存在|重複|已建立/u';
	/** 只用在表上沒有的代碼：藍新或中間的主機出狀況時的說明，物流單可能已經建立。 */
	private const TROUBLE_WORDS = '/異常|忙碌|error|busy|unavailable|gateway|time[sd\s-]*out/iu';

	/** 建單紀錄只留下藍新的說明、沒有代碼；升級時照手冊的說明認。空白不比。 */
	private const RECORDED_WORDS = [
		'取貨人姓名長度過長', '新增物流訂單失敗', '查無合作商店', '無啟用對應物流商服務', '門市資訊有誤或空白', '不允許IP', '查無金流訂單資料', '預付費用餘額不足',
		'資料格式錯誤', '版本錯誤', 'UID_不可為空', '超商取貨付款的金額限', '超商取貨不付款的金額限', 'IP限制使用', 'HashData_資料檢查不符合', '加密資料有誤',
	];

	private const SETTING = 'ys_ec_newebpay_refused_shipments_seen';
	private const DONE    = 'done';
	private const BATCH   = 50;

	/**
	 * 建單的回覆是不是明確拒絕：HTTP 2xx、看得懂、有錯誤代碼，而且沒有帶任何物流單號。
	 *
	 * @param array<string,mixed> $response YSNewebpayLogisticsClient::create_shipment() 的回傳。
	 */
	public static function is_certain( array $response ): bool {
		$http = (int) ( $response['http_status'] ?? 0 );
		$code = (string) ( $response['status'] ?? '' );
		if ( ! empty( $response['success'] ) || $http < 200 || $http >= 300 || 1 !== preg_match( '/^(?=.*\d)[A-Z0-9_]{3,20}$/D', $code )
			|| in_array( $code, self::UNSURE_CODES, true ) || 1 === preg_match( self::UNSURE_WORDS, (string) ( $response['message'] ?? '' ) ) ) {
			return false;
		}

		$data = is_array( $response['data'] ?? null ) ? $response['data'] : [];
		return '' === YSNewebpayShipmentOrderNumber::issued( $data['TradeNo'] ?? '' ) && '' === YSNewebpayShipmentOrderNumber::tracking( $data )
			&& ( in_array( $code, self::REFUSED_CODES, true ) || self::is_clear_reason( $response ) );
	}

	/**
	 * 表上沒有的代碼：藍新有寫說明、說明不像是出狀況，而且帶回來的加密資料（有帶的話）解得開，才算明確拒絕。
	 *
	 * @param array<string,mixed> $response
	 */
	private static function is_clear_reason( array $response ): bool {
		$raw  = is_array( $response['raw'] ?? null ) ? $response['raw'] : [];
		$said = is_string( $raw['Message'] ?? null ) ? $raw['Message'] : '';
		if ( 1 !== preg_match( '/\p{L}/u', $said ) || 1 === preg_match( self::TROUBLE_WORDS, $said ) ) {
			return false;
		}

		// 解不開時 data 是 null；回覆另外有 Result 時 data 是那一份，不是解出來的。
		$sealed = ! empty( $raw['EncryptData_'] ) || ! empty( $raw['EncryptData'] );
		return ! $sealed || ( is_array( $response['data'] ?? null ) && ! isset( $raw['Result'] ) );
	}

	/**
	 * 1.1.2 以前，藍新拒絕之後訂單停在「結果不明」，收件資料不能改。升級後把紀錄寫著藍新拒絕原因的那些放開，原因保留。
	 *
	 * 在管理員打開後台頁面時執行，每次最多 50 筆，全部看過一次就不再執行。說明不在表上的、已經有物流單的、正在處理中的不動；
	 * 那些照舊由店家在訂單頁按「重新建立物流單」。
	 */
	public static function release_recorded(): void {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$shop = YSEcommerce::get_instance();
		$seen = (string) $shop->get_setting( self::SETTING, '' );
		if ( self::DONE === $seen || ! YSNewebpayShippingRequester::core_ready() ) {
			return;
		}

		global $wpdb;
		$table = YSShippingDispatchAuthority::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE provider = %s AND state = %s AND id > %d ORDER BY id ASC LIMIT " . self::BATCH, 'newebpay', 'indeterminate', (int) $seen ) );
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return;
		}

		foreach ( $rows as $row ) {
			if ( self::was_refused( $row ) ) {
				self::release( $row );
			}
			$seen = (string) (int) ( $row->id ?? 0 );
		}
		$shop->update_setting( self::SETTING, count( $rows ) < self::BATCH ? self::DONE : $seen );
	}

	private static function was_refused( object $row ): bool {
		$note = (string) ( $row->note ?? '' );
		if ( '' === (string) ( $row->operation_key ?? '' ) || ! empty( $row->label_id ) || ! empty( $row->provider_trade_no ) || 1 === preg_match( self::UNSURE_WORDS, $note ) ) {
			return false;
		}

		$note = (string) preg_replace( '/\s+/u', '', $note );
		foreach ( self::RECORDED_WORDS as $words ) {
			if ( str_starts_with( $note, $words ) ) {
				return true;
			}
		}

		return false;
	}

	private static function release( object $row ): void {
		$order_id = (int) ( $row->order_id ?? 0 );
		$locked   = YSShippingDispatchAuthority::with_order_serialization(
			$order_id,
			static fn(): bool => 0 === YSShippingDispatchAuthority::newest_active_label_id( $order_id )
				&& YSShippingDispatchAuthority::resolve_indeterminate( (string) $row->operation_key, 'not_created', (string) $row->note )
		);
		if ( true === ( $locked['guard'] ?? false ) && true === ( $locked['result'] ?? null ) ) {
			YSLogger::info( 'newebpay_shipping', '藍新先前拒絕建立這張物流單，訂單已可以更改收件人並重新建立', [ 'order_id' => $order_id, 'reason' => (string) $row->note ] );
		}
	}
}
