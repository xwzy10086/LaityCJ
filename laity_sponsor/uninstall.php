<?php
!defined('DEBUG') AND exit('Access Denied.');
// 卸载：删除插件自有表与设置（含旧金币版 records/manual 表）。
// 注意：支出、捐助记录与审计日志将随之删除，卸载前请自行备份数据库。
global $db;
$laity_sponsor_tablepre = isset($db->tablepre) ? $db->tablepre : '';
foreach (array('laity_sponsor_logs', 'laity_sponsor_donations', 'laity_sponsor_expenses',
	'laity_sponsor_manual', 'laity_sponsor_records') as $laity_sponsor_table) {
	try { db_exec("DROP TABLE IF EXISTS `{$laity_sponsor_tablepre}{$laity_sponsor_table}`"); }
	catch (Throwable $laity_sponsor_e) { /* 卸载失败不阻塞 */ }
}
try {
	if (function_exists('setting_delete')) setting_delete('laity_sponsor');
} catch (Throwable $laity_sponsor_e) { /* 同上 */ }
// 清理上传的微信收款码目录 upload/laity_sponsor/（防御式，失败不阻塞卸载）
try {
	global $conf;
	$laity_sponsor_up = !empty($conf['upload_path']) ? $conf['upload_path'] : './upload/';
	if (!preg_match('#^([a-zA-Z]:[\\\\/]|/)#', $laity_sponsor_up)) {
		$laity_sponsor_up = APP_PATH . ltrim(preg_replace('#^\./#', '', $laity_sponsor_up), '/');
	}
	$laity_sponsor_dir = rtrim($laity_sponsor_up, '/') . '/laity_sponsor/';
	if (is_dir($laity_sponsor_dir)) {
		// 支付截图子目录 proof/ 一并清理
		$laity_sponsor_proof_dir = $laity_sponsor_dir . 'proof/';
		if (is_dir($laity_sponsor_proof_dir)) {
			foreach ((array)glob($laity_sponsor_proof_dir . '*') as $laity_sponsor_f) {
				if (is_file($laity_sponsor_f)) @unlink($laity_sponsor_f);
			}
			@rmdir($laity_sponsor_proof_dir);
		}
		foreach ((array)glob($laity_sponsor_dir . '*') as $laity_sponsor_f) {
			if (is_file($laity_sponsor_f)) @unlink($laity_sponsor_f);
		}
		@rmdir($laity_sponsor_dir);
	}
} catch (Throwable $laity_sponsor_e) { /* 同上 */ }
