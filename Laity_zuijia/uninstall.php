<?php
!defined('DEBUG') AND exit('Access Denied');

global $db;

// 全防御：每步独立 try/catch，任一步失败不中断其余清理
foreach (array('ai_br_reward', 'ai_br_mark') as $ai_br_table) {
    try {
        db_exec("DROP TABLE IF EXISTS {$db->tablepre}{$ai_br_table};");
    } catch (Throwable $e) {
        if (function_exists('xn_log')) xn_log('Laity_zuijia uninstall drop failed: ' . $e->getMessage(), 'plugin_uninstall_error');
    }
}
try {
    setting_delete('Laity_zuijia');
} catch (Throwable $e) {
}
try {
    if (!class_exists('CacheHelper', false)) {
        $ai_br_cache_file = APP_PATH . 'lib/CacheHelper.php';
        if (is_file($ai_br_cache_file)) include_once $ai_br_cache_file;
    }
    if (class_exists('CacheHelper', false) && method_exists('CacheHelper', 'pluginDeletePrefix')) {
        CacheHelper::pluginDeletePrefix('Laity_zuijia');
    }
} catch (Throwable $e) {
}
