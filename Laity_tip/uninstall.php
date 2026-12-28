<?php
/**
 * 打赏插件 - 卸载脚本
 * 删表 + 清理设置 + 清理缓存
 * try/catch 包裹，避免单步失败抛 500
 *
 * 不以 <?php exit; 防护——framework 直接 include 进来
 */

!defined('DEBUG') AND exit('Access Denied.');

global $db, $conf;

$table = $db->tablepre . 'laity_tip';

try {
    db_exec("DROP TABLE IF EXISTS $table");
    db_exec("DROP TABLE IF EXISTS " . $db->tablepre . "laity_tip_pending");
} catch (Throwable $e) {
    @error_log('[laity_tip uninstall] drop_table_failed: ' . $e->getMessage());
}

try {
    setting_delete('laity_tip');
} catch (Throwable $e) {
    @error_log('[laity_tip uninstall] setting_delete_failed: ' . $e->getMessage());
}

try {
    if (class_exists('CacheHelper', false)) {
        CacheHelper::pluginDeletePrefix('laity_tip');
    }
} catch (Throwable $e) {
    @error_log('[laity_tip uninstall] cache_clear_failed: ' . $e->getMessage());
}

try {
    if (function_exists('plugin_clear_tmp_dir')) {
        plugin_clear_tmp_dir();
    } elseif (!empty($conf['tmp_path'])) {
        $f = $conf['tmp_path'] . 'model.min.php';
        if (function_exists('xn_unlink')) {
            @xn_unlink($f);
        } elseif (is_file($f)) {
            @unlink($f);
        }
    }
} catch (Throwable $e) {
    @error_log('[laity_tip uninstall] tmp_clear_failed: ' . $e->getMessage());
}
