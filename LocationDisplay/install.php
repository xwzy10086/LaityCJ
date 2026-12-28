<?php
!defined('DEBUG') AND exit('Access Denied.');
// 建属地缓存表（幂等）；旧版加在 post/thread 上的 location_post/location_tr 列不动、数据导入缓存
try {
	global $db;
	$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
	db_exec("CREATE TABLE IF NOT EXISTS `{$pre}locationdisplay_cache` (`ip` int(11) unsigned NOT NULL DEFAULT '0', `location` varchar(64) NOT NULL DEFAULT '', `update_date` int(11) unsigned NOT NULL DEFAULT '0', PRIMARY KEY (`ip`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(Throwable $e) {
	if(function_exists('xn_log')) xn_log('LocationDisplay install: '.$e->getMessage(), 'plugin_error');
}
try {
	if(function_exists('setting_get') && function_exists('setting_set') && !is_array(setting_get('locationdisplay'))) {
		$legacy = setting_get('local_thread_databases_type');
		$source = (is_array($legacy) && isset($legacy['databases_type']) && $legacy['databases_type'] === 'localdb'
			&& is_file(APP_PATH.'plugin/LocationDisplay/ip/qqwry.dat')) ? 'localdb' : 'network';
		setting_set('locationdisplay', array('enable'=>1,'source'=>$source,'show_thread'=>1,'show_post'=>1,'show_profile'=>1,'show_my'=>1));
	}
} catch(Throwable $e) {}
// 导入旧版已解析的属地（列存在才导，失败不影响安装）
foreach(array(array('post','location_post'), array('thread','location_tr')) as $_ld) {
	try {
		global $db;
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		$col = function_exists('db_sql_find_one') ? db_sql_find_one("SHOW COLUMNS FROM `{$pre}{$_ld[0]}` LIKE '{$_ld[1]}'") : NULL;
		if(!empty($col)) {
			db_exec("INSERT IGNORE INTO `{$pre}locationdisplay_cache` (`ip`,`location`,`update_date`) SELECT DISTINCT `userip`, LEFT(`{$_ld[1]}`,64), ".time()." FROM `{$pre}{$_ld[0]}` WHERE `userip` <> 0 AND `{$_ld[1]}` <> '0' AND `{$_ld[1]}` <> '' AND `{$_ld[1]}` <> '未知' AND `{$_ld[1]}` <> '未知属地'");
		}
	} catch(Throwable $e) {}
}
