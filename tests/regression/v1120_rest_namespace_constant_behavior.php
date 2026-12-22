<?php
/**
 * 1.1.2：PHP 8.6 棄用名稱是 namespace 的類別常數（宣告時就出警告）。外掛自己的程式不再宣告，
 * 設定頁「測試連線」的 REST 路由仍註冊在 YS CART 的同一個 namespace。
 *
 * YS CART 的路由註冊類別有四種樣子，各用一個子程序跑（類別常數不能重新定義）：
 *   legacy   只有 NAMESPACE（3.0.2 起的舊核心）
 *   dual     NAMESPACE 與 REST_NAMESPACE 相同（3.0.5.1 起）
 *   prefer   兩個不同時用 REST_NAMESPACE
 *   new-only 只有 REST_NAMESPACE（之後的核心拿掉舊名）
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1120_rest_namespace_constant_behavior.php
 */
declare( strict_types = 1 );

$root = str_replace( '\\', '/', dirname( __DIR__, 2 ) );
$want = 'ys-ecommerce-headless/v1';

if ( isset( $argv[1] ) ) {
	$mode      = $argv[1];
	$constants = 'new-only' === $mode ? '' : 'public const NAMESPACE = ' . var_export( 'prefer' === $mode ? 'retired/v0' : $want, true ) . ';';
	if ( 'legacy' !== $mode ) {
		$constants .= ' public const REST_NAMESPACE = ' . var_export( $want, true ) . ';';
	}
	define( 'ABSPATH', $root . '/' );
	eval( 'namespace YangSheep\\Ecommerce\\Api\\Storefront; final class YSRouteRegistrar { ' . $constants . ' }' );
	$GLOBALS['routes'] = [];
	eval( 'function register_rest_route( string $namespace, string $path, array $options ): void { $GLOBALS["routes"][] = [ $namespace, $path, $options["methods"] ?? null, $options["callback"] ?? null, $options["permission_callback"] ?? null ]; }' );
	require $root . '/src/Api/Admin/YSNewebpayTestConnectionController.php';
	YangSheep\YSCartNewebpay\Api\Admin\YSNewebpayTestConnectionController::register_routes();
	echo json_encode( $GLOBALS['routes'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
	exit( 0 );
}

$pass  = 0;
$fail  = 0;
$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
	if ( $ok ) { ++$pass; echo "PASS {$label}\n"; return; }
	++$fail; echo "FAIL {$label} " . json_encode( $diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
};

$class    = 'YangSheep\\YSCartNewebpay\\Api\\Admin\\YSNewebpayTestConnectionController';
$expected = json_encode( [ [ $want, '/admin/newebpay/test-connection', 'POST', [ $class, 'test_connection' ], [ $class, 'permission_admin' ] ] ], JSON_UNESCAPED_SLASHES );
foreach ( [ 'legacy', 'dual', 'prefer', 'new-only' ] as $mode ) {
	$process = proc_open( [ PHP_BINARY, '-n', '-d', 'error_reporting=-1', '-d', 'display_errors=1', __FILE__, $mode ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $root, null, [ 'bypass_shell' => true ] );
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Cannot start the fixture process.' );
	}
	fclose( $pipes[0] );
	$stdout = (string) stream_get_contents( $pipes[1] );
	$stderr = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$rc = proc_close( $process );
	$check( 0 === $rc && '' === $stderr && $expected === $stdout, "core with {$mode} constants: the test-connection route registers under {$want}", [ $rc, $stdout, $stderr ] );
}

// 外掛自己的程式沒有名稱是 namespace（不分大小寫）的類別常數。
$declared = [];
$files    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', FilesystemIterator::SKIP_DOTS ) );
foreach ( $files as $file ) {
	if ( 'php' !== $file->getExtension() ) {
		continue;
	}
	$tokens = array_values( array_filter( PhpToken::tokenize( (string) file_get_contents( $file->getPathname() ) ), static fn ( PhpToken $t ): bool => ! $t->isIgnorable() ) );
	foreach ( $tokens as $i => $token ) {
		if ( ! $token->is( T_CONST ) ) {
			continue;
		}
		// const 之後到等號之間最後一個 token 是常數名（中間可能有型別）。
		$name = '';
		for ( $j = $i + 1; isset( $tokens[ $j ] ) && '=' !== $tokens[ $j ]->text && ';' !== $tokens[ $j ]->text; $j++ ) {
			$name = $tokens[ $j ]->text;
		}
		if ( 'namespace' === strtolower( $name ) ) {
			$declared[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) ) . ':' . $token->line;
		}
	}
}
$check( [] === $declared, 'src declares no class constant named namespace', $declared );

echo "SUMMARY pass={$pass} fail={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
