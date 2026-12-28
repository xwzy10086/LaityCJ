<?php
!defined('DEBUG') AND exit('Access Denied.');
// 卸载：删除 user_vip / 订单 / 日志表与设置。会员数据将随之删除，卸载前请自行备份。
// 会员帖标记表 wiki_viponly_thread 保留不删，重装或改用 wiki_viponly 时标记还在。
global $db;
$wv_pre = $db->tablepre;
foreach (array('wiki_vip_logs','wiki_vip_orders','user_vip') as $wv_table) {
	try { db_exec("DROP TABLE IF EXISTS `{$wv_pre}{$wv_table}`"); } catch (Throwable $wv_e) {}
}
if (function_exists('setting_delete')) {
	setting_delete('wiki_vip');
	$wv_discover = setting_get('plugin_discover_items');
	if (is_array($wv_discover) && isset($wv_discover['wiki_vip'])) {
		unset($wv_discover['wiki_vip']);
		setting_set('plugin_discover_items', $wv_discover);
	}
}
