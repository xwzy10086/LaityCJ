<?php
!defined('DEBUG') AND exit('Access Denied.');
// 全防御幂等升级：每步独立 try/catch，失败只记日志不中断、不抛错。
// 核心上传升级把本文件放在 try 内执行，任一 Throwable 都会整包回滚到旧版，
// 因此迁移小错（表/列状态与预期不符、旧版类已加载缺新方法等）绝不能抛出去。
// 运行时代码对旧数据有兼容映射，迁移没跑完也不会影响功能，下次升级会再补。

global $db;
$laity_vanity_pre = (isset($db) && isset($db->tablepre)) ? $db->tablepre : '';

$laity_vanity_log = function ($msg) {
	if (function_exists('xn_log')) {
		try { xn_log('[laity_vanity] upgrade: ' . $msg, 'plugin_upgrade_error'); } catch (Throwable $e) {}
	}
};
// 执行一步 SQL：失败（返回 FALSE 或抛错）只记日志
$laity_vanity_exec = function ($sql, $label) use ($laity_vanity_log) {
	try {
		if (db_exec($sql) === FALSE) $laity_vanity_log($label . ' failed: ' . $sql);
	} catch (Throwable $e) {
		$laity_vanity_log($label . ' exception: ' . $e->getMessage());
	}
};
$laity_vanity_table_exists = function ($table) use ($laity_vanity_pre, $laity_vanity_log) {
	try {
		$rows = db_sql_find_prepared('SHOW TABLES LIKE ?', array($laity_vanity_pre . $table));
		return !empty($rows);
	} catch (Throwable $e) {
		$laity_vanity_log('show tables ' . $table . ' exception: ' . $e->getMessage());
		return false;
	}
};
$laity_vanity_col_exists = function ($table, $col) use ($laity_vanity_pre, $laity_vanity_log) {
	try {
		$rows = db_sql_find_prepared(
			'SHOW COLUMNS FROM `' . $laity_vanity_pre . $table . '` LIKE ?', array($col));
		return !empty($rows);
	} catch (Throwable $e) {
		$laity_vanity_log('show columns ' . $table . '.' . $col . ' exception: ' . $e->getMessage());
		return false;
	}
};
$laity_vanity_index_exists = function ($table, $index) use ($laity_vanity_pre, $laity_vanity_log) {
	try {
		$rows = db_sql_find_prepared(
			'SHOW INDEX FROM `' . $laity_vanity_pre . $table . '` WHERE Key_name = ?', array($index));
		return !empty($rows);
	} catch (Throwable $e) {
		$laity_vanity_log('show index ' . $table . '.' . $index . ' exception: ' . $e->getMessage());
		return false;
	}
};

// 1. 建表 IF NOT EXISTS + 补缺失设置键 + 空库存种子（install.php 内部已全防御）
try {
	include _include(APP_PATH . 'plugin/laity_vanity/install.php');
} catch (Throwable $e) {
	$laity_vanity_log('include install.php exception: ' . $e->getMessage());
}

// 2. 旧版本表结构补列（幂等，先查表/列存在再 ALTER）
if ($laity_vanity_table_exists('laity_vanity_numbers')
	&& !$laity_vanity_col_exists('laity_vanity_numbers', 'acquired_price')) {
	$laity_vanity_exec('ALTER TABLE `' . $laity_vanity_pre . "laity_vanity_numbers` ADD COLUMN `acquired_price` int(11) NOT NULL DEFAULT 0 AFTER `price`", 'add acquired_price');
}

// v1.0.9：用户上架竞拍 seller_uid / 卖家打款状态（列与索引分开补，避免索引已存在整条 ALTER 失败）
if ($laity_vanity_table_exists('laity_vanity_auctions')) {
	if (!$laity_vanity_col_exists('laity_vanity_auctions', 'seller_uid')) {
		$laity_vanity_exec('ALTER TABLE `' . $laity_vanity_pre . "laity_vanity_auctions` ADD COLUMN `seller_uid` int(11) unsigned NOT NULL DEFAULT 0 AFTER `leader_uid`", 'add seller_uid');
	}
	if ($laity_vanity_col_exists('laity_vanity_auctions', 'seller_uid')
		&& !$laity_vanity_index_exists('laity_vanity_auctions', 'seller_status')) {
		$laity_vanity_exec('ALTER TABLE `' . $laity_vanity_pre . 'laity_vanity_auctions` ADD KEY `seller_status` (`seller_uid`,`status`)', 'add seller_status index');
	}
	if (!$laity_vanity_col_exists('laity_vanity_auctions', 'seller_payout_status')) {
		$laity_vanity_exec('ALTER TABLE `' . $laity_vanity_pre . "laity_vanity_auctions` ADD COLUMN `seller_payout_status` tinyint(3) unsigned NOT NULL DEFAULT 0 AFTER `seller_uid`", 'add seller_payout_status');
	}
}

// 3. v1.1.0：展示方式迁移为两项（1 佩戴靓号 / 4 不展示，幂等）
// 旧模式映射：含佩戴(1,3)->1，仅UID徽章或不展示(2,4)->4；0 保持 0（跟随默认）
if ($laity_vanity_table_exists('laity_vanity_user_state')
	&& $laity_vanity_col_exists('laity_vanity_user_state', 'display_mode')) {
	$laity_vanity_exec('UPDATE `' . $laity_vanity_pre . 'laity_vanity_user_state` SET display_mode=1 WHERE display_mode IN (1,3)', 'display_mode to wear');
	$laity_vanity_exec('UPDATE `' . $laity_vanity_pre . 'laity_vanity_user_state` SET display_mode=4 WHERE display_mode IN (2,4)', 'display_mode to hide');
}

// 4. v1.1.0：删除真实 UID 徽章表（不存在也无妨）
$laity_vanity_exec('DROP TABLE IF EXISTS `' . $laity_vanity_pre . 'laity_vanity_uid_badges`', 'drop uid_badges');

// 5. v1.1.0：历史商城购买 acquired_price 为 0（旧闭包缺 $price）按售价回填
if ($laity_vanity_table_exists('laity_vanity_numbers')
	&& $laity_vanity_col_exists('laity_vanity_numbers', 'acquired_price')) {
	$laity_vanity_exec('UPDATE `' . $laity_vanity_pre . "laity_vanity_numbers` SET acquired_price=price WHERE source='shop' AND acquired_price=0 AND price>0 AND status=4", 'backfill acquired_price');
}

// 6. v1.1.4：排行榜自选展示号 rank_number_id（幂等补列）
if ($laity_vanity_table_exists('laity_vanity_user_state')
	&& !$laity_vanity_col_exists('laity_vanity_user_state', 'rank_number_id')) {
	$laity_vanity_exec('ALTER TABLE `' . $laity_vanity_pre . "laity_vanity_user_state` ADD COLUMN `rank_number_id` int(11) unsigned NOT NULL DEFAULT 0 AFTER `display_mode`", 'add rank_number_id');
}

// 7. v1.3.0：自定义大奖抽取参与表（install.php 已含建表，这里再兜底一次，幂等）
$laity_vanity_exec('CREATE TABLE IF NOT EXISTS `' . $laity_vanity_pre . "laity_vanity_prize_draws` (`id` int(11) unsigned NOT NULL AUTO_INCREMENT, `round` int(11) unsigned NOT NULL DEFAULT 1, `uid` int(11) unsigned NOT NULL DEFAULT 0, `number` varchar(32) NOT NULL DEFAULT '', `is_winner` tinyint(1) unsigned NOT NULL DEFAULT 0, `cost` int(11) NOT NULL DEFAULT 0, `create_date` int(11) unsigned NOT NULL DEFAULT 0, PRIMARY KEY (`id`), UNIQUE KEY `round_uid` (`round`,`uid`), KEY `round_winner` (`round`,`is_winner`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", 'create prize_draws');

// 8. v1.4.0：大奖轮次表 + 付费追加列（防御幂等、内联 SQL 不调用新版 model 方法，
// 旧数据由运行时 backfill 把现有设置/参与记录归入对应轮次，不丢数据）
$laity_vanity_exec('CREATE TABLE IF NOT EXISTS `' . $laity_vanity_pre . "laity_vanity_prize_rounds` (`id` int(11) unsigned NOT NULL AUTO_INCREMENT, `round` int(11) unsigned NOT NULL DEFAULT 1, `title` varchar(120) NOT NULL DEFAULT '', `number` varchar(32) NOT NULL DEFAULT '', `number_id` int(11) unsigned NOT NULL DEFAULT 0, `enabled` tinyint(1) unsigned NOT NULL DEFAULT 0, `start_date` int(11) unsigned NOT NULL DEFAULT 0, `end_date` int(11) unsigned NOT NULL DEFAULT 0, `chance_bp` int(11) unsigned NOT NULL DEFAULT 100, `cost` int(11) NOT NULL DEFAULT 0, `winner_uid` int(11) unsigned NOT NULL DEFAULT 0, `won_date` int(11) unsigned NOT NULL DEFAULT 0, `extra_enabled` tinyint(1) unsigned NOT NULL DEFAULT 0, `extra_cost` int(11) NOT NULL DEFAULT 0, `extra_max` int(11) unsigned NOT NULL DEFAULT 1, `extended_count` int(11) unsigned NOT NULL DEFAULT 0, `last_extend_date` int(11) unsigned NOT NULL DEFAULT 0, `create_date` int(11) unsigned NOT NULL DEFAULT 0, `update_date` int(11) unsigned NOT NULL DEFAULT 0, PRIMARY KEY (`id`), UNIQUE KEY `round` (`round`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", 'create prize_rounds');
foreach (array('extra_enabled', 'extra_cost', 'extra_max') as $laity_vanity_col) {
	if ($laity_vanity_table_exists('laity_vanity_prize_rounds')
		&& !$laity_vanity_col_exists('laity_vanity_prize_rounds', $laity_vanity_col)) {
		$laity_vanity_def = $laity_vanity_col === 'extra_max' ? 'int(11) unsigned NOT NULL DEFAULT 1'
			: ($laity_vanity_col === 'extra_cost' ? 'int(11) NOT NULL DEFAULT 0' : 'tinyint(1) unsigned NOT NULL DEFAULT 0');
		$laity_vanity_exec('ALTER TABLE `' . $laity_vanity_pre . 'laity_vanity_prize_rounds` ADD COLUMN `' . $laity_vanity_col . '` ' . $laity_vanity_def, 'add rounds ' . $laity_vanity_col);
	}
}
foreach (array('draw_index', 'is_extra') as $laity_vanity_col) {
	if ($laity_vanity_table_exists('laity_vanity_prize_draws')
		&& !$laity_vanity_col_exists('laity_vanity_prize_draws', $laity_vanity_col)) {
		$laity_vanity_exec('ALTER TABLE `' . $laity_vanity_pre . 'laity_vanity_prize_draws` ADD COLUMN `' . $laity_vanity_col . '` int(11) unsigned NOT NULL DEFAULT 0', 'add draws ' . $laity_vanity_col);
	}
}
if ($laity_vanity_table_exists('laity_vanity_prize_draws')) {
	try {
		$laity_vanity_idx = db_sql_find_prepared('SHOW INDEX FROM `' . $laity_vanity_pre . "laity_vanity_prize_draws` WHERE Key_name = 'round_uid_draw'", array());
		if (empty($laity_vanity_idx)) {
			$laity_vanity_exec('ALTER TABLE `' . $laity_vanity_pre . 'laity_vanity_prize_draws` ADD UNIQUE KEY `round_uid_draw` (`round`,`uid`,`draw_index`)', 'add draws unique');
		}
		$laity_vanity_idx = db_sql_find_prepared('SHOW INDEX FROM `' . $laity_vanity_pre . "laity_vanity_prize_draws` WHERE Key_name = 'round_uid'", array());
		if (!empty($laity_vanity_idx)) {
			$laity_vanity_exec('ALTER TABLE `' . $laity_vanity_pre . 'laity_vanity_prize_draws` DROP INDEX `round_uid`', 'drop draws old unique');
		}
	} catch (Throwable $laity_vanity_e) {
		if (function_exists('xn_log')) xn_log('[laity_vanity] upgrade draws index exception: ' . $laity_vanity_e->getMessage(), 'plugin_upgrade_error');
	}
}
