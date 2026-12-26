<?php
/** A10：真實核心元件、不可變的舊介面位元組，以及表單與前端掛點對照。 */
declare( strict_types=1 );

$root = dirname( __DIR__, 2 );
$fixture_path = $root . '/tests/fixtures/unify-a10/legacy.json';
$fixture = json_decode( file_get_contents( $fixture_path ), true, 512, JSON_THROW_ON_ERROR );
$core = getenv( 'YS_CART_CORE_ROOT' );
if ( ! is_string( $core ) || ! is_file( $core . '/tests/Support/src-autoload.php' ) ) {
	fwrite( STDERR, "HOST_GATE: set YS_CART_CORE_ROOT to the V3 core export; no core source is vendored.\n" ); exit( 2 );
}
$render_inputs = [ $root . '/' . $fixture['source'], $root . '/' . $fixture['kh_template'], $core . '/src/Admin/Ui/YSAdminUi.php', $core . '/tests/Support/src-autoload.php', ...( glob( $core . '/src/Admin/Partials/*.php' ) ?: [] ) ];
if ( null !== $fixture['legacy_template'] ) { $render_inputs[] = $root . '/' . $fixture['legacy_template']; }
foreach ( $render_inputs as $path ) {
	if ( str_contains( file_get_contents( $path ), "\r\n" ) ) { fwrite( STDERR, "HOST_GATE: CRLF rendering input {$path}; use an exact Git-object export; do not normalize golden output.\n" ); exit( 2 ); }
}
$run_dir = sys_get_temp_dir() . '/ys-a10-' . $fixture['slug'] . '-' . gmdate( 'Ymd\THis\Z' ) . '-' . getmypid();
if ( ! mkdir( $run_dir, 0777, true ) ) { throw new RuntimeException( 'Cannot retain child raw.' ); }
$pass = $fail = 0;
function a10_check( string $name, bool $ok ): void {
	global $pass, $fail;
	if ( $ok ) { ++$pass; echo "[PASS] {$name}\n"; } else { ++$fail; echo "[FAIL] {$name}\n"; }
}
function a10_probe( string $mode, array $case ): array {
	global $root, $fixture_path, $run_dir;
	// 1.1.0：子程序也不讀 php.ini（-n），跟主程序同一組擴充（dom、libxml 內建）。
	$command = [ PHP_BINARY, '-n', $root . '/tests/Support/unify-a10-render-probe.php', $root, $mode, base64_encode( json_encode( $case, JSON_THROW_ON_ERROR ) ), $fixture_path ];
	$out = $run_dir . '/' . $case['id'] . '-' . $mode;
	$process = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $out . '.stdout', 'x' ], 2 => [ 'file', $out . '.stderr', 'x' ] ], $pipes, $root, null, [ 'bypass_shell' => true, 'create_new_console' => false ] );
	if ( ! is_resource( $process ) ) { throw new RuntimeException( 'Cannot run renderer.' ); }
	fclose( $pipes[0] ); $rc = proc_close( $process );
	$raw = file_get_contents( $out . '.stdout' ); $error = file_get_contents( $out . '.stderr' );
	if ( 0 !== $rc || '' !== $error ) { throw new RuntimeException( 'Renderer failed: ' . $out . ' rc=' . $rc . ' ' . $error ); }
	return json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
}
function a10_dom( string $html ): array {
	$d = new DOMDocument(); libxml_use_internal_errors( true );
	$d->loadHTML( '<?xml encoding="UTF-8">' . $html ); libxml_clear_errors();
	return [ $d, new DOMXPath( $d ) ];
}
function a10_controls( string $html, bool $legacy = false ): array {
	[ $d, $x ] = a10_dom( $html ); $result = []; $unnamed = 0;
	foreach ( $x->query( '//input|//select|//textarea' ) as $n ) {
		$row = [ 'name' => $n->getAttribute( 'name' ), 'tag' => $n->tagName ];
		$id = $n->getAttribute( 'id' );
		// 舊頁缺少的 id 只按固定命名補期望，既有 id 則逐字保存。
		if ( $legacy && '' === $id && 'hidden' !== $n->getAttribute( 'type' ) ) { $id = '' !== $row['name'] ? $row['name'] : 'ys-newebpay-callback-' . [ 'notify', 'return', 'store', 'shipping' ][ $unnamed++ ]; }
		$row['id'] = $id;
		foreach ( [ 'type', 'value', 'autocomplete', 'placeholder', 'pattern', 'maxlength', 'min', 'max', 'step', 'spellcheck' ] as $a ) { if ( $n->hasAttribute( $a ) ) { $row[ $a ] = $n->getAttribute( $a ); } }
		foreach ( [ 'checked', 'required', 'disabled', 'readonly' ] as $a ) { $row[ $a ] = $n->hasAttribute( $a ); }
		if ( 'select' === $n->tagName ) {
			$row['options'] = [];
			foreach ( $n->getElementsByTagName( 'option' ) as $o ) { $row['options'][] = [ $o->getAttribute( 'value' ), $o->hasAttribute( 'selected' ), $o->hasAttribute( 'disabled' ) ]; }
		}
		$result[] = $row;
	}
	usort( $result, static fn( $a, $b ) => $a['name'] <=> $b['name'] );
	return $result;
}

/**
 * 2026-12-19 具名期望變更（feat/env-radio-1219）：新版後台的執行環境從一個開關改成「正式環境」「測試環境」兩個 radio
 * （name 同原本的設定鍵，value 0／1，id 為 {鍵}-0／{鍵}-1）。舊頁照舊是一個勾選框。對照舊頁之前，把新版的兩個 radio
 * 換回舊頁那一個勾選框的形狀（id＝鍵、type checkbox、value 1、checked＝選到測試環境）；radio 本身的事實另外核
 * （剛好兩個、value 與 id 照順序、剛好一個被選），其餘控制項照舊逐欄相同。
 *
 * @param list<array<string,mixed>> $controls a10_controls() 的新版頁結果。
 * @return array{0:list<array<string,mixed>>,1:bool} 換回後的控制項、radio 事實是否成立（沒有 radio 時為 true）。
 */
function a10_env_project( array $controls ): array {
	$name   = 'ys_ec_newebpay_test_mode';
	$radios = array_values( array_filter( $controls, static fn( array $row ): bool => $name === $row['name'] && 'radio' === ( $row['type'] ?? '' ) ) );
	if ( [] === $radios ) {
		return [ $controls, true ];
	}
	$facts = 2 === count( $radios )
		&& [ '0', '1' ] === array_column( $radios, 'value' )
		&& [ $name . '-0', $name . '-1' ] === array_column( $radios, 'id' )
		&& 1 === count( array_filter( array_column( $radios, 'checked' ) ) );
	$rest  = array_values( array_filter( $controls, static fn( array $row ): bool => ! ( $name === $row['name'] && 'radio' === ( $row['type'] ?? '' ) ) ) );
	$rest[] = [ 'name' => $name, 'tag' => 'input', 'id' => $name, 'type' => 'checkbox', 'value' => '1', 'checked' => true === $radios[1]['checked'], 'required' => false, 'disabled' => false, 'readonly' => false ];
	usort( $rest, static fn( $a, $b ) => $a['name'] <=> $b['name'] );
	return [ $rest, $facts ];
}

$source = file_get_contents( $root . '/' . $fixture['source'] );
$template = file_get_contents( $root . '/' . $fixture['kh_template'] );
// data-ysca-dirty-guard 是交給 Form 元件的表單標記（YS CART 3.0.7 起按 Enter 不送出），不是樣式 class。
a10_check( 'Khamba template uses only Partial emitters; zero handwritten HTML and ysca classes', ! preg_match( '/<[A-Za-z!\/]|ysca-/', str_replace( "'data-ysca-dirty-guard'", '', $template ) ) );
a10_check( 'Markup selection detects the method and asks the request predicate', str_contains( $source, "method_exists( YSAdminAssets::class, 'is_rebuilt_request' ) && YSAdminAssets::is_rebuilt_request()" ) );
a10_check( 'No addon JS or CSS is introduced for presentation', ! str_contains( $template, '<script' ) && ! str_contains( $template, '<style' ) );
foreach ( $fixture['cases'] as $case ) {
	$label = $case['id'];
	$legacy = a10_probe( 'core2', $case );
	a10_check( $label . ' core 2.x output equals the pinned parent bytes', hash( 'sha256', $legacy['html'] ) === $case['sha256'] && $legacy['status'] === $case['status'] );
	$old_v3 = a10_probe( 'v3-legacy', $case );
	a10_check( $label . ' V3 predicate=false remains the same legacy bytes', $old_v3['html'] === $legacy['html'] && $old_v3['status'] === $legacy['status'] );
	$kh = a10_probe( 'kh', $case );
	a10_check( $label . ' method absence, false and true fixtures remain distinct', [ true, false, null ] === $legacy['predicate_fixture'] && [ true, true, false ] === $old_v3['predicate_fixture'] && [ true, true, true ] === $kh['predicate_fixture'] );
	a10_check( $label . ' opt-in preserves other providers and claims only empty action', $kh['routes'] === [ 'another-addon' => [ 'edit' ], $fixture['page'] => [ '' ] ] );
	if ( 403 === $case['status'] ) {
		a10_check( $label . ' manage_options denial emits no content in either mode', 403 === $kh['status'] && '' === $kh['html'] && '' === $legacy['html'] ); continue;
	}
	[ $d, $x ] = a10_dom( $kh['html'] );
	[ $kh_controls, $env_facts ] = a10_env_project( a10_controls( $kh['html'] ) );
	a10_check( $label . ' Khamba fields preserve id/name/type/value/placeholder/required and constraints', $kh_controls === a10_controls( $legacy['html'], true ) );
	a10_check( $label . ' Khamba environment is two radios (values 0/1, ids in order, one checked) where the legacy page has one checkbox', $env_facts );
	a10_check( $label . ' classic POST URL, action and nonce stay intact', 1 === $x->query( '//form[@method="post" and @action="https://a10.example.test/wp-admin/admin-post.php"]' )->length && 1 === $x->query( '//input[@name="_wpnonce" and @value="fixture-' . $fixture['nonce'] . '"]' )->length );
	a10_check( $label . ' the settings form is marked so that only its button submits it; the legacy page is not', 1 === $x->query( '//form[@method="post" and @data-ysca-dirty-guard]//input[@name="ys_ec_newebpay_tab"]' )->length && ! str_contains( $legacy['html'], 'data-ysca-dirty-guard' ) );
	a10_check( $label . ' no ciphertext/secret value is disclosed', ! str_contains( $kh['html'], 'A10-CIPHERTEXT-' ) && 0 === $x->query( '//input[@type="password" and @value!=""]' )->length );
	a10_check( $label . ' real core Partials produce Khamba card and zero legacy visual classes', $x->query( '//*[contains(concat(" ",normalize-space(@class)," ")," card-x ")]' )->length > 0 && 0 === $x->query( '//*[contains(concat(" ",normalize-space(@class)," ")," card-body ") or contains(concat(" ",normalize-space(@class)," ")," ysca-input ") or contains(concat(" ",normalize-space(@class)," ")," btn-primary ")]' )->length );
	// 完整掃描每個 class；只認固定核心元件的身分掛點與重做頁樣式。
	// 1.1.0：加 fw-bold、p-2——YS CART 3.0.2 的 Field toggle 標題（YSAdminFieldPartial.php:1320 label.fw-bold）
	// 與 NavTabs 外框（YSAdminNavTabsPartial.php:473 div.card-x.p-2）；另一條線釘的是較舊的核心 30f0b25。
	$allowed_classes = explode( ' ', 'alert alert-link alert-success alert-warning align-items-center btn-dark-x btn-soft card-head card-x col-12 col-md-6 col-sm-4 col-sm-8 col-xl-3 d-block d-flex flex-wrap form-check form-check-input form-control form-label form-select form-switch form-text fs-5 fw-bold fw-normal fw-semibold g-3 gap-2 gap-3 mb-0 on p-2 pref-row row sm-btn small tabs text-body-secondary vstack ys-ec-password-toggle ysca-btn ysca-btn--primary ysca-btn--sm ysca-card ysca-description-list ysca-field ysca-kh ysca-notice ysca-notice--success ysca-notice--warning ysca-stack-md ysca-tabs ysca-tabs--navigation' );
	// 2026-12-19 具名加字（feat/env-radio-1219）：
	// - 執行環境改成兩個 radio：選項標籤 form-check-label；3.0.6 核心並排 column-gap-4 row-gap-2、選到才顯示的灰字 ysca-radio-note
	//   （3.0.5 核心的直排 vstack gap-2 原本就在表上）。
	// - YS CART 3.0.6 核心的開關（v3/306-admin-toggle-ux-1219）：標題與開關同一行 column-gap-3 row-gap-1、開關旁狀態字
	//   ysca-switch-state__on／__off（外框 form-check-label 同上）。這幾個字只在 3.0.6 核心出現，3.0.5 以前照舊不會有。
	array_push( $allowed_classes, 'form-check-label', 'column-gap-4', 'row-gap-2', 'ysca-radio-note', 'column-gap-3', 'row-gap-1', 'ysca-switch-state__on', 'ysca-switch-state__off' );
	// 2026-12-26 具名加字（1.1.6）：
	// - 欄位帶單位（NT$、公斤）：input-group、input-group-text、ysca-field-unit；區塊之間的距離 ysca-stack-section、gap-4（3.0.2 起都有）。
	// - YS CART 3.0.7 的左右兩欄排法：ysca-field-rows、ysca-field-line 一族、同一列兩格 ysca-field-twin、欄位寬度 ysca-field-w-sm／-lg（3.0.6 以前不會有）。
	array_push( $allowed_classes, 'input-group', 'input-group-text', 'ysca-field-unit', 'ysca-stack-section', 'gap-4', 'ysca-field-rows', 'ysca-field-line', 'ysca-field-line--check', 'ysca-field-line__name', 'ysca-field-line__body', 'ysca-field-twin', 'ysca-field-w-sm', 'ysca-field-w-lg' );
	$unknown = []; foreach ( $x->query( '//*[@class]' ) as $n ) { foreach ( preg_split( '/\s+/', trim( $n->getAttribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY ) as $c ) { if ( ! in_array( $c, $allowed_classes, true ) ) { $unknown[] = $c; } } }
	a10_check( $label . ' every emitted class belongs to the pinned core vocabulary' . ( [] === $unknown ? '' : ' unknown=' . implode( ',', array_unique( $unknown ) ) ), [] === $unknown );
	$unnamed = [];
	foreach ( $x->query( '//input[not(@type="hidden")]|//select|//textarea' ) as $node ) {
		$id = $node->getAttribute( 'id' );
		if ( '' === $id || 0 === $x->query( '//label[@for="' . $id . '"]' )->length ) { $unnamed[] = $id; }
	}
	a10_check( $label . ' every visible field has a connected visible label', [] === $unnamed );
	$unsafe = 0;
	foreach ( $x->query( '//*' ) as $node ) { foreach ( $node->attributes as $attr ) { if ( 'style' === $attr->name || str_starts_with( strtolower( $attr->name ), 'on' ) ) { ++$unsafe; } } }
	a10_check( $label . ' no inline style, event handler or script; hostile merchant stays escaped', 0 === $unsafe && 0 === $x->query( '//script|//img[@src="x"]' )->length );
	if ( 'jkopay' === $fixture['slug'] ) {
		a10_check( $label . ' both password toggles keep the frozen JS class and exact targets', 1 === $x->query( '//button[contains(concat(" ",normalize-space(@class)," ")," ys-ec-password-toggle ") and @data-target="ys_ec_jkopay_api_key"]' )->length && 1 === $x->query( '//button[contains(concat(" ",normalize-space(@class)," ")," ys-ec-password-toggle ") and @data-target="ys_ec_jkopay_secret_key"]' )->length );
		foreach ( [ '在結帳頁顯示街口支付選項', '送單到 uat-api.jkopay.com（測試環境）', '上線前請務必取消勾選，並使用正式環境的 store_id / api_key / secret_key。' ] as $text ) { a10_check( $label . ' original toggle description stays visible ' . $text, str_contains( $d->textContent, $text ) ); }
		$script_version = 'fixture-addon.' . substr( hash_file( 'sha256', $root . '/assets/js/admin/jkopay-test-connection.js' ), 0, 12 );
		a10_check( $label . ' modified script has a content-bound cache version and unchanged REST binding', $script_version === ( $kh['enqueues']['ys-ec-jkopay-test-connection']['version'] ?? null ) && 'https://a10.example.test/wp-json/ys-ecommerce-headless/v1/admin/jkopay/test-connection' === ( $kh['localized']['ys-ec-jkopay-test-connection']['value']['endpoint'] ?? null ) && 'fixture-wp-rest' === ( $kh['localized']['ys-ec-jkopay-test-connection']['value']['nonce'] ?? null ) );
	}
	if ( 'paynow' === $fixture['slug'] ) {
		[ $ld, $lx ] = a10_dom( $legacy['html'] );
		$descriptions = [ '供應商狀態' => [ '由 YS CART 供應商管理控制' ], 'API 模式' => [ '目前送到 PayNow 測試環境', '目前送到 PayNow 正式 API' ], 'API 憑證' => [ '商店代號、加密金鑰、加密向量已保存', '請填入 PayNow API 憑證' ], '物流方法' => [ '方法啟用請到物流設定管理' ] ];
		foreach ( $descriptions as $title => $messages ) {
			$cards = $x->query( '//section[.//h5[text()="' . $title . '"]]' ); $expected = '';
			foreach ( $messages as $message ) { if ( str_contains( $ld->textContent, $message ) ) { $expected = $message; } }
			a10_check( $label . ' status card retains its original description ' . $title, '' !== $expected && 1 === $cards->length && str_contains( $cards->item( 0 )->textContent, $expected ) );
		}
	}
	foreach ( $fixture['js_ids'] as $id ) {
		[ $ld, $lx ] = a10_dom( $legacy['html'] );
		a10_check( $label . ' JS hook retains condition and identity ' . $id, $x->query( '//*[@id="' . $id . '"]' )->length === $lx->query( '//*[@id="' . $id . '"]' )->length );
	}
}
$missing = a10_probe( 'missing-class', $fixture['cases'][0] );
a10_check( 'Core without YSAdminAssets also renders the parent legacy UI', hash( 'sha256', $missing['html'] ) === $fixture['cases'][0]['sha256'] && [ false, false, null ] === $missing['predicate_fixture'] );
if ( 'jkopay' === $fixture['slug'] ) {
	$out = $run_dir . '/jkopay-status-node';
	$p = proc_open( [ 'node', $root . '/tests/regression/v30000_unify_a10_jkopay_status_behavior.mjs' ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $out . '.stdout', 'x' ], 2 => [ 'file', $out . '.stderr', 'x' ] ], $pipes, $root, null, [ 'bypass_shell' => true, 'create_new_console' => false ] );
	if ( ! is_resource( $p ) ) { throw new RuntimeException( 'Cannot run offline status probe.' ); }
	fclose( $pipes[0] ); $rc = proc_close( $p );
	a10_check( 'offline Node VM status behavior has no browser, network or inline style', 0 === $rc && '' === file_get_contents( $out . '.stderr' ) && str_contains( file_get_contents( $out . '.stdout' ), 'FAIL=0' ) );
}
if ( 'newebpay' === $fixture['slug'] ) {
	$payment_snapshot = 'ys_ec_newebpay_payment_snapshot';
	$shipping_snapshot = 'ys_ec_newebpay_shipping_snapshot';
	$shipping_enabled = [ 'ys_ec_newebpay_ship_711_c2c', 'ys_ec_newebpay_ship_ok_c2c' ];
	$settings = [
		'ys_provider_ys_newebpay_enabled' => '0',
		'ys_capability_ys_newebpay_payment_enabled' => '1',
		'ys_capability_ys_newebpay_shipping_enabled' => '1',
		'ys_methods_payment_state' => '{"ys_ec_newebpay_credit":{"enabled":true}}',
		'ys_methods_shipping_state' => json_encode( array_fill_keys( $shipping_enabled, [ 'enabled' => true ] ), JSON_THROW_ON_ERROR ),
	];
	$cases = [
		'payment'     => [ [ $payment_snapshot => 'credit_enabled' ], [ 'ys_ec_newebpay_credit_enabled' ] ],
		'installment' => [ [ $payment_snapshot => '' ], [] ],
		'shipping'    => [ [ $shipping_snapshot => implode( ',', $shipping_enabled ) ], array_map( static fn( string $id ): string => 'shipping_' . $id . '_enabled', $shipping_enabled ) ],
		'api'         => [ [], null ],
	];

	foreach ( [ 'v3-legacy', 'kh' ] as $mode ) {
		foreach ( $cases as $tab => [ $expected_snapshots, $expected_checked ] ) {
			$probe = a10_probe( $mode, [
				'id' => 'lifecycle-' . $tab,
				'settings' => 'installment' === $tab ? [ 'ys_methods_payment_state' => '{}' ] + $settings : $settings,
				'get' => [ 'tab' => $tab ],
				'provider_lifecycle' => true,
			] );
			[ , $xpath ] = a10_dom( $probe['html'] );
			$form = '//form[@method="post" and @action="https://a10.example.test/wp-admin/admin-post.php"]';
			$snapshot_inputs = $xpath->query( $form . '//input[@name="' . $payment_snapshot . '" or @name="' . $shipping_snapshot . '"]' );
			$snapshots = [];
			foreach ( $snapshot_inputs as $input ) {
				if ( 'hidden' === $input->getAttribute( 'type' ) && $input->hasAttribute( 'value' ) ) {
					$snapshots[ $input->getAttribute( 'name' ) ] = $input->getAttribute( 'value' );
				}
			}
			$checked_names = [];
			foreach ( $xpath->query( $form . '//input[@type="checkbox" and @checked]' ) as $input ) {
				$checked_names[] = $input->getAttribute( 'name' );
			}
			a10_check( $mode . ' ' . $tab . ' paused provider renders the expected lifecycle snapshot and switches',
				200 === $probe['status'] && 1 === $xpath->query( $form )->length
				&& count( $expected_snapshots ) === $snapshot_inputs->length && $expected_snapshots === $snapshots
				&& ( null === $expected_checked || $expected_checked === $checked_names ) );
		}
	}

	// 收款待核分頁已拆。舊書籤 tab=review 在兩種介面都退回 API 設定分頁（設定表單照出），
	// 分頁列沒有「收款待核」，頁面任何地方都沒有這四個字。
	$review_case = [ 'id' => 'review-tab', 'settings' => $fixture['cases'][1]['settings'], 'get' => [ 'tab' => 'review' ] ];
	foreach ( [ 'v3-legacy', 'kh' ] as $mode ) {
		$probe = a10_probe( $mode, $review_case );
		[ $review_dom, $review_x ] = a10_dom( $probe['html'] );
		// 舊介面是 a[href]；YS CART 3.0.2 的 NavTabs 是 button[data-ys-kh-href]（導頁由外框 JS 委派）。
		$review_links = $review_x->query( '//a[contains(@href,"tab=review")]|//button[contains(@data-ys-kh-href,"tab=review")]' )->length;
		a10_check( $mode . ' removed review tab falls back to the API settings form; no review tab or text anywhere',
			200 === $probe['status']
			&& 1 === $review_x->query( '//input[@name="action" and @value="ys_ec_newebpay_save_settings"]' )->length
			&& 1 === $review_x->query( '//input[@name="ys_ec_newebpay_tab" and @value="api"]' )->length
			&& str_contains( $review_dom->textContent, '儲存設定' )
			&& 0 === $review_links
			&& ! str_contains( $review_dom->textContent, '收款待核' ) );
	}

	// 1.1.0 本線：1.0.13 起物流方式分頁寫明免運門檻以折扣前商品小計計算；統一介面也要有同一句。
	// 子程序輸出檔以格 id＋模式命名且不得重複，另取一個 id。
	$ship_case = [ 'id' => 'shipping-note' ] + $fixture['cases'][4];
	foreach ( [ 'v3-legacy', 'kh' ] as $mode ) {
		$probe = a10_probe( $mode, $ship_case );
		[ $ship_dom ] = a10_dom( $probe['html'] );
		a10_check( $mode . ' shipping tab states the free-shipping threshold uses the pre-discount subtotal',
			'shipping' === ( $fixture['cases'][4]['get']['tab'] ?? '' ) && str_contains( $ship_dom->textContent, '免運門檻以折扣前商品小計計算' ) );
	}
}
echo 'A10 ' . $fixture['slug'] . ': PASS=' . $pass . ' FAIL=' . $fail . "\nRAW=" . $run_dir . "\n";
exit( $fail ? 1 : 0 );
