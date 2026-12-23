<?php

declare(strict_types=1);

$root   = dirname(__DIR__, 2);
// 統一來源的換行，讓 LF 與 CRLF 匯出都能使用同一組比對條件。
$plugin = str_replace("\r\n", "\n", (string) file_get_contents($root . '/src/Plugin.php'));
$pass   = 0;
$fail   = 0;

function v103_check(string $label, bool $ok): void {
    global $pass, $fail;
    if ($ok) {
        echo "[PASS] {$label}\n";
        $pass++;
        return;
    }

    echo "[FAIL] {$label}\n";
    $fail++;
}

// 付款通知路由改成不綁方式開關；付款方式清單只留在閘道註冊。供應商的付款開著時每一種都登記；關掉時只有憑證還在、能線上退款的照樣登記。
preg_match('/public function register_storefront_routes\(.*?\n\t}\n/s', $plugin, $v103_storefront);
preg_match('/public function register_public_routes\(.*?\n\t}\n/s', $plugin, $v103_public);
preg_match('/public function register_gateways\(.*?\n\t}\n/s', $plugin, $v103_gateways);
$v103_storefront = (string) ($v103_storefront[0] ?? '');
$v103_public     = (string) ($v103_public[0] ?? '');
$v103_gateways   = (string) ($v103_gateways[0] ?? '');

v103_check(
    'NewebPay keeps payment method ids on gateway registration and a canonical shipping id list for route gates',
    ! str_contains($plugin, 'REGISTERED_GATEWAY_IDS')
        && str_contains($v103_gateways, "'ys_ec_newebpay_credit'")
        && str_contains($v103_gateways, "'ys_ec_newebpay_installment'")
        && str_contains($plugin, 'private const REGISTERED_SHIPPING_IDS')
        && str_contains($plugin, "'ys_ec_newebpay_ship_711_c2c'")
);

v103_check(
    'Payment callback route is registered without payment method gates; with the provider off a gateway stays registered only for online refunds',
    '' !== $v103_storefront
        && ! str_contains($plugin, 'has_enabled_payment_methods')
        && 1 === preg_match('/register_storefront_routes\([^)]*\): void \{\s*(?:\/\/[^\n]*\n\s*)*YSNewebpayCallbackController::register_routes\(\);/', $v103_storefront)
        && ! str_contains($v103_storefront, 'is_payment_enabled')
        && str_contains($v103_gateways, '$open       = $this->is_payment_enabled();')
        && str_contains($v103_gateways, "if ( \$open || ( \$configured && \$gateway->supports_gateway_refund() ) )")
);

$shipping_gate = 'if ( ! $this->has_enabled_shipping_methods() )';
$public_shipping_gate = strpos($v103_public, $shipping_gate);
$map_shipping_gate    = strpos($v103_storefront, $shipping_gate);
$store_callback       = strpos($v103_public, "'/newebpay/store-callback'");
$map_url              = strpos($v103_storefront, "'/stores/newebpay/map-url'");

v103_check(
    'Store selector routes require at least one enabled NewebPay shipping method',
    str_contains($plugin, 'private function has_enabled_shipping_methods(): bool')
        && str_contains($plugin, 'self::REGISTERED_SHIPPING_IDS as $method_id')
        && str_contains($plugin, "is_method_enabled( 'shipping', \$method_id )")
        && false !== $public_shipping_gate
        && false !== $store_callback
        && $public_shipping_gate < $store_callback
        && false !== $map_shipping_gate
        && false !== $map_url
        && $map_shipping_gate < $map_url
);

$shipping_notify = strpos($v103_public, 'YSNewebpayShippingNotifyController::register_routes();');
v103_check(
    'Shipping notify is registered before the store selector method gate',
    false !== $public_shipping_gate
        && false !== $shipping_notify
        && $shipping_notify < $public_shipping_gate
);

$shipping_method_guards = [
    'enqueue_store_selector_bridge'     => ['Frontend store-selector bridge', 'return;', 'wp_enqueue_script('],
    'register_shipping_requester'     => ['New-shipment requester', 'return $requester;', 'return new YSNewebpayShippingRequester('],
    'register_shipping_provider_label' => ['Shipping provider label', 'return $labels;', "\$labels['newebpay'] ="],
];
foreach ($shipping_method_guards as $method => [$label, $guard_return, $action]) {
    preg_match('/public function ' . $method . '\(.*?\n\t}\n/s', $plugin, $match);
    $body = (string) ($match[0] ?? '');
    $gate_position = strpos($body, "{$shipping_gate} {\n\t\t\t{$guard_return}\n\t\t}");
    $action_position = strpos($body, $action);

    v103_check(
        "{$label} requires at least one enabled NewebPay shipping method",
        false !== $gate_position && false !== $action_position && $gate_position < $action_position
    );
}

echo "REGRESSION v103_route_surface_lifecycle_contract PASS={$pass} FAIL={$fail}\n";
exit($fail > 0 ? 1 : 0);
