<?php
!defined('DEBUG') AND exit('Access Denied.');
// 幂等升级（全防御）：复用 install 的建表 IF NOT EXISTS + 补缺失设置键。
try {
	include _include(APP_PATH.'plugin/laity_sponsor/install.php');
} catch (Throwable $laity_sponsor_e) {
	if (function_exists('xn_log')) xn_log('laity_sponsor upgrade error: ' . $laity_sponsor_e->getMessage(), 'plugin_upgrade_error');
}
