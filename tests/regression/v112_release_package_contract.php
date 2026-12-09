<?php
/**
 * NewebPay release package must include runtime docs/SDK/skills and exclude dev files.
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);

// 🔴 驗「本版要出貨的那一包」，不是「排序後的第一個」。
//
// 原本是 glob 全部 artifacts 後 `rsort` 取第一個。rsort 是**字串**排序：
// '1.0.9' > '1.0.12'（比的是 '9' 和 '1'），所以打包新版之後這個閘門會繼續驗
// 那個舊 zip 然後放行——真正要出貨的那一包從來沒被驗到，而且它是綠的。
$main = (string) file_get_contents($root . '/ys-cart-newebpay.php');
preg_match('/^[ \t]*\*[ \t]*Version:[ \t]*([^\r\n]+)/m', $main, $header);
$version = trim((string) ($header[1] ?? ''));
if ('' === $version) {
    fwrite(STDERR, 'cannot read the plugin version from ys-cart-newebpay.php' . PHP_EOL);
    exit(1);
}
$zipPath = $root . '/artifacts/ys-cart-newebpay-' . $version . '.zip';

if (!is_file($zipPath)) {
    echo "v112_release_package_contract skipped: no release zip built for {$version} yet" . PHP_EOL;
    exit(0);
}

if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "ZipArchive extension is required to inspect {$zipPath}" . PHP_EOL);
    exit(1);
}

$zip = new ZipArchive();
if (true !== $zip->open($zipPath)) {
    fwrite(STDERR, "Unable to open release zip: {$zipPath}" . PHP_EOL);
    exit(1);
}

$names = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $names[] = (string) $zip->getNameIndex($i);
}
$zip->close();

$mustHave = [
    'ys-cart-newebpay/templates/admin/gateways/newebpay-settings-kh.php',
    'ys-cart-newebpay/ys-cart-newebpay.php',
    'ys-cart-newebpay/manifest.php',
    'ys-cart-newebpay/vendor/autoload.php',
    'ys-cart-newebpay/vendor/yangsheep/ys-plugin-hub-client/ys-plugin-hub-client.php',
    'ys-cart-newebpay/README.md',
    'ys-cart-newebpay/docs/headless.md',
    'ys-cart-newebpay/sdk/ys-cart-newebpay-headless.js',
    'ys-cart-newebpay/skills/ys-cart-newebpay-headless.md',
];

foreach ($mustHave as $entry) {
    if (!in_array($entry, $names, true)) {
        fwrite(STDERR, "Release zip missing required entry: {$entry}" . PHP_EOL);
        exit(1);
    }
}

$forbiddenPatterns = [
    '#^ys-cart-newebpay/\\.git/#',
    '#^ys-cart-newebpay/\\.github/#',
    '#^ys-cart-newebpay/artifacts/#',
    '#^ys-cart-newebpay/bin/#',
    '#^ys-cart-newebpay/tests/#',
    '#^ys-cart-newebpay/tmp/#',
    '#^ys-cart-newebpay/node_modules/#',
    '#^ys-cart-newebpay/\\.env(\\..*)?$#',
    '#\\.log$#',
    '#\\.tmp$#',
    '#^ys-cart-newebpay/composer\\.(json|lock)$#',
];

foreach ($names as $entry) {
    foreach ($forbiddenPatterns as $pattern) {
        if (preg_match($pattern, $entry)) {
            fwrite(STDERR, "Release zip includes forbidden entry: {$entry}" . PHP_EOL);
            exit(1);
        }
    }
}

echo "v112_release_package_contract passed" . PHP_EOL;
