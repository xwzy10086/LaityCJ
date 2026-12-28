<?php
!defined('DEBUG') AND exit('Access Denied.');

global $db;
$laity_verify_tablepre = $db->tablepre;

$laity_verify_sqls = array(
"CREATE TABLE IF NOT EXISTS `{$laity_verify_tablepre}laity_verify_types` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(60) NOT NULL DEFAULT '',
  `icon` varchar(64) NOT NULL DEFAULT 'ti-rosette-discount-check',
  `color` varchar(16) NOT NULL DEFAULT '#1d9bf0',
  `open_apply` tinyint(1) unsigned NOT NULL DEFAULT '1',
  `sort` int(11) NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `sort` (`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_verify_tablepre}laity_verify_users` (
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `type_id` int(11) unsigned NOT NULL DEFAULT '0',
  `title` varchar(90) NOT NULL DEFAULT '',
  `intro` varchar(600) NOT NULL DEFAULT '',
  `status` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `wear_badge` tinyint(1) unsigned NOT NULL DEFAULT '1',
  `wear_avatar` tinyint(1) unsigned DEFAULT NULL,
  `wear_name` tinyint(1) unsigned DEFAULT NULL,
  `source` varchar(16) NOT NULL DEFAULT 'apply',
  `expire_date` int(11) unsigned NOT NULL DEFAULT '0',
  `expire_notified` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `granted_by` int(11) unsigned NOT NULL DEFAULT '0',
  `granted_date` int(11) unsigned NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`uid`),
  KEY `status_type` (`status`,`type_id`),
  KEY `status_expire` (`status`,`expire_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_verify_tablepre}laity_verify_applications` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `type_id` int(11) unsigned NOT NULL DEFAULT '0',
  `kind` varchar(16) NOT NULL DEFAULT 'apply',
  `title` varchar(90) NOT NULL DEFAULT '',
  `intro` varchar(600) NOT NULL DEFAULT '',
  `proof_note` varchar(3000) NOT NULL DEFAULT '',
  `proof_link` varchar(500) NOT NULL DEFAULT '',
  `proof_files` varchar(1000) NOT NULL DEFAULT '[]',
  `status` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `fee` int(11) NOT NULL DEFAULT '0',
  `fee_type` varchar(16) NOT NULL DEFAULT 'golds',
  `fee_status` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `reject_reason` varchar(1500) NOT NULL DEFAULT '',
  `reviewer_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `review_date` int(11) unsigned NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `uid_status` (`uid`,`status`),
  KEY `status_date` (`status`,`create_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_verify_tablepre}laity_verify_logs` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `actor_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `action` varchar(64) NOT NULL DEFAULT '',
  `ref_id` int(11) unsigned NOT NULL DEFAULT '0',
  `amount` int(11) NOT NULL DEFAULT '0',
  `detail` varchar(1000) NOT NULL DEFAULT '',
  `ip` int(11) NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `uid_date` (`uid`,`create_date`),
  KEY `action_date` (`action`,`create_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
);
foreach ($laity_verify_sqls as $laity_verify_sql) {
	try { db_exec($laity_verify_sql); } catch (Throwable $laity_verify_e) {
		error_log('[laity_verify] install DDL failed: ' . $laity_verify_e->getMessage());
	}
}
// 佩戴开关列：旧表逐列补（独立容错不回滚整包）。wear_badge 默认佩戴=1；
 // v1.1.4 wear_avatar/wear_name 可空，NULL 继承 wear_badge，旧用户两开关初始值=原佩戴状态
foreach (array(
	'wear_badge' => "ADD COLUMN `wear_badge` tinyint(1) unsigned NOT NULL DEFAULT '1'",
	'wear_avatar' => "ADD COLUMN `wear_avatar` tinyint(1) unsigned DEFAULT NULL",
	'wear_name' => "ADD COLUMN `wear_name` tinyint(1) unsigned DEFAULT NULL",
) as $laity_verify_col => $laity_verify_ddl) {
	try {
		$laity_verify_has_col = function_exists('db_check_column_exists')
			&& db_check_column_exists('laity_verify_users', $laity_verify_col);
		if (!$laity_verify_has_col) {
			db_exec("ALTER TABLE `{$laity_verify_tablepre}laity_verify_users` " . $laity_verify_ddl);
		}
	} catch (Throwable $laity_verify_e) {
		error_log('[laity_verify] ' . $laity_verify_col . ' column failed: ' . $laity_verify_e->getMessage());
	}
}

// 默认设置：已存在则只补缺失键，不覆盖站长配置
if (class_exists('VerifyService', false)) {
	$laity_verify_saved = setting_get('laity_verify');
	if (!is_array($laity_verify_saved) || empty($laity_verify_saved)) {
		setting_set('laity_verify', VerifyService::defaults());
	} else {
		setting_set('laity_verify', array_merge(VerifyService::defaults(), $laity_verify_saved));
	}
	VerifyService::settings(true);
	VerifyService::ensureTypes();
	VerifyService::types(true);
}
