<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayShipmentOrderNumber::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayShipmentOrderNumber.php';
}
if ( ! class_exists( YSNewebpayShipmentAdoption::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayShipmentAdoption.php';
}

/**
 * 這張貨到付款訂單先前送給藍新的編號（讀 YS CART 的建單紀錄）。
 *
 * 上一次沒有收到結果時，藍新可能已經用那個編號建好物流單。所以再建立時先用先前的編號查，並且沿用同一個編號，不換新的。
 * 不再沿用的：
 *   - 有過物流單、之後取消或放掉的；
 *   - 藍新那一張和訂單對不上，已經請店家到藍新後台核對過的。店家再按一次就是要另外建立；訂單後來改成相同時還接得回來，所以照舊先查；
 *   - 內容相同、但 YS CART 不給那個編號，接不回來，也請店家核對過的。這種不用再查。
 *
 * 剛請店家核對過、從第一次算起 5 分鐘內又按：多半是連按，不是核對完了。這時再寫一次同一句，不換新的編號送出去。
 */
final class YSNewebpayShipmentHistory {
	/** 這幾段字會寫在建單紀錄裡，下一次靠它看出上一次停在哪裡。1.1.3 起的紀錄就有第一句，改字會認不得舊紀錄。 */
	public const TAKEN = '藍新說這個編號已經有物流單。';
	public const FOUND = '藍新已經有編號 %s 的物流單';
	public const REUSE = '再按一次建立，就會接回那一張。';
	public const LOST  = 'YS CART 這次給的是另一個編號';

	/** 請店家核對之後，幾秒內再按就再寫一次同一句。 */
	private const ASK_AGAIN_FOR = 300;

	/**
	 * @return list<array{0:string,1:bool,2:string}>|null [ 編號, 已經請店家核對過, 5 分鐘內請店家核對的那一句（沒有就空字串） ]，
	 *         照要先沿用的順序；null＝讀不到建單紀錄。
	 */
	public static function numbers( int $order_id ): ?array {
		global $wpdb;
		$table = YSShippingDispatchAuthority::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d AND provider = %s ORDER BY id ASC", $order_id, 'newebpay' ) );
		if ( '' !== (string) ( $wpdb->last_error ?? '' ) || ! is_array( $rows ) ) {
			return null;
		}

		$asked = []; // 編號 => [ 已經請店家核對過, 請店家核對的那一句, 第一次請店家核對的時間, 接不回來 ]
		foreach ( $rows as $row ) {
			$number = (string) ( $row->merchant_trade_no ?? '' );
			// 還占著訂單的就是正在建立的這一次。
			if ( ! empty( $row->active_order_key ) || 1 !== preg_match( YSNewebpayShipmentOrderNumber::PATTERN, $number ) ) {
				continue;
			}
			if ( YSShippingDispatchAuthority::STATE_TERMINAL_FAILED !== (string) ( $row->state ?? '' ) ) {
				unset( $asked[ $number ] );
				continue;
			}
			$note = (string) ( $row->note ?? '' );
			$told = str_ends_with( $note, YSNewebpayShipmentAdoption::next_step( true ) ) ? $note : '';
			$at   = self::seconds( (string) ( $row->updated_at ?? '' ) );
			if ( 1 !== preg_match( '/^' . sprintf( self::FOUND, '([A-Za-z0-9]{1,20})' ) . '/u', $note, $match ) ) {
				// 5 分鐘內再按、照抄上一句的那一次什麼都沒送，那個編號藍新沒有看過。
				if ( '' === $told || [] === array_filter( $asked, static fn ( array $one ): bool => $told === $one[1] && self::within( $one[2], $at ) ) ) {
					$asked[ $number ] = [ str_starts_with( $note, self::TAKEN ), $told, $at, false ];
				}
				continue;
			}
			// 那一次什麼都沒送，說的是先前的編號。說再按一次就接回的，下一次先用它。
			$first = $asked[ $match[1] ] ?? [ false, '', 0 ];
			$asked = [ $match[1] => [ ! str_ends_with( $note, self::REUSE ), $told, '' !== $first[1] && self::within( $first[2], $at ) ? $first[2] : $at, str_contains( $note, self::LOST ) ] ] + array_diff_key( $asked, [ $match[1] => 1 ] );
		}

		$now  = self::seconds( current_time( 'mysql' ) );
		$list = [];
		foreach ( $asked as $number => [ $done, $told, $at, $lost ] ) {
			// 1.1.4 的句子沒有「5 分鐘後」，$told 是空的：接不回來要看紀錄原文，不看 $told。
			$recent = '' !== $told && self::within( $at, $now );
			if ( $recent || ! $lost ) {
				$list[] = [ (string) $number, $done, $recent ? $told : '' ];
			}
		}

		return $list;
	}

	/** 兩個時間差不到 5 分鐘。建單紀錄是資料庫的時鐘，可能比網站的快，所以不看先後。 */
	private static function within( int $from, int $to ): bool {
		return $from > 0 && $to > 0 && abs( $to - $from ) < self::ASK_AGAIN_FOR;
	}

	/** 建單紀錄的時間（網站的時區），只拿來相減；讀不出來是 0。 */
	private static function seconds( string $time ): int {
		return (int) strtotime( $time . ' UTC' );
	}

	/** 再建立時要沿用的編號；沒有先前的編號、都請店家核對過、或讀不到時是空字串。 @param list<array{0:string,1:bool,2:string}>|null $numbers */
	public static function reusable( ?array $numbers ): string {
		foreach ( $numbers ?? [] as [ $number, $asked ] ) {
			if ( ! $asked ) {
				return $number;
			}
		}

		return '';
	}
}
