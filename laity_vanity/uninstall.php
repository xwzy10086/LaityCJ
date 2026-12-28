<?php
!defined('DEBUG') AND exit('Access Denied.');
// 卸载：删除插件自有表与设置。积分流水在系统 credits_log 中，不触碰。
// 注意：靓号资产/订单/竞拍记录将随表删除，卸载前请自行备份。
global $db;
$laity_vanity_tablepre = $db->tablepre;
$laity_vanity_tables = array(
	'laity_vanity_prize_draws', 'laity_vanity_prize_rounds', 'laity_vanity_logs', 'laity_vanity_bids', 'laity_vanity_auctions',
	'laity_vanity_uid_badges', 'laity_vanity_user_state', 'laity_vanity_draw_logs',
	'laity_vanity_orders', 'laity_vanity_numbers',
);
foreach ($laity_vanity_tables as $laity_vanity_table) {
	db_exec("DROP TABLE IF EXISTS `{$laity_vanity_tablepre}{$laity_vanity_table}`");
}
if (function_exists('setting_delete')) {
	setting_delete('laity_vanity');
	$laity_vanity_discover = setting_get('plugin_discover_items');
	if (is_array($laity_vanity_discover) && isset($laity_vanity_discover['laity_vanity'])) {
		unset($laity_vanity_discover['laity_vanity']);
		setting_set('plugin_discover_items', $laity_vanity_discover);
	}
}
