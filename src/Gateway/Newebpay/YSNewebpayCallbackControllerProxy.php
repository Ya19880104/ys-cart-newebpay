<?php

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay;

defined( 'ABSPATH' ) || exit;

final class YSNewebpayCallbackControllerProxy {
	public static function notify_url(): string {
		return rest_url( 'ys-ecommerce/v1/newebpay/notify' );
	}

	public static function return_url(): string {
		return rest_url( 'ys-ecommerce/v1/newebpay/return' );
	}
}
