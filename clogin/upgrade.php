<?php
!defined('DEBUG') AND exit('Forbidden');
try {
	if (!class_exists('CloginService', false) || !method_exists('CloginService', 'ensureTable')) {
		global $db;
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		try { db_exec("CREATE TABLE IF NOT EXISTS `{$pre}user_clogin_connect` (`id` int(11) unsigned NOT NULL AUTO_INCREMENT,`uid` int(11) unsigned NOT NULL DEFAULT '0',`type` varchar(20) NOT NULL DEFAULT '',`openid` varchar(190) NOT NULL DEFAULT '',PRIMARY KEY (`id`),UNIQUE KEY `type_openid` (`type`,`openid`),UNIQUE KEY `uid_type` (`uid`,`type`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}
		try { db_exec("ALTER TABLE `{$pre}user_clogin_connect` MODIFY `openid` varchar(190) NOT NULL DEFAULT ''"); } catch (Throwable $e) {}
	} else {
		CloginService::ensureTable();
		if (!setting_get('clogin')) setting_set('clogin', CloginService::settings());
	}
} catch (Throwable $e) {}
