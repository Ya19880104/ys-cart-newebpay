<?php
/**
 * 藍新物流的免運門檻與最高金額，要用和 YS CART 核心同一個商品小計口徑。
 *
 * 核心交給物流的列有三種形狀：
 * - 結帳收費與物流卡試算：只有 line_total 的合成列 [ [ 'line_total' => 小計 ] ]
 *   （核心 YSCheckoutHandler::calculate_shipping_cost、YSCheckoutAvailabilityService::checkout_shipping_cost）。
 *   這個小計是折扣引擎之前的商品小計，折扣不從門檻扣掉。
 * - 訂閱報價列：同時帶 price／quantity／qty 與字串金額 line_total。
 * - 購物車 session 列：{ price, qty }；結帳列：{ unit_price, quantity, line_total }。
 *
 * 這支測具直接載入外掛的物流類別，用假的設定表驅動 get_option()，驗 calculate_cost() 與 is_available()。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1013_shipping_free_threshold_subtotal_contract.php [外掛根目錄]
 */

declare(strict_types=1);

namespace YangSheep\Ecommerce\Shipping {
	interface YSShippingInterface {}
}

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	// 只在測試程序中取代設定讀取：全域與方式開關都開、商店金鑰都有值。
	final class YSNewebpaySettings {
		public static function is_logistics_method_enabled(string $method_id): bool {
			return true;
		}

		public static function is_global_enabled(): bool {
			return true;
		}

		public static function get(string $key, mixed $default = ''): mixed {
			return 'TEST-' . $key;
		}
	}
}

namespace {
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipping711C2C;
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShippingFamilyC2C;

	define('ABSPATH', __DIR__);
	define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');

	// 假的設定表：照 get_option() 原本的 SQL 形狀查 shipping_{方式 ID}_{鍵}。
	final class YSFreeShippingFakeWpdb {
		public string $prefix = 'wp_';
		/** @var array<string,string> */
		public array $settings = [];
		/** @var array<int,string> */
		public array $unexpected = [];

		public function prepare(string $sql, string ...$args): string {
			return str_replace('%s', "'" . ($args[0] ?? '') . "'", $sql);
		}

		public function get_var(string $sql): ?string {
			if (1 !== preg_match("/^SELECT setting_value FROM wp_ys_ec_settings WHERE setting_key = '([^']*)'$/", $sql, $m)) {
				$this->unexpected[] = $sql;
				return null;
			}
			return $this->settings[$m[1]] ?? null;
		}
	}

	$root = $argv[1] ?? dirname(__DIR__, 2);
	require $root . '/src/Shipping/Newebpay/YSNewebpayShipping.php';
	require $root . '/src/Shipping/Newebpay/YSNewebpayShipping711C2C.php';
	require $root . '/src/Shipping/Newebpay/YSNewebpayShippingFamilyC2C.php';

	$wpdb = new YSFreeShippingFakeWpdb();
	// 7-ELEVEN C2C：運費 60、免運門檻 1000、最高金額 20000（設定表存的是字串）。
	$wpdb->settings = [
		'shipping_ys_ec_newebpay_ship_711_c2c_base_fee'       => '60',
		'shipping_ys_ec_newebpay_ship_711_c2c_free_threshold' => '1000',
		'shipping_ys_ec_newebpay_ship_711_c2c_max_amount'     => '20000',
		// 全家 C2C：運費 75，沒有設免運門檻。
		'shipping_ys_ec_newebpay_ship_family_c2c_base_fee'    => '75',
	];

	$seven  = new YSNewebpayShipping711C2C();
	$family = new YSNewebpayShippingFamilyC2C();

	$passed = 0;
	$failed = 0;
	$check  = static function (string $label, mixed $expected, mixed $actual) use (&$passed, &$failed): void {
		if ($expected === $actual) {
			++$passed;
			echo "PASS {$label}\n";
			return;
		}
		++$failed;
		echo 'FAIL ' . $label . '（預期 ' . var_export($expected, true) . '，實得 ' . var_export($actual, true) . "）\n";
	};

	// 1. 核心結帳收費交的合成列：只有 line_total。
	$check('合成列小計達門檻免運', 0.0, $seven->calculate_cost([['line_total' => 1000.0]]));
	$check('合成列小計超過門檻免運', 0.0, $seven->calculate_cost([['line_total' => 1500.0]]));
	$check('合成列小計未達門檻收運費', 60.0, $seven->calculate_cost([['line_total' => 999.0]]));

	// 2. 只有 line_total、沒有 price 的品項。
	$check('多列只有 line_total 合計達門檻免運', 0.0, $seven->calculate_cost([['line_total' => 400.0], ['line_total' => 600.0]]));
	$check('多列只有 line_total 合計未達門檻收運費', 60.0, $seven->calculate_cost([['line_total' => 400.0], ['line_total' => 599.0]]));
	$check('line_total 是字串金額照數字算', 0.0, $seven->calculate_cost([['line_total' => '1000.00']]));
	$check('line_total 已是整列金額不再乘數量（達門檻）', 0.0, $seven->calculate_cost([['quantity' => 3, 'line_total' => 1000.0]]));
	$check('line_total 已是整列金額不再乘數量（未達門檻）', 60.0, $seven->calculate_cost([['quantity' => 3, 'line_total' => 400.0]]));
	$check('物件列只有 line_total 也讀得到', 0.0, $seven->calculate_cost([(object) ['line_total' => 1000.0]]));
	$check('同列有 price 與 line_total 時以 line_total 為準', 0.0, $seven->calculate_cost([['price' => 400.0, 'quantity' => 2, 'line_total' => 1000.0]]));

	// 3. 有折扣時的口徑：門檻比的是折扣前的商品小計，折扣分攤不從門檻扣掉（核心在折扣引擎之前就算運費）。
	$discounted = [
		'unit_price'           => 500.0,
		'quantity'             => 2,
		'line_total'           => 1000.0,
		'discount_apportioned' => 200.0,
		'coupon_apportioned'   => 100.0,
		'tier_apportioned'     => 50.0,
		'credit_apportioned'   => 30.0,
	];
	$check('有折扣分攤時以折扣前小計判門檻（達標免運）', 0.0, $seven->calculate_cost([$discounted]));
	$discounted['line_total'] = 999.0;
	$check('有折扣分攤時折扣前小計未達門檻照收', 60.0, $seven->calculate_cost([$discounted]));

	// 4. 沒有 line_total 時退回單價乘數量（價格欄 price／unit_price、數量欄 quantity／qty）。
	$check('購物車列 price 與 qty 乘起來達門檻', 0.0, $seven->calculate_cost([['price' => 500.0, 'qty' => 2]]));
	$check('結帳列 unit_price 與 quantity 乘起來達門檻', 0.0, $seven->calculate_cost([['unit_price' => 500.0, 'quantity' => 2]]));
	$check('price 與 quantity 乘起來達門檻', 0.0, $seven->calculate_cost([['price' => 500.0, 'quantity' => 2]]));
	$check('price 與 quantity 乘起來未達門檻', 60.0, $seven->calculate_cost([['price' => 499.0, 'quantity' => 2]]));
	$check('line_total 不是數字時退回單價乘數量', 0.0, $seven->calculate_cost([['line_total' => '', 'price' => 500.0, 'quantity' => 2]]));
	$check('物件列 price 與 quantity 乘起來達門檻', 0.0, $seven->calculate_cost([(object) ['price' => 500.0, 'quantity' => 2]]));

	// 5. 空購物車：小計 0，沒達門檻，照收基本運費。
	$check('空購物車照收運費', 60.0, $seven->calculate_cost([]));
	$check('空購物車仍可選這個物流', true, $seven->is_available(['cart_items' => []]));

	// 6. 沒設免運門檻的方式：不論小計多少都照收自己的運費；兩個方式各讀各的設定鍵。
	$check('沒設門檻的方式大額仍收運費', 75.0, $family->calculate_cost([['line_total' => 50000.0]]));
	$check('沒設門檻的方式空購物車收運費', 75.0, $family->calculate_cost([]));

	// 7. 最高金額和免運門檻用同一個小計。
	$check('合成列超過最高金額時不可選', false, $seven->is_available(['cart_items' => [['line_total' => 30000.0]]]));
	$check('合成列等於最高金額時可選', true, $seven->is_available(['cart_items' => [['line_total' => 20000.0]]]));
	$check('購物車列 price 乘 qty 超過最高金額時不可選', false, $seven->is_available(['cart_items' => [['price' => 15000.0, 'qty' => 2]]]));

	$check('設定只照 shipping_{方式 ID}_{鍵} 查', [], $wpdb->unexpected);

	echo "RESULT PASS={$passed} FAIL={$failed}\n";
	exit($failed > 0 ? 1 : 0);
}
