<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

use YangSheep\Ecommerce\Admin\YSOrderAdmin;
use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Order\YSOrderStatusSets;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService;
use YangSheep\Ecommerce\Utils\YSLogger;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayPaymentAttempt::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayPaymentAttempt.php';
}
if ( ! class_exists( YSNewebpayPayCode::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayPayCode.php';
}
if ( ! class_exists( YSNewebpayHttp::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayHttp.php';
}
if ( ! class_exists( YSNewebpayStoreNotice::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayStoreNotice.php';
}
if ( ! class_exists( YSNewebpaySupersededCredit::class, false ) ) {
	require_once __DIR__ . '/YSNewebpaySupersededCredit.php';
}
if ( ! class_exists( YSNewebpayLatePaid::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayLatePaid.php';
}

/**
 * 藍新回呼（Notify／Return）落帳。每個結果都帶 `ack`：這份回呼的處理結果是否已有落盤證據。
 * 控制器只在 ack 為 true 時回 200；否則回非 200 讓藍新重送（控制器不設重放鍵，重送會真的重跑）。
 *
 *   - 有證據：Core 已入帳或已是目標狀態（success）、非付款回呼被 Core 業務拒絕、對得到單但無法入帳的已付款已記進
 *     訂單事件（Core 拒收、號碼不是這張單的嘗試，後者連同「已通知」認領）、舊嘗試的已付款已記進遲到付款帳本、非付款的舊或不認得回呼。
 *   - 沒有證據：Core lost／error／缺 outcome、讀不到單、帳本、訂單事件、「已通知」認領或給 YS CART 的紀錄寫入失敗。
 *   - 對不到任何單的已付款（handle_unmatched）：回 not_found，控制器回 404 讓藍新重送。
 *
 * 交給 Core 之前不寫訂單的任何欄位（1.1.0 起）：這份通知的付款明細鍵與門市、物流單號欄只在 Core 接受時寫。
 * 被拒收或付款嘗試已換的通知，外掛不在訂單上寫這份通知的任何欄位；Core 沒有證實（lost、error）時外掛也不補寫（見 handle()）。
 *
 * 店家信：舊嘗試與不認得號碼的已付款（重複付款、關單後繳舊號碼），在付款明細認領「已通知」，認領到的這一份才請 YS CART 寄
 * （3.0.5 起），YS CART 沒有這個入口時寄外掛自己的（YSNewebpayStoreNotice），同一筆恰好一封。Core 拒收的由 YS CART 寄：
 * 已結束訂單的收款它自己寄；訂單還在等付款的（例如金額不符），這裡留紀錄後請它寄。寄不出不影響 ack。
 *
 * 舊嘗試的已付款（1.1.2 起）：YS CART 3.0.6 有 credit_superseded_payment() 時，訂單還在等付款或已關單的，
 * 先交 YS CART 入帳（YSNewebpaySupersededCredit）；其他照上面記帳本、訂單事件與店家信。
 *
 * 沒有入帳的已付款（1.1.3 起）寄信前先留一筆 YS CART 讀得到的紀錄（YSNewebpayLatePaid），YS CART 才不會再開放顧客重新付款；
 * YS CART 自己已留紀錄並寄信的不重複留。
 */
final class YSNewebpayWebhookHandler {
	private const OFFLINE_PAYMENT_TYPES = [ 'VACC', 'CVS', 'BARCODE' ];
	/** 取號類的付款方式：顧客先拿到帳號、代碼或條碼，之後才繳費。 */
	private const OFFLINE_GATEWAYS      = [ 'ys_ec_newebpay_atm', 'ys_ec_newebpay_cvs', 'ys_ec_newebpay_barcode' ];
	/** 藍新「已存在相同的商店訂單編號」（手冊 NDNF-1.1.9 第 5 章錯誤代碼表，p.78）。 */
	private const STATUS_DUPLICATE_ORDER_NO = 'MPG03008';
	private const META_TRADE_NO         = '_ys_newebpay_trade_no';
	private const META_LAST_STATUS      = '_ys_newebpay_last_status';
	private const META_LAST_ACTION      = '_ys_newebpay_last_action';
	private const META_COMPLETED_TRADE  = '_ys_newebpay_completed_trade_no';
	private const CAS_WRITTEN           = 'written';
	private const CAS_ABORTED           = 'aborted';
	private const CAS_FAILED            = 'failed';
	/** Core lifecycle 守衛回否時的 outcome（YSPaymentLifecycleService::OUTCOME_STALE）。 */
	private const LIFECYCLE_STALE       = 'stale';
	/** Core lifecycle 這一次真的改了訂單狀態（OUTCOME_APPLIED）；idempotent＝本來就是目標狀態。 */
	private const LIFECYCLE_APPLIED     = 'applied';
	/** Core lifecycle 業務拒絕的 outcome（OUTCOME_REJECTED：金額不符、禁止的狀態轉換、訂單不存在）。 */
	private const LIFECYCLE_REJECTED    = 'rejected';

	/**
	 * @return array{success:bool,ack:bool,action:string,mapped:string,message:string}
	 */
	public static function handle( int $order_id, array $payload, string $source = 'webhook_newebpay_notify' ): array {
		$order = YSOrder::find( $order_id );
		if ( ! $order ) {
			// 呼叫端已找到這張單才會進來；這裡讀不到只可能是查詢失敗或單剛被刪，都不是已處理。
			return [
				'success' => false,
				'ack'     => false,
				'action'  => 'missing_order',
				'mapped'  => 'unknown',
				'message' => 'Order not found.',
			];
		}

		$status            = strtoupper( (string) ( $payload['Status'] ?? '' ) );
		$merchant_order_no = YSNewebpayClient::extract_result_value( $payload, 'MerchantOrderNo' );
		$trade_no          = YSNewebpayClient::extract_result_value( $payload, 'TradeNo' );
		$payment_type      = strtoupper( YSNewebpayClient::extract_result_value( $payload, 'PaymentType' ) );
		$pay_time          = YSNewebpayClient::extract_result_value( $payload, 'PayTime' );
		$trade_status      = YSNewebpayClient::extract_result_value( $payload, 'TradeStatus' );
		$mapped            = self::map_status( $payload );
		$legacy_action_key = implode( '|', [
			$status,
			YSNewebpayClient::extract_result_value( $payload, 'TradeStatus', $status ),
			$trade_no,
			$pay_time,
		] );
		if ( 'pending_offline' === $mapped && 1 === preg_match( '/[^0\s:\/.-]/', $pay_time ) ) {
			// 有寫付款時間但讀不出日期：不當成已付款，留一筆日誌讓店家到藍新後台核對。
			YSLogger::warning( 'newebpay', '付款時間讀不懂，這份通知照取號處理，沒有入帳', [
				'order_id'          => $order_id,
				'merchant_order_no' => $merchant_order_no,
				'pay_time'          => mb_substr( $pay_time, 0, 40 ),
				'source'            => $source,
			] );
		}
		$offline_success = 'failed' !== $mapped && in_array( $payment_type, self::OFFLINE_PAYMENT_TYPES, true );
		// 同筆離線交易的取號和收款各自去重；兩入口的收款字樣或付款時間可不同。
		$action_key = $offline_success
			? self::offline_action_key( $mapped, $trade_no, $legacy_action_key )
			: $legacy_action_key;

		$existing_detail = json_decode( (string) ( $order->payment_detail ?? '{}' ), true );
		if ( ! is_array( $existing_detail ) ) {
			$existing_detail = [];
		}

		// 先判斷號碼屬於哪一次付款嘗試（只看付款嘗試身分，不看時間）。
		// 不是目前嘗試的回呼不碰目前嘗試的任何鍵、欄位與狀態。
		$ownership = YSNewebpayPaymentAttempt::classify( $order_id, $order, $existing_detail, $merchant_order_no );
		if ( YSNewebpayPaymentAttempt::CURRENT !== $ownership ) {
			return self::handle_not_current( $ownership, $order_id, $payload, $mapped, $merchant_order_no, $trade_no, $source );
		}

		if ( 'failed' === $mapped && self::code_still_payable( $order, $existing_detail, $status ) ) {
			YSLogger::info( 'newebpay', '這次付款已經取號，之後的失敗回傳不改訂單；繳費帳號或代碼仍可使用', [
				'order_id'          => $order_id,
				'merchant_order_no' => $merchant_order_no,
				'status'            => $status,
				'order_status'      => (string) ( $order->status ?? '' ),
				'source'            => $source,
			] );
			return [
				'success' => true,
				'ack'     => true,
				'action'  => 'issued_code_kept',
				'mapped'  => $mapped,
				'message' => 'A payment code was already issued for this attempt.',
			];
		}

		// 已處理標記只在 Core 證實之後才寫（見下方 Core 成功後的補寫）。已付款另要「同筆已完成」，
		// 或舊版（標記先於入帳寫入）留下的相符標記加上訂單已在付款後狀態，才當成重送。
		$stored_action = (string) ( $existing_detail[ self::META_LAST_ACTION ] ?? '' );
		$completed     = '' !== $trade_no && $trade_no === ( $existing_detail[ self::META_COMPLETED_TRADE ] ?? null );
		if (
			(string) ( $existing_detail[ self::META_TRADE_NO ] ?? '' ) === $trade_no
			&& ( $offline_success
				? self::offline_action_matches( $order, $existing_detail, $mapped, $payment_type, $trade_no, $stored_action, $action_key, $legacy_action_key )
				: ( 'paid' === $mapped
					? $completed || ( $stored_action === $action_key && self::order_is_paid( $order ) )
					: $stored_action === $action_key ) )
		) {
			return [
				'success' => true,
				'ack'     => true,
				'action'  => 'idempotent_noop',
				'mapped'  => 'noop',
				'message' => 'Already processed.',
			];
		}

		$gateway_id = (string) ( $order->gateway_id ?? '' );
		$detail    = self::build_detail_dto( $payload, $gateway_id );

		$store_detail = self::extract_store_detail( $payload );

		// 1.1.0 起交給 Core 之前不寫訂單的任何欄位。被 YS CART 拒收（金額不符、訂單已結束、禁止的轉換）或
		// 付款嘗試已換（Core 守衛擋下）的通知，外掛不在訂單上寫這份通知的任何欄位；Core 沒有證實（lost、error）時外掛也不補寫。
		// 拒收的事實記在訂單事件與 log。
		// 這份通知要記的付款明細鍵與門市、物流單號欄（notice_detail_fields()、notice_columns()）規則同付款號碼欄：
		//   - 預期 Core 會轉狀態：交給 Core 在同一句 UPDATE 寫（YSPaymentLifecycleService 的 detail_patch 與 columns），
		//     Core 接受才寫、拒收什麼都不寫；Core 改狀態後同步觸發的狀態 hook（例如自動建物流單讀 cvs_store_id）讀得到門市欄。
		//   - 訂單本來就是目標狀態（Core 冪等）：不交給 Core，Core 證實後在已處理標記那一句只補空白的鍵與欄，不蓋掉先前那份通知記下的值。
		$notice_fields  = self::notice_detail_fields( $trade_no, $status, $merchant_order_no, $payment_type, $payload, $store_detail );
		$notice_columns = self::notice_columns( $store_detail );
		$hand_to_core   = ! self::already_in_target_status( $order, $mapped );
		$core_options   = $hand_to_core
			? [
				'detail_patch' => static fn( array $fresh_detail ): array => self::apply_notice_fields( $fresh_detail, $notice_fields, false ),
				'columns'      => $notice_columns,
			]
			: [];
		// 守衛＝在 Core 寫入當下讀到的最新明細與訂單列上，號碼仍是目前嘗試。三個 lifecycle 與 Core 證實後的已處理標記共用。
		$attempt_guard = YSNewebpayPaymentAttempt::guard( $order_id, $merchant_order_no );

		$result = [
			'success' => true,
			'ack'     => false,
			'action'  => 'no_transition',
			'mapped'  => $mapped,
			'message' => 'Processed.',
		];

		$transition = null;
		if ( 'paid' === $mapped ) {
			// v2.x 安全：若 payload 取不到 Amt，paid_amount 缺席 → 核心金額守衛 fail-open
			// （不核對金額）。明確記 warning 供營運稽核（仍依藍新成功通知推進，留下軌跡）。
			if ( null === self::extract_paid_amount( $payload ) ) {
				YSLogger::warning(
					'newebpay',
					'付款成功但 payload 缺 Amt，金額守衛無法核對',
					[
						'order_id'    => $order_id,
						'trade_no'    => $trade_no,
						'order_total' => (float) ( $order->total ?? 0 ),
					]
				);
			}
			$transition = YSPaymentLifecycleService::mark_paid( $order_id, $detail, $source, $attempt_guard, $core_options );
			$result['action']  = ! empty( $transition['success'] ) ? 'mark_paid' : 'mark_paid_rejected';
			$result['message'] = (string) ( $transition['message'] ?? '' );
		} elseif ( 'pending_offline' === $mapped ) {
			$transition = YSPaymentLifecycleService::mark_pending_offline( $order_id, $detail, $source . '_pending', $attempt_guard, $core_options );
			$result['action']  = ! empty( $transition['success'] ) ? 'mark_pending_offline' : 'mark_pending_offline_rejected';
			$result['message'] = (string) ( $transition['message'] ?? '' );
		} elseif ( 'failed' === $mapped ) {
			$transition = YSPaymentLifecycleService::mark_failed(
				$order_id,
				$detail->add_note( self::failure_note( $payload ), 'warning' ),
				$source,
				'failed',
				$attempt_guard,
				$core_options
			);
			$result['action']  = ! empty( $transition['success'] ) ? 'mark_failed' : 'mark_failed_rejected';
			$result['message'] = (string) ( $transition['message'] ?? '' );
		}

		$outcome = is_array( $transition ) && is_string( $transition['outcome'] ?? null ) ? $transition['outcome'] : '';
		if ( self::LIFECYCLE_STALE === $outcome ) {
			// 讀到單之後、Core 轉狀態之前付款嘗試換了（例如顧客重付）：Core 守衛擋下，這筆回呼已屬於舊嘗試，Core 什麼都沒寫。
			// 照最新的那一列重新分流（舊嘗試的已付款記進遲到付款帳本），不發狀態變更 action。
			return self::reroute_after_attempt_change( $order_id, $payload, $mapped, $merchant_order_no, $trade_no, $source );
		}

		// 付款狀態變更 action 只在 Core 這一次真的改了狀態（applied）時發一次。未證實（lost、error、缺 outcome）、
		// 重送（Core 冪等）與 Core 拒絕（已付款記在訂單事件、非付款沒有款項）都不發。
		$status_changed = false;
		if ( is_array( $transition ) && true === ( $transition['success'] ?? null ) ) {
			// Core 已入帳或本來就是目標狀態：Core 的訂單狀態就是證據。之後才補寫已處理標記（已付款連同「同筆已完成」）；
			// 補寫失敗只記 warning、不改回非 200——重送會再走 Core 冪等，期間付款嘗試若已換，重送反而會被誤記成遲到款。
			// 付款號碼欄（gateway_trade_no）跟標記同一句寫：Core 這一次轉了狀態（applied）就記這份通知的交易編號；
			// Core 冪等時只補還沒換成交易編號的欄位（空白，或仍是綁定時寫的商店訂單編號），不蓋掉已記的交易編號。
			// Core 的付款後效果（寄信、外部 hook）在請求結束才交付（YSPaidEffectsShutdownBatch），讀到的是這裡補寫後的欄位。
			// 這份通知的明細鍵與門市欄：交給 Core 的已由 Core 寫好；沒交給 Core 的（預期冪等）在這一句寫，
			// Core 這一次其實轉了狀態（預期之外的競態）就覆寫，冪等就只補空白——規則同付款號碼欄。
			$fill_mode    = $hand_to_core ? null : self::LIFECYCLE_APPLIED !== $outcome;
			$trade_column = static function ( object $fresh_row ) use ( $trade_no, $outcome, $merchant_order_no, $fill_mode, $notice_columns ): array {
				$columns = [];
				if ( null !== $fill_mode ) {
					foreach ( $notice_columns as $column => $value ) {
						if ( ! $fill_mode || '' === (string) ( $fresh_row->{$column} ?? '' ) ) {
							$columns[ $column ] = $value;
						}
					}
				}
				if ( '' === $trade_no ) {
					return $columns;
				}
				$stored = (string) ( $fresh_row->gateway_trade_no ?? '' );
				if ( self::LIFECYCLE_APPLIED === $outcome || '' === $stored || $stored === $merchant_order_no ) {
					$columns['gateway_trade_no'] = $trade_no;
				}
				return $columns;
			};
			$marked = self::cas_update_payment_detail(
				$order_id,
				static function ( array $fresh_detail, ?object $fresh_row = null ) use ( $attempt_guard, $trade_no, $action_key, $mapped, $fill_mode, $notice_fields ): ?array {
					if ( ! $attempt_guard( $fresh_detail, $fresh_row ) ) {
						return null;
					}
					if ( null !== $fill_mode ) {
						$fresh_detail = self::apply_notice_fields( $fresh_detail, $notice_fields, $fill_mode );
					}
					// 訂單記的交易編號不是這一份（只補空白時不蓋掉先前那份）：整句不寫，不替這份通知寫已處理標記與付款號碼。
					if ( $trade_no !== ( $fresh_detail[ self::META_TRADE_NO ] ?? null ) ) {
						return null;
					}
					$fresh_detail[ self::META_LAST_ACTION ] = $action_key;
					if ( 'paid' === $mapped && '' !== $trade_no ) {
						$fresh_detail[ self::META_COMPLETED_TRADE ] = $trade_no;
					}
					return $fresh_detail;
				},
				$trade_column
			);
			if ( self::CAS_WRITTEN !== $marked ) {
				YSLogger::warning( 'newebpay', '藍新回呼已由 YS CART 證實，但已處理標記未寫入；重送會再交 YS CART 冪等處理', [
					'order_id' => $order_id,
					'trade_no' => $trade_no,
					'cas'      => $marked,
				] );
			}
			$result['ack']  = true;
			$status_changed = self::LIFECYCLE_APPLIED === $outcome;
		} elseif ( self::LIFECYCLE_REJECTED === $outcome ) {
			if ( 'paid' === $mapped ) {
				// 藍新說已付款、YS CART 拒絕入帳（例如金額不符或訂單已結束）：在訂單上寫一筆訂單事件＋CRITICAL，寫成才算已處理。
				// 已結束訂單的收款由 YS CART 自己留紀錄、寄「已結束的訂單收到付款」；訂單還在等付款的（例如付款頁打開後店家改了金額），
				// 另留 YS CART 讀得到的紀錄並請它寄店家信。不發付款狀態變更 action（訂單狀態沒有變）。
				$result['ack'] = self::record_unapplied_paid( 'rejected', $order_id, $payload, $merchant_order_no, $trade_no, $source )
					&& YSNewebpayLatePaid::record_rejected(
						$order_id,
						(string) ( $transition['from'] ?? $order->status ?? '' ),
						$merchant_order_no,
						$trade_no,
						self::entry_key( $payload, $trade_no ),
						self::extract_paid_amount( $payload )
					);
			} else {
				// 失敗與取號被拒：沒有款項，重送也只會再被拒。
				$result['ack'] = true;
			}
		} else {
			// lost、error 或缺 outcome：Core 沒有證實，讓藍新重送。
			YSLogger::warning( 'newebpay', '藍新回呼未由 YS CART 證實，回非 200 讓藍新重送', [
				'order_id' => $order_id,
				'trade_no' => $trade_no,
				'mapped'   => $mapped,
				'outcome'  => $outcome,
			] );
		}

		if ( $status_changed ) {
			do_action( 'ys_newebpay_payment_status_changed', $order_id, $payload, $result['action'], $mapped );
		}

		YSLogger::info(
			'newebpay',
			'Callback processed',
			[
				'order_id'          => $order_id,
				'merchant_order_no' => $merchant_order_no,
				'trade_no'          => $trade_no,
				'status'            => $status,
				'mapped'            => $mapped,
				'action'            => $result['action'],
			]
		);

		return $result;
	}

	/**
	 * 處理途中付款嘗試換了（Core lifecycle 的守衛擋下、回 stale）：重讀訂單、重判歸屬再分流。
	 * 重讀後仍判成目前嘗試代表守衛與歸屬判斷對不上，當不認得處理（不轉狀態、記 error log）。
	 *
	 * @return array{success:bool,ack:bool,action:string,mapped:string,message:string}
	 */
	private static function reroute_after_attempt_change(
		int $order_id,
		array $payload,
		string $mapped,
		string $merchant_order_no,
		string $trade_no,
		string $source
	): array {
		$latest = YSOrder::find( $order_id );
		if ( ! $latest ) {
			// 重讀不到單：不知道現在歸屬，不當成已處理，讓藍新重送。
			return [
				'success' => false,
				'ack'     => false,
				'action'  => 'missing_order',
				'mapped'  => $mapped,
				'message' => 'Order not found.',
			];
		}
		$latest_detail = json_decode( (string) ( $latest->payment_detail ?? '{}' ), true );
		$ownership     = YSNewebpayPaymentAttempt::classify( $order_id, $latest, is_array( $latest_detail ) ? $latest_detail : [], $merchant_order_no );
		if ( YSNewebpayPaymentAttempt::CURRENT === $ownership ) {
			$ownership = YSNewebpayPaymentAttempt::UNKNOWN;
		}

		return self::handle_not_current( $ownership, $order_id, $payload, $mapped, $merchant_order_no, $trade_no, $source );
	}

	/**
	 * 號碼不是目前嘗試：舊嘗試的已付款先交 YS CART 入帳（YSNewebpaySupersededCredit：訂單還在等付款或已關單，關單前有沒有收過款由 YS CART 分辨；
	 * 入帳成已付款時發一次狀態變更 action）。沒有交或 YS CART 不收的，記進遲到付款帳本與訂單事件（不轉狀態、不碰目前嘗試），
	 * 再留一筆 YS CART 讀得到的紀錄，第一次落帳時寄恰好一封店家信（YS CART 已寄店家信的不另寄）；
	 * 舊嘗試的其他回呼只留 log；不認得的號碼記 error log，已付款另記訂單事件＋CRITICAL，並認領「已通知」後寄恰好一封店家信。
	 * 這些都不呼叫 lifecycle、不發狀態變更 action。
	 *
	 * @return array{success:bool,ack:bool,action:string,mapped:string,message:string}
	 */
	private static function handle_not_current(
		string $ownership,
		int $order_id,
		array $payload,
		string $mapped,
		string $merchant_order_no,
		string $trade_no,
		string $source
	): array {
		$status = strtoupper( (string) ( $payload['Status'] ?? '' ) );

		if ( YSNewebpayPaymentAttempt::RETIRED !== $ownership ) {
			YSLogger::error( 'newebpay', '藍新回呼的商店訂單編號不是這張訂單目前或先前的付款嘗試，未處理', [
				'order_id'          => $order_id,
				'merchant_order_no' => $merchant_order_no,
				'trade_no'          => $trade_no,
				'status'            => $status,
				'mapped'            => $mapped,
				'source'            => $source,
			] );
			$ack = true;
			if ( 'paid' === $mapped ) {
				// 已付款但號碼不是這張單的嘗試（例如處理途中付款嘗試換了）：在訂單上寫一筆訂單事件＋CRITICAL，不入帳到目前嘗試；寫成才算已處理。
				$ack = self::record_unapplied_paid( 'unknown_attempt', $order_id, $payload, $merchant_order_no, $trade_no, $source );
			}
			return [
				'success' => false,
				'ack'     => $ack,
				'action'  => 'unknown_attempt',
				'mapped'  => $mapped,
				'message' => 'Merchant order number does not belong to this order.',
			];
		}

		if ( 'paid' !== $mapped ) {
			YSLogger::info( 'newebpay', '藍新先前付款嘗試的回呼（未付款），不影響目前付款嘗試', [
				'order_id'          => $order_id,
				'merchant_order_no' => $merchant_order_no,
				'trade_no'          => $trade_no,
				'status'            => $status,
				'mapped'            => $mapped,
				'source'            => $source,
			] );
			return [
				'success' => true,
				'ack'     => true,
				'action'  => 'retired_attempt_ignored',
				'mapped'  => $mapped,
				'message' => 'Callback belongs to a previous payment attempt.',
			];
		}

		// 先交 YS CART 入帳（訂單還在等付款或已關單）；沒有交或 YS CART 不收的照下面原本的做法。
		$credit = YSNewebpaySupersededCredit::settle(
			$order_id,
			$payload,
			$merchant_order_no,
			$trade_no,
			static fn ( string $gateway_id ): YSPaymentDetailDTO => self::build_detail_dto( $payload, $gateway_id )
		);
		if ( YSNewebpaySupersededCredit::HANDLED === $credit['decision'] ) {
			if ( $credit['ack'] ) {
				self::keep_pay_store( $order_id, $merchant_order_no, $payload );
			}
			if ( YSNewebpaySupersededCredit::ACTION_CREDITED === $credit['action'] ) {
				do_action( 'ys_newebpay_payment_status_changed', $order_id, $payload, $credit['action'], $mapped );
			}
			return [
				'success' => $credit['ack'],
				'ack'     => $credit['ack'],
				'action'  => $credit['action'],
				'mapped'  => $mapped,
				'message' => $credit['ack']
					? 'Payment for a previous attempt settled by YS CART.'
					: 'Payment for a previous attempt was not confirmed by YS CART.',
			];
		}
		// YS CART 已寄店家信（關單前已收過款、已關單而金額不符）時，帳本與訂單事件照記，不另寄藍新店家信。
		$notify_store = YSNewebpaySupersededCredit::RECORD === $credit['decision'];

		$content   = (string) wp_json_encode( $payload );
		$entry_key = self::entry_key( $payload, $trade_no );
		$pay_store = self::extract_pay_store( $payload );
		$outcome   = YSNewebpayPaymentAttempt::record_late_settlement(
			$order_id,
			$merchant_order_no,
			$entry_key,
			[
				'trade_no'       => $trade_no,
				'amount'         => self::extract_paid_amount( $payload ),
				'payment_type'   => strtoupper( YSNewebpayClient::extract_result_value( $payload, 'PaymentType' ) ),
				'status'         => $status,
				'trade_status'   => YSNewebpayClient::extract_result_value( $payload, 'TradeStatus' ),
				'pay_time'       => YSNewebpayClient::extract_result_value( $payload, 'PayTime' ),
				'source'         => $source,
				'content_sha256' => hash( 'sha256', $content ),
				'recorded_at'    => current_time( 'mysql' ),
			] + ( [] === $pay_store ? [] : [ 'pay_store' => $pay_store ] )
		);

		if ( 'not_retired' === $outcome ) {
			// 帳本寫入時在同一列上重判，已不是這張單的舊嘗試：當不認得的已付款處理（訂單事件＋CRITICAL，寫成才算已處理）。
			YSLogger::error( 'newebpay', '藍新先前付款嘗試收到付款，但寫入時已無法確認歸屬，改記訂單事件', [
				'order_id'          => $order_id,
				'merchant_order_no' => $merchant_order_no,
				'trade_no'          => $trade_no,
				'source'            => $source,
			] );
			$ack = self::record_unapplied_paid( 'unknown_attempt', $order_id, $payload, $merchant_order_no, $trade_no, $source );
		} else {
			// 帳本在訂單明細裡（record_late_settlement 另寫訂單事件與 error log）：帳本已在（這一份新記或先前已記）就算已處理；
			// 寫入失敗回未處理，讓藍新重送把帳本補上。
			// 店家信（重複付款請退款、關單後繳舊號碼請核對）另在付款明細認領「已通知」，認領到的這一份才寄恰好一封，
			// 不看帳本這一次是不是新記：帳本其實已寫入、但讀回時同一列被別的寫入改過而回報失敗的，藍新重送時也會補寄一封。
			$ack = 'failed' !== $outcome
				&& ( ! $notify_store || self::notify_store_once(
					YSNewebpayStoreNotice::REASON_RETIRED,
					$order_id,
					YSNewebpayPaymentAttempt::late_event_key( $merchant_order_no, $entry_key ),
					$entry_key,
					$payload,
					$merchant_order_no,
					$trade_no,
					$source
				) );
		}

		return [
			'success' => in_array( $outcome, [ 'recorded', 'already_recorded' ], true ),
			'ack'     => $ack,
			'action'  => 'late_settlement_' . $outcome,
			'mapped'  => $mapped,
			'message' => 'Payment for a previous attempt recorded on the order for manual review.',
		];
	}

	/**
	 * 控制器乾淨查無的回呼（號碼不是任何一張單目前或先前的藍新嘗試）：
	 * - 已付款：記一筆 CRITICAL（已驗章的商店訂單編號、藍新交易編號、金額、付款方式，拆得出才記訂單 ID；不記卡號、原文與金鑰），
	 *   回 not_found，控制器回 404 讓藍新重送。不入帳、不寫任何紀錄到站台。
	 * - 未付款（取號、失敗）：沒有款項，記 warning 後回已處理（200）。
	 *
	 * @param int $order_id_hint YS 格式號碼裡的訂單 ID（可能不存在）；其他格式給 0。
	 * @return array{success:bool,ack:bool,action:string,mapped:string,message:string,not_found?:bool}
	 */
	public static function handle_unmatched( array $payload, int $order_id_hint, string $source ): array {
		$status = strtoupper( (string) ( $payload['Status'] ?? '' ) );
		$mapped = self::map_status( $payload );
		$context = [
			'merchant_order_no' => YSNewebpayClient::extract_result_value( $payload, 'MerchantOrderNo' ),
			'trade_no'          => YSNewebpayClient::extract_result_value( $payload, 'TradeNo' ),
			'status'            => $status,
			'mapped'            => $mapped,
			'source'            => $source,
		];
		if ( 'paid' !== $mapped ) {
			YSLogger::warning( 'newebpay', 'Notify order not found', $context );
			return [
				'success' => false,
				'ack'     => true,
				'action'  => 'unmatched_ignored',
				'mapped'  => $mapped,
				'message' => 'No matching payment attempt; nothing to collect.',
			];
		}

		$context['amount']       = self::extract_paid_amount( $payload );
		$context['payment_type'] = strtoupper( YSNewebpayClient::extract_result_value( $payload, 'PaymentType' ) );
		if ( $order_id_hint > 0 ) {
			$context['order_id'] = $order_id_hint;
		}
		YSLogger::error( 'newebpay', 'CRITICAL: 藍新已付款通知對不到任何付款嘗試（Notify order not found），未入帳，回 404 讓藍新重送', $context );

		return [
			'success'   => false,
			'ack'       => false,
			'not_found' => true,
			'action'    => 'not_found_paid',
			'mapped'    => $mapped,
			'message'   => 'Paid callback without a matching payment attempt.',
		];
	}

	/**
	 * 對得到單、但沒有入帳的已付款（Core 拒收，或號碼不是這張單目前或先前的嘗試）：在訂單上寫一筆訂單事件，並記 CRITICAL。
	 * 紀錄留在訂單上，不另設站台層清單。
	 *
	 * 店家信：
	 *   - Core 拒收（'rejected'）這裡不寄。只有目前嘗試會走到 Core，已結束訂單的收款由 YS CART 自己寄「已結束的訂單收到付款」；
	 *     訂單還在等付款的，呼叫端留紀錄後請 YS CART 寄（YSNewebpayLatePaid::record_rejected()）。
	 *   - 號碼不是這張單的嘗試（'unknown_attempt'）但確實收到錢：事件寫成後交給 notify_store_once() 留 YS CART 讀得到的紀錄、
	 *     認領「已通知」，認領到才寄恰好一封；紀錄或認領寫不進去回 false（還沒寄，重送安全）。寄不出只記 warning，不影響回傳。
	 *
	 * 事件以 YSNewebpayPaymentAttempt::unapplied_event_key()（商店訂單編號與交易編號；交易編號空時改用回呼內容雜湊）去重，
	 * 同一筆重送不會重複；「已通知」認領用同一把鍵。超商代碼的繳費門市記在事件的 meta，寄信的那一種也留在認領裡。
	 * 回傳紀錄是否已在訂單上（新寫或先前已寫）；寫不進去回 false，呼叫端據此回非 200 讓藍新重送。
	 *
	 * @param string $reason 'rejected'（Core 拒收）｜'unknown_attempt'（號碼不是這張單的嘗試）
	 */
	private static function record_unapplied_paid(
		string $reason,
		int $order_id,
		array $payload,
		string $merchant_order_no,
		string $trade_no,
		string $source
	): bool {
		$amount       = self::extract_paid_amount( $payload );
		$payment_type = strtoupper( YSNewebpayClient::extract_result_value( $payload, 'PaymentType' ) );
		$entry_key    = self::entry_key( $payload, $trade_no );
		$event_key    = YSNewebpayPaymentAttempt::unapplied_event_key( $merchant_order_no, $entry_key );
		$pay_store    = self::extract_pay_store( $payload );
		$message      = sprintf(
			'rejected' === $reason
				? '藍新回報商店訂單編號 %1$s 已付款（藍新交易編號：%2$s，金額：%3$s），但 YS CART 拒絕入帳（例如金額不符或訂單已結束）。系統未自動入帳，請到藍新後台核對後人工處理。'
				: '藍新回報商店訂單編號 %1$s 已付款（藍新交易編號：%2$s，金額：%3$s），但這個編號不是此訂單目前或先前的付款嘗試。系統未自動入帳，請到藍新後台核對後人工處理。',
			'' !== $merchant_order_no ? $merchant_order_no : '—',
			'' !== $trade_no ? $trade_no : '—',
			null === $amount ? '—' : (string) $amount
		);

		$written = false;
		try {
			if ( is_callable( [ YSOrderAdmin::class, 'log_order_event_once' ] ) ) {
				$written = true === YSOrderAdmin::log_order_event_once(
					$order_id,
					'newebpay_unapplied_paid',
					$event_key,
					[
						'message'  => $message,
						'actor'    => 'system',
						'actor_id' => 0,
						'meta'     => [
							'merchant_order_no' => $merchant_order_no,
							'trade_no'          => $trade_no,
							'amount'            => $amount,
							'payment_type'      => $payment_type,
							'reason'            => $reason,
							'source'            => $source,
						] + ( [] === $pay_store ? [] : [ 'pay_store' => $pay_store ] ),
					]
				);
			}
		} catch ( \Throwable $error ) {
			unset( $error );
			$written = false;
		}

		YSLogger::error( 'newebpay', $written
			? 'CRITICAL: 藍新已付款但未入帳，已記在訂單事件；請到藍新後台核對後人工處理'
			: 'CRITICAL: 藍新已付款但未入帳，訂單事件寫入失敗；回非 200 讓藍新重送', [
			'order_id'          => $order_id,
			'merchant_order_no' => $merchant_order_no,
			'trade_no'          => $trade_no,
			'amount'            => $amount,
			'payment_type'      => $payment_type,
			'reason'            => $reason,
			'source'            => $source,
			'event_written'     => $written,
		] );

		if ( ! $written || 'unknown_attempt' !== $reason ) {
			return $written;
		}

		return self::notify_store_once(
			YSNewebpayStoreNotice::REASON_UNKNOWN,
			$order_id,
			$event_key,
			$entry_key,
			$payload,
			$merchant_order_no,
			$trade_no,
			$source,
			[] === $pay_store ? [] : [ 'pay_store' => $pay_store ]
		);
	}

	/** 這筆付款的識別：藍新交易編號；空白時改用回呼內容的雜湊。 */
	private static function entry_key( array $payload, string $trade_no ): string {
		return '' !== $trade_no ? $trade_no : 'sha256:' . hash( 'sha256', (string) wp_json_encode( $payload ) );
	}

	/**
	 * 事件已寫在訂單上、但沒有入帳的已付款：先留 YS CART 讀得到的紀錄，再在付款明細認領「已通知」（鍵＝這筆付款的訂單事件冪等鍵），
	 * 這一份真的寫入認領才寄店家信，所以同一筆不論重送幾次、之後改走哪一條記錄路徑，都只寄一封。
	 * 信請 YS CART 寄：它自己記得寄過哪幾筆，訂單之後由另一筆付清時不會再寄一次；YS CART 沒有這個入口時才寄外掛自己的。
	 * 紀錄或認領寫不進去時還沒寄：記 CRITICAL、回 false，讓藍新重送再做一次。寄不出只記 warning，不影響回傳。
	 *
	 * @param string              $reason    YSNewebpayStoreNotice::REASON_RETIRED｜REASON_UNKNOWN
	 * @param string              $entry_key 這筆付款的識別（藍新交易編號；空白時是內容雜湊）
	 * @param array<string,mixed> $facts     和認領一起留在付款明細的付款事實
	 */
	private static function notify_store_once(
		string $reason,
		int $order_id,
		string $claim_key,
		string $entry_key,
		array $payload,
		string $merchant_order_no,
		string $trade_no,
		string $source,
		array $facts = []
	): bool {
		$kind = YSNewebpayStoreNotice::REASON_RETIRED === $reason ? YSNewebpayLatePaid::KIND_PREVIOUS : YSNewebpayLatePaid::KIND_UNKNOWN;
		if ( ! YSNewebpayLatePaid::record( $order_id, $merchant_order_no, $trade_no, $entry_key, self::extract_paid_amount( $payload ), $kind ) ) {
			return false;
		}
		$claim = YSNewebpayStoreNotice::claim( $order_id, $claim_key, YSNewebpayPaymentAttempt::notice_keys( $merchant_order_no, $entry_key ), $facts );
		if ( YSNewebpayStoreNotice::CLAIM_FAILED === $claim ) {
			YSLogger::error( 'newebpay', 'CRITICAL: 藍新已付款但未入帳，紀錄已寫在訂單上，但店家通知的認領寫不進去；回非 200 讓藍新重送', [
				'order_id'          => $order_id,
				'merchant_order_no' => $merchant_order_no,
				'trade_no'          => $trade_no,
				'reason'            => $reason,
				'source'            => $source,
				'notice'            => $claim,
			] );
			return false;
		}
		if ( YSNewebpayStoreNotice::CLAIMED === $claim && ! YSNewebpayLatePaid::ask_ys_cart_to_notify( $order_id ) ) {
			YSNewebpayStoreNotice::send( $order_id, $reason, self::notice_facts( $payload, $merchant_order_no, $trade_no ) );
		}

		return true;
	}

	/**
	 * 店家信用的已驗章欄位（不含卡號、原文與金鑰）。
	 *
	 * @return array{merchant_order_no:string,trade_no:string,amount:mixed,payment_type:string,pay_time:string}
	 */
	private static function notice_facts( array $payload, string $merchant_order_no, string $trade_no ): array {
		return [
			'merchant_order_no' => $merchant_order_no,
			'trade_no'          => $trade_no,
			'amount'            => self::extract_paid_amount( $payload ),
			'payment_type'      => strtoupper( YSNewebpayClient::extract_result_value( $payload, 'PaymentType' ) ),
			'pay_time'          => YSNewebpayClient::extract_result_value( $payload, 'PayTime' ),
		];
	}

	/** 訂單是不是付款後狀態（YS CART 3.0.2 的 YSOrderStatusSets；更舊的 Core 一律回否，交 Core 冪等判斷）。 */
	private static function order_is_paid( object $order ): bool {
		return class_exists( YSOrderStatusSets::class )
			&& method_exists( YSOrderStatusSets::class, 'is_paid' )
			&& YSOrderStatusSets::is_paid( is_string( $order->status ?? null ) ? $order->status : '' );
	}

	/**
	 * 讀到的訂單是不是已在這份通知的目標狀態（Core 會走冪等分支）：已付款看處理中或付款後狀態（Core 對付款後狀態走收據重放），
	 * 取號看待繳費，失敗看失敗。只用來決定這份通知的明細鍵與門市欄交不交給 Core 寫；預判錯了也只差在覆寫或只補空白，
	 * 拒收時兩邊都不寫。
	 */
	private static function already_in_target_status( object $order, string $mapped ): bool {
		$current = is_string( $order->status ?? null ) ? $order->status : '';
		return match ( $mapped ) {
			'paid'            => 'processing' === $current || self::order_is_paid( $order ),
			'pending_offline' => 'offline_payment' === $current,
			'failed'          => 'failed' === $current,
			default           => false,
		};
	}

	/**
	 * 這份通知要記在付款明細的鍵（順序同 1.1.0 以前的前置寫入）：外掛自己的交易編號與狀態標記、藍新回傳的商店訂單編號、
	 * 付款方式、回呼時間、訊息，以及門市與出貨資料（extract_store_detail() 一定帶 provider 與 updated_at，
	 * 所以沒有門市的通知也會記 newebpay_store 與 shipping，同 1.1.0 以前）。超商代碼付款時顧客繳費的門市另記在
	 * newebpay_pay_store，不進取貨門市。Core 接受這份通知才寫（見 handle()）。
	 *
	 * @param array<string,string> $store_detail
	 * @return array<string,mixed>
	 */
	private static function notice_detail_fields( string $trade_no, string $status, string $merchant_order_no, string $payment_type, array $payload, array $store_detail ): array {
		$fields = [
			self::META_TRADE_NO    => $trade_no,
			self::META_LAST_STATUS => $status,
		];
		if ( '' !== $merchant_order_no ) {
			$fields['newebpay_merchant_order_no'] = $merchant_order_no;
		}
		$fields['newebpay_payment_type']   = $payment_type;
		$fields['newebpay_callback_at']    = current_time( 'mysql' );
		$fields['newebpay_status_message'] = (string) ( $payload['Message'] ?? '' );
		if ( ! empty( $store_detail ) ) {
			$fields['newebpay_store'] = $store_detail;
			$fields['shipping']       = self::store_detail_to_shipping( $store_detail );
		}
		$pay_store = self::extract_pay_store( $payload );
		if ( [] !== $pay_store ) {
			$fields['newebpay_pay_store'] = $pay_store;
		}
		return $fields;
	}

	/**
	 * 這份通知要寫的訂單欄：超商取貨門市與物流單號（有值才寫）。欄名是程式內常數。
	 *
	 * @param array<string,string> $store_detail
	 * @return array<string,string>
	 */
	private static function notice_columns( array $store_detail ): array {
		$columns = [];
		foreach ( [ 'cvs_store_id' => 'store_id', 'cvs_store_name' => 'store_name', 'cvs_store_addr' => 'store_address', 'tracking_number' => 'lgs_no' ] as $column => $key ) {
			if ( ! empty( $store_detail[ $key ] ) ) {
				$columns[ $column ] = (string) $store_detail[ $key ];
			}
		}
		return $columns;
	}

	/**
	 * 把這份通知的鍵套到最新明細上。覆寫＝Core 這一次轉了狀態；只補空白＝Core 冪等，已有值（不是 null、空字串、空陣列）的鍵不動，
	 * 出貨資料（shipping）只補還沒有的子鍵。
	 *
	 * @param array<string,mixed> $detail
	 * @param array<string,mixed> $fields notice_detail_fields() 的結果
	 * @return array<string,mixed>
	 */
	private static function apply_notice_fields( array $detail, array $fields, bool $fill_only ): array {
		foreach ( $fields as $key => $value ) {
			if ( 'shipping' === $key ) {
				$current            = is_array( $detail['shipping'] ?? null ) ? $detail['shipping'] : [];
				$detail['shipping'] = $fill_only ? $current + $value : array_merge( $current, $value );
				continue;
			}
			$existing = $detail[ $key ] ?? null;
			if ( $fill_only && null !== $existing && '' !== $existing && [] !== $existing ) {
				continue;
			}
			$detail[ $key ] = $value;
		}
		return $detail;
	}

	private static function offline_action_key( string $mapped, string $trade_no, string $legacy_action_key ): string {
		return 'v2|' . $mapped . '|' . ( '' !== $trade_no ? $trade_no : $legacy_action_key );
	}

	private static function offline_action_matches(
		object $order,
		array $existing_detail,
		string $mapped,
		string $payment_type,
		string $trade_no,
		string $stored_action,
		string $action_key,
		string $legacy_action_key
	): bool {
		$completed = '' !== $trade_no && (
			$trade_no === ( $existing_detail[ self::META_COMPLETED_TRADE ] ?? null )
			|| self::has_legacy_paid_evidence( $order, $existing_detail, $payment_type, $trade_no, $stored_action )
		);
		if ( 'paid' === $mapped ) {
			return $completed;
		}

		// 延遲的取號通知不得覆蓋同筆已收款的標記。
		return $completed || $stored_action === $action_key || $stored_action === $legacy_action_key;
	}

	private static function has_legacy_paid_evidence(
		object $order,
		array $detail,
		string $payment_type,
		string $trade_no,
		string $stored_action
	): bool {
		$legacy = explode( '|', $stored_action, 4 );
		// 舊版以外層 SUCCESS 補內層狀態。無付款時間的 SUCCESS 可能來自取號。
		if ( 4 !== count( $legacy ) || 'SUCCESS' !== $legacy[0] || $trade_no !== $legacy[2]
			|| ( ! YSNewebpayPayCode::is_pay_time( $legacy[3] ) && ! in_array( $legacy[1], [ '1', 'PAID' ], true ) )
		) {
			return false;
		}

		// 舊版把超商條碼也記成 cvs_code，和現在的對照不同，這裡照舊版寫死。
		[ $expected_gateway, $recorded_type ] = match ( $payment_type ) {
			'VACC'    => [ 'ys_ec_newebpay_atm', 'atm' ],
			'CVS'     => [ 'ys_ec_newebpay_cvs', 'cvs_code' ],
			'BARCODE' => [ 'ys_ec_newebpay_barcode', 'cvs_code' ],
		};
		if ( $expected_gateway !== ( $order->gateway_id ?? null )
			|| $payment_type !== ( $detail['newebpay_payment_type'] ?? null )
			|| $recorded_type !== ( $detail['payment_type'] ?? null )
			|| $trade_no !== ( $detail['trade_no'] ?? null )
			|| $trade_no !== ( $detail['gateway_trade_no'] ?? null )
		) {
			return false;
		}

		// 舊鍵先於付款寫入。須另有核心保存的同筆付款成功備註，才能略過重送。
		$core_detail = YSPaymentDetailDTO::from_legacy_array( $detail, $expected_gateway );
		$expected_note = sprintf( '付款成功 — 方式: %s, 交易編號: %s', $core_detail->get_payment_label(), $trade_no );
		$notes = $detail['notes'] ?? null;
		foreach ( is_array( $notes ) ? $notes : [] as $note ) {
			if ( is_array( $note ) && 'success' === ( $note['type'] ?? null ) && is_string( $note['note'] ?? null )
				&& $expected_note === explode( ', 授權碼: ', $note['note'], 2 )[0]
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 只看驗章解密後的內容，不看從哪個網址送來。取號完成的回傳沒有付款時間（手冊 NDNF-1.1.9 4.2.3，p.50–51），
	 * 所以取號類付款方式沒有收款證據時一律是「等候付款」，不會當成已付款。收款證據是交易狀態寫明已付款，或讀得懂的付款時間；
	 * 全零、空白、讀不懂的付款時間都不算（和付款對帳共用 YSNewebpayPayCode 的判斷）。
	 *
	 * 手冊寫取號成功的 Status 是 SUCCESS；藍新自己的 WooCommerce 外掛 1.0.12 另外寫明也可能是 CUSTOM，
	 * 有繳費帳號或代碼就是取號成功，所以 CUSTOM 帶著代碼時照取號處理，沒有代碼照舊是失敗。
	 */
	private static function map_status( array $payload ): string {
		$status       = strtoupper( (string) ( $payload['Status'] ?? '' ) );
		$payment_type = strtoupper( YSNewebpayClient::extract_result_value( $payload, 'PaymentType' ) );
		$is_offline   = in_array( $payment_type, self::OFFLINE_PAYMENT_TYPES, true );
		$is_paid      = YSNewebpayPayCode::is_trade_paid( $payload )
			|| YSNewebpayPayCode::is_pay_time( YSNewebpayClient::extract_result_value( $payload, 'PayTime' ) );

		if ( 'SUCCESS' !== $status ) {
			return 'CUSTOM' === $status && $is_offline && ! $is_paid && '' !== YSNewebpayPayCode::pay_no( $payload )
				? 'pending_offline'
				: 'failed';
		}

		return $is_offline && ! $is_paid ? 'pending_offline' : 'paid';
	}

	/**
	 * 這次付款的帳號或代碼還能繳，之後才到的失敗回傳不能把訂單改成付款失敗：
	 *   - 訂單已在等候付款，付款明細也有這次的帳號或代碼。顧客取號後按上一頁重送付款表單，藍新會用同一個商店訂單編號回失敗。
	 *   - 藍新回「已存在相同的商店訂單編號」：這個編號已經有交易，是重送被拒，不是付款失敗。本站還沒收到取號結果時也一樣，
	 *     之後由付款對帳向藍新查回來。
	 *
	 * @param array<string,mixed> $detail
	 */
	private static function code_still_payable( object $order, array $detail, string $status ): bool {
		if ( ! in_array( (string) ( $order->gateway_id ?? '' ), self::OFFLINE_GATEWAYS, true ) ) {
			return false;
		}
		$order_status = (string) ( $order->status ?? '' );

		return ( 'offline_payment' === $order_status && '' !== (string) ( $detail['pay_no'] ?? '' ) )
			|| ( self::STATUS_DUPLICATE_ORDER_NO === $status && in_array( $order_status, [ 'pending', 'offline_payment' ], true ) );
	}

	/**
	 * 訂單紀錄裡「藍新說沒有成功」的那一行：藍新給的說明與代碼，先遮罩、去掉標籤與控制字元、最多 80 字。
	 *
	 * @param array<string,mixed> $payload
	 */
	private static function failure_note( array $payload ): string {
		$clean = static fn( mixed $value, int $length ): string => is_scalar( $value )
			? mb_substr( trim( (string) preg_replace( '/[\x00-\x20\x7F]+/', ' ', strip_tags( YSNewebpayHttp::redact( (string) $value, [] ) ) ) ), 0, $length )
			: '';
		$said  = $clean( $payload['Message'] ?? '', 80 );
		$code  = $clean( $payload['Status'] ?? '', 20 );

		return '藍新通知付款沒有成功' . ( '' !== $said ? '：' . $said : '' ) . ( '' !== $code ? '（' . $code . '）' : '' ) . '。';
	}

	private static function build_detail_dto( array $payload, string $gateway_id ): YSPaymentDetailDTO {
		$payment_type = strtoupper( YSNewebpayClient::extract_result_value( $payload, 'PaymentType' ) );
		$trade_no     = YSNewebpayClient::extract_result_value( $payload, 'TradeNo' );
		$installment  = (int) YSNewebpayClient::extract_result_value( $payload, 'Inst', '0' );

		$detail = [
			'payment_type'       => self::canonical_payment_type( $payment_type, $gateway_id ),
			'trade_status'       => (string) ( $payload['Status'] ?? '' ),
			'trade_no'           => $trade_no,
			'mer_trade_no'       => YSNewebpayClient::extract_result_value( $payload, 'MerchantOrderNo' ),
			'gateway_trade_no'   => $trade_no,
			'card_4no'           => YSNewebpayClient::extract_result_value( $payload, 'Card4No' ),
			'card_6no'           => YSNewebpayClient::extract_result_value( $payload, 'Card6No' ),
			// 沒有付款成功就沒有授權碼：YS CART 的感謝頁有值就會列出來。
			'auth_code'          => 'paid' === self::map_status( $payload ) ? YSNewebpayClient::extract_result_value( $payload, 'Auth' ) : '',
			'pay_no'             => YSNewebpayPayCode::pay_no( $payload ),
			'bank_type'          => YSNewebpayPayCode::bank_code( $payload ),
			'expire_date'        => YSNewebpayPayCode::expire_at( $payload ),
			'installment_period' => $installment,
			'response_code'      => YSNewebpayClient::extract_result_value( $payload, 'RespondCode', (string) ( $payload['Status'] ?? '' ) ),
			'response_message'   => (string) ( $payload['Message'] ?? '' ),
		];

		// v2.x 安全修正：補上 paid_amount（藍新回傳的實付金額 Amt）。
		// 核心 YSPaymentLifecycleService 進 processing 時會用 paid_amount_matches_order
		// 守衛比對「實付金額 vs order->total」，但該守衛在 paid_amount <= 0 時 fail-open。
		// 先前本 handler 沒帶 Amt → 守衛變 no-op，webhook 收到付款成功即原價入帳、不核對金額。
		// 藍新 Amt 為整數元 TWD（與 order->total 同單位，無需換算），且已用於 CheckCode 驗章。
		$paid_amount = self::extract_paid_amount( $payload );
		if ( null !== $paid_amount ) {
			$detail['paid_amount'] = $paid_amount;
		}

		if ( '1' === YSNewebpaySettings::get( 'debug_enabled', '0' ) ) {
			$detail['raw_callback'] = $payload;
		}

		return YSPaymentDetailDTO::from_legacy_array( $detail, $gateway_id );
	}

	/**
	 * 從藍新 decrypt 後的 payload 取出實付金額（Amt）。
	 *
	 * 藍新 callback 解密後金額欄位為 `Amt`（位於 Result 物件或 top-level），
	 * 透過 YSNewebpayClient::extract_result_value 取得；單位為整數元 TWD，
	 * 與 order->total 同單位（無需換算）。
	 *
	 * 防禦性：取不到或非數值時回 null（而非 0），避免讓核心守衛 fail-open
	 * （paid_amount <= 0 → return true，等同不核對金額）。
	 *
	 * @param array<string,mixed> $payload
	 * @return float|null
	 */
	private static function extract_paid_amount( array $payload ): ?float {
		$raw = YSNewebpayClient::extract_result_value( $payload, 'Amt' );
		if ( '' === $raw || ! is_numeric( $raw ) ) {
			return null;
		}

		$amount = (float) $raw;
		return $amount > 0 ? $amount : null;
	}

	private static function canonical_payment_type( string $payment_type, string $gateway_id ): string {
		return match ( $payment_type ) {
			'CREDIT', 'WEBATM' => str_contains( $gateway_id, 'installment' ) ? 'credit_inst' : 'credit_card',
			'VACC'            => 'atm',
			'CVS'             => 'cvs_code',
			'BARCODE'         => YSNewebpayPayCode::barcode_payment_type(),
			'LINEPAY'         => 'line_pay',
			'APPLEPAY'        => 'apple_pay',
			default           => '',
		};
	}

	/**
	 * 這份通知帶的超商取貨資料（藍新「超商物流」那一組欄位）。取貨門市代號只認 StoreCode：StoreID 是超商代碼繳費的門市，
	 * 見 extract_pay_store()。兩組都有 StoreType，有 StoreCode 時它才是取貨門市的類別。
	 *
	 * @return array<string,string>
	 */
	private static function extract_store_detail( array $payload ): array {
		$store_id   = YSNewebpayClient::extract_result_value( $payload, 'StoreCode' );
		$store_name = YSNewebpayClient::extract_result_value( $payload, 'StoreName' )
			?: YSNewebpayClient::extract_result_value( $payload, 'CVSStoreName' );
		$store_addr = YSNewebpayClient::extract_result_value( $payload, 'StoreAddr' )
			?: YSNewebpayClient::extract_result_value( $payload, 'StoreAddress' );

		$detail = [
			'provider'        => 'newebpay',
			'store_id'        => $store_id,
			'store_name'      => $store_name,
			'store_type'      => '' !== $store_id ? YSNewebpayClient::extract_result_value( $payload, 'StoreType' ) : '',
			'store_address'   => $store_addr,
			'recipient_name'  => YSNewebpayClient::extract_result_value( $payload, 'CVSCOMName' ),
			'recipient_phone' => YSNewebpayClient::extract_result_value( $payload, 'CVSCOMPhone' ),
			'lgs_no'          => YSNewebpayClient::extract_result_value( $payload, 'LgsNo' ),
			'lgs_type'        => YSNewebpayClient::extract_result_value( $payload, 'LgsType' ),
			'trade_type'      => YSNewebpayClient::extract_result_value( $payload, 'TradeType' ),
			'updated_at'      => current_time( 'mysql' ),
		];

		return array_filter( $detail, static fn( string $value ): bool => '' !== $value );
	}

	/**
	 * 顧客用超商代碼繳費的門市（藍新「超商代碼繳費」那一組欄位的 StoreID、StoreType，照藍新給的原值；全家的 StoreID 是門市中文名稱）。
	 * 只記在付款明細，和訂單的取貨門市無關。同一份通知也帶取貨門市（StoreCode）時，StoreType 屬於取貨門市。
	 *
	 * @return array<string,string>
	 */
	private static function extract_pay_store( array $payload ): array {
		$store_id = YSNewebpayClient::extract_result_value( $payload, 'StoreID' );
		if ( '' === $store_id ) {
			return [];
		}
		$pay_store  = [ 'store_id' => $store_id ];
		$store_type = '' === YSNewebpayClient::extract_result_value( $payload, 'StoreCode' )
			? YSNewebpayClient::extract_result_value( $payload, 'StoreType' )
			: '';
		if ( '' !== $store_type ) {
			$pay_store['store_type'] = $store_type;
		}
		return $pay_store;
	}

	/**
	 * 先前付款嘗試的付款已由 YS CART 入帳：把繳費門市補存進付款明細（YS CART 的入帳規格只收純量，不能一起交）。
	 * 只在這個號碼就是訂單目前的付款時寫，已經有的不動。寫不進去只記 warning：入帳已完成，不讓藍新重送。
	 *
	 * @param array<string,mixed> $payload
	 */
	private static function keep_pay_store( int $order_id, string $merchant_order_no, array $payload ): void {
		$pay_store = self::extract_pay_store( $payload );
		if ( [] === $pay_store ) {
			return;
		}
		$is_current = YSNewebpayPaymentAttempt::guard( $order_id, $merchant_order_no );
		$kept       = self::cas_update_payment_detail(
			$order_id,
			static fn ( array $fresh_detail, ?object $fresh_row = null ): ?array => $is_current( $fresh_detail, $fresh_row )
				? self::apply_notice_fields( $fresh_detail, [ 'newebpay_pay_store' => $pay_store ], true )
				: null
		);
		if ( self::CAS_FAILED === $kept ) {
			YSLogger::warning( 'newebpay', '先前的付款已入帳，但繳費門市沒有寫進付款明細', [
				'order_id'          => $order_id,
				'merchant_order_no' => $merchant_order_no,
				'pay_store'         => $pay_store,
			] );
		}
	}

	/**
	 * @param array<string,string> $store_detail
	 * @return array<string,string>
	 */
	private static function store_detail_to_shipping( array $store_detail ): array {
		return array_filter(
			[
				'provider'        => 'newebpay',
				'store_id'        => $store_detail['store_id'] ?? '',
				'store_name'      => $store_detail['store_name'] ?? '',
				'store_address'   => $store_detail['store_address'] ?? '',
				'store_type'      => $store_detail['store_type'] ?? '',
				'recipient_name'  => $store_detail['recipient_name'] ?? '',
				'recipient_phone' => $store_detail['recipient_phone'] ?? '',
				'lgs_no'          => $store_detail['lgs_no'] ?? '',
				'lgs_type'        => $store_detail['lgs_type'] ?? '',
				'tracking_number' => $store_detail['lgs_no'] ?? '',
				'updated_at'      => current_time( 'mysql' ),
			],
			static fn( string $value ): bool => '' !== $value
		);
	}

	/**
	 * payment_detail 的 CAS mutator 寫入（跨 repo 統一 writer ownership）
	 *
	 * fresh read（穿透模型層快取）→ mutator 重算 → 真 CAS（WHERE CAST(payment_detail AS BINARY)=
	 * CAST(舊 raw AS BINARY)、NULL 用 IS NULL）→ 落敗重讀重放（bounded retry）。同值（位元組相同，
	 * 或有效 JSON 陣列解碼後相同）＝合法冪等 no-op（同值 UPDATE 回 0 不得誤判競爭）；SQL 失敗（false）不重試。
	 * 附帶欄位（Core 證實後的付款號碼；沒交給 Core 寫的門市、物流單號）同語句 SET；欄名為程式內常數非外部輸入。
	 * 附帶欄位可給 Closure：每一輪用最新訂單列決定這一句要寫哪些欄（例如只補還沒記交易編號的付款號碼）。
	 *
	 * mutator 收到最新明細與最新訂單列；回 null＝不寫（付款嘗試已換或已有人寫過），回 'aborted'。
	 *
	 * @param array<string,string>|\Closure(object):array<string,string> $also_fields
	 * @return string 'written'（已寫或同值）｜'aborted'（mutator 拒寫）｜'failed'（找不到單、SQL 失敗或競爭用盡）
	 */
	private static function cas_update_payment_detail( int $order_id, callable $mutator, array|\Closure $also_fields = [] ): string {
		global $wpdb;
		$table = $wpdb->prefix . 'ys_ec_orders';
		for ( $i = 0; $i < 3; $i++ ) {
			if ( is_callable( [ YSOrder::class, 'forget' ] ) ) {
				YSOrder::forget( $order_id );
			}
			$fresh = YSOrder::find( $order_id );
			if ( ! $fresh ) {
				return self::CAS_FAILED;
			}
			$old_raw            = $fresh->payment_detail;
			$detail             = json_decode( (string) ( $old_raw ?? '{}' ), true );
			$old_is_valid_array = null !== $old_raw && JSON_ERROR_NONE === json_last_error() && is_array( $detail );
			if ( ! is_array( $detail ) ) {
				$detail = [];
			}
			$mutated = $mutator( $detail, $fresh );
			if ( null === $mutated ) {
				return self::CAS_ABORTED;
			}
			$columns    = $also_fields instanceof \Closure ? $also_fields( $fresh ) : $also_fields;
			$new_raw    = wp_json_encode( $mutated );
			$alsos_same = true;
			foreach ( $columns as $column => $value ) {
				if ( (string) ( $fresh->{$column} ?? '' ) !== (string) $value ) {
					$alsos_same = false;
					break;
				}
			}
			// MySQL 原生 JSON 讀回的是正規化文字（鍵重排、加空白），與外掛編碼的位元組不同；
			// 有效 JSON 陣列解碼後相同也算目標值已達。NULL 與無效 JSON 不走這條，仍實際寫成有效 JSON。
			if ( $alsos_same && ( $new_raw === $old_raw || ( $old_is_valid_array && $mutated === $detail ) ) ) {
				return self::CAS_WRITTEN; // 目標值已達＝冪等 no-op
			}
			$sets   = [ 'payment_detail = %s' ];
			$values = [ $new_raw ];
			foreach ( $columns as $column => $value ) {
				$sets[]   = "`{$column}` = %s";
				$values[] = (string) $value;
			}
			$values[] = $order_id;
			if ( null === $old_raw ) {
				$sql = "UPDATE {$table} SET " . implode( ', ', $sets ) . ' WHERE id = %d AND payment_detail IS NULL';
			} else {
				// 兩種資料庫都能用的精確比對：MySQL 原生 JSON 欄直接和字串參數比永遠不等（字串被當成 JSON 字串純量），
				// 兩邊轉成位元組後比的是讀回來的同一段文字；MariaDB 的 JSON 是 LONGTEXT，結果與逐字比相同。
				$sql      = "UPDATE {$table} SET " . implode( ', ', $sets ) . ' WHERE id = %d AND CAST(payment_detail AS BINARY) = CAST(%s AS BINARY)';
				$values[] = (string) $old_raw;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
			$updated = $wpdb->query( $wpdb->prepare( $sql, ...$values ) );
			if ( false === $updated ) {
				return self::CAS_FAILED; // SQL 失敗（≠CAS 落敗）
			}
			if ( 1 === (int) $updated ) {
				if ( is_callable( [ YSOrder::class, 'forget' ] ) ) {
					YSOrder::forget( $order_id );
				}
				return self::CAS_WRITTEN;
			}
			// 0 rows＝CAS 落敗（期間被改寫）→ 重讀重放
		}
		return self::CAS_FAILED;
	}
}
