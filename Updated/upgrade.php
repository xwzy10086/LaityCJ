<?php
!defined('DEBUG') AND exit('Access Denied.');
// 升级与安装同一套幂等逻辑：补建表、旧表转 utf8mb4，旧数据保留
try {
	global $db;
	$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
	if(function_exists('db_exec')) {
		db_exec("CREATE TABLE IF NOT EXISTS `{$pre}Updated` (`id` int(11) unsigned NOT NULL AUTO_INCREMENT, `text` varchar(255) NOT NULL DEFAULT '', `create_date` int(11) unsigned NOT NULL DEFAULT '0', PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}
} catch(Throwable $e) {
	if(function_exists('xn_log')) xn_log('Updated upgrade: '.$e->getMessage(), 'plugin_error');
}
try {
	global $db;
	$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
	if(function_exists('db_exec')) {
		db_exec("ALTER TABLE `{$pre}Updated` CONVERT TO CHARACTER SET utf8mb4");
	}
} catch(Throwable $e) {}
