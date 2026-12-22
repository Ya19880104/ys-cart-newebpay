<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

use YangSheep\Ecommerce\Admin\YSOrderAdmin;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Order\YSOrderStatusSets;
use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailResult;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\Ecommerce\Utils\YSLogger;

defined( 'ABSPATH' ) || exit;

/**
 * 藍新商店訂單編號（MerchantOrderNo）屬於哪一次 YS CART 付款嘗試。
 *
 * 一張訂單可以重付很多次，先前那一次送給藍新的號碼仍可能被付款，回呼也仍會送達。
 * 這裡只用付款嘗試身分判斷，不用任何時間：
 *
 *   - 目前嘗試：訂單列的金流是藍新、`ys_payment_attempt.provider` 是 newebpay，
 *     最上層 `mer_trade_no` 與號碼相等；明細有 `newebpay_operation_key` 時還要等於
 *     用目前嘗試重算的 operation key。
 *   - 舊嘗試：號碼在 `ys_payment_attempt_history[*].fields` 的 `mer_trade_no` 或
 *     `newebpay_merchant_order_no`，或已在本外掛的遲到付款帳本。
 *   - 不認得：其他。
 *
 * Core 還沒有付款嘗試紀錄的舊單（沒有嘗試、沒有歷史、沒有 operation key）走舊單規則：
 * 最上層存在的 `mer_trade_no`／`newebpay_merchant_order_no` 都要等於號碼。
 *
 * 舊嘗試的付款不套到目前嘗試，也不丟掉：記進 `_ys_newebpay_late_settlements`，
 * 寫一筆訂單事件與 error log，交給店家人工處理。
 */
final class YSNewebpayPaymentAttempt {
	public const CURRENT = 'current';
	public const RETIRED = 'retired';
	public const UNKNOWN = 'unknown';

	/** 最低 YS CART 版本：重付歸檔 filter、付款嘗試守衛、物流 context 與回呼權威都在 3.0.2 齊備。 */
	public const REQUIRES_CORE = '3.0.2';

	public const GATEWAY_PREFIX  = 'ys_ec_newebpay_';
	public const OPERATION_KEY   = 'newebpay_operation_key';
	public const LATE_LEDGER_KEY = '_ys_newebpay_late_settlements';

	/** 與 Core YSPaymentAttempt::KEY／HISTORY_KEY 相同；複寫成字面值，讓不載入 Core 的舊單路徑不碰 Core 類別。 */
	private const ATTEMPT_KEY = 'ys_payment_attempt';
	private const HISTORY_KEY = 'ys_payment_attempt_history';

	/** 重付時歸檔進付款嘗試歷史的藍新嘗試鍵（只在前一次金流是藍新時貢獻）。 */
	public const HISTORY_KEYS = [
		'newebpay_merchant_order_no',
		'newebpay_operation_key',
		'newebpay_method',
		'newebpay_test_mode',
		'newebpay_form_created_at',
		'newebpay_payment_type',
		'newebpay_callback_at',
		'newebpay_status_message',
		'newebpay_pay_store',
		'payment_provider',
	];

	/** 回呼去重鍵。`_ys_` 開頭不能走 Core 的歸檔 filter，由綁定新嘗試時自行清除。 */
	public const DEDUP_KEYS = [
		'_ys_newebpay_trade_no',
		'_ys_newebpay_last_status',
		'_ys_newebpay_last_action',
		'_ys_newebpay_completed_trade_no',
	];

	/**
	 * Core 版本與用到的 API 都在才回 true。不在時不得產生付款表單，也不得退回舊的盲寫。
	 */
	public static function core_ready(): bool {
		if ( ! defined( 'YS_ECOMMERCE_VERSION' )
			|| version_compare( (string) YS_ECOMMERCE_VERSION, self::REQUIRES_CORE, '<' ) ) {
			return false;
		}

		$required = [
			[ YSPaymentAttempt::class, 'current' ],
			[ YSPaymentDispatch::class, 'operation_key' ],
			[ YSPaymentDispatch::class, 'current_operation_key' ],
			[ YSPaymentDispatch::class, 'current_order_id' ],
			[ YSPaymentDetailStore::class, 'mutate' ],
			[ YSPaymentDetailResult::class, 'is_persisted' ],
			[ YSOrderAdmin::class, 'log_order_event_once' ],
			[ YSOrderStatusSets::class, 'is_paid' ],
		];
		foreach ( $required as [ $class, $method ] ) {
			if ( ! class_exists( $class ) || ! method_exists( $class, $method ) ) {
				return false;
			}
		}

		return YSPaymentAttempt::KEY === self::ATTEMPT_KEY && YSPaymentAttempt::HISTORY_KEY === self::HISTORY_KEY;
	}

	/**
	 * 判斷回呼號碼屬於目前嘗試、舊嘗試或不認得。
	 *
	 * @param array<string,mixed> $detail 最新的 payment_detail
	 */
	public static function classify( int $order_id, ?object $row, array $detail, string $number ): string {
		if ( '' === $number ) {
			return self::UNKNOWN;
		}
		if ( self::is_current( $order_id, $row, $detail, $number ) ) {
			return self::CURRENT;
		}

		return self::is_retired( $detail, $number ) ? self::RETIRED : self::UNKNOWN;
	}

	/**
	 * 目前嘗試綁定的號碼；不是藍新目前嘗試或證明不了時回空字串。
	 *
	 * @param array<string,mixed> $detail
	 */
	public static function current_number( int $order_id, ?object $row, array $detail ): string {
		if ( '' === self::row_gateway( $row ) ) {
			return '';
		}

		if ( ! array_key_exists( self::ATTEMPT_KEY, $detail ) ) {
			$number = '';
			foreach ( [ 'mer_trade_no', 'newebpay_merchant_order_no' ] as $key ) {
				if ( is_string( $detail[ $key ] ?? null ) && '' !== $detail[ $key ] ) {
					$number = $detail[ $key ];
					break;
				}
			}
		} else {
			$number = is_string( $detail['mer_trade_no'] ?? null ) ? $detail['mer_trade_no'] : '';
		}

		return '' !== $number && self::is_current( $order_id, $row, $detail, $number ) ? $number : '';
	}

	/**
	 * 給 Core lifecycle 的付款嘗試守衛：在 Core CAS 讀到的最新明細與訂單列上，
	 * 號碼仍是目前嘗試才回 true。
	 */
	public static function guard( int $order_id, string $number ): \Closure {
		return static function ( array $detail, ?object $row = null ) use ( $order_id, $number ): bool {
			return null !== $row && self::CURRENT === self::classify( $order_id, $row, $detail, $number );
		};
	}

	/**
	 * 產表單時能不能把這個號碼綁到目前嘗試（在 CAS 讀到的最新列上判斷）。
	 *
	 * @param array<string,mixed> $detail
	 */
	public static function can_bind(
		int $order_id,
		?object $row,
		array $detail,
		string $gateway_id,
		string $number,
		string $operation_key
	): bool {
		if ( $order_id <= 0 || '' === $number || '' === $operation_key
			|| ! str_starts_with( $gateway_id, self::GATEWAY_PREFIX )
			|| ! is_object( $row )
			|| ! is_string( $row->payment_method ?? null )
			|| ! hash_equals( $row->payment_method, $gateway_id ) ) {
			return false;
		}
		$row_gateway = $row->gateway_id ?? null;
		if ( null !== $row_gateway
			&& ( ! is_string( $row_gateway ) || ( '' !== $row_gateway && ! hash_equals( $row_gateway, $gateway_id ) ) ) ) {
			return false;
		}

		$attempt = $detail[ self::ATTEMPT_KEY ] ?? null;
		if ( ! is_array( $attempt )
			|| 'newebpay' !== ( $attempt['provider'] ?? null )
			|| ! is_string( $attempt['gateway_id'] ?? null )
			|| ! hash_equals( $attempt['gateway_id'], $gateway_id ) ) {
			return false;
		}

		$expected = YSPaymentDispatch::operation_key( $order_id, $attempt );
		if ( '' === $expected || ! hash_equals( $expected, $operation_key ) ) {
			return false;
		}

		return self::compatible_root_value( $detail, 'mer_trade_no', $number )
			&& self::compatible_root_value( $detail, self::OPERATION_KEY, $operation_key );
	}

	/**
	 * filter `ys_ec_repay_attempt_history_keys`：前一次金流是藍新時，把藍新嘗試鍵歸檔進歷史。
	 *
	 * @param mixed $keys
	 * @param mixed $previous_gateway_id
	 * @return list<string>
	 */
	public static function contribute_history_keys( $keys, $previous_gateway_id = '' ): array {
		$base = is_array( $keys ) && array_is_list( $keys ) ? $keys : [];
		if ( ! is_string( $previous_gateway_id ) || ! str_starts_with( $previous_gateway_id, self::GATEWAY_PREFIX ) ) {
			return $base;
		}

		$out = [];
		foreach ( array_merge( $base, self::HISTORY_KEYS ) as $key ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $key ) ) {
				$out[ $key ] = true;
			}
		}

		return array_keys( $out );
	}

	/**
	 * 舊嘗試號碼收到的一筆付款的訂單事件冪等鍵：`newebpay_late_paid:` 加 sha256(商店訂單編號｜帳本鍵)。
	 * 店家信的「已通知」認領也用這把鍵，同一筆不論重送幾次都對到同一個認領。
	 */
	public static function late_event_key( string $number, string $entry_key ): string {
		return 'newebpay_late_paid:' . self::payment_digest( $number, $entry_key );
	}

	/** 對得到單、但沒有入帳的一筆付款（YS CART 拒收，或號碼不是這張單的嘗試）的訂單事件冪等鍵，也是「已通知」認領的鍵。 */
	public static function unapplied_event_key( string $number, string $entry_key ): string {
		return 'newebpay_unapplied_paid:' . self::payment_digest( $number, $entry_key );
	}

	/**
	 * 同一筆付款可能用過的「已通知」鍵。號碼當時認不得、之後成了先前的付款嘗試（或反過來）時，同一筆付款會走不同的記錄路徑；
	 * 有其中一把就是已經通知過店家，不再入帳、也不再寄信。
	 *
	 * @return list<string>
	 */
	public static function notice_keys( string $number, string $entry_key ): array {
		return [ self::late_event_key( $number, $entry_key ), self::unapplied_event_key( $number, $entry_key ) ];
	}

	private static function payment_digest( string $number, string $entry_key ): string {
		return hash( 'sha256', $number . '|' . $entry_key );
	}

	/**
	 * 舊嘗試號碼收到已付款：記進遲到付款帳本，寫訂單事件與 error log。不轉狀態、不碰目前嘗試。
	 *
	 * 'recorded' 只在這一份的 CAS 真的寫入（YSPaymentDetailResult::UPDATED）時回；兩份同時寫入相同內容時，
	 * 輸的一方讀回相同內容會拿到 NO_OP（decision 仍是自己設的 recorded），這種回 'already_recorded'。
	 * 兩者對呼叫端都是「帳本已在」：店家信不看這個值，另在付款明細認領「已通知」（late_event_key()）。
	 * 帳本寫入後訂單事件寫不進去（回 false 或丟例外）時，回傳值照上面的規則，只把記帳那筆 error log 改記為 CRITICAL。
	 *
	 * @param array<string,mixed> $entry 已整理好的帳本欄位
	 * @return string 'recorded'｜'already_recorded'｜'not_retired'｜'failed'
	 */
	public static function record_late_settlement( int $order_id, string $number, string $entry_key, array $entry ): string {
		if ( ! class_exists( YSPaymentDetailStore::class ) || ! method_exists( YSPaymentDetailStore::class, 'mutate' ) ) {
			YSLogger::error( 'newebpay', '藍新舊付款嘗試收到付款，但 YS CART 版本過舊，無法記入遲到付款帳本', [
				'order_id'          => $order_id,
				'merchant_order_no' => $number,
				'trade_no'          => (string) ( $entry['trade_no'] ?? '' ),
			] );
			return 'failed';
		}

		// 金流欄位只讀、進 CAS 前像：歸屬在 CAS 讀到的同一列上重判，不是舊嘗試就不寫。
		$result = YSPaymentDetailStore::mutate(
			$order_id,
			static function ( array $detail, int $cas_attempt, &$decision, ?object $row = null ) use ( $order_id, $number, $entry_key, $entry ): ?array {
				unset( $cas_attempt );
				if ( self::RETIRED !== self::classify( $order_id, $row, $detail, $number ) ) {
					$decision = 'not_retired';
					return null;
				}

				$ledger = is_array( $detail[ self::LATE_LEDGER_KEY ] ?? null ) ? $detail[ self::LATE_LEDGER_KEY ] : [];
				$rows   = is_array( $ledger[ $number ] ?? null ) ? $ledger[ $number ] : [];
				if ( array_key_exists( $entry_key, $rows ) ) {
					$decision = 'already_recorded';
					return $detail;
				}

				$rows[ $entry_key ]              = $entry;
				$ledger[ $number ]               = $rows;
				$detail[ self::LATE_LEDGER_KEY ] = $ledger;
				$decision                        = 'recorded';
				return $detail;
			},
			YSPaymentDetailStore::DEFAULT_MAX_ATTEMPTS,
			false,
			[],
			null,
			[ 'gateway_id', 'payment_method' ]
		);

		$decision = $result->get_decision();
		if ( ! $result->is_persisted() ) {
			if ( 'not_retired' === $decision ) {
				return 'not_retired';
			}
			YSLogger::error( 'newebpay', 'CRITICAL: 藍新舊付款嘗試收到付款，遲到付款帳本寫入失敗', [
				'order_id'          => $order_id,
				'merchant_order_no' => $number,
				'trade_no'          => (string) ( $entry['trade_no'] ?? '' ),
				'outcome'           => $result->get_outcome(),
			] );
			return 'failed';
		}

		// 只用來寫訊息：訂單已是付款後狀態時，這筆可能是重複付款。
		// YSOrderStatusSets 是 YS CART 3.0.2 才有；更舊的 Core 上帳本已寫入，訂單事件與 log 也要照寫，不能在這裡拋錯。
		$order        = YSOrder::find( $order_id );
		$order_status = is_object( $order ) && is_string( $order->status ?? null ) ? $order->status : '';
		$duplicate    = class_exists( YSOrderStatusSets::class ) && method_exists( YSOrderStatusSets::class, 'is_paid' )
			&& YSOrderStatusSets::is_paid( $order_status );
		$amount       = $entry['amount'] ?? null;
		$message   = sprintf(
			'藍新先前付款嘗試的商店訂單編號 %1$s 收到付款（藍新交易編號：%2$s，金額：%3$s）。系統未自動入帳，已記入遲到付款帳本，請到藍新後台核對後人工處理。',
			$number,
			'' !== (string) ( $entry['trade_no'] ?? '' ) ? (string) $entry['trade_no'] : '—',
			null === $amount ? '—' : (string) $amount
		);
		if ( $duplicate ) {
			$message .= '此訂單已由目前的付款完成，這筆可能是重複付款，請確認是否需要退款。';
		}

		// 帳本已寫入。訂單事件寫不進去（回 false 或丟例外）時不影響回傳：這一份照樣算已處理，不讓藍新重送重複記帳，
		// 事件沒寫成只把下面那筆 log 改記為 CRITICAL（丟例外時帶例外類別）。
		$event_written = false;
		$error_class   = '';
		try {
			if ( is_callable( [ YSOrderAdmin::class, 'log_order_event_once' ] ) ) {
				$event_written = true === YSOrderAdmin::log_order_event_once(
					$order_id,
					'newebpay_late_settlement',
					self::late_event_key( $number, $entry_key ),
					[
						'message'  => $message,
						'actor'    => 'system',
						'actor_id' => 0,
						'meta'     => [
							'merchant_order_no' => $number,
							'trade_no'          => (string) ( $entry['trade_no'] ?? '' ),
							'amount'            => $amount,
							'order_status'      => $order_status,
							'duplicate_payment' => $duplicate,
						],
					]
				);
			}
		} catch ( \Throwable $error ) {
			$error_class   = get_class( $error );
			$event_written = false;
		}

		YSLogger::error( 'newebpay', $event_written
			? '藍新先前付款嘗試收到付款，未自動入帳，已記入遲到付款帳本'
			: 'CRITICAL: 藍新先前付款嘗試收到付款，已記入遲到付款帳本，但訂單事件寫入失敗；請到藍新後台核對後人工處理', [
			'order_id'          => $order_id,
			'merchant_order_no' => $number,
			'trade_no'          => (string) ( $entry['trade_no'] ?? '' ),
			'amount'            => $amount,
			'order_status'      => $order_status,
			'duplicate_payment' => $duplicate,
			'event_written'     => $event_written,
			'error_class'       => $error_class,
		] );

		return 'recorded' === $decision && YSPaymentDetailResult::UPDATED === $result->get_outcome() ? 'recorded' : 'already_recorded';
	}

	/**
	 * @param array<string,mixed> $detail
	 */
	private static function is_current( int $order_id, ?object $row, array $detail, string $number ): bool {
		$gateway = self::row_gateway( $row );
		if ( '' === $gateway || '' === $number ) {
			return false;
		}

		if ( ! array_key_exists( self::ATTEMPT_KEY, $detail ) ) {
			// Core 尚未建立付款嘗試的舊單：不可有歷史或 operation key。
			if ( array_key_exists( self::HISTORY_KEY, $detail ) || array_key_exists( self::OPERATION_KEY, $detail ) ) {
				return false;
			}
			$found = false;
			foreach ( [ 'mer_trade_no', 'newebpay_merchant_order_no' ] as $key ) {
				if ( ! array_key_exists( $key, $detail ) ) {
					continue;
				}
				if ( ! is_string( $detail[ $key ] ) || ! hash_equals( $detail[ $key ], $number ) ) {
					return false;
				}
				$found = true;
			}
			return $found;
		}

		$attempt = $detail[ self::ATTEMPT_KEY ];
		if ( ! is_array( $attempt )
			|| 'newebpay' !== ( $attempt['provider'] ?? null )
			|| ! is_string( $attempt['gateway_id'] ?? null )
			|| ! hash_equals( $attempt['gateway_id'], $gateway ) ) {
			return false;
		}
		if ( ! is_string( $detail['mer_trade_no'] ?? null ) || ! hash_equals( $detail['mer_trade_no'], $number ) ) {
			return false;
		}
		if ( ! self::compatible_root_value( $detail, 'newebpay_merchant_order_no', $number ) ) {
			return false;
		}
		if ( array_key_exists( self::OPERATION_KEY, $detail ) ) {
			if ( ! class_exists( YSPaymentDispatch::class ) || ! method_exists( YSPaymentDispatch::class, 'operation_key' ) ) {
				return false;
			}
			$expected = YSPaymentDispatch::operation_key( $order_id, $attempt );
			if ( '' === $expected || ! is_string( $detail[ self::OPERATION_KEY ] )
				|| ! hash_equals( $expected, $detail[ self::OPERATION_KEY ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string,mixed> $detail
	 */
	private static function is_retired( array $detail, string $number ): bool {
		if ( '' === $number ) {
			return false;
		}

		if ( is_callable( [ YSPaymentMerchantTradeNo::class, 'issued' ] )
			&& YSPaymentMerchantTradeNo::issued( $detail, 'newebpay', $number ) ) {
			return true;
		}

		$history = $detail[ self::HISTORY_KEY ] ?? null;
		if ( is_array( $history ) ) {
			foreach ( $history as $item ) {
				$fields = is_array( $item ) && is_array( $item['fields'] ?? null ) ? $item['fields'] : [];
				foreach ( [ 'mer_trade_no', 'newebpay_merchant_order_no' ] as $key ) {
					if ( is_string( $fields[ $key ] ?? null ) && hash_equals( $fields[ $key ], $number ) ) {
						return true;
					}
				}
			}
		}

		$ledger = $detail[ self::LATE_LEDGER_KEY ] ?? null;

		return is_array( $ledger ) && array_key_exists( $number, $ledger );
	}

	/** 訂單列的藍新金流 ID；不是藍新或兩欄不一致時回空字串。 */
	private static function row_gateway( ?object $row ): string {
		if ( ! is_object( $row ) ) {
			return '';
		}
		$gateway = is_string( $row->gateway_id ?? null ) ? $row->gateway_id : '';
		$method  = is_string( $row->payment_method ?? null ) ? $row->payment_method : '';
		if ( '' === $gateway ) {
			$gateway = $method;
		}
		if ( '' !== $method && ! hash_equals( $gateway, $method ) ) {
			return '';
		}

		return str_starts_with( $gateway, self::GATEWAY_PREFIX ) ? $gateway : '';
	}

	/**
	 * @param array<string,mixed> $detail
	 */
	private static function compatible_root_value( array $detail, string $key, string $value ): bool {
		return ! array_key_exists( $key, $detail )
			|| ( is_string( $detail[ $key ] ) && hash_equals( $detail[ $key ], $value ) );
	}
}
