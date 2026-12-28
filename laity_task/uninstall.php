<?php
!defined('DEBUG') AND exit('Access Denied.');
// 卸载会删除任务/进度/领取/宝箱/日志表与设置，请先备份数据库（系统积分流水不受影响）
global $db;
$pre = $db->tablepre;
foreach (array('laity_task_defs','laity_task_progress','laity_task_claims','laity_task_events','laity_task_chests','laity_task_logs') as $t) {
	try { db_exec("DROP TABLE IF EXISTS `{$pre}{$t}`"); } catch (Exception $e) { error_log('laity_task uninstall: ' . $e->getMessage()); }
}
try { setting_delete('laity_task'); } catch (Exception $e) {}
