<?php
/**
 * 新版後台（重做頁）的存檔結果提示：成功只交給右下的浮出通知，失敗是浮出通知加上表單卡片內一行紅字，頁首不放帶框提示。
 *
 * 核心有中央浮出通知（YSAdminNoticePartial::feedback）與原位一行字（YSAdminNoticePartial::line）時：
 *   - 存檔成功（saved=1，或只帶舊旗標 ys_ec_newebpay_saved）：一個 hidden 的浮出通知節點（success、「設定已儲存。」），
 *     帶網址鍵 saved 與 ys_ec_newebpay_saved（通知送出後由核心從網址拿掉，重新整理不會再跳），沒有帶框提示、沒有紅字。
 *   - 存檔失敗（saved=0）：一個浮出通知（danger、原本的錯誤文字、網址鍵 saved），表單裡、第一個欄位之前一行紅字（role="alert"），
 *     沒有帶框提示、沒有「設定已儲存。」。
 *   - 沒有存檔結果：什麼都不出。
 * 1.1.4：打開的付款方式沒有加進「金流設置」的結帳顯示清單時（ys_newebpay_list_failed=1），「設定已儲存。」之外，卡片最上面多一行
 * 灰字（role="alert"）加「前往金流設置」連結；存檔失敗、別的分頁、沒有存檔結果時不出。沒有原位一行字的核心用帶框的 warning。
 * 1.1.5：繳費期限、刷卡秒數有哪一格超出範圍（ys_newebpay_time_errors=那幾格）：浮出通知改成 danger，寫其他已儲存、紅字那幾格沒有；
 * 那一格下面一行紅字寫可以填多少，沒有「設定已儲存。」。舊版後台與沒有浮出通知的核心是帶框的紅色提示。
 * 核心沒有這兩個方法時（3.0.0～3.0.2）照舊：成功是帶框的 success、失敗是帶框的 danger，沒有浮出通知節點與紅字。
 * 舊版後台（V3 核心但重做頁判斷為假，舊樣板）的存檔失敗也照舊是帶框的 danger：舊樣板沒有印紅字的位置。
 * 供應商管理頁上「藍新設定已儲存，藍新已停用。」同樣規則：核心有浮出通知就只交給它（網址鍵 ys_ec_newebpay_disabled，
 * 並要核心載入浮出通知的腳本），沒有就照舊帶 WordPress 通知外框。供應商已經開著時不印：沒有浮出通知的核心不會從網址
 * 拿掉那個參數，店家在同一頁再打開藍新之後會又跳一次。
 *
 * 設定頁用真核心元件畫（tests/Support/unify-a10-render-probe.php 的 kh 模式，子程序 -n）；供應商管理頁由本檔的子程序
 * （--scenario=providers）載入真核心的通知元件後呼叫 render_disabled_notice()。每組判式另拿改壞的輸出再判一次，改壞要紅。
 *
 * Run: php -n tests/regression/v306_save_feedback_toast_behavior.php <有 feedback／line 的核心匯出根>... --fallback-core=<沒有 feedback／line 的核心匯出根>
 */

declare( strict_types=1 );

const SAVED_TEXT    = '設定已儲存。';
const API_FAILURE   = '未能儲存藍新啟用狀態，這次的 API 設定都沒有儲存。請重新載入本頁後再試。';
const METHOD_FAILURE = '未能儲存藍新付款或物流方式。請重新載入本頁後再試。';
const DISABLED_TEXT = '藍新設定已儲存，藍新已停用。';
const LIST_TEXT     = '這次打開的付款方式沒有加進金流設置的結帳顯示清單：讀取或寫入這份清單時出錯。請到金流設置確認要在結帳頁顯示的付款方式都已打開。';
const LIST_LINK     = '前往金流設置';
const TIME_TEXT     = '其他設定已儲存。寫著紅字的那幾格沒有儲存，請改好再按一次「儲存設定」。';
const DAYS_ERROR    = '這一格沒有儲存。請填 1 到 180 的整數。';
const SECONDS_ERROR = '這一格沒有儲存。請填 60 到 900 的整數，或留空。';

$root = dirname( __DIR__, 2 );

$scenario = null;
$core_arg = '';
$feedback_cores = [];
$fallback_core  = '';
foreach ( array_slice( $argv, 1 ) as $arg ) {
	if ( str_starts_with( $arg, '--scenario=' ) ) {
		$scenario = substr( $arg, 11 );
	} elseif ( str_starts_with( $arg, '--core=' ) ) {
		$core_arg = substr( $arg, 7 );
	} elseif ( str_starts_with( $arg, '--fallback-core=' ) ) {
		$fallback_core = substr( $arg, 16 );
	} else {
		$feedback_cores[] = $arg;
	}
}

if ( 'providers' === $scenario ) {
	// 子程序：供應商管理頁的「已停用」通知。只載入真核心的通知元件；YSAdminAssets 換成替身（不是重做頁、記下浮出通知腳本有沒有被要求）。
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['v306_runtime'] = 0;
	$GLOBALS['v306_no_cap']  = false;
	$GLOBALS['v306_open']    = false;
	define( 'YS_CART_NEWEBPAY_DIR', $root . '/' );
	define( 'YS_CART_NEWEBPAY_BASENAME', 'ys-cart-newebpay/ys-cart-newebpay.php' );
	define( 'YS_CART_NEWEBPAY_VERSION', '1.1.3' );
	eval( 'namespace YangSheep\\Ecommerce\\Core\\Provider; final class YSProviderLifecycleState { public static function is_provider_enabled( string $id, array $manifest = [], bool $force = false ): bool { return $GLOBALS["v306_open"]; } }' );
	eval( 'namespace YangSheep\\Ecommerce\\Admin; final class YSAdminAssets { public static function is_rebuilt_request(): bool { return false; } public static function ensure_feedback_runtime( bool $with_core_api = false ): void { ++$GLOBALS["v306_runtime"]; } }' );
	if ( ! function_exists( 'current_user_can' ) ) {
		function current_user_can( $cap ): bool { return 'manage_options' === $cap && ! $GLOBALS['v306_no_cap']; }
		function sanitize_key( $value ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
		function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( (string) $value ); }
		function __( $text, $domain = 'default' ): string { return (string) $text; }
		function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
		function esc_attr( $value ): string { return esc_html( $value ); }
		function esc_url( $value ): string { return esc_html( $value ); }
		function add_action( ...$args ): void {}
		function add_filter( ...$args ): void {}
	}
	require_once $core_arg . '/tests/Support/src-autoload.php';
	// 正式環境由核心的 autoloader 載入；測試用的後備 autoloader 不理會 class_exists／method_exists 觸發的載入，先載入真的元件。
	require_once $core_arg . '/src/Admin/Partials/YSAdminNoticePartial.php';
	spl_autoload_register( static function ( string $name ) use ( $root ): void {
		$prefix = 'YangSheep\\YSCartNewebpay\\';
		if ( str_starts_with( $name, $prefix ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
		}
	} );
	$variants = [
		'providers_flag'    => [ [ 'page' => 'ys-ec-providers', 'ys_ec_provider_updated' => '1', 'ys_ec_newebpay_disabled' => '1' ], false ],
		'providers_no_flag' => [ [ 'page' => 'ys-ec-providers', 'ys_ec_provider_updated' => '1' ], false ],
		'other_page_flag'   => [ [ 'page' => 'ys-provider-newebpay', 'ys_ec_newebpay_disabled' => '1' ], false ],
		'no_capability'     => [ [ 'page' => 'ys-ec-providers', 'ys_ec_newebpay_disabled' => '1' ], true ],
		'reopened'          => [ [ 'page' => 'ys-ec-providers', 'ys_ec_newebpay_disabled' => '1' ], false ],
	];
	$out = [];
	foreach ( $variants as $name => [ $get, $no_cap ] ) {
		$_GET = $get;
		$GLOBALS['v306_no_cap']  = $no_cap;
		$GLOBALS['v306_runtime'] = 0;
		$GLOBALS['v306_open']    = 'reopened' === $name;
		ob_start();
		\YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings::render_disabled_notice();
		$out[ $name ] = [ 'html' => (string) ob_get_clean(), 'runtime' => $GLOBALS['v306_runtime'] ];
	}
	echo json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
	exit( 0 );
}

$notice_source = static fn( string $core ): string => (string) @file_get_contents( $core . '/src/Admin/Partials/YSAdminNoticePartial.php' );
$has_feedback  = static fn( string $core ): bool => str_contains( $notice_source( $core ), 'public static function feedback(' ) && str_contains( $notice_source( $core ), 'public static function line(' );
$usable        = static fn( string $core ): bool => '' !== $core && is_file( $core . '/tests/Support/src-autoload.php' ) && is_file( $core . '/src/Admin/Ui/YSAdminUi.php' ) && str_contains( $notice_source( $core ), 'public static function render(' );
$gate_ok = [] !== $feedback_cores && $usable( $fallback_core ) && ! str_contains( $notice_source( $fallback_core ), 'function feedback(' ) && ! str_contains( $notice_source( $fallback_core ), 'function line(' );
foreach ( $feedback_cores as $core ) {
	$gate_ok = $gate_ok && $usable( $core ) && $has_feedback( $core );
}
if ( ! $gate_ok ) {
	fwrite( STDERR, "HOST_GATE: usage: php -n v306_save_feedback_toast_behavior.php <core with Notice::feedback and ::line>... --fallback-core=<V3 core without either>\n" );
	exit( 2 );
}

$pass  = 0;
$fail  = 0;
$check = static function ( string $name, bool $ok, string $detail = '' ) use ( &$pass, &$fail ): void {
	if ( $ok ) {
		++$pass;
		echo "PASS {$name}\n";
		return;
	}
	++$fail;
	echo "FAIL {$name}" . ( '' !== $detail ? ' — ' . $detail : '' ) . "\n";
};

$fixture = $root . '/tests/fixtures/unify-a10/legacy.json';
$config  = json_decode( (string) file_get_contents( $fixture ), true, 512, JSON_THROW_ON_ERROR );
$base    = [];
foreach ( $config['cases'] as $case ) {
	$base[ $case['id'] ] = $case['settings'];
}

$child = static function ( array $command, string $core ) use ( $root ): string {
	$env                      = getenv();
	$env['YS_CART_CORE_ROOT'] = $core;
	$process                  = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $root, $env, [ 'bypass_shell' => true ] );
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Cannot run child process.' );
	}
	fclose( $pipes[0] );
	$stdout = (string) stream_get_contents( $pipes[1] );
	$stderr = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$rc = proc_close( $process );
	if ( 0 !== $rc || '' !== $stderr ) {
		throw new RuntimeException( 'Child failed rc=' . $rc . ' ' . $stderr . ' ' . substr( $stdout, 0, 400 ) );
	}
	return $stdout;
};
$render = static function ( string $core, array $case, string $mode = 'kh' ) use ( $root, $fixture, $child ): string {
	$stdout = $child( [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), $root . '/tests/Support/unify-a10-render-probe.php', $root, $mode, base64_encode( json_encode( $case, JSON_THROW_ON_ERROR ) ), $fixture ], $core );
	return (string) json_decode( $stdout, true, 512, JSON_THROW_ON_ERROR )['html'];
};

$xpath = static function ( string $html ): DOMXPath {
	$doc      = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="UTF-8"><div id="v306-root">' . $html . '</div>' );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	return new DOMXPath( $doc );
};
$text = static fn( DOMNode $node ): string => trim( (string) preg_replace( '/\s+/u', ' ', $node->textContent ) );
$has_class = static fn( string $class ): string => 'contains(concat(" ",normalize-space(@class)," ")," ' . $class . ' ")';

/**
 * 存檔結果提示的問題清單（空陣列＝沒問題）。
 *
 * @param string      $expect      success｜failure｜none
 * @param string      $message     預期的文字
 * @param array<int,string> $query 預期的網址鍵
 * @param string|null $first_field 失敗時紅字要排在它前面的第一個欄位 name
 * @return list<string>
 */
$problems = static function ( string $html, bool $central, string $expect, string $message, array $query, ?string $first_field ) use ( $xpath, $text, $has_class ): array {
	$x       = $xpath( $html );
	$toasts  = $x->query( '//*[@data-ysca-operation-feedback]' );
	$lines   = $x->query( '//*[' . $has_class( 'ysca-notice-line' ) . ']' );
	$success = $x->query( '//*[' . $has_class( 'ysca-notice--success' ) . ']' );
	$danger  = $x->query( '//*[' . $has_class( 'ysca-notice--danger' ) . ']' );
	$out     = [];
	if ( 'none' === $expect ) {
		if ( 0 !== $toasts->length || 0 !== $lines->length || 0 !== $success->length || 0 !== $danger->length ) {
			$out[] = 'save feedback shown without a save result';
		}
		return $out;
	}
	if ( ! $central ) {
		$boxes = 'success' === $expect ? $success : $danger;
		$other = 'success' === $expect ? $danger : $success;
		if ( 1 !== $boxes->length || $message !== $text( $boxes->item( 0 ) ) ) {
			$out[] = 'old core lost the boxed ' . $expect . ' notice';
		}
		if ( 0 !== $other->length ) {
			$out[] = 'old core shows the opposite boxed notice';
		}
		if ( 0 !== $toasts->length || 0 !== $lines->length ) {
			$out[] = 'old core output uses feedback or line markup';
		}
		return $out;
	}
	if ( 0 !== $success->length || 0 !== $danger->length ) {
		$out[] = 'boxed save notice remains';
	}
	if ( 1 !== $toasts->length ) {
		$out[] = 'expected exactly one toast, found ' . $toasts->length;
	} else {
		$toast = $toasts->item( 0 );
		if ( ( 'success' === $expect ? 'success' : 'danger' ) !== $toast->getAttribute( 'data-ysca-operation-feedback' ) ) {
			$out[] = 'toast tone is ' . $toast->getAttribute( 'data-ysca-operation-feedback' );
		}
		if ( ! $toast->hasAttribute( 'hidden' ) || 'span' !== $toast->nodeName ) {
			$out[] = 'toast node is not the hidden core feedback span';
		}
		if ( $message !== $text( $toast ) ) {
			$out[] = 'toast text differs';
		}
		if ( implode( ' ', $query ) !== $toast->getAttribute( 'data-ysca-operation-query' ) ) {
			$out[] = 'toast query keys are "' . $toast->getAttribute( 'data-ysca-operation-query' ) . '"';
		}
	}
	if ( 'success' === $expect ) {
		if ( 0 !== $lines->length ) {
			$out[] = 'success adds an inline line';
		}
		return $out;
	}
	if ( str_contains( $html, SAVED_TEXT ) ) {
		$out[] = 'failure still says saved';
	}
	if ( 1 !== $lines->length ) {
		$out[] = 'expected exactly one inline red line, found ' . $lines->length;
		return $out;
	}
	$line = $lines->item( 0 );
	if ( $message !== $text( $line ) ) {
		$out[] = 'inline line text differs';
	}
	if ( 'alert' !== $line->getAttribute( 'role' ) || ! str_contains( ' ' . $line->getAttribute( 'class' ) . ' ', ' text-danger-emphasis ' ) ) {
		$out[] = 'inline line is not the red alert line';
	}
	if ( 0 === $x->query( 'ancestor::form', $line )->length ) {
		$out[] = 'inline line is outside the form';
	}
	if ( null !== $first_field && ( 0 === $x->query( 'following::input[@name="' . $first_field . '"]', $line )->length || 0 !== $x->query( 'preceding::input[@name="' . $first_field . '"]', $line )->length ) ) {
		$out[] = 'inline line is not before the first field ' . $first_field;
	}
	return $out;
};

$toast_re = '~<span hidden data-ysca-operation-feedback="[^"]*" data-ysca-operation-query="[^"]*"[^>]*>[^<]*</span>~';
$line_re  = '~<div class="ysca-notice-line[^"]*"[^>]*>[^<]*</div>~';
/**
 * 改壞的輸出（每一種都要被判出問題）。
 *
 * @return array<string,string>
 */
$mutants = static function ( string $html, bool $central, string $expect, string $message ) use ( $toast_re, $line_re ): array {
	if ( 'none' === $expect ) {
		return [ 'toast leaked' => $html . '<span hidden data-ysca-operation-feedback="success" data-ysca-operation-query="saved">' . SAVED_TEXT . '</span>' ];
	}
	$tone = 'success' === $expect ? 'success' : 'danger';
	$box  = '<div class="ysca-notice ysca-notice--' . $tone . ' alert alert-' . $tone . ' mb-0" role="status"><span>' . $message . '</span></div>';
	if ( ! $central ) {
		return [
			'box replaced by toast' => (string) preg_replace( '~<div class="ysca-notice ysca-notice--' . $tone . '[^"]*"[^>]*>.*?</div>~s', '<span hidden data-ysca-operation-feedback="' . $tone . '" data-ysca-operation-query="saved">' . $message . '</span>', $html, 1 ),
		];
	}
	$out = [
		'boxed notice back'  => $box . $html,
		'toast dropped'      => (string) preg_replace( $toast_re, '', $html, 1 ),
		'toast tone changed' => str_replace( 'data-ysca-operation-feedback="' . $tone . '"', 'data-ysca-operation-feedback="info"', $html ),
		'toast query dropped' => (string) preg_replace( '~data-ysca-operation-query="[^"]*"~', 'data-ysca-operation-query=""', $html, 1 ),
		'toast text changed' => (string) preg_replace_callback( $toast_re, static fn( array $m ): string => str_replace( '>' . $message . '<', '>已處理。<', $m[0] ), $html, 1 ),
	];
	if ( 'success' === $expect ) {
		$out['red line added'] = $html . '<div class="ysca-notice-line text-danger-emphasis" role="alert">' . SAVED_TEXT . '</div>';
		return $out;
	}
	preg_match( $line_re, $html, $line );
	$without_line          = (string) preg_replace( $line_re, '', $html, 1 );
	$out['red line dropped'] = $without_line;
	$out['red line moved above the form'] = isset( $line[0] ) ? (string) preg_replace( '~<form\b~', $line[0] . '<form', $without_line, 1 ) : $html;
	$out['red line turned grey'] = str_replace( 'text-danger-emphasis', 'text-body-secondary', $html );
	$out['saved text added'] = $html . '<p>' . SAVED_TEXT . '</p>';
	return $out;
};

$cases = [
	'api saved=1'                  => [ [ 'id' => 'v306-api-saved', 'settings' => $base['api-configured'], 'get' => [ 'tab' => 'api', 'saved' => '1' ] ], 'success', SAVED_TEXT, [ 'saved', 'ys_ec_newebpay_saved' ], null ],
	'payment old saved flag only'  => [ [ 'id' => 'v306-payment-flag', 'settings' => $base['payment-configured'], 'get' => [ 'tab' => 'payment', 'ys_ec_newebpay_saved' => '1' ] ], 'success', SAVED_TEXT, [ 'saved', 'ys_ec_newebpay_saved' ], null ],
	'api saved=0'                  => [ [ 'id' => 'v306-api-failed', 'settings' => $base['api-configured'], 'get' => [ 'tab' => 'api', 'saved' => '0' ] ], 'failure', API_FAILURE, [ 'saved' ], 'ys_ec_newebpay_enabled' ],
	'payment saved=0'              => [ [ 'id' => 'v306-payment-failed', 'settings' => $base['payment-configured'], 'get' => [ 'tab' => 'payment', 'saved' => '0' ] ], 'failure', METHOD_FAILURE, [ 'saved' ], 'ys_ec_newebpay_credit_enabled' ],
	'api without a save result'    => [ [ 'id' => 'v306-api-plain', 'settings' => $base['api-configured'], 'get' => [ 'tab' => 'api' ] ], 'none', '', [], null ],
	'old admin page payment saved=0' => [ [ 'id' => 'v306-legacy-failed', 'settings' => $base['payment-configured'], 'get' => [ 'tab' => 'payment', 'saved' => '0' ] ], 'failure', METHOD_FAILURE, [ 'saved' ], null, 'v3-legacy' ],
];

$cores = [];
foreach ( $feedback_cores as $index => $core ) {
	$cores[ 'feedback core #' . ( $index + 1 ) ] = [ $core, true ];
}
$cores['core without feedback'] = [ $fallback_core, false ];

foreach ( $cores as $core_label => [ $core, $central ] ) {
	foreach ( $cases as $case_label => $row ) {
		[ $case, $expect, $message, $query, $first_field ] = $row;
		$mode       = $row[5] ?? 'kh';
		$as_central = $central && 'kh' === $mode; // 舊樣板照舊畫帶框，判法同沒有 feedback 的核心。
		$html       = $render( $core, $case, $mode );
		$found      = $problems( $html, $as_central, $expect, $message, $query, $first_field );
		$check( "{$core_label} {$case_label}: save result uses the expected presentation", [] === $found, implode( '; ', $found ) );
		foreach ( $mutants( $html, $as_central, $expect, $message ) as $mutant => $broken ) {
			$check( "{$core_label} {$case_label}: mutant '{$mutant}' is caught", $broken !== $html && [] !== $problems( $broken, $as_central, $expect, $message, $query, $first_field ) );
		}
	}

	// 結帳清單沒加進去的一行提示：[ 分頁, 存檔參數, 要不要出, 樣板, 第一個欄位 ]。
	foreach ( [
		'payment'                       => [ 'payment', [ 'saved' => '1' ], true, 'kh', 'ys_ec_newebpay_credit_enabled' ],
		'installment'                   => [ 'installment', [ 'saved' => '1' ], true, 'kh', 'ys_ec_newebpay_installment_enabled' ],
		'old admin page payment'        => [ 'payment', [ 'saved' => '1' ], true, 'v3-legacy', 'ys_ec_newebpay_credit_enabled' ],
		'payment save failed'           => [ 'payment', [ 'saved' => '0' ], false, 'kh', '' ],
		'payment without a save result' => [ 'payment', [], false, 'kh', '' ],
		'other tab'                     => [ 'api', [ 'saved' => '1' ], false, 'kh', '' ],
	] as $label => [ $tab, $get, $shown, $mode, $first ] ) {
		$html = $render( $core, [ 'id' => 'v306-list-' . $tab, 'settings' => $base['payment-configured'], 'get' => [ 'tab' => $tab, 'ys_newebpay_list_failed' => '1' ] + $get ], $mode );
		$x    = $xpath( $html );
		$hits = $x->query( '//*[contains(normalize-space(.),"' . LIST_TEXT . '") and not(*[contains(normalize-space(.),"' . LIST_TEXT . '")])]' );
		if ( ! $shown ) {
			$check( "{$core_label} checkout list note, {$label}: not printed", 0 === $hits->length );
			continue;
		}
		$node = $hits->item( 0 );
		$link = $x->query( '//a[contains(@href,"page=ys-ec-payment-setup")]' );
		$ok   = 1 === $hits->length && 1 === $link->length && LIST_LINK === $text( $link->item( 0 ) )
			&& 0 !== $x->query( 'following::input[@name="' . $first . '"]', $node )->length && 0 === $x->query( 'preceding::input[@name="' . $first . '"]', $node )->length
			&& 1 === substr_count( $html, SAVED_TEXT );
		if ( $central && 'kh' === $mode ) {
			$ok = $ok && str_contains( ' ' . $node->getAttribute( 'class' ) . ' ', ' ysca-notice-line text-body-secondary ' ) && 'alert' === $node->getAttribute( 'role' )
				&& 0 !== $x->query( 'ancestor::form', $node )->length && 0 === $x->query( '//*[' . $has_class( 'ysca-notice--warning' ) . ']' )->length;
		}
		$check( "{$core_label} checkout list note, {$label}: one line with a link to the payment setup page, next to the saved result", $ok,
			sprintf( 'notes=%d links=%d class=%s', $hits->length, $link->length, $node instanceof DOMElement ? $node->getAttribute( 'class' ) : '' ) );
	}

	// 繳費期限、刷卡秒數有幾格沒有存。
	foreach ( [ 'kh', 'v3-legacy' ] as $mode ) {
		$time = static fn ( string $errors, string $tab = 'payment', string $saved = '1' ): string => $render( $core, [ 'id' => 'v306-time-' . $mode, 'settings' => [ 'ys_ec_newebpay_atm_expire_days' => '7' ] + $base['payment-configured'], 'get' => [ 'tab' => $tab, 'saved' => $saved, 'ys_newebpay_time_errors' => $errors ] ], $mode );
		$html = $time( 'atm_expire_days,credit_seconds' );
		$x    = $xpath( $html );
		$own  = static fn ( string $words ): DOMNodeList => $x->query( '//*[contains(normalize-space(.),"' . $words . '") and not(*[contains(normalize-space(.),"' . $words . '")])]' );
		$near = static fn ( string $words, string $before, string $after ): bool => 1 === $own( $words )->length
			&& 0 !== $x->query( 'preceding::input[@name="' . $before . '"]', $own( $words )->item( 0 ) )->length && ( '' === $after || 0 !== $x->query( 'following::input[@name="' . $after . '"]', $own( $words )->item( 0 ) )->length );
		$note = $own( '其他設定已儲存。' );
		$node = $note->item( 0 );
		$ok   = 1 === $note->length && TIME_TEXT === $text( $node ) && ! str_contains( $html, '>' . SAVED_TEXT ) && 1 === substr_count( $html, SAVED_TEXT )
			&& $near( DAYS_ERROR, 'ys_ec_newebpay_atm_expire_days', 'ys_ec_newebpay_cvs_expire_days' ) && $near( SECONDS_ERROR, 'ys_ec_newebpay_credit_trade_seconds', 'ys_ec_newebpay_atm_expire_days' );
		$ok   = $ok && ( $central && 'kh' === $mode
			? 'danger' === $node->getAttribute( 'data-ysca-operation-feedback' ) && 'saved ys_ec_newebpay_saved ys_newebpay_time_errors ys_newebpay_limit_errors' === $node->getAttribute( 'data-ysca-operation-query' ) && 1 === $x->query( '//*[@data-ysca-operation-feedback]' )->length
			: 0 === $x->query( '//*[@data-ysca-operation-feedback]' )->length );
		$check( "{$core_label} {$mode} time limits: the note and one red line under each field that was not stored", $ok, substr( (string) preg_replace( '/\s+/', ' ', $html ), 0, 1500 ) );
		$input = $x->query( '//input[@name="ys_ec_newebpay_atm_expire_days"]' )->item( 0 );
		$check( "{$core_label} {$mode} time limits: the field shows the stored value, not the rejected one", $input instanceof DOMElement && '7' === $input->getAttribute( 'value' ) );
		foreach ( [ 'unknown fields only' => $time( 'zzz,<b>' ), 'another tab' => $time( 'atm_expire_days', 'api' ), 'the save failed' => $time( 'atm_expire_days', 'payment', '0' ) ] as $why => $html ) {
			$check( "{$core_label} {$mode} time limits: nothing extra when {$why}", ! str_contains( $html, '這一格沒有儲存' ) && ! str_contains( $html, '其他設定已儲存' ) );
		}
	}

	// 供應商管理頁的「已停用」通知。
	$result = json_decode( $child( [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), __FILE__, '--scenario=providers', '--core=' . $core ], $core ), true, 512, JSON_THROW_ON_ERROR );
	foreach ( [ 'providers_no_flag', 'other_page_flag', 'no_capability', 'reopened' ] as $quiet ) {
		$check( "{$core_label} providers page {$quiet}: nothing is printed", '' === $result[ $quiet ]['html'] && 0 === $result[ $quiet ]['runtime'] );
	}
	$disabled_problems = static function ( string $html, int $runtime ) use ( $central, $xpath, $text, $has_class ): array {
		$x      = $xpath( $html );
		$toasts = $x->query( '//*[@data-ysca-operation-feedback]' );
		$boxes  = $x->query( '//*[' . $has_class( 'ysca-notice' ) . ' or ' . $has_class( 'notice' ) . ']' );
		$out    = [];
		if ( ! $central ) {
			if ( 1 !== $boxes->length || DISABLED_TEXT !== $text( $boxes->item( 0 ) ) || ! str_contains( ' ' . $boxes->item( 0 )->getAttribute( 'class' ) . ' ', ' notice-success ' ) ) {
				$out[] = 'old core lost the WordPress-framed success notice';
			}
			if ( 0 !== $toasts->length ) {
				$out[] = 'old core output uses feedback markup';
			}
			return $out;
		}
		if ( 0 !== $boxes->length ) {
			$out[] = 'framed notice remains';
		}
		if ( 1 !== $toasts->length ) {
			$out[] = 'expected exactly one toast, found ' . $toasts->length;
		} else {
			$toast = $toasts->item( 0 );
			if ( 'success' !== $toast->getAttribute( 'data-ysca-operation-feedback' ) || DISABLED_TEXT !== $text( $toast ) || 'ys_ec_newebpay_disabled' !== $toast->getAttribute( 'data-ysca-operation-query' ) || ! $toast->hasAttribute( 'hidden' ) ) {
				$out[] = 'toast tone, text, hidden flag or query key differs';
			}
		}
		if ( $runtime < 1 ) {
			$out[] = 'feedback runtime was not requested';
		}
		return $out;
	};
	$flag  = $result['providers_flag'];
	$found = $disabled_problems( $flag['html'], (int) $flag['runtime'] );
	$check( "{$core_label} providers page with the disabled flag: saved notice uses the expected presentation", [] === $found, implode( '; ', $found ) );
	$broken_set = $central
		? [
			'framed notice back' => [ '<div class="notice notice-success"><p>' . DISABLED_TEXT . '</p></div>' . $flag['html'], (int) $flag['runtime'] ],
			'toast dropped'      => [ (string) preg_replace( $toast_re, '', $flag['html'], 1 ), (int) $flag['runtime'] ],
			'query key dropped'  => [ str_replace( 'data-ysca-operation-query="ys_ec_newebpay_disabled"', 'data-ysca-operation-query=""', $flag['html'] ), (int) $flag['runtime'] ],
			'runtime not loaded' => [ $flag['html'], 0 ],
		]
		: [
			'framed notice replaced by toast' => [ '<span hidden data-ysca-operation-feedback="success" data-ysca-operation-query="ys_ec_newebpay_disabled">' . DISABLED_TEXT . '</span>', (int) $flag['runtime'] ],
		];
	foreach ( $broken_set as $mutant => [ $broken, $runtime ] ) {
		$check( "{$core_label} providers page: mutant '{$mutant}' is caught", ( $broken !== $flag['html'] || $runtime !== (int) $flag['runtime'] ) && [] !== $disabled_problems( $broken, $runtime ) );
	}
}

echo "RESULT pass={$pass} fail={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
