<?php
!defined('DEBUG') AND exit('Access Denied.');

class WikiVipService {
	private static $settingsCache = null;
	private static $badgeCache = array();
	private static $viponlyFlagsCache = array();
	private static $viponlyPluginCache = null;
	public static function defaults() {
		return array('enabled'=>1,'badge_enabled'=>1,'fee_type'=>2,
			'month_fee'=>28,'month_grow'=>200,'month_gift'=>0,'season_fee'=>84,'season_grow'=>600,'season_gift'=>0,
			'half_year_fee'=>168,'half_year_grow'=>1200,'half_year_gift'=>0,'year_fee'=>336,'year_grow'=>2400,'year_gift'=>0,
			'grow_per_day'=>100,'decrease_per_day'=>80,
			'level2'=>3000,'level3'=>8000,'level4'=>20000,'level5'=>50000,'level6'=>100000,
			'discover_name'=>'VIP会员','discover_rank'=>40,
			'remind_enabled'=>1,'remind_days'=>3,'grant_notify'=>1,
			'viponly_enabled'=>1,'viponly_allow_gids'=>array(1,2));
	}
	public static function settings() {
		if (self::$settingsCache !== null) return self::$settingsCache;
		$s = function_exists('setting_get') ? setting_get('wiki_vip') : null;
		if (!is_array($s)) $s = array();
		// 会员帖整合：本插件还没存过会员帖设置时，继承 wiki_viponly 的开关/允许用户组
		if (!isset($s['viponly_enabled']) || !isset($s['viponly_allow_gids'])) {
			try {
				$old = function_exists('setting_get') ? setting_get('wiki_viponly') : null;
				if (is_array($old)) {
					if (!isset($s['viponly_enabled']) && isset($old['enabled'])) $s['viponly_enabled'] = $old['enabled'] ? 1 : 0;
					if (!isset($s['viponly_allow_gids']) && isset($old['allow_gids'])) $s['viponly_allow_gids'] = $old['allow_gids'];
				}
			} catch (Throwable $e) {}
		}
		// 旧版 fee_type=3 为点券(rmbs)，保留映射；其余键原样兼容
		$s = array_merge(self::defaults(), $s);
		$gids = array();
		foreach ((array)$s['viponly_allow_gids'] as $g) { $g = intval($g); if ($g > 0) $gids[$g] = $g; }
		$s['viponly_allow_gids'] = array_values($gids);
		$s['viponly_enabled'] = !empty($s['viponly_enabled']) ? 1 : 0;
		self::$settingsCache = $s;
		return self::$settingsCache;
	}
	public static function saveSettings($data) {
		$s = array_merge(self::settings(), $data);
		$r = setting_set('wiki_vip', $s);
		if ($r === false) return false;
		self::$settingsCache = $s;
		self::$badgeCache = array();
		return $s;
	}
	public static function packages() {
		return array('month'=>31,'season'=>90,'half_year'=>180,'year'=>365);
	}
	// 套餐购买赠送天数（后台可设，默认 0）；实际到账 = 基础天数 + 赠送天数
	public static function packageGift($type, $set = null) {
		if ($set === null) $set = self::settings();
		return isset($set[$type.'_gift']) ? max(0, min(3650, intval($set[$type.'_gift']))) : 0;
	}
	public static function packageDays($type, $set = null) {
		$pkgs = self::packages();
		return isset($pkgs[$type]) ? $pkgs[$type] + self::packageGift($type, $set) : 0;
	}
	// 老站未点升级时自愈补列（仅购买/后台记录页调用，不进热路径）
	public static function ensureSchema() {
		static $done = false;
		if ($done) return;
		$done = true;
		global $db;
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		// 表缺失时自愈建表（安装 DDL 失败/老站未点升级），与 install.php 同构
		$tables = array(
			"CREATE TABLE IF NOT EXISTS `{$pre}user_vip` (`uid` int(11) unsigned NOT NULL DEFAULT '0',`grow` int(11) NOT NULL DEFAULT '0',`end` int(11) unsigned NOT NULL DEFAULT '0',`level` int(11) NOT NULL DEFAULT '1',`last_grow_date` int(11) unsigned NOT NULL DEFAULT '0',`last_remind_date` int(11) unsigned NOT NULL DEFAULT '0',`first_open_at` int(11) unsigned NOT NULL DEFAULT '0',PRIMARY KEY (`uid`),KEY `end` (`end`),KEY `first_open_at` (`first_open_at`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS `{$pre}wiki_vip_orders` (`id` int(11) unsigned NOT NULL AUTO_INCREMENT,`idem` varchar(64) NOT NULL DEFAULT '',`uid` int(11) unsigned NOT NULL DEFAULT '0',`type` varchar(20) NOT NULL DEFAULT '',`num` int(11) NOT NULL DEFAULT '1',`fee` int(11) NOT NULL DEFAULT '0',`fee_type` tinyint(1) NOT NULL DEFAULT '2',`days` int(11) NOT NULL DEFAULT '0',`gift_days` int(11) NOT NULL DEFAULT '0',`grow` int(11) NOT NULL DEFAULT '0',`status` tinyint(1) NOT NULL DEFAULT '0',`end_after` int(11) unsigned NOT NULL DEFAULT '0',`create_date` int(11) unsigned NOT NULL DEFAULT '0',PRIMARY KEY (`id`),UNIQUE KEY `idem` (`idem`),KEY `uid` (`uid`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS `{$pre}wiki_vip_logs` (`id` int(11) unsigned NOT NULL AUTO_INCREMENT,`actor_uid` int(11) unsigned NOT NULL DEFAULT '0',`kind` varchar(20) NOT NULL DEFAULT 'admin',`detail` varchar(1000) NOT NULL DEFAULT '',`create_date` int(11) unsigned NOT NULL DEFAULT '0',PRIMARY KEY (`id`),KEY `create_date` (`create_date`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS `{$pre}wiki_viponly_thread` (`tid` int(11) unsigned NOT NULL DEFAULT '0',`viponly` tinyint(1) NOT NULL DEFAULT '0',`viponlya` tinyint(1) NOT NULL DEFAULT '0',PRIMARY KEY (`tid`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		);
		foreach ($tables as $wv_sql) { try { db_exec($wv_sql); } catch (Throwable $e) {} }
		$cols = array(
			array('wiki_vip_orders', 'gift_days', "int(11) NOT NULL DEFAULT '0'"),
			array('wiki_vip_logs', 'kind', "varchar(20) NOT NULL DEFAULT 'admin'"),
			array('user_vip', 'first_open_at', "int(11) unsigned NOT NULL DEFAULT '0'"),
			array('user_vip', 'last_grow_date', "int(11) unsigned NOT NULL DEFAULT '0'"),
			array('user_vip', 'last_remind_date', "int(11) unsigned NOT NULL DEFAULT '0'"),
		);
		foreach ($cols as $c) {
			try {
				$r = db_sql_find_prepared("SHOW COLUMNS FROM `{$pre}{$c[0]}` LIKE ?", array($c[1]));
				if (!$r) db_exec("ALTER TABLE `{$pre}{$c[0]}` ADD COLUMN `{$c[1]}` {$c[2]}");
			} catch (Throwable $e) {}
		}
		// 首次开通回填（只补 0）：最早已完成订单 > 最早购买日志 > 当前时刻兜底
		try {
			db_exec("UPDATE `{$pre}user_vip` v SET v.`first_open_at`=COALESCE("
				."(SELECT MIN(o.`create_date`) FROM `{$pre}wiki_vip_orders` o WHERE o.`uid`=v.`uid` AND o.`status`=1 AND o.`create_date`>0),"
				."(SELECT MIN(l.`create_date`) FROM `{$pre}wiki_vip_logs` l WHERE l.`actor_uid`=v.`uid` AND l.`kind`='buy' AND l.`create_date`>0),"
				."UNIX_TIMESTAMP()) WHERE v.`first_open_at`=0 AND v.`end`>0");
		} catch (Throwable $e) {}
	}
	public static function feeTypeName($t) {
		$t = intval($t);
		return $t === 1 ? 'credits' : ($t === 3 ? 'rmbs' : 'golds');
	}
	public static function currencyLabel($conf = null) {
		$type = self::feeTypeName(self::settings()['fee_type']);
		if (is_array($conf) && !empty($conf[$type.'_name'])) return $conf[$type.'_name'];
		return lang('wiki_vip_cur_'.$type);
	}
	public static function read($uid) {
		try { $r = db_find_one('user_vip', array('uid'=>intval($uid))); } catch (Throwable $e) { return null; }
		return $r ?: null;
	}
	public static function isVipRow($row) {
		return $row && intval($row['end']) > time();
	}
	public static function isVip($uid) {
		if (empty(self::settings()['enabled'])) return false;
		return self::isVipRow(self::read($uid));
	}
	public static function levelForGrow($grow, $set = null) {
		if ($set === null) $set = self::settings();
		$level = 1;
		for ($i = 2; $i <= 6; $i++) {
			if (intval($grow) >= intval($set['level'.$i])) $level = $i;
		}
		return $level;
	}
	public static function nextGrow($grow, $set = null) {
		if ($set === null) $set = self::settings();
		$level = self::levelForGrow($grow, $set);
		if ($level >= 6) return 0;
		return intval($set['level'.($level + 1)]);
	}
	// 等级以成长值按当前后台阈值实时推导，存量 level 列只作记录，
	// 管理员改阈值后徽章/主页/后台列表立即一致，不等下次成长才刷新。
	public static function levelOfRow($row, $set = null) {
		if (!$row) return 1;
		return self::levelForGrow(intval($row['grow']), $set);
	}
	public static function badgeIcon($level) {
		$level = max(1, min(6, intval($level)));
		$title = function_exists('lang') ? str_replace('{level}', $level, lang('wiki_vip_badge_title')) : '会员等级'.$level;
		// 金色 V 图标 + 右下角等级数字角标（1-6），无英文
		return '<span class="wv-badge wv-lv'.$level.'" title="'.esc_attr($title).'" role="img" aria-label="'.esc_attr($title).'">'
			.'<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">'
			.'<path d="M3.5 4.5 L12 19.5 L20.5 4.5 L16.8 4.5 L12 13.2 L7.2 4.5 Z" fill="currentColor"/>'
			.'<circle cx="12" cy="3.2" r="1.7" fill="currentColor"/></svg>'
			.'<span class="wv-badge-num" aria-hidden="true">'.$level.'</span></span>';
	}
	public static function badgeHtml($uid) {
		$uid = intval($uid);
		if (isset(self::$badgeCache[$uid])) return self::$badgeCache[$uid];
		$set = self::settings();
		$html = '';
		if (!empty($set['enabled']) && !empty($set['badge_enabled'])) {
			$row = self::read($uid);
			if (self::isVipRow($row)) $html = self::badgeIcon(self::levelOfRow($row, $set));
		}
		self::$badgeCache[$uid] = $html;
		return $html;
	}
	// 批量徽章，避免列表 N+1
	public static function badgesFor($uids) {
		$out = array();
		$set = self::settings();
		if (empty($set['enabled']) || empty($set['badge_enabled'])) return $out;
		$uids = array_values(array_unique(array_filter(array_map('intval', (array)$uids))));
		if (!$uids) return $out;
		try {
			$rows = db_find('user_vip', array('uid'=>$uids), array(), 1, count($uids));
		} catch (Throwable $e) { return $out; }
		foreach ((array)$rows as $r) {
			if (!self::isVipRow($r)) continue;
			$out[intval($r['uid'])] = self::badgeIcon(self::levelOfRow($r, $set));
		}
		return $out;
	}
	public static function log($actor, $detail, $kind = 'admin') {
		$row = array('actor_uid'=>intval($actor), 'kind'=>$kind,
			'detail'=>substr((string)$detail, 0, 1000), 'create_date'=>time());
		try {
			if (db_insert('wiki_vip_logs', $row) === false) {
				unset($row['kind']);
				db_insert('wiki_vip_logs', $row);
			}
		} catch (Throwable $e) {
			try { unset($row['kind']); db_insert('wiki_vip_logs', $row); } catch (Throwable $e2) {}
		}
	}
	private static function credits($conf) {
		global $db;
		if (!class_exists('CreditsService')) {
			include_once APP_PATH.'lib/CreditsService.php';
		}
		return new CreditsService($db, is_array($conf) ? $conf : array());
	}
	// 退款并核实际到账；部分到账补差一次。返回是否全额退回。
	private static function refund($uid, $typeName, $amount, $conf) {
		if ($amount <= 0) return true;
		try {
			$r = self::credits($conf)->add(intval($uid), $typeName, $amount,
				lang('wiki_vip_refund_reason'), -1, true);
		} catch (Throwable $e) { return false; }
		if (empty($r['ok'])) return false;
		$got = isset($r['change']) ? intval($r['change']) : 0;
		if ($got === $amount) return true;
		if ($got > 0 && $got < $amount) {
			try {
				$r2 = self::credits($conf)->add(intval($uid), $typeName, $amount - $got,
					lang('wiki_vip_refund_reason'), -1, true);
				return !empty($r2['ok']) && isset($r2['change'])
					&& $got + intval($r2['change']) === $amount;
			} catch (Throwable $e) { return false; }
		}
		return false;
	}
	// 发放与订单完成同一事务：续费从原到期叠加，过期/新开从现在起算；
	// 原子 upsert 防并发购买互相覆盖天数/成长值，CAS 防同一订单重复发放。
	// $fromStatuses 为允许发放的订单状态（0=新订单已确认扣款/免费，2=已扣款待发放）。
	// 返回到期时间戳，失败返回 0。
	private static function grant($order, $fromStatuses) {
		global $db;
		$uid = intval($order['uid']);
		$days = intval($order['days']);
		$grow = intval($order['grow']);
		$now = time();
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		$statusIn = implode(',', array_map('intval', (array)$fromStatuses));
		try {
			if (db_exec('START TRANSACTION') === false) return 0;
			// 先 CAS 抢占订单，再发放；任一步失败整笔回滚，不会出现已发放但订单未完成
			$claimed = db_exec_prepared(
				"UPDATE `{$pre}wiki_vip_orders` SET `status`=1 WHERE `idem`=? AND `status` IN ({$statusIn})",
				array($order['idem']));
			if ($claimed === false || intval($claimed) < 1) {
				db_exec('ROLLBACK');
				return 0;
			}
			$r = db_exec_prepared(
				"INSERT INTO `{$pre}user_vip` (`uid`,`grow`,`end`,`level`,`last_grow_date`,`first_open_at`) VALUES (?,?,?,?,0,?)"
				." ON DUPLICATE KEY UPDATE `grow`=`grow`+VALUES(`grow`),"
				." `end`=GREATEST(`end`,?)+?,"
				." `first_open_at`=IF(`first_open_at`=0,VALUES(`first_open_at`),`first_open_at`)",
				array($uid, $grow, $now + $days * 86400, 1, $now, $now, $days * 86400));
			if ($r === false) {
				db_exec('ROLLBACK');
				return 0;
			}
			// 事务内不走读连接回读（主从分离时看不到未提交数据）：
			// 等级与订单到期时间都用写语句在同一事务内算好
			$set = self::settings();
			$u1 = db_exec_prepared(
				"UPDATE `{$pre}user_vip` SET `level`=CASE"
				." WHEN `grow`>=? THEN 6 WHEN `grow`>=? THEN 5 WHEN `grow`>=? THEN 4"
				." WHEN `grow`>=? THEN 3 WHEN `grow`>=? THEN 2 ELSE 1 END WHERE `uid`=?",
				array(intval($set['level6']), intval($set['level5']), intval($set['level4']),
					intval($set['level3']), intval($set['level2']), $uid));
			$u2 = db_exec_prepared(
				"UPDATE `{$pre}wiki_vip_orders` SET `end_after`="
				."(SELECT `end` FROM `{$pre}user_vip` WHERE `uid`=?) WHERE `idem`=?",
				array($uid, $order['idem']));
			if ($u1 === false || $u2 === false) {
				db_exec('ROLLBACK');
				return 0;
			}
			if (db_exec('COMMIT') === false) {
				db_exec('ROLLBACK');
				return 0;
			}
			unset(self::$badgeCache[$uid]);
			$row = self::read($uid);
			return $row ? intval($row['end']) : $now + $days * 86400;
		} catch (Throwable $e) {
			try { db_exec('ROLLBACK'); } catch (Throwable $e2) {}
			return 0;
		}
	}
	private static function finishBuy($uid, $order, $end) {
		self::log($uid, str_replace(array('{days}','{fee}'),
			array(intval($order['days']), intval($order['fee'])), lang('wiki_vip_log_buy')), 'buy');
		if (function_exists('notify_create')) {
			try { notify_create(intval($uid), 0, 'system', 0, 0,
				str_replace('{date}', date('Y-m-d', $end), lang('wiki_vip_notify_buy'))); } catch (Throwable $e) {}
		}
		return array('ok'=>true,'message'=>lang('wiki_vip_buy_ok'),'end'=>$end);
	}
	public static function buy($uid, $type, $num, $idem, $conf) {
		$set = self::settings();
		$pkgs = self::packages();
		if (!isset($pkgs[$type])) return array('ok'=>false,'message'=>lang('wiki_vip_bad_type'));
		$num = intval($num);
		if ($num < 1 || $num > 99) return array('ok'=>false,'message'=>lang('wiki_vip_bad_num'));
		$fee = intval($set[$type.'_fee']) * $num;
		$grow = intval($set[$type.'_grow']) * $num;
		$giftDays = self::packageGift($type, $set) * $num;
		$days = ($pkgs[$type] + self::packageGift($type, $set)) * $num;
		if ($fee < 0 || $fee > 2000000000 || $grow > 2000000000) return array('ok'=>false,'message'=>lang('wiki_vip_bad_fee'));
		// 到期时间戳上限（2100-01-01），防 int 列静默截断
		$wv_cur = self::read($uid);
		$wv_base = $wv_cur && intval($wv_cur['end']) > time() ? intval($wv_cur['end']) : time();
		if ($wv_base + $days * 86400 > 4102444800) return array('ok'=>false,'message'=>lang('wiki_vip_bad_num'));
		$idem = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$idem);
		if ($idem === '') $idem = 'u'.$uid.'-'.time().'-'.mt_rand(1000, 9999);
		$idem = substr($idem, 0, 64);
		$typeName = self::feeTypeName($set['fee_type']);
		self::ensureSchema();
		// 订单先落库（idem 唯一）再扣款。已有订单绝不重复扣款：
		// 已完成回原结果；已扣款待发放只补发放；处理中/待对账直接拒绝。
		try { $old = db_find_one('wiki_vip_orders', array('idem'=>$idem)); }
		catch (Throwable $e) { return array('ok'=>false,'message'=>lang('wiki_vip_buy_fail')); }
		if ($old) {
			// 价格以订单落库时为准，管理员中途改价不阻塞原订单重试/补发放
			if (intval($old['uid']) !== intval($uid) || $old['type'] !== $type
				|| intval($old['num']) !== $num) {
				return array('ok'=>false,'message'=>lang('wiki_vip_buy_fail'));
			}
			$status = intval($old['status']);
			if ($status === 1) {
				return array('ok'=>true,'message'=>lang('wiki_vip_buy_ok'),
					'end'=>intval($old['end_after']));
			}
			if ($status === 2 || ($status === 0 && intval($old['fee']) === 0)) {
				// 已扣款订单补发放不受关停影响；发放仍失败则退款，不让用户一直卡「处理中」
				$end = self::grant($old, array($status));
				if ($end > 0) return self::finishBuy($uid, $old, $end);
				$oldFee = intval($old['fee']);
				if ($oldFee > 0 && !self::refund($uid, self::feeTypeName($old['fee_type']), $oldFee, $conf)) {
					try { db_update('wiki_vip_orders', array('idem'=>$idem), array('status'=>3)); } catch (Throwable $e) {}
					self::log($uid, str_replace('{fee}', $oldFee, lang('wiki_vip_log_refund_fail')), 'buy');
				} else {
					try { db_delete('wiki_vip_orders', array('idem'=>$idem)); } catch (Throwable $e) {}
				}
				return array('ok'=>false,'message'=>lang('wiki_vip_buy_fail'));
			}
			// 处理中订单超时未完成：转待对账，后台记录页可补发放/退款
			if ($status === 0 && intval($old['create_date']) > 0
				&& intval($old['create_date']) < time() - 600) {
				try { db_update('wiki_vip_orders', array('idem'=>$idem), array('status'=>3)); } catch (Throwable $e) {}
			}
			return array('ok'=>false,'message'=>lang('wiki_vip_processing'));
		}
		if (empty($set['enabled'])) return array('ok'=>false,'message'=>lang('wiki_vip_closed'));
		$order = array('idem'=>$idem,'uid'=>intval($uid),'type'=>$type,'num'=>$num,
			'fee'=>$fee,'fee_type'=>intval($set['fee_type']),'days'=>$days,'gift_days'=>$giftDays,'grow'=>$grow,
			'status'=>0,'end_after'=>0,'create_date'=>time());
		self::ensureSchema();
		try { $inserted = db_insert('wiki_vip_orders', $order); }
		catch (Throwable $e) { $inserted = false; }
		if ($inserted === false) {
			// 老表缺 gift_days 列时去掉该列重试一次（幂等键冲突则重试同样失败，不扣款）
			$orderNoGift = $order; unset($orderNoGift['gift_days']);
			try { $inserted = db_insert('wiki_vip_orders', $orderNoGift); }
			catch (Throwable $e) { $inserted = false; }
		}
		if ($inserted === false) {
			// 唯一键冲突（并发重复提交）或落库失败：都不扣款
			return array('ok'=>false,'message'=>lang('wiki_vip_processing'));
		}
		// 扣款（CreditsService 自带事务/行锁/日志；dailyLimit=-1 不限次）
		if ($fee > 0) {
			try {
				$r = self::credits($conf)->sub(intval($uid), $typeName, $fee,
					lang('wiki_vip_buy_reason'), -1, true);
			} catch (Throwable $e) {
				// 扣款结果未知：保留订单待对账，绝不删单后让重试再扣一次
				try { db_update('wiki_vip_orders', array('idem'=>$idem), array('status'=>3)); } catch (Throwable $e2) {}
				self::log($uid, str_replace('{fee}', $fee, lang('wiki_vip_log_refund_fail')), 'buy');
				return array('ok'=>false,'message'=>lang('wiki_vip_buy_fail'));
			}
			$actual = (!empty($r['ok']) && isset($r['change'])) ? abs(intval($r['change'])) : 0;
			if (empty($r['ok']) || $actual !== $fee) {
				// 余额不足/被钩子改额：已扣的部分全额退回，退不回保留订单待对账
				if ($actual > 0 && !self::refund($uid, $typeName, $actual, $conf)) {
					try { db_update('wiki_vip_orders', array('idem'=>$idem), array('status'=>3)); } catch (Throwable $e) {}
					self::log($uid, str_replace('{fee}', $actual, lang('wiki_vip_log_refund_fail')), 'buy');
				} else {
					try { db_delete('wiki_vip_orders', array('idem'=>$idem)); } catch (Throwable $e) {}
				}
				$msg = empty($r['ok']) && !empty($r['message'])
					? $r['message'] : lang('wiki_vip_buy_fail');
				return array('ok'=>false,'message'=>$msg);
			}
			// 标记已扣款待发放；标记失败不阻塞发放（发放事务 CAS 兼容状态 0）
			try { db_update('wiki_vip_orders', array('idem'=>$idem), array('status'=>2)); }
			catch (Throwable $e) {}
			$order['status'] = 2;
		}
		$end = self::grant($order, array(0, 2));
		if ($end <= 0) {
			// 发放失败退款，避免扣款无货；退款未全额到账保留订单待对账并记日志
			if ($fee > 0 && !self::refund($uid, $typeName, $fee, $conf)) {
				try { db_update('wiki_vip_orders', array('idem'=>$idem), array('status'=>3)); } catch (Throwable $e) {}
				self::log($uid, str_replace('{fee}', $fee, lang('wiki_vip_log_refund_fail')), 'buy');
			} else {
				try { db_delete('wiki_vip_orders', array('idem'=>$idem)); } catch (Throwable $e) {}
			}
			return array('ok'=>false,'message'=>lang('wiki_vip_buy_fail'));
		}
		return self::finishBuy($uid, $order, $end);
	}
	// 异常订单后台对账：补发放或退款（管理员核对积分日志后操作）
	public static function reconcileOrder($idem, $action, $conf) {
		self::ensureSchema();
		try { $old = db_find_one('wiki_vip_orders', array('idem'=>(string)$idem)); }
		catch (Throwable $e) { $old = null; }
		if (!$old || !in_array(intval($old['status']), array(0, 2, 3), true)) return false;
		$uid = intval($old['uid']);
		if ($action === 'grant') {
			$end = self::grant($old, array(0, 2, 3));
			if ($end <= 0) return false;
			self::log($uid, str_replace(array('{days}','{fee}'),
				array(intval($old['days']), intval($old['fee'])), lang('wiki_vip_log_buy')), 'buy');
			return true;
		}
		if ($action === 'refund') {
			$fee = intval($old['fee']);
			if ($fee > 0 && !self::refund($uid, self::feeTypeName($old['fee_type']), $fee, $conf)) {
				try { db_update('wiki_vip_orders', array('idem'=>(string)$idem), array('status'=>3)); } catch (Throwable $e) {}
				return false;
			}
			try { db_delete('wiki_vip_orders', array('idem'=>(string)$idem)); } catch (Throwable $e) { return false; }
			self::log($uid, str_replace('{fee}', $fee, lang('wiki_vip_log_admin_refund')), 'admin');
			return true;
		}
		return false;
	}
	// 每日登录成长/衰减：原子更新，同一天只算一次（last_grow_date 条件），
	// 并发登录/与购买同时发生都不会互相覆盖成长值。
	public static function dailyGrow($uid) {
		global $db;
		$set = self::settings();
		if (empty($set['enabled'])) return;
		$today = intval(date('Ymd'));
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		try {
			$r = db_exec_prepared(
				"UPDATE `{$pre}user_vip` SET `grow`=CASE WHEN `end`>? THEN `grow`+?"
				." ELSE GREATEST(0,`grow`-?) END, `last_grow_date`=?"
				." WHERE `uid`=? AND `last_grow_date`<>?",
				array(time(), intval($set['grow_per_day']),
					intval($set['decrease_per_day']), $today, intval($uid), $today));
		} catch (Throwable $e) { return; }
		if ($r !== false && intval($r) >= 1) {
			unset(self::$badgeCache[intval($uid)]);
			$row = self::read($uid);
			if ($row) {
				try { db_update('user_vip', array('uid'=>intval($uid)),
					array('level'=>self::levelOfRow($row, $set))); } catch (Throwable $e) {}
			}
		}
		// 到期提醒：生效中且剩余天数 <= 提醒天数时，同一天只提醒一次
		if (!empty($set['remind_enabled'])) {
			$row = self::read($uid);
			$remindDays = max(0, intval($set['remind_days']));
			// remind_days=0 表示到期当天（剩余不足 1 天）提醒
			$wv_remain_days = $row ? (int)ceil((intval($row['end']) - time()) / 86400) : 0;
			if (self::isVipRow($row)
				&& $wv_remain_days <= max(1, $remindDays)) {
				try {
					$claimed = db_exec_prepared(
						"UPDATE `{$pre}user_vip` SET `last_remind_date`=?"
						." WHERE `uid`=? AND `last_remind_date`<>?",
						array($today, intval($uid), $today));
				} catch (Throwable $e) { $claimed = false; }
				if ($claimed !== false && intval($claimed) >= 1
					&& function_exists('notify_create')) {
					try { notify_create(intval($uid), 0, 'system', 0, 0,
						str_replace(array('{days}','{date}'),
							array(max(0, (int)ceil((intval($row['end']) - time()) / 86400)),
								date('Y-m-d', intval($row['end']))),
							lang('wiki_vip_notify_remind'))); } catch (Throwable $e) {}
				}
			}
		}
	}
	public static function adminSet($uid, $grow, $end) {
		$grow = max(0, min(2000000000, intval($grow))); $end = max(0, min(4102444800, intval($end)));
		$level = self::levelForGrow($grow);
		self::ensureSchema();
		$row = self::read($uid);
		// 首次生效（购买/后台赠送）写入首次开通时间，续费/编辑/取消不改
		$firstOpen = $row && !empty($row['first_open_at']) ? intval($row['first_open_at'])
			: ($end > time() ? time() : 0);
		try {
			$r = $row
				? db_update('user_vip', array('uid'=>intval($uid)),
					array('grow'=>$grow,'end'=>$end,'level'=>$level,'first_open_at'=>$firstOpen))
				: db_insert('user_vip', array('uid'=>intval($uid),'grow'=>$grow,'end'=>$end,'level'=>$level,'first_open_at'=>$firstOpen));
		} catch (Throwable $e) { return null; }
		if ($r === false) return null;
		unset(self::$badgeCache[intval($uid)]);
		$new = self::read($uid);
		if (!$new || intval($new['grow']) !== $grow || intval($new['end']) !== $end) return null;
		return $new;
	}
	public static function growForLevel($level, $set = null) {
		if ($set === null) $set = self::settings();
		$level = max(1, min(6, intval($level)));
		return $level <= 1 ? 0 : intval($set['level'.$level]);
	}
	// 后台编辑：成长值/到期/等级。$level>0 时把成长值收进该等级区间（等级优先），
	// $level=0 为按成长值自动推导。返回新行，失败 null。
	public static function adminEdit($uid, $grow, $end, $level = 0) {
		$grow = max(0, intval($grow));
		$level = intval($level);
		if ($level >= 1 && $level <= 6) {
			$set = self::settings();
			$lo = self::growForLevel($level, $set);
			$hi = $level >= 6 ? PHP_INT_MAX : self::growForLevel($level + 1, $set) - 1;
			if ($grow < $lo) $grow = $lo;
			if ($grow > $hi) $grow = $hi;
		}
		return self::adminSet($uid, $grow, $end);
	}
	// 取消会员：只清到期，成长值保留（重新开通等级不丢）
	public static function cancelVip($uid) {
		$row = self::read($uid);
		if (!$row) return null;
		return self::adminSet($uid, intval($row['grow']), 0);
	}
	// 会员排行榜：只上生效中会员，每榜 Top10。
	// 等级榜按首次开通时间早晚排（早的在前）；天数榜按剩余天数多到少；
	// 成长值榜按成长值高到低；后两榜数值相同以首次开通早者优先兜底。
	public static function rankings($set = null) {
		global $db;
		if ($set === null) $set = self::settings();
		$out = array('level'=>array(),'days'=>array(),'grow'=>array());
		if (empty($set['enabled'])) return $out;
		self::ensureSchema();
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		$now = time();
		$firstAsc = "CASE WHEN v.`first_open_at`=0 THEN 1 ELSE 0 END ASC, v.`first_open_at` ASC, u.`uid` ASC";
		$orders = array(
			'level' => $firstAsc,
			'days' => "v.`end` DESC, ".$firstAsc,
			'grow' => "v.`grow` DESC, ".$firstAsc,
		);
		foreach ($orders as $key => $order) {
			try {
				$rows = db_sql_find_prepared(
					"SELECT u.`uid`, u.`username`, u.`gid`, v.`grow`, v.`end`, v.`first_open_at`,"
					." CASE WHEN v.`grow`>=? THEN 6 WHEN v.`grow`>=? THEN 5"
					." WHEN v.`grow`>=? THEN 4 WHEN v.`grow`>=? THEN 3"
					." WHEN v.`grow`>=? THEN 2 ELSE 1 END AS `level`"
					." FROM `{$pre}user_vip` v"
					." INNER JOIN `{$pre}user` u ON u.`uid`=v.`uid`"
					." WHERE v.`end`>? ORDER BY {$order} LIMIT 10",
					array(intval($set['level6']), intval($set['level5']),
						intval($set['level4']), intval($set['level3']),
						intval($set['level2']), $now));
			} catch (Throwable $e) { $rows = array(); }
			foreach ((array)$rows as $r) {
				$out[$key][] = array(
					'uid' => intval($r['uid']),
					'username' => $r['username'],
					'gid' => isset($r['gid']) ? intval($r['gid']) : 0,
					'grow' => intval($r['grow']),
					'end' => intval($r['end']),
					'level' => max(1, min(6, intval($r['level']))),
					'remain_days' => max(0, (int)ceil((intval($r['end']) - $now) / 86400)),
					'first_open_at' => isset($r['first_open_at']) ? intval($r['first_open_at']) : 0,
				);
			}
		}
		return $out;
	}
	public static function stats() {
		global $db;
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		$out = array('total'=>0,'active'=>0,'soon'=>0);
		try {
			$r = db_sql_find_one_prepared(
				"SELECT COUNT(*) AS total,"
				." SUM(CASE WHEN `end`>? THEN 1 ELSE 0 END) AS active,"
				." SUM(CASE WHEN `end`>? AND `end`<=? THEN 1 ELSE 0 END) AS soon"
				." FROM `{$pre}user_vip`",
				array(time(), time(), time() + 7 * 86400));
			if ($r) foreach ($out as $k => $v) $out[$k] = intval($r[$k]);
		} catch (Throwable $e) {}
		return $out;
	}
	public static function notifyUser($uid, $text) {
		if (empty(self::settings()['grant_notify'])) return;
		if (function_exists('notify_create')) {
			try { notify_create(intval($uid), 0, 'system', 0, 0, $text); } catch (Throwable $e) {}
		}
	}

	// ===== 会员帖 / 附件仅VIP下载（v1.3.0 自 wiki_viponly 整合）=====
	// 标记复用 wiki_viponly_thread 表，已有标记原样保留；整合后 wiki_viponly 可卸载。
	// 若 wiki_viponly 插件仍启用，本插件让行（不渲染勾选框、不重复判定），避免双份逻辑。
	public static function viponlyPluginEnabled() {
		if (self::$viponlyPluginCache !== null) return self::$viponlyPluginCache;
		$on = class_exists('WikiViponlyService', false);
		if (!$on && function_exists('plugin_paths_enabled')) {
			try {
				foreach (plugin_paths_enabled() as $path => $pconf) {
					if (basename(rtrim($path, '/')) === 'wiki_viponly') { $on = true; break; }
				}
			} catch (Throwable $e) {}
		}
		self::$viponlyPluginCache = $on;
		return $on;
	}
	// 本插件是否接管会员帖判定（总开关+会员帖开关开，且 viponly 插件未启用）
	public static function viponlyActive() {
		$set = self::settings();
		return !empty($set['enabled']) && !empty($set['viponly_enabled'])
			&& !self::viponlyPluginEnabled();
	}
	// 特权说明用：本插件或 viponly 任一在提供会员帖功能即算有此特权
	public static function viponlyFeatureOn() {
		$set = self::settings();
		if (empty($set['enabled'])) return false;
		return !empty($set['viponly_enabled']) || self::viponlyPluginEnabled();
	}
	public static function canPublishViponly($gid) {
		if (!self::viponlyActive()) return false;
		$gid = intval($gid);
		if ($gid === 1) return true;
		return in_array($gid, self::settings()['viponly_allow_gids'], true);
	}
	public static function ensureViponlyTable() {
		global $db;
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		try {
			db_exec("CREATE TABLE IF NOT EXISTS `{$pre}wiki_viponly_thread` ("
				."`tid` int(11) unsigned NOT NULL DEFAULT '0',"
				."`viponly` tinyint(1) NOT NULL DEFAULT '0',"
				."`viponlya` tinyint(1) NOT NULL DEFAULT '0',"
				."PRIMARY KEY (`tid`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		} catch (Throwable $e) {}
		// 迁移旧版加在核心表上的标记（thread.VIPonly / VIPonlyA），只读不删旧列
		try {
			$cols = db_sql_find_prepared("SHOW COLUMNS FROM `{$pre}thread` LIKE 'VIPonly'", array());
			if ($cols) {
				db_exec("INSERT IGNORE INTO `{$pre}wiki_viponly_thread` (`tid`,`viponly`,`viponlya`) "
					."SELECT `tid`, IF(`VIPonly`>0,1,0), IF(`VIPonlyA`>0,1,0) FROM `{$pre}thread` WHERE `VIPonly`>0 OR `VIPonlyA`>0");
			}
		} catch (Throwable $e) {}
	}
	public static function viponlyFlags($tid) {
		$tid = intval($tid);
		if (isset(self::$viponlyFlagsCache[$tid])) return self::$viponlyFlagsCache[$tid];
		$out = array('viponly'=>0,'viponlya'=>0);
		try {
			$row = db_find_one('wiki_viponly_thread', array('tid'=>$tid));
			if ($row) $out = array('viponly'=>intval($row['viponly'])?1:0,'viponlya'=>intval($row['viponlya'])?1:0);
		} catch (Throwable $e) {}
		self::$viponlyFlagsCache[$tid] = $out;
		return $out;
	}
	public static function preloadViponlyFlags($tids) {
		$tids = array_values(array_unique(array_filter(array_map('intval',(array)$tids))));
		$need = array();
		foreach ($tids as $t) if (!isset(self::$viponlyFlagsCache[$t])) $need[] = $t;
		if (!$need) return;
		foreach ($need as $t) self::$viponlyFlagsCache[$t] = array('viponly'=>0,'viponlya'=>0);
		try {
			$rows = db_find('wiki_viponly_thread', array('tid'=>$need), array(), 1, count($need));
			foreach ((array)$rows as $r) {
				self::$viponlyFlagsCache[intval($r['tid'])] = array('viponly'=>intval($r['viponly'])?1:0,'viponlya'=>intval($r['viponlya'])?1:0);
			}
		} catch (Throwable $e) {}
	}
	public static function saveViponlyFlags($tid, $viponly, $viponlya) {
		$tid = intval($tid);
		if ($tid <= 0) return false;
		self::ensureViponlyTable();
		$data = array('viponly'=>$viponly?1:0,'viponlya'=>$viponlya?1:0);
		try {
			$row = db_find_one('wiki_viponly_thread', array('tid'=>$tid));
			if ($row) db_update('wiki_viponly_thread', array('tid'=>$tid), $data);
			else db_insert('wiki_viponly_thread', array_merge(array('tid'=>$tid), $data));
		} catch (Throwable $e) {
			if (function_exists('xn_log')) xn_log('wiki_vip saveViponlyFlags failed tid='.$tid.': '.$e->getMessage(), 'php_error');
			return false;
		}
		unset(self::$viponlyFlagsCache[$tid]);
		$back = self::viponlyFlags($tid);
		if ($back['viponly'] !== $data['viponly'] || $back['viponlya'] !== $data['viponlya']) {
			if (function_exists('xn_log')) xn_log('wiki_vip saveViponlyFlags readback mismatch tid='.$tid, 'php_error');
			return false;
		}
		return true;
	}
	// 作者本人、管理员/超级版主(gid 1/2)、生效会员可看/可下
	public static function canViewViponly($uid, $gid, $authorUid) {
		if (intval($gid) === 1 || intval($gid) === 2) return true;
		if (intval($uid) > 0 && intval($uid) === intval($authorUid)) return true;
		return self::isVip($uid);
	}
	// 附件下载判定（唯一判定点，attach_start）：判用户有没有生效 VIP，
	// 有 VIP/作者/管理员直接放行给核心正常浏览器下载；没 VIP 才提示开通并阻止。
	public static function guardViponlyAttach($attach, $uid, $gid) {
		if (!self::viponlyActive() || !$attach) return;
		$tid = isset($attach['tid']) ? intval($attach['tid']) : 0;
		if ($tid <= 0 && !empty($attach['pid']) && function_exists('post__read')) {
			$post = post__read(intval($attach['pid']));
			if ($post) $tid = intval($post['tid']);
		}
		if ($tid <= 0) return;
		$flags = self::viponlyFlags($tid);
		if (empty($flags['viponlya']) && empty($flags['viponly'])) return;
		$attachUid = isset($attach['uid']) ? intval($attach['uid']) : 0;
		$author = $attachUid;
		if (function_exists('thread_read')) {
			$thread = thread_read($tid);
			if ($thread && isset($thread['uid'])) $author = intval($thread['uid']);
		}
		// 附件上传者本人与帖主都放行
		if (intval($uid) > 0 && intval($uid) === $attachUid) return;
		if (self::canViewViponly($uid, $gid, $author)) return;
		if (!headers_sent()) {
			http_response_code(403);
			header('Cache-Control: private, no-store');
		}
		message(-1, lang(empty($uid) ? 'wiki_vip_only_attach_need_login' : 'wiki_vip_only_attach_need_vip'));
		exit;
	}
	public static function viponlyFlaggedCount() {
		try {
			return array(
				'attach' => intval(db_count('wiki_viponly_thread', array('viponlya'=>1))),
				'thread' => intval(db_count('wiki_viponly_thread', array('viponly'=>1))),
			);
		} catch (Throwable $e) { return array('attach'=>0,'thread'=>0); }
	}
	public static function jsLangJson() {
		$keys = array('wiki_vip_confirm_open','wiki_vip_confirm_renew','wiki_vip_btn_cancel','wiki_vip_pkg_label','wiki_vip_days_label','wiki_vip_buying','wiki_vip_net_fail','wiki_vip_days','wiki_vip_grow_unit','wiki_vip_no_balance','wiki_vip_cancel_confirm','wiki_vip_pay','wiki_vip_expire_preview','wiki_vip_balance','wiki_vip_incl_gift','wiki_vip_suggest_empty','wiki_vip_suggest_searching','wiki_vip_status_on','wiki_vip_status_off','wiki_vip_cancel_vip');
		$out = array();
		foreach ($keys as $k) $out[$k] = lang($k);
		return json_encode($out, JSON_UNESCAPED_UNICODE);
	}
}
