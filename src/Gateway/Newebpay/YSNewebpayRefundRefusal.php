<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

use YangSheep\Ecommerce\Admin\YSOrderAdmin;
use YangSheep\Ecommerce\Handlers\YSRefundHandler;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayHttp::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayHttp.php';
}

/**
 * 退款沒有送出、或藍新明確拒絕時，給店家看的原因與下一步，以及交給 YS CART 的回傳。
 *
 * 代碼的意思照藍新《線上交易─幕前支付技術串接手冊》NDNF-1.1.9 第 5 章（第 79～82 頁）。同一句會顯示在畫面、交給 YS CART，
 * 也留在訂單紀錄。每一句都寫店家現在按得到的按鈕或等得到的時間；結果不明的不在這裡，照舊凍結。
 */
final class YSNewebpayRefundRefusal {
	/** 退款前查詢這筆交易的那一步；取消授權與退款用 YSNewebpayCreditRefundRouter 的 ROUTE_*。 */
	public const STEP_QUERY = 'query';

	/** 藍新正在請款：查詢看到 CloseStatus 1、2，或送出後回 TRA10048（請款中）、TRA10095（過了關帳時間）。 */
	public const CAPTURE_PENDING = '藍新正在處理今天的請款，現在還不能退款，款項沒有動。請明天再按一次「執行退款」。';

	/** 款項要在藍新後台退時的下一步，接在原因後面。 */
	public const AT_NEWEBPAY = '請到藍新後台退款，再回到這裡選「只記錄，不送金流」記錄下來。';

	private const CODES = [
		'TRA10048' => 'capturing',
		'TRA10095' => 'capturing',
		'TRA20011' => 'captured',
		'TRA10045' => 'refunding',
		'TRA10049' => 'refunding',
		'TRA20027' => 'refunding',
		'TRA10028' => 'too_much',
		'TRA10036' => 'too_much',
		'TRA10039' => 'too_much',
		'TRA10077' => 'short',
		'TRA20028' => 'short',
		'1105'     => 'short',
		'1116'     => 'short',
		'TRA10029' => 'too_late',
		'TRA10058' => 'whole_only',
		'TRA10675' => 'whole_only',
		'1108'     => 'whole_only',
		'TRA10702' => 'one_hour',
		'TRA10071' => 'four_hours',
		'TRA11002' => 'four_hours',
		'TRA10021' => 'not_found',
		'TRA20002' => 'not_found',
		'1103'     => 'not_found',
		'TRA10008' => 'keys',
		'TRA10054' => 'keys',
		'1102'     => 'keys',
		'4103'     => 'keys',
		'4104'     => 'keys',
		'ACC10005' => 'stopped',
		'TRA10012' => 'stopped',
		'TRA10013' => 'stopped',
		'1110'     => 'stopped',
		'TRA10046' => 'payout',
		'1107'     => 'not_captured',
	];

	private const SENTENCES = [
		'capturing'    => self::CAPTURE_PENDING,
		'captured'     => '這筆交易剛剛已經請款，不能再取消授權，這次沒有退款。請再按一次「執行退款」，系統會改送退款。',
		'refunding'    => '藍新已經有這筆交易的退款，這次沒有再退一次。請到藍新後台看退款結果：已經退了，就回到這裡選「只記錄，不送金流」記錄下來；沒有退成，再按一次「執行退款」。',
		'too_much'     => '退款金額超過這筆交易在藍新還能退的金額，這次沒有退款。請到藍新後台查還能退多少，改好退款金額，再按一次「執行退款」。',
		'short'        => '藍新現在可以退的金額不夠，這次沒有退款。請到藍新後台看這筆交易還能退多少、帳戶餘額夠不夠，補足餘額或改小退款金額，再按一次「執行退款」。',
		'too_late'     => '這筆交易已經超過藍新可以退款的期限，這次沒有退款。請用匯款等方式退給顧客，再回到這裡選「只記錄，不送金流」記錄下來。',
		'whole_only'   => '這筆交易只能整筆退，這次沒有退款。請把退款金額改成整筆金額，再按一次「執行退款」。',
		'one_hour'     => '一小時內送出的退款太多次，藍新暫停退款一小時，這次沒有退款。請過一小時再按一次「執行退款」。',
		'four_hours'   => '錯誤的次數太多，藍新暫停這項功能四小時，這次沒有退款。請過四小時再按一次「執行退款」。',
		'not_found'    => '藍新找不到這筆交易，這次沒有退款。請到藍新設定頁，把商店代號和執行環境改成收這筆款時用的那一組，再按一次「執行退款」。',
		'keys'         => '藍新設定頁的商店代號、HashKey、HashIV 和藍新後台的不一樣，這次沒有退款。請到藍新後台複製正確的，填好儲存，再按一次「執行退款」。',
		'stopped'      => '這家商店在藍新的這項功能沒有啟用或已經停用，這次沒有退款。請聯絡藍新客服開通，再按一次「執行退款」。',
		'payout'       => '這筆交易在藍新的撥款狀態異常，這次沒有退款。請聯絡藍新客服處理，處理好再按一次「執行退款」。',
		'not_paid_out' => '藍新還沒有撥這筆款，撥款後才能退款，這次沒有退款。請到藍新後台查撥款日，過了那一天再按一次「執行退款」。',
		'not_captured' => '這筆交易在藍新還沒有請款，請款後才能退款，這次沒有退款。請到藍新後台查請款狀態，請款完成後再按一次「執行退款」。',
	];

	/**
	 * 藍新拒絕了某一步。沒有列在上面的代碼：畫面帶藍新的說明，交給 YS CART 的那一句只寫代碼，不帶藍新的原文。
	 *
	 * @param string              $step   STEP_QUERY，或 YSNewebpayCreditRefundRouter::ROUTE_CANCEL_AUTH、ROUTE_REFUND
	 * @param array<string,mixed> $answer YSNewebpayClient 的回傳
	 * @return array{code:string,sentence:string,shown:string}
	 */
	public static function from_answer( string $step, array $answer ): array {
		$data = $answer['data'] ?? null;
		if ( ! is_array( $data ) && ! empty( $answer['message'] ) ) {
			// 還沒送出就停下來（設定不完整、內容沒有加密成功）：外掛自己的句子，已經寫了要改哪裡。
			$own = (string) $answer['message'];

			return [ 'code' => '', 'sentence' => $own, 'shown' => $own ];
		}

		$code  = is_array( $data ) && is_scalar( $data['Status'] ?? null ) ? strtoupper( trim( (string) $data['Status'] ) ) : '';
		$code  = 1 === preg_match( '/^[A-Z0-9][A-Z0-9_-]{0,19}$/D', $code ) ? $code : '';
		$known = self::CODES[ $code ] ?? '';
		if ( 'TRA10047' === $code && YSNewebpayCreditRefundRouter::ROUTE_REFUND === $step ) {
			// 手冊給這個代碼兩個意思：取消授權時是「不為授權成功狀態」，退款時是「尚未發動撥款」。
			$known = 'not_paid_out';
		} elseif ( 'captured' === $known && YSNewebpayCreditRefundRouter::ROUTE_CANCEL_AUTH !== $step ) {
			$known = '';
		}
		if ( '' !== $known ) {
			return [ 'code' => $code, 'sentence' => self::SENTENCES[ $known ], 'shown' => self::SENTENCES[ $known ] ];
		}

		$said  = is_array( $data ) && is_scalar( $data['Message'] ?? null ) ? YSNewebpayHttp::redact( (string) $data['Message'], [] ) : '';
		$said  = trim( (string) preg_replace( '/[\x00-\x20\x7F]+/', ' ', $said ) );
		$said  = mb_substr( (string) preg_replace( '/[。．.！!？?\s]+$/u', '', $said ), 0, 80 );
		$coded = '' === $code ? '' : '代碼 ' . $code;

		return [
			'code'     => $code,
			'sentence' => self::unlisted( $step, $coded ),
			'shown'    => self::unlisted( $step, implode( '，', array_filter( [ $said, $coded ] ) ) ),
		];
	}

	/** @param string $detail 括號裡的補充；空字串就不寫括號。 */
	private static function unlisted( string $step, string $detail ): string {
		$detail = '' === $detail ? '' : '（' . $detail . '）';
		if ( self::STEP_QUERY === $step ) {
			return '這次沒有送出退款：查不到藍新這筆交易的請款狀態' . $detail . '。請再按一次「執行退款」；還是一樣，' . self::AT_NEWEBPAY;
		}

		return ( YSNewebpayCreditRefundRouter::ROUTE_CANCEL_AUTH === $step ? '藍新拒絕取消授權' : '藍新拒絕退款' ) . $detail
			. '，這次沒有退款。請到藍新後台查這筆交易：還沒有退，就回到這裡再按一次「執行退款」；已經退了，就選「只記錄，不送金流」記錄下來。';
	}

	/**
	 * 閘道的回傳：金流沒有動、可以再試。原因同時交給 YS CART，並留在訂單紀錄。
	 *
	 * @param string $sentence 外掛自己寫的句子，不含藍新的原文
	 * @param string $attempt  這一次退款的識別（退款請求編號）；同一次、同一個原因只記一筆
	 * @param string $shown    畫面要帶藍新的說明時才給；空字串就用 $sentence
	 * @return array<string,mixed>
	 */
	public static function result( int $order_id, string $attempt, string $sentence, string $code = '', string $shown = '' ): array {
		self::record( $order_id, $attempt, $sentence, $code );

		return [
			'success'           => false,
			'outcome'           => 'rejected_terminal',
			'message'           => '' !== $shown ? $shown : $sentence,
			'provider_response' => ( '' !== $code ? [ 'code' => $code ] : [] ) + [ 'merchant_message' => $sentence ],
		];
	}

	/** YS CART 會把原因寫進訂單紀錄的版本，這裡不寫，同一次退款才不會出現兩筆。寫不進去不影響退款的結果。 */
	private static function record( int $order_id, string $attempt, string $sentence, string $code ): void {
		if ( $order_id <= 0 || ! is_callable( [ YSOrderAdmin::class, 'log_order_event_once' ] )
			|| ( is_callable( [ YSRefundHandler::class, 'logs_gateway_refusal' ] ) && true === YSRefundHandler::logs_gateway_refusal() ) ) {
			return;
		}

		$user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		try {
			YSOrderAdmin::log_order_event_once(
				$order_id,
				'newebpay_refund_refused',
				'newebpay_refund_refused:' . hash( 'sha256', $attempt . '|' . $code . '|' . $sentence ),
				[
					'message'  => '退款失敗。' . $sentence . ( '' === $code || str_contains( $sentence, $code ) ? '' : '藍新回覆的代碼是 ' . $code . '。' ),
					'actor'    => $user_id > 0 ? 'admin' : 'system',
					'actor_id' => $user_id,
					'meta'     => [ 'error_code' => $code ],
				]
			);
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}
}
