<?php
!defined('DEBUG') AND exit('Access Denied.');
// 全防御安装/升级：每步独立 try/catch 只记日志不中断，避免后台上传升级整包回滚。
// 升级时旧版 SponsorService 可能已加载，这里不调用任何新方法，默认值全部内联。
// v1.1.0 起为真实人民币「项目收支」：新建支出/捐助表（金额存分）；
// 旧金币版 records/manual 表保留不删（数据不丢），manual 站外赞助者一次性迁移为已付款捐助记录
// （idem_key='mig_manual_<id>' 唯一防重复迁移，金额按元×100 转分，站长可在后台核对修正）。

global $db;
$laity_sponsor_tablepre = isset($db->tablepre) ? $db->tablepre : '';

$laity_sponsor_sqls = array(
"CREATE TABLE IF NOT EXISTS `{$laity_sponsor_tablepre}laity_sponsor_expenses` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `category` varchar(60) NOT NULL DEFAULT '',
  `name` varchar(180) NOT NULL DEFAULT '',
  `amount_cents` bigint(20) NOT NULL DEFAULT '0',
  `note` varchar(360) NOT NULL DEFAULT '',
  `spend_date` int(11) unsigned NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `hidden` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `display` (`hidden`,`spend_date`),
  KEY `category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_sponsor_tablepre}laity_sponsor_donations` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `order_no` varchar(40) NOT NULL DEFAULT '',
  `idem_key` char(64) NOT NULL DEFAULT '',
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `nickname` varchar(90) NOT NULL DEFAULT '',
  `amount_cents` bigint(20) NOT NULL DEFAULT '0',
  `message` varchar(300) NOT NULL DEFAULT '',
  `pay_method` varchar(16) NOT NULL DEFAULT 'other',
  `proof_file` varchar(128) NOT NULL DEFAULT '',
  `status` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `hidden` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `source` varchar(16) NOT NULL DEFAULT 'user',
  `paid_date` int(11) unsigned NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_no` (`order_no`),
  UNIQUE KEY `idem_key` (`idem_key`),
  KEY `status_date` (`status`,`create_date`),
  KEY `display` (`hidden`,`status`,`paid_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_sponsor_tablepre}laity_sponsor_logs` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `actor_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `action` varchar(64) NOT NULL DEFAULT '',
  `ref_id` int(11) unsigned NOT NULL DEFAULT '0',
  `amount` bigint(20) NOT NULL DEFAULT '0',
  `detail` varchar(1000) NOT NULL DEFAULT '',
  `ip` int(11) NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `uid_date` (`uid`,`create_date`),
  KEY `action_date` (`action`,`create_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
);
foreach ($laity_sponsor_sqls as $laity_sponsor_sql) {
	try { db_exec($laity_sponsor_sql); }
	catch (Throwable $laity_sponsor_e) {
		if (function_exists('xn_log')) xn_log('laity_sponsor install table error: ' . $laity_sponsor_e->getMessage(), 'plugin_upgrade_error');
	}
}

// 旧日志表 amount 列扩为 bigint（存分），已是 bigint 时重复执行无害
try {
	db_exec("ALTER TABLE `{$laity_sponsor_tablepre}laity_sponsor_logs` MODIFY `amount` bigint(20) NOT NULL DEFAULT '0'");
} catch (Throwable $laity_sponsor_e) {
	if (function_exists('xn_log')) xn_log('laity_sponsor install alter logs error: ' . $laity_sponsor_e->getMessage(), 'plugin_upgrade_error');
}

// v1.3.0 支付截图列：查列存在再加，幂等防御（旧记录 proof_file 为空兼容）
try {
	$laity_sponsor_proof_exists = function_exists('db_check_column_exists')
		&& db_check_column_exists('laity_sponsor_donations', 'proof_file');
	if (!$laity_sponsor_proof_exists) {
		db_exec("ALTER TABLE `{$laity_sponsor_tablepre}laity_sponsor_donations` ADD COLUMN `proof_file` varchar(128) NOT NULL DEFAULT ''");
	}
} catch (Throwable $laity_sponsor_e) {
	if (function_exists('xn_log')) xn_log('laity_sponsor install proof column error: ' . $laity_sponsor_e->getMessage(), 'plugin_upgrade_error');
}

// 旧站外赞助者 -> 捐助记录（已付款），idem 唯一键防重复迁移；旧表保留不删
try {
	$laity_sponsor_manual_exists = false;
	if (function_exists('db_check_table_exists')) {
		$laity_sponsor_manual_exists = db_check_table_exists('laity_sponsor_manual');
	}
	if ($laity_sponsor_manual_exists) {
		db_exec("INSERT IGNORE INTO `{$laity_sponsor_tablepre}laity_sponsor_donations`"
			. " (`order_no`,`idem_key`,`uid`,`nickname`,`amount_cents`,`message`,`pay_method`,"
			. "`status`,`hidden`,`source`,`paid_date`,`create_date`,`update_date`)"
			. " SELECT CONCAT('MIG',`id`), CONCAT('mig_manual_',`id`), 0, `name`,"
			. " `amount`*100, `message`, 'manual', 1, `hidden`, 'migrated',"
			. " `create_date`, `create_date`, `update_date`"
			. " FROM `{$laity_sponsor_tablepre}laity_sponsor_manual`");
	}
} catch (Throwable $laity_sponsor_e) {
	if (function_exists('xn_log')) xn_log('laity_sponsor install migrate manual error: ' . $laity_sponsor_e->getMessage(), 'plugin_upgrade_error');
}

try {
	$laity_sponsor_defaults = array(
		'enabled' => 1, 'title' => '', 'wechat_qr' => '', 'wechat_qr_file' => '',
		'pay_note' => '', 'allow_register' => 1, 'proof_mode' => 'optional', 'message_max' => 60,
		'home_enabled' => 1, 'home_position' => 'top',
		'marquee_enabled' => 1, 'marquee_speed' => 'normal', 'detail_limit' => 50,
	);
	$laity_sponsor_saved = function_exists('setting_get') ? setting_get('laity_sponsor') : null;
	if (function_exists('setting_set')) {
		if (!is_array($laity_sponsor_saved) || empty($laity_sponsor_saved)) {
			setting_set('laity_sponsor', $laity_sponsor_defaults);
		} else {
			// 只保留新版键；enabled/home_enabled/home_position/message_max 沿用旧值
			$laity_sponsor_merged = $laity_sponsor_defaults;
			foreach ($laity_sponsor_defaults as $laity_sponsor_k => $laity_sponsor_v) {
				if (array_key_exists($laity_sponsor_k, $laity_sponsor_saved)) {
					$laity_sponsor_merged[$laity_sponsor_k] = $laity_sponsor_saved[$laity_sponsor_k];
				}
			}
			setting_set('laity_sponsor', $laity_sponsor_merged);
		}
	}
} catch (Throwable $laity_sponsor_e) {
	if (function_exists('xn_log')) xn_log('laity_sponsor install settings error: ' . $laity_sponsor_e->getMessage(), 'plugin_upgrade_error');
}

try {
	if (class_exists('SponsorService', false) && method_exists('SponsorService', 'settings')) SponsorService::settings(true);
} catch (Throwable $laity_sponsor_e) {
	if (function_exists('xn_log')) xn_log('laity_sponsor install cache error: ' . $laity_sponsor_e->getMessage(), 'plugin_upgrade_error');
}
