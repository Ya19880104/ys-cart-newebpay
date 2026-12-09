<?php
/**
 * 1.1.0：src/ 底下每個類別、介面、trait、enum 都放在自己的檔案，檔名＝類名、目錄＝命名空間（外掛主檔的 PSR-4 autoloader：
 * YangSheep\YSCartNewebpay\ → src/）。一個檔只宣告一個型別，autoloader 才找得到每一個型別；
 * 夾在別的檔尾的型別，只有那個檔先被載入時才存在。
 *
 * 移植自另一條線 71aa3c3（YSNewebpayCallbackControllerProxy 搬成獨立檔），改成掃全部 src/。
 * 只用正規表示式讀宣告，不解析語法樹。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1100_psr4_class_file_contract.php
 */

declare( strict_types = 1 );

$root   = dirname( __DIR__, 2 );
$prefix = 'YangSheep\\YSCartNewebpay';
$pass   = 0;
$fail   = 0;

$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$pass, &$fail ): void {
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $label . ( '' === $detail ? '' : '：' . $detail ) . PHP_EOL;
};

$files    = [];
$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', FilesystemIterator::SKIP_DOTS ) );
foreach ( $iterator as $file ) {
	if ( $file->isFile() && 'php' === $file->getExtension() ) {
		$files[] = str_replace( '\\', '/', $file->getPathname() );
	}
}
sort( $files );

$problems = [];
$declared = 0;
foreach ( $files as $path ) {
	$relative = substr( $path, strlen( str_replace( '\\', '/', $root ) . '/src/' ) );
	$source   = (string) file_get_contents( $path );
	// 拿掉註解與字串之外的雜訊不必要：宣告一定在行首（可有 final／abstract／readonly）。
	preg_match_all( '/^[ \t]*(?:(?:final|abstract|readonly)[ \t]+)*(class|interface|trait|enum)[ \t]+([A-Za-z_][A-Za-z0-9_]*)/m', $source, $types, PREG_SET_ORDER );
	preg_match( '/^namespace[ \t]+([^;{\s]+)[ \t]*;/m', $source, $namespace );
	if ( [] === $types ) {
		continue;
	}
	$declared += count( $types );
	if ( 1 !== count( $types ) ) {
		$problems[] = $relative . ' 宣告了 ' . count( $types ) . ' 個型別（' . implode( '、', array_column( $types, 2 ) ) . '）';
		continue;
	}
	$expected_name = basename( $relative, '.php' );
	$expected_ns   = $prefix . ( '.' === dirname( $relative ) ? '' : '\\' . str_replace( '/', '\\', dirname( $relative ) ) );
	if ( $types[0][2] !== $expected_name ) {
		$problems[] = $relative . ' 的型別叫 ' . $types[0][2] . '，檔名應為 ' . $types[0][2] . '.php';
	}
	if ( ( $namespace[1] ?? '' ) !== $expected_ns ) {
		$problems[] = $relative . ' 的命名空間是 ' . ( $namespace[1] ?? '（無）' ) . '，目錄對應 ' . $expected_ns;
	}
}

$check( 'PSR-1 src/ 底下至少掃到 20 個型別宣告', $declared >= 20, 'declared=' . $declared . ' files=' . count( $files ) );
$check( 'PSR-2 每個檔只宣告一個型別、檔名＝類名、命名空間＝目錄', [] === $problems, [] === $problems ? '' : implode( '；', $problems ) );
$proxy = $root . '/src/Gateway/Newebpay/YSNewebpayCallbackControllerProxy.php';
$check( 'PSR-3 YSNewebpayCallbackControllerProxy 有自己的檔案（71aa3c3）', is_readable( $proxy ) && 1 === preg_match( '/^final class YSNewebpayCallbackControllerProxy \{/m', (string) @file_get_contents( $proxy ) ) );

echo sprintf( 'REGRESSION v1100_psr4_class_file_contract PASS=%d FAIL=%d', $pass, $fail ) . PHP_EOL;
exit( 0 === $fail ? 0 : 1 );
