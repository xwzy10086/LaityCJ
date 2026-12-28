<?php
!defined('DEBUG') AND exit('Access Denied.');

/**
 * 靓号竞拍：出价冻结积分、被超越自动释放、防狙击延时、到期自动结算。
 * 冻结模型：出价时 CreditsService::sub 扣款冻结；被超越时 add 退回；
 * 成交时不再扣款（冻结款即成交款）。退款失败的出价标记 refund_pending 供后台重试。
 */
class VanityAuctionService {
	const STATUS_ACTIVE = 1;
	const STATUS_SETTLING = 2;
	const STATUS_SETTLED = 3;
	const STATUS_FAILED = 4; // 流拍/取消
	const BID_LEADING = 1;
	const BID_OUTBID = 2;
	const BID_WON = 3;
	const BID_LOST = 4;
	const BID_REFUND_PENDING = 5;

	public static function statusLabel($status) {
		$map = array(1 => '竞拍中', 2 => '结算中', 3 => '已成交', 4 => '已流拍/取消');
		return isset($map[intval($status)]) ? $map[intval($status)] : '未知';
	}

	private static function auctionLockKey($auctionId) { return 'laity_vanity_a_' . intval($auctionId); }

	private static $schemaReady = false;

	/** v1.0.9 用户上架竞拍字段幂等迁移（未点升级时首次用到竞拍也会自动补列）。 */
	public static function ensureSchema() {
		if (self::$schemaReady) return;
		self::$schemaReady = true;
		try {
			$cols = db_sql_find_prepared('SHOW COLUMNS FROM ' . VanityService::table('laity_vanity_auctions'));
			$have = array();
			foreach ((array)$cols as $c) $have[strval($c['Field'])] = true;
			if (empty($have['seller_uid'])) {
				db_exec('ALTER TABLE ' . VanityService::table('laity_vanity_auctions') .
					" ADD COLUMN `seller_uid` int(11) unsigned NOT NULL DEFAULT 0 AFTER `leader_uid`, ADD KEY `seller_status` (`seller_uid`,`status`)");
			}
			if (empty($have['seller_payout_status'])) {
				db_exec('ALTER TABLE ' . VanityService::table('laity_vanity_auctions') .
					" ADD COLUMN `seller_payout_status` tinyint(3) unsigned NOT NULL DEFAULT 0 AFTER `seller_uid`");
			}
		} catch (Throwable $e) {
			error_log('[laity_vanity] auction schema ensure failed: ' . $e->getMessage());
		}
	}

	private static function formatUserInfo($uid, $u) {
		$uid = intval($uid);
		if ($uid <= 0) return null;
		if (empty($u)) return array('uid' => $uid, 'display_name' => '用户' . $uid, 'avatar_url' => function_exists('default_avatar_url') ? default_avatar_url() : '', 'gid' => 0, 'group_icon_class' => '', 'group_color' => '', 'profile_url' => function_exists('user_url') ? user_url($uid) : '');
		return array(
			'uid' => $uid,
			'display_name' => !empty($u['display_name']) ? $u['display_name'] : ('用户' . $uid),
			'avatar_url' => !empty($u['avatar_url']) ? $u['avatar_url'] : (function_exists('default_avatar_url') ? default_avatar_url() : ''),
			'gid' => isset($u['gid']) ? intval($u['gid']) : 0,
			'group_icon_class' => isset($u['group_icon_class']) ? $u['group_icon_class'] : '',
			'group_color' => isset($u['group_color']) ? $u['group_color'] : '',
			'profile_url' => function_exists('user_url') ? user_url($uid) : '',
		);
	}

	private static function userInfo($uid) {
		$uid = intval($uid);
		if ($uid <= 0) return null;
		return self::formatUserInfo($uid, user_read($uid));
	}

	/** 批量预取出价人/卖家资料（去重后一次走核心批量接口，避免列表 N+1）。 */
	private static function userInfos($uids) {
		$uids = array_values(array_unique(array_filter(array_map('intval', (array)$uids))));
		if (empty($uids)) return array();
		$users = function_exists('user_find_by_uids') ? user_find_by_uids(implode(',', $uids)) : array();
		$out = array();
		foreach ($uids as $uid) $out[$uid] = self::formatUserInfo($uid, isset($users[$uid]) ? $users[$uid] : null);
		return $out;
	}

	private static function numberRows($ids) {
		$ids = array_values(array_unique(array_filter(array_map('intval', (array)$ids))));
		if (empty($ids)) return array();
		$rows = db_sql_find_prepared('SELECT * FROM ' . VanityService::table('laity_vanity_numbers') .
			' WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
		$out = array();
		foreach ((array)$rows as $row) $out[intval($row['id'])] = $row;
		return $out;
	}

	/** 竞拍公开数据（卡片初始渲染与实时轮询共用，只含公开字段）。 */
	public static function publicData($row, $users = null) {
		$leaderUid = intval($row['leader_uid']);
		$sellerUid = isset($row['seller_uid']) ? intval($row['seller_uid']) : 0;
		$current = intval($row['current_price']);
		return array(
			'id' => intval($row['id']),
			'number' => strval($row['number']),
			'status' => intval($row['status']),
			'status_label' => self::statusLabel($row['status']),
			'start_price' => intval($row['start_price']),
			'step' => intval($row['step']),
			'buyout_price' => intval($row['buyout_price']),
			'current_price' => $current,
			'display_price' => $leaderUid > 0 ? $current : intval($row['start_price']),
			'min_bid' => $leaderUid > 0 ? $current + intval($row['step']) : intval($row['start_price']),
			'leader_uid' => $leaderUid,
			'leader' => $users !== null ? (isset($users[$leaderUid]) ? $users[$leaderUid] : null) : self::userInfo($leaderUid),
			'seller_uid' => $sellerUid,
			'seller' => $users !== null ? (isset($users[$sellerUid]) ? $users[$sellerUid] : null) : self::userInfo($sellerUid),
			'starts_date' => intval($row['starts_date']),
			'ends_date' => intval($row['ends_date']),
			'winner_uid' => intval($row['winner_uid']),
			'server_time' => time(),
		);
	}

	/** 实时轮询：先结算到期场次，再返回指定竞拍的最新公开状态。 */
	public static function poll($ids) {
		self::ensureSchema();
		self::settleExpired(20);
		$ids = array_slice(array_values(array_unique(array_filter(array_map('intval', (array)$ids)))), 0, 20);
		if (empty($ids)) return array();
		$rows = db_sql_find_prepared('SELECT * FROM ' . VanityService::table('laity_vanity_auctions') .
			' WHERE id IN (' . implode(',', $ids) . ')');
		$rows = (array)$rows;
		$uids = array();
		foreach ($rows as $row) { $uids[] = intval($row['leader_uid']); $uids[] = isset($row['seller_uid']) ? intval($row['seller_uid']) : 0; }
		$users = self::userInfos($uids);
		$out = array();
		foreach ($rows as $row) $out[] = self::publicData($row, $users);
		return $out;
	}

	public static function create($numberId, $startPrice, $step, $buyoutPrice, $startsAt, $endsAt, $actorUid) {
		self::ensureSchema();
		$s = VanityService::settings();
		if (empty($s['auction_enabled'])) return array('ok' => false, 'message' => '竞拍已关闭');
		$row = db_find_one('laity_vanity_numbers', array('id' => intval($numberId)));
		if (empty($row)) return array('ok' => false, 'message' => '号码不存在');
		if (!in_array(intval($row['status']), array(VanityService::STATUS_UNLISTED, VanityService::STATUS_SHOP, VanityService::STATUS_DRAW, VanityService::STATUS_RECYCLED), true)) {
			return array('ok' => false, 'message' => '该号码当前状态不可竞拍：' . VanityService::statusLabel($row['status']));
		}
		$startPrice = max(1, intval($startPrice));
		$step = max(1, intval($step));
		$buyoutPrice = max(0, intval($buyoutPrice));
		if ($buyoutPrice > 0 && $buyoutPrice <= $startPrice) return array('ok' => false, 'message' => '一口价必须高于起拍价');
		$startsAt = intval($startsAt) > 0 ? intval($startsAt) : time();
		$endsAt = intval($endsAt);
		if ($endsAt <= max(time(), $startsAt)) return array('ok' => false, 'message' => '结束时间必须晚于开始时间');
		$affected = db_update('laity_vanity_numbers',
			array('id' => intval($numberId), 'status' => intval($row['status'])),
			array('status' => VanityService::STATUS_AUCTION, 'owner_uid' => 0, 'is_worn' => 0, 'update_date' => time(), 'version+' => 1));
		if (!$affected) return array('ok' => false, 'message' => '创建失败，号码状态已变化');
		$id = db_insert('laity_vanity_auctions', array(
			'number_id' => intval($numberId), 'number' => $row['number'], 'status' => self::STATUS_ACTIVE,
			'start_price' => $startPrice, 'step' => $step, 'buyout_price' => $buyoutPrice,
			'current_price' => 0, 'leader_uid' => 0, 'seller_uid' => 0, 'seller_payout_status' => 0, 'starts_date' => $startsAt, 'ends_date' => $endsAt,
			'extend_window' => intval($s['auction_extend_window']), 'extend_seconds' => intval($s['auction_extend_seconds']),
			'winner_uid' => 0, 'created_by' => intval($actorUid), 'create_date' => time(), 'update_date' => time(),
		));
		if (!$id) {
			db_update('laity_vanity_numbers', array('id' => intval($numberId), 'status' => VanityService::STATUS_AUCTION),
				array('status' => intval($row['status']), 'update_date' => time(), 'version+' => 1));
			return array('ok' => false, 'message' => '竞拍创建失败');
		}
		VanityService::log(0, $actorUid, 'auction_create', $numberId, $row['number'], $startPrice, 'auction_id=' . intval($id));
		return array('ok' => true, 'message' => '竞拍已创建：' . $row['number'], 'id' => intval($id));
	}

	/** 用户上架自己已拥有的靓号竞拍（购买/抽到/发放均可）。 */
	public static function createUserAuction($uid, $numberId, $startPrice, $step, $buyoutPrice, $hours) {
		self::ensureSchema();
		$uid = intval($uid); $numberId = intval($numberId);
		$s = VanityService::settings();
		if (empty($s['auction_enabled'])) return array('ok' => false, 'message' => '竞拍已关闭');
		if (empty($s['user_auction_enabled'])) return array('ok' => false, 'message' => '用户上架竞拍已关闭');
		$elig = VanityService::eligibility($uid);
		if (empty($elig['ok'])) return $elig;
		$startPrice = intval($startPrice); $step = intval($step); $buyoutPrice = max(0, intval($buyoutPrice));
		$hours = intval($hours);
		$minStart = max(1, intval($s['user_auction_min_start']));
		$maxStart = intval($s['user_auction_max_start']);
		if ($startPrice < $minStart) return array('ok' => false, 'message' => '起拍价不能低于 ' . $minStart . ' ' . VanityService::creditsTypeLabel());
		if ($maxStart > 0 && $startPrice > $maxStart) return array('ok' => false, 'message' => '起拍价不能高于 ' . $maxStart . ' ' . VanityService::creditsTypeLabel());
		if ($step < 1) return array('ok' => false, 'message' => '加价幅度至少为 1');
		if ($buyoutPrice > 0 && $buyoutPrice <= $startPrice) return array('ok' => false, 'message' => '一口价必须高于起拍价');
		$maxHours = max(1, intval($s['user_auction_max_hours']));
		if ($hours < 1 || $hours > $maxHours) return array('ok' => false, 'message' => '竞拍时长须为 1-' . $maxHours . ' 小时');
		if (!VanityService::acquireLock(VanityService::userLockKey($uid))) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			$maxActive = intval($s['user_auction_max_active']);
			if ($maxActive > 0) {
				$active = intval(db_count('laity_vanity_auctions', array('seller_uid' => $uid, 'status' => self::STATUS_ACTIVE)));
				if ($active >= $maxActive) return array('ok' => false, 'message' => '同时上架竞拍最多 ' . $maxActive . ' 个，请先等现有竞拍结束');
			}
			$row = db_find_one('laity_vanity_numbers', array('id' => $numberId, 'owner_uid' => $uid, 'status' => VanityService::STATUS_OWNED));
			if (empty($row)) return array('ok' => false, 'message' => '该靓号不属于你，或已在竞拍/冻结中，不能上架');
			if (intval($row['expire_date']) > 0 && intval($row['expire_date']) < time()) {
				return array('ok' => false, 'message' => '该靓号已过期，请先续费再上架');
			}
			$now = time(); $endsAt = $now + $hours * 3600;
			// CAS 锁定号码：竞拍期间状态为竞拍中，自动摘下佩戴，不可佩戴/回收/转让/重复上架
			$affected = db_update('laity_vanity_numbers',
				array('id' => $numberId, 'owner_uid' => $uid, 'status' => VanityService::STATUS_OWNED),
				array('status' => VanityService::STATUS_AUCTION, 'is_worn' => 0, 'update_date' => $now, 'version+' => 1));
			if (!$affected) return array('ok' => false, 'message' => '上架失败，号码状态已变化');
			$id = db_insert('laity_vanity_auctions', array(
				'number_id' => $numberId, 'number' => $row['number'], 'status' => self::STATUS_ACTIVE,
				'start_price' => $startPrice, 'step' => $step, 'buyout_price' => $buyoutPrice,
				'current_price' => 0, 'leader_uid' => 0, 'seller_uid' => $uid, 'seller_payout_status' => 0,
				'starts_date' => $now, 'ends_date' => $endsAt,
				'extend_window' => intval($s['auction_extend_window']), 'extend_seconds' => intval($s['auction_extend_seconds']),
				'winner_uid' => 0, 'created_by' => $uid, 'create_date' => $now, 'update_date' => $now,
			));
			if (!$id) {
				db_update('laity_vanity_numbers', array('id' => $numberId, 'status' => VanityService::STATUS_AUCTION),
					array('status' => VanityService::STATUS_OWNED, 'update_date' => time(), 'version+' => 1));
				return array('ok' => false, 'message' => '上架竞拍失败，请重试');
			}
			VanityService::clearDisplayCache($uid);
			VanityService::log($uid, $uid, 'auction_user_create', $numberId, $row['number'], $startPrice, 'auction_id=' . intval($id));
			return array('ok' => true, 'message' => '已上架竞拍：靓号 ' . $row['number'] . '，成交后' . VanityService::creditsTypeLabel() . '将转入你的账户', 'id' => intval($id));
		} finally {
			VanityService::releaseLock(VanityService::userLockKey($uid));
		}
	}


	/**
	 * 编辑竞拍（后台管理员 / 卖家本人无人出价时）。
	 * 规则：仅进行中可编辑；已有出价时起拍价锁定（传不同值直接拒绝），
	 * 加价幅度只影响后续出价，一口价须高于当前价（无人出价时高于起拍价）或设 0 取消，
	 * 结束时间可延长、缩短不得早于当前时间+60 秒。无人出价时当前价展示随起拍价更新
	 * （publicData 的 display_price 取 start_price），无需改 current_price。
	 */
	public static function edit($auctionId, $actorUid, $startPrice, $step, $buyoutPrice, $endsAt, $isAdmin) {
		self::ensureSchema();
		$auctionId = intval($auctionId); $actorUid = intval($actorUid);
		if (!VanityService::acquireLock(self::auctionLockKey($auctionId))) return array('ok' => false, 'message' => '竞拍繁忙，请稍后重试');
		try {
			$auction = db_find_one('laity_vanity_auctions', array('id' => $auctionId));
			if (empty($auction)) return array('ok' => false, 'message' => '竞拍不存在');
			$sellerUid = isset($auction['seller_uid']) ? intval($auction['seller_uid']) : 0;
			if (!$isAdmin) {
				$s = VanityService::settings();
				if (empty($s['auction_enabled']) || empty($s['user_auction_enabled'])) return array('ok' => false, 'message' => '竞拍已关闭');
				if ($sellerUid <= 0 || $sellerUid !== $actorUid) return array('ok' => false, 'message' => '该竞拍不是你上架的');
				if (intval($auction['leader_uid']) > 0) return array('ok' => false, 'message' => '已有用户出价，不能再编辑上架信息');
			}
			if (intval($auction['status']) !== self::STATUS_ACTIVE) {
				return array('ok' => false, 'message' => '竞拍已' . self::statusLabel($auction['status']) . '，不可编辑');
			}
			$now = time();
			if (intval($auction['ends_date']) <= $now) {
				self::settleLocked($auction);
				return array('ok' => false, 'message' => '竞拍已到期结算，不可编辑');
			}
			$leaderUid = intval($auction['leader_uid']);
			$current = intval($auction['current_price']);
			$oldStart = intval($auction['start_price']); $oldStep = intval($auction['step']);
			$oldBuyout = intval($auction['buyout_price']); $oldEnds = intval($auction['ends_date']);
			$newStart = $startPrice === null ? $oldStart : intval($startPrice);
			$newStep = intval($step); $newBuyout = max(0, intval($buyoutPrice)); $newEnds = intval($endsAt);
			if ($leaderUid > 0 && $newStart !== $oldStart) {
				return array('ok' => false, 'message' => '已有用户出价，起拍价不可修改（当前起拍价 ' . $oldStart . '）');
			}
			if ($newStart < 1) return array('ok' => false, 'message' => '起拍价至少为 1');
			if ($newStep < 1) return array('ok' => false, 'message' => '加价幅度至少为 1');
			$priceFloor = $leaderUid > 0 ? $current : $newStart;
			if ($newBuyout > 0 && $newBuyout <= $priceFloor) {
				return array('ok' => false, 'message' => '一口价必须高于' . ($leaderUid > 0 ? '当前价 ' . $current : '起拍价 ' . $newStart) . '，或设为 0 取消一口价');
			}
			if ($newEnds <= $now + 60) return array('ok' => false, 'message' => '结束时间必须晚于当前时间至少 1 分钟');
			if ($newEnds <= intval($auction['starts_date'])) return array('ok' => false, 'message' => '结束时间必须晚于开始时间');
			if (!$isAdmin) {
				$s = VanityService::settings();
				$minStart = max(1, intval($s['user_auction_min_start']));
				$maxStart = intval($s['user_auction_max_start']);
				if ($newStart < $minStart) return array('ok' => false, 'message' => '起拍价不能低于 ' . $minStart . ' ' . VanityService::creditsTypeLabel());
				if ($maxStart > 0 && $newStart > $maxStart) return array('ok' => false, 'message' => '起拍价不能高于 ' . $maxStart . ' ' . VanityService::creditsTypeLabel());
				$maxHours = max(1, intval($s['user_auction_max_hours']));
				if ($newEnds - intval($auction['starts_date']) > $maxHours * 3600) {
					return array('ok' => false, 'message' => '竞拍总时长不能超过 ' . $maxHours . ' 小时');
				}
			}
			$changes = array();
			if ($newStart !== $oldStart) $changes[] = '起拍价 ' . $oldStart . '→' . $newStart;
			if ($newStep !== $oldStep) $changes[] = '加价幅度 ' . $oldStep . '→' . $newStep;
			if ($newBuyout !== $oldBuyout) $changes[] = '一口价 ' . ($oldBuyout > 0 ? $oldBuyout : '无') . '→' . ($newBuyout > 0 ? $newBuyout : '无');
			if ($newEnds !== $oldEnds) $changes[] = '结束时间 ' . date('Y-m-d H:i', $oldEnds) . '→' . date('Y-m-d H:i', $newEnds);
			if (empty($changes)) return array('ok' => true, 'message' => '没有改动', 'auction' => self::editData($auctionId, $oldStart, $oldStep, $oldBuyout, $current, $leaderUid, $oldEnds));
			$affected = db_update('laity_vanity_auctions',
				array('id' => $auctionId, 'status' => self::STATUS_ACTIVE, 'leader_uid' => $leaderUid, 'current_price' => $current),
				array('start_price' => $newStart, 'step' => $newStep, 'buyout_price' => $newBuyout,
					'ends_date' => $newEnds, 'update_date' => $now, 'version+' => 1));
			if (!$affected) return array('ok' => false, 'message' => '编辑失败，竞拍状态已变化，请刷新重试');
			$summary = implode('；', $changes);
			VanityService::log($sellerUid > 0 ? $sellerUid : $leaderUid, $actorUid, 'auction_edit',
				intval($auction['number_id']), $auction['number'], 0, 'auction_id=' . $auctionId . ' ' . $summary);
			if ($sellerUid > 0 && $sellerUid !== $actorUid) {
				VanityService::notify($sellerUid, '你的靓号竞拍已被管理员编辑', '靓号 ' . $auction['number'] . ' 竞拍信息已调整：' . $summary . '。');
			}
			if ($leaderUid > 0 && $leaderUid !== $actorUid) {
				VanityService::notify($leaderUid, '竞拍规则已更新', '靓号 ' . $auction['number'] . ' 竞拍信息已调整：' . $summary . '。你的当前出价不受影响。');
			}
			return array('ok' => true, 'message' => '竞拍已更新：' . $summary,
				'auction' => self::editData($auctionId, $newStart, $newStep, $newBuyout, $current, $leaderUid, $newEnds));
		} finally {
			VanityService::releaseLock(self::auctionLockKey($auctionId));
		}
	}

	/** 竞拍编辑保存后的实际值（无刷新保存回填表单与列表行用）。 */
	private static function editData($auctionId, $startPrice, $step, $buyoutPrice, $currentPrice, $leaderUid, $endsDate) {
		return array(
			'id' => intval($auctionId), 'start_price' => intval($startPrice), 'step' => intval($step),
			'buyout_price' => intval($buyoutPrice), 'current_price' => intval($currentPrice),
			'display_price' => intval($leaderUid) > 0 ? intval($currentPrice) : intval($startPrice),
			'leader_uid' => intval($leaderUid), 'ends_date' => intval($endsDate),
			'ends_text' => date('m-d H:i', intval($endsDate)),
			'ends_full_text' => date('Y-m-d H:i', intval($endsDate)),
			'ends_input' => date('Y-m-d\TH:i', intval($endsDate)),
		);
	}

	/** 卖家编辑自己上架的竞拍（仅无人出价时，规则见 edit）。 */
	public static function editUserAuction($uid, $auctionId, $startPrice, $step, $buyoutPrice, $endsAt) {
		return self::edit($auctionId, $uid, $startPrice, $step, $buyoutPrice, $endsAt, false);
	}

	/** 卖家取消自己的上架（已有出价不可取消）。 */
	public static function cancelUserAuction($uid, $auctionId) {
		self::ensureSchema();
		$auction = db_find_one('laity_vanity_auctions', array('id' => intval($auctionId)));
		if (empty($auction) || intval(isset($auction['seller_uid']) ? $auction['seller_uid'] : 0) !== intval($uid)) {
			return array('ok' => false, 'message' => '该竞拍不是你上架的');
		}
		if (intval($auction['leader_uid']) > 0) return array('ok' => false, 'message' => '已有用户出价，不能取消上架');
		return self::cancel(intval($auctionId), intval($uid), '卖家取消上架', true);
	}

	/** 我的上架竞拍（含进行中与最近结束）。 */
	public static function myAuctions($uid, $limit = 20) {
		self::ensureSchema();
		$list = db_find('laity_vanity_auctions', array('seller_uid' => intval($uid)), array('id' => -1), 1, max(1, intval($limit)));
		$list = $list ? $list : array();
		$users = self::userInfos(array_map(function ($row) { return intval($row['leader_uid']); }, $list));
		$numbers = self::numberRows(array_map(function ($row) { return intval($row['number_id']); }, $list));
		foreach ($list as &$row) {
			$row['leader'] = isset($users[intval($row['leader_uid'])]) ? $users[intval($row['leader_uid'])] : null;
			$row['number_row'] = isset($numbers[intval($row['number_id'])]) ? $numbers[intval($row['number_id'])] : array();
		}
		unset($row);
		return $list;
	}

	public static function get($auctionId) {
		$row = db_find_one('laity_vanity_auctions', array('id' => intval($auctionId)));
		if (!$row) return null;
		$number = db_find_one('laity_vanity_numbers', array('id' => intval($row['number_id'])));
		$row['number_row'] = $number ? $number : array();
		return $row;
	}

	public static function listActive($page = 1, $pagesize = 20) {
		self::ensureSchema();
		self::settleExpired(20);
		$total = intval(db_count('laity_vanity_auctions', array('status' => self::STATUS_ACTIVE)));
		$list = db_find('laity_vanity_auctions', array('status' => self::STATUS_ACTIVE),
			array('ends_date' => 1), max(1, intval($page)), $pagesize);
		$list = $list ? $list : array();
		$uids = array();
		foreach ($list as $row) { $uids[] = intval($row['leader_uid']); $uids[] = isset($row['seller_uid']) ? intval($row['seller_uid']) : 0; }
		$users = self::userInfos($uids);
		$numbers = self::numberRows(array_map(function ($row) { return intval($row['number_id']); }, $list));
		foreach ($list as &$row) {
			$row['number_row'] = isset($numbers[intval($row['number_id'])]) ? $numbers[intval($row['number_id'])] : array();
			$row['leader'] = isset($users[intval($row['leader_uid'])]) ? $users[intval($row['leader_uid'])] : null;
			$row['seller'] = isset($users[isset($row['seller_uid']) ? intval($row['seller_uid']) : 0]) ? $users[intval($row['seller_uid'])] : null;
		}
		unset($row);
		return array('list' => $list, 'total' => $total);
	}

	public static function bidHistory($auctionId, $limit = 20) {
		$list = db_find('laity_vanity_bids', array('auction_id' => intval($auctionId)),
			array('id' => -1), 1, max(1, intval($limit)));
		$list = $list ? $list : array();
		foreach ($list as &$bid) {
			$u = user_read(intval($bid['uid']));
			$bid['display_name'] = $u ? $u['display_name'] : ('用户' . intval($bid['uid']));
		}
		unset($bid);
		return $list;
	}

	public static function bid($uid, $auctionId, $amount, $clientIdem) {
		$uid = intval($uid); $auctionId = intval($auctionId); $amount = intval($amount);
		$s = VanityService::settings();
		if (empty($s['auction_enabled'])) return array('ok' => false, 'message' => '竞拍已关闭');
		$elig = VanityService::eligibility($uid);
		if (empty($elig['ok'])) return $elig;
		$idem = VanityService::idemKey($uid, 'bid_' . $auctionId, $clientIdem);
		$existingBid = db_find_one('laity_vanity_bids', array('idem_key' => $idem));
		if ($existingBid) return array('ok' => true, 'message' => '出价成功，当前价 ' . intval($existingBid['amount']), 'idempotent' => true);
		// 锁顺序固定：先用户锁后竞拍锁，避免死锁
		if (!VanityService::acquireLock(VanityService::userLockKey($uid))) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			if (!VanityService::acquireLock(self::auctionLockKey($auctionId))) return array('ok' => false, 'message' => '竞拍繁忙，请稍后重试');
			try {
				return self::bidLocked($uid, $auctionId, $amount, $idem);
			} finally {
				VanityService::releaseLock(self::auctionLockKey($auctionId));
			}
		} finally {
			VanityService::releaseLock(VanityService::userLockKey($uid));
		}
	}

	private static function bidLocked($uid, $auctionId, $amount, $idem) {
		$dup = db_find_one('laity_vanity_bids', array('idem_key' => $idem));
		if ($dup) return array('ok' => true, 'message' => '出价成功，当前价 ' . intval($dup['amount']), 'idempotent' => true);
		$auction = db_find_one('laity_vanity_auctions', array('id' => $auctionId));
		if (empty($auction) || intval($auction['status']) !== self::STATUS_ACTIVE) {
			return array('ok' => false, 'message' => '竞拍不存在或已结束');
		}
		$now = time();
		if ($now < intval($auction['starts_date'])) return array('ok' => false, 'message' => '竞拍尚未开始');
		if ($now >= intval($auction['ends_date'])) {
			self::settleLocked($auction);
			return array('ok' => false, 'message' => '竞拍已结束');
		}
		$leaderUid = intval($auction['leader_uid']);
		$current = intval($auction['current_price']);
		$sellerUid = isset($auction['seller_uid']) ? intval($auction['seller_uid']) : 0;
		if ($sellerUid > 0 && $sellerUid === $uid) return array('ok' => false, 'message' => '不能出价自己上架的竞拍');
		if ($leaderUid === $uid) return array('ok' => false, 'message' => '你已是当前最高出价者');
		$minBid = $leaderUid > 0 ? $current + intval($auction['step']) : intval($auction['start_price']);
		$buyout = intval($auction['buyout_price']);
		$isBuyout = $buyout > 0 && $amount >= $buyout;
		if ($isBuyout) $amount = $buyout;
		if ($amount < $minBid) return array('ok' => false, 'message' => '出价不能低于 ' . $minBid . ' ' . VanityService::creditsTypeLabel());
		$leadingCount = intval(db_count('laity_vanity_bids', array('uid' => $uid, 'status' => self::BID_LEADING)));
		if (intval(VanityService::settings()['shop_max_own']) > 0 &&
			VanityService::ownCount($uid) + $leadingCount >= intval(VanityService::settings()['shop_max_own'])) {
			return array('ok' => false, 'message' => '靓号拥有数量已达上限');
		}
		// 参与竞拍先判断金币是否足够：不够直接判参与失败，不冻结、不记出价。
		// 自己已是领先者时已冻结 current，追加只需差额（上方已拦截自抬价，此处保留差额口径防误判）。
		$alreadyFrozen = $leaderUid === $uid ? $current : 0;
		$need = $amount - $alreadyFrozen;
		$balance = VanityService::balance($uid);
		if ($balance < $need) {
			return array('ok' => false, 'message' => VanityService::creditsTypeLabel() . '不足，参与竞拍失败：本次出价需 ' . $amount . ' ' . VanityService::creditsTypeLabel() . '，当前余额 ' . $balance);
		}
		// 冻结出价款
		$charge = VanityService::charge($uid, $amount, '靓号竞拍冻结 ' . $auction['number'] . '（竞拍 #' . $auctionId . '）');
		if (empty($charge['ok'])) return array('ok' => false, 'message' => isset($charge['message']) ? $charge['message'] : '积分不足');
		$bidId = db_insert('laity_vanity_bids', array(
			'auction_id' => $auctionId, 'uid' => $uid, 'amount' => $amount,
			'status' => self::BID_LEADING, 'idem_key' => $idem, 'create_date' => $now,
		));
		if (!$bidId) {
			VanityService::refund($uid, $amount, '靓号竞拍出价失败退款 ' . $auction['number']);
			return array('ok' => false, 'message' => '出价失败，冻结积分已退回');
		}
		$endsAt = intval($auction['ends_date']);
		$extended = false;
		if (!$isBuyout && intval($auction['extend_window']) > 0 && $endsAt - $now <= intval($auction['extend_window'])) {
			$endsAt = $now + max(intval($auction['extend_seconds']), $endsAt - $now);
			$extended = true;
		}
		if ($isBuyout) $endsAt = $now;
		$affected = db_update('laity_vanity_auctions',
			array('id' => $auctionId, 'status' => self::STATUS_ACTIVE, 'current_price' => $current, 'leader_uid' => $leaderUid),
			array('current_price' => $amount, 'leader_uid' => $uid, 'ends_date' => $endsAt,
				'update_date' => $now, 'version+' => 1));
		if (!$affected) {
			db_update('laity_vanity_bids', array('id' => intval($bidId)), array('status' => self::BID_LOST));
			VanityService::refund($uid, $amount, '靓号竞拍出价失败退款 ' . $auction['number']);
			return array('ok' => false, 'message' => '出价失败，冻结积分已退回，请重试');
		}
		// 释放上一位出价者的冻结款
		if ($leaderUid > 0) {
			$prevBid = db_sql_find_one_prepared(
				'SELECT * FROM ' . VanityService::table('laity_vanity_bids') .
				' WHERE auction_id=? AND uid=? AND status=? ORDER BY id DESC LIMIT 1',
				array($auctionId, $leaderUid, self::BID_LEADING));
			if ($prevBid) {
				$refund = VanityService::refund($leaderUid, intval($prevBid['amount']),
					'靓号竞拍被超越退回冻结 ' . $auction['number'] . '（竞拍 #' . $auctionId . '）');
				db_update('laity_vanity_bids', array('id' => intval($prevBid['id'])),
					array('status' => !empty($refund['ok']) ? self::BID_OUTBID : self::BID_REFUND_PENDING));
				if (!empty($refund['ok'])) {
					VanityService::notify($leaderUid, '竞拍出价被超越', '靓号 ' . $auction['number'] . ' 已有更高出价 ' . $amount . '，你的冻结积分已退回。');
				}
			}
		}
		VanityService::log($uid, $uid, 'auction_bid', intval($auction['number_id']), $auction['number'], -$amount, 'auction_id=' . $auctionId);
		if ($sellerUid > 0 && $sellerUid !== $uid) {
			VanityService::notify($sellerUid, '你的靓号竞拍有新出价', '靓号 ' . $auction['number'] . ' 当前价已到 ' . $amount . ' ' . VanityService::creditsTypeLabel() . '。');
		}
		if ($isBuyout) {
			$fresh = db_find_one('laity_vanity_auctions', array('id' => $auctionId));
			self::settleLocked($fresh);
			$after = db_find_one('laity_vanity_auctions', array('id' => $auctionId));
			if ($after && intval($after['status']) === self::STATUS_SETTLED && intval($after['winner_uid']) === $uid) {
				return array('ok' => true, 'message' => '一口价成交！靓号 ' . $auction['number'] . ' 已归你所有', 'buyout' => true);
			}
			return array('ok' => false, 'message' => '一口价结算失败，冻结积分已退回，请重试');
		}
		return array('ok' => true, 'message' => '出价成功，当前价 ' . $amount . ($extended ? '，竞拍已自动延时' : ''));
	}

	/** 结算单个已到期竞拍（调用方需持有竞拍锁，或由 settleExpired 加锁）。 */
	private static function settleLocked($auction) {
		if (empty($auction) || intval($auction['status']) !== self::STATUS_ACTIVE) return false;
		$auctionId = intval($auction['id']);
		$leaderUid = intval($auction['leader_uid']);
		$price = intval($auction['current_price']);
		$sellerUid = isset($auction['seller_uid']) ? intval($auction['seller_uid']) : 0;
		// CAS 进入结算中，防重复结算
		$affected = db_update('laity_vanity_auctions',
			array('id' => $auctionId, 'status' => self::STATUS_ACTIVE),
			array('status' => self::STATUS_SETTLING, 'update_date' => time(), 'version+' => 1));
		if (!$affected) return false;
		if ($leaderUid <= 0) {
			VanityService::transaction(function () use ($auction, $auctionId, $sellerUid) {
				// 用户上架流拍：号码回到卖家已拥有；后台竞拍流拍：回到未上架库存
				db_update('laity_vanity_numbers', array('id' => intval($auction['number_id']), 'status' => VanityService::STATUS_AUCTION),
					$sellerUid > 0
						? array('status' => VanityService::STATUS_OWNED, 'owner_uid' => $sellerUid, 'is_worn' => 0, 'update_date' => time(), 'version+' => 1)
						: array('status' => VanityService::STATUS_UNLISTED, 'owner_uid' => 0, 'is_worn' => 0, 'update_date' => time(), 'version+' => 1));
				db_update('laity_vanity_auctions', array('id' => $auctionId),
					array('status' => self::STATUS_FAILED, 'update_date' => time()));
				return true;
			});
			VanityService::log($sellerUid, 0, 'auction_failed', intval($auction['number_id']), $auction['number'], 0, 'auction_id=' . $auctionId);
			if ($sellerUid > 0) {
				VanityService::clearDisplayCache($sellerUid);
				VanityService::notify($sellerUid, '靓号竞拍流拍', '你上架的靓号 ' . $auction['number'] . ' 无人出价，已回到你的靓号列表。');
			}
			return true;
		}
		$first = VanityService::ownCount($leaderUid) === 0;
		$done = VanityService::transaction(function () use ($auction, $auctionId, $leaderUid, $price, $first) {
			$a = db_update('laity_vanity_numbers',
				array('id' => intval($auction['number_id']), 'status' => VanityService::STATUS_AUCTION),
				array('status' => VanityService::STATUS_OWNED, 'owner_uid' => $leaderUid, 'is_worn' => $first ? 1 : 0,
					'source' => 'auction', 'price' => $price, 'acquired_price' => $price, 'acquired_date' => time(),
					'expire_date' => VanityService::settings()['default_expire_days'] > 0 ? time() + intval(VanityService::settings()['default_expire_days']) * 86400 : 0,
					'reminded_date' => 0, 'update_date' => time(), 'version+' => 1));
			if (!$a) return false;
			db_update('laity_vanity_bids', array('auction_id' => $auctionId, 'uid' => $leaderUid, 'status' => self::BID_LEADING),
				array('status' => self::BID_WON));
			db_update('laity_vanity_auctions', array('id' => $auctionId),
				array('status' => self::STATUS_SETTLED, 'winner_uid' => $leaderUid, 'settled_date' => time(), 'update_date' => time(),
					'seller_payout_status' => isset($auction['seller_uid']) && intval($auction['seller_uid']) > 0 ? 2 : 0));
			return true;
		});
		if (!$done) {
			// 结算失败：退回冻结款并流拍，避免吞款
			$refund = VanityService::refund($leaderUid, $price, '靓号竞拍结算失败退款 ' . $auction['number']);
			db_update('laity_vanity_bids', array('auction_id' => $auctionId, 'uid' => $leaderUid, 'status' => self::BID_LEADING),
				array('status' => !empty($refund['ok']) ? self::BID_LOST : self::BID_REFUND_PENDING));
			db_update('laity_vanity_numbers', array('id' => intval($auction['number_id']), 'status' => VanityService::STATUS_AUCTION),
				$sellerUid > 0
					? array('status' => VanityService::STATUS_OWNED, 'owner_uid' => $sellerUid, 'is_worn' => 0, 'update_date' => time(), 'version+' => 1)
					: array('status' => VanityService::STATUS_UNLISTED, 'owner_uid' => 0, 'is_worn' => 0, 'update_date' => time(), 'version+' => 1));
			db_update('laity_vanity_auctions', array('id' => $auctionId),
				array('status' => self::STATUS_FAILED, 'update_date' => time()));
			VanityService::log($leaderUid, 0, 'auction_settle_failed', intval($auction['number_id']), $auction['number'], $price, 'auction_id=' . $auctionId);
			if ($sellerUid > 0) VanityService::notify($sellerUid, '靓号竞拍结算失败', '你上架的靓号 ' . $auction['number'] . ' 结算失败，号码已回到你的靓号列表。');
			return true;
		}
		// 成交订单记录（冻结款已扣，此处只记账）
		$idem = hash('sha256', 'auction_settle|' . $auctionId);
		if (!VanityService::findOrderByIdem($idem)) {
			$order = VanityService::createOrder($leaderUid, 'auction', -$price, $idem, intval($auction['number_id']), $auction['number'], array('auction_id' => $auctionId));
			if ($order) VanityService::updateOrder($order['id'], 'paid', array('auction_id' => $auctionId));
		}
		VanityService::clearDisplayCache($leaderUid);
		VanityService::log($leaderUid, 0, 'auction_won', intval($auction['number_id']), $auction['number'], -$price, 'auction_id=' . $auctionId);
		VanityService::notify($leaderUid, '竞拍成交', '恭喜！靓号 ' . $auction['number'] . ' 以 ' . $price . ' ' . VanityService::creditsTypeLabel() . ' 成交，已到账。');
		// 用户上架成交：冻结款转给卖家（失败标记待打款，后台重试，不重复打款）
		if ($sellerUid > 0 && $sellerUid !== $leaderUid) {
			self::paySeller($auctionId, $sellerUid, $price, $auction);
		} elseif ($sellerUid > 0) {
			db_update('laity_vanity_auctions', array('id' => $auctionId), array('seller_payout_status' => 1));
		}
		return true;
	}

	/** 成交款打给卖家：CAS 抢占待打款状态防重复，失败恢复待打款供后台重试。 */
	private static function paySeller($auctionId, $sellerUid, $price, $auction) {
		$auctionId = intval($auctionId); $sellerUid = intval($sellerUid); $price = intval($price);
		$claimed = db_update('laity_vanity_auctions',
			array('id' => $auctionId, 'seller_payout_status' => 2),
			array('seller_payout_status' => 3, 'update_date' => time()));
		if (!$claimed) return false;
		$idem = hash('sha256', 'auction_sale|' . $auctionId);
		$order = VanityService::findOrderByIdem($idem);
		if (!$order) {
			$order = VanityService::createOrder($sellerUid, 'auction_sale', $price, $idem,
				intval($auction['number_id']), $auction['number'], array('auction_id' => $auctionId, 'buyer_uid' => intval($auction['leader_uid'])));
		}
		$pay = VanityService::refund($sellerUid, $price,
			'靓号竞拍成交收入 ' . $auction['number'] . '（竞拍 #' . $auctionId . '）');
		if (!empty($pay['ok'])) {
			db_update('laity_vanity_auctions', array('id' => $auctionId, 'seller_payout_status' => 3),
				array('seller_payout_status' => 1, 'update_date' => time()));
			if ($order) VanityService::updateOrder($order['id'], 'paid', array('auction_id' => $auctionId));
			VanityService::log($sellerUid, 0, 'auction_sale_income', intval($auction['number_id']), $auction['number'], $price, 'auction_id=' . $auctionId);
			VanityService::notify($sellerUid, '靓号竞拍成交', '你上架的靓号 ' . $auction['number'] . ' 以 ' . $price . ' ' . VanityService::creditsTypeLabel() . ' 成交，收入已转入你的账户。');
			return true;
		}
		db_update('laity_vanity_auctions', array('id' => $auctionId, 'seller_payout_status' => 3),
			array('seller_payout_status' => 2, 'update_date' => time()));
		VanityService::log($sellerUid, 0, 'auction_payout_failed', intval($auction['number_id']), $auction['number'], $price, 'auction_id=' . $auctionId);
		VanityService::notify($sellerUid, '靓号竞拍成交待打款', '你上架的靓号 ' . $auction['number'] . ' 已成交，成交款 ' . $price . ' ' . VanityService::creditsTypeLabel() . ' 打款失败，管理员重试后到账。');
		return false;
	}

	public static function settleExpired($limit = 20) {
		self::ensureSchema();
		// 进程中断卡死恢复：结算中超过 10 分钟回退竞拍中重新结算（事务未提交才可能停在此状态）；
		// 打款中超过 10 分钟回退待打款供后台重试。
		try {
			db_exec_prepared('UPDATE ' . VanityService::table('laity_vanity_auctions') .
				' SET status=?, update_date=? WHERE status=? AND update_date<?',
				array(self::STATUS_ACTIVE, time(), self::STATUS_SETTLING, time() - 600));
			db_exec_prepared('UPDATE ' . VanityService::table('laity_vanity_auctions') .
				' SET seller_payout_status=2, update_date=? WHERE seller_payout_status=3 AND update_date<?',
				array(time(), time() - 600));
		} catch (Throwable $e) {}
		$rows = db_sql_find_prepared('SELECT * FROM ' . VanityService::table('laity_vanity_auctions') .
			' WHERE status=? AND ends_date<=? ORDER BY ends_date ASC LIMIT ' . intval($limit),
			array(self::STATUS_ACTIVE, time()));
		if (empty($rows)) return 0;
		$count = 0;
		foreach ($rows as $auction) {
			if (!VanityService::acquireLock(self::auctionLockKey(intval($auction['id'])), 2)) continue;
			try {
				$fresh = db_find_one('laity_vanity_auctions', array('id' => intval($auction['id'])));
				if ($fresh && intval($fresh['ends_date']) <= time() && self::settleLocked($fresh)) $count++;
			} finally {
				VanityService::releaseLock(self::auctionLockKey(intval($auction['id'])));
			}
		}
		return $count;
	}

	public static function cancel($auctionId, $actorUid, $reason = '', $requireNoLeader = false) {
		self::ensureSchema();
		$auctionId = intval($auctionId);
		if (!VanityService::acquireLock(self::auctionLockKey($auctionId))) return array('ok' => false, 'message' => '竞拍繁忙，请稍后重试');
		try {
			$auction = db_find_one('laity_vanity_auctions', array('id' => $auctionId));
			if (empty($auction) || intval($auction['status']) !== self::STATUS_ACTIVE) {
				return array('ok' => false, 'message' => '竞拍不存在或已结束');
			}
			if ($requireNoLeader && intval($auction['leader_uid']) > 0) {
				return array('ok' => false, 'message' => '已有用户出价，不能取消上架');
			}
			$sellerUid = isset($auction['seller_uid']) ? intval($auction['seller_uid']) : 0;
			$affected = db_update('laity_vanity_auctions',
				array('id' => $auctionId, 'status' => self::STATUS_ACTIVE),
				array('status' => self::STATUS_SETTLING, 'update_date' => time(), 'version+' => 1));
			if (!$affected) return array('ok' => false, 'message' => '取消失败，状态已变化');
			$leaderUid = intval($auction['leader_uid']);
			$price = intval($auction['current_price']);
			if ($leaderUid > 0 && $price > 0) {
				$refund = VanityService::refund($leaderUid, $price, '靓号竞拍取消退回冻结 ' . $auction['number']);
				db_update('laity_vanity_bids', array('auction_id' => $auctionId, 'uid' => $leaderUid, 'status' => self::BID_LEADING),
					array('status' => !empty($refund['ok']) ? self::BID_LOST : self::BID_REFUND_PENDING));
				if (!empty($refund['ok'])) VanityService::notify($leaderUid, '竞拍已取消', '靓号 ' . $auction['number'] . ' 的竞拍已被管理员取消，冻结积分已退回。');
			}
			VanityService::transaction(function () use ($auction, $auctionId, $sellerUid) {
				db_update('laity_vanity_numbers', array('id' => intval($auction['number_id']), 'status' => VanityService::STATUS_AUCTION),
					$sellerUid > 0
						? array('status' => VanityService::STATUS_OWNED, 'owner_uid' => $sellerUid, 'is_worn' => 0, 'update_date' => time(), 'version+' => 1)
						: array('status' => VanityService::STATUS_UNLISTED, 'owner_uid' => 0, 'is_worn' => 0, 'update_date' => time(), 'version+' => 1));
				db_update('laity_vanity_auctions', array('id' => $auctionId),
					array('status' => self::STATUS_FAILED, 'update_date' => time()));
				return true;
			});
			VanityService::log($sellerUid > 0 ? $sellerUid : $leaderUid, $actorUid, 'auction_cancel', intval($auction['number_id']), $auction['number'], $price, $reason);
			if ($sellerUid > 0) {
				VanityService::clearDisplayCache($sellerUid);
				if (intval($actorUid) !== $sellerUid) {
					VanityService::notify($sellerUid, '靓号竞拍已下架', '你上架的靓号 ' . $auction['number'] . ' 竞拍已被管理员取消，号码已回到你的靓号列表。');
				}
			}
			return array('ok' => true, 'message' => $sellerUid > 0 ? '竞拍已取消，号码已回到卖家列表' : '竞拍已取消，冻结积分已退回');
		} finally {
			VanityService::releaseLock(self::auctionLockKey($auctionId));
		}
	}

	/** 后台重试退款失败的出价。 */
	public static function retryRefunds($actorUid) {
		self::ensureSchema();
		$bids = db_find('laity_vanity_bids', array('status' => self::BID_REFUND_PENDING), array('id' => 1), 1, 50);
		$payouts = db_find('laity_vanity_auctions', array('seller_payout_status' => 2), array('id' => 1), 1, 50);
		if (empty($bids) && empty($payouts)) return array('ok' => true, 'message' => '没有待退款的出价或待打款的卖家收入');
		$done = 0;
		foreach ($bids as $bid) {
			$claimed = db_update('laity_vanity_bids', array('id' => intval($bid['id']), 'status' => self::BID_REFUND_PENDING),
				array('status' => self::BID_OUTBID));
			if (!$claimed) continue; // 并发重试已抢占，防重复退款
			$auction = db_find_one('laity_vanity_auctions', array('id' => intval($bid['auction_id'])));
			$number = $auction ? $auction['number'] : '';
			$refund = VanityService::refund(intval($bid['uid']), intval($bid['amount']),
				'靓号竞拍冻结退回 ' . $number . '（竞拍 #' . intval($bid['auction_id']) . '）');
			if (!empty($refund['ok'])) {
				VanityService::log(intval($bid['uid']), $actorUid, 'auction_refund_retry', 0, $number, intval($bid['amount']));
				VanityService::notify(intval($bid['uid']), '竞拍冻结积分已退回', '靓号 ' . $number . ' 的冻结积分 ' . intval($bid['amount']) . ' 已退回。');
				$done++;
			} else {
				db_update('laity_vanity_bids', array('id' => intval($bid['id']), 'status' => self::BID_OUTBID),
					array('status' => self::BID_REFUND_PENDING)); // 退款失败恢复待重试
			}
		}
		$paid = 0;
		foreach ((array)$payouts as $auction) {
			// leader_uid 在已结算行上仍是成交买家，paySeller 订单详情用它记录买家
			if (self::paySeller(intval($auction['id']), intval($auction['seller_uid']), intval($auction['current_price']), $auction)) $paid++;
		}
		return array('ok' => true, 'message' => '已重试：出价退款成功 ' . $done . '/' . count((array)$bids) . ' 笔，卖家打款成功 ' . $paid . '/' . count((array)$payouts) . ' 笔');
	}

	public static function pendingRefundCount() {
		try {
			self::ensureSchema();
			return intval(db_count('laity_vanity_bids', array('status' => self::BID_REFUND_PENDING)))
				+ intval(db_count('laity_vanity_auctions', array('seller_payout_status' => 2)));
		} catch (Throwable $e) {
			return 0;
		}
	}
}
