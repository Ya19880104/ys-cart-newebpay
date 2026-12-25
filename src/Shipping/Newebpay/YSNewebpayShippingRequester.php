<?php

namespace YangSheep\YSCartNewebpay\Shipping\Newebpay;

use YangSheep\Ecommerce\Admin\YSOrderAdmin;
use YangSheep\Ecommerce\Handlers\YSShippingHandler;
use YangSheep\Ecommerce\Services\Shipping\YSShippingDispatchAuthority;
use YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayHttp;
use YangSheep\YSCartNewebpay\Gateway\Newebpay\YSNewebpayPaymentAttempt;
use YangSheep\YSCartNewebpay\Logistics\Newebpay\YSNewebpayLogisticsClient;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( YSNewebpayPaymentAttempt::class, false ) ) {
	require_once dirname( __DIR__, 2 ) . '/Gateway/Newebpay/YSNewebpayPaymentAttempt.php';
}
if ( ! class_exists( YSNewebpayHttp::class, false ) ) {
	require_once dirname( __DIR__, 2 ) . '/Gateway/Newebpay/YSNewebpayHttp.php';
}
if ( ! class_exists( YSNewebpayRecipientName::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayRecipientName.php';
}
if ( ! class_exists( YSNewebpayRecipientPhone::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayRecipientPhone.php';
}
if ( ! class_exists( YSNewebpayShipmentOrderNumber::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayShipmentOrderNumber.php';
}
if ( ! class_exists( YSNewebpayShipmentRefusal::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayShipmentRefusal.php';
}
if ( ! class_exists( YSNewebpayShipmentAdoption::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayShipmentAdoption.php';
}
if ( ! class_exists( YSNewebpayShipmentHistory::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayShipmentHistory.php';
}
if ( ! class_exists( YSNewebpayShipmentUnanswered::class, false ) ) {
	require_once __DIR__ . '/YSNewebpayShipmentUnanswered.php';
}

/**
 * 藍新物流 requester。
 *
 * 三種號碼分開：
 *   - 商店訂單編號（MerchantOrderNo）＝ YS CART 授權落盤的物流特店交易編號 `merchant_trade_no`，
 *     送出前 Core 已把它釘回授權值（YSShippingHandler :1104-1106）；本外掛不再自己編號。
 *     授權時由 YSNewebpayShipmentOrderNumber::for_core() 交出要用的編號：先付款的單用付款時的，送出前再核對一次兩個相同；
 *     貨到付款的單沿用先前送過的，送出前先用它向藍新查一次。
 *   - 供應商物流識別＝藍新回的 TradeNo，存成標籤的 provider_trade_no。
 *   - 寄件／追蹤碼＝LgsNo 或 StorePrintNo，存成 tracking_no。
 * 1.0.13 以前外掛自編 `YSL{訂單ID}T{秒}`，那些舊標籤只有在 provider_trade_no 就是舊號時才能用原號查詢與列印。
 */
final class YSNewebpayShippingRequester {
	private const MERCHANT_ORDER_NO_PATTERN = YSNewebpayShipmentOrderNumber::PATTERN;
	private const LEGACY_MERCHANT_ORDER_NO  = '/^YSL(\d+)T\d+$/D';
	/** 手冊第 16 頁：UserEmail 是 Varchar(50)。 */
	private const MAX_EMAIL_LENGTH          = 50;

	private YSNewebpayShipping $shipping;
	private YSNewebpayLogisticsClient $client;

	public function __construct( YSNewebpayShipping $shipping, ?YSNewebpayLogisticsClient $client = null ) {
		$this->shipping = $shipping;
		$this->client   = $client ?: new YSNewebpayLogisticsClient();
	}

	/**
	 * 物流用到的 YS CART 版本與介面都在才回 true（3.0.2 起齊備）。
	 *
	 * 不在時不向藍新建單：建出去的物流單在舊 Core 上收不到貨態（物流通知需要 label_callback_authority()）。
	 * 版本下限與付款共用 YSNewebpayPaymentAttempt::REQUIRES_CORE；介面清單與 YSNewebpayShippingNotifyController::core_ready() 相同。
	 */
	public static function core_ready(): bool {
		if ( ! defined( 'YS_ECOMMERCE_VERSION' )
			|| version_compare( (string) YS_ECOMMERCE_VERSION, YSNewebpayPaymentAttempt::REQUIRES_CORE, '<' ) ) {
			return false;
		}

		return class_exists( YSShippingHandler::class )
			&& method_exists( YSShippingHandler::class, 'table' )
			&& class_exists( YSShippingDispatchAuthority::class )
			&& method_exists( YSShippingDispatchAuthority::class, 'with_order_serialization' )
			&& method_exists( YSShippingDispatchAuthority::class, 'label_callback_authority' )
			&& class_exists( YSShippingPipelineService::class )
			&& method_exists( YSShippingPipelineService::class, 'advance_from_carrier_status' );
	}

	/**
	 * Core 在登記送出之前呼叫：Core 版本或介面不足、沒有授權號或格式不符、不是付款時的編號、收件人姓名太長、電話不是 10 碼就擲例外，
	 * Core 判「送出前拒絕」、什麼都沒送。
	 *
	 * @param array<string,mixed> $order_data
	 */
	public function preflight( array $order_data ): void {
		if ( ! self::core_ready() ) {
			throw new \RuntimeException( self::core_not_ready_message() );
		}
		$refusal = $this->refusal( $order_data );
		if ( '' !== $refusal ) {
			throw new \InvalidArgumentException( $refusal );
		}
	}

	/**
	 * 這張單現在不能送給藍新的原因；可以送就回空字串。preflight() 與 create_order() 共用。
	 *
	 * @param array<string,mixed> $order_data
	 */
	private function refusal( array $order_data ): string {
		$granted = self::granted_merchant_order_no( $order_data );
		if ( '' === $granted ) {
			return '缺少 YS CART 發的物流特店交易編號，或不是 20 碼內英數，未向藍新送出建單。';
		}
		$number_refusal = $this->is_cod_order( $order_data ) ? '' : YSNewebpayShipmentOrderNumber::refusal( (int) ( $order_data['order_id'] ?? 0 ), $granted );

		return '' !== $number_refusal ? $number_refusal : YSNewebpayRecipientName::refusal( (string) ( $order_data['receiver_name'] ?? '' ) )
			. YSNewebpayRecipientPhone::refusal( (string) ( $order_data['receiver_phone'] ?? '' ) );
	}

	/**
	 * @param array<string,mixed> $order_data
	 * @return array<string,mixed>
	 */
	public function create_order( array $order_data ): array {
		if ( ! self::core_ready() ) {
			// 正常流程 preflight 已擋下；這裡再守一次，什麼都不送。
			return [
				'success' => false,
				'outcome' => 'provider_failed',
				'message' => self::core_not_ready_message(),
			];
		}
		$refusal = $this->refusal( $order_data );
		if ( '' !== $refusal ) {
			// 正常流程 preflight 已擋下；這裡再守一次，什麼都不送。
			return [
				'success' => false,
				'outcome' => 'provider_failed',
				'message' => $refusal,
			];
		}
		$merchant_order_no = self::granted_merchant_order_no( $order_data );
		$is_cod            = $this->is_cod_order( $order_data );
		$params = [
			'MerchantOrderNo' => $merchant_order_no,
			'TradeType'       => $is_cod ? '1' : $this->shipping->get_trade_type(),
			'UserName'        => YSNewebpayRecipientName::clean( (string) ( $order_data['receiver_name'] ?? '' ) ),
			'UserTel'         => YSNewebpayRecipientPhone::clean( (string) ( $order_data['receiver_phone'] ?? '' ) ),
			'UserEmail'       => $this->resolve_email( $order_data ),
			'StoreID'         => sanitize_text_field( (string) ( $order_data['receiver_store_id'] ?? '' ) ),
			'Amt'             => (string) max( 0, absint( $order_data['product_amount'] ?? 0 ) ),
			'NotifyURL'       => rest_url( 'ys-ecommerce/v1/newebpay/shipping-notify' ),
			'ItemDesc'        => mb_substr( sanitize_text_field( (string) ( $order_data['product_name'] ?? 'YS CART Order' ) ), 0, 50 ),
			'LgsType'         => $this->shipping->get_lgs_type(),
			'ShipType'        => $this->shipping->get_ship_type(),
			'TimeStamp'       => (string) time(),
		];

		if ( '' === $params['StoreID'] ) {
			// 什麼都沒送：明確失敗，Core 不必當成結果不明等人工裁決。
			return [
				'success' => false,
				'outcome' => 'provider_failed',
				'message' => YSNewebpayShipmentUnanswered::NO_STORE,
			];
		}

		$order_id = (int) ( $order_data['order_id'] ?? 0 );
		$earlier  = $is_cod ? $this->earlier_shipment( $params, $order_id ) : null;
		if ( null !== $earlier ) {
			return $earlier;
		}

		$response = $this->client->create_shipment( $params );
		if ( empty( $response['success'] ) ) {
			return in_array( (string) ( $response['status'] ?? '' ), YSNewebpayShipmentAdoption::DUPLICATE_CODES, true )
				? $this->adopt( $params, $response, $order_id )
				: $this->create_failure( $merchant_order_no, $response, $is_cod ? 0 : $order_id );
		}

		$data = is_array( $response['data'] ?? null ) ? $response['data'] : [];
		$echo = sanitize_text_field( (string) ( $data['MerchantOrderNo'] ?? '' ) );
		if ( '' !== $echo && ! hash_equals( $merchant_order_no, $echo ) ) {
			// 回的是另一張單：不能當成這張單已建立，也不能當成明確拒絕（Core 判結果不明、不自動重送）。
			YSLogger::error( 'newebpay_shipping', '藍新建單回覆的商店訂單編號與送出的不同，結果不明', [
				'merchant_order_no' => $merchant_order_no,
				'echo'              => $echo,
			] );
			return [
				'success' => false,
				'message' => '藍新回覆的商店訂單編號與送出的不同，建單結果不明，請到藍新後台核對。',
				'raw'     => $response,
			];
		}

		// 只認藍新交易編號；沒有就留空，Core 會判「成功但沒有物流編號＝結果不明」，不標已建立。
		$trade_no = sanitize_text_field( (string) ( $data['TradeNo'] ?? '' ) );
		$tracking = YSNewebpayShipmentOrderNumber::tracking( $data );
		// 建單的回覆沒有貨態；外層的 SUCCESS 只代表藍新收下了，不是貨態。
		$status   = sanitize_text_field( (string) ( $data['Status'] ?? '' ) );

		YSLogger::info(
			'newebpay_shipping',
			'Shipment created',
			[
				'merchant_order_no' => $merchant_order_no,
				'trade_no'          => $trade_no,
				'lgs_type'          => $this->shipping->get_lgs_type(),
				'ship_type'         => $this->shipping->get_ship_type(),
			]
		);

		return [
			'success'           => true,
			'label_id'          => $merchant_order_no,
			'tracking_no'       => $tracking,
			'status'            => '' !== $status ? $status : 'created',
			'provider_trade_no' => $trade_no,
			'raw'               => $data,
		];
	}

	/**
	 * 貨到付款再建立：先用先前送過的編號向藍新查。已經建好、是這張訂單的就接回；和訂單對不上的請店家核對，都不建立第二張。
	 * 剛請店家核對過（5 分鐘內）又按的，再寫一次同一句，不送。
	 * 先付款的單不用先查：只能用付款的編號，藍新已經有就會擋下。
	 *
	 * @param array<string,mixed> $params 這次建單要送出的欄位。
	 * @return array<string,mixed>|null null＝藍新沒有先前的物流單，可以送出。
	 */
	private function earlier_shipment( array $params, int $order_id ): ?array {
		$numbers = YSNewebpayShipmentHistory::numbers( $order_id );
		if ( null === $numbers ) {
			return [ 'success' => false, 'outcome' => 'provider_failed', 'message' => '讀不到這張訂單先前的建單紀錄，沒有送出。請再按一次建立。' ];
		}
		$granted = (string) $params['MerchantOrderNo'];
		$wanted  = YSNewebpayShipmentHistory::reusable( $numbers );
		foreach ( $numbers as [ $number, $asked, $told ] ) {
			$answer = $this->client->query_shipment( [ 'MerchantOrderNo' => $number, 'TimeStamp' => (string) time() ] );
			$logged = [ 'order_id' => $order_id, 'merchant_order_no' => $number, 'query_code' => (string) ( $answer['status'] ?? '' ), 'query_http_status' => (int) ( $answer['http_status'] ?? 0 ) ];
			// 沒有填 API 設定時建單也送不出去，由建單寫原因。
			if ( 'CONFIG_ERROR' === $logged['query_code'] ) {
				continue;
			}
			if ( YSNewebpayShipmentAdoption::not_found( $answer ) ) {
				if ( '' !== $told ) {
					return $this->not_sent( $told, $logged );
				}
				continue;
			}
			[ $verdict, $reason ] = YSNewebpayShipmentAdoption::check( $answer, [ 'MerchantOrderNo' => $number ] + $params, '', $order_id );
			$found = sprintf( YSNewebpayShipmentHistory::FOUND, $number );
			if ( YSNewebpayShipmentAdoption::ADOPT === $verdict ) {
				if ( $number === $granted ) {
					YSLogger::info( 'newebpay_shipping', '重新建立前先向藍新查詢，藍新已經有這張物流單，接回這張訂單', $logged );
					return $this->adopted( $number, (array) $answer['data'], $order_id );
				}
				if ( str_contains( $told, YSNewebpayShipmentHistory::LOST ) ) {
					return $this->not_sent( $told, $logged );
				}
				$message = $found . '，內容和這張訂單相同' . match ( true ) {
					! defined( YSShippingDispatchAuthority::class . '::MERCHANT_TRADE_NO_FILTER' ) => '，沒有另外建立。這個版本的 YS CART 不能接回，請把 YS CART 更新到 3.0.2.1.6 以上，' . YSNewebpayShipmentHistory::REUSE,
					// 已經請 YS CART 用這個編號，它給的是別的（這張訂單放掉過舊的物流單時）：再按也一樣，請店家核對後另外建立。
					$number === $wanted => '，但 ' . YSNewebpayShipmentHistory::LOST . '，不能接回。' . YSNewebpayShipmentAdoption::next_step( true ),
					default             => '，沒有另外建立。' . YSNewebpayShipmentHistory::REUSE,
				};
				return $this->not_sent( $message, $logged );
			}
			if ( '' !== $told ) {
				return $this->not_sent( YSNewebpayShipmentAdoption::REFUSE === $verdict ? $found . '。' . $reason : $told, $logged );
			}
			if ( $asked ) {
				// 請店家核對過了，店家還是要建立。
				continue;
			}
			if ( YSNewebpayShipmentAdoption::REFUSE === $verdict ) {
				return $this->not_sent( $found . '。' . $reason, $logged );
			}
			if ( empty( $answer['success'] ) ) {
				if ( $number === $granted && $logged['query_http_status'] >= 200 && $logged['query_http_status'] < 300 ) {
					// 看不出有沒有：送同一個編號，藍新已經有就會擋下，不會多建立一張。
					continue;
				}
				$reason = YSNewebpayShipmentUnanswered::sentence( (string) ( $answer['message'] ?? '' ) );
			}
			YSLogger::error( 'newebpay_shipping', '重新建立前先向藍新查詢，沒有得到結果，沒有送出', $logged + [ 'message' => $reason ] );
			// 沒有帶 outcome：先前那一次還是結果不明，訂單照舊鎖住。
			return [ 'success' => false, 'message' => $reason ];
		}

		return null;
	}

	/** 先前那張物流單要店家先處理、這次什麼都沒送：放開訂單，請店家照句子處理。 @param array<string,mixed> $logged @return array<string,mixed> */
	private function not_sent( string $message, array $logged ): array {
		YSLogger::error( 'newebpay_shipping', '重新建立前先向藍新查詢，先前的物流單要請店家核對，沒有送出', $logged + [ 'message' => $message ] );

		return [ 'success' => false, 'outcome' => 'provider_failed', 'message' => $message ];
	}

	/**
	 * 藍新說這個編號已經有物流單（例如先前那次建好了，回覆沒有收到）：用同一個編號查一次，是這張訂單的就接回來，照建立成功處理。
	 * 不自動重送建單。
	 *
	 * @param array<string,mixed> $params   這次建單送出的欄位。
	 * @param array<string,mixed> $response 藍新建單的回覆。
	 * @return array<string,mixed>
	 */
	private function adopt( array $params, array $response, int $order_id ): array {
		$number = (string) $params['MerchantOrderNo'];
		$answer = $this->client->query_shipment( [ 'MerchantOrderNo' => $number, 'TimeStamp' => (string) time() ] );
		[ $verdict, $reason ] = YSNewebpayShipmentAdoption::check( $answer, $params, YSNewebpayShipmentOrderNumber::paid( $order_id )['trade_no'], $order_id );
		$data   = is_array( $answer['data'] ?? null ) ? $answer['data'] : [];
		$trade  = is_scalar( $data['TradeNo'] ?? null ) ? sanitize_text_field( (string) $data['TradeNo'] ) : '';
		$logged = [
			'order_id'          => $order_id,
			'merchant_order_no' => $number,
			'trade_no'          => $trade,
			'error_code'        => (string) ( $response['status'] ?? '' ),
			'query_code'        => (string) ( $answer['status'] ?? '' ),
			'query_http_status' => (int) ( $answer['http_status'] ?? 0 ),
			'message'           => '' !== $reason ? $reason : (string) ( $response['message'] ?? '' ),
		];
		if ( YSNewebpayShipmentAdoption::ADOPT !== $verdict ) {
			YSLogger::error( 'newebpay_shipping', '藍新說這個編號已經有物流單，查詢後沒有接回', $logged );
			return ( YSNewebpayShipmentAdoption::REFUSE === $verdict ? [ 'outcome' => 'provider_failed' ] : [] ) + [
				'success' => false,
				'message' => YSNewebpayShipmentHistory::TAKEN . $reason,
				'raw'     => $response,
			];
		}

		YSLogger::info( 'newebpay_shipping', '藍新說這個編號已經有物流單，查詢後接回這張訂單', $logged );

		return $this->adopted( $number, $data, $order_id );
	}

	/**
	 * 藍新先前已經建好的物流單接回這張訂單，照建立成功處理。
	 *
	 * @param array<string,mixed> $data 藍新查詢的回覆。
	 * @return array<string,mixed>
	 */
	private function adopted( string $number, array $data, int $order_id ): array {
		$trade = sanitize_text_field( (string) $data['TradeNo'] );
		if ( is_callable( [ YSOrderAdmin::class, 'log_order_event_once' ] ) ) {
			YSOrderAdmin::log_order_event_once( $order_id, 'newebpay_shipment_adopted', 'newebpay_shipment_adopted:' . hash( 'sha256', $number . '|' . $trade . '|' . time() ), [
				'message'  => sprintf( '藍新先前已經建立好這張物流單（藍新交易編號：%s），已接回這張訂單，沒有另外建立。', $trade )
					. ( '0_2' === (string) ( $data['RetId'] ?? '' ) ? '物流單號已過期，請到藍新後台重新取號。' : '' ),
				'actor'    => 'system',
				'actor_id' => 0,
				'meta'     => [ 'merchant_order_no' => $number, 'trade_no' => $trade ],
			] );
		}

		return [
			'success'           => true,
			'label_id'          => $number,
			'tracking_no'       => YSNewebpayShipmentOrderNumber::tracking( $data ),
			'status'            => 'created',
			'provider_trade_no' => $trade,
			'raw'               => $data,
		];
	}

	/**
	 * 建單沒有成功。藍新明確拒絕（沒有建立）才帶 outcome＝provider_failed，Core 會放開這張訂單，店家改完資料就能重新建立；
	 * 沒有帶的 Core 判結果不明，不自動重送。
	 *
	 * @param array<string,mixed> $response
	 * @param int                 $prepaid_order_id 先付款的單的訂單 ID；貨到付款是 0。
	 * @return array<string,mixed>
	 */
	private function create_failure( string $merchant_order_no, array $response, int $prepaid_order_id ): array {
		$code = (string) ( $response['status'] ?? '' );
		if ( 'CONFIG_ERROR' === $code ) {
			return [
				'success' => false,
				'outcome' => 'provider_failed',
				'message' => YSNewebpayHttp::NOT_CONFIGURED,
			];
		}

		$certain = YSNewebpayShipmentRefusal::is_certain( $response );
		$result  = [
			'success' => false,
			'message' => (string) ( $response['message'] ?? '' ),
			'raw'     => $response,
		];
		if ( 200 <= (int) ( $response['http_status'] ?? 0 ) && 300 > (int) $response['http_status'] ) {
			// 其他的失敗（連線、HTTP 狀態）物流用戶端已經記過日誌。
			YSLogger::error( 'newebpay_shipping', $certain ? '藍新沒有建立物流單' : '藍新建單的結果不明', [
				'merchant_order_no' => $merchant_order_no,
				'http_status'       => (int) $response['http_status'],
				'error_code'        => $code,
				'message'           => $result['message'],
			] );
		}

		if ( ! $certain ) {
			$result['message'] = YSNewebpayShipmentUnanswered::sentence( $result['message'] );
		} elseif ( '1107' === $code ) {
			$result['message'] .= self::unpaid_next_step( $prepaid_order_id );
		}

		return $certain ? [ 'outcome' => 'provider_failed' ] + $result : $result;
	}

	/** 1107「查無金流訂單資料」：取貨不付款的物流單要對得到同一個編號的藍新付款。讀不到訂單時不加。 */
	private static function unpaid_next_step( int $order_id ): string {
		$by_newebpay = YSNewebpayShipmentOrderNumber::paid( $order_id )['by_newebpay'];
		if ( null === $by_newebpay ) {
			return '';
		}

		return $by_newebpay
			? '。藍新還沒有這張訂單的付款，請先到藍新後台確認顧客已經付款，再按一次建立。'
			: '。這張訂單不是用藍新付款，藍新不能建立取貨不付款的物流單，請改用其他物流方式出貨。';
	}

	/**
	 * Core 以標籤的 provider_trade_no 加 context（:3461-3476）呼叫；查詢只送實送的商店訂單編號，
	 * 回覆必須是同一張單才算成功，否則 Core 不寫標籤。
	 *
	 * @param array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public function query_status( string $provider_trade_no, array $context = [] ): array {
		$provider_trade_no = sanitize_text_field( $provider_trade_no );
		$merchant_order_no = self::sent_merchant_order_no(
			$provider_trade_no,
			(string) ( $context['merchant_trade_no'] ?? '' ),
			(int) ( $context['order_id'] ?? 0 ),
			(string) ( $context['provider_trade_no'] ?? $provider_trade_no )
		);
		if ( '' === $merchant_order_no ) {
			return [
				'success' => false,
				'message' => '找不到這張物流單送給藍新的商店訂單編號，未向藍新查詢。',
			];
		}

		$response = $this->client->query_shipment(
			[
				'MerchantOrderNo' => $merchant_order_no,
				'TimeStamp'       => (string) time(),
			]
		);

		if ( empty( $response['success'] ) ) {
			$http = (int) ( $response['http_status'] ?? 0 );
			return [
				'success' => false,
				// 藍新有正常回覆時是它自己的說明。
				'message' => (string) ( $response['message'] ?? '' ) . ( $http >= 200 && $http < 300 ? '' : '。請稍後再試。' ),
				'raw'     => $response,
			];
		}

		$data = is_array( $response['data'] ?? null ) ? $response['data'] : [];
		$echo = sanitize_text_field( (string) ( $data['MerchantOrderNo'] ?? '' ) );
		$echo_trade_no = sanitize_text_field( (string) ( $data['TradeNo'] ?? '' ) );
		// 舊外掛把商店號存成 provider_trade_no 時，本地沒有藍新交易編號可比。
		$compare_trade_no = ! hash_equals( $merchant_order_no, $provider_trade_no );
		$log_context      = [
			'merchant_order_no' => $merchant_order_no,
			'provider_trade_no' => $provider_trade_no,
			'echo'              => $echo,
			'echo_trade_no'     => $echo_trade_no,
		];
		// 帶了號碼但不同：回的是另一張單。
		if ( ( '' !== $echo && ! hash_equals( $merchant_order_no, $echo ) )
			|| ( $compare_trade_no && '' !== $echo_trade_no && ! hash_equals( $provider_trade_no, $echo_trade_no ) ) ) {
			YSLogger::error( 'newebpay_shipping', '藍新物流查詢回覆不是這張單，未採用', $log_context );
			return [
				'success' => false,
				'message' => '藍新物流查詢回覆的單號與這張物流單不符，未採用。',
			];
		}
		// 沒帶商店號：證明不了是這張單，同樣不採用；顧客在前台更新貨態也會看到這段訊息，所以只說暫時無法確認。
		if ( '' === $echo ) {
			YSLogger::warning( 'newebpay_shipping', '藍新物流查詢回覆沒有商店訂單編號，暫時無法確認物流狀態，未採用', $log_context );
			return [
				'success' => false,
				'message' => '暫時無法確認物流狀態，請稍後再試。',
			];
		}

		// 外層的 SUCCESS 只代表查到了，不是貨態。YS CART 從 data 的 LogisticsStatus 讀貨態代碼，藍新的代碼在 RetId。
		$status = sanitize_text_field( (string) ( $data['RetId'] ?? $data['Status'] ?? '' ) );
		if ( '' !== $status ) {
			$data['LogisticsStatus'] = $status;
		}

		return [
			'success'     => true,
			'status'      => $status,
			'status_text' => sanitize_text_field( (string) ( $data['RetString'] ?? $response['message'] ?? '' ) ),
			'tracking_no' => YSNewebpayShipmentOrderNumber::tracking( $data ),
			'update_time' => sanitize_text_field( (string) ( $data['EventTime'] ?? current_time( 'mysql' ) ) ),
			'data'        => $data,
			'raw'         => $data,
		];
	}

	/**
	 * 藍新物流取消尚未串接：回「不支援」，不向藍新送任何請求（Core :3061-3074 以 context 陣列呼叫）。
	 *
	 * @param array<string,mixed> $context
	 * @return array{outcome:string,message:string}
	 */
	public function cancel_order( array $context ): array {
		unset( $context );

		return [
			'outcome' => 'unsupported',
			'message' => '藍新物流目前不支援線上取消，請到藍新後台處理這張物流單。',
		];
	}

	/**
	 * Core 傳標籤的 provider_trade_no 陣列（:3770-3809）；3.0.2 的列印 context 沒有商店訂單編號，
	 * 所以逐一從標籤表找出唯一那張藍新標籤，用它實送的商店訂單編號列印。任何一張對不到就不產表單。
	 *
	 * @param string|array<int,mixed> $label_ids
	 * @param array<string,mixed>     $context
	 */
	public function get_print_url( string|array $label_ids, array $context = [] ): string {
		unset( $context );
		$ids = is_array( $label_ids ) ? $label_ids : [ $label_ids ];
		$ids = array_values(
			array_filter(
				array_map(
					static fn( $id ): string => sanitize_text_field( (string) $id ),
					$ids
				)
			)
		);

		if ( empty( $ids ) ) {
			return '';
		}

		$merchant_order_nos = [];
		foreach ( $ids as $provider_trade_no ) {
			$merchant_order_no = $this->merchant_order_no_for_print( $provider_trade_no );
			if ( '' === $merchant_order_no ) {
				YSLogger::error( 'newebpay_shipping', '找不到物流單送給藍新的商店訂單編號，未產生列印表單', [
					'provider_trade_no' => $provider_trade_no,
				] );
				return '';
			}
			$merchant_order_nos[] = $merchant_order_no;
		}

		$form = $this->client->build_print_label_form(
			[
				'LgsType'         => $this->shipping->get_lgs_type(),
				'ShipType'        => $this->shipping->get_ship_type(),
				'MerchantOrderNo' => $merchant_order_nos,
				'TimeStamp'       => (string) time(),
			]
		);

		$print_key = 'ys_ec_print_' . wp_generate_password( 12, false );
		set_transient(
			$print_key,
			[
				'api_url' => $form['action_url'],
				'fields'  => $form['fields'],
			],
			300
		);

		return $print_key;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function modify_order( string $label_id, array $data ): array {
		$name_refusal = YSNewebpayRecipientName::refusal( (string) ( $data['receiver_name'] ?? '' ) );
		if ( '' !== $name_refusal ) {
			return [ 'success' => false, 'message' => $name_refusal, 'data' => null, 'raw' => null ];
		}

		$response = $this->client->modify_shipment(
			[
				'MerchantOrderNo' => sanitize_text_field( $label_id ),
				'LgsType'         => $this->shipping->get_lgs_type(),
				'ShipType'        => $this->shipping->get_ship_type(),
				'UserName'        => YSNewebpayRecipientName::clean( (string) ( $data['receiver_name'] ?? '' ) ),
				'UserTel'         => preg_replace( '/[^0-9]/', '', (string) ( $data['receiver_phone'] ?? '' ) ),
				'UserEmail'       => $this->resolve_email( $data ),
				'StoreID'         => sanitize_text_field( (string) ( $data['receiver_store_id'] ?? '' ) ),
				'TimeStamp'       => (string) time(),
			]
		);

		return [
			'success' => ! empty( $response['success'] ),
			'message' => (string) ( $response['message'] ?? '' ),
			'data'    => $response['data'] ?? null,
			'raw'     => $response,
		];
	}

	/**
	 * @param array<int,string> $merchant_order_nos
	 * @return array<string,mixed>
	 */
	public function get_shipment_no( array $merchant_order_nos ): array {
		$merchant_order_nos = array_slice(
			array_values(
				array_filter(
					array_map(
						static fn( $id ): string => sanitize_text_field( (string) $id ),
						$merchant_order_nos
					)
				)
			),
			0,
			10
		);

		$response = $this->client->get_shipment_no(
			[
				'MerchantOrderNo' => $merchant_order_nos,
				'TimeStamp'       => (string) time(),
			]
		);

		return [
			'success' => ! empty( $response['success'] ),
			'message' => (string) ( $response['message'] ?? '' ),
			'data'    => $response['data'] ?? null,
			'raw'     => $response,
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	public function trace( string $label_id ): array {
		$response = $this->client->trace(
			[
				'MerchantOrderNo' => sanitize_text_field( $label_id ),
				'TimeStamp'       => (string) time(),
			]
		);

		return [
			'success' => ! empty( $response['success'] ),
			'message' => (string) ( $response['message'] ?? '' ),
			'data'    => $response['data'] ?? null,
			'raw'     => $response,
		];
	}

	/**
	 * 取貨人電子信箱（UserEmail，手冊第 16 頁：必填）。送訂單上顧客的信箱；沒有、格式不對或太長時送店家的，不截短。
	 *
	 * @param array<string,mixed> $order_data
	 */
	private function resolve_email( array $order_data ): string {
		$order_id = (int) ( $order_data['order_id'] ?? 0 );
		$order    = $order_id > 0 && class_exists( YSOrder::class ) ? YSOrder::find( $order_id ) : null;
		foreach ( [ $order->billing_email ?? '', $order->customer_email ?? '', $order_data['receiver_email'] ?? '', $order_data['email'] ?? '' ] as $value ) {
			$email = is_string( $value ) ? sanitize_email( $value ) : '';
			if ( is_email( $email ) && strlen( $email ) <= self::MAX_EMAIL_LENGTH ) {
				return $email;
			}
		}

		return sanitize_email( (string) get_option( 'admin_email', '' ) );
	}

	private static function core_not_ready_message(): string {
		return sprintf( '藍新物流需要 YS CART %s 以上版本，請先更新 YS CART；未向藍新送出建單。', YSNewebpayPaymentAttempt::REQUIRES_CORE );
	}

	/**
	 * Core 授權落盤的物流特店交易編號；缺或不是 20 碼內英數回空字串。
	 *
	 * @param array<string,mixed> $order_data
	 */
	private static function granted_merchant_order_no( array $order_data ): string {
		$merchant_order_no = $order_data['merchant_trade_no'] ?? null;

		return is_string( $merchant_order_no ) && 1 === preg_match( self::MERCHANT_ORDER_NO_PATTERN, $merchant_order_no )
			? $merchant_order_no
			: '';
	}

	/**
	 * 這張標籤實際送給藍新的商店訂單編號。
	 *
	 * 1.0.13 以前的舊標籤若 provider_trade_no 就是舊外掛號 `YSL{訂單ID}T{秒}`、而且訂單 ID 對得上，用原號；
	 * 其餘用標籤落盤的 merchant_trade_no（改用 YS CART 發的編號建單之後，實送值＝授權值）。都證明不了回空字串。
	 */
	private static function sent_merchant_order_no( string $provider_trade_no, string $merchant_trade_no, int $order_id, string $label_provider_trade_no ): string {
		if ( '' === $provider_trade_no || ! hash_equals( $provider_trade_no, $label_provider_trade_no ) ) {
			return '';
		}
		if ( 1 === preg_match( self::LEGACY_MERCHANT_ORDER_NO, $provider_trade_no, $matches ) ) {
			return $order_id > 0 && (int) $matches[1] === $order_id ? $provider_trade_no : '';
		}

		return 1 === preg_match( self::MERCHANT_ORDER_NO_PATTERN, $merchant_trade_no ) ? $merchant_trade_no : '';
	}

	/** 列印用：provider_trade_no 對到唯一一張未取消的本方式藍新標籤，回它實送的商店訂單編號。 */
	private function merchant_order_no_for_print( string $provider_trade_no ): string {
		if ( ! class_exists( YSShippingHandler::class ) ) {
			return '';
		}

		global $wpdb;
		$table = YSShippingHandler::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE provider = %s AND provider_trade_no = %s AND shipping_method = %s AND is_cancelled = 0 AND status != 'cancelled' ORDER BY id DESC LIMIT 2", 'newebpay', $provider_trade_no, $this->shipping->get_id() ) );
		if ( '' !== (string) ( $wpdb->last_error ?? '' ) || ! is_array( $rows ) || 1 !== count( $rows ) || ! is_object( $rows[0] ) ) {
			return '';
		}

		return self::sent_merchant_order_no(
			$provider_trade_no,
			(string) ( $rows[0]->merchant_trade_no ?? '' ),
			(int) ( $rows[0]->order_id ?? 0 ),
			(string) ( $rows[0]->provider_trade_no ?? '' )
		);
	}

	/**
	 * @param array<string,mixed> $order_data
	 */
	private function is_cod_order( array $order_data ): bool {
		if ( ! empty( $order_data['is_cod'] ) ) {
			return true;
		}

		$order_id = (int) ( $order_data['order_id'] ?? 0 );
		if ( $order_id <= 0 || ! class_exists( YSOrder::class ) ) {
			return false;
		}

		$order = YSOrder::find( $order_id );

		return is_object( $order ) && YSNewebpayShipmentOrderNumber::is_cod( $order );
	}
}
