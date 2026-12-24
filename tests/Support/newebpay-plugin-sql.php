<?php
/**
 * 外掛自己送出的付款編號索引 SQL 在記憶體訂單表（YS CART 的 tests/regression/_v26999_payment_settlement_fixture.php）上的行為。
 * 夾具只認得 YS CART 自己的 SQL，測具把這兩個函式接在它的 query()／get_results() 前面。付款明細 1.1.4 起都走 YS CART 的寫入。
 */

/** 付款編號索引。其他交給夾具。 */
function nw_plugin_query( string $sql, array $args ): ?int {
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

/**
 * YS CART 夾具的付款明細替身不寫純量欄位。照產品補上：欄位和明細同一次寫；已有別的交易編號時，要說得出舊值才換。
 *
 * @return list<array{0:string,1:string,2:string}> 夾具原文、換成的內容、名稱
 */
function nw_store_seams(): array {
	return [
		[ 'unset( $guard, $columns, $expected_values, $db, $fence, $idle, $compare );',
			'unset( $guard, $db, $fence, $idle, $compare ); if ( "" === (string) ( $columns["gateway_trade_no"] ?? "" ) ) { unset( $columns["gateway_trade_no"] ); }', 'store columns' ],
		[ '$next = $mutator( $detail, $attempt, $decision, (object) $row );',
			'$nw_trade = (string) ( $row["gateway_trade_no"] ?? "" ); if ( isset( $columns["gateway_trade_no"] ) && "" !== $nw_trade && $nw_trade !== (string) $columns["gateway_trade_no"] && $nw_trade !== (string) ( $expected_values["gateway_trade_no"] ?? "" ) ) { return YSPaymentDetailResult::make( YSPaymentDetailResult::ABORTED, self::SCALAR_CONFLICT ); }'
				. ' $next = $mutator( $detail, $attempt, $decision, (object) $row );', 'store trade owner' ],
		[ 'if ( $next === $detail ) {',
			'if ( $next === $detail && [] === array_diff_assoc( array_map( "strval", $columns ), array_map( "strval", array_intersect_key( $row, $columns ) ) ) ) {', 'store no-op' ],
		[ '++self::$writes;', 'foreach ( $columns as $nw_c => $nw_cv ) { YSOrder::$rows[ $id ][ $nw_c ] = (string) $nw_cv; } ++self::$writes;', 'store column write' ],
	];
}
