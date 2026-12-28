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
        if (function_exists('xn_log')) xn_log('Laity_zuijia upgrade table failed: ' . $e->getMessage(), 'plugin_upgrade_error');
    }
}

// 补齐/清洗设置，保留管理员已有配置（内联清洗，不调用服务类新方法）
try {
    $ai_br_settings = setting_get('Laity_zuijia');
    if (empty($ai_br_settings) || !is_array($ai_br_settings)) $ai_br_settings = array();
    if (!isset($ai_br_settings['enabled'])) $ai_br_settings['enabled'] = 1;
    $ai_br_settings['enabled'] = !empty($ai_br_settings['enabled']) ? 1 : 0;
    if (!isset($ai_br_settings['reward_type']) || !in_array($ai_br_settings['reward_type'], array('credits', 'golds', 'rmbs'), true)) {
        $ai_br_settings['reward_type'] = 'credits';
    }
    $ai_br_amount = isset($ai_br_settings['reward_amount']) && !is_array($ai_br_settings['reward_amount'])
        ? intval($ai_br_settings['reward_amount']) : 10;
    $ai_br_settings['reward_amount'] = max(0, min(1000000, $ai_br_amount));
    if (!isset($ai_br_settings['allowed_gids']) || !is_array($ai_br_settings['allowed_gids'])) {
        $ai_br_settings['allowed_gids'] = array(1, 2);
    } else {
        $ai_br_gids = array();
        foreach ($ai_br_settings['allowed_gids'] as $ai_br_g) {
            if (is_array($ai_br_g)) continue;
            $ai_br_g = intval($ai_br_g);
            if ($ai_br_g > 0 && $ai_br_g !== 6 && $ai_br_g !== 7) $ai_br_gids[] = $ai_br_g;
        }
        $ai_br_settings['allowed_gids'] = array_values(array_unique($ai_br_gids));
    }
    setting_set('Laity_zuijia', $ai_br_settings);
} catch (Throwable $e) {
    if (function_exists('xn_log')) xn_log('Laity_zuijia upgrade settings failed: ' . $e->getMessage(), 'plugin_upgrade_error');
}
