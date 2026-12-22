<?php
/**
 * 1.1.2：設定頁的一行灰字「先前送出的付款要自動入帳，請把 YS CART 更新到 3.0.6 以上。」
 *
 * 只在 YS CART 沒有 YSPaymentLifecycleService::credit_superseded_payment() 時出現（看能力，不比版本字串），
 * 有這支就不出現。最低核心版本照舊是 3.0.2：舊核心的站照常收款，不因為這一版被擋。
 *
 * 用真的設定頁與 YS CART 元件畫（tests/Support/unify-a10-render-probe.php 的 kh 與 v3-legacy 模式，子程序 -n）。
 * 每個模式畫兩次：載入這個 YS CART 真的付款生命週期類別、不載入（等於沒有入帳入口）。
 *
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1120_core_update_notice_behavior.php --core=<YS CART 根目錄>
 * 沒給 --core 時印 SKIP 並以 0 結束。
 */
declare( strict_types = 1 );

$opts = getopt( '', [ 'core:', 'root:' ] );
$core = is_string( $opts['core'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['core'] ), '/' ) : '';
$root = is_string( $opts['root'] ?? null ) ? rtrim( str_replace( '\\', '/', $opts['root'] ), '/' ) : str_replace( '\\', '/', dirname( __DIR__, 2 ) );
if ( '' === $core ) {
	echo "SKIP v1120 core update notice: --core not given\n";
	exit( 0 );
}
$lifecycle = $core . '/src/Services/Payment/YSPaymentLifecycleService.php';
if ( ! is_file( $core . '/tests/Support/src-autoload.php' ) || ! is_file( $lifecycle ) ) {
	fwrite( STDERR, "HOST_GATE: --core must be a YS CART source tree with tests/Support\n" );
	exit( 2 );
}
$core_credits = str_contains( (string) file_get_contents( $lifecycle ), 'public static function credit_superseded_payment(' );
$fixture      = $root . '/tests/fixtures/unify-a10/legacy.json';
$config       = json_decode( (string) file_get_contents( $fixture ), true, 512, JSON_THROW_ON_ERROR );

const NOTICE = '先前送出的付款要自動入帳，請把 YS CART 更新到 3.0.6 以上。';

$pass  = 0;
$fail  = 0;
$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
	if ( $ok ) { ++$pass; echo "PASS {$label}\n"; return; }
	++$fail; echo "FAIL {$label} " . json_encode( $diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
};

$render = static function ( string $mode, string $tab, bool $load_lifecycle ) use ( $root, $core, $fixture, $config ): string {
	$case                      = $config['cases'][1];
	$case['id']                = 'core-update-notice';
	$case['get']               = [ 'tab' => $tab ];
	$case['payment_lifecycle'] = $load_lifecycle;
	$env                       = getenv();
	$env['YS_CART_CORE_ROOT']  = $core;
	$command                   = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), $root . '/tests/Support/unify-a10-render-probe.php', $root, $mode, base64_encode( json_encode( $case, JSON_THROW_ON_ERROR ) ), $fixture ];
	$process                   = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $root, $env, [ 'bypass_shell' => true ] );
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Cannot run renderer.' );
	}
	fclose( $pipes[0] );
	$stdout = (string) stream_get_contents( $pipes[1] );
	$stderr = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$rc = proc_close( $process );
	if ( 0 !== $rc || '' !== $stderr ) {
		throw new RuntimeException( 'Renderer failed rc=' . $rc . ' ' . $stderr );
	}
	return (string) json_decode( $stdout, true, 512, JSON_THROW_ON_ERROR )['html'];
};
/** 文字剛好等於這句話的元素：[ 標籤, class, 有沒有包在提示框裡 ]。 */
$found = static function ( string $html ): array {
	$doc      = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="UTF-8">' . $html );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	$x   = new DOMXPath( $doc );
	$out = [];
	foreach ( $x->query( '//p[normalize-space(.)="' . NOTICE . '"]' ) as $node ) {
		$out[] = [ $node->nodeName, $node->getAttribute( 'class' ), $x->query( 'ancestor::*[contains(@class,"notice") or contains(@class,"alert")]', $node )->length > 0 ];
	}
	return $out;
};

echo 'MODE core=' . $core . ' credit_superseded_payment=' . ( $core_credits ? 'yes' : 'no' ) . "\n";
foreach ( [ 'kh' => 'text-body-secondary', 'v3-legacy' => 'description' ] as $mode => $muted ) {
	$with    = $render( $mode, 'api', true );
	$without = $render( $mode, 'api', false );
	$check( $core_credits ? [] === $found( $with ) && ! str_contains( $with, NOTICE ) : 1 === count( $found( $with ) ),
		$mode . ': with the real lifecycle class of this YS CART the line is ' . ( $core_credits ? 'absent (the core can credit earlier payments)' : 'shown once (the core cannot credit earlier payments)' ), $found( $with ) );
	$rows = $found( $without );
	$check( 1 === count( $rows ) && 1 === substr_count( $without, NOTICE ) && str_contains( $rows[0][1], $muted ) && false === $rows[0][2],
		$mode . ': without the entry point the line shows once as plain muted text, not in a notice box', $rows );
}

$settings = (string) file_get_contents( $root . '/src/Gateway/Newebpay/YSNewebpaySettings.php' );
$attempt  = (string) file_get_contents( $root . '/src/Gateway/Newebpay/YSNewebpayPaymentAttempt.php' );
$check( ! str_contains( $settings, 'version_compare' ), 'the settings page compares no version string' );
$check( str_contains( $attempt, "public const REQUIRES_CORE = '3.0.2';" ), 'the minimum YS CART version stays 3.0.2' );

echo "SUMMARY pass={$pass} fail={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
