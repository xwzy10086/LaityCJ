<?php
!defined('DEBUG') AND exit('Access Denied.');
// 防御式安装：只写默认设置，不改用户表自增、不动任何用户。
try {
	$s = setting_get('laity_uidstart');
	if (!is_array($s)) setting_set('laity_uidstart', array('last_target' => 0, 'last_time' => 0));
} catch (Throwable $e) {
	if (function_exists('xn_log')) xn_log('laity_uidstart install: ' . $e->getMessage(), 'plugin_error');
}
