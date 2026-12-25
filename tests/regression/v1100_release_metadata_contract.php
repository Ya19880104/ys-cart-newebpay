<?php
/**
 * 1.1.0 的發版中繼資料：最低 PHP、內附 YS Plugin Hub Client 版本、外掛版本號，各處寫法一致。
 *
 * - 外掛標頭、根目錄 composer.json、README 的最低 PHP 一致；不低於內附 Hub Client 標頭宣告的最低 PHP。
 * - 內附 Hub Client 的標頭 Version 與常數 YS_HUB_CLIENT_VERSION 相同，README 寫的內附版本與它相同。
 * - Hub Client 2.0.7 起後台管理傳輸改用 REST：不再帶舊的 Ajax handler。
 * - 外掛標頭、版本常數、README 的目前版本相同，且至少 1.1.0；CHANGELOG 第一段是目前版本（有日期），
 *   [1.1.0] 段的升級說明寫明需 YS CART 3.0.2 以上、先升 YS CART、最低 PHP 8.2。
 *   （1.1.1 整合時把 H8、H10 從釘 1.1.0 改成看目前版本；版本段寫 Unreleased 期間 H10 不綠，發版填日期後才綠。）
 * - README 只寫事實，不帶內部交件用語與提交雜湊。
 * - 升級說明講清楚兩包內容不同的 1.0.13（2026-09-13、2026-12-02），裝過哪一包都寫對。
 * - 多站共用同一組藍新商店代號會撞號：README 開頭醒目提醒，CHANGELOG 已知限制寫明。
 * - src 不寫沒有正式發布的版本號 1.0.14～1.0.16。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1100_release_metadata_contract.php [外掛根目錄]
 */

declare(strict_types=1);

$root = $argv[1] ?? dirname(__DIR__, 2);
$read = static function (string $relative) use ($root): string {
	$path = $root . '/' . $relative;
	// 統一換行，LF 與 CRLF 匯出用同一組比對條件。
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

$hub_rel = 'vendor/yangsheep/ys-plugin-hub-client/';
$main    = $read('ys-cart-newebpay.php');
$readme  = $read('README.md');
$hub     = $read($hub_rel . 'ys-plugin-hub-client.php');
$compose = json_decode($read('composer.json'), true);

// H1～H3：最低 PHP 各處一致。
preg_match('/^[ \t]*\*[ \t]*Requires PHP:[ \t]*([0-9.]+)[ \t]*$/m', $main, $main_php);
$main_php     = (string) ($main_php[1] ?? '');
$composer_php = is_array($compose) ? (string) ($compose['require']['php'] ?? '') : '';
preg_match('/^- PHP ([0-9.]+) or later\.$/m', $readme, $readme_php);
$readme_php = (string) ($readme_php[1] ?? '');
$check('H1 外掛標頭最低 PHP 為 8.2', '8.2' === $main_php, "實得 {$main_php}");
$check('H2 composer.json 的 php 需求與外掛標頭相同', '>=' . $main_php === $composer_php, "實得 {$composer_php}");
$check('H3 README 寫的最低 PHP 與外掛標頭相同', '' !== $readme_php && $readme_php === $main_php, "實得 {$readme_php}");

// H4～H6：內附 Hub Client 版本。
preg_match('/^[ \t]*\*[ \t]*Version:[ \t]*([0-9.]+)[ \t]*$/m', $hub, $hub_header);
preg_match("/define\\( 'YS_HUB_CLIENT_VERSION', '([0-9.]+)' \\);/", $hub, $hub_constant);
preg_match('/^[ \t]*\*[ \t]*Requires PHP:[ \t]*([0-9.]+)[ \t]*$/m', $hub, $hub_php);
$hub_header   = (string) ($hub_header[1] ?? '');
$hub_constant = (string) ($hub_constant[1] ?? '');
$hub_php      = (string) ($hub_php[1] ?? '');
$check(
	'H4 內附 Hub Client 標頭與常數都是 2.0.12',
	'2.0.12' === $hub_header && $hub_header === $hub_constant,
	"標頭 {$hub_header}，常數 {$hub_constant}"
);
$check(
	'H5 外掛最低 PHP 不低於內附 Hub Client 的最低 PHP',
	'' !== $hub_php && '' !== $main_php && version_compare($main_php, $hub_php, '>='),
	"外掛 {$main_php}，Hub Client {$hub_php}"
);
preg_match('/Bundled YS Plugin Hub Client: \*\*([0-9.]+)\*\*/', $readme, $readme_hub);
$check(
	'H6 README 寫的內附 Hub Client 版本與實際相同',
	($readme_hub[1] ?? '') === $hub_constant && '' !== $hub_constant,
	'README ' . ($readme_hub[1] ?? '（沒寫）')
);

// H7：管理面傳輸改 REST，不帶舊 Ajax handler。
$check(
	'H7 內附 Hub Client 只有 REST controller、沒有舊 Ajax handler',
	is_file($root . '/' . $hub_rel . 'src/Admin/YSHubRestController.php')
		&& ! is_file($root . '/' . $hub_rel . 'src/Admin/YSHubAjaxHandler.php')
);

// H8～H11：版本號至少 1.1.0（1.1.0 整併各線，跳過沒有正式發布的 1.0.14～1.0.16）。
preg_match('/^[ \t]*\*[ \t]*Version:[ \t]*([0-9.]+)[ \t]*$/m', $main, $main_version);
preg_match("/define\\( 'YS_CART_NEWEBPAY_VERSION', '([0-9.]+)' \\);/", $main, $main_constant);
$main_version  = (string) ($main_version[1] ?? '');
$main_constant = (string) ($main_constant[1] ?? '');
$check(
	'H8 外掛標頭與版本常數相同且至少 1.1.0',
	'' !== $main_version && $main_version === $main_constant && version_compare($main_version, '1.1.0', '>='),
	"標頭 {$main_version}，常數 {$main_constant}"
);
preg_match('/^Current version: \*\*([0-9.]+)\*\*/m', $readme, $readme_version);
$check('H9 README 寫的目前版本與外掛標頭相同', ($readme_version[1] ?? '') === $main_version, 'README ' . ($readme_version[1] ?? '（沒寫）'));

// H10：CHANGELOG 第一個版本段落就是目前版本、有日期，上面沒有 Unreleased。
$changelog = $read('CHANGELOG.md');
preg_match('/^## (.+)$/m', $changelog, $first_section);
$first_section = trim((string) ($first_section[1] ?? ''));
$check(
	'H10 CHANGELOG 第一段是目前版本並有日期',
	'' !== $main_version && 1 === preg_match('/^\[' . preg_quote($main_version, '/') . '\] - \d{4}-\d{2}-\d{2}$/', $first_section),
	"第一段 {$first_section}"
);

// H11：1.1.0 段落的升級說明寫明需 YS CART 3.0.2 以上、先升 YS CART，以及最低 PHP 8.2。
$section = '';
if (1 === preg_match('/^## \[1\.1\.0\][^\n]*\n(.*?)(?=^## \[)/ms', $changelog, $section_match)) {
	$section = $section_match[1];
}
$upgrade = '';
if (1 === preg_match('/^### Upgrade notes\n(.*?)(?=^### |\z)/ms', $section, $upgrade_match)) {
	$upgrade = $upgrade_match[1];
}
$check(
	'H11 1.1.0 升級說明寫明需 YS CART 3.0.2 以上、先更新 YS CART，與最低 PHP 8.2',
	str_contains($upgrade, 'YS CART 3.0.2 以上') && str_contains($upgrade, '請先把 YS CART 更新到 3.0.2 以上，再更新本外掛') && str_contains($upgrade, 'PHP 8.2')
);

// H12：README 是給店家看的，只寫事實，不帶內部交件用語或提交雜湊。
$internal_terms = ['交件', '出處表', '原記為', '原表漏列'];
$found_terms    = array_values(array_filter($internal_terms, static fn (string $term): bool => str_contains($readme, $term)));
preg_match_all('/(?<![0-9A-Za-z])(?=[0-9a-f]*[0-9])(?=[0-9a-f]*[a-f])[0-9a-f]{7,40}(?![0-9A-Za-z])/', $readme, $hashes);
$check(
	'H12 README 不含內部交件用語與提交雜湊',
	'' !== $readme && [] === $found_terms && [] === $hashes[0],
	'用語 ' . implode('、', $found_terms) . '；雜湊 ' . implode('、', $hashes[0])
);

// H13：1.0.13 有兩包內容不同（2026-09-13：Hub Client 2.0.7 與 PHP 8.2；2026-12-02：下方 [1.0.13] 段，含 [1.0.12.1]），
// 升級說明要讓裝過任一包的站都讀得對。
$about_1013 = '';
foreach (preg_split('/^- /m', $upgrade) ?: [] as $item) {
	if (str_contains($item, '1.0.13') && str_contains($item, '2026-09-13') && str_contains($item, '2026-12-02')) {
		$about_1013 = $item;
	}
}
$check(
	'H13 升級說明寫明兩包 1.0.13（2026-09-13、2026-12-02）都直接更新到本版，並各自寫對差異',
	'' !== $about_1013
		&& str_contains($about_1013, '2.0.7') && str_contains($about_1013, '2.0.2')
		&& str_contains($about_1013, '8.1') && str_contains($about_1013, '8.2')
		&& str_contains($about_1013, '[1.0.12.1]') && str_contains($about_1013, '[1.0.13]')
		&& str_contains($about_1013, '本版才拿到') && str_contains($about_1013, '直接更新到本版')
);

// H14：多站共用同一組藍新商店代號時會撞號。README 在 Features 之前用引言醒目提醒；CHANGELOG 1.1.0 已知限制寫明。
// 1.1.1 重釘（2026-12-16，release/1.1.1-int-1216）：YS CART 3.0.6 起商店訂單編號是「金流編號前綴＋訂單編號」，前綴在 YS CART 設定；
// README 改寫成這個事實，提醒改叫「金流編號前綴」，並保留 3.0.6 以前的 YS{訂單ID}T{秒} 與「請每站使用各自的藍新商店代號」。
$warning   = '多站共用同一組藍新商店代號時，請為每站設定不同的金流編號前綴';
$warn_at   = strpos($readme, $warning);
$features  = strpos($readme, "\n## Features");
$warn_line = '';
if (false !== $warn_at) {
	$line_start = strrpos(substr($readme, 0, $warn_at), "\n");
	$warn_line  = substr($readme, false === $line_start ? 0 : $line_start + 1, 4);
}
$known = '';
if (1 === preg_match('/^### Known issues\n(.*?)(?=^### |\z)/ms', $section, $known_match)) {
	$known = $known_match[1];
}
$check(
	'H14 README 在 Features 之前以引言醒目提醒多站共用商店代號；CHANGELOG 已知限制寫明撞號與現在的做法',
	false !== $warn_at && false !== $features && $warn_at < $features && '> **' === $warn_line
		&& str_contains($readme, '搭配 YS CART 3.0.6 起') && str_contains($readme, '「金流編號前綴＋訂單編號」') && str_contains($readme, '`S1`、`S2`')
		&& str_contains($readme, '搭配 3.0.6 以前的 YS CART') && str_contains($readme, '`YS{訂單ID}T{秒}`') && str_contains($readme, '請每站使用各自的藍新商店代號')
		&& str_contains($known, '共用同一組藍新商店代號') && str_contains($known, '請每站使用各自的藍新商店代號'),
	'提醒位置 ' . var_export($warn_at, true) . '，Features ' . var_export($features, true) . '，行首 ' . $warn_line
);

// H15：src 的註解不寫沒有正式發布的版本號（1.0.14～1.0.16）。
$unreleased = [];
if (is_dir($root . '/src')) {
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
	foreach ($files as $file) {
		if ($file->isFile() && 1 === preg_match('/(?<![0-9.])1\.0\.1[456](?![0-9])/', (string) file_get_contents($file->getPathname()))) {
			$unreleased[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
		}
	}
}
sort($unreleased);
$check('H15 src 不寫沒有正式發布的版本號 1.0.14～1.0.16', is_dir($root . '/src') && [] === $unreleased, implode('、', $unreleased));

echo "RESULT PASS={$passed} FAIL={$failed}\n";
exit($failed > 0 ? 1 : 0);
