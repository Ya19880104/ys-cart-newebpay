<?php
/**
 * 新版後台（重做頁）API 分頁的執行環境：「正式環境」「測試環境」兩個選項（3.0.6 起並排），選到測試環境時選項下方出灰字。
 *
 * 用真核心元件畫（tests/Support/unify-a10-render-probe.php 的 kh 模式，子程序 -n），三種核心各畫一次：
 *   - 有能力名 field.radio_inline 的核心（YSAdminUi::supports( 'field.radio_inline' ) 為真）：中央 radio_group 並排
 *     （d-flex flex-wrap column-gap-4 row-gap-2），測試選項的灰字 div.form-text.ysca-radio-note 一律輸出（由核心樣式依勾選狀態顯示），
 *     灰字帶 id（選項 id-note），測試選項的 input 用 aria-describedby 指它。
 *   - 3.0.5（有 supports、沒有這個能力名）：同一個中央 radio_group 照它原本的畫法（vstack gap-2，選項上下排列；它的 class_extra
 *     只收核心自家前綴的 class），灰字用選項的 description（div.form-text#{id}-desc，input 帶 aria-describedby），只在目前選到測試環境時輸出。
 *   - 有 supports、有 Field::kh_switch、但沒有這個能力名的核心（加能力名之前的開關改版）：看能力名，所以同 3.0.5 的畫法。
 *     只看 kh_switch 的判斷在這種核心會畫成並排，這一組就是用來分辨兩種判斷的。
 * 三種都要：兩個 radio（name 同原本設定鍵、value 0／1、checked 跟存值）、沒有開關、標題「執行環境」接到群組、欄位說明接到群組。
 * 每組判式另拿改壞的輸出再判一次，改壞要紅。
 *
 * Run: php -n tests/regression/v306_environment_choice_behavior.php <有能力名的核心匯出根> <3.0.5 核心匯出根> <有 kh_switch、沒有能力名的核心匯出根>
 */

declare( strict_types=1 );

$root          = dirname( __DIR__, 2 );
$fixture       = $root . '/tests/fixtures/unify-a10/legacy.json';
$core_inline   = $argv[1] ?? '';
$core_305      = $argv[2] ?? '';
$core_switch   = $argv[3] ?? '';
foreach ( [ $core_inline, $core_305, $core_switch ] as $core ) {
	if ( ! is_file( $core . '/tests/Support/src-autoload.php' ) || ! is_file( $core . '/src/Admin/Partials/YSAdminFieldPartial.php' ) || ! is_file( $core . '/src/Admin/Ui/YSAdminUi.php' ) ) {
		fwrite( STDERR, "HOST_GATE: usage: php -n v306_environment_choice_behavior.php <core with field.radio_inline> <3.0.5 core> <core with Field::kh_switch but without field.radio_inline>\n" );
		exit( 2 );
	}
}
$source        = static fn( string $core, string $file ): string => (string) file_get_contents( $core . '/src/Admin/' . $file );
$has_switch    = static fn( string $core ): bool => str_contains( $source( $core, 'Partials/YSAdminFieldPartial.php' ), 'function kh_switch(' );
$has_supports  = static fn( string $core ): bool => str_contains( $source( $core, 'Ui/YSAdminUi.php' ), 'public static function supports(' );
$has_radio_cap = static fn( string $core ): bool => 1 === preg_match( "/'field\\.radio_inline'\\s*=>\\s*true/", $source( $core, 'Ui/YSAdminUi.php' ) );
if ( ! $has_radio_cap( $core_inline ) || ! $has_supports( $core_inline )
	|| $has_radio_cap( $core_305 ) || $has_switch( $core_305 ) || ! $has_supports( $core_305 )
	|| $has_radio_cap( $core_switch ) || ! $has_switch( $core_switch ) || ! $has_supports( $core_switch ) ) {
	fwrite( STDERR, "HOST_GATE: core 1 must declare field.radio_inline; core 2 (3.0.5) must have supports() but neither the capability nor Field::kh_switch; core 3 must have supports() and Field::kh_switch but not the capability.\n" );
	exit( 2 );
}

$pass = 0;
$fail = 0;
$check = static function ( string $name, bool $ok, string $detail = '' ) use ( &$pass, &$fail ): void {
	if ( $ok ) {
		++$pass;
		echo "PASS {$name}\n";
		return;
	}
	++$fail;
	echo "FAIL {$name}" . ( '' !== $detail ? ' — ' . $detail : '' ) . "\n";
};

$config = json_decode( (string) file_get_contents( $fixture ), true, 512, JSON_THROW_ON_ERROR );
$cases  = [];
foreach ( $config['cases'] as $case ) {
	if ( in_array( $case['id'], [ 'api-empty', 'api-configured' ], true ) ) {
		$cases[ $case['id'] ] = $case;
	}
}
if ( 2 !== count( $cases ) ) {
	fwrite( STDERR, "HOST_GATE: legacy.json lacks the api-empty / api-configured cases.\n" );
	exit( 2 );
}

$render = static function ( string $core, array $case ) use ( $root, $fixture ): string {
	$env                      = getenv();
	$env['YS_CART_CORE_ROOT'] = $core;
	$command                  = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), $root . '/tests/Support/unify-a10-render-probe.php', $root, 'kh', base64_encode( json_encode( $case, JSON_THROW_ON_ERROR ) ), $fixture ];
	$process                  = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $root, $env, [ 'bypass_shell' => true ] );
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
	$result = json_decode( $stdout, true, 512, JSON_THROW_ON_ERROR );
	return (string) $result['html'];
};

const ENV_NAME      = 'ys_ec_newebpay_test_mode';
const ENV_TITLE     = '執行環境';
const ENV_TEST_NOTE = '目前為測試環境，不會產生實際扣款，也不會建立實際託運單。';
const ENV_HINT      = '正式上線前請保持測試環境，並使用藍新測試商店資料。';

$xpath = static function ( string $html ): DOMXPath {
	$doc      = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="UTF-8">' . $html );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	return new DOMXPath( $doc );
};
$text = static fn( ?DOMNode $node ): string => null === $node ? '' : trim( (string) preg_replace( '/\s+/u', ' ', $node->textContent ) );

/**
 * 執行環境欄位的問題清單（空陣列＝沒問題）。
 *
 * @param string $html    整頁輸出。
 * @param bool   $central true＝3.0.6 中央並排；false＝3.0.5 退回畫法。
 * @param bool   $test    存值是不是測試環境。
 * @return list<string>
 */
$problems = static function ( string $html, bool $central, bool $test ) use ( $xpath, $text ): array {
	$x   = $xpath( $html );
	$out = [];
	if ( 0 !== $x->query( '//input[@name="' . ENV_NAME . '" and (@type="checkbox" or @role="switch")]' )->length ) {
		$out[] = 'still a switch';
	}
	$radios = $x->query( '//input[@type="radio" and @name="' . ENV_NAME . '"]' );
	if ( 2 !== $radios->length ) {
		return array_merge( $out, [ 'radio count ' . $radios->length ] );
	}
	$live  = $radios->item( 0 );
	$trial = $radios->item( 1 );
	if ( '0' !== $live->getAttribute( 'value' ) || '1' !== $trial->getAttribute( 'value' ) ) {
		$out[] = 'values not 0/1 in order';
	}
	if ( ENV_NAME . '-0' !== $live->getAttribute( 'id' ) || ENV_NAME . '-1' !== $trial->getAttribute( 'id' ) ) {
		$out[] = 'option ids';
	}
	if ( $live->hasAttribute( 'checked' ) === $test || $trial->hasAttribute( 'checked' ) !== $test ) {
		$out[] = 'checked does not follow the stored value';
	}
	foreach ( [ [ $live, '正式環境' ], [ $trial, '測試環境' ] ] as [ $input, $label ] ) {
		$for = $x->query( '//label[@for="' . $input->getAttribute( 'id' ) . '"]' );
		if ( 1 !== $for->length || $label !== $text( $for->item( 0 ) ) ) {
			$out[] = 'option label ' . $label;
		}
	}
	$group = $live->parentNode->parentNode;
	if ( ! ( $group instanceof DOMElement ) || 'radiogroup' !== $group->getAttribute( 'role' ) || $group !== $trial->parentNode->parentNode ) {
		return array_merge( $out, [ 'radios not in one radiogroup' ] );
	}
	$expected_class = $central ? 'd-flex flex-wrap column-gap-4 row-gap-2' : 'vstack gap-2';
	if ( $expected_class !== $group->getAttribute( 'class' ) ) {
		$out[] = 'group class "' . $group->getAttribute( 'class' ) . '"';
	}
	$title = $x->query( '//*[@id="' . ENV_NAME . '-label"]' );
	if ( ENV_NAME . '-label' !== $group->getAttribute( 'aria-labelledby' ) || 1 !== $title->length || ENV_TITLE !== $text( $title->item( 0 ) ) ) {
		$out[] = 'group name';
	}
	$hint = $x->query( '//*[@id="' . ENV_NAME . '-hint"]' );
	if ( ! in_array( ENV_NAME . '-hint', explode( ' ', $group->getAttribute( 'aria-describedby' ) ), true ) || 1 !== $hint->length || ENV_HINT !== $text( $hint->item( 0 ) ) ) {
		$out[] = 'field hint';
	}
	$live_box  = $live->parentNode;
	$trial_box = $trial->parentNode;
	if ( '' !== $text( $x->query( './/div[contains(concat(" ",normalize-space(@class)," ")," form-text ")]', $live_box )->item( 0 ) ) ) {
		$out[] = 'production option has a note';
	}
	$notes = $x->query( './/div[contains(concat(" ",normalize-space(@class)," ")," form-text ")]', $trial_box );
	if ( $central ) {
		// 3.0.6：測試選項的灰字一律輸出（核心樣式依勾選狀態顯示），class 是 form-text ysca-radio-note；
		// 灰字帶 id（選項 id-note），測試選項的 input 用 aria-describedby 指它。
		$note_id = ENV_NAME . '-1-note';
		if ( 1 !== $notes->length || 'form-text ysca-radio-note' !== $notes->item( 0 )->getAttribute( 'class' ) || ENV_TEST_NOTE !== $text( $notes->item( 0 ) ) ) {
			$out[] = '3.0.6 note';
		} elseif ( $note_id !== $notes->item( 0 )->getAttribute( 'id' ) ) {
			$out[] = '3.0.6 note id';
		}
		if ( ! in_array( $note_id, explode( ' ', $trial->getAttribute( 'aria-describedby' ) ), true ) ) {
			$out[] = '3.0.6 note not wired to the test option';
		}
	} elseif ( $test ) {
		// 3.0.5：選到測試環境時灰字是選項說明（有 id，input 用 aria-describedby 指它）。
		$desc_id = ENV_NAME . '-1-desc';
		if ( 1 !== $notes->length || 'form-text' !== $notes->item( 0 )->getAttribute( 'class' ) || $desc_id !== $notes->item( 0 )->getAttribute( 'id' )
			|| $desc_id !== $trial->getAttribute( 'aria-describedby' ) || ENV_TEST_NOTE !== $text( $notes->item( 0 ) ) ) {
			$out[] = '3.0.5 note when test is stored';
		}
	} elseif ( 0 !== $notes->length || str_contains( $html, ENV_TEST_NOTE ) ) {
		// 3.0.5 沒有依勾選狀態隱藏灰字的樣式：存正式環境時一個字都不能出現。
		$out[] = '3.0.5 note shown while production is stored';
	}
	if ( ! $central && str_contains( $html, 'ysca-radio-note' ) ) {
		$out[] = '3.0.5 output uses the 3.0.6 note class';
	}
	if ( str_contains( $html, '測試模式（Sandbox）' ) ) {
		$out[] = 'old switch caption remains';
	}
	return $out;
};

/**
 * 改壞的輸出（每一種都要被判出問題）。
 *
 * @return array<string,string>
 */
$mutants = static function ( string $html, bool $central, bool $test ): array {
	$group_class = $central ? 'd-flex flex-wrap column-gap-4 row-gap-2' : 'vstack gap-2';
	$out         = [
		// 3.0.6 改成直排、3.0.5 改成並排，都不是該核心的畫法。
		'group layout swapped' => str_replace( 'class="' . $group_class . '"', 'class="' . ( $central ? 'vstack gap-2' : 'd-flex flex-wrap column-gap-4 row-gap-2' ) . '"', $html ),
		// 兩個 radio 的 checked 各自反過來（有的拿掉、沒有的補上）＝選到另一個。
		'checked flipped'    => preg_replace_callback(
			'~<input(?=[^>]*type="radio")(?=[^>]*name="' . ENV_NAME . '")[^>]*>~',
			static fn( array $m ): string => preg_match( '~\schecked(?:=("|\')[^"\']*\1)?~', $m[0] )
				? (string) preg_replace( '~\schecked(?:=("|\')[^"\']*\1)?~', '', $m[0] )
				: substr( $m[0], 0, -1 ) . ' checked>',
			$html
		) ?? $html,
		'title renamed'      => str_replace( '>' . ENV_TITLE . '<', '>測試模式<', $html ),
		'hint dropped'       => str_replace( ENV_HINT, '', $html ),
		'one radio only'     => preg_replace( '~<input(?=[^>]*type="radio")(?=[^>]*value="0")[^>]*>~', '', $html, 1 ) ?? $html,
	];
	if ( $central ) {
		// 灰字的 id 拿掉、測試選項的 aria-describedby 拿掉，各自要紅。
		$out['note id dropped']    = str_replace( ' id="' . ENV_NAME . '-1-note"', '', $html );
		$out['note not described'] = preg_replace( '~(<input(?=[^>]*type="radio")(?=[^>]*name="' . ENV_NAME . '")(?=[^>]*value="1")[^>]*?)\saria-describedby="[^"]*"~', '$1', $html, 1 ) ?? $html;
	}
	if ( $central || $test ) {
		$out['note dropped'] = str_replace( ENV_TEST_NOTE, '', $html );
	} else {
		$out['note leaked'] = str_replace( '<label class="form-check-label" for="' . ENV_NAME . '-1">測試環境</label>', '<label class="form-check-label" for="' . ENV_NAME . '-1">測試環境</label><div class="form-text">' . ENV_TEST_NOTE . '</div>', $html );
	}
	return $out;
};

foreach ( [ 'with field.radio_inline' => [ $core_inline, true ], '3.0.5' => [ $core_305, false ], 'with kh_switch, no field.radio_inline' => [ $core_switch, false ] ] as $core_label => [ $core, $central ] ) {
	foreach ( $cases as $id => $case ) {
		$test = '1' === (string) ( $case['settings'][ ENV_NAME ] ?? '0' );
		$html = $render( $core, $case );
		$found = $problems( $html, $central, $test );
		$check( "core {$core_label} {$id}: environment is a radio pair in the core layout with the right note", [] === $found, implode( '; ', $found ) );
		foreach ( $mutants( $html, $central, $test ) as $mutant => $broken ) {
			$check( "core {$core_label} {$id}: mutant '{$mutant}' is caught", $broken !== $html && [] !== $problems( $broken, $central, $test ) );
		}
	}
}

echo "RESULT pass={$pass} fail={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
