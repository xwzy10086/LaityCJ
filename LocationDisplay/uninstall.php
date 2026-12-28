<?php
!defined('DEBUG') AND exit('Access Denied.');
// 卸载：删属地缓存表与本插件设置。旧版加在 post/thread 的 location_post/location_tr 列保留不动（不毁数据）
try {
	global $db;
	$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
	db_exec("DROP TABLE IF EXISTS `{$pre}locationdisplay_cache`");
} catch(Throwable $e) {}
try { if(function_exists('setting_delete')) setting_delete('locationdisplay'); } catch(Throwable $e) {}
