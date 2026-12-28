<?php
!defined('DEBUG') AND exit('Access Denied');

global $db;

// 全防御：每步独立 try/catch，失败只记日志不回滚整包；不调用新版类方法（旧类可能已加载）
$ai_br_tables = array(
    "CREATE TABLE IF NOT EXISTS {$db->tablepre}ai_br_mark (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `tid` int(11) unsigned NOT NULL DEFAULT '0',
  `pid` int(11) unsigned NOT NULL DEFAULT '0',
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `created` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `tid` (`tid`),
  KEY `pid` (`pid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
    "CREATE TABLE IF NOT EXISTS {$db->tablepre}ai_br_reward (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `tid` int(11) unsigned NOT NULL DEFAULT '0',
  `pid` int(11) unsigned NOT NULL DEFAULT '0',
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `type` varchar(20) NOT NULL DEFAULT 'credits',
  `amount` int(11) unsigned NOT NULL DEFAULT '0',
  `created` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `tid_pid` (`tid`,`pid`),
  KEY `uid` (`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
);
foreach ($ai_br_tables as $ai_br_sql) {
    try {
        db_exec($ai_br_sql);
    } catch (Throwable $e) {
        if (function_exists('xn_log')) xn_log('Laity_zuijia install table failed: ' . $e->getMessage(), 'plugin_install_error');
    }
}

// 默认设置：已有设置不覆盖（重装/覆盖安装保留管理员配置）
try {
    $ai_br_existing = setting_get('Laity_zuijia');
    if (empty($ai_br_existing) || !is_array($ai_br_existing)) {
        setting_set('Laity_zuijia', array(
            'enabled' => 1,
            'reward_type' => 'credits',
            'reward_amount' => 10,
            'allowed_gids' => array(1, 2),
        ));
    }
} catch (Throwable $e) {
    if (function_exists('xn_log')) xn_log('Laity_zuijia install settings failed: ' . $e->getMessage(), 'plugin_install_error');
}
