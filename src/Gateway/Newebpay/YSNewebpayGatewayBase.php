<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

use YangSheep\Ecommerce\Gateways\YSGatewayInterface;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\Utils\YSPriceHelper;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayPaymentAttempt::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayPaymentAttempt.php';
}

if ( ! class_exists( YSNewebpayReturnLink::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayReturnLink.php';
}

if ( ! class_exists( YSNewebpayLatePaid::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayLatePaid.php';
}

abstract class YSNewebpayGatewayBase implements YSGatewayInterface {
	protected const REFUND_HISTORY_KEY = '_ys_newebpay_refunds';

	/** 退款前的查詢只讀不寫，逾時 10 秒，讓整次退款盡量留在核心退款鎖（30 秒）內。 */
	protected const REFUND_QUERY_TIMEOUT = 10;

	/**
	 * 取消授權結果不明時給店家的話。message 與 frozen_message 放同一句；
	 * 核心 3.0.1 結果不明時只顯示 frozen_message，沒附就換成「退款請求結果未明」的固定句。
	 */
	private const CANCEL_AUTH_FROZEN_MESSAGE = '這次送出的是「取消授權」：這筆信用卡交易還沒請款，整筆退款改送取消授權，但藍新沒有正常回覆結果，所以已凍結、不會重送。請到藍新後台查這筆交易：已經取消授權，就是退款已完成；如果仍是授權成功、沒有取消，就是沒有完成。核對後，再用 wp ys-cart refund-finalization resolve 人工核定。';

	protected string $gateway_id;
	protected string $method_key;
	protected string $title;
	protected string $description;
	protected string $icon = 'dashicons-money-alt';
	protected int $method_max_amount = 0;

	private ?YSNewebpayClient $client_instance = null;

	/**
	 * @return array<string,mixed>
	 */
	abstract protected function get_mpg_options(): array;

	public function get_id(): string {
		return $this->gateway_id;
	}

	public function get_title(): string {
		return $this->title;
	}

	/**
	 * 在 YS CART「金流設置」那一列打不開的，說明要到哪裡打開（YS CART 3.0.6 起旁邊有 get_setup_url() 的連結）。
	 * 這一句只有店家看得到：結帳頁不列關掉的方式。
	 */
	public function get_description(): string {
		if ( $this->is_enabled() ) {
			return $this->description;
		}

		return YSNewebpaySettings::is_payment_open()
			? sprintf( '在藍新設定的「%s」分頁關閉了，請到那裡打開。', 'inst' === $this->method_key ? '分期設定' : '金流方式' )
			: '供應商已關閉，只用來處理先前訂單的退款。';
	}

	/** YS CART「金流設置」那一列打不開時的「去設定」連結（YS CART 3.0.6 起）。 */
	public function get_setup_url(): string {
		return YSNewebpaySettings::method_url( $this->method_key );
	}

	public function get_icon(): string {
		return $this->icon;
	}

	/**
	 * YS CART「金流設置」那一列能不能開關（YSNewebpaySettings::is_method_switchable()）。
	 * 結帳與重新付款另外由 YS CART 看結帳清單和這一種方式自己的開關；直接送出由 process_payment() 擋。
	 */
	public function is_enabled(): bool {
		return YSNewebpaySettings::is_method_switchable( $this->method_key );
	}

	public function is_available( array $order_data ): bool {
		if ( ! YSNewebpayPaymentAttempt::core_ready() ) {
			return false;
		}

		if ( ! $this->is_enabled() || ! $this->get_client()->is_configured() ) {
			return false;
		}

		$total = (float) ( $order_data['total'] ?? $order_data['order_total'] ?? 0 );
		if ( $total <= 0 ) {
			return true;
		}

		$min = $this->get_min_amount();
		$max = $this->get_max_amount();

		if ( $min > 0 && $total < $min ) {
			return false;
		}
		if ( $max > 0 && $total > $max ) {
			return false;
		}

		return true;
	}

	public function get_min_amount(): float {
		return 1.0;
	}

	public function get_max_amount(): float {
		$global_limit = (int) YSNewebpaySettings::get( 'trade_limit', '0' );
		if ( $global_limit > 0 && $this->method_max_amount > 0 ) {
			return (float) min( $global_limit, $this->method_max_amount );
		}
		if ( $global_limit > 0 ) {
			return (float) $global_limit;
		}

		return (float) $this->method_max_amount;
	}

	public function supports_token(): bool {
		return false;
	}

	public function process_token_charge( int $subscription_id, float $override_amount = 0.0 ): array {
		unset( $subscription_id, $override_amount );

		return [
			'success' => false,
			'message' => '藍新目前不支援訂閱扣款。',
		];
	}

	public function get_settings_fields(): array {
		return [];
	}

	public function process_payment( int $order_id ): array {
		// 號碼要綁到 YS CART 的付款嘗試；Core 不夠新就不產表單，也不退回舊的盲寫。
		if ( ! YSNewebpayPaymentAttempt::core_ready() ) {
			YSLogger::error( 'newebpay', '藍新付款需要較新的 YS CART，未產生付款表單', [
				'order_id'      => $order_id,
				'requires_core' => YSNewebpayPaymentAttempt::REQUIRES_CORE,
			] );
			return [
				'success' => false,
				'message' => sprintf( '藍新金流需要 YS CART %s 以上版本，請先更新 YS CART。', YSNewebpayPaymentAttempt::REQUIRES_CORE ),
			];
		}

		if ( ! YSNewebpaySettings::is_method_enabled( $this->method_key ) ) {
			YSLogger::warning( 'newebpay', '這個藍新付款方式已關閉，未產生付款表單', [ 'order_id' => $order_id, 'gateway_id' => $this->gateway_id ] );
			return [
				'success' => false,
				'message' => '這個付款方式目前沒有開放，請改用其他付款方式。',
			];
		}

		// 只在 YS CART 的付款派送期間產表單：號碼要綁到這次派送的付款嘗試。
		if ( YSPaymentDispatch::current_order_id() !== $order_id || '' === YSPaymentDispatch::current_operation_key() ) {
			YSLogger::error( 'newebpay', '藍新付款不在 YS CART 付款派送期間，未產生付款表單', [
				'order_id' => $order_id,
			] );
			return [
				'success' => false,
				'message' => '無法建立藍新付款表單，請重新結帳。',
			];
		}

		$order = YSOrder::find( $order_id );
		if ( ! $order ) {
			return [
				'success' => false,
				'message' => '找不到訂單。',
			];
		}

		$client = $this->get_client();
		if ( ! $client->is_configured() ) {
			return [
				'success' => false,
				'message' => '藍新金流設定尚未完成。',
			];
		}

		$amount = (int) round( YSPriceHelper::round( (float) ( $order->total ?? 0 ) ) );
		if ( $amount <= 0 ) {
			return [
				'success' => false,
				'message' => '訂單金額無效。',
			];
		}

		$max_amount = $this->get_max_amount();
		if ( $max_amount > 0 && $amount > $max_amount ) {
			return [
				'success' => false,
				'message' => sprintf( '此藍新付款方式最高支援 NT$%d。', (int) $max_amount ),
			];
		}

		if ( method_exists( YSOrder::class, 'issue_tks_token' ) ) {
			YSOrder::issue_tks_token( $order_id );
		}

		$merchant_order_no = $this->build_merchant_order_no( $order_id );
		$issued = $this->reserve_order_number( $order_id, (string) ( $order->order_number ?? '' ), $amount, $merchant_order_no );
		if ( '' === $issued['number'] ) {
			return [
				'success' => false,
				'message' => '藍新的付款編號沒有寫入，沒有送出付款。請重新整理訂單後再付款。',
			];
		}
		$merchant_order_no = $issued['number'];
		$return_url        = YSNewebpayReturnLink::return_url( $order );
		$trade_data        = array_merge(
			[
				'MerchantOrderNo' => $merchant_order_no,
				'Amt'             => (string) $amount,
				'ItemDesc'        => $this->build_item_desc( $order ),
				'Email'           => $this->extract_email( $order ),
				'ReturnURL'       => $return_url,
				'NotifyURL'       => rest_url( 'ys-ecommerce/v1/newebpay/notify' ),
				'ClientBackURL'   => YSNewebpayReturnLink::thankyou_url( $order ),
			],
			$this->issues_pay_code() ? [ 'CustomerURL' => $return_url ] : [],
			$this->get_mpg_options()
		);

		$form_data = $client->build_mpg_form( $trade_data );
		if ( empty( $form_data['fields']['TradeInfo'] ) || empty( $form_data['fields']['TradeSha'] ) ) {
			return [
				'success' => false,
				'message' => '無法建立藍新付款表單。',
			];
		}

		if ( ! $this->bind_merchant_order_no( $order_id, $merchant_order_no, $client->is_test_mode(), $amount ) ) {
			return [
				'success' => false,
				'message' => '無法建立藍新付款表單，請重新結帳。',
			];
		}
		if ( $issued['fallback'] ) {
			YSPaymentMerchantTradeNo::record_fallback( $order_id, 'newebpay' );
		}

		YSLogger::info(
			'newebpay',
			'MPG form created',
			[
				'order_id'          => $order_id,
				'merchant_order_no' => $merchant_order_no,
				'method'            => $this->method_key,
				'amount'            => $amount,
				'test_mode'         => $client->is_test_mode(),
			]
		);

		return [
			'success'      => true,
			'redirect_url' => $form_data['action_url'],
			'action_url'   => $form_data['action_url'],
			'form_data'    => $form_data,
			'message'      => '',
		];
	}

	/**
	 * 先取號、之後才繳費的付款方式。藍新只把取號結果（帳號、代碼、條碼、期限）送到 CustomerURL，沒帶就停在藍新的頁面，
	 * 本站收不到（手冊 NDNF-1.1.9 p.15 流程 7、p.30）。用和 ReturnURL 同一個入口：是取號還是已付款只看驗章解密後的內容。
	 */
	private function issues_pay_code(): bool {
		return in_array( $this->method_key, [ 'atm', 'cvs', 'barcode' ], true );
	}

	/** @return array{number:string,fallback:bool} */
	private function reserve_order_number( int $order_id, string $order_number, int $amount, string $legacy ): array {
		if ( ! is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] ) ) {
			return [ 'number' => $legacy, 'fallback' => false ];
		}
		$operation_key = YSPaymentDispatch::current_operation_key();
		$gateway_id    = $this->get_id();
		$selected      = [ 'number' => '', 'fallback' => false ];
		$result        = YSPaymentDetailStore::mutate(
			$order_id,
			static function ( array $detail, int $round, &$decision, ?object $row = null ) use ( $order_id, $order_number, $amount, $legacy, $operation_key, $gateway_id, &$selected ): ?array {
				unset( $round );
				if ( ! $row || $order_number !== ( $row->order_number ?? null )
					|| $amount !== (int) round( YSPriceHelper::round( (float) ( $row->total ?? 0 ) ) )
					|| YSPaymentDispatch::current_order_id() !== $order_id ) {
					$decision = YSPaymentDetailStore::STALE;
					return null;
				}

				$number = YSNewebpayPaymentAttempt::current_number( $order_id, $row, $detail );
				$fallback = false;
				if ( '' === $number ) {
					$number = YSPaymentMerchantTradeNo::for_issue( $detail, $order_number, 'newebpay', $operation_key, 30, 'S', '_' );
					$fallback = '' === $number;
					$number = $fallback ? $legacy : $number;
				}
				if ( ! YSNewebpayPaymentAttempt::can_bind( $order_id, $row, $detail, $gateway_id, $number, $operation_key )
					|| ! YSPaymentMerchantTradeNo::remember( $detail, 'newebpay', $operation_key, $number ) ) {
					$decision = YSPaymentDetailStore::STALE;
					return null;
				}
				$selected = [ 'number' => $number, 'fallback' => $fallback ];
				return $detail;
			},
			YSPaymentDetailStore::DEFAULT_MAX_ATTEMPTS,
			true,
			[],
			'pending',
			[ 'gateway_id', 'payment_method', 'order_number', 'total' ]
		);
		if ( ! $result->is_persisted() || '' === $selected['number']
			|| ! YSPaymentMerchantTradeNo::index_issued_reference( $order_id, 'newebpay', $selected['number'] ) ) {
			return [ 'number' => '', 'fallback' => false ];
		}
		return $selected;
	}

	/**
	 * 把這次送給藍新的商店訂單編號綁到目前的付款嘗試（Core 共用 CAS，保留別人寫的鍵）。
	 *
	 * 在 CAS 讀到的最新列上確認：仍在這次派送、訂單仍待付款、付款嘗試是藍新這個付款方式、
	 * operation key 對得上。同一句寫 gateway_id、payment_method 兩欄，
	 * 並清掉上一輪藍新嘗試的四個去重鍵（`_ys_` 開頭走不了 Core 的歸檔 filter）。
	 * 訂單的交易編號欄（gateway_trade_no）：取號類照舊先寫商店訂單編號；當場付款的留空，等藍新交易編號（1.1.3 起，
	 * YSNewebpayLatePaid::leaves_trade_column_blank()），欄位已有別的值就不綁。
	 * 寫不進去就回 false，呼叫端不得給表單。
	 */
	private function bind_merchant_order_no( int $order_id, string $merchant_order_no, bool $test_mode, int $amount ): bool {
		$gateway_id    = $this->get_id();
		$method_key    = $this->method_key;
		$operation_key = YSPaymentDispatch::current_operation_key();
		$leaves_blank  = YSNewebpayLatePaid::leaves_trade_column_blank( $gateway_id, YSPaymentDetailStore::read( $order_id ) ?? [] );
		$columns       = [
			'gateway_id'     => $gateway_id,
			'payment_method' => $gateway_id,
		];
		if ( ! $leaves_blank ) {
			$columns['gateway_trade_no'] = $merchant_order_no;
		}

		$result = YSPaymentDetailStore::mutate(
			$order_id,
			static function ( array $payment_detail, int $cas_attempt, &$decision, ?object $fresh_row = null ) use ( $order_id, $gateway_id, $method_key, $merchant_order_no, $operation_key, $test_mode, $amount, $leaves_blank ): ?array {
				unset( $cas_attempt );
				if ( YSPaymentDispatch::current_order_id() !== $order_id
					|| $leaves_blank !== YSNewebpayLatePaid::leaves_trade_column_blank( $gateway_id, $payment_detail )
					|| ( $leaves_blank && ! in_array( (string) ( $fresh_row->gateway_trade_no ?? '' ), [ '', $merchant_order_no ], true ) )
					|| ( is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] )
						&& ( $amount !== (int) round( YSPriceHelper::round( (float) ( $fresh_row->total ?? 0 ) ) )
						|| ! YSPaymentMerchantTradeNo::issued( $payment_detail, 'newebpay', $merchant_order_no )
						|| ! YSPaymentMerchantTradeNo::remember( $payment_detail, 'newebpay', $operation_key, $merchant_order_no ) ) )
					|| ! YSNewebpayPaymentAttempt::can_bind( $order_id, $fresh_row, $payment_detail, $gateway_id, $merchant_order_no, $operation_key ) ) {
					$decision = YSPaymentDetailStore::STALE;
					return null;
				}

				foreach ( YSNewebpayPaymentAttempt::DEDUP_KEYS as $key ) {
					unset( $payment_detail[ $key ] );
				}

				$payment_detail['newebpay_merchant_order_no'] = $merchant_order_no;
				$payment_detail['newebpay_method']            = $method_key;
				$payment_detail['newebpay_test_mode']         = $test_mode ? '1' : '0';
				$payment_detail['newebpay_form_created_at']   = current_time( 'mysql' );
				$payment_detail['mer_trade_no']               = $merchant_order_no;
				$payment_detail['payment_provider']           = 'newebpay';
				$payment_detail[ YSNewebpayPaymentAttempt::OPERATION_KEY ] = $operation_key;
				$decision = 'newebpay_identity_bound';
				return $payment_detail;
			},
			YSPaymentDetailStore::DEFAULT_MAX_ATTEMPTS,
			true,
			$columns,
			'pending',
			is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] )
				? [ 'gateway_id', 'payment_method', 'gateway_trade_no', 'total' ]
				: [ 'gateway_id', 'payment_method', 'gateway_trade_no' ]
		);

		if ( $result->is_persisted() ) {
			return true;
		}

		YSLogger::error( 'newebpay', '藍新商店訂單編號綁定付款嘗試失敗，未產生付款表單', [
			'order_id'          => $order_id,
			'merchant_order_no' => $merchant_order_no,
			'outcome'           => $result->get_outcome(),
			'decision'          => (string) $result->get_decision(),
		] );

		return false;
	}

	/** 走信用卡退款 API（請退款、取消授權）的付款方式。Apple Pay 是信用卡一次付清（手冊 NDNF-1.1.9 p.57 註 1、p.65），不是電子錢包。 */
	private function refunds_as_credit_card(): bool {
		return in_array( $this->method_key, [ 'credit', 'inst', 'applepay' ], true );
	}

	/**
	 * 自動金流退款能力宣告（core v2.56.4 退款能力協定）——**方法級**：
	 * 白名單必須與 process_refund() 的支援清單一致（credit／inst／linepay／applepay
	 * 具真實退款 API；ATM／CVS／barcode 在 process_refund 內明確拒絕＝人工退款，
	 * 宣告 false 讓後台顯示「訂單退款≠金流退款」警示）。
	 */
	public function supports_gateway_refund(): bool {
		return in_array( $this->method_key, [ 'credit', 'inst', 'linepay', 'applepay' ], true );
	}

	public function process_refund( int $order_id, float $amount, string $reason = '', array $context = [] ): array {
		// pre-send 業務拒絕（金流未動）→ outcome=rejected_terminal（可安全重試）。
		// 字面值＝與 core YSRefundHandler::REFUND_OUTCOME_* 契約一致。
		$order = YSOrder::find( $order_id );
		if ( ! $order ) {
			return [
				'success' => false,
				'outcome' => 'rejected_terminal',
				'message' => '找不到訂單。',
			];
		}

		if ( ! in_array( $this->method_key, [ 'credit', 'inst', 'linepay', 'applepay' ], true ) ) {
			return [
				'success' => false,
				'outcome' => 'rejected_terminal',
				'message' => '此藍新付款方式不支援線上退款。',
			];
		}

		$refund_amount = (int) round( $amount );
		if ( $refund_amount <= 0 ) {
			return [
				'success' => false,
				'outcome' => 'rejected_terminal',
				'message' => '退款金額無效。',
			];
		}

		$payment_detail = json_decode( (string) ( $order->payment_detail ?? '{}' ), true );
		if ( ! is_array( $payment_detail ) ) {
			$payment_detail = [];
		}

		// 退款用目前付款嘗試綁定的號碼；舊嘗試或別家金流殘留的號碼不送。
		$merchant_order_no = YSNewebpayPaymentAttempt::current_number( $order_id, $order, $payment_detail );

		if ( '' === $merchant_order_no ) {
			return [
				'success' => false,
				'outcome' => 'rejected_terminal',
				'message' => '缺少藍新商店訂單編號。',
			];
		}

		$refund_request_id = (string) ( $context['refund_request_id'] ?? '' );
		$signature_input   = '' !== $refund_request_id
			? $order_id . '_request_' . $refund_request_id
			: $order_id . '_legacy_' . $refund_amount . '_' . $reason;
		$signature = md5( $signature_input );

		$history = $payment_detail[ self::REFUND_HISTORY_KEY ] ?? [];
		if ( ! is_array( $history ) ) {
			$history = [];
		}

		$replay = $this->replay_from_ledger( $history, $signature, $merchant_order_no );
		if ( null !== $replay ) {
			return $replay;
		}

		// 信用卡（一次付清、分期、Apple Pay）先查這筆交易的請款狀態，再決定送什麼：
		// CloseStatus 0 整筆 → 取消授權；0 部分、1、2、查詢失敗或看不懂 → 不送（金流未動、可重試）；
		// 3（請款完成）→ 照舊送退款。排在冪等檢查之後：同一請求已成功或結果未明時照舊直接回覆或凍結，不再查詢。
		$credit_route = YSNewebpayCreditRefundRouter::ROUTE_REFUND;
		if ( $this->refunds_as_credit_card() ) {
			// 設定不完整時查詢一定失敗，「稍後再試」沒用，直接說要補設定。
			if ( ! $this->get_client()->is_configured() ) {
				return [
					'success' => false,
					'outcome' => 'rejected_terminal',
					'message' => '這次沒有送出退款：藍新金流設定不完整（商店代號、HashKey、HashIV 有缺）。請先到藍新設定頁補齊，再重新退款。',
				];
			}
			$decision    = YSNewebpayCreditRefundRouter::decide(
				$this->get_client()->query_trade(
					$merchant_order_no,
					$this->newebpay_trade_amount( $order, $payment_detail ),
					self::REFUND_QUERY_TIMEOUT
				),
				$merchant_order_no,
				$refund_amount
			);
			$log_context = [
				'order_id'          => $order_id,
				'merchant_order_no' => $merchant_order_no,
				'refund_request_id' => $refund_request_id,
				'route'             => $decision['route'],
				'reason'            => $decision['reason'],
				'close_status'      => $decision['close_status'],
			];
			if ( YSNewebpayCreditRefundRouter::ROUTE_NONE === $decision['route'] ) {
				YSLogger::warning( 'newebpay', '信用卡退款沒有送出（請款狀態不允許，或查不到請款狀態）', $log_context );
				return [
					'success' => false,
					'outcome' => 'rejected_terminal',
					'message' => $decision['message'],
				];
			}
			YSLogger::info( 'newebpay', '信用卡退款分流', $log_context );
			$credit_route = $decision['route'];

			// 查詢期間（最長 REFUND_QUERY_TIMEOUT 秒）付款通知等其他寫入者可能改了 payment_detail。
			// 重讀訂單，之後只把這次的退款紀錄加進「最新」的 payment_detail 寫回，不拿查詢前讀到的整包蓋回去；
			// 也對最新的帳本重新比對同一筆請求（期間已成功或已送出，照舊直接回覆或凍結，不送）。
			// 核心 YSOrder::find() 有請求內快取，不先 forget 會讀到查詢前那一份。
			// 用 is_callable：核心 v2.35.26～v2.35.30 的 forget() 是 private，method_exists 仍回 true、呼叫會中斷；
			// 沒有公開 forget() 的舊核心照舊直接讀。
			if ( is_callable( [ YSOrder::class, 'forget' ] ) ) {
				YSOrder::forget( $order_id );
			}
			$order = YSOrder::find( $order_id );
			if ( ! $order ) {
				return [
					'success' => false,
					'outcome' => 'rejected_terminal',
					'message' => '找不到訂單。',
				];
			}
			$payment_detail = json_decode( (string) ( $order->payment_detail ?? '{}' ), true );
			if ( ! is_array( $payment_detail ) ) {
				$payment_detail = [];
			}
			$history = $payment_detail[ self::REFUND_HISTORY_KEY ] ?? [];
			if ( ! is_array( $history ) ) {
				$history = [];
			}
			$replay = $this->replay_from_ledger( $history, $signature, $merchant_order_no );
			if ( null !== $replay ) {
				return $replay;
			}

			// 1.1.0：查詢期間顧客可能已重付（換了藍新號碼，或改用別家金流）。退款只送目前付款嘗試的號碼，
			// 查詢前算出的號碼在重讀後已不是目前嘗試時，查詢結果屬於舊號碼，退款與取消授權都不送。
			if ( YSNewebpayPaymentAttempt::current_number( $order_id, $order, $payment_detail ) !== $merchant_order_no ) {
				YSLogger::warning( 'newebpay', '信用卡退款沒有送出（查詢期間付款嘗試已更換）', $log_context );
				return [
					'success' => false,
					'outcome' => 'rejected_terminal',
					'message' => '這次沒有送出退款：查詢藍新期間，這張訂單的付款嘗試已經更換（顧客重新付款）。請重新整理訂單、確認目前的付款後再退款。',
				];
			}
		}

		// v2.56.4：pre-send durable attempt——送出**之前**先落盤
		// submitting entry；寫入失敗＝冪等防線不存在，不得送出（金流未動、可安全重試）。
		$refund_order_id = substr( 'YS' . $order_id . 'R' . str_replace( '-', '', wp_generate_uuid4() ), 0, 32 );
		$history[]       = [
			'refund_order_id'   => $refund_order_id,
			'amount'            => $refund_amount,
			'reason'            => $reason,
			'refund_request_id' => $refund_request_id,
			'signature'         => $signature,
			'success'           => false,
			'status'            => 'submitting',
			'message'           => '',
			'requested_at'      => current_time( 'mysql' ),
		];
		if ( YSNewebpayCreditRefundRouter::ROUTE_CANCEL_AUTH === $credit_route ) {
			// 取消授權另記一欄，方便日後核對；退款的紀錄欄位照原本的格式，不改。
			$history[ array_key_last( $history ) ]['provider_action'] = YSNewebpayCreditRefundRouter::ROUTE_CANCEL_AUTH;
		}
		$payment_detail[ self::REFUND_HISTORY_KEY ] = $history;

		if ( ! YSOrder::update( $order_id, [ 'payment_detail' => wp_json_encode( $payment_detail ) ] ) ) {
			YSLogger::error( 'newebpay', '退款 attempt 持久化失敗，已中止（未送出退款請求）', [
				'order_id'          => $order_id,
				'refund_request_id' => $refund_request_id,
			] );
			return [
				'success' => false,
				'outcome' => 'rejected_terminal',
				'message' => YSNewebpayCreditRefundRouter::ROUTE_CANCEL_AUTH === $credit_route
					? '退款請求無法持久化（冪等防線寫入失敗），已中止；未送出藍新取消授權請求，請重試。'
					: '退款請求無法持久化（冪等防線寫入失敗），已中止；未送出藍新退款請求，請重試。',
			];
		}

		$is_cancel_auth = YSNewebpayCreditRefundRouter::ROUTE_CANCEL_AUTH === $credit_route;
		if ( $is_cancel_auth ) {
			$result = $this->get_client()->cancel_credit_card( $merchant_order_no, $refund_amount );
		} else {
			$result = $this->refunds_as_credit_card()
				? $this->get_client()->refund_credit_card( $merchant_order_no, $refund_amount )
				: $this->get_client()->refund_ewallet( YSNewebpayClient::EWALLET_LINE_PAY, $merchant_order_no, $refund_amount );
		}

		// client 的 indeterminate 旗標（timeout／非 2xx）決定失敗落盤的 status——
		// 不明＝維持 'submitting'（同 signature 重試被凍結、不重送）；明確拒絕＝'failed'
		// （可重試）。舊版把 timeout 一律記 'failed' → 同 UUID 重試新 refund_order_id 再送
		// ＝重複退款。
		$is_indeterminate = ! empty( $result['indeterminate'] );

		// 下面三筆 CRITICAL 日誌共用；取消授權多標 provider_action，退款維持原欄位。
		$critical_context = [
			'order_id'        => $order_id,
			'refund_order_id' => $refund_order_id,
		];
		if ( $is_cancel_auth ) {
			$critical_context['provider_action'] = YSNewebpayCreditRefundRouter::ROUTE_CANCEL_AUTH;
		}

		// 送出後把 provider 結果落盤（fresh read——core handler 於本呼叫前後也會寫
		// payment_detail，用 stale array 寫回會洗掉 core 的 finalization ledger）。
		$outcome_saved = false;
		$fresh         = YSOrder::find( $order_id );
		if ( $fresh ) {
			$fresh_detail = json_decode( (string) ( $fresh->payment_detail ?? '{}' ), true );
			if ( is_array( $fresh_detail ) ) {
				$fresh_history = $fresh_detail[ self::REFUND_HISTORY_KEY ] ?? [];
				if ( is_array( $fresh_history ) ) {
					foreach ( $fresh_history as $i => $saved_entry ) {
						if ( ( $saved_entry['refund_order_id'] ?? '' ) === $refund_order_id ) {
							$fresh_history[ $i ]['success'] = ! empty( $result['success'] );
							$fresh_history[ $i ]['status']  = ! empty( $result['success'] )
								? 'done'
								: ( $is_indeterminate ? 'submitting' : 'failed' );
							$fresh_history[ $i ]['message'] = (string) ( $result['message'] ?? '' );

							$fresh_detail[ self::REFUND_HISTORY_KEY ] = $fresh_history;

							$outcome_saved = (bool) YSOrder::update( $order_id, [
								'payment_detail' => wp_json_encode( $fresh_detail ),
							] );
							break;
						}
					}
				}
			}
		}

		if ( ! empty( $result['success'] ) ) {
			// 結果寫失敗但藍新已受理：不得回 false（會被 core 當「金流未動」標
			// aborted）；回 success＋警示訊息，由 core 透傳到後台。
			$note = $outcome_saved ? '' : '⚠ 藍新已受理退款，但本地退款紀錄更新失敗，請於藍新後台核對。';
			if ( '' !== $note && $is_cancel_auth ) {
				// 前一句已說「藍新已受理取消授權」，這裡不再重複。
				$note = '⚠ 本地退款紀錄更新失敗，請於藍新後台核對這筆交易。';
			}
			if ( '' !== $note ) {
				YSLogger::error( 'newebpay', 'CRITICAL: 退款結果落盤失敗（藍新已受理）', $critical_context );
			}
			// 取消授權成功就當退款成功回報，core 照退款成功記帳。
			$done = $is_cancel_auth
				? '藍新已受理取消授權（這筆交易還沒請款，整筆退款改送取消授權）。'
				: '藍新退款請求已送出。';
			if ( $is_cancel_auth && YSNewebpayClient::CANCEL_IN_BATCH === strtoupper( (string) ( $result['data']['Status'] ?? '' ) ) ) {
				$done .= '這筆由銀行批次處理，完成時間依銀行作業，請之後到藍新後台確認。';
			}
			return [
				'success'        => true,
				'transaction_id' => $merchant_order_no,
				'message'        => trim( $done . ( '' === $note ? '' : ' ' . $note ) ),
			];
		}

		// 結果不明（timeout／非 2xx）→ outcome=indeterminate，core 維持凍結、
		// 禁重送；entry 已落 'submitting'（或落盤失敗仍停 submitting）＝同 id 重試被凍結。
		// 字面值＝與 core YSRefundHandler::REFUND_OUTCOME_* 契約一致。
		if ( $is_indeterminate ) {
			YSLogger::error( 'newebpay', 'CRITICAL: 退款結果未明（傳輸中斷/非 2xx）— 本單凍結待人工核定', $critical_context );
			if ( $is_cancel_auth ) {
				// 多回 frozen_message，讓店家看到這次送的是取消授權、要到藍新後台核對什麼。
				return [
					'success'        => false,
					'outcome'        => 'indeterminate',
					'message'        => self::CANCEL_AUTH_FROZEN_MESSAGE,
					'frozen_message' => self::CANCEL_AUTH_FROZEN_MESSAGE,
				];
			}
			return [
				'success' => false,
				'outcome' => 'indeterminate',
				'message' => '藍新退款結果未明（傳輸中斷或伺服器未回覆），為避免重複退款已凍結；請於藍新後台核對後人工核定。',
			];
		}

		// provider 明確拒絕（HTTP 2xx 但業務碼失敗）＝金流未動、可安全重試。
		if ( ! $outcome_saved ) {
			// 拒絕結果寫失敗 → entry 停留 submitting（同 id 之後會被凍結）——保守方向，
			// 寧可要求人工核對，不冒重送風險。
			YSLogger::error( 'newebpay', 'CRITICAL: 退款拒絕結果落盤失敗（entry 停留 submitting，同請求將凍結）', $critical_context );
		}

		if ( YSNewebpayClient::CAPTURE_IN_PROGRESS === strtoupper( (string) ( $result['data']['Status'] ?? '' ) ) ) {
			// 查詢之後、送出之前開始請款：和查詢就看到請款中時同一句，告訴店家等一下再退。藍新原文在日誌。
			return [
				'success' => false,
				'outcome' => 'rejected_terminal',
				'message' => YSNewebpayCreditRefundRouter::CAPTURE_PENDING_MESSAGE,
			];
		}

		if ( $is_cancel_auth ) {
			// 藍新原文自帶的句尾標點先拿掉，避免「。。」。
			$provider_message = trim( (string) preg_replace( '/[。．.！!？?\s]+$/u', '', trim( (string) ( $result['message'] ?? '' ) ) ) );
			return [
				'success' => false,
				'outcome' => 'rejected_terminal',
				'message' => ( '' === $provider_message ? '藍新拒絕取消授權。' : '藍新拒絕取消授權：' . $provider_message . '。' )
					. '這次沒有退款；請到藍新後台確認這筆交易狀態後再試。',
			];
		}

		return [
			'success' => false,
			'outcome' => 'rejected_terminal',
			'message' => (string) ( $result['message'] ?? '藍新退款失敗。' ),
		];
	}

	/**
	 * 帳本裡同一筆退款請求（同 signature）先前的結果：已成功 → 直接回已處理；
	 * 已送出但結果未落盤（submitting）→ 凍結。其他情況回 null，照常往下走。
	 * 查詢前、查詢後重讀訂單都用這一段，兩次判斷相同。
	 *
	 * @param array<int|string,mixed> $history
	 * @return array<string,mixed>|null
	 */
	private function replay_from_ledger( array $history, string $signature, string $merchant_order_no ): ?array {
		foreach ( $history as $entry ) {
			if ( ( $entry['signature'] ?? '' ) !== $signature ) {
				continue;
			}
			if ( ! empty( $entry['success'] ) ) {
				return [
					'success'        => true,
					'transaction_id' => (string) ( $entry['refund_order_id'] ?? $merchant_order_no ),
					'message'        => '退款已處理。',
				];
			}
			// v2.56.4：同 signature 先前已送出但結果未落盤
			//（submitting）→ 凍結：可能已在藍新端退款，重送＝重複退款。
			//（舊資料無 status 欄位＝明確失敗過的 attempt，不在此攔、可重試。）
			if ( 'submitting' === (string) ( $entry['status'] ?? '' ) ) {
				// 先前已送出未落盤＝結果不明 → indeterminate（core 亦凍結）。
				return [
					'success' => false,
					'outcome' => 'indeterminate',
					'message' => '此退款請求先前已送出但結果未落盤，為避免重複退款已凍結；請先於藍新後台核對實際狀態，再人工核定處理。',
				];
			}
		}

		return null;
	}

	protected function get_client(): YSNewebpayClient {
		if ( null === $this->client_instance ) {
			$this->client_instance = new YSNewebpayClient();
		}

		return $this->client_instance;
	}

	/** 刷卡的付款方式送給藍新的交易有效秒數（TradeLimit）；沒有設定就不送，藍新不限制。 @return array<string,string> */
	protected function card_time_limit(): array {
		$seconds = (string) YSNewebpaySettings::clean_time_limit( 'credit_seconds', YSNewebpaySettings::get( 'credit_seconds' ) );

		return '' !== $seconds ? [ 'TradeLimit' => $seconds ] : [];
	}

	/** 繳費有效期限（ExpireDate）。藍新把取號那一天算第 1 天、最多 180 天，所以最晚是 179 天後的那一天。 */
	protected function expire_date_from_setting( string $alias ): string {
		$days = min( 179, max( 1, (int) YSNewebpaySettings::get( $alias, '3' ) ) );

		return wp_date( 'Ymd', time() + ( $days * DAY_IN_SECONDS ) );
	}

	private function build_merchant_order_no( int $order_id ): string {
		return substr( 'YS' . $order_id . 'T' . time(), 0, 30 );
	}

	private function build_item_desc( object $order ): string {
		$order_number = (string) ( $order->order_number ?? $order->id ?? '' );
		$desc         = 'YS CART Order ' . $order_number;
		$desc         = preg_replace( '/[^\pL\pN\s\-_#]/u', '', $desc ) ?: 'YS CART Order';

		return mb_substr( trim( $desc ), 0, 50 );
	}

	private function extract_email( object $order ): string {
		foreach ( [ 'billing_email', 'customer_email', 'email' ] as $field ) {
			$email = (string) ( $order->{$field} ?? '' );
			if ( is_email( $email ) ) {
				return $email;
			}
		}

		return (string) get_option( 'admin_email', '' );
	}

	/**
	 * 查詢交易（QueryTradeInfo）要帶的金額，要等於當初送給藍新的交易金額。
	 * 先用付款通知記下的藍新金額（paid_amount）；沒有就照 process_payment() 建單時的算法用訂單總額。
	 *
	 * @param array<string,mixed> $payment_detail
	 */
	private function newebpay_trade_amount( object $order, array $payment_detail ): int {
		$paid = $payment_detail['paid_amount'] ?? null;
		if ( is_numeric( $paid ) && (float) $paid >= 1 ) {
			return (int) round( (float) $paid );
		}

		return (int) round( YSPriceHelper::round( (float) ( $order->total ?? 0 ) ) );
	}
}
