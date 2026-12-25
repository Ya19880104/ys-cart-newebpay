<?php

namespace YangSheep\YSCartNewebpay\Admin;

use YangSheep\Ecommerce\Services\Shipping\YSOrderDestination;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayRecipientName;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayRecipientPhone;
use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipmentUnanswered;

defined( 'ABSPATH' ) || exit;

/** 訂單頁物流卡：藍新不收的收件人姓名或電話，在按「建立物流單」時就寫在按鈕旁邊。 */
final class YSNewebpayOrderShipmentHint {
	private const HANDLE = 'ys-ec-newebpay-order-shipment';

	/**
	 * YS CART 訂單詳情頁的 ys_ec_admin_order_detail_sidebar_before_timeline：姓名太長、或電話不是 10 碼時才載入腳本。
	 * 伺服器建單前還會再檢查一次（YSNewebpayShippingRequester::preflight()）。
	 *
	 * @param mixed $order 訂單物件。
	 */
	public static function enqueue( $order ): void {
		if ( ! is_object( $order ) || ! str_starts_with( (string) ( $order->shipping_method_id ?? '' ), 'ys_ec_newebpay_ship_' ) || ! class_exists( YSOrderDestination::class ) ) {
			return;
		}

		$recipient = YSOrderDestination::resolve( $order );
		$refusal   = YSNewebpayRecipientName::refusal( (string) ( $recipient['recipient_name'] ?? '' ) ) . YSNewebpayRecipientPhone::refusal( (string) ( $recipient['recipient_phone'] ?? '' ) );
		if ( '' === $refusal ) {
			return;
		}

		wp_enqueue_script( self::HANDLE, YS_CART_NEWEBPAY_URL . 'assets/js/admin/newebpay-order-shipment.js', [], YS_CART_NEWEBPAY_VERSION, true );
		wp_localize_script( self::HANDLE, 'ysNewebpayOrderShipment', [ 'refusal' => $refusal ] );
	}

	/**
	 * YS CART 的 ys_ec_shipment_failure_reason（「上次建立物流單失敗：」後面那句）：送出前就擋下的，只留原因本身；
	 * 1.1.3 以前寫進建單紀錄的英文換成中文，並寫出下一步。
	 *
	 * @param mixed $reason
	 * @param mixed $order_id
	 * @param mixed $attempt 建單紀錄。
	 * @return mixed
	 */
	public static function failure_reason( $reason, $order_id = 0, $attempt = null ) {
		if ( ! is_string( $reason ) || ! is_object( $attempt ) || 'newebpay' !== (string) ( $attempt->provider ?? '' ) ) {
			return $reason;
		}
		$prefix = '前置驗證未通過：';
		if ( str_starts_with( $reason, $prefix ) ) {
			return substr( $reason, strlen( $prefix ) );
		}
		$told = YSNewebpayShipmentUnanswered::from_old_note( (string) ( $attempt->note ?? '' ) );

		return '' !== $told ? $told : $reason;
	}
}
