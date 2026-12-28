<?php
!defined('DEBUG') AND exit('Forbidden');
try {
	if (!class_exists('AxNoticeSxService', false) || !method_exists('AxNoticeSxService', 'ensureTable')) {
		// 旧类已加载时不调用新方法，内联建表
		global $db;
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		try { db_exec("CREATE TABLE IF NOT EXISTS `{$pre}notice_freetimes` (`id` int(11) unsigned NOT NULL AUTO_INCREMENT,`uid` int(11) unsigned NOT NULL DEFAULT '0',`free_times` int(11) NOT NULL DEFAULT '0',`credit` int(11) NOT NULL DEFAULT '0',`day` int(11) NOT NULL DEFAULT '0',PRIMARY KEY (`id`),UNIQUE KEY `uid` (`uid`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}
		try {
			$cols = db_sql_find_prepared("SHOW COLUMNS FROM `{$pre}notice_freetimes` LIKE 'day'", array());
			if (!$cols) db_exec("ALTER TABLE `{$pre}notice_freetimes` ADD COLUMN `day` int(11) NOT NULL DEFAULT '0'");
		} catch (Throwable $e) {}
	} else {
		AxNoticeSxService::ensureTable();
	}
} catch (Throwable $e) {}
