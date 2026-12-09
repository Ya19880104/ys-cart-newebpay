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
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings;

$keys = YSNewebpaySettings::SETTING_KEYS;
$field = static function ( string $name, string $label, array $control, string $hint = '' ): void {
	Field::open( [ 'label' => $label, 'for' => $name, 'control' => [ 'name' => $name ] + $control, 'hint' => $hint ] );
	Field::close();
};
$toggle = static function ( string $alias, string $label, string $hint = '' ) use ( $field, $keys, $settings ): void {
	$field( $keys[ $alias ], $label, [ 'type' => 'toggle', 'value' => '1', 'checked' => '1' === (string) ( $settings[ $alias ] ?? '0' ) ], $hint );
};

Layout::stack_open();
if ( $saved ) {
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
	'action' => admin_url( 'admin-post.php' ),
	'hidden' => $hidden,
	'body' => static function () use ( $settings, $hash_key_is_set, $hash_iv_is_set, $nonce_action, $tab, $keys, $field, $toggle, $notify_url, $return_url, $store_callback_url, $shipping_notify_url ): void {
		wp_nonce_field( $nonce_action );
		Card::open( [ 'title' => YSNewebpaySettings::TABS[ $tab ] ] );
		Layout::stack_open();
		switch ( $tab ) {
			case 'api':
				$toggle( 'enabled', esc_html__( '啟用 NewebPay', 'ys-cart-newebpay' ) );
				$toggle( 'test_mode', esc_html__( '測試模式（Sandbox）', 'ys-cart-newebpay' ), esc_html__( '正式上線前請保持測試模式，並使用藍新測試商店資料。', 'ys-cart-newebpay' ) );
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
				break;
			case 'shipping':
				Text::render( [ 'text' => esc_html__( '運費、免運門檻與排序請到 YS CART 物流設定管理。免運門檻以折扣前商品小計計算。', 'ys-cart-newebpay' ) ] );
				Button::render( [ 'label' => esc_html__( '前往物流設定', 'ys-cart-newebpay' ), 'href' => admin_url( 'admin.php?page=ys-ec-shipping' ) ] );
				$descriptions = [
					'ys_ec_newebpay_ship_711_c2c' => esc_html__( '7-ELEVEN C2C 超商取貨，適用一般門市寄取件流程。', 'ys-cart-newebpay' ),
					'ys_ec_newebpay_ship_family_c2c' => esc_html__( '全家 C2C 超商取貨，使用藍新物流串接。', 'ys-cart-newebpay' ),
					'ys_ec_newebpay_ship_hilife_c2c' => esc_html__( '萊爾富 C2C 超商取貨，使用藍新物流串接。', 'ys-cart-newebpay' ),
					'ys_ec_newebpay_ship_ok_c2c' => esc_html__( 'OK mart C2C 超商取貨，使用藍新物流串接。', 'ys-cart-newebpay' ),
					'ys_ec_newebpay_ship_711_b2c' => esc_html__( '7-ELEVEN B2C 超商取貨，適用合約型物流流程。', 'ys-cart-newebpay' ),
				];
				foreach ( (array) ( $settings['logistics'] ?? [] ) as $id => $method ) {
					$field( 'shipping_' . $id . '_enabled', (string) ( $method['label'] ?? $id ), [ 'type' => 'toggle', 'value' => '1', 'checked' => '1' === (string) ( $method['enabled'] ?? '0' ) ], $descriptions[ $id ] ?? esc_html__( '使用藍新物流 API 建立超商取貨配送。', 'ys-cart-newebpay' ) );
				}
				break;
			case 'installment':
				$toggle( 'inst_enabled', esc_html__( '啟用信用卡分期', 'ys-cart-newebpay' ) );
				$field( $keys['inst_flag'], esc_html__( '分期期數', 'ys-cart-newebpay' ), [ 'type' => 'input', 'value' => (string) ( $settings['inst_flag'] ?? '3,6,12' ), 'attrs' => [ 'placeholder' => '3,6,12' ] ] );
				break;
			case 'callbacks':
				foreach ( [ 'notify' => [ 'NotifyURL', $notify_url ], 'return' => [ 'ReturnURL', $return_url ], 'store' => [ esc_html__( '選店回呼', 'ys-cart-newebpay' ), $store_callback_url ], 'shipping' => [ esc_html__( '物流通知', 'ys-cart-newebpay' ), $shipping_notify_url ] ] as $id => [ $label, $url ] ) {
					$field( 'ys-newebpay-callback-' . $id, $label, [ 'type' => 'input', 'unnamed' => true, 'value' => $url, 'attrs' => [ 'readonly' => true ] ] );
				}
				break;
			case 'log':
				$toggle( 'debug_enabled', esc_html__( '啟用除錯記錄', 'ys-cart-newebpay' ) );
				break;
		}
		Layout::stack_close();
		Card::close();
		Button::render( [ 'label' => esc_html__( '儲存設定', 'ys-cart-newebpay' ), 'type' => 'submit', 'variant' => 'primary' ] );
	},
] );
Layout::stack_close();
