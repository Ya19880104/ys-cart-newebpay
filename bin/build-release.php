<?php

declare(strict_types=1);

$slug    = 'ys-cart-newebpay';
$root    = dirname(__DIR__);
$main    = $root . DIRECTORY_SEPARATOR . 'ys-cart-newebpay.php';
$source  = (string) file_get_contents($main);
$version = preg_match('/^ \* Version:\s*([^\r\n]+)/m', $source, $matches) ? trim($matches[1]) : '0.0.0';
$outDir  = $root . DIRECTORY_SEPARATOR . 'artifacts';
$zipPath = $outDir . DIRECTORY_SEPARATOR . $slug . '-' . $version . '.zip';

if (!extension_loaded('zip')) {
    fwrite(STDERR, "Zip extension is required.\n");
    exit(1);
}

if (!is_dir($outDir) && !mkdir($outDir, 0775, true)) {
    fwrite(STDERR, "Unable to create artifacts directory.\n");
    exit(1);
}

if (is_file($zipPath)) {
    unlink($zipPath);
}

$excludeDirs = [
    '.git',
    '.github',
    '.idea',
    '.vscode',
    'artifacts',
    'bin',
    'node_modules',
    'tests',
    // 🔴 內部設計文件（plans／specs）不出貨給用戶。這一層原本沒排除，
    // 而上一個實際發布的 zip 裡也沒有它們——代表那一版根本不是用這支腳本
    // 打的。腳本與實際發布分岔的時候，分岔本身不會有人發現。
    'superpowers',
];

$excludeFiles = [
    '.gitignore',
    'composer.json',
    'composer.lock',
    'phpunit.xml',
];
// CHANGELOG.md 是給用戶看的（WP 後台外掛詳情會顯示），上一個實際發布的 zip
// 也帶著它。原本被排除是腳本自己的規則，不是發布慣例。

$zip = new ZipArchive();
if (true !== $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
    fwrite(STDERR, "Unable to open zip: {$zipPath}\n");
    exit(1);
}

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);

foreach ($iterator as $file) {
    $path = $file->getPathname();
    $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
    $parts = explode('/', $relative);

    if (array_intersect($parts, $excludeDirs)) {
        continue;
    }

    if (in_array(basename($relative), $excludeFiles, true)) {
        continue;
    }

    if ($file->isDir()) {
        $zip->addEmptyDir($slug . '/' . $relative);
        continue;
    }

    $zip->addFile($path, $slug . '/' . $relative);
}

$zip->close();

echo $zipPath . PHP_EOL;
