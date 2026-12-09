<?php

namespace YangSheep\YSCartNewebpay\Api;

use YangSheep\Ecommerce\Security\YSInboundPermission;

defined( 'ABSPATH' ) || exit;

/** 獨立註冊的藍新入站路由共用 Core 驗章計次契約。 */
final class YSNewebpayInboundPolicy {
	public static function permission_options( array $options ): array {
		if ( method_exists( YSInboundPermission::class, 'record_verification_outcome' ) ) {
			$options['rate_limit_mode'] = 'failed_verification_only';
		}
		if ( method_exists( YSInboundPermission::class, 'check_failed_verification' ) ) {
			$options['rate_limit_failed_verification_only'] = true;
		}
		return $options;
	}

	/**
	 * @param bool|null $verified 真驗章結果：true 通過，false 明確失驗，null 暫不能驗證。
	 * @param array{0:int,1:int} $rate 路由的原額度與秒數。
	 */
	public static function report(
		\WP_REST_Request $request,
		string $context,
		array $rate,
		?bool $verified,
		?callable $legacy_fallback = null
	): ?\WP_Error {
		if ( method_exists( YSInboundPermission::class, 'record_verification_outcome' ) ) {
			$outcome = match ( $verified ) {
				true => YSInboundPermission::VERIFIED,
				false => YSInboundPermission::VERIFICATION_INVALID,
				null => YSInboundPermission::VERIFICATION_UNKNOWN,
			};
			return YSInboundPermission::record_verification_outcome( $request, $outcome, $context, $rate );
		}

		if ( true === $verified ) {
			return null;
		}
		// 只有舊介面時保留原本的失驗與無法驗章計次。更早的 Core 已由既有 permission 限流。
		if ( method_exists( YSInboundPermission::class, 'check_failed_verification' ) ) {
			return YSInboundPermission::check_failed_verification( $context, $rate );
		}
		return null === $legacy_fallback ? null : $legacy_fallback();
	}
}
