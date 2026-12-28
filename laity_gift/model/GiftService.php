<?php
!defined('DEBUG') AND exit('Access Denied.');

/**
 * 礼物打赏核心服务：礼物管理、送礼扣款/分成到账、礼物墙、排行榜、审计日志。
 * 资金经 CreditsService（构造 __construct($db,$conf)，dailyLimit 传 -1 走插件自有控制），
 * 订单先落库（idem_key 唯一）再扣款，扣款后到账失败标记待补发（后台可补发，CAS 防重复），
 * 扣款实际变动额校验：钩子改额则回滚补偿。
 */
class GiftService {
	const ORDER_PENDING = 0;   // 已落库待扣款（极短暂）
	const ORDER_DONE = 1;      // 完成（已扣款已到账）
	const ORDER_PAYOUT_PENDING = 2; // 已扣款、到账待补发
	const ORDER_FAILED = 3;    // 扣款失败/已退款

	private static $settingsCache = null;
	private static $giftsCache = null;

	public static function defaults() {
		return array(
			'enabled' => 1,
			'fee_type' => 'golds',        // 币种 credits/golds/rmbs，默认系统金币
			'receiver_percent' => 100,    // 收礼人分成比例 %
			'effect_enabled' => 1,        // 全屏特效开关
			'wall_thread' => 1,           // 帖子页礼物墙
			'max_qty' => 1314,            // 单次最大数量
			'daily_max_amount' => 0,      // 每日送出总额上限，0 不限
			'daily_max_count' => 0,       // 每日送礼次数上限，0 不限
			'allowed_gids' => '',         // 可送礼用户组 gid 逗号分隔，空=全部登录用户
			'message_max' => 60,          // 留言最大字数
			'seeded' => 0,
			'discover_name' => '礼物打赏',
			'discover_icon' => 'ti-gift',
			'discover_rank' => 53,
		);
	}

	public static function settings($force = false) {
		if (self::$settingsCache !== null && !$force) return self::$settingsCache;
		$saved = function_exists('setting_get') ? setting_get('laity_gift') : null;
		$s = self::defaults();
		if (is_array($saved)) foreach ($saved as $k => $v) $s[$k] = $v;
		if (!in_array($s['fee_type'], array('credits', 'golds', 'rmbs'), true)) $s['fee_type'] = 'golds';
		$s['receiver_percent'] = max(0, min(100, intval($s['receiver_percent'])));
		$s['max_qty'] = max(1, min(99999, intval($s['max_qty'])));
		$s['daily_max_amount'] = max(0, intval($s['daily_max_amount']));
		$s['daily_max_count'] = max(0, intval($s['daily_max_count']));
		$s['message_max'] = max(0, min(200, intval($s['message_max'])));
		$s['discover_icon'] = self::normalizeIcon(isset($s['discover_icon']) ? $s['discover_icon'] : '');
		self::$settingsCache = $s;
		return $s;
	}

	public static function saveSettings($settings) {
		$merged = array_merge(self::settings(true), $settings);
		setting_set('laity_gift', $merged);
		self::$settingsCache = $merged;
		return $merged;
	}

	/** 发现页图标白名单：均为核心 Tabler 子集内真实存在。 */
	public static function iconOptions() {
		return array(
			'ti-gift' => '礼物盒', 'ti-gift-filled' => '礼物盒（实心）',
			'ti-heart' => '爱心', 'ti-sparkles' => '闪光', 'ti-crown' => '皇冠',
			'ti-star' => '星星', 'ti-flame' => '火焰',
		);
	}
	public static function normalizeIcon($icon) {
		$icon = strtolower(trim(strval($icon)));
		$icon = preg_replace('/^ti\s+/', '', $icon);
		if ($icon !== '' && strpos($icon, 'ti-') !== 0) $icon = 'ti-' . $icon;
		return isset(self::iconOptions()[$icon]) ? $icon : 'ti-gift';
	}

	/** 特效类型白名单（后台礼物可绑定的动画）。 */
	public static function effectOptions() {
		return array(
			'flower' => '鲜花 · 花瓣飘落',
			'candy' => '棒棒糖 · 糖果弹跳泡泡',
			'car' => '跑车 · 横穿屏幕',
			'plane' => '飞机 · 斜飞云朵尾迹',
			'carnival' => '嘉年华 · 烟花彩带摩天轮',
			'none' => '无特效（仅横幅）',
		);
	}
	public static function normalizeEffect($effect) {
		$effect = strtolower(trim(strval($effect)));
		return isset(self::effectOptions()[$effect]) ? $effect : 'flower';
	}

	/** 礼物插画：五种特效绑定手绘 SVG；自定义礼物无特效时回退后台填的图标文字。 */
	public static function artUrl($effect) {
		global $conf;
		$effect = self::normalizeEffect($effect);
		if ($effect === 'none') return '';
		$base = isset($conf['view_url']) ? $conf['view_url'] . '../plugin/laity_gift/' : 'plugin/laity_gift/';
		return $base . 'static/art/' . $effect . '.svg?v=1.0.15';
	}
	public static function artHtml($effect, $icon = '', $class = 'lg-gift-art') {
		$url = self::artUrl($effect);
		if ($url !== '') return '<img class="' . esc_attr($class) . '" src="' . esc_attr($url) . '" alt="" loading="lazy">';
		$icon = trim(strval($icon));
		return $icon !== '' ? '<span class="' . esc_attr($class) . ' lg-gift-art-text">' . esc_html($icon) . '</span>' : '';
	}

	public static function table($name) {
		global $db;
		return $db->tablepre . $name;
	}

	public static function feeLabel() {
		global $conf;
		$type = self::settings()['fee_type'];
		if ($type === 'golds') return !empty($conf['golds_name']) ? $conf['golds_name'] : '金币';
		if ($type === 'rmbs') return !empty($conf['rmbs_name']) ? $conf['rmbs_name'] : 'RMB';
		return !empty($conf['credits_name']) ? $conf['credits_name'] : '积分';
	}

	public static function balance($uid) {
		$user = user_read(intval($uid));
		if (empty($user)) return 0;
		$type = self::settings()['fee_type'];
		return isset($user[$type]) ? intval($user[$type]) : 0;
	}

	public static function displayName($user) {
		if (empty($user)) return '';
		return !empty($user['nickname']) ? $user['nickname'] : (isset($user['username']) ? $user['username'] : '');
	}

	/** 头像 URL：user 表只有 avatar 数值列，avatar_url 是格式化字段需自行拼。 */
	public static function avatarUrlFor($uid, $avatar) {
		global $conf;
		$avatar = intval($avatar);
		if ($avatar > 0) {
			$dir = substr(sprintf("%09d", intval($uid)), 0, 3);
			$ext = 'jpg';
			$base = (isset($conf['upload_path']) ? $conf['upload_path'] : './upload/') . 'avatar/' . $dir . '/' . intval($uid);
			if (!is_file($base . '.jpg')) {
				if (is_file($base . '.png')) $ext = 'png';
				elseif (is_file($base . '.webp')) $ext = 'webp';
			}
			$uploadUrl = isset($conf['upload_url']) ? $conf['upload_url'] : 'upload/';
			return $uploadUrl . 'avatar/' . $dir . '/' . intval($uid) . '.' . $ext . '?' . $avatar;
		}
		return function_exists('default_avatar_url') ? default_avatar_url() : '';
	}

	// ---------- 礼物 ----------

	public static function gifts($onlyEnabled = true, $force = false) {
		if (self::$giftsCache !== null && !$force && $onlyEnabled) return self::$giftsCache;
		$list = array();
		try {
			$where = $onlyEnabled ? ' WHERE enabled=1' : '';
			$list = db_sql_find_prepared(
				'SELECT * FROM ' . self::table('laity_gift_items') . $where . ' ORDER BY sort ASC, id ASC', array());
			if (!is_array($list)) $list = array();
		} catch (Throwable $e) { $list = array(); }
		foreach ($list as &$g) {
			$g['id'] = intval($g['id']); $g['price'] = intval($g['price']);
			$g['enabled'] = intval($g['enabled']); $g['sort'] = intval($g['sort']);
			$g['effect'] = self::normalizeEffect($g['effect']);
		}
		unset($g);
		if ($onlyEnabled) self::$giftsCache = $list;
		return $list;
	}

	public static function giftById($id) {
		foreach (self::gifts(false) as $g) if ($g['id'] === intval($id)) return $g;
		return null;
	}

	public static function saveGift($id, $name, $icon, $effect, $price, $enabled, $sort, $actorUid) {
		$name = trim(strval($name));
		$icon = trim(strval($icon));
		if ($name === '' || mb_strlen($name) > 20) return array('ok' => false, 'message' => '礼物名称不能为空且不超过 20 字');
		if (mb_strlen($icon) > 8) return array('ok' => false, 'message' => '礼物图标过长');
		$price = intval($price);
		if ($price < 0 || $price > 100000000) return array('ok' => false, 'message' => '礼物价格不合法');
		$data = array(
			'name' => $name, 'icon' => $icon, 'effect' => self::normalizeEffect($effect),
			'price' => $price, 'enabled' => $enabled ? 1 : 0, 'sort' => intval($sort),
			'update_date' => time(),
		);
		try {
			if (intval($id) > 0) {
				if (!self::giftById($id)) return array('ok' => false, 'message' => '礼物不存在');
				db_update('laity_gift_items', array('id' => intval($id)), $data);
				self::log(0, $actorUid, 'admin_gift_save', intval($id), $price, 'name=' . $name);
				$msg = '礼物已保存';
			} else {
				$data['create_date'] = time();
				$newId = db_insert('laity_gift_items', $data);
				self::log(0, $actorUid, 'admin_gift_create', intval($newId), $price, 'name=' . $name);
				$msg = '礼物已创建';
			}
		} catch (Throwable $e) {
			return array('ok' => false, 'message' => '保存失败，请重试');
		}
		self::$giftsCache = null;
		return array('ok' => true, 'message' => $msg);
	}

	public static function deleteGift($id, $actorUid) {
		$gift = self::giftById($id);
		if (!$gift) return array('ok' => false, 'message' => '礼物不存在');
		try { db_delete('laity_gift_items', array('id' => intval($id))); }
		catch (Throwable $e) { return array('ok' => false, 'message' => '删除失败，请重试'); }
		self::$giftsCache = null;
		self::log(0, $actorUid, 'admin_gift_delete', intval($id), 0, 'name=' . $gift['name']);
		return array('ok' => true, 'message' => '礼物已删除（历史送礼记录保留）');
	}

	// ---------- 送礼 ----------

	/** 搜索结果统一格式化：带 is_self/banned 标记，前端据此禁用点选并说明原因。 */
	private static function userSearchRow($u, $selfUid) {
		return array('uid' => intval($u['uid']),
			'name' => self::displayName($u), 'username' => isset($u['username']) ? $u['username'] : '',
			'avatar_url' => self::avatarUrlFor($u['uid'], isset($u['avatar']) ? $u['avatar'] : 0),
			'is_self' => intval($u['uid']) === intval($selfUid) ? 1 : 0,
			'banned' => (isset($u['ban_type']) && intval($u['ban_type']) >= 2) ? 1 : 0);
	}

	/**
	 * 礼物中心搜索收礼人。v1.0.10 修「搜了没啥用」：
	 * 自己也出现在结果里（标 is_self 禁用说明，站上只有自己时不再搜了个寂寞）；
	 * 纯数字同时按 UID 精确/前缀和用户名含数字匹配；排序 精确UID>精确用户名>前缀>包含。
	 */
	public static function searchUsers($keyword, $selfUid) {
		$keyword = trim(strval($keyword));
		if ($keyword === '' || mb_strlen($keyword) > 32) return array();
		$like = '%' . str_replace(array('!', '%', '_'), array('!!', '!%', '!_'), $keyword) . '%';
		$prefix = str_replace(array('!', '%', '_'), array('!!', '!%', '!_'), $keyword) . '%';
		$isNum = ctype_digit($keyword);
		$list = array();
		try {
			$list = db_sql_find_prepared(
				'SELECT uid, username, nickname, avatar, ban_type FROM ' . self::table('user')
				. " WHERE (username LIKE ? ESCAPE '!' OR nickname LIKE ? ESCAPE '!'"
				. ($isNum ? ' OR uid=? OR CAST(uid AS CHAR) LIKE ?' : '') . ')'
				. ' ORDER BY (uid=?) DESC, (username=?) DESC,'
				. " (username LIKE ? ESCAPE '!' OR nickname LIKE ? ESCAPE '!') DESC, uid ASC LIMIT 10",
				$isNum
					? array($like, $like, intval($keyword), $prefix, intval($keyword), $keyword, $prefix, $prefix)
					: array($like, $like, 0, $keyword, $prefix, $prefix));
		} catch (Throwable $e) { $list = array(); }
		$out = array();
		if (is_array($list)) foreach ($list as $u) $out[] = self::userSearchRow($u, $selfUid);
		return $out;
	}

	/** 最近收礼人快捷选：我最近送过的人（去重、最近优先、最多 6 个，排除已删/封禁账号）。 */
	public static function recentRecipients($selfUid) {
		$list = array();
		try {
			$list = db_sql_find_prepared(
				'SELECT u.uid, u.username, u.nickname, u.avatar, u.ban_type, MAX(o.id) AS last_id'
				. ' FROM ' . self::table('laity_gift_orders') . ' o'
				. ' JOIN ' . self::table('user') . ' u ON u.uid=o.receiver_uid'
				. ' WHERE o.sender_uid=? AND o.receiver_uid<>? AND ' . self::displayStatusCond('o.')
				. ' GROUP BY u.uid, u.username, u.nickname, u.avatar, u.ban_type'
				. ' ORDER BY last_id DESC LIMIT 6',
				array(intval($selfUid), intval($selfUid)));
		} catch (Throwable $e) { $list = array(); }
		$out = array();
		if (is_array($list)) foreach ($list as $u) {
			$row = self::userSearchRow($u, $selfUid);
			if (!$row['banned']) $out[] = $row;
		}
		return $out;
	}

	private static function creditsSub($uid, $amount, $reason) {
		global $db, $conf;
		if (!class_exists('CreditsService', false)) include_once APP_PATH . 'lib/CreditsService.php';
		$service = new CreditsService($db, $conf);
		return $service->sub(intval($uid), self::settings()['fee_type'], intval($amount), $reason, -1, true);
	}
	private static function creditsAdd($uid, $amount, $reason) {
		global $db, $conf;
		if (!class_exists('CreditsService', false)) include_once APP_PATH . 'lib/CreditsService.php';
		$service = new CreditsService($db, $conf);
		return $service->add(intval($uid), self::settings()['fee_type'], intval($amount), $reason, -1, true);
	}

	/** 留言敏感词：走系统 config/sensitive_words.txt（存在才查），命中拒绝。 */
	private static function messageBlocked($message) {
		if ($message === '') return false;
		$file = APP_PATH . 'config/sensitive_words.txt';
		if (!is_file($file)) return false;
		try {
			$words = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
			if (!is_array($words)) return false;
			foreach ($words as $w) {
				$w = trim($w);
				if ($w !== '' && mb_stripos($message, $w) !== false) return true;
			}
		} catch (Throwable $e) { return false; }
		return false;
	}

	public static function canSend($uid, $gid) {
		$s = self::settings();
		if (empty($s['enabled'])) return array('ok' => false, 'message' => '礼物打赏已关闭');
		if (empty($uid)) return array('ok' => false, 'message' => '请先登录');
		$allowed = trim(strval($s['allowed_gids']));
		if ($allowed !== '') {
			$gids = array_filter(array_map('intval', explode(',', $allowed)));
			if (!in_array(intval($gid), $gids, true) && intval($gid) !== 1) {
				return array('ok' => false, 'message' => '你所在的用户组暂不能送礼');
			}
		}
		return array('ok' => true, 'message' => '');
	}

	/**
	 * 送礼主流程。返回 ok/message + effect/gift/qty/total/balance（前端播特效用）。
	 */
	public static function send($senderUid, $senderGid, $receiverUid, $giftId, $qty, $message, $tid, $pid, $idemKey) {
		$senderUid = intval($senderUid); $receiverUid = intval($receiverUid);
		$qty = intval($qty); $tid = intval($tid); $pid = intval($pid);
		$s = self::settings();
		$can = self::canSend($senderUid, $senderGid);
		if (empty($can['ok'])) return $can;
		if ($receiverUid <= 0) return array('ok' => false, 'message' => '收礼人不存在');
		if ($receiverUid === $senderUid) return array('ok' => false, 'message' => '不能给自己送礼');
		$receiver = user_read($receiverUid);
		if (empty($receiver)) return array('ok' => false, 'message' => '收礼人不存在');
		if (isset($receiver['ban_type']) && intval($receiver['ban_type']) >= 2) {
			return array('ok' => false, 'message' => '对方账号状态异常，暂不能收礼');
		}
		$sender = user_read($senderUid);
		if (empty($sender)) return array('ok' => false, 'message' => '请先登录');
		if (isset($sender['ban_type']) && intval($sender['ban_type']) >= 2) {
			return array('ok' => false, 'message' => '你的账号状态异常，暂不能送礼');
		}
		$gift = self::giftById($giftId);
		if (!$gift || empty($gift['enabled'])) return array('ok' => false, 'message' => '礼物不存在或已下架');
		if ($qty < 1 || $qty > intval($s['max_qty'])) {
			return array('ok' => false, 'message' => '数量需在 1 到 ' . intval($s['max_qty']) . ' 之间');
		}
		$message = trim(strval($message));
		if (mb_strlen($message) > intval($s['message_max'])) {
			return array('ok' => false, 'message' => '留言不能超过 ' . intval($s['message_max']) . ' 字');
		}
		if (self::messageBlocked($message)) return array('ok' => false, 'message' => '留言包含敏感词，请修改后重试');
		if ($tid > 0 && function_exists('thread_read')) {
			$thread = thread_read($tid);
			if (empty($thread)) { $tid = 0; $pid = 0; }
		}
		$total = intval($gift['price']) * $qty;
		$receiverAmount = intval(floor($total * intval($s['receiver_percent']) / 100));

		// 幂等：同一 idem_key 已完成直接返回成功（防重复点击重复扣款）
		$idemKey = preg_replace('/[^a-zA-Z0-9_-]/', '', strval($idemKey));
		if ($idemKey === '') $idemKey = 'g' . $senderUid . '_' . time() . '_' . mt_rand(1000, 9999);
		$idemHash = hash('sha256', $senderUid . '|' . $idemKey);
		try {
			$exist = db_find_one('laity_gift_orders', array('idem_key' => $idemHash));
		} catch (Throwable $e) { $exist = null; }
		if (!empty($exist) && intval($exist['status']) === self::ORDER_FAILED) {
			// 上一笔已明确失败（未扣款）：换新幂等键再落库，否则唯一键冲突会让重试永远报处理中
			$idemHash = hash('sha256', $senderUid . '|' . $idemKey . '|retry|' . time() . '|' . mt_rand(1000, 9999));
		}
		if (!empty($exist) && intval($exist['status']) !== self::ORDER_FAILED) {
			return array('ok' => true, 'message' => '礼物已送出', 'duplicate' => 1,
				'effect' => $exist['effect'], 'gift_name' => $exist['gift_name'],
				'gift_icon' => $exist['gift_icon'], 'qty' => intval($exist['qty']),
				'total' => intval($exist['total']), 'balance' => self::balance($senderUid),
				'receiver_name' => self::displayName($receiver),
				'effect_enabled' => !empty($s['effect_enabled']) ? 1 : 0);
		}

		// 每日上限
		$dayStart = strtotime(date('Y-m-d 00:00:00'));
		try {
			$row = db_sql_find_one_prepared(
				'SELECT COUNT(*) AS c, COALESCE(SUM(total),0) AS amt FROM ' . self::table('laity_gift_orders')
				. ' WHERE sender_uid=? AND create_date>=? AND status IN (1,2)',
				array($senderUid, $dayStart));
			if ($row) {
				if (intval($s['daily_max_count']) > 0 && intval($row['c']) >= intval($s['daily_max_count'])) {
					return array('ok' => false, 'message' => '今日送礼次数已达上限');
				}
				if (intval($s['daily_max_amount']) > 0 && intval($row['amt']) + $total > intval($s['daily_max_amount'])) {
					return array('ok' => false, 'message' => '今日送出总额已达上限');
				}
			}
		} catch (Throwable $e) { /* 统计失败不阻塞 */ }

		// 余额预检
		$balance = self::balance($senderUid);
		if ($total > 0 && $balance < $total) {
			return array('ok' => false,
				'message' => self::feeLabel() . '不足：需要 ' . $total . '，当前余额 ' . $balance,
				'balance' => $balance, 'total' => $total);
		}

		// 落库（pending）→ 扣款 → 到账
		$now = time();
		$orderNo = 'G' . date('YmdHis') . mt_rand(1000, 9999);
		try {
			$orderId = db_insert('laity_gift_orders', array(
				'order_no' => $orderNo, 'idem_key' => $idemHash,
				'sender_uid' => $senderUid, 'receiver_uid' => $receiverUid,
				'gift_id' => intval($gift['id']), 'gift_name' => $gift['name'],
				'gift_icon' => $gift['icon'], 'effect' => $gift['effect'],
				'price' => intval($gift['price']), 'qty' => $qty, 'total' => $total,
				'receiver_amount' => $receiverAmount, 'fee_type' => $s['fee_type'],
				'tid' => $tid, 'pid' => $pid, 'message' => $message,
				'status' => self::ORDER_PENDING, 'create_date' => $now, 'update_date' => $now,
			));
		} catch (Throwable $e) {
			// 唯一键冲突 = 并发重复提交
			return array('ok' => false, 'message' => '操作处理中，请勿重复点击');
		}
		$orderId = intval($orderId);

		if ($total > 0) {
			$sub = self::creditsSub($senderUid, $total,
				'礼物打赏：送给 ' . self::displayName($receiver) . ' ' . $gift['name'] . ' x' . $qty);
			$subOk = !empty($sub['ok']) && isset($sub['change']) && abs(intval($sub['change'])) === $total;
			if (!$subOk) {
				// 扣款失败或被钩子改额：改额部分先退回
				if (!empty($sub['ok']) && isset($sub['change']) && intval($sub['change']) !== 0) {
					self::creditsAdd($senderUid, abs(intval($sub['change'])), '礼物打赏扣款异常退回');
				}
				try { db_update('laity_gift_orders', array('id' => $orderId),
					array('status' => self::ORDER_FAILED, 'update_date' => time())); } catch (Throwable $e) {}
				return array('ok' => false,
					'message' => !empty($sub['message']) ? $sub['message'] : '扣款失败，礼物未送出',
					'balance' => self::balance($senderUid));
			}
		}

		$payoutOk = true;
		if ($receiverAmount > 0) {
			$add = self::creditsAdd($receiverUid, $receiverAmount,
				'收到礼物：' . self::displayName($sender) . ' 送的 ' . $gift['name'] . ' x' . $qty);
			$payoutOk = !empty($add['ok']) && isset($add['change']) && intval($add['change']) === $receiverAmount;
			if (!$payoutOk && !empty($add['ok']) && isset($add['change']) && intval($add['change']) > 0
				&& intval($add['change']) < $receiverAmount) {
				// 到账被钩子扣减：补差额
				$diff = $receiverAmount - intval($add['change']);
				$add2 = self::creditsAdd($receiverUid, $diff, '收到礼物到账补差额');
				$payoutOk = !empty($add2['ok']);
			}
		}
		$status = $payoutOk ? self::ORDER_DONE : self::ORDER_PAYOUT_PENDING;
		// 状态回写必须成功：钱已动但状态卡在待处理时，礼物墙/记录/榜单都会查不到这笔。
		$statusSaved = false;
		for ($try = 0; $try < 3 && !$statusSaved; $try++) {
			try {
				$statusSaved = db_update('laity_gift_orders', array('id' => $orderId),
					array('status' => $status, 'update_date' => time())) !== false;
				if ($statusSaved) {
					$check = db_find_one('laity_gift_orders', array('id' => $orderId));
					$statusSaved = !empty($check) && intval($check['status']) === $status;
				}
			} catch (Throwable $e) { $statusSaved = false; }
		}
		if (!$statusSaved) {
			error_log('[laity_gift] order status update failed, order_id=' . $orderId . ' status=' . $status);
			if (function_exists('xn_log')) xn_log('laity_gift order status update failed order_id=' . $orderId, 'plugin_error');
		}

		self::log($receiverUid, $senderUid, 'gift_send', $orderId, $total,
			'gift=' . $gift['name'] . ' qty=' . $qty . ' receiver=' . self::displayName($receiver));
		if (!$payoutOk) {
			self::log($receiverUid, $senderUid, 'gift_payout_pending', $orderId, $receiverAmount,
				'gift=' . $gift['name']);
		}
		self::notify($receiverUid, '收到礼物',
			self::displayName($sender) . ' 送给你 ' . $gift['name'] . ' x' . $qty
			. ($message !== '' ? '，留言：「' . $message . '」' : '') . '。');

		return array('ok' => true,
			'message' => $payoutOk ? '礼物已送出' : '礼物已送出，到账处理中',
			'effect' => $gift['effect'], 'gift_name' => $gift['name'], 'gift_icon' => $gift['icon'],
			'qty' => $qty, 'total' => $total, 'balance' => self::balance($senderUid),
			'receiver_name' => self::displayName($receiver),
			'effect_enabled' => !empty($s['effect_enabled']) ? 1 : 0,
			'order_id' => $orderId);
	}

	/** 后台补发待到账订单（CAS 抢占防重复补发）。 */
	public static function retryPayout($orderId, $actorUid) {
		$order = null;
		try { $order = db_find_one('laity_gift_orders', array('id' => intval($orderId))); }
		catch (Throwable $e) { $order = null; }
		if (empty($order)) return array('ok' => false, 'message' => '订单不存在');
		if (intval($order['status']) !== self::ORDER_PAYOUT_PENDING) {
			return array('ok' => false, 'message' => '该订单不在待补发状态');
		}
		$claimed = 0;
		try {
			$claimed = db_update('laity_gift_orders',
				array('id' => intval($orderId), 'status' => self::ORDER_PAYOUT_PENDING),
				array('status' => self::ORDER_DONE, 'update_date' => time()));
		} catch (Throwable $e) { $claimed = 0; }
		if (!$claimed) return array('ok' => false, 'message' => '订单已被处理，请刷新');
		$amount = intval($order['receiver_amount']);
		if ($amount > 0) {
			// 补发按订单记录的币种（与当前设置可能不同，临时切换）
			$savedType = self::settings()['fee_type'];
			if ($order['fee_type'] !== $savedType) {
				self::$settingsCache['fee_type'] = $order['fee_type'];
			}
			$add = self::creditsAdd(intval($order['receiver_uid']), $amount,
				'收到礼物补发：' . $order['gift_name'] . ' x' . intval($order['qty']));
			self::$settingsCache['fee_type'] = $savedType;
			if (empty($add['ok'])) {
				try { db_update('laity_gift_orders', array('id' => intval($orderId)),
					array('status' => self::ORDER_PAYOUT_PENDING, 'update_date' => time())); } catch (Throwable $e) {}
				return array('ok' => false, 'message' => '补发失败：' . (isset($add['message']) ? $add['message'] : '请重试'));
			}
		}
		self::log(intval($order['receiver_uid']), $actorUid, 'gift_payout_retry', intval($orderId), $amount,
			'gift=' . $order['gift_name']);
		return array('ok' => true, 'message' => '已补发到账');
	}

	public static function pendingPayoutCount() {
		try { return intval(db_count('laity_gift_orders', array('status' => self::ORDER_PAYOUT_PENDING))); }
		catch (Throwable $e) { return 0; }
	}

	// ---------- 展示 ----------

	/** v1.0.9 起送礼只在礼物中心，帖子页/主页不再放送礼按钮。 */
	public static function sendButtonHtml($receiverUid, $receiverName, $tid = 0, $pid = 0, $profile = false) {
		return '';
	}

	/**
	 * 展示口径的状态条件：已完成(1)/待补发(2) 正常展示；
	 * 待处理(0) 超过 2 分钟仍未回写状态的视为已送出自愈展示
	 * （扣款后状态回写失败时钱已到账，不能让收礼人礼物墙查不到）；
	 * 刚落库的待处理与已失败(3) 不展示。$alias 为表别名前缀（如 'o.'）。
	 */
	public static function displayStatusCond($alias = '') {
		return '(' . $alias . 'status IN (1,2) OR (' . $alias . 'status=0 AND '
			. $alias . 'create_date<' . (time() - 120) . '))';
	}

	/** 礼物汇总（按礼物分组数量）+ 最近记录。$field: tid 或 receiver_uid（收到的）。 */
	public static function wallData($field, $value, $recentLimit = 8) {
		if (!in_array($field, array('tid', 'receiver_uid'), true)) $field = 'receiver_uid';
		$summary = array(); $recent = array(); $totalQty = 0; $totalAmount = 0;
		// 汇总与最近记录分开容错：任一查询异常只丢自己那部分，
		// 旧版共用一个 try，最近记录查询出错会把已查到的汇总一起清掉，礼物墙整墙消失。
		try {
			$summary = db_sql_find_prepared(
				'SELECT gift_name, gift_icon, effect, SUM(qty) AS qty, SUM(total) AS amount, COUNT(*) AS cnt'
				. ' FROM ' . self::table('laity_gift_orders')
				. ' WHERE ' . $field . '=? AND ' . self::displayStatusCond()
				. ' GROUP BY gift_name, gift_icon, effect ORDER BY amount DESC',
				array(intval($value)));
			if (!is_array($summary)) $summary = array();
		} catch (Throwable $e) {
			$summary = array();
			error_log('[laity_gift] wall summary query failed: ' . $e->getMessage());
		}
		try {
			$recent = db_sql_find_prepared(
				'SELECT o.*, u.username, u.nickname, u.avatar AS avatar_val FROM ' . self::table('laity_gift_orders') . ' o'
				. ' LEFT JOIN ' . self::table('user') . ' u ON u.uid=o.sender_uid'
				. ' WHERE o.' . $field . '=? AND ' . self::displayStatusCond('o.')
				. ' ORDER BY o.id DESC LIMIT ' . intval($recentLimit),
				array(intval($value)));
			if (!is_array($recent)) $recent = array();
			foreach ($recent as &$r) $r['avatar_url'] = self::avatarUrlFor($r['sender_uid'], isset($r['avatar_val']) ? $r['avatar_val'] : 0);
			unset($r);
		} catch (Throwable $e) {
			$recent = array();
			error_log('[laity_gift] wall recent query failed: ' . $e->getMessage());
		}
		// 汇总查不到但最近记录有数据时，用最近记录兜底拼汇总，礼物墙不整墙消失
		if (empty($summary) && !empty($recent)) {
			$byGift = array();
			foreach ($recent as $r) {
				$key = $r['gift_name'] . '|' . $r['effect'];
				if (!isset($byGift[$key])) {
					$byGift[$key] = array('gift_name' => $r['gift_name'], 'gift_icon' => $r['gift_icon'],
						'effect' => $r['effect'], 'qty' => 0, 'amount' => 0, 'cnt' => 0);
				}
				$byGift[$key]['qty'] += intval($r['qty']);
				$byGift[$key]['amount'] += intval($r['total']);
				$byGift[$key]['cnt']++;
			}
			$summary = array_values($byGift);
		}
		foreach ($summary as $r) { $totalQty += intval($r['qty']); $totalAmount += intval($r['amount']); }
		return array('summary' => $summary, 'recent' => $recent,
			'total_qty' => $totalQty, 'total_amount' => $totalAmount);
	}

	public static function wallHtml($title, $data, $variant = '') {
		if (empty($data['summary'])) return '';
		$html = '<div class="laity-gift-wall' . ($variant === 'page' ? ' lg-wall-page' : '') . '"><div class="laity-gift-wall-head">'
			. '<i class="ti ti-gift"></i> ' . esc_html($title)
			. ' <span class="text-body-secondary small">共 ' . intval($data['total_qty']) . ' 件 · '
			. number_format(intval($data['total_amount'])) . ' ' . esc_html(self::feeLabel()) . '</span></div>'
			. '<div class="laity-gift-wall-summary">';
		foreach ($data['summary'] as $r) {
			$html .= '<span class="laity-gift-chip">'
				. self::artHtml(isset($r['effect']) ? $r['effect'] : 'none', $r['gift_icon'], 'laity-gift-chip-art')
				. esc_html($r['gift_name']) . ' <b>x' . intval($r['qty']) . '</b>'
				. ($variant === 'page' ? ' <span class="lg-chip-amount">' . number_format(intval($r['amount'])) . ' ' . esc_html(self::feeLabel()) . '</span>' : '')
				. '</span>';
		}
		$html .= '</div>';
		if (!empty($data['recent'])) {
			$html .= '<ul class="laity-gift-wall-recent">';
			foreach ($data['recent'] as $r) {
				$name = !empty($r['nickname']) ? $r['nickname'] : (isset($r['username']) ? $r['username'] : '用户');
				$avatar = !empty($r['avatar_url']) ? $r['avatar_url']
					: (function_exists('default_avatar_url') ? default_avatar_url() : '');
				$html .= '<li><a href="' . esc_attr(user_url(intval($r['sender_uid']))) . '">'
					. '<img class="laity-gift-avatar" src="' . esc_attr($avatar) . '" alt="">'
					. esc_html($name) . '</a> 送了 '
					. '<span class="lg-wall-gift-link">'
					. self::artHtml(isset($r['effect']) ? $r['effect'] : 'none', $r['gift_icon'], 'laity-gift-recent-art') . ' '
					. esc_html($r['gift_name']) . '</span> x' . intval($r['qty']);
				if (!empty($r['message'])) $html .= ' <span class="text-body-secondary">「' . esc_html($r['message']) . '」</span>';
				$html .= ' <span class="text-body-secondary small">' . date('m-d H:i', intval($r['create_date'])) . '</span></li>';
			}
			$html .= '</ul>';
		}
		return $html . '</div>';
	}

	public static function threadWallHtml($tid) {
		$s = self::settings();
		if (empty($s['enabled']) || empty($s['wall_thread'])) return '';
		try { return self::wallHtml('本帖收到的礼物', self::wallData('tid', $tid)); }
		catch (Throwable $e) { return ''; }
	}


	/** 排行榜：$type sender 土豪榜 / receiver 魅力榜；$range all/week。 */
	public static function ranking($type, $range, $limit = 50) {
		$field = $type === 'receiver' ? 'receiver_uid' : 'sender_uid';
		$where = self::displayStatusCond('o.');
		$params = array();
		if ($range === 'week') {
			$where .= ' AND o.create_date>=?';
			$params[] = strtotime(date('Y-m-d 00:00:00', strtotime('-6 days')));
		}
		$list = array();
		try {
			$list = db_sql_find_prepared(
				'SELECT o.' . $field . ' AS uid, SUM(o.total) AS amount, SUM(o.qty) AS qty, COUNT(*) AS cnt,'
				. ' u.username, u.nickname, u.avatar, u.gid'
				. ' FROM ' . self::table('laity_gift_orders') . ' o'
				. ' LEFT JOIN ' . self::table('user') . ' u ON u.uid=o.' . $field
				. ' WHERE ' . $where . ' AND u.uid IS NOT NULL'
				. ' GROUP BY o.' . $field . ', u.username, u.nickname, u.avatar, u.gid'
				. ' ORDER BY amount DESC, qty DESC, o.' . $field . ' ASC LIMIT ' . intval($limit),
				$params);
			if (!is_array($list)) $list = array();
			foreach ($list as &$r) {
				$r['avatar_url'] = self::avatarUrlFor($r['uid'], isset($r['avatar']) ? $r['avatar'] : 0);
				$r['gifts'] = array();
			}
			unset($r);
			// 礼物明细：榜单既展示礼物种类数量，也展示总金额，一次批量查询按人分组
			try { if (!empty($list)) {
				$uids = array();
				foreach ($list as $r) $uids[] = intval($r['uid']);
				$marks = implode(',', array_fill(0, count($uids), '?'));
				$detailWhere = self::displayStatusCond('o.') . ' AND o.' . $field . ' IN (' . $marks . ')';
				$detailParams = $uids;
				if ($range === 'week') {
					$detailWhere .= ' AND o.create_date>=?';
					$detailParams[] = strtotime(date('Y-m-d 00:00:00', strtotime('-6 days')));
				}
				$details = db_sql_find_prepared(
					'SELECT o.' . $field . ' AS uid, o.gift_name, o.gift_icon, o.effect,'
					. ' SUM(o.qty) AS qty, SUM(o.total) AS amount'
					. ' FROM ' . self::table('laity_gift_orders') . ' o'
					. ' WHERE ' . $detailWhere
					. ' GROUP BY o.' . $field . ', o.gift_name, o.gift_icon, o.effect'
					. ' ORDER BY amount DESC, qty DESC',
					$detailParams);
				if (is_array($details)) {
					$byUid = array();
					foreach ($details as $d) $byUid[intval($d['uid'])][] = $d;
					foreach ($list as &$r) {
						if (isset($byUid[intval($r['uid'])])) $r['gifts'] = $byUid[intval($r['uid'])];
					}
					unset($r);
				}
			} } catch (Throwable $e) { /* 明细失败不丢榜单 */ }
		} catch (Throwable $e) { $list = array(); }
		return $list;
	}

	public static function myOrders($uid, $direction, $page, $pageSize) {
		$field = $direction === 'received' ? 'receiver_uid' : 'sender_uid';
		$page = max(1, intval($page)); $pageSize = max(1, min(100, intval($pageSize)));
		$total = 0; $list = array();
		try {
			$row = db_sql_find_one_prepared(
				'SELECT COUNT(*) AS c FROM ' . self::table('laity_gift_orders')
				. ' WHERE ' . $field . '=? AND ' . self::displayStatusCond(), array(intval($uid)));
			$total = $row ? intval($row['c']) : 0;
			$offset = ($page - 1) * $pageSize;
			$list = db_sql_find_prepared(
				'SELECT o.*, su.username AS sender_name, su.nickname AS sender_nick,'
				. ' ru.username AS receiver_name, ru.nickname AS receiver_nick'
				. ' FROM ' . self::table('laity_gift_orders') . ' o'
				. ' LEFT JOIN ' . self::table('user') . ' su ON su.uid=o.sender_uid'
				. ' LEFT JOIN ' . self::table('user') . ' ru ON ru.uid=o.receiver_uid'
				. ' WHERE o.' . $field . '=? AND ' . self::displayStatusCond('o.') . ' ORDER BY o.id DESC LIMIT '
				. $offset . ',' . $pageSize, array(intval($uid)));
			if (!is_array($list)) $list = array();
		} catch (Throwable $e) { $list = array(); }
		return array('list' => $list, 'total' => $total);
	}

	public static function myStats($uid) {
		$stats = array('sent_amount' => 0, 'sent_qty' => 0, 'received_amount' => 0, 'received_qty' => 0);
		try {
			$row = db_sql_find_one_prepared(
				'SELECT COALESCE(SUM(total),0) AS amt, COALESCE(SUM(qty),0) AS qty FROM '
				. self::table('laity_gift_orders') . ' WHERE sender_uid=? AND ' . self::displayStatusCond(), array(intval($uid)));
			if ($row) { $stats['sent_amount'] = intval($row['amt']); $stats['sent_qty'] = intval($row['qty']); }
			$row = db_sql_find_one_prepared(
				'SELECT COALESCE(SUM(total),0) AS amt, COALESCE(SUM(qty),0) AS qty FROM '
				. self::table('laity_gift_orders') . ' WHERE receiver_uid=? AND ' . self::displayStatusCond(), array(intval($uid)));
			if ($row) { $stats['received_amount'] = intval($row['amt']); $stats['received_qty'] = intval($row['qty']); }
		} catch (Throwable $e) { /* 表未建静默 */ }
		return $stats;
	}

	// ---------- 后台 ----------

	public static function adminStats() {
		$stats = array('today_count' => 0, 'today_amount' => 0, 'total_count' => 0,
			'total_amount' => 0, 'pending_payout' => 0, 'gift_count' => 0);
		try {
			$dayStart = strtotime(date('Y-m-d 00:00:00'));
			$row = db_sql_find_one_prepared(
				'SELECT COUNT(*) AS c, COALESCE(SUM(total),0) AS amt FROM ' . self::table('laity_gift_orders')
				. ' WHERE create_date>=? AND status IN (1,2)', array($dayStart));
			if ($row) { $stats['today_count'] = intval($row['c']); $stats['today_amount'] = intval($row['amt']); }
			$row = db_sql_find_one_prepared(
				'SELECT COUNT(*) AS c, COALESCE(SUM(total),0) AS amt FROM ' . self::table('laity_gift_orders')
				. ' WHERE status IN (1,2)', array());
			if ($row) { $stats['total_count'] = intval($row['c']); $stats['total_amount'] = intval($row['amt']); }
			$stats['pending_payout'] = self::pendingPayoutCount();
			$stats['gift_count'] = count(self::gifts(false));
		} catch (Throwable $e) { /* 静默 */ }
		return $stats;
	}

	public static function adminOrders($status, $keyword, $page, $pageSize) {
		$page = max(1, intval($page)); $pageSize = max(1, min(100, intval($pageSize)));
		$where = array('1=1'); $params = array();
		if ($status !== '' && $status !== null) { $where[] = 'o.status=?'; $params[] = intval($status); }
		if (trim(strval($keyword)) !== '') {
			$where[] = '(su.username LIKE ? OR ru.username LIKE ? OR o.gift_name LIKE ? OR o.order_no LIKE ?)';
			$like = '%' . trim(strval($keyword)) . '%';
			$params[] = $like; $params[] = $like; $params[] = $like; $params[] = $like;
		}
		$from = ' FROM ' . self::table('laity_gift_orders') . ' o'
			. ' LEFT JOIN ' . self::table('user') . ' su ON su.uid=o.sender_uid'
			. ' LEFT JOIN ' . self::table('user') . ' ru ON ru.uid=o.receiver_uid'
			. ' WHERE ' . implode(' AND ', $where);
		$total = 0; $list = array();
		try {
			$row = db_sql_find_one_prepared('SELECT COUNT(*) AS c' . $from, $params);
			$total = $row ? intval($row['c']) : 0;
			$offset = ($page - 1) * $pageSize;
			$list = db_sql_find_prepared(
				'SELECT o.*, su.username AS sender_name, su.nickname AS sender_nick,'
				. ' ru.username AS receiver_name, ru.nickname AS receiver_nick' . $from
				. ' ORDER BY o.id DESC LIMIT ' . $offset . ',' . $pageSize, $params);
			if (!is_array($list)) $list = array();
		} catch (Throwable $e) { $list = array(); }
		return array('list' => $list, 'total' => $total);
	}

	public static function orderStatusLabel($status) {
		$labels = array(0 => '处理中', 1 => '已完成', 2 => '待补发', 3 => '已失败/退款');
		return isset($labels[intval($status)]) ? $labels[intval($status)] : '未知';
	}

	// ---------- 日志 / 通知 ----------

	public static function log($uid, $actorUid, $action, $refId = 0, $amount = 0, $detail = '') {
		global $longip;
		try {
			db_insert('laity_gift_logs', array(
				'uid' => intval($uid), 'actor_uid' => intval($actorUid),
				'action' => substr(strval($action), 0, 64), 'ref_id' => intval($refId),
				'amount' => intval($amount), 'detail' => substr(strval($detail), 0, 1000),
				'ip' => intval(isset($longip) ? $longip : 0), 'create_date' => time(),
			));
		} catch (Throwable $e) {
			error_log('[laity_gift] log failed: ' . $e->getMessage());
		}
	}

	public static function logActionLabels() {
		return array(
			'gift_send' => '送出礼物', 'gift_payout_pending' => '到账待补发',
			'gift_payout_retry' => '管理员补发到账',
			'admin_gift_create' => '创建礼物', 'admin_gift_save' => '保存礼物',
			'admin_gift_delete' => '删除礼物', 'admin_save_settings' => '保存功能设置',
		);
	}

	public static function logDetailText($detail) {
		$detail = trim(strval($detail));
		if ($detail === '') return '—';
		$labels = array('gift' => '礼物', 'qty' => '数量', 'receiver' => '收礼人', 'name' => '名称');
		$parts = preg_split('/\b(gift|qty|receiver|name)=/', $detail, -1, PREG_SPLIT_DELIM_CAPTURE);
		if (count($parts) <= 1) return $detail;
		$out = array();
		for ($i = 1; $i < count($parts); $i += 2) {
			$key = $parts[$i];
			$val = isset($parts[$i + 1]) ? trim($parts[$i + 1]) : '';
			$out[] = (isset($labels[$key]) ? $labels[$key] : $key) . '：' . $val;
		}
		return $out ? implode('；', $out) : $detail;
	}

	public static function adminLogs($filters, $page, $pageSize) {
		$page = max(1, intval($page)); $pageSize = max(1, min(100, intval($pageSize)));
		$where = array('1=1'); $params = array();
		if (!empty($filters['uid'])) { $where[] = 'l.uid=?'; $params[] = intval($filters['uid']); }
		if (!empty($filters['action'])) { $where[] = 'l.action=?'; $params[] = strval($filters['action']); }
		$from = ' FROM ' . self::table('laity_gift_logs') . ' l'
			. ' LEFT JOIN ' . self::table('user') . ' u ON u.uid=l.uid'
			. ' LEFT JOIN ' . self::table('user') . ' a ON a.uid=l.actor_uid'
			. ' WHERE ' . implode(' AND ', $where);
		$total = 0; $list = array();
		try {
			$row = db_sql_find_one_prepared('SELECT COUNT(*) AS c' . $from, $params);
			$total = $row ? intval($row['c']) : 0;
			$offset = ($page - 1) * $pageSize;
			$list = db_sql_find_prepared(
				'SELECT l.*, u.username, u.nickname, a.username AS actor_name' . $from
				. ' ORDER BY l.id DESC LIMIT ' . $offset . ',' . $pageSize, $params);
			if (!is_array($list)) $list = array();
		} catch (Throwable $e) { $list = array(); }
		$labels = self::logActionLabels();
		foreach ($list as &$r) {
			$r['action_label'] = isset($labels[$r['action']]) ? $labels[$r['action']] : '其他操作';
			$r['detail_text'] = self::logDetailText($r['detail']);
			$r['display_name'] = !empty($r['nickname']) ? $r['nickname'] : $r['username'];
		}
		unset($r);
		return array('list' => $list, 'total' => $total);
	}

	public static function notify($uid, $title, $content) {
		$uid = intval($uid);
		if ($uid <= 0) return;
		try {
			if (function_exists('notify_create')) {
				notify_create($uid, 0, 'system', 0, 0, $title . '：' . $content, array(
					'message' => $content, 'icon' => 'ti-gift',
					'url' => url('laity_gift', array('tab' => 'mine', 'dir' => 'received')),
				));
			}
		} catch (Throwable $e) {
			error_log('[laity_gift] notify failed: ' . $e->getMessage());
		}
	}
}
