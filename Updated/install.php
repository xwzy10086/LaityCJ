<?php
!defined('DEBUG') AND exit('Access Denied.');
// 建表：表名保持原版 Updated 大小写，与旧站已有表兼容，旧数据不丢
try {
	global $db;
	$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
	if(function_exists('db_exec')) {
		db_exec("CREATE TABLE IF NOT EXISTS `{$pre}Updated` (`id` int(11) unsigned NOT NULL AUTO_INCREMENT, `text` varchar(255) NOT NULL DEFAULT '', `create_date` int(11) unsigned NOT NULL DEFAULT '0', PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}
} catch(Throwable $e) {
	if(function_exists('xn_log')) xn_log('Updated install: '.$e->getMessage(), 'plugin_error');
}
// 旧表（MyISAM/utf8）转 utf8mb4，失败不影响使用
try {
	global $db;
	$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
	if(function_exists('db_exec')) {
		db_exec("ALTER TABLE `{$pre}Updated` CONVERT TO CHARACTER SET utf8mb4");
	}
} catch(Throwable $e) {}
