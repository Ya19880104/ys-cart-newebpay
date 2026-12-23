<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\YSEcommerce;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpaySettings;
use YangSheep\YSCartNewebpay\Logistics\Newebpay\YSNewebpayLogisticsClient;

defined( 'ABSPATH' ) || exit;

/**
 * 顧客開門市地圖之前，先由伺服器問藍新收不收。
 *
 * 門市地圖是顧客的瀏覽器直接把表單送到藍新；藍新拒絕時，顧客看到的是一段原始資料。所以先問一次：
 * 藍新拒絕就不給表單，原因寫進日誌，並留給設定頁「物流方式」分頁顯示；這台主機問不到藍新時照樣讓顧客開。
 * 結果暫存一小段時間，不會每按一次就問一次。
 */
final class YSNewebpayStoreMapCheck {
	private const SETTING      = 'ys_ec_newebpay_store_map_errors';
	private const TRANSIENT    = 'ys_ec_newebpay_mapcheck_';
	private const KEEP_OPEN    = 600;
	private const KEEP_REFUSED = 60;

	/** 地圖可以開回空字串；不能開回一句給店家看的原因。 */
	public static function refusal( string $shipping_id ): string {
		$client = new YSNewebpayLogisticsClient();
		if ( ! $client->is_configured() ) {
			$text = self::sentence( $shipping_id, __( '藍新 API 設定尚未完成，請到藍新設定頁填寫商店代號、HashKey、HashIV。', 'ys-cart-newebpay' ) );
			YSLogger::error( 'newebpay_store', $text, [ 'shipping_id' => $shipping_id ] );
			return $text;
		}

		// 暫存鍵帶設定指紋：商店代號、金鑰或執行環境改過，就當作沒問過。
		$fingerprint = self::fingerprint();
		$cache_key   = self::TRANSIENT . $fingerprint . '_' . $shipping_id;
		$cached      = get_transient( $cache_key );
		if ( is_string( $cached ) ) {
			// 有值一律是字串：'open' 或拒絕原因（中文句子，不會等於 'open'）。
			return 'open' === $cached ? '' : $cached;
		}

		// 用另一個編號問，不佔用顧客等一下要用的那一個。
		$answer  = $client->probe_store_map( YSNewebpayStoreSelector::map_request( $shipping_id, YSNewebpayStoreSelector::new_map_id() ) );
		$context = [ 'shipping_id' => $shipping_id, 'http_status' => $answer['http_status'], 'raw_head' => $answer['raw_head'] ];
		if ( 'refused' !== $answer['state'] ) {
			if ( 'unknown' === $answer['state'] ) {
				YSLogger::warning( 'newebpay_store', '沒有問到藍新門市地圖能不能開，照樣讓顧客開啟。' . $answer['message'], $context );
			} else {
				self::remember( $shipping_id, $fingerprint, '' );
			}
			set_transient( $cache_key, 'open', 'open' === $answer['state'] ? self::KEEP_OPEN : self::KEEP_REFUSED );
			return '';
		}

		$code = mb_substr( (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', sanitize_text_field( $answer['code'] ) ), 0, 20 );
		$said = mb_substr( sanitize_text_field( $answer['message'] ), 0, 80 );
		$text = self::sentence(
			$shipping_id,
			'' === $code
				? sprintf( __( '藍新沒有正常回應（HTTP %d），請稍後再試。', 'ys-cart-newebpay' ), $answer['http_status'] )
				: sprintf( __( '藍新回覆 %s，請到藍新後台確認有沒有開通超商物流，並核對商店代號、HashKey、HashIV。', 'ys-cart-newebpay' ), $code )
					. ( '' === $said ? '' : sprintf( __( '藍新的說明：%s', 'ys-cart-newebpay' ), $said ) )
		);
		YSLogger::error( 'newebpay_store', $text, $context );
		self::remember( $shipping_id, $fingerprint, $text );
		set_transient( $cache_key, $text, self::KEEP_REFUSED );

		return $text;
	}

	/**
	 * 設定頁「物流方式」分頁要顯示的紅字：啟用中的方式、用目前這組設定問到的拒絕原因。只讀，不連線。
	 *
	 * @return list<string>
	 */
	public static function store_notes(): array {
		$errors = self::errors();
		if ( [] === $errors ) {
			return [];
		}

		$fingerprint = self::fingerprint();
		$notes       = [];
		foreach ( array_keys( YSNewebpaySettings::LOGISTICS_METHODS ) as $shipping_id ) {
			$error = is_array( $errors[ $shipping_id ] ?? null ) ? $errors[ $shipping_id ] : [];
			if ( $fingerprint === ( $error['settings'] ?? '' ) && is_string( $error['text'] ?? null ) && YSNewebpaySettings::is_logistics_method_enabled( $shipping_id ) ) {
				$notes[] = $error['text'];
			}
		}

		return $notes;
	}

	private static function sentence( string $shipping_id, string $reason ): string {
		return sprintf(
			/* translators: 1: 物流方式名稱 2: 原因 */
			__( '%1$s的門市地圖開不起來：%2$s', 'ys-cart-newebpay' ),
			YSNewebpaySettings::LOGISTICS_METHODS[ $shipping_id ] ?? $shipping_id,
			$reason
		);
	}

	/** 記下或清掉這個方式的原因；內容沒變就不寫。 */
	private static function remember( string $shipping_id, string $fingerprint, string $text ): void {
		$errors = self::errors();
		$next   = array_diff_key( $errors, [ $shipping_id => true ] );
		if ( '' !== $text ) {
			$next[ $shipping_id ] = [ 'text' => $text, 'settings' => $fingerprint ];
		}
		if ( $next != $errors ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- 只比內容，不比順序
			YSEcommerce::get_instance()->update_setting( self::SETTING, [] === $next ? '' : (string) wp_json_encode( $next, JSON_UNESCAPED_UNICODE ) );
		}
	}

	/** @return array<string,mixed> */
	private static function errors(): array {
		$stored = YSEcommerce::get_instance()->get_setting( self::SETTING, '' );
		$errors = is_string( $stored ) && '' !== $stored ? json_decode( $stored, true ) : $stored;

		return is_array( $errors ) ? $errors : [];
	}

	/** 目前這組 API 設定的指紋，用儲存的原樣（金鑰是加密過的）計算。 */
	private static function fingerprint(): string {
		$parts = array_map( static fn( string $alias ): string => YSNewebpaySettings::get( $alias ), [ 'merchant_id', 'test_mode', 'hash_key', 'hash_iv' ] );

		return substr( hash( 'sha256', implode( '|', $parts ) ), 0, 12 );
	}
}
