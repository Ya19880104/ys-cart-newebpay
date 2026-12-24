<?php

declare(strict_types=1);

namespace YangSheep\Ecommerce\DTOs {
	final class YSPaymentDetailDTO {
		public function __construct(public array $fields) {}

		public static function from_legacy_array(array $fields, string $gateway_id): self {
			return new self($fields);
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;

	interface YSPaymentReconcilerInterface {}

	final class YSPaymentReconcileResult {
		private function __construct(
			public string $action,
			public ?YSPaymentDetailDTO $detail = null,
			public string $status = '',
			public array $raw = [],
			public array $observation = [],
		) {}

		public function with_observation(array $observation): self {
			$this->observation = $observation;
			return $this;
		}

		public static function paid(YSPaymentDetailDTO $detail, string $message, array $data): self {
			return new self('paid', $detail, 'processing');
		}

		public static function offline_pending(YSPaymentDetailDTO $detail, string $message, array $data): self {
			return new self('offline_pending', $detail, 'offline_payment');
		}

		public static function hold(string $message, ?YSPaymentDetailDTO $detail, array $data): self {
			return new self('hold', $detail);
		}

		public static function failed(YSPaymentDetailDTO $detail, string $target, string $message, array $data): self {
			return new self('failed', $detail, $target, $data);
		}

		public static function error(string $message, ?YSPaymentDetailDTO $detail, array $data): self {
			return new self('error', $detail);
		}

		public static function unsupported(string $message): self {
			return new self('unsupported');
		}
	}
}

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	// 只在測試程序中取代供應商連線，記錄實際補查的商店單號與金額。
	final class YSNewebpayClient {
		public array $response = [];
		public array $calls = [];

		public function query_trade(string $merchant_order_no, int $amount): array {
			$this->calls[] = [$merchant_order_no, $amount];
			return $this->response;
		}

		public static function extract_result_value(array $payload, string $key, string $fallback = ''): string {
			$result = $payload['Result'] ?? null;
			if (is_array($result) && array_key_exists($key, $result)) {
				return (string) $result[$key];
			}
			return array_key_exists($key, $payload) ? (string) $payload[$key] : $fallback;
		}
	}
}

namespace {
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayClient;
	use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentReconciler;

	define('ABSPATH', __DIR__);
	$root = $argv[1] ?? dirname(__DIR__, 2);
	require $root . '/src/Gateway/Newebpay/YSNewebpayPaymentReconciler.php';

	$client = new YSNewebpayClient();
	$reconciler = new YSNewebpayPaymentReconciler($client);
	$passed = 0;
	$failed = 0;
	$check = static function (string $label, bool $ok) use (&$passed, &$failed): void {
		if ($ok) {
			++$passed;
			echo "PASS {$label}\n";
		} else {
			++$failed;
			echo "FAIL {$label}\n";
		}
	};

	$payment_methods = [
		'VACC' => 'atm',
		'CVS' => 'cvs',
		'BARCODE' => 'barcode',
		'CREDIT' => 'credit',
	];

	// 對帳器交回決定，入帳由核心執行。這裡同一筆訂單依序測待核、已付與拒絕狀態。
	foreach ($payment_methods as $type => $method) {
		$order = (object) [
			'gateway_id' => 'ys_ec_newebpay_' . $method,
			'total' => 120,
			'payment_detail' => json_encode(['newebpay_merchant_order_no' => 'TEST-ORDER-' . $method]),
		];
		$result_fields = [
			'PaymentType' => $type,
			'MerchantOrderNo' => 'TEST-ORDER-' . $method,
			'TradeNo' => 'TEST-TRADE-' . $method,
			'Amt' => 120,
		];
		if ('CREDIT' === $type) {
			// 補查的付款判式即使有時間也仍須明示交易狀態。
			$result_fields['PayTime'] = '2026-01-01 00:01:00';
		}
		$query = static function (array $extra = [], bool $success = true) use ($client, $reconciler, $order, $result_fields) {
			$client->response = [
				'success' => $success,
				'data' => ['Status' => 'SUCCESS', 'Result' => $result_fields + $extra],
			];
			return $reconciler->reconcile($order);
		};

		$held = $query();
		$check($type . ' 缺交易狀態維持待核', 'hold' === $held->action && '' === $held->status);
		$empty = $query(['TradeStatus' => '']);
		$check($type . ' 空交易狀態維持待核', 'hold' === $empty->action && '' === $empty->status);

		$paid = $query(['TradeStatus' => '1']);
		$check(
			$type . ' 同單確認已繳並傳遞金額及藍新交易編號',
			'paid' === $paid->action && 'processing' === $paid->status
			&& 120.0 === ($paid->detail->fields['paid_amount'] ?? null)
			&& $result_fields['TradeNo'] === ($paid->detail->fields['trade_no'] ?? null)
			&& $result_fields['TradeNo'] === ($paid->detail->fields['gateway_trade_no'] ?? null)
			&& $result_fields['MerchantOrderNo'] === ($paid->detail->fields['mer_trade_no'] ?? null)
		);

		$unpaid = $query(['TradeStatus' => '0']);
		$expected = 'CREDIT' === $type ? ['hold', ''] : ['offline_pending', 'offline_payment'];
		$check($type . ' 明示未付維持既有分類', $expected === [$unpaid->action, $unpaid->status]);

		// 沒有付成：YS CART 核對回覆最外層的金額與藍新交易編號，都和訂單相同才收下，訂單才關得掉。
		foreach (['2' => '付款失敗', '3' => '取消'] as $trade_status => $what) {
			$not_paid = $query(['TradeStatus' => (string) $trade_status]);
			$check(
				$type . ' ' . $what . '：帶上金額請 YS CART 關單',
				'failed' === $not_paid->action && 'cancelled' === $not_paid->status
				&& '120' === ($not_paid->raw['TradeAmt'] ?? null) && 120.0 === ($not_paid->detail->fields['paid_amount'] ?? null)
				&& 'SUCCESS' === ($not_paid->raw['Status'] ?? null)
			);
		}
		foreach ([
			'訂單總額有小數' => ['total' => 120.4],
			'交易編號欄還是商店訂單編號' => ['gateway_trade_no' => $result_fields['MerchantOrderNo']],
		] as $what => $change) {
			$kept  = clone $order;
			$order = (object) ($change + (array) $kept);
			$client->response['data']['Result']['TradeStatus'] = '2';
			$waiting = $reconciler->reconcile($order);
			$order   = $kept;
			$check(
				$type . ' ' . $what . '：YS CART 不會收，回沒有付款、照等候次數關單',
				'hold' === $waiting->action && ['return_state' => 'unpaid', 'kind' => 'unpaid'] === $waiting->observation
			);
		}
		$known = $query(['TradeStatus' => '2']);
		$order->gateway_trade_no = $result_fields['TradeNo'];
		$same = $reconciler->reconcile($order);
		unset($order->gateway_trade_no);
		$check($type . ' 交易編號欄就是藍新交易編號時照常關單', 'failed' === $known->action && 'failed' === $same->action);
		$client->calls = array_slice($client->calls, 0, 4);

		$cancelled = $query(['TradeStatus' => '3']);
		$error = $query(['TradeStatus' => '1'], false);
		$check(
			$type . ' 取消及查詢失敗不入帳',
			'failed' === $cancelled->action && 'cancelled' === $cancelled->status
			&& 'error' === $error->action && '' === $error->status
		);
		$check(
			$type . ' 補查始終傳原商店單號與金額',
			array_fill(0, 6, [$result_fields['MerchantOrderNo'], 120]) === $client->calls
		);
		$client->calls = [];
	}

	echo "RESULT PASS={$passed} FAIL={$failed}\n";
	exit($failed > 0 ? 1 : 0);
}
