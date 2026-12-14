<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$pass = 0;
$fail = 0;

function v108_read(string $relative): string {
    global $root;
    $path = $root . '/' . ltrim($relative, '/\\');
    if (!is_file($path)) {
        fwrite(STDERR, "Missing required file: {$relative}\n");
        exit(1);
    }
    // 統一來源的換行，讓擷取方法的比對在兩種匯出都能成立。
    return str_replace("\r\n", "\n", (string) file_get_contents($path));
}

function v108_check(string $label, bool $ok): void {
    global $pass, $fail;
    if ($ok) {
        echo "[PASS] {$label}\n";
        $pass++;
        return;
    }
    echo "[FAIL] {$label}\n";
    $fail++;
}

$main = v108_read('ys-cart-newebpay.php');
$plugin = v108_read('src/Plugin.php');
$gateway = v108_read('src/Gateway/Newebpay/YSNewebpayGatewayBase.php');
$client = v108_read('src/Gateway/Newebpay/YSNewebpayClient.php');
$reconciler = v108_read('src/Gateway/Newebpay/YSNewebpayPaymentReconciler.php');

echo "## NewebPay payment reconciliation contract\n";

v108_check(
    'Provider registers a payment reconciler only through the YS CART hook',
    str_contains($plugin, "add_action( 'ys_ec_register_payment_reconcilers'")
        && str_contains($plugin, 'public function register_payment_reconcilers')
        && str_contains($plugin, '$registry->register( new YSNewebpayPaymentReconciler( $client ) );')
);

// 移植 7b19fc1：對帳器只看憑證，不看三層開關（方式關掉後舊單仍要能補查）。
preg_match('/public function register_payment_reconcilers\(.*?\n\t}\n/s', $plugin, $v108_register);
$v108_register = (string) ($v108_register[0] ?? '');
v108_check(
    'Reconciler registration is gated by configured client only, not by provider, capability or method switches',
    '' !== $v108_register
        && str_contains($v108_register, '$client->is_configured()')
        && str_contains($v108_register, "interface_exists( '\\YangSheep\\Ecommerce\\Services\\Payment\\YSPaymentReconcilerInterface' )")
        && ! str_contains($v108_register, 'has_enabled_payment_methods')
        && ! str_contains($v108_register, 'is_payment_enabled')
        && ! str_contains($v108_register, 'is_method_enabled')
        && ! str_contains($v108_register, 'is_provider_enabled')
);

v108_check(
    'Gateway records a provider marker for future reconciliation matching',
    str_contains($gateway, "\$payment_detail['payment_provider']           = 'newebpay';")
);

v108_check(
    'Client already exposes NewebPay QueryTradeInfo API',
    str_contains($client, 'public function query_trade')
        && str_contains($client, 'generate_query_check_value')
        && str_contains($client, 'API/QueryTradeInfo')
);

v108_check(
    'Reconciler maps NewebPay query states to normalized YS CART actions',
    str_contains($reconciler, 'implements YSPaymentReconcilerInterface')
        && str_contains($reconciler, 'YSPaymentReconcileResult::paid')
        && str_contains($reconciler, 'YSPaymentReconcileResult::offline_pending')
        && str_contains($reconciler, 'YSPaymentReconcileResult::failed')
        && str_contains($reconciler, 'YSPaymentReconcileResult::hold')
);

// 1.0.14（D5 M6）：只認目前金流是藍新的單，只查目前付款嘗試綁定的號碼；殘留鍵不再算數。
v108_check(
    'Reconciler recognizes only orders whose current gateway is NewebPay and queries only the current attempt number',
    str_contains($reconciler, "str_starts_with( \$gateway_id, 'ys_ec_newebpay_' )")
        && str_contains($reconciler, 'YSNewebpayPaymentAttempt::current_number(')
        && str_contains($reconciler, "hash_equals( \$merchant_order_no, YSNewebpayClient::extract_result_value( \$data, 'MerchantOrderNo' ) )")
        && !str_contains($reconciler, "payment_provider'] ?? ''")
        && !str_contains($reconciler, "\$detail['newebpay_merchant_order_no'] ??")
);

preg_match('/Version:\s*([0-9.]+)/', $main, $version_match);
preg_match("/YS_CART_NEWEBPAY_VERSION', '([0-9.]+)'/", $main, $constant_match);
v108_check(
    'Plugin version is bumped for payment reconciliation',
    version_compare((string) ($version_match[1] ?? ''), '1.0.8', '>=')
        && version_compare((string) ($constant_match[1] ?? ''), '1.0.8', '>=')
);

echo "REGRESSION v108_payment_reconciler_contract PASS={$pass} FAIL={$fail}\n";
exit($fail > 0 ? 1 : 0);
