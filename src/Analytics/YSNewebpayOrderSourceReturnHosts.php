<?php

namespace YangSheep\YSCartNewebpay\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * 訂單來源的回跳網域（YS CART 3.0.6 起的 `ys_ec_order_source_return_hosts` filter）。
 *
 * 顧客付款或選門市時，瀏覽器會到藍新的 MPG 付款頁與超商門市地圖（API/Logistic/storeMap），再被導回本站；
 * 這幾次回到本站不是新的訂單來源。兩者都在 core.newebpay.com（正式）與 ccore.newebpay.com（測試）。
 * 查詢、關帳、退款與建立物流單是伺服器對伺服器，主機相同、不另列。
 *
 * 核心在 init 優先順序 20 整理這份清單，由 `Plugin::init()`（plugins_loaded）直接掛 `declare_hosts`，
 * 這個類別等核心套用 filter 時才載入；核心沒有這個 filter 時不會載入，也沒有作用。
 */
final class YSNewebpayOrderSourceReturnHosts {
	/** @var list<string> */
	public const HOSTS = [ 'core.newebpay.com', 'ccore.newebpay.com' ];

	/**
	 * @param mixed $hosts 核心傳入的清單（核心內建的回跳網域）
	 * @return mixed 是陣列就在後面加上藍新的主機；不是陣列原樣交回，由核心處理
	 */
	public static function declare_hosts( mixed $hosts ): mixed {
		if ( ! is_array( $hosts ) ) {
			return $hosts;
		}
		foreach ( self::HOSTS as $host ) {
			$hosts[] = $host;
		}
		return $hosts;
	}
}
