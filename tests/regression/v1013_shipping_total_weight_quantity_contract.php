<?php
/**
 * 藍新物流的最高重量，要用和 YS CART 核心同一個總重口徑：每列單件重量乘數量。
 *
 * 核心交給 is_available() 的列有兩種形狀，重量都由核心依商品補成單件重量（weight，公斤）與 weight_known：
 * - 購物車 session 列：{ product_id, variant_id, price, qty, … }，沒有 quantity
 *   （核心 YSCartHandler 的購物車列、YSCheckoutAvailabilityService::with_server_weight_authority）。
 * - 結帳明細列：{ quantity, unit_price, line_total, … }，沒有 qty（核心 YSCheckoutService::get_checkout_items_with_details）。
 * 重量讀不到時核心給 weight 0.0、weight_known false，PayUni 照 0 算，不另外猜重量。
 *
 * 這支測具直接載入外掛的物流類別，用假的設定表驅動 get_option()，驗 is_available() 的最高重量判斷。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1013_shipping_total_weight_quantity_contract.php [外掛根目錄]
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
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShippingOkC2C;

	define('ABSPATH', __DIR__);
	define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');

	// 假的設定表：照 get_option() 原本的 SQL 形狀查 shipping_{方式 ID}_{鍵}。
	final class YSTotalWeightFakeWpdb {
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
	require $root . '/src/Shipping/Newebpay/YSNewebpayShippingOkC2C.php';

	$wpdb = new YSTotalWeightFakeWpdb();
	$wpdb->settings = [
		// 7-ELEVEN C2C：最高重量 10 公斤。
		'shipping_ys_ec_newebpay_ship_711_c2c_max_weight' => '10',
		// 全家 C2C：沒存最高重量，用類別預設 5 公斤。
		// OK mart C2C：最高重量 0＝不限制。
		'shipping_ys_ec_newebpay_ship_ok_c2c_max_weight'  => '0',
	];

	$seven  = new YSNewebpayShipping711C2C();
	$family = new YSNewebpayShippingFamilyC2C();
	$ok     = new YSNewebpayShippingOkC2C();

	// 購物車 session 列（核心 YSCartHandler）：數量在 qty，經核心投影後帶單件重量。
	$session_line = static function (float $weight, int $qty, bool $known = true): array {
		return [
			'product_id'      => 101,
			'variant_id'      => 0,
			'title'           => '測試商品',
			'variant_label'   => '',
			'sku'             => 'TEST-SKU',
			'price'           => 100.0,
			'original_price'  => 100.0,
			'qty'             => $qty,
			'image'           => '',
			'is_subscription' => false,
			'weight'          => $weight,
			'weight_known'    => $known,
		];
	};
	// 結帳明細列（核心 YSCheckoutService）：數量在 quantity。
	$checkout_row = static function (float $weight, int $quantity): array {
		return [
			'cart_key'     => 'k1',
			'product_id'   => 102,
			'variant_id'   => null,
			'quantity'     => $quantity,
			'unit_price'   => 100.0,
			'line_total'   => 100.0 * $quantity,
			'weight'       => $weight,
			'weight_known' => true,
		];
	};
	$available = static fn (object $method, array $items): bool => $method->is_available(['cart_items' => $items]);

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

	// 1. qty 大於 1（購物車 session 列）：單件重量乘 qty。
	$check('session 列 4kg×qty3＝12kg 超過 10kg 不顯示', false, $available($seven, [$session_line(4.0, 3)]));
	$check('session 列 6kg×qty2＝12kg 超過 10kg 不顯示', false, $available($seven, [$session_line(6.0, 2)]));
	$check('session 列 5kg×qty2＝10kg 等於上限仍顯示', true, $available($seven, [$session_line(5.0, 2)]));
	$check('session 列 3kg×qty3＝9kg 未達上限顯示', true, $available($seven, [$session_line(3.0, 3)]));
	$check('物件列 4kg×qty3＝12kg 超過 10kg 不顯示', false, $available($seven, [(object) ['price' => 100.0, 'qty' => 3, 'weight' => 4.0]]));
	// 核心的重量由公克換成公斤，多半是小數；不能先截成整數再乘。
	$check('小數重量 3.4kg×qty3＝10.2kg 超過 10kg 不顯示', false, $available($seven, [$session_line(3.4, 3)]));
	$check('小數重量 3.3kg×qty3＝9.9kg 未達上限顯示', true, $available($seven, [$session_line(3.3, 3)]));
	$check('小數重量 1.7kg×quantity3＝5.1kg 超過全家預設 5kg 不顯示', false, $available($family, [$checkout_row(1.7, 3)]));

	// 2. 只有 quantity（結帳明細列）。
	$check('結帳列 4kg×quantity3＝12kg 超過 10kg 不顯示', false, $available($seven, [$checkout_row(4.0, 3)]));
	$check('結帳列 4kg×quantity2＝8kg 未達上限顯示', true, $available($seven, [$checkout_row(4.0, 2)]));
	$check('quantity 與 qty 同值時只乘一次', false, $available($seven, [['quantity' => 3, 'qty' => 3, 'price' => 100.0, 'weight' => 4.0]]));
	$check('quantity 與 qty 同值時未超過仍顯示', true, $available($seven, [['quantity' => 2, 'qty' => 2, 'price' => 100.0, 'weight' => 5.0]]));

	// 3. 兩種列混在一起：各自乘自己的數量再加總。
	$check('session 3kg×2＋結帳 3kg×2＝12kg 不顯示', false, $available($seven, [$session_line(3.0, 2), $checkout_row(3.0, 2)]));

	// 4. qty 和 quantity 都沒有：算 1 件。
	$check('沒有數量欄 4kg 算 1 件顯示', true, $available($seven, [['price' => 100.0, 'weight' => 4.0]]));
	$check('沒有數量欄 11kg 算 1 件超過不顯示', false, $available($seven, [['price' => 100.0, 'weight' => 11.0]]));
	$check('qty 為 0 至少算 1 件（11kg 超過不顯示）', false, $available($seven, [$session_line(11.0, 0)]));

	// 5. 重量缺值：照 0 算，不另外猜重量。
	$check('沒有 weight 欄 qty20 照 0 算仍顯示', true, $available($seven, [['price' => 100.0, 'qty' => 20]]));
	$check('核心讀不到重量（weight 0、weight_known false）qty20 仍顯示', true, $available($seven, [$session_line(0.0, 20, false)]));
	$check('重量缺值的列不影響其他列的超重判斷', false, $available($seven, [['price' => 100.0, 'qty' => 20], $session_line(4.0, 3)]));

	// 6. 方式各自的上限：沒存設定用類別預設，0 表示不限制。
	$check('全家預設 5kg：3kg×qty2＝6kg 不顯示', false, $available($family, [$session_line(3.0, 2)]));
	$check('全家預設 5kg：2kg×qty2＝4kg 顯示', true, $available($family, [$session_line(2.0, 2)]));
	$check('OK mart 上限 0 不限制：50kg×qty10 仍顯示', true, $available($ok, [$session_line(50.0, 10)]));

	// 7. 空購物車。
	$check('空購物車仍顯示', true, $available($seven, []));

	$check('設定只照 shipping_{方式 ID}_{鍵} 查', [], $wpdb->unexpected);

	echo "RESULT PASS={$passed} FAIL={$failed}\n";
	exit($failed > 0 ? 1 : 0);
}
