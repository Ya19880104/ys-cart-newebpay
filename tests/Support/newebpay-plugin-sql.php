<?php
/**
 * 外掛自己送出的兩種 SQL 在記憶體訂單表（YS CART 的 tests/regression/_v26999_payment_settlement_fixture.php）上的行為：
 * 付款明細 CAS、付款編號索引。夾具只認得 YS CART 自己的 SQL，測具把這兩個函式接在它的 query()／get_results() 前面。
 */

/** 外掛自己送出的兩種 SQL：付款明細 CAS、付款編號索引。其他交給夾具。 */
function nw_plugin_query( string $sql, array $args ): ?int {
	if ( 1 === preg_match( '/^UPDATE wp_ys_ec_orders SET payment_detail = %s((?:, `[a-z_]+` = %s)*) WHERE id = %d AND CAST\(payment_detail AS BINARY\) = CAST\(%s AS BINARY\)$/D', $sql, $match ) ) {
		preg_match_all( '/`([a-z_]+)`/', $match[1], $columns );
		$old = array_pop( $args );
		$id  = array_pop( $args );
		$row = \YangSheep\Ecommerce\Models\YSOrder::$rows[ $id ] ?? null;
		if ( null === $row || $old !== ( $row['payment_detail'] ?? null ) ) {
			return 0;
		}
		$row['payment_detail'] = array_shift( $args );
		foreach ( $columns[1] as $index => $column ) {
			$row[ $column ] = $args[ $index ];
		}
		\YangSheep\Ecommerce\Models\YSOrder::$rows[ $id ] = $row;
		return 1;
	}
	if ( str_starts_with( $sql, 'INSERT INTO wp_ys_ec_order_payment_reference_index ' ) ) {
		$GLOBALS['nw_index'][ $args[0] . '|' . $args[1] ] ??= $args[2];
		return 1;
	}
	return null;
}
/** @return list<object>|null */
function nw_index_lookup( string $sql, array $args ): ?array {
	if ( ! str_contains( $sql, 'FROM wp_ys_ec_order_payment_reference_index AS r' ) ) {
		return null;
	}
	$id = $GLOBALS['nw_index'][ $args[0] . '|' . $args[1] ] ?? null;
	return null === $id ? [] : [ (object) \YangSheep\Ecommerce\Models\YSOrder::$rows[ $id ] ];
}
