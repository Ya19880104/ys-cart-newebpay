<?php
/**
 * 超商五種方式沒有存過運費時，「物流設置」顯示的金額要等於結帳實收的金額。收費不變。
 *
 * 載入外掛真實的物流方式類別；資料庫只有設定表一個讀取（存成空白時 get_var() 回 null，與 WordPress 相同）。
 * 用法：php v1150_default_base_fee_behavior.php [外掛根目錄]
 * 最後一行 MATRIX 是每一格的實收金額；換成舊版外掛的根目錄再跑一次，兩行必須逐字相同。
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Shipping {
	interface YSShippingInterface {}
}
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	$GLOBALS['wpdb'] = new class() {
		public string $prefix = 'wp_';
		/** @var array<string,string> */
		public array $settings = [];
		public function prepare( string $sql, ...$args ): string { return (string) $args[0]; }
		public function get_var( string $key ): ?string { return '' === ( $this->settings[ $key ] ?? '' ) ? null : $this->settings[ $key ]; }
	};

	$root = isset( $argv[1] ) && is_dir( $argv[1] ) ? rtrim( $argv[1], '/\\' ) : dirname( __DIR__, 2 );
	require $root . '/src/Shipping/Newebpay/YSNewebpayShipping.php';
	$pass = 0;
	$fail = 0;
	$check = static function ( string $name, bool $ok, $actual = null ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok ? '' : ' ' . json_encode( $actual ) ) . "\n";
	};

	$matrix = [];
	foreach ( [ '711B2C', '711C2C', 'FamilyC2C', 'HilifeC2C', 'OkC2C' ] as $suffix ) {
		require $root . '/src/Shipping/Newebpay/YSNewebpayShipping' . $suffix . '.php';
		$class  = '\\YangSheep\\YSCartNewebpay\\Shipping\\Newebpay\\YSNewebpayShipping' . $suffix;
		$method = new $class();
		$key    = 'shipping_' . $method->get_id() . '_base_fee';
		foreach ( [ '沒存過' => [ null, 60.0 ], '空白' => [ '', 60.0 ], '0' => [ '0', 0.0 ], '85' => [ '85', 85.0 ] ] as $state => [ $stored, $charged ] ) {
			$GLOBALS['wpdb']->settings = null === $stored ? [] : [ $key => $stored ];
			$cost = $method->calculate_cost( [ [ 'line_total' => 500 ] ] );
			// 核心那一格：存過就顯示存的，沒存過或空白時問 default_base_fee()，外掛沒有這個方法就顯示 0。
			$shown = '' !== (string) $stored ? (float) $stored : ( method_exists( $method, 'default_base_fee' ) ? $method->default_base_fee() : 0.0 );
			$matrix[ $suffix ][ $state ] = $cost;
			$check( "{$suffix} {$state}：實收不變", $charged === $cost, $cost );
			$check( "{$suffix} {$state}：畫面等於實收", $shown === $cost, [ $shown, $cost ] );
		}
	}
	echo 'MATRIX ' . json_encode( $matrix, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ) . "\n";
	echo "RESULT PASS=$pass FAIL=$fail\n";
	exit( $fail ? 1 : 0 );
}
