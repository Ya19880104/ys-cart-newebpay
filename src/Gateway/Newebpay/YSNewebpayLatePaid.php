<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLateSuccess;
use YangSheep\Ecommerce\Utils\YSLogger;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayPaymentAttempt::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayPaymentAttempt.php';
}
if ( ! class_exists( YSNewebpayStoreNotice::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayStoreNotice.php';
}

/**
 * 顧客到藍新的付款頁沒付就離開，過 YS CART 的等候時間（3.0.5 起，15 分鐘）要能重新付款；已經收到錢的不能被放行。
 *
 * YS CART 依時間開放重付要兩件事：
 *   - 金流宣告「先前那一次之後才付款，會在付款明細留下 YS CART 讀得到的紀錄」（declare_recorded()）；
 *   - 訂單的交易編號欄（gateway_trade_no）還是空的。1.1.2 以前建立付款時就把商店訂單編號寫進這一欄，
 *     所以升級前送出的付款不會依時間開放。
 *
 * 只給當場付款的四種：信用卡、分期、LINE Pay、Apple Pay。ATM、超商代碼、條碼取號後好幾天都還能繳，建立付款時照舊寫商店訂單編號，
 * 不依時間開放。
 *
 * ATM、超商代碼另外告訴 YS CART（3.0.7 起才會問）：這兩種給的是繳費號碼，過期就能關單（contribute_code_methods()）；
 * 這一筆只取了號碼、還沒有繳（code_unpaid()），顧客可以換付款方式。之後舊的號碼又被繳，一樣入帳或留下面這份紀錄。
 * 條碼不放：顧客繳費後 2～3 天藍新才通知。
 *
 * 留給 YS CART 的紀錄（RECORD_KEY）是「藍新說已付款、但沒有入帳到訂單」的每一筆：先前的付款 YS CART 沒有收下的、號碼不屬於這張訂單的、
 * 目前的付款金額不符被拒的。有紀錄時 YS CART 不再開放重付，後台付款資訊寫紅字請店家核對。
 */
final class YSNewebpayLatePaid {
	/** 付款明細的鍵，值是清單。用 KEYS_FILTER 告訴 YS CART（YSPaymentLateSuccess::KEYS_FILTER）。 */
	public const RECORD_KEY = '_ys_newebpay_late_paid';

	/** 先前那一次付款之後才付款，YS CART 沒有收下（包括訂單已由另一次付款完成）。 */
	public const KIND_PREVIOUS = 'previous_attempt';
	/** 號碼不是這張訂單目前或先前的付款。 */
	public const KIND_UNKNOWN = 'unknown_attempt';
	/** 目前這一次的付款被 YS CART 拒絕（例如金額不符）。 */
	public const KIND_REJECTED = 'rejected';
	/** 後來這一筆已入帳到訂單：不是另一筆錢，YS CART 不算。 */
	private const KIND_SAME_PAYMENT = 'same_payment';

	/** 當場付款的付款方式。 */
	private const PAID_ON_THE_SPOT = [
		'ys_ec_newebpay_credit',
		'ys_ec_newebpay_installment',
		'ys_ec_newebpay_linepay',
		'ys_ec_newebpay_applepay',
	];

	/** 給繳費號碼、繳了當天就會通知的付款方式。 */
	private const PAID_BY_CODE = [
		'ys_ec_newebpay_atm',
		'ys_ec_newebpay_cvs',
	];

	/** 還在等付款的訂單狀態。已關單的拒收，YS CART 自己留紀錄並寄店家信。 */
	private const AWAITING = [ 'pending', 'offline_payment' ];

	/** 藍新的金額單位。 */
	private const CURRENCY = 'TWD';

	/** filter `ys_ec_redirect_late_success_recorded`：當場付款的四種與 ATM、超商代碼回 true，其他原樣回傳。 */
	public static function declare_recorded( $declared, $provider = '', $gateway_id = '' ) {
		return 'newebpay' === $provider && in_array( $gateway_id, [ ...self::PAID_ON_THE_SPOT, ...self::PAID_BY_CODE ], true ) ? true : $declared;
	}

	/** filter `ys_ec_offline_code_payment_methods`：給繳費號碼、過期就能關單的付款方式。 */
	public static function contribute_code_methods( $gateway_ids ) {
		return is_array( $gateway_ids ) ? array_values( array_unique( [ ...array_values( $gateway_ids ), ...self::PAID_BY_CODE ] ) ) : $gateway_ids;
	}

	/**
	 * filter `ys_ec_payment_code_unpaid`：這一筆只取了繳費號碼、還沒有繳時回 true，其他原樣回傳。
	 * 1.1.4 以前取的號碼，付款明細把取號記成 SUCCESS，和付款成功分不出來，不算。
	 *
	 * @param mixed $detail 付款明細
	 */
	public static function code_unpaid( $unpaid, $detail = [], $provider = '', $gateway_id = '' ) {
		return 'newebpay' === $provider && in_array( $gateway_id, self::PAID_BY_CODE, true ) && is_array( $detail )
			&& '' !== (string) ( $detail['pay_no'] ?? '' )
			&& in_array( (string) ( $detail['trade_status'] ?? '' ), [ '', YSNewebpayPayCode::NOT_PAID ], true )
			&& empty( $detail['_ys_newebpay_completed_trade_no'] )
			? true
			: $unpaid;
	}

	/** filter `ys_ec_payment_late_success_keys`。 @return array<int|string,mixed> */
	public static function contribute_key( $keys ): array {
		$keys   = is_array( $keys ) ? $keys : [];
		$keys[] = self::RECORD_KEY;
		return $keys;
	}

	/**
	 * 建立付款時要不要讓訂單的交易編號欄留空（空著才會依時間開放重付）。
	 * 先前的版本已在這張訂單記過沒入帳的藍新付款時不留空：那些紀錄 YS CART 讀不到，要先由店家核對。
	 *
	 * @param array<string,mixed> $detail
	 */
	public static function leaves_trade_column_blank( string $gateway_id, array $detail ): bool {
		return self::core_reads_records()
			&& in_array( $gateway_id, self::PAID_ON_THE_SPOT, true )
			&& empty( $detail[ YSNewebpayPaymentAttempt::LATE_LEDGER_KEY ] )
			&& empty( $detail[ YSNewebpayStoreNotice::NOTICE_KEY ] );
	}

	/**
	 * 留一筆 YS CART 讀得到的紀錄；同一筆重送不多記。回傳紀錄是否已在（YS CART 沒有這個讀取點時不記，回 true）。
	 *
	 * @param string $entry_key 這筆付款的識別（藍新交易編號；沒有時是內容雜湊）
	 */
	public static function record( int $order_id, string $number, string $trade_no, string $entry_key, ?float $amount, string $kind ): bool {
		if ( ! self::core_reads_records() ) {
			return true;
		}

		$entry = [
			'trade_no'     => $trade_no,
			'mer_trade_no' => $number,
			'amount'       => null === $amount ? null : (int) round( $amount ),
			'currency'     => self::CURRENCY,
			'kind'         => $kind,
			'detected_at'  => time(),
			'entry'        => $entry_key,
		];
		$saved = false;
		try {
			$saved = YSPaymentDetailStore::mutate(
				$order_id,
				static function ( array $detail ) use ( $entry ): array {
					$records = $detail[ self::RECORD_KEY ] ?? [];
					$records = is_array( $records ) && array_is_list( $records ) ? $records : [ $records ];
					foreach ( $records as $record ) {
						if ( is_array( $record ) && $entry['entry'] === ( $record['entry'] ?? null ) && $entry['mer_trade_no'] === ( $record['mer_trade_no'] ?? null ) ) {
							return $detail;
						}
					}
					$records[]                  = $entry;
					$detail[ self::RECORD_KEY ] = $records;
					return $detail;
				},
				YSPaymentDetailStore::DEFAULT_MAX_ATTEMPTS,
				false
			)->is_persisted();
		} catch ( \Throwable $error ) {
			unset( $error );
		}

		if ( ! $saved ) {
			YSLogger::error( 'newebpay', 'CRITICAL: 藍新已付款但未入帳，給 YS CART 的紀錄寫不進去；回非 200 讓藍新重送', [
				'order_id'          => $order_id,
				'merchant_order_no' => $number,
				'trade_no'          => $trade_no,
				'kind'              => $kind,
			] );
		}
		return $saved;
	}

	/**
	 * 目前這一次的付款被 YS CART 拒絕、訂單還在等付款：留紀錄，並請 YS CART 寄店家信（YS CART 同一筆只寄一次）。
	 *
	 * @param string $from YS CART 拒絕當時的訂單狀態
	 */
	public static function record_rejected( int $order_id, string $from, string $number, string $trade_no, string $entry_key, ?float $amount ): bool {
		if ( ! in_array( $from, self::AWAITING, true ) || ! self::core_reads_records() ) {
			return true;
		}
		if ( ! self::record( $order_id, $number, $trade_no, $entry_key, $amount, self::KIND_REJECTED ) ) {
			return false;
		}
		self::ask_ys_cart_to_notify( $order_id );
		return true;
	}

	/**
	 * 紀錄留好之後，請 YS CART 寄店家信：同一筆只寄一次，訂單之後由另一筆付清時也不會再寄。
	 * YS CART 沒有這個入口（3.0.4 以前）時回 false，由呼叫端寄藍新自己的信。
	 */
	public static function ask_ys_cart_to_notify( int $order_id ): bool {
		if ( ! self::core_reads_records() || ! has_action( 'ys_ec_payment_late_success_recorded' ) ) {
			return false;
		}
		do_action( 'ys_ec_payment_late_success_recorded', $order_id );
		return true;
	}

	/**
	 * action `ys_ec_order_paid`（YS CART 已把訂單記成已付款）：
	 *   - 交易編號欄還空著就補上藍新交易編號。付款對帳補成已付款的訂單，YS CART 只寫付款明細，不寫這一欄；
	 *   - 先前記過的同一筆後來入帳了，標成同一筆付款，不再算另一筆錢。
	 * 比 YS CART 自己的晚到付款通知先跑（掛 10，YS CART 掛 20）。寫不進去只記警告，不影響入帳。
	 */
	public static function on_order_paid( $order_id ): void {
		$order_id = is_numeric( $order_id ) ? (int) $order_id : 0;
		try {
			if ( is_callable( [ YSOrder::class, 'forget' ] ) ) {
				YSOrder::forget( $order_id );
			}
			$order  = $order_id > 0 ? YSOrder::find( $order_id ) : null;
			$detail = is_object( $order ) ? json_decode( (string) ( $order->payment_detail ?? '' ), true ) : null;
			$trade  = is_array( $detail ) ? self::credited_trade( $order_id, $order, $detail ) : '';
			if ( '' === $trade ) {
				return;
			}
			$fill = '' === trim( (string) ( $order->gateway_trade_no ?? '' ) );
			if ( ! $fill && self::with_same_payment( $detail, $trade ) === $detail ) {
				return;
			}
			$result = YSPaymentDetailStore::mutate(
				$order_id,
				static fn ( array $fresh, int $round, &$decision, ?object $row = null ): ?array => $trade === self::credited_trade( $order_id, $row, $fresh )
					? self::with_same_payment( $fresh, $trade )
					: null,
				YSPaymentDetailStore::DEFAULT_MAX_ATTEMPTS,
				false,
				$fill ? [ 'gateway_trade_no' => $trade ] : [],
				null,
				[ 'gateway_id', 'payment_method' ]
			);
			if ( $result->is_persisted() ) {
				return;
			}
			$reason = (string) $result->get_outcome();
		} catch ( \Throwable $error ) {
			$reason = get_class( $error );
		}
		YSLogger::warning( 'newebpay', '訂單已付款，但藍新交易編號沒有補到訂單上', [ 'order_id' => $order_id, 'reason' => $reason ] );
	}

	/** YS CART 有晚到付款的讀取點（3.0.5 起），才會依時間開放重付。 */
	private static function core_reads_records(): bool {
		return class_exists( YSPaymentLateSuccess::class );
	}

	/**
	 * 訂單目前的藍新付款入帳用的藍新交易編號；不是藍新目前的付款、還沒有交易編號時回空字串。
	 *
	 * @param array<string,mixed> $detail
	 */
	private static function credited_trade( int $order_id, ?object $row, array $detail ): string {
		$number = YSNewebpayPaymentAttempt::current_number( $order_id, $row, $detail );
		$trade  = $detail['trade_no'] ?? null;
		return '' !== $number && is_string( $trade ) && $trade !== $number ? $trade : '';
	}

	/**
	 * @param array<string,mixed> $detail
	 * @return array<string,mixed>
	 */
	private static function with_same_payment( array $detail, string $trade ): array {
		foreach ( (array) ( $detail[ self::RECORD_KEY ] ?? [] ) as $index => $record ) {
			if ( is_array( $record ) && $trade === ( $record['trade_no'] ?? null ) ) {
				$detail[ self::RECORD_KEY ][ $index ]['kind'] = self::KIND_SAME_PAYMENT;
			}
		}
		return $detail;
	}
}
