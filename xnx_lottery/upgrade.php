<?php
!defined('DEBUG') AND exit('Access Denied');
global $db;

// 幂等升级：补表/补列/补索引/清死设置/修复卡死状态，每步独立容错
$xnx_steps = array();

// 缺表补建（与 install 同结构）
$xnx_steps[] = function() use ($db) {
    db_exec("CREATE TABLE IF NOT EXISTS {$db->tablepre}xnx_lottery_activity (
        id int unsigned NOT NULL AUTO_INCREMENT, tid int unsigned NOT NULL DEFAULT 0,
        uid int unsigned NOT NULL DEFAULT 0, prizes text NOT NULL,
        winner_count int unsigned NOT NULL DEFAULT 1, draw_mode tinyint unsigned NOT NULL DEFAULT 0,
        draw_time int unsigned NOT NULL DEFAULT 0, status tinyint unsigned NOT NULL DEFAULT 0,
        join_mode tinyint unsigned NOT NULL DEFAULT 0, join_credits_type varchar(20) NOT NULL DEFAULT '',
        join_credits_amount int unsigned NOT NULL DEFAULT 0, allow_groups text NOT NULL,
        exclude_author tinyint unsigned NOT NULL DEFAULT 0, participants_count int unsigned NOT NULL DEFAULT 0,
        create_time int unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY (id), KEY tid (tid), KEY uid (uid), KEY status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    db_exec("CREATE TABLE IF NOT EXISTS {$db->tablepre}xnx_lottery_participant (
        id int unsigned NOT NULL AUTO_INCREMENT, activity_id int unsigned NOT NULL DEFAULT 0,
        uid int unsigned NOT NULL DEFAULT 0, pid int unsigned NOT NULL DEFAULT 0,
        join_time int unsigned NOT NULL DEFAULT 0, is_winner tinyint unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY (id), UNIQUE KEY uk_activity_uid (activity_id, uid),
        KEY activity_id (activity_id), KEY uid (uid)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    db_exec("CREATE TABLE IF NOT EXISTS {$db->tablepre}xnx_lottery_winner (
        id int unsigned NOT NULL AUTO_INCREMENT, activity_id int unsigned NOT NULL DEFAULT 0,
        uid int unsigned NOT NULL DEFAULT 0, prize_type varchar(20) NOT NULL DEFAULT '',
        prize_data text NOT NULL, prize_time int unsigned NOT NULL DEFAULT 0,
        source varchar(20) NOT NULL DEFAULT 'thread',
        grant_status tinyint unsigned NOT NULL DEFAULT 1,
        grant_status_text varchar(100) NOT NULL DEFAULT '',
        PRIMARY KEY (id), KEY activity_id (activity_id), KEY uid (uid), KEY source (source)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
// 补列
$xnx_steps[] = function() use ($db) {
    $cols = db_sql_find("SHOW COLUMNS FROM {$db->tablepre}xnx_lottery_winner");
    $names = array();
    if ($cols) foreach ($cols as $c) $names[$c['Field']] = 1;
    if (!isset($names['grant_status'])) {
        db_exec("ALTER TABLE {$db->tablepre}xnx_lottery_winner ADD COLUMN grant_status tinyint unsigned NOT NULL DEFAULT 1");
    }
    if (!isset($names['grant_status_text'])) {
        db_exec("ALTER TABLE {$db->tablepre}xnx_lottery_winner ADD COLUMN grant_status_text varchar(100) NOT NULL DEFAULT ''");
    }
    $cols = db_sql_find("SHOW COLUMNS FROM {$db->tablepre}xnx_lottery_participant");
    $names = array();
    if ($cols) foreach ($cols as $c) $names[$c['Field']] = 1;
    if (!isset($names['pid'])) {
        db_exec("ALTER TABLE {$db->tablepre}xnx_lottery_participant ADD COLUMN pid int unsigned NOT NULL DEFAULT 0");
    }
};
// 参与唯一索引（先去重）
$xnx_steps[] = function() use ($db) {
    $idx = db_sql_find("SHOW INDEX FROM {$db->tablepre}xnx_lottery_participant WHERE Key_name='uk_activity_uid'");
    if (empty($idx)) {
        db_exec("DELETE p1 FROM {$db->tablepre}xnx_lottery_participant p1
            INNER JOIN {$db->tablepre}xnx_lottery_participant p2
            ON p1.activity_id=p2.activity_id AND p1.uid=p2.uid AND p1.id>p2.id");
        db_exec("ALTER TABLE {$db->tablepre}xnx_lottery_participant ADD UNIQUE KEY uk_activity_uid (activity_id, uid)");
    }
};
// 旧版开奖后停在 status=1：已有中奖记录的落到已结束
$xnx_steps[] = function() use ($db) {
    db_exec("UPDATE {$db->tablepre}xnx_lottery_activity a SET a.status=2
        WHERE a.status=1 AND EXISTS (
            SELECT 1 FROM {$db->tablepre}xnx_lottery_winner w
            WHERE w.activity_id=a.id AND w.source='thread')");
};
// 清已移除功能的死设置（数据表保留不动，卸载时才删）
$xnx_steps[] = function() {
    $s = setting_get('xnx_lottery');
    if (is_array($s)) {
        unset($s['enabled_sidebar'], $s['sidebar_daily_limit'], $s['winners_show_sources'], $s['join_credits_max']);
        setting_set('xnx_lottery', $s);
    }
};
foreach ($xnx_steps as $step) {
    try { $step(); } catch (Exception $e) { error_log('xnx_lottery upgrade step failed: ' . $e->getMessage()); }
}
if (function_exists('plugin_clear_tmp_dir')) plugin_clear_tmp_dir();
