<?php
!defined('DEBUG') AND exit('Forbidden');
$tablepre = $db->tablepre;

// 删除签到日志表
$sql = "DROP TABLE IF EXISTS `" . $tablepre . "xnx_checkin_log`";
db_exec($sql);

// 删除插件配置
setting_delete('xnx_checkin');
?>
