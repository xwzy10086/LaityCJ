<?php
!defined('DEBUG') AND exit('Access Denied.');
global $db;
$pre = $db->tablepre;
$sqls = array(
"CREATE TABLE IF NOT EXISTS `{$pre}laity_task_defs` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `seed_key` varchar(64) DEFAULT NULL,
  `title` varchar(128) NOT NULL DEFAULT '',
  `descr` varchar(255) NOT NULL DEFAULT '',
  `period` varchar(16) NOT NULL DEFAULT 'daily',
  `action` varchar(16) NOT NULL DEFAULT 'signin',
  `target` int(11) NOT NULL DEFAULT '1',
  `reward` int(11) NOT NULL DEFAULT '0',
  `activity` int(11) NOT NULL DEFAULT '0',
  `icon` varchar(64) NOT NULL DEFAULT 'ti-list-check',
  `sort` int(11) NOT NULL DEFAULT '0',
  `enabled` tinyint(1) unsigned NOT NULL DEFAULT '1',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`), UNIQUE KEY `seed_key` (`seed_key`), KEY `period_sort` (`period`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$pre}laity_task_progress` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `task_id` int(11) unsigned NOT NULL DEFAULT '0',
  `period_key` varchar(16) NOT NULL DEFAULT '',
  `progress` int(11) NOT NULL DEFAULT '0',
  `claimed` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`), UNIQUE KEY `uid_task_period` (`uid`,`task_id`,`period_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$pre}laity_task_claims` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `kind` varchar(16) NOT NULL DEFAULT 'task',
  `ref_id` int(11) unsigned NOT NULL DEFAULT '0',
  `period_key` varchar(16) NOT NULL DEFAULT '',
  `amount` int(11) NOT NULL DEFAULT '0',
  `credits_type` varchar(16) NOT NULL DEFAULT 'golds',
  `status` tinyint(1) unsigned NOT NULL DEFAULT '2',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`), UNIQUE KEY `uid_kind_ref_period` (`uid`,`kind`,`ref_id`,`period_key`), KEY `status_date` (`status`,`create_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$pre}laity_task_events` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `action` varchar(16) NOT NULL DEFAULT '',
  `ref_id` int(11) unsigned NOT NULL DEFAULT '0',
  `period_key` varchar(16) NOT NULL DEFAULT '',
  `state` tinyint(1) unsigned NOT NULL DEFAULT '1',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`), UNIQUE KEY `uid_action_ref_period` (`uid`,`action`,`ref_id`,`period_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$pre}laity_task_chests` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `seed_key` varchar(64) DEFAULT NULL,
  `threshold` int(11) NOT NULL DEFAULT '30',
  `reward` int(11) NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `enabled` tinyint(1) unsigned NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`), UNIQUE KEY `seed_key` (`seed_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$pre}laity_task_logs` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `actor_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `action` varchar(64) NOT NULL DEFAULT '',
  `detail` varchar(1000) NOT NULL DEFAULT '',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`), KEY `uid_date` (`uid`,`create_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
);
foreach ($sqls as $sql) {
	try { db_exec($sql); } catch (Exception $e) { error_log('laity_task install DDL failed: ' . $e->getMessage()); }
}
try {
	$saved = setting_get('laity_task');
	if (!is_array($saved) || empty($saved)) {
		setting_set('laity_task', array('enabled'=>1,'credits_type'=>'golds','discover_name'=>'任务中心','discover_icon'=>'ti-list-check','discover_rank'=>52,'chest_enabled'=>1,'view_interval'=>5,'seeded'=>0));
	}
} catch (Exception $e) { error_log('laity_task install settings: ' . $e->getMessage()); }
