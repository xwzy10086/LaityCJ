<?php
!defined('DEBUG') AND exit('Access Denied.');
global $db;
$wv_pre = $db->tablepre;
$wv_sqls = array(
// 保留原表名 user_vip 与原字段，老站数据直接兼容；新增 last_grow_date
"CREATE TABLE IF NOT EXISTS `{$wv_pre}user_vip` (
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `grow` int(11) NOT NULL DEFAULT '0',
  `end` int(11) unsigned NOT NULL DEFAULT '0',
  `level` int(11) NOT NULL DEFAULT '1',
  `last_grow_date` int(11) unsigned NOT NULL DEFAULT '0',
  `first_open_at` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`uid`),
  KEY `end` (`end`),
  KEY `first_open_at` (`first_open_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$wv_pre}wiki_vip_orders` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `idem` varchar(64) NOT NULL DEFAULT '',
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `type` varchar(20) NOT NULL DEFAULT '',
  `num` int(11) NOT NULL DEFAULT '1',
  `fee` int(11) NOT NULL DEFAULT '0',
  `fee_type` tinyint(1) NOT NULL DEFAULT '2',
  `days` int(11) NOT NULL DEFAULT '0',
  `gift_days` int(11) NOT NULL DEFAULT '0',
  `grow` int(11) NOT NULL DEFAULT '0',
  `status` tinyint(1) NOT NULL DEFAULT '0',
  `end_after` int(11) unsigned NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `idem` (`idem`),
  KEY `uid` (`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
"CREATE TABLE IF NOT EXISTS `{$wv_pre}wiki_vip_logs` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `actor_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `kind` varchar(20) NOT NULL DEFAULT 'admin',
  `detail` varchar(1000) NOT NULL DEFAULT '',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `create_date` (`create_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
);
// 会员帖标记表：复用 wiki_viponly 的 wiki_viponly_thread，已有标记原样保留
$wv_sqls[] = "CREATE TABLE IF NOT EXISTS `{$wv_pre}wiki_viponly_thread` (
  `tid` int(11) unsigned NOT NULL DEFAULT '0',
  `viponly` tinyint(1) NOT NULL DEFAULT '0',
  `viponlya` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`tid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
foreach ($wv_sqls as $wv_sql) {
	try { db_exec($wv_sql); } catch (Throwable $wv_e) {
		error_log('[wiki_vip] install DDL failed: ' . $wv_e->getMessage());
	}
}
// 建表结果核验：db_exec 失败只返回 false 不抛异常，表缺失必须让安装失败而非假成功
foreach (array('user_vip','wiki_vip_orders','wiki_vip_logs','wiki_viponly_thread') as $wv_t) {
	$wv_exists = false;
	try { $wv_exists = (bool)db_sql_find_prepared("SHOW TABLES LIKE ?", array($wv_pre . $wv_t)); }
	catch (Throwable $wv_e) {}
	if (!$wv_exists) throw new Exception('wiki_vip install: table ' . $wv_t . ' create failed');
}
// 老表补列（已存在则忽略）
try { db_exec("ALTER TABLE `{$wv_pre}user_vip` ADD COLUMN `last_grow_date` int(11) unsigned NOT NULL DEFAULT '0'"); }
catch (Throwable $wv_e) {}
try { db_exec("ALTER TABLE `{$wv_pre}user_vip` ADD COLUMN `last_remind_date` int(11) unsigned NOT NULL DEFAULT '0'"); }
catch (Throwable $wv_e) {}
try { db_exec("ALTER TABLE `{$wv_pre}wiki_vip_orders` ADD COLUMN `gift_days` int(11) NOT NULL DEFAULT '0'"); }
catch (Throwable $wv_e) {}
try { db_exec("ALTER TABLE `{$wv_pre}wiki_vip_logs` ADD COLUMN `kind` varchar(20) NOT NULL DEFAULT 'admin'"); }
catch (Throwable $wv_e) {}
try { db_exec("ALTER TABLE `{$wv_pre}user_vip` ADD COLUMN `first_open_at` int(11) unsigned NOT NULL DEFAULT '0'"); }
catch (Throwable $wv_e) {}
// 老购买日志标为 buy，记录页由订单行代表，避免与订单重复显示
try { db_exec("UPDATE `{$wv_pre}wiki_vip_logs` SET `kind`='buy' WHERE `kind`='admin' AND (`detail` LIKE '用户开通/续费VIP%' OR `detail` LIKE 'User bought VIP%' OR `detail` LIKE 'VIP订单退款未到账%')"); }
catch (Throwable $wv_e) {}
// 首次开通时间回填：最早已完成订单，其次最早购买日志；都无记录的存量会员以升级时刻兜底（只补 0，不覆盖已有值）
try { db_exec("UPDATE `{$wv_pre}user_vip` v SET v.`first_open_at`=COALESCE((SELECT MIN(o.`create_date`) FROM `{$wv_pre}wiki_vip_orders` o WHERE o.`uid`=v.`uid` AND o.`status`=1 AND o.`create_date`>0),(SELECT MIN(l.`create_date`) FROM `{$wv_pre}wiki_vip_logs` l WHERE l.`actor_uid`=v.`uid` AND l.`kind`='buy' AND l.`create_date`>0),UNIX_TIMESTAMP()) WHERE v.`first_open_at`=0 AND v.`end`>0"); }
catch (Throwable $wv_e) {}
// 迁移旧版核心表上的会员帖标记（thread.VIPonly/VIPonlyA），只读不删旧列
try {
	$wv_cols = db_sql_find_prepared("SHOW COLUMNS FROM `{$wv_pre}thread` LIKE 'VIPonly'", array());
	if ($wv_cols) db_exec("INSERT IGNORE INTO `{$wv_pre}wiki_viponly_thread` (`tid`,`viponly`,`viponlya`) SELECT `tid`, IF(`VIPonly`>0,1,0), IF(`VIPonlyA`>0,1,0) FROM `{$wv_pre}thread` WHERE `VIPonly`>0 OR `VIPonlyA`>0");
} catch (Throwable $wv_e) {}
// 默认设置内联，只补缺失键，不覆盖站长配置
$wv_defaults = array('enabled'=>1,'badge_enabled'=>1,'fee_type'=>2,
	'month_fee'=>28,'month_grow'=>200,'month_gift'=>0,'season_fee'=>84,'season_grow'=>600,'season_gift'=>0,
	'half_year_fee'=>168,'half_year_grow'=>1200,'half_year_gift'=>0,'year_fee'=>336,'year_grow'=>2400,'year_gift'=>0,
	'grow_per_day'=>100,'decrease_per_day'=>80,
	'level2'=>3000,'level3'=>8000,'level4'=>20000,'level5'=>50000,'level6'=>100000,
	'discover_name'=>'VIP会员','discover_rank'=>40,'remind_enabled'=>1,'remind_days'=>3,'grant_notify'=>1,
	'viponly_enabled'=>1,'viponly_allow_gids'=>array(1,2));
try {
	$wv_saved = setting_get('wiki_vip');
	if (!is_array($wv_saved)) $wv_saved = array();
	// 会员帖设置继承 wiki_viponly（本插件还没存过时），整合后 viponly 可卸载
	if (!isset($wv_saved['viponly_enabled']) || !isset($wv_saved['viponly_allow_gids'])) {
		$wv_old_only = setting_get('wiki_viponly');
		if (is_array($wv_old_only)) {
			if (!isset($wv_saved['viponly_enabled']) && isset($wv_old_only['enabled'])) $wv_saved['viponly_enabled'] = $wv_old_only['enabled'] ? 1 : 0;
			if (!isset($wv_saved['viponly_allow_gids']) && isset($wv_old_only['allow_gids'])) $wv_saved['viponly_allow_gids'] = $wv_old_only['allow_gids'];
		}
	}
	setting_set('wiki_vip', array_merge($wv_defaults, $wv_saved));
} catch (Throwable $wv_e) {}
