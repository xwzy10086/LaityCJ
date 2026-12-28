<?php
!defined('DEBUG') AND exit('Access Denied.');
// 全防御安装：每步独立 try/catch 只记日志不中断，避免后台上传升级时整包回滚。
// 注意：升级时旧版 GiftService 可能已加载在内存，这里不调用任何新方法，
// 设置默认值与礼物种子全部内联，class_exists 守卫 + method_exists 守卫。

global $db;
$laity_gift_tablepre = isset($db->tablepre) ? $db->tablepre : '';

$laity_gift_sqls = array(
"CREATE TABLE IF NOT EXISTS `{$laity_gift_tablepre}laity_gift_items` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(60) NOT NULL DEFAULT '',
  `icon` varchar(32) NOT NULL DEFAULT '',
  `effect` varchar(32) NOT NULL DEFAULT 'flower',
  `price` int(11) NOT NULL DEFAULT '0',
  `enabled` tinyint(1) unsigned NOT NULL DEFAULT '1',
  `sort` int(11) NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `sort` (`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_gift_tablepre}laity_gift_orders` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `order_no` varchar(40) NOT NULL DEFAULT '',
  `idem_key` char(64) NOT NULL DEFAULT '',
  `sender_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `receiver_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `gift_id` int(11) unsigned NOT NULL DEFAULT '0',
  `gift_name` varchar(60) NOT NULL DEFAULT '',
  `gift_icon` varchar(32) NOT NULL DEFAULT '',
  `effect` varchar(32) NOT NULL DEFAULT 'flower',
  `price` int(11) NOT NULL DEFAULT '0',
  `qty` int(11) NOT NULL DEFAULT '1',
  `total` int(11) NOT NULL DEFAULT '0',
  `receiver_amount` int(11) NOT NULL DEFAULT '0',
  `fee_type` varchar(16) NOT NULL DEFAULT 'golds',
  `tid` int(11) unsigned NOT NULL DEFAULT '0',
  `pid` int(11) unsigned NOT NULL DEFAULT '0',
  `message` varchar(300) NOT NULL DEFAULT '',
  `status` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  `update_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_no` (`order_no`),
  UNIQUE KEY `idem_key` (`idem_key`),
  KEY `sender_date` (`sender_uid`,`create_date`),
  KEY `receiver_date` (`receiver_uid`,`create_date`),
  KEY `tid_date` (`tid`,`create_date`),
  KEY `status_date` (`status`,`create_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$laity_gift_tablepre}laity_gift_logs` (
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
foreach ($laity_gift_sqls as $laity_gift_sql) {
	try { db_exec($laity_gift_sql); }
	catch (Throwable $laity_gift_e) {
		if (function_exists('xn_log')) xn_log('laity_gift install table error: ' . $laity_gift_e->getMessage(), 'plugin_upgrade_error');
	}
}

// 默认设置（内联，不依赖 GiftService 方法）：已存在只补缺失键，不覆盖站长配置
try {
	$laity_gift_defaults = array(
		'enabled' => 1,
		'fee_type' => 'golds',
		'receiver_percent' => 100,
		'effect_enabled' => 1,
		'wall_thread' => 1,
		'max_qty' => 1314,
		'daily_max_amount' => 0,
		'daily_max_count' => 0,
		'allowed_gids' => '',
		'message_max' => 60,
		'seeded' => 0,
		'discover_name' => '礼物打赏',
		'discover_icon' => 'ti-gift',
		'discover_rank' => 53,
	);
	$laity_gift_saved = function_exists('setting_get') ? setting_get('laity_gift') : null;
	if (function_exists('setting_set')) {
		if (!is_array($laity_gift_saved) || empty($laity_gift_saved)) {
			setting_set('laity_gift', $laity_gift_defaults);
			$laity_gift_saved = $laity_gift_defaults;
		} else {
			$laity_gift_saved = array_merge($laity_gift_defaults, $laity_gift_saved);
			setting_set('laity_gift', $laity_gift_saved);
		}
	}
	// 礼物种子：仅首次（seeded 标记），管理员删光礼物后不复活
	if (empty($laity_gift_saved['seeded'])) {
		$laity_gift_now = time();
		$laity_gift_seeds = array(
			array('鲜花', '', 'flower', 10, 1),
			array('棒棒糖', '', 'candy', 50, 2),
			array('跑车', '', 'car', 500, 3),
			array('飞机', '', 'plane', 2000, 4),
			array('嘉年华', '', 'carnival', 10000, 5),
		);
		foreach ($laity_gift_seeds as $laity_gift_seed) {
			try {
				db_insert('laity_gift_items', array(
					'name' => $laity_gift_seed[0], 'icon' => $laity_gift_seed[1],
					'effect' => $laity_gift_seed[2], 'price' => $laity_gift_seed[3],
					'enabled' => 1, 'sort' => $laity_gift_seed[4],
					'create_date' => $laity_gift_now, 'update_date' => $laity_gift_now,
				));
			} catch (Throwable $laity_gift_e2) {
				if (function_exists('xn_log')) xn_log('laity_gift seed error: ' . $laity_gift_e2->getMessage(), 'plugin_upgrade_error');
			}
		}
		$laity_gift_saved['seeded'] = 1;
		if (function_exists('setting_set')) setting_set('laity_gift', $laity_gift_saved);
	}
} catch (Throwable $laity_gift_e) {
	if (function_exists('xn_log')) xn_log('laity_gift install settings error: ' . $laity_gift_e->getMessage(), 'plugin_upgrade_error');
}

// 刷新服务缓存（方法存在才调用，旧版类已加载时不报错）
try {
	if (class_exists('GiftService', false) && method_exists('GiftService', 'settings')) GiftService::settings(true);
	if (class_exists('GiftService', false) && method_exists('GiftService', 'gifts')) GiftService::gifts(true, true);
} catch (Throwable $laity_gift_e) {
	if (function_exists('xn_log')) xn_log('laity_gift install cache error: ' . $laity_gift_e->getMessage(), 'plugin_upgrade_error');
}
