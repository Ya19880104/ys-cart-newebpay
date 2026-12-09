<?php
/**
 * 1.1.0：判斷能不能呼叫 YSOrder::forget() 一律用 is_callable，不用 method_exists。
 *
 * 移植另一條線 6de213d：核心 v2.35.26～v2.35.30 的 forget() 是 private，
 * method_exists 仍回 true，從外掛呼叫會中斷（Error）。那條線只改了 WebhookHandler 兩處；本線的
 * forget 判斷還有付款回呼找單、付款通知讀單、物流通知的 core_ready()，一起改。
 *
 * - F1：示範 private static 方法 method_exists 回 true、is_callable 回 false（本測具自己的類別，不載入核心）。
 * - F2：src 底下沒有 method_exists( YSOrder::class, 'forget' )。
 * - F3：src 底下每一處有條件的 YSOrder::forget() 呼叫，前一行都是 is_callable 判斷；
 *       不帶判斷的呼叫只在 core_ready() 已用 is_callable 檢查過的物流通知控制器裡。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1100_forget_guard_contract.php [外掛根目錄]
 */

declare(strict_types=1);

namespace V1100ForgetGuard {
	final class PrivateForget {
		private static function forget(int $id): void {}
	}
}

namespace {
	$root = rtrim(str_replace('\\', '/', (string) ($argv[1] ?? dirname(__DIR__, 2))), '/');
	$pass = 0;
	$fail = 0;
	$check = static function (string $label, bool $ok, string $detail = '') use (&$pass, &$fail): void {
		$ok ? ++$pass : ++$fail;
		echo ($ok ? 'PASS ' : 'FAIL ') . $label . ('' === $detail ? '' : '（' . $detail . '）') . PHP_EOL;
	};

	$check(
		'F1 private static forget()：method_exists 回 true、is_callable 回 false',
		method_exists(\V1100ForgetGuard\PrivateForget::class, 'forget')
			&& ! is_callable([\V1100ForgetGuard\PrivateForget::class, 'forget'])
	);

	$files = [];
	$it    = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
	foreach ($it as $file) {
		if ('php' === $file->getExtension()) {
			$files[] = str_replace('\\', '/', $file->getPathname());
		}
	}
	sort($files);

	$method_exists_hits = [];
	$unguarded          = [];
	$guarded            = 0;
	foreach ($files as $path) {
		$rel   = substr($path, strlen($root) + 1);
		$lines = explode("\n", str_replace("\r\n", "\n", (string) file_get_contents($path)));
		foreach ($lines as $i => $line) {
			if (str_contains($line, "method_exists( YSOrder::class, 'forget' )")) {
				$method_exists_hits[] = $rel . ':' . ($i + 1);
			}
			if (! str_contains($line, 'YSOrder::forget(')) {
				continue;
			}
			$previous = (string) ($lines[$i - 1] ?? '');
			if (str_contains($previous, "is_callable( [ YSOrder::class, 'forget' ] )")) {
				++$guarded;
				continue;
			}
			$unguarded[] = $rel . ':' . ($i + 1);
		}
	}
	$check('F2 src 沒有 method_exists( YSOrder::class, \'forget\' )', [] === $method_exists_hits, implode('，', $method_exists_hits));

	// 物流通知控制器在 core_ready() 檢查過 forget 可呼叫才處理，裡面的呼叫不另帶判斷。
	$notify_rel  = 'src/Api/YSNewebpayShippingNotifyController.php';
	$notify_src  = str_replace("\r\n", "\n", (string) file_get_contents($root . '/' . $notify_rel));
	$notify_gate = str_contains($notify_src, "is_callable( [ YSOrder::class, 'forget' ] )");
	$stray       = array_values(array_filter($unguarded, static fn(string $hit): bool => ! str_starts_with($hit, $notify_rel . ':')));
	$check(
		'F3 有條件的 forget 呼叫前一行都是 is_callable；不帶判斷的只在 core_ready() 已檢查的物流通知控制器',
		// 拆收款待核時刪掉 handler 的 core_notified_paid_after_close()（裡面那一處 forget），下限 5→4。
		$guarded >= 4 && [] === $stray && $notify_gate,
		"is_callable 判斷 {$guarded} 處；其他未判斷：" . implode('，', $stray)
	);

	echo "RESULT PASS={$pass} FAIL={$fail}\n";
	exit($fail > 0 ? 1 : 0);
}
