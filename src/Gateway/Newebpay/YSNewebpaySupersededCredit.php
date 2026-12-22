<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Order\YSOrderStatusSets;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService;
use YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy;
use YangSheep\Ecommerce\Utils\YSLogger;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayPaymentAttempt::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayPaymentAttempt.php';
}
if ( ! class_exists( YSNewebpayStoreNotice::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayStoreNotice.php';
}

/**
 * 藍新先前付款嘗試（舊代碼）收到的已付款，交給 YS CART 3.0.6 的 YSPaymentLifecycleService::credit_superseded_payment() 入帳。
 *
 * 交給 YS CART 的訂單（收到錢要繼續流程）：
 *   - 還在等付款（pending、offline_payment）：記成已付款，進行中的那一次移進付款嘗試歷史；
 *   - 已關單（YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES）：一律交給 YS CART，由它分辨關單前有沒有收過款。
 *     沒收過 → 恢復成已付款、YS CART 寄恢復信；收過 → YS CART 回 duplicate（它已留紀錄並寄店家信），這裡只記帳本與訂單事件。
 * 其他都照原本的做法（呼叫端記遲到付款帳本、訂單事件、寄藍新店家信）：已付款的單（重複付款）、
 * YS CART 沒有這支（3.0.5 以前）、付款嘗試歷史證明不了那一次、那一次的環境（測試／正式）和現在不同，
 * 以及先前已記錄、而且已寄信請店家人工處理的那一筆（同一份通知再送到）：店家可能已照信退款或補單，維持原紀錄。
 *
 * 只讀不寫：訂單由 YS CART 在它自己的 CAS 裡改；這裡只組 guard 與入帳規格，並把 YS CART 的結果翻成呼叫端要做的事。
 */
final class YSNewebpaySupersededCredit {
	/** settle() 的 decision：已處理，呼叫端照 ack 回覆藍新。 */
	public const HANDLED = 'handled';
	/** settle() 的 decision：照原本的做法記帳本、訂單事件，並寄藍新店家信。 */
	public const RECORD = 'record';
	/** settle() 的 decision：照原本的做法記帳本與訂單事件，不寄藍新店家信（YS CART 已寄給店家）。 */
	public const RECORD_WITHOUT_NOTICE = 'record_without_notice';

	/** 已入帳（YS CART 這一次把訂單改成已付款）。 */
	public const ACTION_CREDITED = 'superseded_credit';

	private const REASON        = 'webhook_newebpay_notify_superseded';
	private const CURRENCY      = 'TWD';
	private const OPEN_STATUSES = [ 'pending', 'offline_payment' ];

	/**
	 * @param array<string,mixed>                $payload    已驗章、解密後的回呼
	 * @param callable(string):YSPaymentDetailDTO $detail_for 用那一次的付款方式組這份回呼的付款明細
	 * @return array{decision:string,ack:bool,action:string}
	 */
	public static function settle( int $order_id, array $payload, string $number, string $trade_no, callable $detail_for ): array {
		if ( $order_id <= 0 || '' === $number || '' === $trade_no || ! self::core_ready() ) {
			return self::record();
		}
		$order = self::fresh_order( $order_id );
		if ( null === $order ) {
			return self::record();
		}
		$detail = self::decode( $order );
		$status = is_string( $order->status ?? null ) ? $order->status : '';
		if ( self::is_paid( $status ) ) {
			// 訂單記的就是這筆交易（這筆先前已入帳，這份是重送）才算已處理；其他已付款的單是重複付款，照原本的做法。
			return self::holds_trade( $order, $detail, $number, $trade_no )
				? self::handled( true, 'superseded_credit_replay' )
				: self::record();
		}
		if ( self::handed_to_store( $detail, $number, $trade_no ) ) {
			return self::record();
		}
		if ( ! self::awaits_collection( $status )
			|| YSNewebpayPaymentAttempt::RETIRED !== YSNewebpayPaymentAttempt::classify( $order_id, $order, $detail, $number ) ) {
			return self::record();
		}
		$claim = self::claim( $detail, $number );
		if ( null === $claim ) {
			return self::record();
		}

		$context = [
			'order_id'          => $order_id,
			'status'            => $status,
			'merchant_order_no' => $number,
			'trade_no'          => $trade_no,
		];
		try {
			$dto = $detail_for( $claim['gateway_id'] );
			if ( ! $dto instanceof YSPaymentDetailDTO ) {
				return self::record();
			}
			$result = YSPaymentLifecycleService::credit_superseded_payment(
				$order_id,
				$dto,
				self::REASON,
				self::guard( $order_id, $number, $trade_no, $claim['gateway_id'] ),
				self::spec( $claim, $number, $payload )
			);
		} catch ( \Throwable $error ) {
			YSLogger::error( 'newebpay', 'CRITICAL: 藍新先前付款嘗試收到付款，交 YS CART 入帳時出錯；回非 200 讓藍新重送', $context + [
				'error_class' => get_class( $error ),
			] );
			return self::handled( false, 'superseded_credit_error' );
		}

		return self::interpret( $order_id, $number, $trade_no, $status, is_array( $result ) ? $result : [], $context );
	}

	/** YS CART 有入帳入口，以及關單狀態與已付款判斷要用的 API。 */
	private static function core_ready(): bool {
		return class_exists( YSPaymentLifecycleService::class ) && method_exists( YSPaymentLifecycleService::class, 'credit_superseded_payment' )
			&& class_exists( YSPaymentSettlementPolicy::class ) && defined( YSPaymentSettlementPolicy::class . '::CLOSED_UNPAID_STATUSES' )
			&& class_exists( YSOrderStatusSets::class ) && method_exists( YSOrderStatusSets::class, 'is_paid' );
	}

	/**
	 * YS CART 的結果（credit_result；沒有時看 outcome）。
	 *
	 * @param array<string,mixed> $result
	 * @param array<string,mixed> $context
	 * @return array{decision:string,ack:bool,action:string}
	 */
	private static function interpret( int $order_id, string $number, string $trade_no, string $status, array $result, array $context ): array {
		$credit = is_string( $result['credit_result'] ?? null ) ? $result['credit_result'] : '';
		$from   = is_string( $result['from'] ?? null ) && '' !== $result['from'] ? $result['from'] : $status;

		if ( 'credited' === $credit ) {
			YSLogger::info( 'newebpay', '藍新先前付款嘗試收到付款，已交 YS CART 入帳成已付款，流程繼續', $context + [ 'from' => $from ] );
			return self::handled( true, self::ACTION_CREDITED );
		}
		if ( 'already_paid' === $credit || 'stale' === $credit ) {
			// 讀單之後訂單變了（例如同一份回呼另一個請求先入帳）：重讀，訂單記的就是這筆交易才算已處理，其他照原本的做法。
			$fresh = self::fresh_order( $order_id );
			if ( null !== $fresh && self::is_paid( is_string( $fresh->status ?? null ) ? $fresh->status : '' )
				&& self::holds_trade( $fresh, self::decode( $fresh ), $number, $trade_no ) ) {
				return self::handled( true, 'superseded_credit_replay' );
			}
			return self::record();
		}
		if ( 'duplicate' === $credit ) {
			// 關單前已收過款：YS CART 已留紀錄並寄「已結束的訂單收到付款」給店家，藍新只記帳本與訂單事件。
			return self::record_without_notice();
		}
		if ( 'amount_mismatch' === $credit || 'currency_mismatch' === $credit ) {
			// YS CART 不入帳、留一則備註；已關單的單 YS CART 另寄店家信，還在等付款的單由藍新的遲到付款記錄寄。
			return in_array( $from, self::closed_statuses(), true ) ? self::record_without_notice() : self::record();
		}
		if ( '' !== $credit ) {
			return self::record();
		}

		$outcome = is_string( $result['outcome'] ?? null ) ? $result['outcome'] : '';
		if ( 'idempotent' === $outcome ) {
			return self::handled( true, 'superseded_credit_idempotent' );
		}
		if ( 'rejected' === $outcome ) {
			// 重讀訂單：還在就照原本的做法記下來，不能只回收到；真的不在了（沒有地方可記，重送結果也一樣）才留警告日誌。
			if ( null !== self::fresh_order( $order_id ) ) {
				return self::record();
			}
			YSLogger::warning( 'newebpay', '藍新先前付款嘗試收到付款，YS CART 拒絕入帳且沒有寫入；已回覆藍新收到，請到藍新後台核對這筆交易', $context + [
				'outcome' => $outcome,
				'message' => is_string( $result['message'] ?? null ) ? $result['message'] : '',
			] );
			return self::handled( true, 'superseded_credit_rejected' );
		}
		YSLogger::error( 'newebpay', 'CRITICAL: 藍新先前付款嘗試收到付款，YS CART 沒有證實入帳；回非 200 讓藍新重送', $context + [
			'outcome' => $outcome,
		] );
		return self::handled( false, 'superseded_credit_unconfirmed' );
	}

	/**
	 * 交給 YS CART 的 guard：在 YS CART 這一次 CAS 讀到的最新明細與訂單列上，號碼仍是這張單的舊嘗試，
	 * 而且付款嘗試歷史裡那一筆仍證明得了、付款方式還是同一個，也還沒有請店家人工處理。沒有訂單列不認。
	 */
	private static function guard( int $order_id, string $number, string $trade_no, string $gateway_id ): \Closure {
		return static function ( array $detail, ?object $row = null ) use ( $order_id, $number, $trade_no, $gateway_id ): bool {
			if ( ! is_object( $row )
				|| self::handed_to_store( $detail, $number, $trade_no )
				|| YSNewebpayPaymentAttempt::RETIRED !== YSNewebpayPaymentAttempt::classify( $order_id, $row, $detail, $number ) ) {
				return false;
			}
			$claim = self::claim( $detail, $number );
			return null !== $claim && hash_equals( $gateway_id, $claim['gateway_id'] );
		};
	}

	/**
	 * 付款嘗試歷史裡（新到舊）第一筆帶這個號碼的項目：那一次是藍新（provider newebpay、付款方式是藍新的），
	 * 有記的 payment_provider、payment_method、newebpay_test_mode 都要和它與現在的環境相符。這一筆對不上就不算（不往更舊的找）。
	 * 回傳那一次的付款方式與它的藍新歷史欄位（純量；不帶 newebpay_operation_key：它屬於那一次的派送，入帳後 YS CART 開新的派送）。
	 *
	 * @param array<string,mixed> $detail
	 * @return array{gateway_id:string,fields:array<string,scalar>}|null
	 */
	private static function claim( array $detail, string $number ): ?array {
		$history = $detail['ys_payment_attempt_history'] ?? null;
		if ( ! is_array( $history ) ) {
			return null;
		}
		foreach ( array_reverse( $history ) as $entry ) {
			$fields  = is_array( $entry ) && is_array( $entry['fields'] ?? null ) ? $entry['fields'] : [];
			$attempt = is_array( $entry ) && is_array( $entry['attempt'] ?? null ) ? $entry['attempt'] : [];
			$named   = false;
			foreach ( [ 'mer_trade_no', 'newebpay_merchant_order_no' ] as $key ) {
				if ( is_string( $fields[ $key ] ?? null ) && hash_equals( $fields[ $key ], $number ) ) {
					$named = true;
				}
			}
			if ( ! $named ) {
				continue;
			}
			$gateway = $attempt['gateway_id'] ?? null;
			if ( 'newebpay' !== ( $attempt['provider'] ?? null )
				|| ! is_string( $gateway ) || ! str_starts_with( $gateway, YSNewebpayPaymentAttempt::GATEWAY_PREFIX )
				|| ! self::optional_exact( $fields, 'payment_provider', 'newebpay' )
				|| ! self::optional_exact( $fields, 'payment_method', $gateway )
				|| ! self::optional_exact( $fields, 'newebpay_test_mode', self::test_mode() ) ) {
				return null;
			}
			$kept = [];
			foreach ( YSNewebpayPaymentAttempt::HISTORY_KEYS as $key ) {
				if ( YSNewebpayPaymentAttempt::OPERATION_KEY !== $key && array_key_exists( $key, $fields ) && is_scalar( $fields[ $key ] ) ) {
					$kept[ $key ] = $fields[ $key ];
				}
			}
			return [ 'gateway_id' => $gateway, 'fields' => $kept ];
		}
		return null;
	}

	/**
	 * credit_superseded_payment() 的 $credit。retire_keys：進行中那一次要歸檔的藍新欄位（同重付歸檔的藍新鍵）；
	 * fields：那一次的藍新欄位，再以這份回呼的事實覆蓋（全是藍新歷史鍵、純量）。
	 *
	 * @param array{gateway_id:string,fields:array<string,scalar>} $claim
	 * @param array<string,mixed>                                    $payload
	 * @return array{provider:string,gateway_id:string,identity:string,currency:string,retire_keys:list<string>,fields:array<string,scalar>}
	 */
	private static function spec( array $claim, string $number, array $payload ): array {
		$fields                               = $claim['fields'];
		$fields['newebpay_merchant_order_no'] = $number;
		$fields['payment_provider']           = 'newebpay';
		$payment_type                         = strtoupper( YSNewebpayClient::extract_result_value( $payload, 'PaymentType' ) );
		if ( '' !== $payment_type ) {
			$fields['newebpay_payment_type'] = $payment_type;
		}
		$fields['newebpay_callback_at']    = (string) current_time( 'mysql' );
		$fields['newebpay_status_message'] = is_scalar( $payload['Message'] ?? null ) ? (string) $payload['Message'] : '';

		return [
			'provider'    => 'newebpay',
			'gateway_id'  => $claim['gateway_id'],
			'identity'    => $number,
			'currency'    => self::CURRENCY,
			'retire_keys' => YSNewebpayPaymentAttempt::HISTORY_KEYS,
			'fields'      => $fields,
		];
	}

	/**
	 * 這筆款先前已記錄，而且已寄信請店家人工處理（付款明細裡有它的「已通知」認領；不論當時是當成先前的付款，
	 * 還是當成訂單不認得的號碼）。
	 * 不看遲到付款帳本：YS CART 自己寄過店家信的（重複付款、已關單而金額不符）只記帳本，重送照舊交給 YS CART；
	 * 帳本寫了、還沒認領到就中斷的，店家還沒收到信，照常入帳。
	 *
	 * @param array<string,mixed> $detail
	 */
	private static function handed_to_store( array $detail, string $number, string $trade_no ): bool {
		$claims = $detail[ YSNewebpayStoreNotice::NOTICE_KEY ] ?? null;
		return is_array( $claims )
			&& [] !== array_intersect_key( $claims, array_flip( YSNewebpayPaymentAttempt::notice_keys( $number, $trade_no ) ) );
	}

	/** 還在等付款，或已關單（關單前有沒有收過款由 YS CART 分辨，這裡不判）。 */
	private static function awaits_collection( string $status ): bool {
		return in_array( $status, self::OPEN_STATUSES, true ) || in_array( $status, self::closed_statuses(), true );
	}

	/** 訂單列或 YS CART 的入帳事實記的就是這筆交易。 */
	private static function holds_trade( object $order, array $detail, string $number, string $trade_no ): bool {
		$stored = is_scalar( $order->gateway_trade_no ?? null ) ? trim( (string) $order->gateway_trade_no ) : '';
		if ( '' !== $stored && $stored === $trade_no ) {
			return true;
		}
		$fact = $detail['_ys_retired_collection'] ?? null;
		return is_array( $fact ) && 'newebpay' === ( $fact['provider'] ?? null )
			&& $number === ( $fact['reference'] ?? null ) && $trade_no === ( $fact['trade_no'] ?? null );
	}

	/** @return list<string> */
	private static function closed_statuses(): array {
		return YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES;
	}

	private static function is_paid( string $status ): bool {
		return YSOrderStatusSets::is_paid( $status );
	}

	/** 現在的環境（同 YSNewebpayClient：'1' 是測試）。 */
	private static function test_mode(): string {
		return '1' === (string) YSNewebpaySettings::get( 'test_mode', '1' ) ? '1' : '0';
	}

	/** @param array<string,mixed> $fields */
	private static function optional_exact( array $fields, string $key, string $expected ): bool {
		return ! array_key_exists( $key, $fields ) || ( is_string( $fields[ $key ] ) && hash_equals( $expected, $fields[ $key ] ) );
	}

	private static function fresh_order( int $order_id ): ?object {
		try {
			if ( is_callable( [ YSOrder::class, 'forget' ] ) ) {
				YSOrder::forget( $order_id );
			}
			$order = YSOrder::find( $order_id );
		} catch ( \Throwable $error ) {
			unset( $error );
			return null;
		}
		return is_object( $order ) ? $order : null;
	}

	/** @return array<string,mixed> */
	private static function decode( object $order ): array {
		$detail = json_decode( (string) ( $order->payment_detail ?? '{}' ), true );
		return is_array( $detail ) ? $detail : [];
	}

	/** @return array{decision:string,ack:bool,action:string} */
	private static function handled( bool $ack, string $action ): array {
		return [ 'decision' => self::HANDLED, 'ack' => $ack, 'action' => $action ];
	}

	/** @return array{decision:string,ack:bool,action:string} */
	private static function record(): array {
		return [ 'decision' => self::RECORD, 'ack' => false, 'action' => '' ];
	}

	/** @return array{decision:string,ack:bool,action:string} */
	private static function record_without_notice(): array {
		return [ 'decision' => self::RECORD_WITHOUT_NOTICE, 'ack' => false, 'action' => '' ];
	}
}
