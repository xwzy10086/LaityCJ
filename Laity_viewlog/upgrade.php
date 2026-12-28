<?php
!defined('DEBUG') AND exit('Access Denied.');

// 防御式安装/升级：每步独立容错，重复执行无害；不覆盖 hook 文件
// （旧版 install.php 会把 thread_postlist_before.htm 覆盖成无尺寸约束的
//  avatar-3 旧模板，导致访客头像按原图大小显示——本次已移除该逻辑）。
try {
    $tablepre = $db->tablepre;
    db_exec("CREATE TABLE IF NOT EXISTS {$tablepre}Laity_viewlog (
        uid int(11) unsigned NOT NULL DEFAULT 0,
        username varchar(150) NOT NULL DEFAULT '',
        tid int(11) unsigned NOT NULL DEFAULT 0,
        dateline int(10) unsigned NOT NULL DEFAULT 0,
        KEY uid (uid, tid)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
} catch (Throwable $e) {
    if (function_exists('xn_log')) xn_log('Laity_viewlog upgrade table: ' . $e->getMessage(), 'plugin_error');
}

try {
    // 设置键统一为 Laity_viewlog（下划线）；兼容旧版 setting.php 误写的
    // Laity-viewlog（连字符），已有配置优先保留，不覆盖用户设置。
    $viewlog = setting_get('Laity_viewlog');
    if (empty($viewlog) || !is_array($viewlog)) {
        $old = setting_get('Laity-viewlog');
        $viewlog = (is_array($old) && !empty($old)) ? $old : array('title' => '看过的人', 'maxnum' => 10, 'days' => 0);
        setting_set('Laity_viewlog', $viewlog);
    }
} catch (Throwable $e) {
    if (function_exists('xn_log')) xn_log('Laity_viewlog upgrade setting: ' . $e->getMessage(), 'plugin_error');
}
