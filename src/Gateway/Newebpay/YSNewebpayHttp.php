<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

defined( 'ABSPATH' ) || exit;

/**
 * 連線到藍新（查詢、退款、物流）共用的兩件事：連線識別，以及把回應寫進日誌前的遮罩。
 */
final class YSNewebpayHttp {
	private const LOG_HEAD_LENGTH = 200;
	private const MASK            = '[已遮蔽]';

	/** 值會是卡號、帳號或個人資料的欄位：不論內容長怎樣都遮。 */
	private const PRIVATE_FIELDS = 'Card6No|Card4No|CardNo|PayerAccount5Code|\w*(?:Phone|Mobile|Tel|Email)|CVSCOMName|(?:User|Payer|Buyer|Receiver|Recipient|Sender)Name';

	/**
	 * 連線識別（User-Agent）：外掛名稱與版本，不帶網站網址。
	 *
	 * WordPress 沒有指定時會用「WordPress/版本; 網站網址」。已有串接實測：藍新前面的防護擋下這種識別，回 HTTP 403 和一頁 HTML，
	 * 請求沒有進到藍新的 API（手冊沒有寫識別的規定）。
	 */
	public static function user_agent(): string {
		return 'YS-CART-NewebPay/' . ( defined( 'YS_CART_NEWEBPAY_VERSION' ) ? (string) YS_CART_NEWEBPAY_VERSION : '1' );
	}

	/**
	 * 回應的前 200 個字，給日誌用：先遮罩再截短（截在中間的卡號或金鑰也不會露出來），控制字元與換行換成空白。
	 *
	 * @param list<string> $secrets 這次連線用的 HashKey、HashIV
	 */
	public static function log_head( string $raw, array $secrets ): string {
		$decoded = json_decode( $raw, true );
		if ( is_array( $decoded ) ) {
			$readable = wp_json_encode( $decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$raw      = is_string( $readable ) ? $readable : $raw;
		}
		$text = trim( (string) preg_replace( '/[\x00-\x20\x7F]+/', ' ', self::redact( $raw, $secrets ) ) );

		return 1 === preg_match( '/^.{0,' . self::LOG_HEAD_LENGTH . '}/us', $text, $head ) ? $head[0] : '';
	}

	/**
	 * 遮掉金鑰、卡號、帳號末碼、Email、電話與姓名欄位。
	 *
	 * @param list<string> $secrets
	 */
	public static function redact( string $text, array $secrets ): string {
		if ( 1 !== preg_match( '//u', $text ) ) {
			$text = (string) preg_replace( '/[\x80-\xFF]/', '?', $text );
		}
		foreach ( $secrets as $secret ) {
			foreach ( array_unique( [ $secret, trim( $secret ), rawurlencode( trim( $secret ) ), urlencode( trim( $secret ) ) ] ) as $form ) {
				if ( '' !== $form ) {
					$text = str_replace( $form, self::MASK, $text );
				}
			}
		}

		// 任何一條規則跑不完（回 null）就整段不寫，不冒露出的風險。
		return (string) preg_replace(
			[
				'/(["\']?\b(?:' . self::PRIVATE_FIELDS . ')\b["\']?\s*(?:=>|[:=])\s*)(?:"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|[^&,}\s<]*)/iu',
				'/[A-Za-z0-9._%+\-]+(?:@|%40)[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)+/i',
				'/(?<![0-9])[0-9](?:[ \-]?[0-9]){12,18}(?![0-9])/',
				'/(?<![0-9])(?:(?:\+|%2B)?886[ \-]?|0)[0-9](?:[ \-]?[0-9]){7,8}(?![0-9])/i',
			],
			[ '$1' . self::MASK, self::MASK, self::MASK, self::MASK ],
			$text
		);
	}
}
