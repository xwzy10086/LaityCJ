<?php
!defined('DEBUG') AND exit('Access Denied.');
// 卸载：删除插件自有表与设置。送礼扣款/到账流水在系统 credits_log 中，不触碰。
// 注意：礼物、送礼记录、排行榜与审计日志将随之删除，卸载前请自行备份数据库。
global $db;
$laity_gift_tablepre = isset($db->tablepre) ? $db->tablepre : '';
foreach (array('laity_gift_logs', 'laity_gift_orders', 'laity_gift_items') as $laity_gift_table) {
	try { db_exec("DROP TABLE IF EXISTS `{$laity_gift_tablepre}{$laity_gift_table}`"); }
	catch (Throwable $laity_gift_e) { /* 卸载失败不阻塞 */ }
}
try {
	if (function_exists('setting_delete')) {
		setting_delete('laity_gift');
		$laity_gift_discover = setting_get('plugin_discover_items');
		if (is_array($laity_gift_discover) && isset($laity_gift_discover['laity_gift'])) {
			unset($laity_gift_discover['laity_gift']);
			setting_set('plugin_discover_items', $laity_gift_discover);
		}
	}
} catch (Throwable $laity_gift_e) { /* 同上 */ }
