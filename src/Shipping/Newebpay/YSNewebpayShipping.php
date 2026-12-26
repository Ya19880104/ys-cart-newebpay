<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

use YangSheep\Ecommerce\Shipping\YSShippingInterface;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayShippingLimits::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayShippingLimits.php';
}

abstract class YSNewebpayShipping implements YSShippingInterface {
	/** 沒有存過基本運費時收的金額（元）。 */
	private const DEFAULT_BASE_FEE = 60;

	protected string $id = '';
	protected string $title = '';
	protected string $type = 'cvs';

	public function get_id(): string {
		return $this->id;
	}

	public function get_title(): string {
		return $this->title;
	}

	public function get_provider(): string {
		return 'newebpay';
	}

	public function get_type(): string {
		return 'cvs';
	}

	public function is_enabled(): bool {
		return YSNewebpaySettings::is_logistics_method_enabled( $this->id );
	}

	public function is_available( array $order_data ): bool {
		if ( ! $this->is_enabled() || ! YSNewebpaySettings::is_global_enabled() ) {
			return false;
		}

		if ( '' === YSNewebpaySettings::get( 'merchant_id', '' )
			|| '' === YSNewebpaySettings::get( 'hash_key', '' )
			|| '' === YSNewebpaySettings::get( 'hash_iv', '' )
		) {
			return false;
		}

		$subtotal = $this->calculate_subtotal( $order_data['cart_items'] ?? [] );
		if ( $subtotal > YSNewebpayShippingLimits::amount( $this->get_option( 'max_amount' ) ) ) {
			return false;
		}

		$total_weight = $this->calculate_total_weight( $order_data['cart_items'] ?? [] );
		$max_weight   = YSNewebpayShippingLimits::weight( $this->id, $this->get_option( 'max_weight' ) );
		if ( $max_weight > 0 && $total_weight > $max_weight ) {
			return false;
		}

		return true;
	}

	public function calculate_cost( array $cart_items, array $address = [] ): float {
		unset( $address );

		$subtotal       = $this->calculate_subtotal( $cart_items );
		$free_threshold = $this->get_free_threshold();
		if ( $free_threshold > 0 && $subtotal >= $free_threshold ) {
			return 0.0;
		}

		return (float) $this->get_option( 'base_fee', self::DEFAULT_BASE_FEE );
	}

	/** 沒有存過基本運費時的實收金額；只給核心「物流設置」顯示，不影響收費。 */
	public function default_base_fee(): float {
		return (float) self::DEFAULT_BASE_FEE;
	}

	public function get_free_threshold(): float {
		return (float) $this->get_option( 'free_threshold', 0 );
	}

	public function supports_cvs_selection(): bool {
		return true;
	}

	public function supports_cod(): bool {
		return true;
	}

	/**
	 * @return array<string,array<string,string>>
	 */
	public function get_settings_fields(): array {
		return [
			'enabled'        => [
				'type'    => 'checkbox',
				'label'   => '啟用',
				'default' => '0',
			],
			'base_fee'       => [
				'type'    => 'number',
				'label'   => '基本運費',
				'default' => (string) self::DEFAULT_BASE_FEE,
				'desc'    => '此物流方式的固定運費。',
			],
			'free_threshold' => [
				'type'    => 'number',
				'label'   => '免運門檻',
				'default' => '0',
				'desc'    => '以折扣前商品小計計算；0 表示不啟用免運。',
			],
			'max_amount'     => [
				'type'    => 'number',
				'label'   => '最高訂單金額',
				'default' => (string) YSNewebpayShippingLimits::MAX_AMOUNT,
				'desc'    => '藍新的超商取貨，每筆最高 20,000 元。',
			],
			'max_weight'     => [
				'type'    => 'number',
				'label'   => '最高重量 kg',
				'default' => (string) YSNewebpayShippingLimits::weight( $this->id, '' ),
				'desc'    => '0 表示不限制重量。',
			],
		];
	}

	/**
	 * @return array<int,string>
	 */
	public function get_supported_countries(): array {
		return [ 'TW' ];
	}

	abstract public function get_lgs_type(): string;

	abstract public function get_ship_type(): string;

	public function get_trade_type(): string {
		return '3';
	}

	public function get_carrier_label(): string {
		return match ( $this->get_ship_type() ) {
			'1' => '7-ELEVEN',
			'2' => '全家',
			'3' => '萊爾富',
			'4' => 'OK mart',
			default => '超商',
		};
	}

	/**
	 * @param mixed $default
	 * @return mixed
	 */
	protected function get_option( string $key, $default = '' ) {
		global $wpdb;

		if ( ! defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) || ! isset( $wpdb ) ) {
			return $default;
		}

		$table      = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'settings';
		$option_key = 'shipping_' . $this->id . '_' . $key;
		$value      = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT setting_value FROM {$table} WHERE setting_key = %s",
				$option_key
			)
		);

		return null !== $value ? $value : $default;
	}

	/**
	 * 免運門檻與最高金額共用的商品小計。
	 *
	 * 口徑和 YS CART 核心 PayUni 物流的 calculate_subtotal() 一致：每列先讀 line_total（整列小計，
	 * 折扣前），沒有或不是數字時才退回單價乘數量。核心結帳收費與物流卡試算交進來的是只有 line_total
	 * 的合成列（[ [ 'line_total' => 小計 ] ]），只讀 price×quantity 會讓小計恆為 0、免運門檻永遠不成立。
	 * 單價接受 price 或 unit_price，數量接受 quantity 或 qty，對應購物車 { price, qty } 與
	 * 結帳 { unit_price, quantity, line_total } 兩種列。
	 *
	 * @param array<int|string,array<string,mixed>|object> $cart_items
	 */
	protected function calculate_subtotal( array $cart_items ): float {
		$subtotal = 0.0;
		foreach ( $cart_items as $item ) {
			$line_total = self::cart_item_field( $item, 'line_total' );
			if ( is_numeric( $line_total ) ) {
				$subtotal += (float) $line_total;
				continue;
			}

			$price     = (float) ( self::cart_item_field( $item, 'price' ) ?? self::cart_item_field( $item, 'unit_price' ) ?? 0 );
			$subtotal += $price * self::cart_item_quantity( $item );
		}

		return $subtotal;
	}

	/**
	 * 購物車列的件數：先讀 quantity，沒有再讀 qty，都沒有算 1，至少算 1。
	 *
	 * 鍵的先後和核心 PayUni 物流一致。購物車 session 列只有 qty，結帳明細列只有 quantity，
	 * 訂閱報價列兩個都有且同值。下限 1 和核心結帳明細列的 max( 1, … ) 一致。
	 */
	private static function cart_item_quantity( mixed $item ): int {
		return max( 1, (int) ( self::cart_item_field( $item, 'quantity' ) ?? self::cart_item_field( $item, 'qty' ) ?? 1 ) );
	}

	/**
	 * 讀購物車列的欄位。列可以是陣列或物件，沒有這個欄位時回 null。
	 */
	private static function cart_item_field( mixed $item, string $key ): mixed {
		if ( is_array( $item ) ) {
			return $item[ $key ] ?? null;
		}

		if ( is_object( $item ) ) {
			return $item->{$key} ?? null;
		}

		return null;
	}

	/**
	 * 最高重量用的購物車總重（公斤）。
	 *
	 * 口徑和 YS CART 核心 PayUni 物流的 calculate_total_weight() 一致：每列單件重量 weight 乘件數。
	 * 核心可用性檢查交進來的購物車 session 列是 { price, qty }，重量由核心依商品補成單件重量；
	 * 只讀 quantity 會把每列當 1 件，總重少算，過重的購物車仍會看到這個物流。重量缺值照 0 算，不另外猜。
	 *
	 * @param array<int|string,array<string,mixed>|object> $cart_items
	 */
	protected function calculate_total_weight( array $cart_items ): float {
		$total = 0.0;
		foreach ( $cart_items as $item ) {
			$weight = (float) ( self::cart_item_field( $item, 'weight' ) ?? 0 );
			$total += $weight * self::cart_item_quantity( $item );
		}

		return $total;
	}
}
