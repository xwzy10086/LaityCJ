<?php
!defined('DEBUG') AND exit('Access Denied');
global $db;

// 每步独立容错，任一步失败不回滚整个安装；重复执行幂等
$xnx_lottery_tables = array(
    "CREATE TABLE IF NOT EXISTS {$db->tablepre}xnx_lottery_activity (
        id int unsigned NOT NULL AUTO_INCREMENT,
        tid int unsigned NOT NULL DEFAULT 0,
        uid int unsigned NOT NULL DEFAULT 0,
        prizes text NOT NULL,
        winner_count int unsigned NOT NULL DEFAULT 1,
        draw_mode tinyint unsigned NOT NULL DEFAULT 0,
        draw_time int unsigned NOT NULL DEFAULT 0,
        status tinyint unsigned NOT NULL DEFAULT 0,
        join_mode tinyint unsigned NOT NULL DEFAULT 0,
        join_credits_type varchar(20) NOT NULL DEFAULT '',
        join_credits_amount int unsigned NOT NULL DEFAULT 0,
        allow_groups text NOT NULL,
        exclude_author tinyint unsigned NOT NULL DEFAULT 0,
        participants_count int unsigned NOT NULL DEFAULT 0,
        create_time int unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY (id), KEY tid (tid), KEY uid (uid), KEY status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS {$db->tablepre}xnx_lottery_participant (
        id int unsigned NOT NULL AUTO_INCREMENT,
        activity_id int unsigned NOT NULL DEFAULT 0,
        uid int unsigned NOT NULL DEFAULT 0,
        pid int unsigned NOT NULL DEFAULT 0,
        join_time int unsigned NOT NULL DEFAULT 0,
        is_winner tinyint unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY (id), UNIQUE KEY uk_activity_uid (activity_id, uid),
        KEY activity_id (activity_id), KEY uid (uid)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS {$db->tablepre}xnx_lottery_winner (
        id int unsigned NOT NULL AUTO_INCREMENT,
        activity_id int unsigned NOT NULL DEFAULT 0,
        uid int unsigned NOT NULL DEFAULT 0,
        prize_type varchar(20) NOT NULL DEFAULT '',
        prize_data text NOT NULL,
        prize_time int unsigned NOT NULL DEFAULT 0,
        source varchar(20) NOT NULL DEFAULT 'thread',
        grant_status tinyint unsigned NOT NULL DEFAULT 1,
        grant_status_text varchar(100) NOT NULL DEFAULT '',
        PRIMARY KEY (id), KEY activity_id (activity_id), KEY uid (uid), KEY source (source)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
);
foreach ($xnx_lottery_tables as $sql) {
    try { db_exec($sql); } catch (Exception $e) { error_log('xnx_lottery install table failed: ' . $e->getMessage()); }
}

// 已有设置不覆盖（重装/升级保留站长配置），只补缺失项并清掉已移除功能的死设置
try {
    $defaults = array(
        'enabled_thread' => 1,
        'allow_groups' => array(1, 2, 3),
        'allow_forums' => array(),
        'notify_on_win' => 1,
        'prize_credits_types' => array('credits', 'golds', 'rmbs'),
        'prize_credits_min' => 1,
        'prize_credits_max' => 1000,
        'winner_count_min' => 1,
        'winner_count_max' => 100,
    );
    $old = setting_get('xnx_lottery');
    if (is_array($old) && !empty($old)) {
        unset($old['enabled_sidebar'], $old['sidebar_daily_limit'], $old['winners_show_sources'], $old['join_credits_max']);
        $defaults = array_merge($defaults, $old);
    }
    setting_set('xnx_lottery', $defaults);
} catch (Exception $e) {
    error_log('xnx_lottery install setting failed: ' . $e->getMessage());
}
