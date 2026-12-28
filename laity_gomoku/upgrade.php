<?php
!defined('DEBUG') AND exit('Access Denied.');
// 幂等升级：建表 IF NOT EXISTS + 补缺失设置键，已有数据不覆盖
include _include(APP_PATH.'plugin/laity_gomoku/install.php');

// v1.0.2 押注字段：旧表逐列检查补齐（运行时 GomokuService::ensureBetColumns 亦会兜底）
global $db;
$laity_gomoku_pre = $db->tablepre;
$laity_gomoku_bet_cols = array(
	'bet_amount' => "ADD COLUMN `bet_amount` int(11) NOT NULL DEFAULT 0 AFTER `reward_status`",
	'bet_multiplier' => "ADD COLUMN `bet_multiplier` int(11) NOT NULL DEFAULT 0 AFTER `bet_amount`",
	'payout_amount' => "ADD COLUMN `payout_amount` int(11) NOT NULL DEFAULT 0 AFTER `bet_multiplier`",
	'bet_status' => "ADD COLUMN `bet_status` tinyint(3) unsigned NOT NULL DEFAULT 0 AFTER `payout_amount`",
	'payout_status' => "ADD COLUMN `payout_status` tinyint(3) unsigned NOT NULL DEFAULT 0 AFTER `bet_status`, ADD KEY `payout_status` (`payout_status`)",
	'bet_request_id' => "ADD COLUMN `bet_request_id` varchar(64) DEFAULT NULL AFTER `payout_status`, ADD UNIQUE KEY `uid_bet_request` (`uid`,`bet_request_id`)",
);
foreach ($laity_gomoku_bet_cols as $laity_gomoku_col => $laity_gomoku_ddl) {
	$laity_gomoku_exists = db_sql_find_one_prepared(
		'SHOW COLUMNS FROM ' . $laity_gomoku_pre . 'laity_gomoku_games LIKE ?', array($laity_gomoku_col));
	if (empty($laity_gomoku_exists)) {
		db_exec('ALTER TABLE ' . $laity_gomoku_pre . 'laity_gomoku_games ' . $laity_gomoku_ddl);
	}
}
