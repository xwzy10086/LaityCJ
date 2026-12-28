<?php
!defined('DEBUG') AND exit('Access Denied.');

global $db;
$laity_vanity_tablepre = $db->tablepre;

$laity_vanity_sqls = array(
"CREATE TABLE IF NOT EXISTS `{$laity_vanity_tablepre}laity_vanity_numbers` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(32) NOT NULL DEFAULT '',
  `digits` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `rarity` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `pattern` varchar(64) NOT NULL DEFAULT 'normal',
  `pattern_label` varchar(64) NOT NULL DEFAULT '',
  `status` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `prev_status` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `price` int(11) NOT NULL DEFAULT '0',
  `acquired_price` int(11) NOT NULL DEFAULT '0',
  `owner_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `is_worn` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `source` varchar(32) NOT NULL DEFAULT '',
  `acquired_date` int(11) unsigned NOT NULL DEFAULT '0',
  `expire_date` int(11) unsigned NOT NULL DEFAULT '0',
  `reminded_date` int(11) unsigned NOT NULL DEFAULT '0',
  `reserved_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `reserved_until` int(11) unsigned NOT NULL DEFAULT '0',
  `version` int(11) unsigned NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `number` (`number`),
  KEY `status_rarity_price` (`status`,`rarity`,`price`),
  KEY `owner_worn` (`owner_uid`,`status`,`is_worn`),
  KEY `expire_date` (`status`,`expire_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_vanity_tablepre}laity_vanity_orders` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `order_no` varchar(40) NOT NULL DEFAULT '',
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `number_id` int(11) unsigned NOT NULL DEFAULT '0',
  `number` varchar(32) NOT NULL DEFAULT '',
  `type` varchar(32) NOT NULL DEFAULT '',
  `amount` int(11) NOT NULL DEFAULT '0',
  `credits_type` varchar(16) NOT NULL DEFAULT 'credits',
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `idem_key` char(64) NOT NULL DEFAULT '',
  `detail` text,
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_no` (`order_no`),
  UNIQUE KEY `idem_key` (`idem_key`),
  KEY `uid_type_date` (`uid`,`type`,`create_date`),
  KEY `number_id` (`number_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_vanity_tablepre}laity_vanity_draw_logs` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `order_id` int(11) unsigned NOT NULL DEFAULT '0',
  `batch_id` varchar(40) NOT NULL DEFAULT '',
  `number_id` int(11) unsigned NOT NULL DEFAULT '0',
  `number` varchar(32) NOT NULL DEFAULT '',
  `rarity` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `cost` int(11) NOT NULL DEFAULT '0',
  `pity_before` int(11) NOT NULL DEFAULT '0',
  `pity_after` int(11) NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `uid_date` (`uid`,`create_date`),
  KEY `order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_vanity_tablepre}laity_vanity_user_state` (
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `pity_count` int(11) NOT NULL DEFAULT '0',
  `display_mode` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `rank_number_id` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_vanity_tablepre}laity_vanity_auctions` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `number_id` int(11) unsigned NOT NULL DEFAULT '0',
  `number` varchar(32) NOT NULL DEFAULT '',
  `status` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `start_price` int(11) NOT NULL DEFAULT '0',
  `step` int(11) NOT NULL DEFAULT '1',
  `buyout_price` int(11) NOT NULL DEFAULT '0',
  `current_price` int(11) NOT NULL DEFAULT '0',
  `leader_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `seller_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `seller_payout_status` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `starts_date` int(11) unsigned NOT NULL DEFAULT '0',
  `ends_date` int(11) unsigned NOT NULL DEFAULT '0',
  `extend_window` int(11) NOT NULL DEFAULT '300',
  `extend_seconds` int(11) NOT NULL DEFAULT '300',
  `winner_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `settled_date` int(11) unsigned NOT NULL DEFAULT '0',
  `created_by` int(11) unsigned NOT NULL DEFAULT '0',
  `version` int(11) unsigned NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `status_ends` (`status`,`ends_date`),
  KEY `seller_status` (`seller_uid`,`status`),
  KEY `number_id` (`number_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_vanity_tablepre}laity_vanity_bids` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `auction_id` int(11) unsigned NOT NULL DEFAULT '0',
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `amount` int(11) NOT NULL DEFAULT '0',
  `status` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `idem_key` char(64) NOT NULL DEFAULT '',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `idem_key` (`idem_key`),
  KEY `auction_status` (`auction_id`,`status`),
  KEY `uid_date` (`uid`,`create_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_vanity_tablepre}laity_vanity_logs` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `actor_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `action` varchar(64) NOT NULL DEFAULT '',
  `number_id` int(11) unsigned NOT NULL DEFAULT '0',
  `number` varchar(32) NOT NULL DEFAULT '',
  `amount` int(11) NOT NULL DEFAULT '0',
  `detail` varchar(1000) NOT NULL DEFAULT '',
  `ip` int(11) NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `uid_date` (`uid`,`create_date`),
  KEY `action_date` (`action`,`create_date`),
  KEY `number` (`number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_vanity_tablepre}laity_vanity_prize_draws` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `round` int(11) unsigned NOT NULL DEFAULT '1',
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `number` varchar(32) NOT NULL DEFAULT '',
  `is_winner` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `cost` int(11) NOT NULL DEFAULT '0',
  `draw_index` int(11) unsigned NOT NULL DEFAULT '0',
  `is_extra` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `round_uid_draw` (`round`,`uid`,`draw_index`),
  KEY `round_winner` (`round`,`is_winner`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_vanity_tablepre}laity_vanity_prize_rounds` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `round` int(11) unsigned NOT NULL DEFAULT '1',
  `title` varchar(120) NOT NULL DEFAULT '',
  `number` varchar(32) NOT NULL DEFAULT '',
  `number_id` int(11) unsigned NOT NULL DEFAULT '0',
  `enabled` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `start_date` int(11) unsigned NOT NULL DEFAULT '0',
  `end_date` int(11) unsigned NOT NULL DEFAULT '0',
  `chance_bp` int(11) unsigned NOT NULL DEFAULT '100',
  `cost` int(11) NOT NULL DEFAULT '0',
  `winner_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `won_date` int(11) unsigned NOT NULL DEFAULT '0',
  `extra_enabled` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `extra_cost` int(11) NOT NULL DEFAULT '0',
  `extra_max` int(11) unsigned NOT NULL DEFAULT '1',
  `extended_count` int(11) unsigned NOT NULL DEFAULT '0',
  `last_extend_date` int(11) unsigned NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `round` (`round`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
);
// 防御：任一建表失败只记日志不中断。核心上传升级把 upgrade.php 放在 try 内，
// 抛错会整包回滚；且 db_exec 失败返回 FALSE 不抛错，这里再兜 Throwable。
foreach ($laity_vanity_sqls as $laity_vanity_sql) {
	try {
		if (db_exec($laity_vanity_sql) === FALSE && function_exists('xn_log')) {
			xn_log('[laity_vanity] install DDL failed: ' . substr($laity_vanity_sql, 0, 120), 'plugin_upgrade_error');
		}
	} catch (Throwable $laity_vanity_e) {
		if (function_exists('xn_log')) xn_log('[laity_vanity] install DDL exception: ' . $laity_vanity_e->getMessage(), 'plugin_upgrade_error');
	}
}

// 默认设置：已存在则只补缺失键，不覆盖站长配置。
// 全新安装时插件尚未启用、model 未加载，必须自己 include，否则默认设置与种子库存不会执行。
// 注意：上传升级时旧版 VanityService 已在请求开始被核心加载（enabled 插件 model 兜底扫描），
// 类已存在则新版文件不会再 include，调用新版才有的方法会抛 Error 导致整包回滚。
// 因此下面所有方法调用都先 method_exists 守卫，缺失时用内联等价逻辑。
try {
	if (!class_exists('VanityPatternService', false)) {
		include_once APP_PATH . 'plugin/laity_vanity/model/VanityPatternService.php';
	}
	if (!class_exists('VanityService', false)) {
		include_once APP_PATH . 'plugin/laity_vanity/model/VanityService.php';
	}
} catch (Throwable $laity_vanity_e) {
	if (function_exists('xn_log')) xn_log('[laity_vanity] install load model exception: ' . $laity_vanity_e->getMessage(), 'plugin_upgrade_error');
}
// 防御：默认设置/种子失败不致命（运行时 settings() 有默认值兜底，种子可后台补）
try {
	if (class_exists('VanityService', false)) {
		$laity_vanity_saved = setting_get('laity_vanity');
		if (!is_array($laity_vanity_saved) || empty($laity_vanity_saved)) {
			setting_set('laity_vanity', VanityService::defaults());
		} else {
			$laity_vanity_merged = array_merge(VanityService::defaults(), $laity_vanity_saved);
			unset($laity_vanity_merged['uid_badge_enabled'], $laity_vanity_merged['uid_badge_min_rarity']);
			// 旧版类可能没有新方法，内联映射后台默认：旧默认 2（仅UID徽章）->1 佩戴，
			// 只有明确 4 才是不展示；映射成 4 会让跟随默认的佩戴用户徽章全站消失（v1.1.5）
			$laity_vanity_dm = isset($laity_vanity_merged['display_mode_default']) ? intval($laity_vanity_merged['display_mode_default']) : 1;
			$laity_vanity_merged['display_mode_default'] = $laity_vanity_dm === 4 ? 4 : 1;
			setting_set('laity_vanity', $laity_vanity_merged);
		}
		if (method_exists('VanityService', 'settings')) VanityService::settings(true);
		// 首次安装种子库存（商城 + 抽号奖池），已有数据不重复灌入
		if (method_exists('VanityService', 'seedNumbers') && function_exists('db_count')
			&& intval(db_count('laity_vanity_numbers')) === 0) {
			VanityService::seedNumbers();
		}
	}
} catch (Throwable $laity_vanity_e) {
	if (function_exists('xn_log')) xn_log('[laity_vanity] install settings/seed exception: ' . $laity_vanity_e->getMessage(), 'plugin_upgrade_error');
}
