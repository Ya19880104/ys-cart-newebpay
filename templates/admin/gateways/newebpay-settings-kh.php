<?php
/** 統一設定頁的呈現；原設定與處理流程保持原樣。 */

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\Partials\YSAdminButtonPartial as Button;
use YangSheep\Ecommerce\Admin\Partials\YSAdminCardPartial as Card;
use YangSheep\Ecommerce\Admin\Partials\YSAdminFieldPartial as Field;
use YangSheep\Ecommerce\Admin\Partials\YSAdminFormPartial as Form;
use YangSheep\Ecommerce\Admin\Partials\YSAdminLayoutPartial as Layout;
use YangSheep\Ecommerce\Admin\Partials\YSAdminNavTabsPartial as NavTabs;
use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial as Notice;
use YangSheep\Ecommerce\Admin\Partials\YSAdminTextPartial as Text;
use YangSheep\Ecommerce\Admin\Ui\YSAdminUi;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings;

$keys = YSNewebpaySettings::SETTING_KEYS;
$field = static function ( string $name, string $label, array $control, string $hint = '', string $error = '', string $size = 'default' ): void {
	Field::open( [ 'label' => $label, 'for' => $name, 'control' => [ 'name' => $name ] + $control, 'hint' => $hint, 'error' => $error, 'size' => $size ] );
	Field::close();
};
$toggle = static function ( string $alias, string $label, string $hint = '' ) use ( $field, $keys, $settings ): void {
	$field( $keys[ $alias ], $label, [ 'type' => 'toggle', 'value' => '1', 'checked' => '1' === (string) ( $settings[ $alias ] ?? '0' ) ], $hint );
};
// 執行環境：「正式環境」「測試環境」兩個選項（核心有 field.radio_inline 時並排），選到測試環境時選項下方出灰字；存值照舊 '1'＝測試、'0'＝正式。
// 中央 radio_group 的 inline（並排）與選項的 checked_note（選到才顯示的灰字）看核心能力名 field.radio_inline（YSAdminUi::supports）；
// 沒有 supports 的核心退回看同一批加入的 Field 開關狀態字（kh_switch）在不在。都不看版本號。核心不支援時會把 inline、checked_note 默默丟掉，
// 這時照它原本的 radio_group 畫（兩個選項上下排列；它的 class_extra 只收核心自家前綴的 class，Bootstrap 排版工具類會被濾掉），
// 灰字改用選項的 description，只給目前選到的那一項（這種核心沒有依勾選狀態隱藏灰字的樣式）。
$environment = static function ( string $label, string $test_note, string $hint = '' ) use ( $keys, $settings ): void {
	$name    = $keys['test_mode'];
	$value   = '1' === (string) ( $settings['test_mode'] ?? '1' ) ? '1' : '0'; // 沒有這個鍵時同舊頁與預設值（default_for）：測試環境。
	$control = [ 'type' => 'radio_group', 'name' => $name, 'value' => $value ];
	$inline  = method_exists( YSAdminUi::class, 'supports' ) ? YSAdminUi::supports( 'field.radio_inline' ) : method_exists( Field::class, 'kh_switch' );
	if ( $inline ) {
		$control['inline']  = true;
		$control['options'] = [ '0' => esc_html__( '正式環境', 'ys-cart-newebpay' ), '1' => [ 'label' => esc_html__( '測試環境', 'ys-cart-newebpay' ), 'checked_note' => $test_note ] ];
	} else {
		$control['options'] = [ '0' => esc_html__( '正式環境', 'ys-cart-newebpay' ), '1' => '1' === $value ? [ 'label' => esc_html__( '測試環境', 'ys-cart-newebpay' ), 'description' => $test_note ] : esc_html__( '測試環境', 'ys-cart-newebpay' ) ];
	}
	Field::open( [ 'label' => $label, 'for' => $name, 'control' => $control, 'hint' => $hint ] );
	Field::close();
};

// 欄名在左、欄位在右（YS CART 3.0.7 起；之前的照舊上下排）。
Layout::stack_open( [ 'gap' => 'section', 'fields' => 'rows' ] );
// 存檔成功：核心有中央浮出通知時只交給它（右下浮出，送出後由核心從網址拿掉兩個存檔參數），不放頁首帶框提示；
// 沒有的核心照舊畫帶框提示。存檔失敗的浮出通知由設定頁送出，紅字印在下面表單卡片的最上面。
// 有幾格沒有存時（$unsaved_note）改成紅色的一則，那幾格下面各有一行原因。
if ( '' !== $unsaved_note ) {
	$save_feedback
		? Notice::feedback( [ 'tone' => 'danger', 'text' => $unsaved_note, 'query_keys' => [ 'saved', 'ys_ec_newebpay_saved', 'ys_newebpay_time_errors', 'ys_newebpay_limit_errors' ] ] )
		: Notice::render( [ 'tone' => 'danger', 'text' => $unsaved_note ] );
} elseif ( $saved && $save_feedback ) {
	Notice::feedback( [ 'tone' => 'success', 'text' => __( '設定已儲存。', 'ys-cart-newebpay' ), 'query_keys' => [ 'saved', 'ys_ec_newebpay_saved' ] ] );
} elseif ( $saved ) {
	Notice::render( [ 'tone' => 'success', 'text' => esc_html__( '設定已儲存。', 'ys-cart-newebpay' ) ] );
}
if ( '1' !== (string) ( $settings['enabled'] ?? '0' ) ) {
	Notice::render( [ 'tone' => 'warning', 'text' => esc_html__( '藍新供應商尚未啟用，金流與物流方法不會註冊到結帳流程。', 'ys-cart-newebpay' ) ] );
}
$items = [];
foreach ( array_replace( YSNewebpaySettings::TABS, $tabs ) as $key => $label ) {
	$items[] = [ 'label' => $label, 'href' => add_query_arg( 'tab', $key, $page_url ), 'active' => $tab === $key ];
}
NavTabs::render( [ 'items' => $items, 'a11y' => [ 'aria_label' => esc_html__( '藍新設定分頁', 'ys-cart-newebpay' ) ] ] );
$hidden = [ 'action' => 'ys_ec_newebpay_save_settings', 'ys_ec_newebpay_tab' => $tab ] + $snapshot_fields;
Form::render( [
	'id' => YSNewebpaySettings::FORM_ID, // 頁首的「儲存設定」用這個 id 送出這張表單。
	'action' => admin_url( 'admin-post.php' ),
	'hidden' => $hidden,
	'attrs' => [ 'data-ysca-dirty-guard' => '' ], // YS CART 3.0.7 起：按 Enter 不送出，要按「儲存設定」。
	'body' => static function () use ( $settings, $hash_key_is_set, $hash_iv_is_set, $nonce_action, $tab, $keys, $field, $toggle, $environment, $notify_url, $return_url, $store_callback_url, $shipping_notify_url, $save_failure, $list_note, $store_map_notes, $time_fields, $limit_fields, $head_save ): void {
		wp_nonce_field( $nonce_action );
		Card::open( [ 'title' => YSNewebpaySettings::TABS[ $tab ] ] );
		Layout::stack_open();
		if ( '' !== $save_failure ) {
			Notice::line( [ 'tone' => 'danger', 'text' => $save_failure ] );
		}
		if ( [] !== $list_note ) {
			method_exists( Notice::class, 'line' ) ? Notice::line( $list_note ) : Notice::render( $list_note );
		}
		switch ( $tab ) {
			case 'api':
				$toggle( 'enabled', esc_html__( '啟用 NewebPay', 'ys-cart-newebpay' ) );
				$environment( esc_html__( '執行環境', 'ys-cart-newebpay' ), esc_html__( '目前為測試環境，不會產生實際扣款，也不會建立實際託運單。', 'ys-cart-newebpay' ), esc_html__( '正式上線前請保持測試環境，並使用藍新測試商店資料。', 'ys-cart-newebpay' ) );
				$field( $keys['merchant_id'], esc_html__( '商店代號（Merchant ID）', 'ys-cart-newebpay' ), [ 'type' => 'input', 'value' => (string) ( $settings['merchant_id'] ?? '' ), 'attrs' => [ 'autocomplete' => 'off' ] ] );
				foreach ( [ 'hash_key' => [ 'Hash Key', $hash_key_is_set ], 'hash_iv' => [ 'Hash IV', $hash_iv_is_set ] ] as $alias => [ $label, $is_set ] ) {
					$field( $keys[ $alias ], $label, [ 'type' => 'input', 'input_type' => 'password', 'value' => '', 'attrs' => [ 'autocomplete' => 'new-password', 'placeholder' => $is_set ? esc_html__( '已儲存，留空不變更', 'ys-cart-newebpay' ) : '' ] ] );
				}
				Layout::cluster_open();
				Button::render( [ 'id' => 'ys-newebpay-test-connection', 'label' => esc_html__( '測試連線', 'ys-cart-newebpay' ), 'type' => 'button' ] );
				Text::render( [ 'id' => 'ys-newebpay-test-result', 'tag' => 'span', 'text' => '', 'tone' => 'muted', 'live' => 'polite' ] );
				Layout::cluster_close();
				break;
			case 'payment':
				foreach ( [
					'credit_enabled' => [ esc_html__( '信用卡一次付清', 'ys-cart-newebpay' ), esc_html__( '透過 NewebPay MPG 使用信用卡付款。', 'ys-cart-newebpay' ) ],
					'atm_enabled' => [ esc_html__( 'ATM 虛擬帳號', 'ys-cart-newebpay' ), esc_html__( '產生 ATM 轉帳帳號供顧客付款。', 'ys-cart-newebpay' ) ],
					'cvs_enabled' => [ esc_html__( '超商代碼', 'ys-cart-newebpay' ), esc_html__( '產生超商代碼供顧客付款。', 'ys-cart-newebpay' ) ],
					'barcode_enabled' => [ esc_html__( '超商條碼', 'ys-cart-newebpay' ), esc_html__( '產生條碼繳費資訊供顧客付款。', 'ys-cart-newebpay' ) ],
					'linepay_enabled' => [ 'LINE Pay', esc_html__( '透過 NewebPay MPG 使用 LINE Pay 付款。', 'ys-cart-newebpay' ) ],
					'applepay_enabled' => [ 'Apple Pay', esc_html__( '透過 NewebPay MPG 使用 Apple Pay 付款。', 'ys-cart-newebpay' ) ],
				] as $alias => [ $label, $hint ] ) {
					$toggle( $alias, $label, $hint );
				}
				foreach ( $time_fields as $limit ) {
					$field( $limit['name'], $limit['label'], [ 'type' => 'input', 'input_type' => 'number', 'value' => $limit['value'], 'attrs' => [ 'min' => $limit['min'], 'max' => $limit['max'] ] ], $limit['hint'], $limit['error'] );
				}
				break;
			case 'shipping':
				foreach ( $store_map_notes as $note ) {
					$note = [ 'tone' => 'danger', 'text' => $note ];
					method_exists( Notice::class, 'line' ) ? Notice::line( $note ) : Notice::render( $note );
				}
				Text::render( [ 'text' => esc_html__( '運費、免運門檻與排序請到 YS CART 物流設定管理。免運門檻以折扣前商品小計計算。', 'ys-cart-newebpay' ) ] );
				Layout::cluster_open();
				Button::render( [ 'label' => esc_html__( '前往物流設定', 'ys-cart-newebpay' ), 'href' => admin_url( 'admin.php?page=ys-ec-shipping' ) ] );
				Layout::cluster_close();
				Text::render( [ 'text' => esc_html__( '商品小計或總重量超過上限，結帳頁就不會出現那一種超商取貨。重量填 0 是不限制。訂閱每一期扣款前也照這個上限，超過時那一期不會扣款。', 'ys-cart-newebpay' ) ] );
				$descriptions = [
					'ys_ec_newebpay_ship_711_c2c' => esc_html__( '7-ELEVEN C2C 超商取貨，適用一般門市寄取件流程。', 'ys-cart-newebpay' ),
					'ys_ec_newebpay_ship_family_c2c' => esc_html__( '全家 C2C 超商取貨，使用藍新物流串接。', 'ys-cart-newebpay' ),
					'ys_ec_newebpay_ship_hilife_c2c' => esc_html__( '萊爾富 C2C 超商取貨，使用藍新物流串接。', 'ys-cart-newebpay' ),
					'ys_ec_newebpay_ship_ok_c2c' => esc_html__( 'OK mart C2C 超商取貨，使用藍新物流串接。', 'ys-cart-newebpay' ),
					'ys_ec_newebpay_ship_711_b2c' => esc_html__( '7-ELEVEN B2C 超商取貨，適用合約型物流流程。', 'ys-cart-newebpay' ),
				];
				Layout::stack_open( [ 'gap' => 4 ] ); // 每一種的開關和兩格上限靠在一起，種和種之間拉開。
				foreach ( (array) ( $settings['logistics'] ?? [] ) as $id => $method ) {
					Layout::stack_open();
					$field( 'shipping_' . $id . '_enabled', (string) ( $method['label'] ?? $id ), [ 'type' => 'toggle', 'value' => '1', 'checked' => '1' === (string) ( $method['enabled'] ?? '0' ) ], $descriptions[ $id ] ?? esc_html__( '使用藍新物流 API 建立超商取貨配送。', 'ys-cart-newebpay' ) );
					Layout::row_open( [ 'gutter' => 3, 'fields' => 'pair' ] );
					foreach ( $limit_fields[ $id ] ?? [] as $limit ) {
						Layout::col_open( [ 'md' => 6 ] );
						$field( $limit['name'], $limit['label'], [ 'type' => 'input', 'input_type' => 'number', 'value' => $limit['value'], $limit['side'] => $limit['unit'], 'attrs' => [ 'min' => $limit['min'], 'max' => $limit['max'], 'step' => $limit['step'], 'aria-label' => $limit['aria'] ] ], '', $limit['error'] );
						Layout::col_close();
					}
					Layout::row_close();
					Layout::stack_close();
				}
				Layout::stack_close();
				break;
			case 'installment':
				$toggle( 'inst_enabled', esc_html__( '啟用信用卡分期', 'ys-cart-newebpay' ) );
				$field( $keys['inst_flag'], esc_html__( '分期期數', 'ys-cart-newebpay' ), [ 'type' => 'input', 'value' => (string) ( $settings['inst_flag'] ?? '3,6,12' ), 'attrs' => [ 'placeholder' => '3,6,12' ] ] );
				break;
			case 'callbacks':
				foreach ( [ 'notify' => [ 'NotifyURL', $notify_url ], 'return' => [ 'ReturnURL', $return_url ], 'store' => [ esc_html__( '選店回呼', 'ys-cart-newebpay' ), $store_callback_url ], 'shipping' => [ esc_html__( '物流通知', 'ys-cart-newebpay' ), $shipping_notify_url ] ] as $id => [ $label, $url ] ) {
					// 藍新物流手冊 5.8：貨態更新通知的網址要由商店提供給藍新；建單時帶的 NotifyURL 只通知取貨完成。
					$hint = 'shipping' === $id ? esc_html__( '請把這個網址提供給藍新客服登記，配送中、到店的狀態才會自動更新；沒有登記時，可以在訂單頁按「查詢狀態」。', 'ys-cart-newebpay' ) : '';
					$field( 'ys-newebpay-callback-' . $id, $label, [ 'type' => 'input', 'unnamed' => true, 'value' => $url, 'attrs' => [ 'readonly' => true ] ], $hint, '', 'full' ); // 網址長，要看得到整串才好複製。
				}
				break;
			case 'log':
				$toggle( 'debug_enabled', esc_html__( '啟用除錯記錄', 'ys-cart-newebpay' ) );
				break;
		}
		Layout::stack_close();
		Card::close();
		if ( ! $head_save ) {
			Button::render( [ 'label' => esc_html__( '儲存設定', 'ys-cart-newebpay' ), 'type' => 'submit', 'variant' => 'primary' ] );
		}
	},
] );
Layout::stack_close();
