<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

use YangSheep\Ecommerce\Email\YSEmailManager;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Order\YSOrderStatusSets;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailResult;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\YSEcommerce;

defined( 'ABSPATH' ) || exit;

/**
 * 藍新已付款、對得到訂單但沒有入帳時的店家通知信：舊付款嘗試也收到錢時可能是重複付款，通知店家到藍新後台檢查並退款。
 *
 * 寄的情況：
 *   - 舊付款嘗試收到付款：重複付款（訂單已由目前的付款完成），或訂單已取消、逾時後顧客繳了舊號碼。
 *   - 號碼已不是這張訂單目前或先前的付款嘗試，但藍新回報已付款（處理途中付款嘗試換了、付款嘗試歷史已滿）。
 * 不寄的情況：Core 拒收的目前嘗試已付款，都由 YS CART 寄。已結束訂單的收款它自己寄「已結束的訂單收到付款」；
 * 訂單還在等付款的（例如金額不符），由 YSNewebpayLatePaid::record_rejected() 留紀錄後請它寄。
 *
 * 寄法：認領之後先請 YS CART 寄（3.0.5 起，YSNewebpayLatePaid::ask_ys_cart_to_notify()），它沒有這個入口時才用 send()：
 * 用 YS CART 的店家通知範本 admin_payment_settlement_unresolved（收件人同新訂單通知）；
 * YS CART 沒有這個 API 或讀不到訂單時，退回 wp_mail 寄給 YS CART 設定的店家信箱。不另設站台層的待核清單，紀錄留在訂單上。
 *
 * 恰好一封：在付款明細 `_ys_newebpay_unapplied_notices` 以這筆付款的訂單事件冪等鍵 CAS 認領「已通知」（claim()），
 * 只有這一份真的寫入認領（YSPaymentDetailStore 回 UPDATED）才寄，重送不再寄。
 *   - 舊付款嘗試：鍵＝YSNewebpayPaymentAttempt::late_event_key()。不看遲到付款帳本這一次是不是新記，
 *     所以帳本已寫入、但回報失敗的那一份，藍新重送時仍會寄一封。
 *   - 不認得的號碼：鍵＝YSNewebpayPaymentAttempt::unapplied_event_key()（訂單事件本身分不出新寫或已存在）。
 *   - 同一筆付款換了記錄路徑時（號碼當時認不得、之後認得，或反過來），兩把鍵都看：有其中一把就是已通知，不再寄。
 *   YS CART 的 CAS 在兩份同時寫入相同內容時，輸的一方讀回相同內容會回 NO_OP，而 decision 仍是它自己設的值；
 *   所以只看 UPDATED。不用任何時間鎖。
 * 寄不出（範本停用、寄送失敗、例外）照 YS CART 關單後收款通知的慣例（YSPaymentSettlementPolicy）：已認領就不補寄，只記 warning，不影響回應。
 */
final class YSNewebpayStoreNotice {
	/** 付款明細裡「已通知」的認領：鍵＝訂單事件冪等鍵。 */
	public const NOTICE_KEY = '_ys_newebpay_unapplied_notices';

	public const REASON_RETIRED = 'retired_attempt';
	public const REASON_UNKNOWN = 'unknown_attempt';

	/** claim() 的結果：這一份認領到、先前已認領、認領寫不進去。 */
	public const CLAIMED          = 'claimed';
	public const ALREADY_NOTIFIED = 'already_notified';
	public const CLAIM_FAILED     = 'claim_failed';

	/** YS CART 的店家通知範本：付款結果仍未確認，請到金流後台核對（3.0.2 起內建）。 */
	private const CORE_TEMPLATE = 'admin_payment_settlement_unresolved';

	/**
	 * 一筆沒有入帳的已付款：在付款明細認領「已通知」。只有這一份真的寫入才回 CLAIMED。
	 *
	 * @param list<string>        $same_payment_keys 同一筆付款可能用過的鍵（YSNewebpayPaymentAttempt::notice_keys()）：有任何一把就算已通知
	 * @param array<string,mixed> $facts             和認領一起留在付款明細的付款事實（例如繳費門市）；沒有時認領的值是 true
	 */
	public static function claim( int $order_id, string $claim_key, array $same_payment_keys = [], array $facts = [] ): string {
		if ( $order_id <= 0 || '' === $claim_key
			|| ! class_exists( YSPaymentDetailStore::class ) || ! method_exists( YSPaymentDetailStore::class, 'mutate' ) ) {
			return self::CLAIM_FAILED;
		}

		try {
			$result = YSPaymentDetailStore::mutate(
				$order_id,
				static function ( array $detail, int $cas_attempt, &$decision, ?object $row = null ) use ( $claim_key, $same_payment_keys, $facts ): ?array {
					unset( $cas_attempt, $row );
					$claims = is_array( $detail[ self::NOTICE_KEY ] ?? null ) ? $detail[ self::NOTICE_KEY ] : [];
					foreach ( array_merge( [ $claim_key ], $same_payment_keys ) as $key ) {
						if ( array_key_exists( $key, $claims ) ) {
							$decision = self::ALREADY_NOTIFIED;
							return $detail;
						}
					}
					$claims[ $claim_key ]        = [] === $facts ? true : $facts;
					$detail[ self::NOTICE_KEY ] = $claims;
					$decision                    = self::CLAIMED;
					return $detail;
				},
				YSPaymentDetailStore::DEFAULT_MAX_ATTEMPTS,
				false
			);
		} catch ( \Throwable $error ) {
			unset( $error );
			return self::CLAIM_FAILED;
		}

		if ( ! $result->is_persisted() ) {
			return self::CLAIM_FAILED;
		}

		return self::CLAIMED === $result->get_decision() && YSPaymentDetailResult::UPDATED === $result->get_outcome()
			? self::CLAIMED
			: self::ALREADY_NOTIFIED;
	}

	/**
	 * 寄一封店家通知信。呼叫端已用 CAS 確保只有一份回呼走到這裡；寄不出只記 warning，不補寄。
	 *
	 * @param array<string,mixed> $facts merchant_order_no、trade_no、amount、payment_type、pay_time
	 */
	public static function send( int $order_id, string $reason, array $facts ): bool {
		$sent        = false;
		$error_class = '';
		try {
			$sent = self::deliver( $order_id, $reason, $facts );
		} catch ( \Throwable $error ) {
			$error_class = get_class( $error );
		}

		if ( ! $sent ) {
			YSLogger::warning( 'newebpay', '藍新已付款但未入帳的店家通知信沒有寄出（已認領，不會重寄）；請以訂單事件與 CRITICAL 記錄為準', [
				'order_id'          => $order_id,
				'merchant_order_no' => (string) ( $facts['merchant_order_no'] ?? '' ),
				'trade_no'          => (string) ( $facts['trade_no'] ?? '' ),
				'reason'            => $reason,
				'error_class'       => $error_class,
			] );
		}

		return $sent;
	}

	/**
	 * 訂單找得到而且 YS CART 有店家通知 API：用 YS CART 範本。否則寄給 YS CART 設定的店家信箱（純文字）。
	 *
	 * @param array<string,mixed> $facts
	 */
	private static function deliver( int $order_id, string $reason, array $facts ): bool {
		$number       = (string) ( $facts['merchant_order_no'] ?? '' );
		$trade_no     = (string) ( $facts['trade_no'] ?? '' );
		$amount       = $facts['amount'] ?? null;
		$payment_type = (string) ( $facts['payment_type'] ?? '' );
		$pay_time     = (string) ( $facts['pay_time'] ?? '' );

		$order       = $order_id > 0 ? YSOrder::find( $order_id ) : null;
		$observation = sprintf(
			'藍新交易編號：%1$s；金額：%2$s；付款方式：%3$s；付款時間：%4$s',
			'' !== $trade_no ? $trade_no : '—',
			is_scalar( $amount ) ? (string) $amount : '—',
			'' !== $payment_type ? $payment_type : '—',
			'' !== $pay_time ? $pay_time : '—'
		);
		$handling = self::handling( $reason, is_object( $order ) ? $order : null );

		if ( is_object( $order ) && class_exists( YSEmailManager::class ) && method_exists( YSEmailManager::class, 'send_payment_settlement_admin_notice' ) ) {
			return (bool) YSEmailManager::get_instance()->send_payment_settlement_admin_notice( self::CORE_TEMPLATE, $order, [
				'payment_method_label' => esc_html( '藍新金流' ),
				'merchant_trade_no'    => esc_html( $number ),
				'last_observation'     => esc_html( '收到藍新付款通知（' . $observation . '）' ),
				'unresolved_handling'  => '<p>' . esc_html( $handling ) . '</p>',
			] );
		}

		$to = self::store_email();
		if ( '' === $to ) {
			return false;
		}
		$subject = sprintf( '[%s] 藍新收到一筆未自動入帳的付款，請到藍新後台核對', self::plain( (string) get_option( 'blogname', '' ) ) );
		$body    = implode( "\n", [
			'藍新通知本站有一筆付款成功，但系統沒有把它入帳。',
			'',
			'商店訂單編號：' . self::plain( $number ),
			'訂單 ID：' . ( $order_id > 0 ? (string) $order_id : '—' ),
			self::plain( $observation ),
			'',
			$handling,
		] );

		return (bool) wp_mail( $to, $subject, $body );
	}

	/** 給店家的處理說明：舊付款嘗試依訂單是否已付款分成「重複付款請退款」與「沒有入帳也沒有恢復訂單」。 */
	private static function handling( string $reason, ?object $order ): string {
		if ( self::REASON_RETIRED === $reason ) {
			$status = is_object( $order ) && is_string( $order->status ?? null ) ? $order->status : '';
			$paid   = class_exists( YSOrderStatusSets::class ) && method_exists( YSOrderStatusSets::class, 'is_paid' )
				&& YSOrderStatusSets::is_paid( $status );
			return $paid
				? '這筆付款屬於這張訂單先前的藍新付款嘗試（顧客之後重新付款過），訂單已由目前的付款完成，這筆可能是重複付款。系統沒有自動入帳，也沒有改動訂單；請到藍新後台核對這筆交易並退款。'
				: '這筆付款屬於這張訂單先前的藍新付款嘗試（顧客之後重新付款過）。系統沒有自動入帳，也沒有改動或恢復訂單；請到藍新後台核對這筆交易，再決定補單、退款或其他處理。';
		}

		return '這個商店訂單編號已不是這張訂單目前或先前的藍新付款嘗試，但藍新回報已付款。系統沒有自動入帳，也沒有改動訂單；請到藍新後台核對這筆交易，再決定補單、退款或其他處理。';
	}

	private static function store_email(): string {
		$fallback = (string) get_option( 'admin_email', '' );
		if ( class_exists( YSEcommerce::class ) && method_exists( YSEcommerce::class, 'get_instance' ) ) {
			$configured = YSEcommerce::get_instance()->get_setting( 'admin_email', $fallback );
			if ( is_string( $configured ) && '' !== trim( $configured ) ) {
				return trim( $configured );
			}
		}
		return trim( $fallback );
	}

	/** 純文字信件用：拿掉控制字元（含換行），避免標題或內文被拆行。 */
	private static function plain( string $text ): string {
		return (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text );
	}
}
