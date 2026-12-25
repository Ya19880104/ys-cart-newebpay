<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

use YangSheep\Ecommerce\Admin\YSOrderAdmin;
use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface;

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

final class YSNewebpayPaymentReconciler implements YSPaymentReconcilerInterface {
	private YSNewebpayClient $client;

	public function __construct( ?YSNewebpayClient $client = null ) {
		$this->client = $client ?: new YSNewebpayClient();
	}

	public function supports( object $order ): bool {
		// 只認目前金流是藍新的單；重付到別家後留下的藍新殘留鍵不算。
		$gateway_id = (string) ( $order->gateway_id ?? '' );
		if ( '' === $gateway_id ) {
			$gateway_id = (string) ( $order->payment_method ?? '' );
		}

		return str_starts_with( $gateway_id, 'ys_ec_newebpay_' );
	}

	public function reconcile( object $order ): YSPaymentReconcileResult {
		$detail = $this->payment_detail( $order );
		// 只查目前付款嘗試綁定的號碼；舊嘗試的號碼不查。
		$merchant_order_no = YSNewebpayPaymentAttempt::current_number( (int) ( $order->id ?? 0 ), $order, $detail );
		if ( '' === $merchant_order_no ) {
			return YSPaymentReconcileResult::unsupported( '這次付款沒有送給藍新的商店訂單編號，沒有查詢。' );
		}

		$amount = max( 1, (int) round( (float) ( $order->total ?? 0 ) ) );
		$result = $this->client->query_trade( $merchant_order_no, $amount );
		$data   = is_array( $result['data'] ?? null ) ? $result['data'] : [];
		if ( empty( $result['success'] ) ) {
			$this->record_query_failure( (int) ( $order->id ?? 0 ), $merchant_order_no, $result, $data );
			return YSPaymentReconcileResult::error( (string) ( $result['message'] ?? '向藍新查詢沒有結果。' ), null, $data );
		}
		if ( is_callable( [ YSPaymentMerchantTradeNo::class, 'for_issue' ] ) && 'SUCCESS' === strtoupper( (string) ( $data['Status'] ?? '' ) )
			&& ! hash_equals( $merchant_order_no, YSNewebpayClient::extract_result_value( $data, 'MerchantOrderNo' ) ) ) {
			return YSPaymentReconcileResult::hold( '藍新回傳的付款編號和這次查詢不符，請至藍新後台核對。', null, $data );
		}

		$payment_detail = $this->detail_from_query( $data, (string) ( $order->gateway_id ?? '' ) );
		$status         = strtoupper( (string) ( $data['Status'] ?? '' ) );
		// 查詢成功只表示有結果；缺交易狀態時維持待核。付款時間不當收款證據：未付款的交易也會帶（全零）。
		$trade_status   = YSNewebpayClient::extract_result_value( $data, 'TradeStatus' );

		if ( 'SUCCESS' === $status && YSNewebpayPayCode::is_trade_paid( $data ) ) {
			return YSPaymentReconcileResult::paid( $payment_detail, '向藍新查詢：已付款。', $data );
		}

		if ( 'SUCCESS' === $status && '0' === (string) $trade_status && $this->is_offline_payment( $order, $data ) ) {
			return YSPaymentReconcileResult::offline_pending( $payment_detail, '向藍新查詢：已取號，還沒有繳費。', $data );
		}

		if ( 'SUCCESS' === $status && in_array( (string) $trade_status, [ '0', '9' ], true ) ) {
			return YSPaymentReconcileResult::hold( '向藍新查詢：有這筆交易，還沒有付款完成。', $payment_detail, $data );
		}

		if ( 'SUCCESS' === $status && in_array( (string) $trade_status, [ '2', '3' ], true ) ) {
			return $this->not_paid( $order, $payment_detail, $data );
		}

		return YSPaymentReconcileResult::hold( '向藍新查詢：回覆的交易狀態看不懂。', $payment_detail, $data );
	}

	/**
	 * 付款失敗或已取消，請 YS CART 關單。待付款的訂單，YS CART 核對金額（看回覆的最外層，藍新放在 Result 裡）與藍新交易編號都和訂單
	 * 相同才收下，不收的會一直停在待付款。核對不過的三種改回「沒有付款」，由 YS CART 照等候次數關單：
	 *   - 訂單總額有小數，送給藍新的是取整後的金額；
	 *   - 訂單的交易編號欄還是商店訂單編號（ATM、超商代碼、條碼，以及 1.1.2 以前建立的付款）；
	 *   - 付款明細裡留著別的藍新交易編號（先前那一次的），YS CART 也拿它來比。
	 *
	 * 兩種狀態都回「取消」：期限到了一樣關單；期限內顧客回到本站時，YS CART 會讓訂單留在待付款並開放重新付款，
	 * 回「失敗」則會馬上關單。
	 *
	 * @param array<string,mixed> $data
	 */
	private function not_paid( object $order, YSPaymentDetailDTO $payment_detail, array $data ): YSPaymentReconcileResult {
		$message  = '向藍新查詢：付款失敗或已取消。';
		$amount   = YSNewebpayClient::extract_result_value( $data, 'Amt' );
		$detail   = json_decode( (string) ( $order->payment_detail ?? '' ), true );
		$held     = array_filter( [ $order->gateway_trade_no ?? '', $detail['trade_no'] ?? '', $detail['gateway_trade_no'] ?? '' ], static fn ( mixed $number ): bool => is_scalar( $number ) && '' !== (string) $number );
		if ( (float) $amount !== (float) ( $order->total ?? 0 )
			|| [] !== array_diff( $held, [ YSNewebpayClient::extract_result_value( $data, 'TradeNo' ) ] ) ) {
			return YSPaymentReconcileResult::hold( $message, $payment_detail, $data )->with_observation( [ 'return_state' => 'unpaid', 'kind' => 'unpaid' ] );
		}
		return YSPaymentReconcileResult::failed( $payment_detail, 'cancelled', $message, [ 'TradeAmt' => $amount ] + $data );
	}

	/**
	 * 向藍新查不到結果時，在訂單紀錄寫一筆原因，讓店家知道訂單為什麼還留在原本的狀態。同一個原因只寫一次。
	 * 只寫紀錄，不改訂單；寫不進去不影響對帳（用戶端已留日誌）。
	 *
	 * @param array<string,mixed> $result YSNewebpayClient::query_trade() 的回傳
	 * @param array<string,mixed> $data
	 */
	private function record_query_failure( int $order_id, string $merchant_order_no, array $result, array $data ): void {
		if ( $order_id <= 0 || ! is_callable( [ YSOrderAdmin::class, 'log_order_event_once' ] ) ) {
			return;
		}

		$code   = is_scalar( $data['Status'] ?? null ) ? trim( (string) $data['Status'] ) : '';
		$status = is_callable( [ $this->client, 'get_last_http_status' ] ) ? (int) $this->client->get_last_http_status() : 200;
		if ( empty( $result['indeterminate'] ) ) {
			$said   = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', YSNewebpayHttp::redact( (string) ( $result['message'] ?? '' ), [] ) );
			$token  = '' !== $code ? $code : 'settings';
			$reason = '' !== $code
				? sprintf( '藍新回覆：%1$s（%2$s）', mb_substr( trim( (string) $said ), 0, 80 ), mb_substr( $code, 0, 20 ) )
				: '藍新金流的設定不完整（商店代號、HashKey、HashIV 有缺）';
			if ( 'TRA10021' === $code ) {
				$reason .= '，顧客可能沒有在藍新的頁面完成送出';
			}
		} elseif ( 0 === $status ) {
			$token  = 'connection';
			$reason = '連線不到藍新';
		} elseif ( $status < 200 || $status >= 300 ) {
			$token  = 'http_' . $status;
			$reason = sprintf( '藍新沒有接受這次查詢（HTTP %d）', $status );
		} else {
			$token  = 'unreadable';
			$reason = '藍新的回應看不懂';
		}

		try {
			YSOrderAdmin::log_order_event_once(
				$order_id,
				'newebpay_query_failed',
				'newebpay_query_failed:' . hash( 'sha256', $merchant_order_no . '|' . $token ),
				[
					'message'  => sprintf(
						'系統向藍新查詢付款結果，沒有查到：%1$s。商店訂單編號：%2$s。這次沒有改動訂單，系統會在之後的定期檢查再查；連續幾次都查不到，才會依付款期限關閉訂單。要先確認有沒有收到款，可以到藍新後台用這個編號查詢。',
						$reason,
						$merchant_order_no
					),
					'actor'    => 'system',
					'actor_id' => 0,
					'meta'     => [
						'merchant_order_no' => $merchant_order_no,
						'http_status'       => $status,
						'error_code'        => $code,
					],
				]
			);
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private function payment_detail( object $order ): array {
		$detail = json_decode( (string) ( $order->payment_detail ?? '{}' ), true );
		return is_array( $detail ) ? $detail : [];
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	private function detail_from_query( array $payload, string $gateway_id ): YSPaymentDetailDTO {
		$payment_type = strtoupper( YSNewebpayClient::extract_result_value( $payload, 'PaymentType' ) );
		$trade_no     = YSNewebpayClient::extract_result_value( $payload, 'TradeNo' );
		$installment  = (int) YSNewebpayClient::extract_result_value( $payload, 'Inst', '0' );

		$detail = [
			'payment_type'       => $this->canonical_payment_type( $payment_type, $gateway_id ),
			'trade_status'       => YSNewebpayClient::extract_result_value( $payload, 'TradeStatus', (string) ( $payload['Status'] ?? '' ) ),
			'trade_no'           => $trade_no,
			'mer_trade_no'       => YSNewebpayClient::extract_result_value( $payload, 'MerchantOrderNo' ),
			'gateway_trade_no'   => $trade_no,
			'card_4no'           => YSNewebpayClient::extract_result_value( $payload, 'Card4No' ),
			'card_6no'           => YSNewebpayClient::extract_result_value( $payload, 'Card6No' ),
			// 沒有付款成功就沒有授權碼：YS CART 的感謝頁有值就會列出來。
			'auth_code'          => YSNewebpayPayCode::is_trade_paid( $payload ) ? YSNewebpayClient::extract_result_value( $payload, 'Auth' ) : '',
			'pay_no'             => YSNewebpayPayCode::pay_no( $payload ),
			'bank_type'          => YSNewebpayPayCode::bank_code( $payload ),
			'expire_date'        => YSNewebpayPayCode::expire_at( $payload ),
			'installment_period' => $installment,
			'response_code'      => YSNewebpayClient::extract_result_value( $payload, 'RespondCode', (string) ( $payload['Status'] ?? '' ) ),
			'response_message'   => (string) ( $payload['Message'] ?? '' ),
		];

		// v2.x 安全修正：補上 paid_amount（藍新 query 回傳的 Amt），讓 reconcile → mark_paid
		// 也受核心金額守衛保護（守衛在 paid_amount <= 0 時 fail-open，缺金額等於不核對）。
		// Amt 為整數元 TWD，與 order->total 同單位（無需換算）。取不到回 null（不回 0）。
		$raw_amt = YSNewebpayClient::extract_result_value( $payload, 'Amt' );
		if ( '' !== $raw_amt && is_numeric( $raw_amt ) && (float) $raw_amt > 0 ) {
			$detail['paid_amount'] = (float) $raw_amt;
		}

		return YSPaymentDetailDTO::from_legacy_array( $detail, $gateway_id );
	}

	private function canonical_payment_type( string $payment_type, string $gateway_id ): string {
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
	 * @param array<string,mixed> $data
	 */
	private function is_offline_payment( object $order, array $data ): bool {
		$gateway_id = (string) ( $order->gateway_id ?? $order->payment_method ?? '' );
		$payment_type = strtoupper( YSNewebpayClient::extract_result_value( $data, 'PaymentType' ) );

		return str_contains( $gateway_id, 'atm' )
			|| str_contains( $gateway_id, 'cvs' )
			|| str_contains( $gateway_id, 'barcode' )
			|| in_array( $payment_type, [ 'VACC', 'CVS', 'BARCODE' ], true );
	}
}
