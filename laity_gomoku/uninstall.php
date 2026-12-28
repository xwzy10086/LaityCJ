<?php
!defined('DEBUG') AND exit('Access Denied.');
// 卸载：删除插件自有表与设置。金币流水在系统 credits_log 中，不触碰。
// 注意：对局记录/战绩/审计日志将随表删除，卸载前请自行备份。
global $db;
$laity_gomoku_tablepre = $db->tablepre;
$laity_gomoku_tables = array(
	'laity_gomoku_logs', 'laity_gomoku_stats', 'laity_gomoku_games',
);
foreach ($laity_gomoku_tables as $laity_gomoku_table) {
	db_exec("DROP TABLE IF EXISTS `{$laity_gomoku_tablepre}{$laity_gomoku_table}`");
}
if (function_exists('setting_delete')) {
	setting_delete('laity_gomoku');
	$laity_gomoku_discover = setting_get('plugin_discover_items');
	if (is_array($laity_gomoku_discover) && isset($laity_gomoku_discover['laity_gomoku'])) {
		unset($laity_gomoku_discover['laity_gomoku']);
		setting_set('plugin_discover_items', $laity_gomoku_discover);
	}
}
