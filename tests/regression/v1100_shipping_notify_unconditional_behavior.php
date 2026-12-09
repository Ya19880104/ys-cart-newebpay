<?php
/**
 * 物流通知端點不因三層開關或憑證缺漏消失。
 * routes 載真 Plugin＋Controller，Client／lifecycle 為有限替身。
 * notify 沿用 shipping-notify-fixture 的真 Controller／adapter；可指定固定 --core 載真管線。
 * Client 驗章為有限替身，未執行 AES、DB 或 HTTP；不用時間／簽章重放鎖。
 * 用法：php -n -d sys_temp_dir=G:/tmp tests/regression/v1100_shipping_notify_unconditional_behavior.php [--core=<核心匯出>]
 */
declare( strict_types = 1 );
namespace {
	$un_options = getopt( '', [ 'root:', 'core:', 'probe:', 'mode:' ] );
	$GLOBALS['un_probe'] = (string) ( $un_options['probe'] ?? '' );
	$GLOBALS['un_root'] = rtrim( (string) ( $un_options['root'] ?? dirname( __DIR__, 2 ) ), '/\\' );
	final class UN {
		public static bool $provider = true, $shipping = true, $method = true, $configured = true;
		public static array $routes = [];
		public static function disable( string $off ): void {
			self::$provider = self::$shipping = self::$method = true;
			if ( 'provider' === $off ) self::$provider = false;
			elseif ( 'shipping' === $off ) self::$shipping = false;
			else self::$method = false;
		}
	}
	function register_rest_route( string $namespace, string $route, array $args ): bool {
		UN::$routes[ $namespace . $route ] = $args; return true;
	}
}
namespace YangSheep\Ecommerce\Core\Provider {
	final class YSProviderLifecycleState {
		public static function is_provider_enabled( string $provider, array $manifest = [] ): bool { return \UN::$provider; }
		public static function is_capability_enabled( string $provider, string $capability, array $manifest = [] ): bool { return \UN::$provider && \UN::$shipping; }
		public static function is_method_enabled( string $domain, string $id, array $manifest = [] ): bool { return \UN::$provider && \UN::$shipping && \UN::$method; }
	}
}
namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	final class YSNewebpaySettings { public const SETTING_KEYS = [ 'enabled' => 'ys_newebpay_enabled' ]; }
}
namespace YangSheep\YSCartNewebpay\Logistics\Newebpay {
	if ( 'routes' === $GLOBALS['un_probe'] ) {
		final class YSNewebpayLogisticsClient { public function is_configured(): bool { return \UN::$configured; } }
	}
}
namespace {
	if ( '' === $GLOBALS['un_probe'] ) {
		$failed = false;
		foreach ( [ 'routes', 'notify' ] as $probe ) {
			$args = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=G:/tmp', __FILE__, '--probe=' . $probe, '--root=' . $GLOBALS['un_root'] ];
			if ( isset( $un_options['core'] ) ) { $args[] = '--core=' . $un_options['core']; $args[] = '--mode=core'; }
			elseif ( 'notify' === $probe ) { $args[] = '--mode=stub'; }
			$p = proc_open( $args, [ 0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w'] ], $pipes, null, null, ['bypass_shell'=>true] );
			if ( ! is_resource( $p ) ) { fwrite( STDERR, "HARNESS_ERROR child start\n" ); exit(2); }
			fclose($pipes[0]); $out=stream_get_contents($pipes[1]); fclose($pipes[1]);
			$err=stream_get_contents($pipes[2]); fclose($pipes[2]); $rc=proc_close($p);
			echo $out; if ( '' !== $err ) fwrite(STDERR,$err);
			$failed = $failed || 0 !== $rc || '' !== $err;
		}
		exit($failed?1:0);
	}
	$pass=0; $fail=0;
	$check=static function(string $cell,string $label,bool $ok) use(&$pass,&$fail):void {
		$ok?++$pass:++$fail; echo ($ok?'PASS ':'FAIL ').$cell.' '.$label.PHP_EOL;
	};
	$done=static function(string $probe) use(&$pass,&$fail):never {
		echo 'RESULT '.$probe.': '.$pass.' passed / '.$fail." failed; AES/DB/HTTP NOT_RUN\n"; exit($fail?1:0);
	};
	if ( 'routes' === $GLOBALS['un_probe'] ) {
		define('ABSPATH',__DIR__.'/'); define('YS_CART_NEWEBPAY_DIR',$GLOBALS['un_root'].'/');
		define('YS_CART_NEWEBPAY_VERSION','test'); define('YS_CART_NEWEBPAY_BASENAME','ys-cart-newebpay/ys-cart-newebpay.php');
		if ( is_file( $GLOBALS['un_root'] . '/src/Api/YSNewebpayInboundPolicy.php' ) ) {
			require_once $GLOBALS['un_root'] . '/src/Api/YSNewebpayInboundPolicy.php';
		}
		require $GLOBALS['un_root'].'/src/Api/YSNewebpayShippingNotifyController.php';
		require $GLOBALS['un_root'].'/src/Plugin.php';
		$controller=\YangSheep\YSCartNewebpay\Api\YSNewebpayShippingNotifyController::class;
		$plugin=\YangSheep\YSCartNewebpay\Plugin::instance();
		foreach(['method','shipping','provider'] as $off) foreach([true,false] as $configured) {
			UN::disable($off); UN::$configured=$configured; UN::$routes=[];
			$plugin->register_public_routes();
			$route=UN::$routes['ys-ecommerce/v1/newebpay/shipping-notify']??null;
			$tag=$off.($configured?'/configured':'/missing-credentials');
			$check('U01',$tag.'：貨態端點仍存在，不變成404',is_array($route));
			$check('U02',$tag.'：保留POST、驗章permission與handler',
				is_array($route)&&'POST'===($route['methods']??'')
				&&[$controller,'handle_notify']===($route['callback']??null)
				&&[$controller,'notify_permission']===($route['permission_callback']??null));
			$check('U03',$tag.'：沒有順便開放選店回呼',!isset(UN::$routes['ys-ecommerce/v1/newebpay/store-callback']));
		}
		$done('routes');
	}
	if ('notify'!==$GLOBALS['un_probe']) { fwrite(STDERR,"HARNESS_ERROR unknown probe\n"); exit(2); }
	require dirname(__DIR__).'/Support/shipping-notify-fixture.php';
	$controller=\YangSheep\YSCartNewebpay\Api\YSNewebpayShippingNotifyController::class;
$boot = static function ( string $ret_id = '4', string $event_time = '2026-11-21 10:00:00', string $signature = 'HASH-1' ): WP_REST_Request {
	global $wpdb;
	$wpdb = new ShipWpdb();
	ShipFixture::$valid = true; ShipFixture::$order_missing = false; ShipFixture::$other_labels = [];
	ShipFixture::$label_lookup_errors = 0; ShipFixture::$legacy_lookup_errors = 0; ShipFixture::$label_write_failures = 0;
	ShipFixture::$order_write_failures = 0; ShipFixture::$order_write_throws = 0; ShipFixture::$on_label_write = null; ShipFixture::$on_order_write = null;
	ShipFixture::$pipeline_results = []; ShipFixture::$label_writes = 0; ShipFixture::$order_writes = 0; ShipFixture::$label_reads = 0;
	ShipFixture::$order_finds = 0; ShipFixture::$verify_calls = 0; ShipFixture::$replay_calls = 0; ShipFixture::$pipeline_calls = 0;
	ShipFixture::$replay_seen = []; ShipFixture::$hooks = []; ShipFixture::$logs = []; ShipFixture::new_request();
	ShipFixture::$after_label_write = null; ShipFixture::$after_order_write = null; ShipFixture::$on_hook = null; ShipFixture::$on_serialized = null;
	ShipFixture::$order_find_errors = 0; ShipFixture::$hook_marks = 0;
	ShipFixture::$pipeline_extra = []; ShipFixture::$callback_authority = 'current'; ShipFixture::$active_label_id = 0; ShipFixture::$authority_calls = 0;
	ShipFixture::$serialization_available = true; ShipFixture::$serialization_depth = 0; ShipFixture::$serialization_calls = 0;
	ShipFixture::$blocked_events = []; ShipFixture::$blocked_write_available = true;
	ShipFixture::$label = [
		'id' => 3, 'order_id' => 7, 'provider' => 'newebpay', 'shipping_method' => 'ys_ec_newebpay_ship_711_c2c',
		'merchant_trade_no' => 'YS7G1', 'provider_trade_no' => 'NWB7001', 'tracking_number' => null,
		'status' => '1', 'status_code' => '1', 'is_cancelled' => 0, 'status_detail' => '{"ret_id":"1","event_time":"2026-11-21 09:00:00"}',
		'status_updated_at' => '2026-11-21 09:00:00', 'updated_at' => '2026-11-21 09:00:00',
	];
	ShipFixture::$order = [
		'id' => 7, 'shipping_status' => 'preparing', 'shipping_status_detail' => '{}', 'shipping_provider' => 'newebpay',
		'shipping_method_id' => 'ys_ec_newebpay_ship_711_c2c', 'cvs_store_id' => 'S1', 'gateway_trade_no' => '', 'tracking_number' => '',
	];
	ShipFixture::$decoded = [
		'MerchantOrderNo' => 'YS7G1', 'TradeNo' => 'NWB7001', 'RetId' => $ret_id, 'RetString' => 'fixture status ' . $ret_id, 'EventTime' => $event_time,
		'LgsNo' => 'LGS-1', 'TradeType' => '1', 'LgsType' => 'C2C', 'ShipType' => '1',
	];
	return new WP_REST_Request( '', [ 'UID_' => 'MS1', 'EncryptData_' => 'enc-' . $signature, 'HashData_' => $signature ] );
};

	$send=static function(WP_REST_Request $request) use($controller):WP_REST_Response {
		ShipFixture::new_request();
		try { return $controller::handle_notify($request); }
		catch(Throwable $e) { return new WP_REST_Response('ESCAPED:'.get_class($e),0); }
	};
	foreach(['method','shipping','provider'] as $off) {
		UN::disable($off); $request=$boot(); $r=$send($request);
		$check('U04',$off.'停用：有效驗章在途通知仍200並依物流單推進',
			200===$r->get_status()&&'in_transit'===ShipFixture::$order['shipping_status']
			&&1===ShipFixture::$order_writes&&1===ShipFixture::$label_writes&&1===count(ShipFixture::$hooks));
		$ow=ShipFixture::$order_writes; $lw=ShipFixture::$label_writes; $again=$send($request);
		$check('U05',$off.'停用：重送靠已存狀態冪等、不設時間鍵',
			200===$again->get_status()&&$ow===ShipFixture::$order_writes&&$lw===ShipFixture::$label_writes
			&&1===count(ShipFixture::$hooks)&&2===ShipFixture::$verify_calls&&0===ShipFixture::$replay_calls);
		$request=$boot(); ShipFixture::$valid=false; $r=$send($request);
		$check('U06',$off.'停用：無效驗章仍400、不找單不寫入',
			400===$r->get_status()&&1===ShipFixture::$verify_calls&&0===ShipFixture::$label_reads
			&&0===ShipFixture::$order_writes&&0===ShipFixture::$label_writes&&[]===ShipFixture::$hooks);
	}
	foreach(['cancelled','superseded'] as $kind) {
		$request=$boot();
		if('cancelled'===$kind) ShipFixture::$label['is_cancelled']=1; else ShipFixture::$active_label_id=99;
		$before=ShipFixture::$label; $r=$send($request);
		$check('U07',$kind.'物流單不因方式停用繞過權威',
			200===$r->get_status()&&$before===ShipFixture::$label&&0===ShipFixture::$order_writes&&[]===ShipFixture::$hooks);
	}
	foreach(['lookup','order-write','label-write'] as $kind) {
		$request=$boot();
		if('lookup'===$kind) ShipFixture::$label_lookup_errors=1;
		elseif('order-write'===$kind) ShipFixture::$order_write_failures=1;
		else ShipFixture::$label_write_failures=1;
		$first=$send($request);
		$check('U08',$kind.'暫時失敗回500，不把通知當成功',
			500===$first->get_status()&&[]===(ShipFixture::label_detail()['processed_events']??[]));
		$again=$send($request);
		$check('U09',$kind.'恢復後同份重送能補寫、不設重放鎖',
			200===$again->get_status()&&'in_transit'===ShipFixture::$order['shipping_status']
			&&[]!==(ShipFixture::label_detail()['processed_events']??[])&&0===ShipFixture::$replay_calls);
	}
	$done('notify');
}
