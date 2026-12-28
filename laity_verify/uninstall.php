<?php
!defined('DEBUG') AND exit('Access Denied.');
// 卸载：删除插件自有表与设置。申请费用流水在系统 credits_log 中，不触碰。
// 注意：认证记录/申请/证明图片/审计日志将随之删除，卸载前请自行备份。
global $db;
$laity_verify_tablepre = $db->tablepre;
$laity_verify_tables = array(
	'laity_verify_logs', 'laity_verify_applications',
	'laity_verify_users', 'laity_verify_types',
);
foreach ($laity_verify_tables as $laity_verify_table) {
	db_exec("DROP TABLE IF EXISTS `{$laity_verify_tablepre}{$laity_verify_table}`");
}
if (function_exists('setting_delete')) {
	setting_delete('laity_verify');
	$laity_verify_discover = setting_get('plugin_discover_items');
	if (is_array($laity_verify_discover) && isset($laity_verify_discover['laity_verify'])) {
		unset($laity_verify_discover['laity_verify']);
		setting_set('plugin_discover_items', $laity_verify_discover);
	}
}
// 删除证明图片目录
global $conf;
$laity_verify_proof_dir = rtrim(!empty($conf['upload_path']) ? $conf['upload_path'] : './upload/', '/') . '/laity_verify/';
if (is_dir($laity_verify_proof_dir)) {
	foreach ((array)glob($laity_verify_proof_dir . '*') as $laity_verify_file) {
		if (is_file($laity_verify_file)) @unlink($laity_verify_file);
	}
	@rmdir($laity_verify_proof_dir);
}
