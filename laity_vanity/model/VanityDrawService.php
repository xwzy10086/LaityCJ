<?php
!defined('DEBUG') AND exit('Access Denied.');

/** 随机抽靓号：服务端概率、保底、奖池预留、幂等扣费。 */
class VanityDrawService {

	public static function probabilities() {
		$weights = VanityService::settings()['draw_weights'];
		$total = 0;
		foreach ($weights as $w) $total += max(0, intval($w));
		$out = array();
		for ($r = 1; $r <= 5; $r++) {
			$w = isset($weights[$r]) ? max(0, intval($weights[$r])) : 0;
			$out[$r] = $total > 0 ? round($w * 100 / $total, 2) : 0;
		}
		return $out;
	}

	public static function poolCounts() {
		$rows = db_sql_find_prepared('SELECT rarity, COUNT(*) AS c FROM ' . VanityService::table('laity_vanity_numbers') .
			' WHERE status=? GROUP BY rarity', array(VanityService::STATUS_DRAW));
		$out = array(1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0);
		if ($rows) foreach ($rows as $r) $out[intval($r['rarity'])] = intval($r['c']);
		return $out;
	}

	/** 最近成功抽中记录（跑马灯）：真实 draw_logs，排除已删用户与封禁账号。 */
	public static function recentDraws($limit = 20) {
		$limit = max(1, min(50, intval($limit)));
		try {
			$rows = db_sql_find_prepared(
				'SELECT d.id, d.uid, d.number, d.rarity, d.create_date, d.batch_id, n.pattern_label FROM ' .
				VanityService::table('laity_vanity_draw_logs') . ' d LEFT JOIN ' .
				VanityService::table('laity_vanity_numbers') . ' n ON n.id=d.number_id' .
				' ORDER BY d.id DESC LIMIT ' . intval($limit * 3), array());
		} catch (Throwable $e) {
			return array();
		}
		if (empty($rows)) return array();
		$uids = array();
		foreach ($rows as $r) $uids[] = intval($r['uid']);
		$uids = array_values(array_unique(array_filter($uids)));
		$users = array();
		if ($uids && function_exists('user_find_by_uids')) {
			$found = user_find_by_uids(implode(',', $uids));
			if (is_array($found)) foreach ($found as $u) $users[intval($u['uid'])] = $u;
		}
		$out = array();
		foreach ($rows as $r) {
			$uid = intval($r['uid']);
			$u = isset($users[$uid]) ? $users[$uid] : (function_exists('user_read') ? user_read($uid) : null);
			if (empty($u)) continue; // 已删用户不展示
			if (!empty($u['ban_type']) && intval($u['ban_type']) >= 2) continue; // 封禁账号不展示
			$out[] = array(
				'id' => intval($r['id']), 'uid' => $uid,
				'display_name' => !empty($u['display_name']) ? $u['display_name'] : ('用户' . $uid),
				'avatar_url' => !empty($u['avatar_url']) ? $u['avatar_url'] : (function_exists('default_avatar_url') ? default_avatar_url() : ''),
				'gid' => isset($u['gid']) ? intval($u['gid']) : 0,
				'group_icon_class' => isset($u['group_icon_class']) ? $u['group_icon_class'] : '',
				'group_color' => isset($u['group_color']) ? $u['group_color'] : '',
				'number' => strval($r['number']), 'rarity' => max(1, min(5, intval($r['rarity']))),
				'pattern_label' => isset($r['pattern_label']) ? strval($r['pattern_label']) : '',
				'create_date' => intval($r['create_date']),
				'time_text' => self::relativeTime(intval($r['create_date'])),
				'is_prize' => isset($r['batch_id']) && strpos(strval($r['batch_id']), 'prize-') === 0 ? 1 : 0,
			);
			if (count($out) >= $limit) break;
		}
		return $out;
	}

	public static function relativeTime($ts) {
		$diff = max(0, time() - intval($ts));
		if ($diff < 60) return lang('laity_vanity_time_just_now');
		if ($diff < 3600) return str_replace('{n}', intval($diff / 60), lang('laity_vanity_time_minutes_ago'));
		if ($diff < 86400) return str_replace('{n}', intval($diff / 3600), lang('laity_vanity_time_hours_ago'));
		if ($diff < 86400 * 30) return str_replace('{n}', intval($diff / 86400), lang('laity_vanity_time_days_ago'));
		return date('Y-m-d', intval($ts));
	}

	public static function todayCount($uid) {
		$row = db_sql_find_one_prepared('SELECT COUNT(*) AS c FROM ' . VanityService::table('laity_vanity_draw_logs') .
			' WHERE uid=? AND create_date>=?', array(intval($uid), strtotime(date('Y-m-d'))));
		return $row ? intval($row['c']) : 0;
	}

	private static function rollRarity($available, $minRarity = 1) {
		$weights = VanityService::settings()['draw_weights'];
		$candidates = array();
		$total = 0;
		for ($r = max(1, $minRarity); $r <= 5; $r++) {
			if (empty($available[$r])) continue;
			$w = isset($weights[$r]) ? max(0, intval($weights[$r])) : 0;
			if ($w <= 0 && $minRarity <= 1) continue;
			if ($w <= 0) $w = 1; // 保底时高稀有度权重为 0 也要能出
			$candidates[$r] = $w;
			$total += $w;
		}
		if (empty($candidates) || $total <= 0) return 0;
		$roll = random_int(1, $total);
		foreach ($candidates as $r => $w) {
			$roll -= $w;
			if ($roll <= 0) return $r;
		}
		return max(array_keys($candidates));
	}

	public static function draw($uid, $multi, $clientIdem) {
		$uid = intval($uid);
		$s = VanityService::settings();
		if (empty($s['draw_enabled'])) return array('ok' => false, 'message' => '随机抽号已关闭');
		$elig = VanityService::eligibility($uid);
		if (empty($elig['ok'])) return $elig;
		$count = $multi ? max(1, intval($s['draw_multi_count'])) : 1;
		$price = $multi ? intval($s['draw_multi_price']) : intval($s['draw_price']);
		if ($price < 0) return array('ok' => false, 'message' => '抽号价格配置异常');
		$idem = VanityService::idemKey($uid, $multi ? 'draw_multi' : 'draw', $clientIdem);
		$existing = VanityService::findOrderByIdem($idem);
		if ($existing && $existing['status'] === 'paid') {
			$detail = json_decode($existing['detail'], true);
			return array('ok' => true, 'message' => '抽号成功', 'results' => isset($detail['results']) ? $detail['results'] : array(), 'idempotent' => true);
		}
		if (!VanityService::acquireLock(VanityService::userLockKey($uid))) {
			return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		}
		$reservedIds = array();
		try {
			$existing = VanityService::findOrderByIdem($idem);
			if ($existing && $existing['status'] === 'paid') {
				$detail = json_decode($existing['detail'], true);
				return array('ok' => true, 'message' => '抽号成功', 'results' => isset($detail['results']) ? $detail['results'] : array(), 'idempotent' => true);
			}
			if ($existing && $existing['status'] === 'pending') return array('ok' => false, 'message' => '订单处理中，请勿重复提交');
			if (intval($s['draw_daily_limit']) > 0 && self::todayCount($uid) + $count > intval($s['draw_daily_limit'])) {
				return array('ok' => false, 'message' => '今日抽号次数不足（上限 ' . intval($s['draw_daily_limit']) . ' 次）');
			}
			if (intval($s['shop_max_own']) > 0 && VanityService::ownCount($uid) + $count > intval($s['shop_max_own'])) {
				return array('ok' => false, 'message' => '靓号拥有数量将超过上限 ' . intval($s['shop_max_own']) . '，请先回收不用的号码');
			}
			$pool = self::poolCounts();
			if (array_sum($pool) < $count) return array('ok' => false, 'message' => '抽号奖池号码不足，请联系管理员补充');

			$state = VanityService::userState($uid);
			$pity = intval($state['pity_count']);
			$threshold = max(0, intval($s['pity_threshold']));
			$pityRarity = max(1, min(5, intval($s['pity_rarity'])));
			$available = $pool;
			$selected = array(); // 每项: row + pity_before/after
			for ($i = 0; $i < $count; $i++) {
				$pityBefore = $pity;
				$forcePity = $threshold > 0 && ($pity + 1 >= $threshold);
				$rarity = self::rollRarity($available, $forcePity ? $pityRarity : 1);
				if ($rarity <= 0) {
					self::releaseAll($reservedIds, $uid);
					return array('ok' => false, 'message' => $forcePity ? '保底奖池暂无符合稀有度的号码，请联系管理员补充' : (array_sum($available) > 0 ? '抽号概率权重配置异常（有库存的稀有度权重为 0），请联系管理员调整' : '抽号奖池号码不足'));
				}
				// 从奖池随机取一个该稀有度号码并 CAS 预留；被并发抢走则换一个
				$row = null;
				for ($try = 0; $try < 8; $try++) {
					$candidate = db_sql_find_one_prepared(
						'SELECT * FROM ' . VanityService::table('laity_vanity_numbers') .
						' WHERE status=? AND rarity=? ORDER BY RAND() LIMIT 1',
						array(VanityService::STATUS_DRAW, $rarity));
					if (empty($candidate)) break;
					$affected = db_update('laity_vanity_numbers',
						array('id' => intval($candidate['id']), 'status' => VanityService::STATUS_DRAW),
						array('status' => VanityService::STATUS_RESERVED, 'prev_status' => VanityService::STATUS_DRAW,
							'reserved_uid' => $uid, 'reserved_until' => time() + 120, 'update_date' => time(), 'version+' => 1));
					if ($affected) { $row = $candidate; break; }
				}
				if (empty($row)) {
					self::releaseAll($reservedIds, $uid);
					return array('ok' => false, 'message' => '奖池繁忙，请重试');
				}
				$reservedIds[] = intval($row['id']);
				$available[$rarity]--;
				$pity = $rarity >= $pityRarity ? 0 : $pity + 1;
				$selected[] = array('row' => $row, 'pity_before' => $pityBefore, 'pity_after' => $pity);
			}

			$order = $existing ? $existing : VanityService::createOrder($uid, 'draw', -$price, $idem, 0, '', array('count' => $count));
			if (empty($order)) {
				self::releaseAll($reservedIds, $uid);
				return array('ok' => false, 'message' => '订单创建失败');
			}
			if ($existing) VanityService::updateOrder($order['id'], 'pending');
			$charge = VanityService::charge($uid, $price, '靓号抽号 x' . $count . '（订单 ' . $order['order_no'] . '）');
			if (empty($charge['ok'])) {
				self::releaseAll($reservedIds, $uid);
				VanityService::updateOrder($order['id'], 'failed');
				return array('ok' => false, 'message' => isset($charge['message']) ? $charge['message'] : '积分不足');
			}

			$firstOwn = VanityService::ownCount($uid) === 0;
			$results = array();
			$done = VanityService::transaction(function () use ($uid, $selected, $order, $price, $count, $pity, $firstOwn, &$results) {
				$batchId = $order['order_no'];
				$perCost = $count > 0 ? intval(floor($price / $count)) : $price;
				foreach ($selected as $idx => $item) {
					$row = $item['row'];
					$a = db_update('laity_vanity_numbers',
						array('id' => intval($row['id']), 'status' => VanityService::STATUS_RESERVED, 'reserved_uid' => $uid),
						array('status' => VanityService::STATUS_OWNED, 'owner_uid' => $uid,
							'is_worn' => ($firstOwn && $idx === 0) ? 1 : 0, 'source' => 'draw', 'acquired_price' => $perCost,
							'acquired_date' => time(), 'expire_date' => VanityService::settings()['default_expire_days'] > 0 ? time() + intval(VanityService::settings()['default_expire_days']) * 86400 : 0,
							'reminded_date' => 0, 'reserved_uid' => 0, 'reserved_until' => 0, 'update_date' => time(), 'version+' => 1));
					if (!$a) return false;
					db_insert('laity_vanity_draw_logs', array(
						'uid' => $uid, 'order_id' => intval($order['id']), 'batch_id' => $batchId,
						'number_id' => intval($row['id']), 'number' => $row['number'], 'rarity' => intval($row['rarity']),
						'cost' => $perCost, 'pity_before' => $item['pity_before'], 'pity_after' => $item['pity_after'],
						'create_date' => time(),
					));
					$results[] = array('id' => intval($row['id']), 'number' => $row['number'],
						'rarity' => intval($row['rarity']), 'pattern_label' => $row['pattern_label']);
				}
				$exists = db_find_one('laity_vanity_user_state', array('uid' => $uid));
				if ($exists) {
					db_update('laity_vanity_user_state', array('uid' => $uid), array('pity_count' => $pity, 'update_date' => time()));
				} else {
					db_insert('laity_vanity_user_state', array('uid' => $uid, 'pity_count' => $pity,
						'display_mode' => intval(VanityService::settings()['display_mode_default']), 'update_date' => time()));
				}
				VanityService::updateOrder($order['id'], 'paid', array('count' => $count, 'results' => $results, 'pity_after' => $pity));
				db_update('laity_vanity_orders', array('id' => intval($order['id'])),
					array('number' => implode(',', array_map(function ($r) { return $r['number']; }, $results))));
				return true;
			});
			if (!$done) {
				VanityService::refund($uid, $price, '靓号抽号失败退款（订单 ' . $order['order_no'] . '）');
				self::releaseAll($reservedIds, $uid);
				VanityService::updateOrder($order['id'], 'refunded');
				return array('ok' => false, 'message' => '抽号失败，积分已退回');
			}
			VanityService::clearDisplayCache($uid);
			$names = array();
			foreach ($results as $r) $names[] = $r['number'];
			VanityService::log($uid, $uid, 'draw', 0, implode(',', $names), -$price, $order['order_no']);
			VanityService::notify($uid, '靓号抽号结果', '抽到靓号：' . implode('、', $names) . '，可在靓号中心佩戴或回收。');
			return array('ok' => true, 'message' => '抽号成功：' . implode('、', $names), 'results' => $results, 'pity_after' => $pity);
		} finally {
			VanityService::releaseLock(VanityService::userLockKey($uid));
		}
	}


	// ---------- 自定义大奖抽取：后台设 1 个大奖靓号，每人每轮抽一次 ----------
	private static $prizeTableReady = false;

	/** 运行时兜底建表（升级迁移没跑到也不影响功能）。 */
	public static function ensurePrizeTable() {
		if (self::$prizeTableReady) return true;
		try {
			db_exec("CREATE TABLE IF NOT EXISTS `" . VanityService::table('laity_vanity_prize_draws') . "` (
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
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
			// v1.4.0 付费追加：旧表补 draw_index/is_extra 列，唯一键 round+uid 换成 round+uid+draw_index
			// （先补列、再加新唯一键、最后删旧唯一键；每步独立兜底，重复执行无害）
			$tbl = VanityService::table('laity_vanity_prize_draws');
			foreach (array('draw_index', 'is_extra') as $col) {
				try {
					$cols = db_sql_find_prepared('SHOW COLUMNS FROM `' . $tbl . '` LIKE ?', array($col));
					if (empty($cols)) db_exec('ALTER TABLE `' . $tbl . '` ADD COLUMN `' . $col . "` int(11) unsigned NOT NULL DEFAULT 0");
				} catch (Throwable $e) { error_log('[laity_vanity] prize draws add ' . $col . ' failed: ' . $e->getMessage()); }
			}
			try {
				$idx = db_sql_find_prepared('SHOW INDEX FROM `' . $tbl . '` WHERE Key_name = ?', array('round_uid_draw'));
				if (empty($idx)) db_exec('ALTER TABLE `' . $tbl . '` ADD UNIQUE KEY `round_uid_draw` (`round`,`uid`,`draw_index`)');
			} catch (Throwable $e) { error_log('[laity_vanity] prize draws add unique failed: ' . $e->getMessage()); }
			try {
				$idx = db_sql_find_prepared('SHOW INDEX FROM `' . $tbl . '` WHERE Key_name = ?', array('round_uid'));
				if (!empty($idx)) db_exec('ALTER TABLE `' . $tbl . '` DROP INDEX `round_uid`');
			} catch (Throwable $e) { error_log('[laity_vanity] prize draws drop old unique failed: ' . $e->getMessage()); }
			self::$prizeTableReady = true;
		} catch (Throwable $e) {
			error_log('[laity_vanity] prize table ensure failed: ' . $e->getMessage());
		}
		return self::$prizeTableReady;
	}

	public static function prizeChancePercentText($bp) {
		return VanityService::weightToPercent(max(0, min(10000, intval($bp))));
	}

	// ---------- 大奖轮次表（v1.4.0）：每轮一份快照，可追加时间/编辑/重开 ----------
	// settings 仍是当前轮的镜像（前台/抽取读 settings 不变），rounds 表存全部轮次；
	// 旧数据（只有 settings + prize_draws）运行时回填：当前轮按 settings，旧轮按参与记录推导。
	private static $prizeRoundsReady = false;

	public static function ensurePrizeRoundsTable() {
		if (self::$prizeRoundsReady) return true;
		try {
			db_exec("CREATE TABLE IF NOT EXISTS `" . VanityService::table('laity_vanity_prize_rounds') . "` (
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
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
			$tbl = VanityService::table('laity_vanity_prize_rounds');
			foreach (array('extra_enabled' => "tinyint(1) unsigned NOT NULL DEFAULT 0",
				'extra_cost' => "int(11) NOT NULL DEFAULT 0",
				'extra_max' => "int(11) unsigned NOT NULL DEFAULT 1") as $col => $def) {
				try {
					$cols = db_sql_find_prepared('SHOW COLUMNS FROM `' . $tbl . '` LIKE ?', array($col));
					if (empty($cols)) db_exec('ALTER TABLE `' . $tbl . '` ADD COLUMN `' . $col . '` ' . $def);
				} catch (Throwable $e) { error_log('[laity_vanity] prize rounds add ' . $col . ' failed: ' . $e->getMessage()); }
			}
			self::$prizeRoundsReady = true;
		} catch (Throwable $e) {
			error_log('[laity_vanity] prize rounds table ensure failed: ' . $e->getMessage());
		}
		return self::$prizeRoundsReady;
	}

	private static function prizeRoundRow($round) {
		if (!self::ensurePrizeRoundsTable()) return null;
		try {
			$row = db_find_one('laity_vanity_prize_rounds', array('round' => intval($round)));
			return $row ? $row : null;
		} catch (Throwable $e) { return null; }
	}

	/** 写入/更新一轮快照（按 round 唯一键），失败只记日志不拖垮主流程。 */
	private static function prizeRoundUpsert($round, $fields) {
		if (!self::ensurePrizeRoundsTable()) return false;
		$round = max(1, intval($round));
		try {
			$exist = db_find_one('laity_vanity_prize_rounds', array('round' => $round));
			$fields['update_date'] = time();
			if ($exist) {
				db_update('laity_vanity_prize_rounds', array('round' => $round), $fields);
			} else {
				$fields['round'] = $round;
				if (empty($fields['create_date'])) $fields['create_date'] = time();
				db_insert('laity_vanity_prize_rounds', $fields);
			}
			return true;
		} catch (Throwable $e) {
			error_log('[laity_vanity] prize round upsert failed: ' . $e->getMessage());
			return false;
		}
	}

	/** 把 settings 当前轮同步进 rounds 表（保留追加次数等 rounds 独有字段）。 */
	private static function syncCurrentPrizeRoundRow() {
		$s = VanityService::settings();
		$round = max(1, intval(isset($s['prize_round']) ? $s['prize_round'] : 1));
		self::prizeRoundUpsert($round, array(
			'title' => isset($s['prize_title']) && trim(strval($s['prize_title'])) !== '' ? trim(strval($s['prize_title'])) : '大奖靓号抽取',
			'number' => isset($s['prize_number']) ? trim(strval($s['prize_number'])) : '',
			'number_id' => intval(isset($s['prize_number_id']) ? $s['prize_number_id'] : 0),
			'enabled' => !empty($s['prize_enabled']) ? 1 : 0,
			'start_date' => intval(isset($s['prize_start']) ? $s['prize_start'] : 0),
			'end_date' => intval(isset($s['prize_end']) ? $s['prize_end'] : 0),
			'chance_bp' => max(0, min(10000, intval(isset($s['prize_chance_bp']) ? $s['prize_chance_bp'] : 100))),
			'cost' => max(0, intval(isset($s['prize_cost']) ? $s['prize_cost'] : 0)),
			'winner_uid' => intval(isset($s['prize_winner_uid']) ? $s['prize_winner_uid'] : 0),
			'won_date' => intval(isset($s['prize_won_date']) ? $s['prize_won_date'] : 0),
			'extra_enabled' => !empty($s['prize_extra_enabled']) ? 1 : 0,
			'extra_cost' => max(0, intval(isset($s['prize_extra_cost']) ? $s['prize_extra_cost'] : 0)),
			'extra_max' => max(0, min(99, intval(isset($s['prize_extra_max']) ? $s['prize_extra_max'] : 1))),
		));
		return $round;
	}

	/** 旧轮回填：prize_draws 里有、rounds 表没有的轮次，按参与记录推导号码/中奖者/费用。 */
	private static function backfillPrizeRounds() {
		if (!self::ensurePrizeRoundsTable() || !self::ensurePrizeTable()) return;
		try {
			$current = self::syncCurrentPrizeRoundRow();
			$rs = db_sql_find_prepared('SELECT DISTINCT round FROM ' . VanityService::table('laity_vanity_prize_draws'), array());
			if (!$rs) return;
			foreach ($rs as $r) {
				$round = intval($r['round']);
				if ($round === $current || self::prizeRoundRow($round)) continue;
				$win = db_find_one('laity_vanity_prize_draws', array('round' => $round, 'is_winner' => 1));
				$any = $win ? $win : db_sql_find_one_prepared(
					'SELECT * FROM ' . VanityService::table('laity_vanity_prize_draws') . ' WHERE round=? ORDER BY id DESC LIMIT 1',
					array($round));
				if (!$any) continue;
				$numRow = db_find_one('laity_vanity_numbers', array('number' => strval($any['number'])));
				self::prizeRoundUpsert($round, array(
					'title' => '大奖靓号抽取', 'number' => strval($any['number']),
					'number_id' => $numRow ? intval($numRow['id']) : 0,
					'enabled' => 0, 'start_date' => 0, 'end_date' => 0,
					'chance_bp' => 100, 'cost' => max(0, intval($any['cost'])),
					'extra_enabled' => 0, 'extra_cost' => 0, 'extra_max' => 1,
					'winner_uid' => $win ? intval($win['uid']) : 0,
					'won_date' => $win ? intval($win['create_date']) : 0,
					'create_date' => intval($any['create_date']),
				));
			}
		} catch (Throwable $e) {
			error_log('[laity_vanity] prize rounds backfill failed: ' . $e->getMessage());
		}
	}

	private static function prizeRoundParticipants($round) {
		if (!self::ensurePrizeTable()) return 0;
		try {
			$c = db_sql_find_one_prepared('SELECT COUNT(*) AS c FROM ' . VanityService::table('laity_vanity_prize_draws') . ' WHERE round=?', array(intval($round)));
			return $c ? intval($c['c']) : 0;
		} catch (Throwable $e) { return 0; }
	}

	/** 轮次状态：已中奖 > 非当前轮已关闭 > 未开启/未开始/已结束/进行中。 */
	private static function prizeRoundStatus($row, $currentRound, $now = 0) {
		$now = $now > 0 ? $now : time();
		if (intval($row['winner_uid']) > 0) return 'won';
		if (intval($row['round']) !== intval($currentRound)) return 'ended';
		if (empty($row['enabled']) || trim(strval($row['number'])) === '') return 'disabled';
		if (intval($row['start_date']) > 0 && $now < intval($row['start_date'])) return 'not_started';
		if (intval($row['end_date']) > 0 && $now > intval($row['end_date'])) return 'ended';
		return 'running';
	}

	/** 后台轮次列表：最新轮在前，含参与人数/中奖者/状态/锁定标记。 */
	public static function adminPrizeRounds() {
		$out = array();
		if (!self::ensurePrizeRoundsTable()) return $out;
		self::backfillPrizeRounds();
		$s = VanityService::settings();
		$current = max(1, intval(isset($s['prize_round']) ? $s['prize_round'] : 1));
		try {
			$rows = db_sql_find_prepared('SELECT * FROM ' . VanityService::table('laity_vanity_prize_rounds') . ' ORDER BY round DESC', array());
			if (!$rows) return $out;
			$counts = array();
			if (self::ensurePrizeTable()) {
				$cs = db_sql_find_prepared('SELECT round, COUNT(DISTINCT uid) AS c FROM ' . VanityService::table('laity_vanity_prize_draws') . ' GROUP BY round', array());
				if ($cs) foreach ($cs as $c) $counts[intval($c['round'])] = intval($c['c']);
			}
			foreach ($rows as $row) {
				$round = intval($row['round']);
				$winnerUid = intval($row['winner_uid']);
				$winnerName = '';
				if ($winnerUid > 0) {
					$w = function_exists('user_read') ? user_read($winnerUid) : null;
					$winnerName = $w && !empty($w['display_name']) ? $w['display_name'] : ('用户' . $winnerUid);
				}
				$participants = isset($counts[$round]) ? $counts[$round] : 0;
				$out[] = array(
					'round' => $round, 'is_current' => $round === $current ? 1 : 0,
					'title' => trim(strval($row['title'])) !== '' ? strval($row['title']) : '大奖靓号抽取',
					'number' => strval($row['number']), 'number_id' => intval($row['number_id']),
					'enabled' => !empty($row['enabled']) ? 1 : 0,
					'start' => intval($row['start_date']), 'end' => intval($row['end_date']),
					'chance_bp' => intval($row['chance_bp']),
					'chance_text' => self::prizeChancePercentText(intval($row['chance_bp'])),
					'cost' => intval($row['cost']),
					'winner_uid' => $winnerUid, 'winner_name' => $winnerName,
					'won_date' => intval($row['won_date']),
					'extra_enabled' => !empty($row['extra_enabled']) ? 1 : 0,
					'extra_cost' => intval(isset($row['extra_cost']) ? $row['extra_cost'] : 0),
					'extra_max' => intval(isset($row['extra_max']) ? $row['extra_max'] : 1),
					'extended_count' => intval($row['extended_count']),
					'last_extend_date' => intval($row['last_extend_date']),
					'participants' => $participants,
					'status' => self::prizeRoundStatus($row, $current),
					'locked_fields' => $participants > 0 ? 1 : 0,
				);
			}
		} catch (Throwable $e) {
			error_log('[laity_vanity] prize rounds list failed: ' . $e->getMessage());
		}
		return $out;
	}

	/** 锁定大奖号码（冲突明确报错）：成功返回 array(id)，失败返回 array(error)。调用方须已持大奖锁。 */
	private static function lockPrizeNumber($number, $allowSamePrize) {
		$row = db_find_one('laity_vanity_numbers', array('number' => $number));
		if (empty($row)) {
			$r = VanityService::createNumber($number, VanityService::STATUS_UNLISTED, null, 0, 'prize');
			if (empty($r['ok'])) return array('error' => isset($r['message']) ? $r['message'] : '大奖靓号创建失败');
			$row = db_find_one('laity_vanity_numbers', array('id' => intval($r['id'])));
			if (empty($row)) return array('error' => '大奖靓号创建失败，请重试');
		}
		$numberId = intval($row['id']);
		$st = intval($row['status']);
		if ($st === VanityService::STATUS_PRIZE && $allowSamePrize) return array('id' => $numberId);
		if (in_array($st, array(VanityService::STATUS_UNLISTED, VanityService::STATUS_RECYCLED), true)) {
			$a = db_update('laity_vanity_numbers',
				array('id' => $numberId, 'status' => $st),
				array('status' => VanityService::STATUS_PRIZE, 'prev_status' => VanityService::STATUS_UNLISTED,
					'owner_uid' => 0, 'is_worn' => 0, 'source' => 'prize', 'update_date' => time(), 'version+' => 1));
			if (!$a) return array('error' => '大奖靓号锁定失败，号码状态已变化，请重试');
			return array('id' => $numberId);
		}
		$who = intval($row['owner_uid']) > 0 ? '，当前拥有者 UID ' . intval($row['owner_uid']) : '';
		return array('error' => '大奖靓号 ' . $number . ' 不能使用：当前状态「' . VanityService::statusLabel($st) . '」' . $who . '，请换一个未被占用/不在售的号码');
	}

	/** 大奖活动状态（前台卡片/后台共用）。$uid=0 为游客。 */
	public static function prizeState($uid = 0) {
		$s = VanityService::settings();
		$now = time();
		$number = isset($s['prize_number']) ? trim(strval($s['prize_number'])) : '';
		$round = max(1, intval(isset($s['prize_round']) ? $s['prize_round'] : 1));
		$winnerUid = intval(isset($s['prize_winner_uid']) ? $s['prize_winner_uid'] : 0);
		$start = intval(isset($s['prize_start']) ? $s['prize_start'] : 0);
		$end = intval(isset($s['prize_end']) ? $s['prize_end'] : 0);
		$state = array(
			'enabled' => !empty($s['prize_enabled']) && $number !== '',
			'title' => isset($s['prize_title']) && trim(strval($s['prize_title'])) !== '' ? trim(strval($s['prize_title'])) : '大奖靓号抽取',
			'number' => $number, 'number_id' => intval(isset($s['prize_number_id']) ? $s['prize_number_id'] : 0),
			'rarity' => 1, 'pattern_label' => '',
			'chance_bp' => max(0, min(10000, intval(isset($s['prize_chance_bp']) ? $s['prize_chance_bp'] : 100))),
			'cost' => max(0, intval(isset($s['prize_cost']) ? $s['prize_cost'] : 0)),
			'start' => $start, 'end' => $end, 'round' => $round,
			'winner_uid' => $winnerUid, 'winner_name' => '', 'winner_avatar_url' => '', 'winner_gid' => 0,
			'winner_group_icon_class' => '', 'winner_group_color' => '',
			'won_date' => intval(isset($s['prize_won_date']) ? $s['prize_won_date'] : 0),
			'participants' => 0, 'my_draw' => null, 'server_time' => $now,
			'status' => 'disabled',
			'extended_count' => 0, 'last_extend_date' => 0,
			'extra_enabled' => !empty($s['prize_extra_enabled']) ? 1 : 0,
			'extra_cost' => max(0, intval(isset($s['prize_extra_cost']) ? $s['prize_extra_cost'] : 0)),
			'extra_max' => max(0, min(99, intval(isset($s['prize_extra_max']) ? $s['prize_extra_max'] : 1))),
			'my_draw_count' => 0, 'my_extra_used' => 0, 'extra_remaining' => 0,
		);
		$state['chance_text'] = self::prizeChancePercentText($state['chance_bp']);
		if ($number !== '') {
			$row = null;
			try { $row = db_find_one('laity_vanity_numbers', array('number' => $number)); } catch (Throwable $e) {}
			if ($row) {
				$state['number_id'] = intval($row['id']);
				$state['rarity'] = max(1, min(5, intval($row['rarity'])));
				$state['pattern_label'] = strval($row['pattern_label']);
			} else {
				$a = VanityPatternService::analyze($number, $s);
				$state['rarity'] = $a['rarity'];
				$state['pattern_label'] = $a['label'];
			}
		}
		if ($winnerUid > 0) {
			$w = function_exists('user_read') ? user_read($winnerUid) : null;
			$state['winner_name'] = $w && !empty($w['display_name']) ? $w['display_name'] : ('用户' . $winnerUid);
			if ($w) {
				$state['winner_avatar_url'] = !empty($w['avatar_url']) ? $w['avatar_url'] : (function_exists('default_avatar_url') ? default_avatar_url() : '');
				$state['winner_gid'] = isset($w['gid']) ? intval($w['gid']) : 0;
				$state['winner_group_icon_class'] = isset($w['group_icon_class']) ? $w['group_icon_class'] : '';
				$state['winner_group_color'] = isset($w['group_color']) ? $w['group_color'] : '';
			}
		}
		// 追加时间记录（前台「已延长至」提示）；rounds 表不可用时静默降级
		try {
			$roundRow = self::prizeRoundRow($round);
			if ($roundRow) {
				$state['extended_count'] = intval($roundRow['extended_count']);
				$state['last_extend_date'] = intval($roundRow['last_extend_date']);
			}
		} catch (Throwable $e) {}
		if (self::ensurePrizeTable()) {
			try {
				$c = db_sql_find_one_prepared('SELECT COUNT(DISTINCT uid) AS c FROM ' . VanityService::table('laity_vanity_prize_draws') . ' WHERE round=?', array($round));
				$state['participants'] = $c ? intval($c['c']) : 0;
				if (intval($uid) > 0) {
					$mine = db_sql_find_prepared('SELECT * FROM ' . VanityService::table('laity_vanity_prize_draws') .
						' WHERE round=? AND uid=? ORDER BY draw_index ASC, id ASC', array($round, intval($uid)));
					if ($mine) {
						$state['my_draw'] = $mine[0];
						$state['my_draw_count'] = count($mine);
						foreach ($mine as $m) if (!empty($m['is_winner'])) $state['my_draw'] = $m;
					}
				}
			} catch (Throwable $e) {}
		}
		$state['my_extra_used'] = max(0, intval($state['my_draw_count']) - 1);
		$state['extra_remaining'] = $state['extra_enabled'] && intval($state['my_draw_count']) >= 1
			? max(0, intval($state['extra_max']) - intval($state['my_extra_used'])) : 0;
		if (!$state['enabled']) $state['status'] = 'disabled';
		elseif ($winnerUid > 0) $state['status'] = 'won';
		elseif ($start > 0 && $now < $start) $state['status'] = 'not_started';
		elseif ($end > 0 && $now > $end) $state['status'] = 'ended';
		else $state['status'] = 'running';
		return $state;
	}

	private static function prizeLockKey() { return 'laity_vanity_prize'; }

	/** 释放大奖锁定号码回未上架（仅当仍是大奖状态）。 */
	private static function releasePrizeNumber($numberId) {
		if (intval($numberId) <= 0) return;
		try {
			db_update('laity_vanity_numbers',
				array('id' => intval($numberId), 'status' => VanityService::STATUS_PRIZE),
				array('status' => VanityService::STATUS_UNLISTED, 'owner_uid' => 0, 'is_worn' => 0,
					'update_date' => time(), 'version+' => 1));
		} catch (Throwable $e) {}
	}

	/**
	 * 后台保存大奖设置（当前轮）。$input: enabled/title/number/start/end/chance_percent/cost
	 * + extra_enabled/extra_cost/extra_max（付费追加，缺省沿用现值）。
	 * 校验冲突明确报错且不落库；号码锁定为大奖状态，防商城/抽池/竞拍/发放拿走。
	 */
	public static function adminSavePrize($input, $actorUid) {
		if (!VanityService::acquireLock(self::prizeLockKey())) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			return self::adminSavePrizeLocked($input, $actorUid, 'admin_prize_save');
		} finally {
			VanityService::releaseLock(self::prizeLockKey());
		}
	}

	/** adminSavePrize 本体（调用方须已持大奖锁，编辑当前轮复用）。 */
	private static function adminSavePrizeLocked($input, $actorUid, $logAction) {
		$s = VanityService::settings(true);
		$enabled = !empty($input['enabled']) ? 1 : 0;
		$title = trim(strval(isset($input['title']) ? $input['title'] : ''));
		if ($title === '') $title = '大奖靓号抽取';
		$title = mb_substr($title, 0, 40);
		$number = trim(strval(isset($input['number']) ? $input['number'] : ''));
		$start = intval(isset($input['start']) ? $input['start'] : 0);
		$end = intval(isset($input['end']) ? $input['end'] : 0);
		$chancePct = isset($input['chance_percent']) && is_numeric($input['chance_percent']) ? floatval($input['chance_percent']) : -1;
		$cost = max(0, intval(isset($input['cost']) ? $input['cost'] : 0));
		$extraEnabled = isset($input['extra_enabled']) ? (!empty($input['extra_enabled']) ? 1 : 0)
			: (!empty($s['prize_extra_enabled']) ? 1 : 0);
		$extraCost = isset($input['extra_cost']) ? max(0, intval($input['extra_cost']))
			: max(0, intval(isset($s['prize_extra_cost']) ? $s['prize_extra_cost'] : 0));
		$extraMax = isset($input['extra_max']) ? max(0, min(99, intval($input['extra_max'])))
			: max(0, min(99, intval(isset($s['prize_extra_max']) ? $s['prize_extra_max'] : 1)));
		if ($chancePct < 0 || $chancePct > 100) return array('ok' => false, 'message' => '中奖概率必须是 0-100 之间的百分比，如 1 或 0.5');
		if ($start > 0 && $end > 0 && $end <= $start) return array('ok' => false, 'message' => '大奖活动结束时间必须晚于开始时间');
		if ($enabled && $number === '') return array('ok' => false, 'message' => '开启大奖活动必须填写大奖靓号');
		if ($number !== '' && !VanityPatternService::isValidNumber($number)) {
			return array('ok' => false, 'message' => '大奖靓号必须是 1-12 位数字');
		}
		$round = max(1, intval(isset($s['prize_round']) ? $s['prize_round'] : 1));
		$oldNumber = isset($s['prize_number']) ? trim(strval($s['prize_number'])) : '';
		$oldId = intval(isset($s['prize_number_id']) ? $s['prize_number_id'] : 0);
		$winnerUid = intval(isset($s['prize_winner_uid']) ? $s['prize_winner_uid'] : 0);
		if ($enabled && $winnerUid > 0) {
			return array('ok' => false, 'message' => '本轮大奖已被抽走，请先点「开启新一轮」再设置新大奖');
		}
		// 本轮已有人参与时不许换大奖号/改抽取费用（公平与记录一致性），标题/时间/概率/追加设置可改
		$participants = self::prizeRoundParticipants($round);
		if ($participants > 0 && $number !== $oldNumber) {
			return array('ok' => false, 'message' => '本轮已有 ' . $participants . ' 人参与，不能更换大奖靓号；请先开启新一轮');
		}
		if ($participants > 0 && $cost !== max(0, intval(isset($s['prize_cost']) ? $s['prize_cost'] : 0))) {
			return array('ok' => false, 'message' => '本轮已有 ' . $participants . ' 人参与，抽取费用已锁定不能修改（付费追加的价格可以改）');
		}
		$numberId = 0;
		if ($number !== '') {
			if ($enabled) {
				$lock = self::lockPrizeNumber($number, $number === $oldNumber);
				if (!empty($lock['error'])) return array('ok' => false, 'message' => $lock['error']);
				$numberId = intval($lock['id']);
			} else {
				$row = db_find_one('laity_vanity_numbers', array('number' => $number));
				$numberId = $row ? intval($row['id']) : 0;
			}
		}
		// 换号或关闭活动：释放旧大奖锁定（已被抽走的不动）
		if ($oldId > 0 && $oldId !== $numberId) self::releasePrizeNumber($oldId);
		if (!$enabled && $numberId > 0) self::releasePrizeNumber($numberId);
		VanityService::saveSettings(array(
			'prize_enabled' => $enabled, 'prize_title' => $title,
			'prize_number' => $number, 'prize_number_id' => $numberId,
			'prize_start' => $start, 'prize_end' => $end,
			'prize_chance_bp' => intval(round($chancePct * 100)), 'prize_cost' => $cost,
			'prize_extra_enabled' => $extraEnabled, 'prize_extra_cost' => $extraCost,
			'prize_extra_max' => $extraMax,
		));
		self::syncCurrentPrizeRoundRow();
		VanityService::log(0, $actorUid, $logAction, $numberId, $number, $cost,
			'第' . $round . '轮 ' . ($enabled ? '开启' : '关闭') . ' 概率' . self::prizeChancePercentText(intval(round($chancePct * 100)))
			. '% 费用' . $cost . ($extraEnabled ? ' 付费追加开启（' . $extraCost . '/次，最多' . $extraMax . '次）' : ' 付费追加关闭'));
		return array('ok' => true, 'message' => '大奖活动设置已保存', 'prize' => self::prizeState(0));
	}

	/**
	 * 追加活动时间：快捷秒数或自定义新结束时间。
	 * 当前轮进行中=延长结束；已结束/未开启未中奖=重新开放（已参与者仍不能重抽）；
	 * 旧轮已结束未中奖=切回该轮重新开放（当前轮快照保留）；已中奖不可延长。
	 */
	public static function adminPrizeExtend($round, $seconds, $customEnd, $actorUid) {
		$round = max(1, intval($round));
		$seconds = intval($seconds);
		$customEnd = intval($customEnd);
		if ($customEnd <= 0 && !in_array($seconds, array(1800, 3600, 10800, 86400), true)) {
			return array('ok' => false, 'message' => '请选择追加时长（30分钟/1小时/3小时/1天）或填写新的结束时间');
		}
		if (!VanityService::acquireLock(self::prizeLockKey())) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			self::backfillPrizeRounds();
			$row = self::prizeRoundRow($round);
			if (!$row) return array('ok' => false, 'message' => '第 ' . $round . ' 轮不存在');
			if (intval($row['winner_uid']) > 0) {
				return array('ok' => false, 'message' => '第 ' . $round . ' 轮大奖已被抽走，不能追加时间，请开启新一轮');
			}
			$number = trim(strval($row['number']));
			if ($number === '') return array('ok' => false, 'message' => '第 ' . $round . ' 轮还没设置大奖靓号，请先编辑填写后再追加时间');
			$now = time();
			$oldEnd = intval($row['end_date']);
			$s = VanityService::settings(true);
			$current = max(1, intval(isset($s['prize_round']) ? $s['prize_round'] : 1));
			$isCurrent = $round === $current;
			if ($isCurrent && $oldEnd === 0 && !empty($row['enabled'])) {
				return array('ok' => false, 'message' => '本轮不限结束时间，无需追加；如需设结束时间请在编辑里填写');
			}
			$base = $oldEnd > $now ? $oldEnd : $now;
			$newEnd = $customEnd > 0 ? $customEnd : $base + $seconds;
			if ($newEnd <= $now) return array('ok' => false, 'message' => '新的结束时间必须晚于现在');
			if (intval($row['start_date']) > 0 && $newEnd <= intval($row['start_date'])) {
				return array('ok' => false, 'message' => '新的结束时间必须晚于开始时间');
			}
			$wasStatus = self::prizeRoundStatus($row, $current, $now);
			$reopen = $wasStatus === 'ended' || $wasStatus === 'disabled' || !$isCurrent;
			// 重新开放/切回旧轮：先快照当前轮并释放其大奖锁定，再锁定本轮号码（冲突明确报错）
			if (!$isCurrent) {
				self::syncCurrentPrizeRoundRow();
				$curId = intval(isset($s['prize_number_id']) ? $s['prize_number_id'] : 0);
				if ($curId > 0 && $curId !== intval($row['number_id'])) self::releasePrizeNumber($curId);
			}
			$lock = self::lockPrizeNumber($number, true);
			if (!empty($lock['error'])) return array('ok' => false, 'message' => $lock['error']);
			$numberId = intval($lock['id']);
			VanityService::saveSettings(array(
				'prize_round' => $round, 'prize_enabled' => 1,
				'prize_title' => trim(strval($row['title'])) !== '' ? strval($row['title']) : '大奖靓号抽取',
				'prize_number' => $number, 'prize_number_id' => $numberId,
				'prize_start' => intval($row['start_date']), 'prize_end' => $newEnd,
				'prize_chance_bp' => intval($row['chance_bp']), 'prize_cost' => intval($row['cost']),
				'prize_winner_uid' => 0, 'prize_won_date' => 0,
				'prize_extra_enabled' => !empty($row['extra_enabled']) ? 1 : 0,
				'prize_extra_cost' => intval(isset($row['extra_cost']) ? $row['extra_cost'] : 0),
				'prize_extra_max' => intval(isset($row['extra_max']) ? $row['extra_max'] : 1),
			));
			self::prizeRoundUpsert($round, array(
				'enabled' => 1, 'end_date' => $newEnd, 'number_id' => $numberId,
				'extended_count' => intval($row['extended_count']) + 1, 'last_extend_date' => $now,
			));
			$detail = '第' . $round . '轮' . ($reopen ? '重新开放，' : '')
				. '结束时间 ' . ($oldEnd > 0 ? date('Y-m-d H:i', $oldEnd) : '不限')
				. ' 追加至 ' . date('Y-m-d H:i', $newEnd)
				. '（第' . (intval($row['extended_count']) + 1) . '次追加）';
			VanityService::log(0, $actorUid, $reopen ? 'admin_prize_reopen' : 'admin_prize_extend',
				$numberId, $number, 0, $detail);
			return array('ok' => true, 'message' => '第 ' . $round . ' 轮已' . ($reopen ? '重新开放' : '追加时间')
				. '，结束时间 ' . date('Y-m-d H:i', $newEnd), 'prize' => self::prizeState(0));
		} finally {
			VanityService::releaseLock(self::prizeLockKey());
		}
	}

	/**
	 * 编辑每一轮。规则：未开始全可改；有人参与后大奖号/抽取费用锁定；
	 * 已中奖只可改标题备注；旧轮编辑只改快照（不影响当前活动），重开走追加时间。
	 * 缺失字段（表单禁用未提交）沿用原值。
	 */
	public static function adminPrizeEditRound($round, $input, $actorUid) {
		$round = max(1, intval($round));
		if (!VanityService::acquireLock(self::prizeLockKey())) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			self::backfillPrizeRounds();
			$row = self::prizeRoundRow($round);
			if (!$row) return array('ok' => false, 'message' => '第 ' . $round . ' 轮不存在');
			$s = VanityService::settings(true);
			$current = max(1, intval(isset($s['prize_round']) ? $s['prize_round'] : 1));
			$title = isset($input['title']) ? mb_substr(trim(strval($input['title'])), 0, 40) : strval($row['title']);
			if ($title === '') $title = '大奖靓号抽取';
			if (intval($row['winner_uid']) > 0) {
				// 已中奖：只允许改标题备注，其余字段与原值不同直接拦截
				self::prizeRoundUpsert($round, array('title' => $title));
				if ($round === $current) VanityService::saveSettings(array('prize_title' => $title));
				VanityService::log(0, $actorUid, 'admin_prize_edit_round', intval($row['number_id']),
					strval($row['number']), 0, '第' . $round . '轮已中奖，修改标题备注为「' . $title . '」');
				return array('ok' => true, 'message' => '第 ' . $round . ' 轮标题备注已保存（已中奖轮次其余内容只读）');
			}
			$number = isset($input['number']) ? trim(strval($input['number'])) : strval($row['number']);
			$start = isset($input['start']) ? intval($input['start']) : intval($row['start_date']);
			$end = isset($input['end']) ? intval($input['end']) : intval($row['end_date']);
			$chancePct = isset($input['chance_percent']) && is_numeric($input['chance_percent'])
				? floatval($input['chance_percent']) : intval($row['chance_bp']) / 100;
			$cost = isset($input['cost']) ? max(0, intval($input['cost'])) : intval($row['cost']);
			$extraEnabled = isset($input['extra_enabled']) ? (!empty($input['extra_enabled']) ? 1 : 0)
				: (!empty($row['extra_enabled']) ? 1 : 0);
			$extraCost = isset($input['extra_cost']) ? max(0, intval($input['extra_cost']))
				: intval(isset($row['extra_cost']) ? $row['extra_cost'] : 0);
			$extraMax = isset($input['extra_max']) ? max(0, min(99, intval($input['extra_max'])))
				: intval(isset($row['extra_max']) ? $row['extra_max'] : 1);
			$enabled = isset($input['enabled']) ? (!empty($input['enabled']) ? 1 : 0) : (!empty($row['enabled']) ? 1 : 0);
			if ($chancePct < 0 || $chancePct > 100) return array('ok' => false, 'message' => '中奖概率必须是 0-100 之间的百分比，如 1 或 0.5');
			if ($start > 0 && $end > 0 && $end <= $start) return array('ok' => false, 'message' => '结束时间必须晚于开始时间');
			if ($number !== '' && !VanityPatternService::isValidNumber($number)) {
				return array('ok' => false, 'message' => '大奖靓号必须是 1-12 位数字');
			}
			$participants = self::prizeRoundParticipants($round);
			if ($participants > 0 && $number !== strval($row['number'])) {
				return array('ok' => false, 'message' => '第 ' . $round . ' 轮已有 ' . $participants . ' 人参与，大奖靓号已锁定不能更换');
			}
			if ($participants > 0 && $cost !== intval($row['cost'])) {
				return array('ok' => false, 'message' => '第 ' . $round . ' 轮已有 ' . $participants . ' 人参与，抽取费用已锁定不能修改（付费追加的价格可以改）');
			}
			if ($round === $current) {
				// 当前轮编辑走保存本体（号码锁定/释放/settings 同步/日志都在里面）
				return self::adminSavePrizeLocked(array(
					'enabled' => $enabled, 'title' => $title, 'number' => $number,
					'start' => $start, 'end' => $end, 'chance_percent' => $chancePct, 'cost' => $cost,
					'extra_enabled' => $extraEnabled, 'extra_cost' => $extraCost, 'extra_max' => $extraMax,
				), $actorUid, 'admin_prize_edit_round');
			}
			// 旧轮：只改快照；号码不锁定（重开时再校验冲突），enabled 不生效
			$numberId = intval($row['number_id']);
			if ($number !== strval($row['number'])) {
				$numRow = $number !== '' ? db_find_one('laity_vanity_numbers', array('number' => $number)) : null;
				$numberId = $numRow ? intval($numRow['id']) : 0;
			}
			self::prizeRoundUpsert($round, array(
				'title' => $title, 'number' => $number, 'number_id' => $numberId,
				'start_date' => $start, 'end_date' => $end,
				'chance_bp' => intval(round($chancePct * 100)), 'cost' => $cost,
				'extra_enabled' => $extraEnabled, 'extra_cost' => $extraCost, 'extra_max' => $extraMax,
			));
			VanityService::log(0, $actorUid, 'admin_prize_edit_round', $numberId, $number, $cost,
				'编辑第' . $round . '轮（旧轮快照）：概率' . self::prizeChancePercentText(intval(round($chancePct * 100)))
				. '% 费用' . $cost . ' 时间' . ($start > 0 ? date('Y-m-d H:i', $start) : '立即')
				. '~' . ($end > 0 ? date('Y-m-d H:i', $end) : '不限'));
			return array('ok' => true, 'message' => '第 ' . $round . ' 轮已保存（旧轮快照，追加时间可重新开放）');
		} finally {
			VanityService::releaseLock(self::prizeLockKey());
		}
	}

	/** 开启新一轮：轮次取历史最大+1（防切回旧轮后撞号），旧轮快照/记录保留，活动先关闭。 */
	public static function adminPrizeNewRound($actorUid) {
		if (!VanityService::acquireLock(self::prizeLockKey())) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			self::backfillPrizeRounds();
			$s = VanityService::settings(true);
			$round = max(1, intval(isset($s['prize_round']) ? $s['prize_round'] : 1));
			$oldId = intval(isset($s['prize_number_id']) ? $s['prize_number_id'] : 0);
			$oldNumber = isset($s['prize_number']) ? trim(strval($s['prize_number'])) : '';
			$maxRound = $round;
			try {
				$m = db_sql_find_one_prepared('SELECT MAX(round) AS m FROM ' . VanityService::table('laity_vanity_prize_rounds'), array());
				if ($m) $maxRound = max($maxRound, intval($m['m']));
				if (self::ensurePrizeTable()) {
					$m = db_sql_find_one_prepared('SELECT MAX(round) AS m FROM ' . VanityService::table('laity_vanity_prize_draws'), array());
					if ($m) $maxRound = max($maxRound, intval($m['m']));
				}
			} catch (Throwable $e) {}
			$newRound = $maxRound + 1;
			self::syncCurrentPrizeRoundRow();
			if ($oldId > 0) self::releasePrizeNumber($oldId);
			VanityService::saveSettings(array(
				'prize_round' => $newRound, 'prize_enabled' => 0,
				'prize_number' => '', 'prize_number_id' => 0,
				'prize_winner_uid' => 0, 'prize_won_date' => 0,
				'prize_start' => 0, 'prize_end' => 0,
			));
			self::syncCurrentPrizeRoundRow();
			VanityService::log(0, $actorUid, 'admin_prize_new_round', $oldId, $oldNumber, 0,
				'开启第' . $newRound . '轮，旧轮参与记录保留');
			return array('ok' => true, 'message' => '已开启第 ' . $newRound . ' 轮：请填写新的大奖靓号并开启活动后保存');
		} finally {
			VanityService::releaseLock(self::prizeLockKey());
		}
	}

	/** 后台参与记录：$round=0 全部轮次；返回 list/total/rounds（轮次下拉）。 */
	public static function adminPrizeRecords($round, $page, $perPage = 20) {
		$out = array('list' => array(), 'total' => 0, 'rounds' => array());
		if (!self::ensurePrizeTable()) return $out;
		try {
			$rs = db_sql_find_prepared('SELECT DISTINCT round FROM ' . VanityService::table('laity_vanity_prize_draws') . ' ORDER BY round DESC', array());
			if ($rs) foreach ($rs as $r) $out['rounds'][] = intval($r['round']);
			$where = ''; $params = array();
			if (intval($round) > 0) { $where = ' WHERE round=?'; $params[] = intval($round); }
			$c = db_sql_find_one_prepared('SELECT COUNT(*) AS c FROM ' . VanityService::table('laity_vanity_prize_draws') . $where, $params);
			$out['total'] = $c ? intval($c['c']) : 0;
			$offset = (max(1, intval($page)) - 1) * intval($perPage);
			$list = db_sql_find_prepared('SELECT * FROM ' . VanityService::table('laity_vanity_prize_draws') . $where .
				' ORDER BY id DESC LIMIT ' . intval($offset) . ',' . intval($perPage), $params);
			$out['list'] = $list ? $list : array();
			foreach ($out['list'] as &$row) {
				$u = function_exists('user_read') ? user_read(intval($row['uid'])) : null;
				$row['display_name'] = $u && !empty($u['display_name']) ? $u['display_name'] : ('用户' . intval($row['uid']));
				$row['username'] = $u && !empty($u['username']) ? $u['username'] : '';
			}
			unset($row);
		} catch (Throwable $e) { error_log('[laity_vanity] prize records failed: ' . $e->getMessage()); }
		return $out;
	}

	/** 给大奖参与/中奖行补用户展示资料（头像/昵称/用户组），已删/封禁行已在查询层排除。 */
	private static function hydratePrizeRows($rows, $viewerUid = 0) {
		if (empty($rows)) return array();
		$uids = array();
		foreach ($rows as $r) $uids[] = intval($r['uid']);
		$uids = array_values(array_unique(array_filter($uids)));
		$users = array();
		if ($uids && function_exists('user_find_by_uids')) {
			$found = user_find_by_uids(implode(',', $uids));
			if (is_array($found)) foreach ($found as $u) $users[intval($u['uid'])] = $u;
		}
		$out = array();
		foreach ($rows as $r) {
			$uid = intval($r['uid']);
			$u = isset($users[$uid]) ? $users[$uid] : null;
			if (empty($u)) continue;
			if (!empty($u['ban_type']) && intval($u['ban_type']) >= 2) continue;
			$out[] = array(
				'id' => intval($r['id']), 'round' => intval($r['round']), 'uid' => $uid,
				'display_name' => !empty($u['display_name']) ? $u['display_name'] : ('用户' . $uid),
				'avatar_url' => !empty($u['avatar_url']) ? $u['avatar_url'] : (function_exists('default_avatar_url') ? default_avatar_url() : ''),
				'gid' => isset($u['gid']) ? intval($u['gid']) : 0,
				'group_icon_class' => isset($u['group_icon_class']) ? $u['group_icon_class'] : '',
				'group_color' => isset($u['group_color']) ? $u['group_color'] : '',
				'number' => strval($r['number']), 'is_winner' => !empty($r['is_winner']) ? 1 : 0,
				'is_extra' => !empty($r['is_extra']) ? 1 : 0,
				'draw_index' => intval(isset($r['draw_index']) ? $r['draw_index'] : 0),
				'rarity' => isset($r['rarity']) && $r['rarity'] !== null ? max(1, min(5, intval($r['rarity']))) : 1,
				'pattern_label' => isset($r['pattern_label']) && $r['pattern_label'] !== null ? strval($r['pattern_label']) : '',
				'create_date' => intval($r['create_date']),
				'time_text' => self::relativeTime(intval($r['create_date'])),
				'is_me' => intval($viewerUid) > 0 && intval($viewerUid) === $uid ? 1 : 0,
			);
		}
		return $out;
	}

	/** 前台本轮抽奖人员：最新在前，分页；已删用户与封禁账号（ban_type>=2）在查询层排除，总数口径一致。 */
	public static function prizeParticipants($round, $page = 1, $perPage = 24, $viewerUid = 0) {
		$out = array('list' => array(), 'total' => 0, 'people_total' => 0, 'page' => max(1, intval($page)), 'per_page' => max(1, min(60, intval($perPage))));
		if (!self::ensurePrizeTable()) return $out;
		try {
			$from = VanityService::table('laity_vanity_prize_draws') . ' d INNER JOIN ' .
				VanityService::table('user') . ' u ON u.uid=d.uid WHERE d.round=? AND u.ban_type<2';
			$c = db_sql_find_one_prepared('SELECT COUNT(*) AS c, COUNT(DISTINCT d.uid) AS people FROM ' . $from, array(intval($round)));
			$out['total'] = $c ? intval($c['c']) : 0;
			$out['people_total'] = $c ? intval($c['people']) : 0;
			$pages = max(1, intval(ceil($out['total'] / $out['per_page'])));
			if ($out['page'] > $pages) $out['page'] = $pages;
			$offset = ($out['page'] - 1) * $out['per_page'];
			$rows = db_sql_find_prepared(
				'SELECT d.id, d.round, d.uid, d.number, d.is_winner, d.is_extra, d.draw_index, d.create_date, n.rarity, n.pattern_label FROM ' .
				VanityService::table('laity_vanity_prize_draws') . ' d INNER JOIN ' .
				VanityService::table('user') . ' u ON u.uid=d.uid LEFT JOIN ' .
				VanityService::table('laity_vanity_numbers') . ' n ON n.number=d.number' .
				' WHERE d.round=? AND u.ban_type<2 ORDER BY d.id DESC LIMIT ' . intval($offset) . ',' . intval($out['per_page']),
				array(intval($round)));
			$out['list'] = self::hydratePrizeRows($rows ? $rows : array(), $viewerUid);
		} catch (Throwable $e) { error_log('[laity_vanity] prize participants failed: ' . $e->getMessage()); }
		return $out;
	}

	/** 历届中奖人（排除指定轮次，避免与本轮中奖卡重复），最新轮次在前。 */
	public static function prizePastWinners($excludeRound, $limit = 10, $viewerUid = 0) {
		if (!self::ensurePrizeTable()) return array();
		try {
			$rows = db_sql_find_prepared(
				'SELECT d.id, d.round, d.uid, d.number, d.is_winner, d.is_extra, d.draw_index, d.create_date, n.rarity, n.pattern_label FROM ' .
				VanityService::table('laity_vanity_prize_draws') . ' d INNER JOIN ' .
				VanityService::table('user') . ' u ON u.uid=d.uid LEFT JOIN ' .
				VanityService::table('laity_vanity_numbers') . ' n ON n.number=d.number' .
				' WHERE d.is_winner=1 AND d.round<>? AND u.ban_type<2 ORDER BY d.round DESC, d.id DESC LIMIT ' .
				intval(max(1, min(30, intval($limit)))), array(intval($excludeRound)));
			return self::hydratePrizeRows($rows ? $rows : array(), $viewerUid);
		} catch (Throwable $e) {
			error_log('[laity_vanity] prize past winners failed: ' . $e->getMessage());
			return array();
		}
	}

	/**
	 * 前台抽大奖：每人每轮首次抽一次；$isExtra=true 为付费追加（已抽未中且后台开启，
	 * 每人最多追加 extra_max 次）。服务端时间窗+概率，首个中奖者得号活动结束。
	 * 全局锁串行化 + 幂等订单 + (round,uid,draw_index) 唯一键，重复点击不双扣。
	 */
	public static function drawPrize($uid, $isExtra = false) {
		$uid = intval($uid);
		$elig = VanityService::eligibility($uid);
		if (empty($elig['ok'])) return $elig;
		if (!self::ensurePrizeTable()) return array('ok' => false, 'message' => '大奖活动暂时不可用，请联系管理员');
		// 全局锁串行化抽取：防双抽、防两人同时中奖；费用扣款也在锁内
		if (!VanityService::acquireLock(self::prizeLockKey())) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			$state = self::prizeState($uid);
			if (!$state['enabled']) return array('ok' => false, 'message' => '大奖活动未开启');
			if ($state['status'] === 'won') {
				return array('ok' => false, 'message' => '大奖靓号 ' . $state['number'] . ' 已被 ' . $state['winner_name'] . ' 抽走，活动已结束');
			}
			if ($state['status'] === 'not_started') {
				return array('ok' => false, 'message' => '活动尚未开始，开始时间 ' . date('Y-m-d H:i', $state['start']));
			}
			if ($state['status'] === 'ended') return array('ok' => false, 'message' => '活动已结束');
			$myCount = intval($state['my_draw_count']);
			if (!empty($state['my_draw']) && !empty($state['my_draw']['is_winner'])) {
				return array('ok' => false, 'message' => '你已经抽中大奖靓号 ' . $state['number'] . ' 了');
			}
			if ($isExtra) {
				if (empty($state['extra_enabled'])) return array('ok' => false, 'message' => '本轮未开启付费追加抽奖');
				if ($myCount < 1) return array('ok' => false, 'message' => '请先完成本轮首次抽奖，未中奖后才能付费追加');
				if (intval($state['extra_remaining']) <= 0) {
					return array('ok' => false, 'message' => '你的付费追加次数已用完（每人最多追加 ' . intval($state['extra_max']) . ' 次）');
				}
			} elseif ($myCount >= 1) {
				return array('ok' => false, 'message' => !empty($state['extra_enabled']) && intval($state['extra_remaining']) > 0
					? '你本轮已经抽过了，可以付费再抽一次'
					: '你本轮已经抽过了，每人只能抽一次');
			}
			$drawIndex = $myCount; // 0=首次，>=1=第 drawIndex 次追加
			$cost = $isExtra ? intval($state['extra_cost']) : intval($state['cost']);
			// 中奖将新增一个靓号：先查拥有上限，避免中奖发不出去（不消耗抽取机会）
			$maxOwn = intval(VanityService::settings()['shop_max_own']);
			if ($maxOwn > 0 && VanityService::ownCount($uid) >= $maxOwn) {
				return array('ok' => false, 'message' => '你的靓号数量已达上限 ' . $maxOwn . '，请先回收一个再来抽（本次不消耗机会）');
			}
			if ($cost > 0 && VanityService::balance($uid) < $cost) {
				return array('ok' => false, 'message' => VanityService::creditsTypeLabel() . '不足：'
					. ($isExtra ? '付费追加抽一次' : '抽一次') . '需要 ' . $cost . '，当前余额 ' . VanityService::balance($uid)
					. '（未扣费、不消耗机会）');
			}
			$row = db_find_one('laity_vanity_numbers', array('number' => $state['number']));
			if (empty($row) || intval($row['status']) !== VanityService::STATUS_PRIZE) {
				return array('ok' => false, 'message' => '大奖靓号状态异常，请联系管理员');
			}
			// 确定性幂等订单：同人同轮同 draw_index 只可能有一笔，重复点击防双扣
			$idem = hash('sha256', $uid . '|prize_draw|' . $state['round'] . '|' . $drawIndex);
			$order = VanityService::findOrderByIdem($idem);
			if ($order && $order['status'] === 'paid') {
				return array('ok' => false, 'message' => '这次抽奖已经处理过了，请勿重复点击');
			}
			if (!$order) {
				$order = VanityService::createOrder($uid, 'prize_draw', -$cost, $idem, intval($row['id']), $state['number'],
					array('round' => $state['round'], 'extra' => $isExtra ? 1 : 0, 'draw_index' => $drawIndex));
				if (empty($order)) return array('ok' => false, 'message' => '订单创建失败，请重试');
			} else {
				VanityService::updateOrder($order['id'], 'pending');
			}
			$charge = VanityService::charge($uid, $cost, ($isExtra ? '大奖靓号付费追加抽取' : '大奖靓号抽取') . '（订单 ' . $order['order_no'] . '）');
			if (empty($charge['ok'])) {
				VanityService::updateOrder($order['id'], 'failed');
				return array('ok' => false, 'message' => isset($charge['message']) ? $charge['message'] : '扣费失败，未消耗抽取机会');
			}
			// 服务端安全随机：概率万分比，10000=100% 必中，0 必不中
			$won = $state['chance_bp'] > 0 && random_int(1, 10000) <= $state['chance_bp'];
			$inserted = false;
			try {
				$inserted = db_insert('laity_vanity_prize_draws', array(
					'round' => $state['round'], 'uid' => $uid, 'number' => $state['number'],
					'is_winner' => $won ? 1 : 0, 'cost' => $cost,
					'draw_index' => $drawIndex, 'is_extra' => $isExtra ? 1 : 0, 'create_date' => time(),
				));
			} catch (Throwable $e) { $inserted = false; }
			if (!$inserted) {
				// 唯一键拦截（并发/重复）：退费，不记参与
				if ($cost > 0) VanityService::refund($uid, $cost, '大奖抽取重复提交退款（订单 ' . $order['order_no'] . '）');
				VanityService::updateOrder($order['id'], 'refunded');
				return array('ok' => false, 'message' => '这次抽奖已经处理过了，重复扣费已退回，请勿重复点击');
			}
			if (!$won) {
				VanityService::updateOrder($order['id'], 'paid', array('round' => $state['round'], 'won' => 0,
					'extra' => $isExtra ? 1 : 0, 'draw_index' => $drawIndex));
				VanityService::log($uid, $uid, 'prize_draw', intval($row['id']), $state['number'], -$cost,
					'第' . $state['round'] . '轮' . ($isExtra ? '付费追加第' . $drawIndex . '次' : '') . '未中奖');
				return array('ok' => true, 'won' => false, 'number' => $state['number'], 'number_id' => intval($row['id']),
					'is_extra' => $isExtra ? 1 : 0,
					'message' => '差一点点，' . ($isExtra ? '追加抽奖' : '') . '未抽中大奖靓号 ' . $state['number'] . '，大奖还在等下一位幸运儿');
			}
			// 中奖发号：CAS 大奖状态->拥有，取得成本=抽取费用（回收不造币）
			$firstOwn = VanityService::ownCount($uid) === 0;
			$expireDays = intval(VanityService::settings()['default_expire_days']);
			$done = VanityService::transaction(function () use ($uid, $row, $cost, $firstOwn, $expireDays, $order, $state) {
				$a = db_update('laity_vanity_numbers',
					array('id' => intval($row['id']), 'status' => VanityService::STATUS_PRIZE),
					array('status' => VanityService::STATUS_OWNED, 'owner_uid' => $uid,
						'is_worn' => $firstOwn ? 1 : 0, 'source' => 'prize', 'acquired_price' => $cost,
						'acquired_date' => time(), 'expire_date' => $expireDays > 0 ? time() + $expireDays * 86400 : 0,
						'reminded_date' => 0, 'reserved_uid' => 0, 'reserved_until' => 0,
						'update_date' => time(), 'version+' => 1));
				if (!$a) return false;
				// 进最近抽中跑马灯（batch_id 前缀标识大奖）
				db_insert('laity_vanity_draw_logs', array(
					'uid' => $uid, 'order_id' => intval($order['id']), 'batch_id' => 'prize-' . $state['round'],
					'number_id' => intval($row['id']), 'number' => $state['number'], 'rarity' => intval($row['rarity']),
					'cost' => $cost, 'pity_before' => 0, 'pity_after' => 0, 'create_date' => time(),
				));
				return true;
			});
			if (!$done) {
				// 发号失败：删参与记录+退费，用户可重试，不吞机会
				try {
					db_exec_prepared('DELETE FROM ' . VanityService::table('laity_vanity_prize_draws') . ' WHERE round=? AND uid=? AND draw_index=?',
						array($state['round'], $uid, $drawIndex));
				} catch (Throwable $e) {}
				if ($cost > 0) VanityService::refund($uid, $cost, '大奖发号失败退款（订单 ' . $order['order_no'] . '）');
				VanityService::updateOrder($order['id'], 'refunded');
				return array('ok' => false, 'message' => '中奖发号失败，费用已退回且不消耗机会，请重试或联系管理员');
			}
			VanityService::saveSettings(array('prize_winner_uid' => $uid, 'prize_won_date' => time()));
			self::syncCurrentPrizeRoundRow();
			VanityService::updateOrder($order['id'], 'paid', array('round' => $state['round'], 'won' => 1,
				'extra' => $isExtra ? 1 : 0, 'draw_index' => $drawIndex));
			VanityService::clearDisplayCache($uid);
			VanityService::log($uid, $uid, 'prize_win', intval($row['id']), $state['number'], -$cost, '第' . $state['round'] . '轮' . ($isExtra ? '付费追加第' . $drawIndex . '次' : '') . '抽中大奖');
			VanityService::notify($uid, '恭喜抽中大奖靓号', '你抽中了大奖靓号 ' . $state['number'] . '，已发放到你的账号，可在「我的靓号」佩戴展示。');
			return array('ok' => true, 'won' => true, 'number' => $state['number'], 'number_id' => intval($row['id']),
				'is_extra' => $isExtra ? 1 : 0,
				'message' => '恭喜！你' . ($isExtra ? '付费追加' : '') . '抽中了大奖靓号 ' . $state['number']);
		} finally {
			VanityService::releaseLock(self::prizeLockKey());
		}
	}

	private static function releaseAll($ids, $uid) {
		foreach ($ids as $id) VanityService::releaseReservation(intval($id), intval($uid));
	}
}
