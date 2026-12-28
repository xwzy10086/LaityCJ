<?php
!defined('DEBUG') AND exit('Access Denied');
global $db;
// 卸载删全部插件表（含已移除功能的旧表）与设置；每步容错
foreach (array('xnx_lottery_activity', 'xnx_lottery_participant', 'xnx_lottery_winner',
               'xnx_lottery_sidebar_prize', 'xnx_lottery_sidebar_log') as $t) {
    try { db_exec("DROP TABLE IF EXISTS {$db->tablepre}{$t}"); }
    catch (Exception $e) { error_log('xnx_lottery uninstall failed: ' . $e->getMessage()); }
}
try { setting_delete('xnx_lottery'); } catch (Exception $e) {}
// 清理奖品图上传目录
try {
    global $conf;
    $dir = $conf['upload_path'] . 'xnx_lottery/';
    if (is_dir($dir)) {
        foreach (glob($dir . '*') as $f) { if (is_file($f)) @unlink($f); }
        @rmdir($dir);
    }
} catch (Exception $e) {}
