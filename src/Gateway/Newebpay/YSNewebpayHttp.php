<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

defined( 'ABSPATH' ) || exit;

/**
 * 連線到藍新（查詢、退款、物流）共用的：連線識別、把回應寫進日誌前的遮罩，以及沒有得到回覆時給店家看的話。
 */
final class YSNewebpayHttp {
	/** 沒有填 API 設定。 */
	public const NOT_CONFIGURED = '藍新 API 設定尚未完成，沒有送出。請到藍新設定頁填寫商店代號、HashKey、HashIV。';
	/** 送出的內容沒有加密成功，什麼都沒送。 */
	public const NOT_ENCRYPTED = '要送給藍新的內容沒有加密成功，沒有送出。請到藍新設定頁確認 HashKey、HashIV。';
	/** 連線沒有建立，藍新沒有收到。 */
	public const UNREACHABLE = '連不上藍新';

	/** 內容還沒送出就失敗的 cURL 錯誤號：找不到主機（5、6）、連不上（7）、加密連線沒有建立（35、51、58、60、77）。 */
	private const CURL_BEFORE_SEND = [ 5, 6, 7, 35, 51, 58, 60, 77 ];
	private const CURL_TIMED_OUT   = 28;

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
	 * WordPress 回的連線錯誤（英文）換成給店家看的話，句尾沒有句號；原文由呼叫端寫進日誌。
	 * 只有確定還沒送出的才說連不上，其他不認得的都當成送出後沒有收到回覆。
	 */
	public static function connection_error( string $error ): string {
		$code = 1 === preg_match( '/cURL error (\d+)/i', $error, $match ) ? (int) $match[1] : 0;
		if ( in_array( $code, self::CURL_BEFORE_SEND, true )
			|| ( 0 === $code && 1 === preg_match( '/could ?n[o\']t (?:resolve|connect)|(?:failed|unable) to connect|connection refused|blocked requests|valid URL/i', $error ) ) ) {
			return self::UNREACHABLE;
		}
		$timed_out = self::CURL_TIMED_OUT === $code || ( 0 === $code && 1 === preg_match( '/time[sd\s-]*out/i', $error ) );

		return $timed_out ? '沒有收到藍新的回覆（連線逾時）' : '沒有收到藍新的回覆（連線中斷）';
	}

	/** 藍新有回應、但沒有寫原因時給店家看的話，句尾沒有句號。 */
	public static function unexplained( int $http_status, string $code ): string {
		if ( $http_status < 200 || $http_status >= 300 ) {
			return sprintf( '藍新沒有正常回覆（HTTP %d）', $http_status );
		}

		return 1 === preg_match( '/^[A-Za-z0-9_-]{1,20}$/D', $code ) ? sprintf( '藍新沒有說明原因（代碼 %s）', $code ) : '藍新的回覆看不懂';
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
