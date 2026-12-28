<?php
!defined('DEBUG') AND exit('Access Denied.');

global $db;
$laity_gomoku_tablepre = $db->tablepre;

$laity_gomoku_sqls = array(
"CREATE TABLE IF NOT EXISTS `{$laity_gomoku_tablepre}laity_gomoku_games` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `difficulty` tinyint(3) unsigned NOT NULL DEFAULT '2',
  `player_color` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `status` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `result` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `moves_json` text,
  `move_count` int(11) NOT NULL DEFAULT '0',
  `undo_used` int(11) NOT NULL DEFAULT '0',
  `score` int(11) NOT NULL DEFAULT '0',
  `reward` int(11) NOT NULL DEFAULT '0',
  `reward_status` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `bet_amount` int(11) NOT NULL DEFAULT '0',
  `bet_multiplier` int(11) NOT NULL DEFAULT '0',
  `payout_amount` int(11) NOT NULL DEFAULT '0',
  `bet_status` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `payout_status` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `bet_request_id` varchar(64) DEFAULT NULL,
  `win_line` varchar(255) NOT NULL DEFAULT '',
  `counted` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `version` int(11) unsigned NOT NULL DEFAULT '0',
  `start_date` int(11) unsigned NOT NULL DEFAULT '0',
  `end_date` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `uid_result` (`uid`,`result`),
  KEY `uid_counted_end` (`uid`,`counted`,`end_date`),
  KEY `counted_end` (`counted`,`end_date`),
  KEY `reward_status` (`reward_status`),
  KEY `payout_status` (`payout_status`),
  UNIQUE KEY `uid_bet_request` (`uid`,`bet_request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_gomoku_tablepre}laity_gomoku_stats` (
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `games` int(11) NOT NULL DEFAULT '0',
  `wins` int(11) NOT NULL DEFAULT '0',
  `losses` int(11) NOT NULL DEFAULT '0',
  `draws` int(11) NOT NULL DEFAULT '0',
  `score` int(11) NOT NULL DEFAULT '0',
  `cur_streak` int(11) NOT NULL DEFAULT '0',
  `best_streak` int(11) NOT NULL DEFAULT '0',
  `banned_rank` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `last_play_date` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`uid`),
  KEY `score` (`score`),
  KEY `wins` (`wins`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_gomoku_tablepre}laity_gomoku_logs` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `actor_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `action` varchar(64) NOT NULL DEFAULT '',
  `game_id` int(11) unsigned NOT NULL DEFAULT '0',
  `amount` int(11) NOT NULL DEFAULT '0',
  `detail` varchar(1000) NOT NULL DEFAULT '',
  `ip` int(11) NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `uid_date` (`uid`,`create_date`),
  KEY `action_date` (`action`,`create_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
);
foreach ($laity_gomoku_sqls as $laity_gomoku_sql) {
	db_exec($laity_gomoku_sql);
}

// 默认设置：已存在则只补缺失键，不覆盖站长配置
if (class_exists('GomokuService', false)) {
	$laity_gomoku_saved = setting_get('laity_gomoku');
	if (!is_array($laity_gomoku_saved) || empty($laity_gomoku_saved)) {
		setting_set('laity_gomoku', GomokuService::defaults());
	} else {
		setting_set('laity_gomoku', array_merge(GomokuService::defaults(), $laity_gomoku_saved));
	}
	GomokuService::settings(true);
}
