<?php
/**
 * 版本號、更新日誌與後台免運門檻說明（1.0.13 建立，1.1.0 整併時把版本下限釘到 1.1.0）。
 *
 * - 外掛標頭 Version 與常數 YS_CART_NEWEBPAY_VERSION 相同，且至少 1.1.0。
 * - CHANGELOG.md 最上面一節就是這個版本，並寫明日期。
 * - 免運門檻比的是折扣前商品小計（YS CART 計算運費時傳入的小計）。物流方式設定欄位的說明和
 *   外掛後台「物流方式」分頁的說明都要寫出來，避免店家和折扣活動的免運條件（可設成折扣後金額）混淆。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1013_release_metadata_contract.php [外掛根目錄]
 */

declare(strict_types=1);

namespace YangSheep\Ecommerce\Shipping {
	interface YSShippingInterface {}
}

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	// 只在測試程序中取代設定讀取；這支測具只讀欄位定義，不碰設定值。
	final class YSNewebpaySettings {
		public static function is_logistics_method_enabled(string $method_id): bool {
			return true;
		}

		public static function is_global_enabled(): bool {
			return true;
		}

		public static function get(string $key, mixed $default = ''): mixed {
			return $default;
		}
	}
}

namespace {
	use YangSheep\YSCartNewebpay\Shipping\Newebpay\YSNewebpayShipping711C2C;

	define('ABSPATH', __DIR__);

	$root = $argv[1] ?? dirname(__DIR__, 2);
	$read = static function (string $relative) use ($root): string {
		$path = $root . '/' . $relative;
		// 統一來源的換行，讓 LF 與 CRLF 匯出都能使用同一組比對條件（同 e279ba87 的換行整理）。
		return is_file($path) ? str_replace("\r\n", "\n", (string) file_get_contents($path)) : '';
	};

	$passed = 0;
	$failed = 0;
	$check  = static function (string $label, bool $ok, string $detail = '') use (&$passed, &$failed): void {
		if ($ok) {
			++$passed;
			echo "PASS {$label}\n";
			return;
		}
		++$failed;
		echo 'FAIL ' . $label . ('' !== $detail ? '（' . $detail . '）' : '') . "\n";
	};

	// 1. 版本號：標頭與常數一致，且至少 1.1.0（1.1.0 整併時把下限從 1.0.13 釘到目前版本）。
	$main = $read('ys-cart-newebpay.php');
	preg_match('/^[ \t]*\*[ \t]*Version:[ \t]*([0-9.]+)[ \t]*$/m', $main, $header);
	preg_match("/define\\( 'YS_CART_NEWEBPAY_VERSION', '([0-9.]+)' \\);/", $main, $constant);
	$header_version   = (string) ($header[1] ?? '');
	$constant_version = (string) ($constant[1] ?? '');
	$check(
		'外掛標頭與版本常數相同且至少 1.1.0',
		'' !== $header_version && $header_version === $constant_version && version_compare($header_version, '1.1.0', '>='),
		"標頭 {$header_version}，常數 {$constant_version}"
	);

	// 2. 更新日誌最上面一節就是這個版本。
	$changelog = $read('CHANGELOG.md');
	preg_match('/^## \[([0-9.]+)\] - (\d{4}-\d{2}-\d{2})[ \t]*$/m', $changelog, $top);
	$check(
		'CHANGELOG 最上面一節是外掛版本並有日期',
		'' !== $header_version && ($top[1] ?? '') === $header_version && '' !== ($top[2] ?? ''),
		'最上面一節 ' . ($top[0] ?? '（沒有）')
	);

	// 3. 物流方式設定欄位：免運門檻說明寫出折扣前商品小計。
	$desc = '';
	$shipping_file = $root . '/src/Shipping/Newebpay/YSNewebpayShipping.php';
	$seven_file    = $root . '/src/Shipping/Newebpay/YSNewebpayShipping711C2C.php';
	if (is_file($shipping_file) && is_file($seven_file)) {
		require $shipping_file;
		require $seven_file;
		$fields = (new YSNewebpayShipping711C2C())->get_settings_fields();
		$desc   = (string) ($fields['free_threshold']['desc'] ?? '');
	}
	$check('免運門檻欄位說明寫出以折扣前商品小計計算', str_contains($desc, '以折扣前商品小計計算'), "實得 {$desc}");
	$check('免運門檻欄位說明保留 0 表示不啟用免運', str_contains($desc, '0 表示不啟用免運'), "實得 {$desc}");

	// 4. 外掛後台「物流方式」分頁：沿用既有的 description 段落與 esc_html_e 文案，不另加樣式。
	$template = $read('templates/admin/gateways/newebpay-settings.php');
	$check(
		'後台物流方式分頁說明寫出免運門檻以折扣前商品小計計算',
		1 === preg_match("/<p class=\"description\"><\\?php esc_html_e\\( '[^']*免運門檻以折扣前商品小計計算[^']*', 'ys-cart-newebpay' \\); \\?>/u", $template)
	);

	echo "RESULT PASS={$passed} FAIL={$failed}\n";
	exit($failed > 0 ? 1 : 0);
}
