<?php
!defined('DEBUG') AND exit('Forbidden');
global $db, $conf;
try {

// 1.1 升级：确保 mood 字段存在（已有表不会有这个字段）
// 幂等：用 SHOW COLUMNS LIKE 检查字段是否存在，避免重复 ALTER TABLE 报错
$col = db_sql_find_one("SHOW COLUMNS FROM {$db->tablepre}xnx_checkin_log LIKE 'mood'");
if (empty($col)) {
    db_exec("ALTER TABLE {$db->tablepre}xnx_checkin_log ADD COLUMN `mood` VARCHAR(20) NOT NULL DEFAULT '' COMMENT '签到心情' AFTER `top3_rank`");
}

// 1.2 升级：确保 ip 字段存在
$col = db_sql_find_one("SHOW COLUMNS FROM {$db->tablepre}xnx_checkin_log LIKE 'ip'");
if (empty($col)) {
    db_exec("ALTER TABLE {$db->tablepre}xnx_checkin_log ADD COLUMN `ip` INT(11) UNSIGNED NOT NULL DEFAULT 0 COMMENT '签到IP' AFTER `mood`");
}

// 1.3 升级：修复索引（老表可能缺少索引导致查询极慢）
// 幂等：先查询现有索引，只 ADD 缺失的索引
$required_indexes = array(
    'uid_date' => 'UNIQUE KEY `uid_date` (uid, checkin_date)',
    'checkin_date' => 'KEY `checkin_date` (checkin_date)',
    'uid' => 'KEY `uid` (uid)',
    'total_days' => 'KEY `total_days` (total_days DESC)',
    'continuous_days' => 'KEY `continuous_days` (continuous_days DESC)',
);

$existing_indexes = array();
$idx_rows = db_sql_find("SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$db->tablepre}xnx_checkin_log' GROUP BY INDEX_NAME");
if (!empty($idx_rows)) {
    foreach ($idx_rows as $row) {
        $existing_indexes[array_values($row)[0]] = 1;
    }
}

foreach ($required_indexes as $idx_name => $idx_def) {
    if (!isset($existing_indexes[$idx_name])) {
        db_exec("ALTER TABLE {$db->tablepre}xnx_checkin_log ADD {$idx_def}");
    }
}

} catch (Throwable $e) {
    error_log('[xnx_checkin] upgrade: ' . $e->getMessage());
}
