<?php
// 更新外掛時整個資料夾一次換掉，但 OPcache 最多兩秒後才逐檔換新：那兩秒裡，內附更新元件可能是舊的主檔（2.0.8）配新的類別檔。
// 2.0.8 的主檔在「YS 外掛」選單的類別不存在時載入 YSToolboxBrandingCompatibility.php，當場呼叫 register()，不知道後來才有的
// YSToolboxLabelPass。這裡照它的寫法載入，確認不會是找不到類別的致命錯誤，選單名稱照樣校正。
// 另一個程序確認連 YSToolboxLabelPass.php 都不在時也只是不校正名稱。

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['added'] = [];
function add_action( string $hook, $callback, int $priority = 10 ): void {
    $GLOBALS['added'][] = [ $hook, $callback, $priority ];
}
function esc_html__( string $text, string $domain = '' ): string {
    return $text;
}
function expect_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
    }
}

$alone = $argv[1] ?? '';
$folder = $alone !== '' ? $alone : dirname( __DIR__ ) . '/vendor/yangsheep/ys-plugin-hub-client/src/Admin';

// 2.0.8 的主檔：
if ( ! class_exists( '\YangSheep\PluginHubClient\Admin\YSToolboxBrandingCompatibility', false ) ) {
    require_once $folder . '/YSToolboxBrandingCompatibility.php';
}
\YangSheep\PluginHubClient\Admin\YSToolboxBrandingCompatibility::register();

$menu = [ 5 => [ 'YS Plugin <span class="update-plugins count-2">2</span>', 'manage_options', 'ys-toolbox', 'YS Plugin' ], 6 => [ 'Other', 'read', 'other', 'Other' ] ];
\YangSheep\PluginHubClient\Admin\YSToolboxBrandingCompatibility::normalize_label();

if ( $alone !== '' ) {
    expect_same( [ [], 'YS Plugin' ], [ $GLOBALS['added'], $menu[5][3] ], 'Without the class that sets the name, the menu keeps the old one' );
    echo "ok\n";
    exit;
}
expect_same( [ [ 'admin_menu', [ 'YangSheep\PluginHubClient\Admin\YSToolboxLabelPass', 'apply' ], PHP_INT_MAX ] ], $GLOBALS['added'], 'The old loader registers the pass that sets the name' );
expect_same( [ 'YS 工具箱 <span class="update-plugins count-2">2</span>', 'YS 工具箱', 'Other' ], [ $menu[5][0], $menu[5][3], $menu[6][0] ], 'The name of the menu is set' );

$copy = sys_get_temp_dir() . '/ys-cache-hub-client-' . bin2hex( random_bytes( 6 ) );
mkdir( $copy );
copy( $folder . '/YSToolboxBrandingCompatibility.php', $copy . '/YSToolboxBrandingCompatibility.php' );
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $copy ) . ' 2>&1', $output, $code );
unlink( $copy . '/YSToolboxBrandingCompatibility.php' );
rmdir( $copy );
expect_same( [ 0, 'ok' ], [ $code, end( $output ) ], 'The file on its own: ' . implode( "\n", $output ) );

echo "Hub client mixed file checks passed.\n";
