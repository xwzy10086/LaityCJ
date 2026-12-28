<?php
!defined('DEBUG') AND exit('Access Denied.');
// 卸载删除日志表（卸载前请自行备份）
try {
	global $db;
	$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
	if(function_exists('db_exec')) db_exec("DROP TABLE IF EXISTS `{$pre}Updated`");
} catch(Throwable $e) {}
