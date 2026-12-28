<?php
!defined('DEBUG') AND exit('Access Denied.');
// 幂等升级（全防御）：建表 IF NOT EXISTS + 补缺失设置键 + 首次种子，
// 每步独立兜错只记日志，绝不因迁移小错触发后台上传整包回滚。
try {
	include _include(APP_PATH.'plugin/laity_gift/install.php');
} catch (Throwable $laity_gift_e) {
	if (function_exists('xn_log')) xn_log('laity_gift upgrade error: ' . $laity_gift_e->getMessage(), 'plugin_upgrade_error');
}
