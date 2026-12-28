<?php
!defined('DEBUG') AND exit('Access Denied.');

/**
 * 靓号中心核心服务：资产、商城、佩戴、回收、续费、转让、后台库存。
 *
 * 并发设计说明：
 * CreditsService::add/sub 内部自带 START TRANSACTION/COMMIT，
 * 因此不能把“资产更新 + 积分”包进一个外层事务（内层 START 会隐式提交外层）。
 * 本插件采用手册 15 章推荐模式：GET_LOCK 串行化同用户操作 +
 * CAS 状态预留（status 8）+ 唯一约束幂等订单 + 失败补偿退款/释放预留。
 */
class VanityService {
	const STATUS_UNLISTED = 0;
	const STATUS_SHOP = 1;
	const STATUS_DRAW = 2;
	const STATUS_AUCTION = 3;
	const STATUS_OWNED = 4;
	const STATUS_FROZEN = 5;
	const STATUS_RECYCLED = 6;
	const STATUS_PRIZE = 7; // 大奖活动锁定中（不可商城/抽池/竞拍/发放）
	const STATUS_RESERVED = 8;

	private static $settingsCache = null;
	private static $displayCache = array();

	public static function defaults() {
		return array(
			'enabled' => 1, 'shop_enabled' => 1, 'draw_enabled' => 1,
			'auction_enabled' => 1,
			'transfer_enabled' => 0, 'recycle_enabled' => 1, 'renew_enabled' => 1,
			'effects_enabled' => 1, 'pattern_special' => 1, 'pattern_birthday' => 1,
			'credits_type' => 'credits',
			'display_mode_default' => 1, // 1 佩戴靓号 4 不展示（v1.1.0 起只有两项，旧值运行时映射）
			'shop_max_own' => 20, 'shop_daily_limit' => 5,
			'min_register_days' => 0, 'min_posts' => 0, 'allowed_gids' => '',
			'default_expire_days' => 0,
			'draw_price' => 200, 'draw_multi_count' => 10, 'draw_multi_price' => 1800,
			'draw_daily_limit' => 30,
			'draw_weights' => array(1 => 7000, 2 => 2000, 3 => 700, 4 => 250, 5 => 50),
			'draw_ticker_enabled' => 1, 'draw_ticker_count' => 20,
			// 自定义大奖抽取：后台设 1 个大奖靓号，每人每轮抽一次；概率内部万分比（100=1%）
			'prize_enabled' => 0, 'prize_title' => '大奖靓号抽取', 'prize_number' => '', 'prize_number_id' => 0,
			'prize_start' => 0, 'prize_end' => 0, 'prize_chance_bp' => 100, 'prize_cost' => 0,
			'prize_round' => 1, 'prize_winner_uid' => 0, 'prize_won_date' => 0,
			// 付费追加抽奖（每轮可编辑）：开启后已抽未中可付费再抽，默认每人最多追加 1 次
			'prize_extra_enabled' => 0, 'prize_extra_cost' => 0, 'prize_extra_max' => 1,
			'pity_threshold' => 30, 'pity_rarity' => 3,
			'recycle_percent' => 50, 'recycle_daily_limit' => 10,
			'renew_days' => 365, 'renew_percent' => 50,
			'transfer_fee_percent' => 5,
			'auction_extend_window' => 300, 'auction_extend_seconds' => 300,
			'user_auction_enabled' => 1, 'user_auction_min_start' => 100,
			'user_auction_max_start' => 1000000, 'user_auction_max_hours' => 168,
			'user_auction_max_active' => 3,
			'rarity_meta' => VanityPatternService::rarityDefaults(),
			// 发现页图标只能用核心自带 Tabler 子集里的类名（ti-crown 不在子集内，会显示为空白）
			'discover_name' => '靓号中心', 'discover_icon' => 'ti-crown', 'discover_rank' => 50,
		);
	}

	public static function settings($force = false) {
		if (self::$settingsCache !== null && !$force) return self::$settingsCache;
		$saved = function_exists('setting_get') ? setting_get('laity_vanity') : null;
		$settings = self::defaults();
		if (is_array($saved)) {
			foreach ($saved as $k => $v) {
				if ($k === 'rarity_meta' && is_array($v)) {
					foreach ($v as $r => $meta) {
						if (isset($settings['rarity_meta'][$r]) && is_array($meta)) {
							$settings['rarity_meta'][$r] = array_merge($settings['rarity_meta'][$r], $meta);
						}
					}
				} elseif ($k === 'draw_weights' && is_array($v)) {
					foreach ($v as $r => $w) $settings['draw_weights'][intval($r)] = max(0, intval($w));
				} else {
					$settings[$k] = $v;
				}
			}
		}
		// v1.1.0 删除真实 UID 徽章：旧设置键直接剔除，默认展示方式映射为两项
		unset($settings['uid_badge_enabled'], $settings['uid_badge_min_rarity']);
		$settings['display_mode_default'] = self::normalizeDefaultDisplayMode(
			isset($settings['display_mode_default']) ? $settings['display_mode_default'] : 1);
		if (!in_array($settings['credits_type'], array('credits', 'golds', 'rmbs'), true)) {
			$settings['credits_type'] = 'credits';
		}
		// v1.0.10 起靓号支持 1-12 位：旧设置里若残留最小位数键，一律钳制为 1，不再卡住 1-2 位号码。
		foreach (array('min_digits', 'number_min_digits', 'min_number_digits', 'digits_min') as $legacyMinKey) {
			if (isset($settings[$legacyMinKey])) $settings[$legacyMinKey] = 1;
		}
		$settings['discover_icon'] = self::normalizeDiscoverIcon(isset($settings['discover_icon']) ? $settings['discover_icon'] : '');
		self::$settingsCache = $settings;
		return $settings;
	}

	/** 发现页可选图标：均为核心 view/vendor/tabler-icons 子集内真实存在的官方图标。 */
	public static function discoverIcons() {
		return array(
			'ti-crown' => '皇冠', 'ti-medal' => '勋章', 'ti-coins' => '金币',
			'ti-shopping-bag' => '购物袋', 'ti-hash' => '井号', 'ti-sparkles' => '闪光',
			'ti-trophy' => '奖杯', 'ti-gift' => '礼物', 'ti-star' => '星星',
			'ti-ticket' => '票券', 'ti-award' => '奖牌', 'ti-gavel' => '竞拍锤',
		);
	}

	/** 归一化发现页图标：容忍 crown / ti ti-crown 写法，不在官方子集白名单内一律回退 ti-crown。 */
	public static function normalizeDiscoverIcon($icon) {
		$icon = strtolower(trim(strval($icon)));
		$icon = preg_replace('/^ti\s+/', '', $icon);
		if ($icon !== '' && strpos($icon, 'ti-') !== 0) $icon = 'ti-' . $icon;
		return isset(self::discoverIcons()[$icon]) ? $icon : 'ti-crown';
	}

	public static function saveSettings($settings) {
		unset($settings['uid_badge_enabled'], $settings['uid_badge_min_rarity']);
		if (isset($settings['display_mode_default'])) {
			$settings['display_mode_default'] = self::normalizeDefaultDisplayMode($settings['display_mode_default']);
		}
		$merged = array_merge(self::settings(true), $settings);
		unset($merged['uid_badge_enabled'], $merged['uid_badge_min_rarity']);
		setting_set('laity_vanity', $merged);
		self::$settingsCache = $merged;
		self::$displayCache = array();
		return $merged;
	}

	/** 内部权重为万分比整数（7000 = 70%）；后台以百分比编辑，保存换算回内部值保持兼容。 */
	public static function weightToPercent($weight) {
		$pct = max(0, intval($weight)) / 100;
		$text = number_format($pct, 2, '.', '');
		$text = rtrim(rtrim($text, '0'), '.');
		return $text === '' ? '0' : $text;
	}

	public static function percentToWeight($percent) {
		$pct = is_numeric($percent) ? floatval($percent) : 0;
		$pct = max(0, min(100, $pct));
		return intval(round($pct * 100));
	}

	public static function rarityMeta($rarity) {
		$s = self::settings();
		$rarity = max(1, min(5, intval($rarity)));
		return isset($s['rarity_meta'][$rarity]) ? $s['rarity_meta'][$rarity] : VanityPatternService::rarityDefaults()[$rarity];
	}

	public static function statusLabel($status) {
		$map = array(0 => '未上架', 1 => '商城在售', 2 => '抽号奖池', 3 => '竞拍中', 4 => '已拥有', 5 => '已冻结', 6 => '已回收', 7 => '大奖活动中', 8 => '处理中');
		return isset($map[intval($status)]) ? $map[intval($status)] : '未知';
	}

	/** 展示方式只有两项：1 佩戴靓号 / 4 不展示。旧值映射：含佩戴(1,3)->1，仅UID徽章或不展示(2,4)->4；0/未知用 $fallback。 */
	public static function normalizeDisplayMode($mode, $fallback = 1) {
		$mode = intval($mode);
		if ($mode === 1 || $mode === 3) return 1;
		if ($mode === 2 || $mode === 4) return 4;
		return intval($fallback) === 4 ? 4 : 1;
	}

	/**
	 * 后台「默认展示方式」的旧值映射（与单用户不同）：
	 * 旧默认 2 是「仅真实 UID 徽章」，UID 徽章已删除，若映射成不展示，
	 * 所有 display_mode=0（跟随默认）且已佩戴的用户徽章会全站消失（v1.1.5 修复）。
	 * 因此默认旧值 2 -> 佩戴靓号；只有明确存为 4 才是不展示。
	 */
	public static function normalizeDefaultDisplayMode($mode) {
		return intval($mode) === 4 ? 4 : 1;
	}

	public static function displayModeLabel($mode) {
		return self::normalizeDisplayMode($mode, 1) === 4 ? '不展示' : '佩戴靓号';
	}

	public static function sourceLabel($source) {
		$map = array('shop' => '商城购买', 'draw' => '随机抽号', 'auction' => '竞拍成交', 'grant' => '管理员发放', 'custom' => '管理员自定义', 'transfer' => '用户转让', 'prize' => '大奖抽取中奖', 'seed' => '系统库存', 'import' => '后台导入', 'generate' => '后台生成');
		if (isset($map[$source])) return $map[$source];
		return strval($source) === '' ? '系统库存' : '其他来源';
	}

	/** 审计日志动作代码 -> 中文（底层存储保留代码，展示与筛选全部中文）。 */
	public static function logActionLabels() {
		return array(
			'buy' => '商城购买成功',
			'draw' => '随机抽号',
			'wear' => '佩戴靓号',
			'unwear' => '取消佩戴',
			'recycle' => '回收靓号',
			'renew' => '续费靓号',
			'transfer_out' => '转让转出',
			'transfer_in' => '转让转入',
			'grant' => '管理员发放并佩戴',
			'admin_custom_create' => '管理员自定义创建',
			'admin_custom_assign' => '管理员自定义发放',
			'admin_custom_wear' => '管理员设为自己佩戴',
			'admin_update_number' => '管理员修改库存号码',
			'admin_batch_delete_numbers' => '管理员批量删除库存靓号',
			'admin_save_settings' => '管理员保存插件设置',
			'admin_scan_badges' => '管理员批量扫描真实 UID 徽章',
			'uid_badge_revoke' => '撤销真实 UID 徽章',
			'admin_uid_badge_toggle' => '管理员开关真实 UID 徽章',
			'admin_wear' => '管理员为用户设置佩戴靓号',
			'admin_unwear' => '管理员取消用户佩戴靓号',
			'admin_display_mode' => '管理员修改用户展示方式',
			'freeze' => '冻结靓号',
			'unfreeze' => '解冻靓号',
			'admin_revoke' => '管理员回收用户靓号',
			'expired' => '靓号过期回收',
			'auction_create' => '后台创建竞拍',
			'auction_user_create' => '用户上架竞拍',
			'auction_bid' => '竞拍出价冻结',
			'auction_won' => '竞拍成交',
			'auction_sale_income' => '竞拍出售收入到账',
			'auction_payout_failed' => '竞拍卖家打款失败',
			'auction_failed' => '竞拍流拍',
			'auction_cancel' => '取消竞拍',
			'auction_edit' => '编辑竞拍',
			'auction_settle_failed' => '竞拍结算失败退款',
			'auction_refund_retry' => '竞拍退款重试成功',
			'prize_draw' => '大奖抽取未中奖',
			'prize_win' => '大奖抽取中奖',
			'admin_prize_save' => '管理员保存大奖活动设置',
			'admin_prize_new_round' => '管理员开启大奖新一轮',
			'admin_prize_extend' => '管理员追加大奖活动时间',
			'admin_prize_reopen' => '管理员重新开放大奖轮次',
			'admin_prize_edit_round' => '管理员编辑大奖轮次',
			'charge_amount_mismatch' => '扣款金额异常已退款',
			'refund_failed' => '退款失败',
		);
	}

	public static function logActionLabel($action) {
		$map = self::logActionLabels();
		return isset($map[$action]) ? $map[$action] : '其他操作';
	}

	/** 审计日志动作分类（筛选下拉 + 胶囊配色/图标）：key => 文案 key/图标/色调/动作列表。 */
	public static function logActionCategories() {
		return array(
			'buy' => array('label_key' => 'laity_vanity_admin_log_cat_buy', 'icon' => 'ti-shopping-cart', 'tone' => 'blue',
				'actions' => array('buy')),
			'draw' => array('label_key' => 'laity_vanity_admin_log_cat_draw', 'icon' => 'ti-dice', 'tone' => 'violet',
				'actions' => array('draw')),
			'prize' => array('label_key' => 'laity_vanity_admin_log_cat_prize', 'icon' => 'ti-trophy', 'tone' => 'gold',
				'actions' => array('prize_draw', 'prize_win')),
			'auction' => array('label_key' => 'laity_vanity_admin_log_cat_auction', 'icon' => 'ti-gavel', 'tone' => 'orange',
				'actions' => array('auction_create', 'auction_user_create', 'auction_bid', 'auction_won', 'auction_sale_income',
					'auction_payout_failed', 'auction_failed', 'auction_cancel', 'auction_edit', 'auction_settle_failed', 'auction_refund_retry')),
			'grant' => array('label_key' => 'laity_vanity_admin_log_cat_grant', 'icon' => 'ti-gift', 'tone' => 'green',
				'actions' => array('grant', 'admin_custom_create', 'admin_custom_assign', 'admin_custom_wear', 'admin_wear')),
			'recycle' => array('label_key' => 'laity_vanity_admin_log_cat_recycle', 'icon' => 'ti-refresh', 'tone' => 'red',
				'actions' => array('recycle', 'expired', 'admin_revoke', 'freeze', 'unfreeze')),
			'transfer' => array('label_key' => 'laity_vanity_admin_log_cat_transfer', 'icon' => 'ti-arrows-exchange', 'tone' => 'teal',
				'actions' => array('transfer_out', 'transfer_in', 'renew', 'wear', 'unwear')),
			'settings' => array('label_key' => 'laity_vanity_admin_log_cat_settings', 'icon' => 'ti-settings', 'tone' => 'gray',
				'actions' => array('admin_save_settings', 'admin_prize_save', 'admin_prize_new_round', 'admin_prize_extend', 'admin_prize_reopen', 'admin_prize_edit_round', 'admin_update_number',
					'admin_display_mode', 'admin_unwear', 'admin_scan_badges', 'uid_badge_revoke', 'admin_uid_badge_toggle', 'admin_batch_delete_numbers')),
			'other' => array('label_key' => 'laity_vanity_admin_log_cat_other', 'icon' => 'ti-alert-triangle', 'tone' => 'red',
				'actions' => array('charge_amount_mismatch', 'refund_failed')),
		);
	}

	public static function logActionCategoryKey($action) {
		foreach (self::logActionCategories() as $key => $cat) {
			if (in_array($action, $cat['actions'], true)) return $key;
		}
		return 'other';
	}

	/** 动作胶囊语义色调（浅底深字）：同一动作颜色全站一致。 */
	public static function logActionTone($action) {
		$map = array(
			'buy' => 'gold', 'prize_win' => 'gold', 'draw' => 'green',
			'auction_bid' => 'blue', 'auction_won' => 'violet', 'auction_sale_income' => 'violet',
			'auction_create' => 'blue', 'auction_user_create' => 'blue', 'auction_edit' => 'blue',
			'auction_failed' => 'gray', 'auction_cancel' => 'gray',
			'grant' => 'teal', 'admin_custom_create' => 'teal', 'admin_custom_assign' => 'teal',
			'admin_custom_wear' => 'teal', 'admin_wear' => 'teal',
			'recycle' => 'red', 'expired' => 'red', 'admin_revoke' => 'red', 'freeze' => 'red',
			'uid_badge_revoke' => 'red', 'unfreeze' => 'green',
			'auction_refund_retry' => 'orange', 'auction_settle_failed' => 'orange',
			'auction_payout_failed' => 'orange', 'refund_failed' => 'orange',
			'charge_amount_mismatch' => 'orange',
			'admin_save_settings' => 'gray', 'admin_prize_save' => 'gray',
			'admin_prize_new_round' => 'gray', 'admin_prize_extend' => 'blue', 'admin_prize_reopen' => 'green',
			'admin_prize_edit_round' => 'gray', 'admin_update_number' => 'gray', 'admin_batch_delete_numbers' => 'red',
			'admin_scan_badges' => 'gray', 'admin_uid_badge_toggle' => 'gray',
			'wear' => 'indigo', 'unwear' => 'indigo', 'admin_unwear' => 'indigo',
			'admin_display_mode' => 'indigo',
			'transfer_out' => 'teal', 'transfer_in' => 'teal', 'renew' => 'blue',
			'prize_draw' => 'violet',
		);
		if (isset($map[$action])) return $map[$action];
		$cats = self::logActionCategories();
		$cat = self::logActionCategoryKey($action);
		return isset($cats[$cat]) ? $cats[$cat]['tone'] : 'gray';
	}

	/** 相对时间（审计日志右侧）：刚刚/N分钟前/N小时前/N天前，超过 30 天显示日期。 */
	public static function logRelativeTime($ts) {
		$ts = intval($ts);
		if ($ts <= 0) return '—';
		$diff = time() - $ts;
		if ($diff < 60) return lang('laity_vanity_time_just_now');
		if ($diff < 3600) return str_replace('{n}', (string)max(1, intval($diff / 60)), lang('laity_vanity_time_minutes_ago'));
		if ($diff < 86400) return str_replace('{n}', (string)max(1, intval($diff / 3600)), lang('laity_vanity_time_hours_ago'));
		if ($diff < 86400 * 30) return str_replace('{n}', (string)max(1, intval($diff / 86400)), lang('laity_vanity_time_days_ago'));
		return date('Y-m-d', $ts);
	}

	public static function orderTypeLabel($type) {
		$map = array('buy' => '商城购买', 'draw' => '随机抽号', 'recycle' => '回收', 'renew' => '续费',
			'transfer' => '转让手续费', 'prize_draw' => '大奖抽取', 'auction' => '竞拍成交支出', 'auction_sale' => '竞拍出售收入');
		return isset($map[$type]) ? $map[$type] : '其他类型';
	}

	public static function orderStatusLabel($status) {
		$map = array('paid' => '已完成', 'pending' => '处理中', 'failed' => '失败', 'refunded' => '已退款');
		return isset($map[$status]) ? $map[$status] : '未知状态';
	}

	/** 积分字段名 -> 站点中文名称。 */
	public static function creditsFieldLabel($type) {
		global $conf;
		if ($type === 'golds') return !empty($conf['golds_name']) ? $conf['golds_name'] : '金币';
		if ($type === 'rmbs') return !empty($conf['rmbs_name']) ? $conf['rmbs_name'] : 'RMB';
		return !empty($conf['credits_name']) ? $conf['credits_name'] : '积分';
	}

	/** 审计日志详情 -> 中文逐项文案：解析 key=value / JSON，未知键隐藏原始键名。 */
	public static function logDetailText($detail) {
		$detail = trim(strval($detail));
		if ($detail === '') return '—';
		$keyLabels = array(
			'auction_id' => '竞拍编号', 'to_uid' => '转给用户 UID', 'from_uid' => '转出用户 UID',
			'buyer_uid' => '买家 UID', 'seller_uid' => '卖家 UID', 'status' => '号码状态',
			'scanned' => '已扫描用户数', 'granted' => '已发放数量', 'count' => '抽号次数',
			'expected' => '应扣金额', 'actual' => '实际扣款', 'order_no' => '订单号',
			'reason' => '原因', 'number' => '靓号', 'amount' => '金额', 'price' => '价格',
			'changes' => '修改内容', 'display_mode' => '展示方式', 'enabled' => '开关状态',
			'round' => '轮次', 'chance' => '中奖概率', 'cost' => '费用', 'rarity' => '稀有度', 'price' => '价格',
		);
		$parts = array();
		$json = json_decode($detail, true);
		if (is_array($json)) {
			foreach ($json as $k => $v) {
				if (is_array($v) || is_object($v)) continue;
				$label = isset($keyLabels[$k]) ? $keyLabels[$k] : '其他信息';
				$parts[] = $label . '：' . self::logDetailValue($k, $v);
			}
			return $parts ? implode('；', $parts) : '—';
		}
		$rest = $detail;
		if (preg_match_all('/\b([a-z_]+)=([^\s]+)/', $detail, $m, PREG_SET_ORDER)) {
			foreach ($m as $pair) {
				$label = isset($keyLabels[$pair[1]]) ? $keyLabels[$pair[1]] : '其他信息';
				$parts[] = $label . '：' . self::logDetailValue($pair[1], $pair[2]);
			}
			$rest = trim(preg_replace('/\b[a-z_]+=[^\s]+/', '', $detail));
		}
		if ($rest !== '') {
			if (preg_match('/^LV[0-9A-Za-z]+$/', $rest)) $parts[] = '订单号：' . $rest;
			elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rest)) $parts[] = '新到期日：' . $rest;
			else $parts[] = ($parts ? '说明：' : '原因/说明：') . $rest;
		}
		return $parts ? implode('；', $parts) : '—';
	}

	private static function logDetailValue($key, $value) {
		if ($key === 'status' && is_numeric($value)) return self::statusLabel(intval($value));
		return strval($value);
	}

	public static function creditsTypeLabel() {
		global $conf;
		$type = self::settings()['credits_type'];
		if ($type === 'golds') return !empty($conf['golds_name']) ? $conf['golds_name'] : '金币';
		if ($type === 'rmbs') return !empty($conf['rmbs_name']) ? $conf['rmbs_name'] : 'RMB';
		return !empty($conf['credits_name']) ? $conf['credits_name'] : '积分';
	}

	public static function balance($uid) {
		$user = user_read(intval($uid));
		if (empty($user)) return 0;
		$type = self::settings()['credits_type'];
		return isset($user[$type]) ? intval($user[$type]) : 0;
	}

	// ---------- 基础工具 ----------
	public static function table($name) {
		global $db;
		return $db->tablepre . $name;
	}

	public static function acquireLock($key, $timeout = 5) {
		global $db;
		$key = substr(preg_replace('/[^a-zA-Z0-9_]/', '_', strval($key)), 0, 64);
		try {
			if (empty($db->wlink) && method_exists($db, 'connect_master')) $db->connect_master();
			if (empty($db->wlink)) return false;
			$stmt = $db->wlink->prepare('SELECT GET_LOCK(?, ?) AS lk');
			$stmt->execute(array($key, intval($timeout)));
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			$stmt->closeCursor();
			return !empty($row) && intval($row['lk']) === 1;
		} catch (Throwable $e) {
			error_log('[laity_vanity] GET_LOCK failed: ' . $e->getMessage());
			return false;
		}
	}

	public static function releaseLock($key) {
		global $db;
		$key = substr(preg_replace('/[^a-zA-Z0-9_]/', '_', strval($key)), 0, 64);
		try {
			if (!empty($db->wlink)) {
				$stmt = $db->wlink->prepare('SELECT RELEASE_LOCK(?)');
				$stmt->execute(array($key));
				$stmt->closeCursor();
			}
		} catch (Throwable $e) {
			error_log('[laity_vanity] RELEASE_LOCK failed: ' . $e->getMessage());
		}
	}

	public static function userLockKey($uid) { return 'laity_vanity_u_' . intval($uid); }

	private static function creditsService() {
		global $db, $conf;
		if (!class_exists('CreditsService', false)) include_once APP_PATH . 'lib/CreditsService.php';
		return new CreditsService($db, $conf);
	}

	/** 扣款并校验实际变动额（防积分钩子改额导致少扣多得）。 */
	public static function charge($uid, $amount, $reason) {
		$amount = intval($amount);
		if ($amount <= 0) return array('ok' => true, 'balance' => self::balance($uid), 'change' => 0);
		$type = self::settings()['credits_type'];
		$r = self::creditsService()->sub(intval($uid), $type, $amount, $reason, -1, true);
		if (empty($r['ok'])) return $r;
		$actual = isset($r['change']) ? abs(intval($r['change'])) : $amount;
		if ($actual !== $amount) {
			// 钩子改了金额：退回实际扣款并判定失败，避免价格被绕过
			if ($actual > 0) self::refund($uid, $actual, $reason . '（金额异常退款）');
			self::log($uid, 0, 'charge_amount_mismatch', 0, '', $amount, 'expected=' . $amount . ' actual=' . $actual);
			return array('ok' => false, 'message' => '积分扣减金额异常，已自动退款，请联系管理员');
		}
		return $r;
	}

	public static function refund($uid, $amount, $reason) {
		$amount = intval($amount);
		if ($amount <= 0) return array('ok' => true, 'change' => 0);
		$type = self::settings()['credits_type'];
		$r = self::creditsService()->add(intval($uid), $type, $amount, $reason, -1, true);
		if (!empty($r['ok'])) {
			$actual = isset($r['change']) ? abs(intval($r['change'])) : $amount;
			if ($actual < $amount) {
				// 积分钩子改小了到账额：只补差额一次，仍不足则判定失败走待重试
				$top = self::creditsService()->add(intval($uid), $type, $amount - $actual, $reason . '（补差额）', -1, true);
				$topActual = !empty($top['ok']) && isset($top['change']) ? abs(intval($top['change'])) : 0;
				if ($actual + $topActual < $amount) {
					self::log($uid, 0, 'refund_failed', 0, '', $amount, 'expected=' . $amount . ' actual=' . ($actual + $topActual));
					return array('ok' => false, 'message' => '积分到账金额异常，请联系管理员处理', 'change' => $actual + $topActual);
				}
				$r['change'] = $amount;
			}
		}
		if (empty($r['ok'])) {
			self::log($uid, 0, 'refund_failed', 0, '', $amount, isset($r['message']) ? $r['message'] : '');
			if (function_exists('xn_log')) xn_log('[laity_vanity] refund failed uid=' . intval($uid) . ' amount=' . $amount, 'error');
		}
		return $r;
	}

	public static function idemKey($uid, $action, $clientKey) {
		$clientKey = trim(strval($clientKey));
		if ($clientKey === '') $clientKey = bin2hex(random_bytes(16));
		return hash('sha256', intval($uid) . '|' . $action . '|' . $clientKey);
	}

	public static function findOrderByIdem($idemKey) {
		$row = db_find_one('laity_vanity_orders', array('idem_key' => $idemKey));
		return $row ? $row : null;
	}

	public static function createOrder($uid, $type, $amount, $idemKey, $numberId = 0, $number = '', $detail = array()) {
		$now = time();
		$orderNo = 'LV' . date('YmdHis', $now) . strtoupper(bin2hex(random_bytes(4)));
		$id = db_insert('laity_vanity_orders', array(
			'order_no' => $orderNo, 'uid' => intval($uid), 'number_id' => intval($numberId),
			'number' => strval($number), 'type' => $type, 'amount' => intval($amount),
			'credits_type' => self::settings()['credits_type'], 'status' => 'pending',
			'idem_key' => $idemKey, 'detail' => xn_json_encode($detail),
			'create_date' => $now, 'update_date' => $now,
		));
		if (!$id) return null;
		return db_find_one('laity_vanity_orders', array('id' => intval($id)));
	}

	public static function updateOrder($orderId, $status, $detail = null) {
		$update = array('status' => $status, 'update_date' => time());
		if ($detail !== null) $update['detail'] = is_string($detail) ? $detail : xn_json_encode($detail);
		return db_update('laity_vanity_orders', array('id' => intval($orderId)), $update);
	}

	public static function log($uid, $actorUid, $action, $numberId = 0, $number = '', $amount = 0, $detail = '') {
		global $longip;
		try {
			db_insert('laity_vanity_logs', array(
				'uid' => intval($uid), 'actor_uid' => intval($actorUid), 'action' => substr(strval($action), 0, 64),
				'number_id' => intval($numberId), 'number' => substr(strval($number), 0, 32),
				'amount' => intval($amount), 'detail' => substr(strval($detail), 0, 1000),
				'ip' => intval(isset($longip) ? $longip : 0), 'create_date' => time(),
			));
		} catch (Throwable $e) {
			error_log('[laity_vanity] log failed: ' . $e->getMessage());
		}
	}

	public static function notify($uid, $title, $content) {
		$uid = intval($uid);
		if ($uid <= 0) return;
		try {
			if (function_exists('notify_create')) {
				notify_create($uid, 0, 'system', 0, 0, $title . '：' . $content, array(
					'message' => $content, 'icon' => 'ti-crown', 'url' => url('laity_vanity', array('tab' => 'mine')),
				));
			}
		} catch (Throwable $e) {
			error_log('[laity_vanity] notify failed: ' . $e->getMessage());
		}
	}

	public static function eligibility($uid) {
		$s = self::settings();
		if (empty($s['enabled'])) return array('ok' => false, 'message' => '靓号中心已关闭');
		$user = user_read(intval($uid));
		if (empty($user)) return array('ok' => false, 'message' => '请先登录');
		if (!empty($user['ban_type']) && intval($user['ban_type']) >= 2) {
			return array('ok' => false, 'message' => '账号状态异常，无法参与靓号活动');
		}
		$allowed = trim(strval($s['allowed_gids']));
		if ($allowed !== '') {
			$gids = array_filter(array_map('intval', explode(',', $allowed)));
			if (!in_array(intval($user['gid']), $gids, true) && intval($user['gid']) !== 1) {
				return array('ok' => false, 'message' => '当前用户组暂无参与资格');
			}
		}
		if (intval($s['min_register_days']) > 0) {
			$days = floor((time() - intval($user['create_date'])) / 86400);
			if ($days < intval($s['min_register_days'])) {
				return array('ok' => false, 'message' => '注册满 ' . intval($s['min_register_days']) . ' 天后可参与');
			}
		}
		if (intval($s['min_posts']) > 0 && (intval($user['threads']) + intval($user['posts'])) < intval($s['min_posts'])) {
			return array('ok' => false, 'message' => '发帖+回帖达到 ' . intval($s['min_posts']) . ' 后可参与');
		}
		return array('ok' => true, 'user' => $user);
	}

	public static function ownCount($uid) {
		return intval(db_count('laity_vanity_numbers', array('owner_uid' => intval($uid), 'status' => self::STATUS_OWNED)));
	}

	public static function dailyOrderCount($uid, $type) {
		$today = strtotime(date('Y-m-d'));
		$row = db_sql_find_one_prepared(
			'SELECT COUNT(*) AS c FROM ' . self::table('laity_vanity_orders') . ' WHERE uid=? AND type=? AND status=? AND create_date>=?',
			array(intval($uid), $type, 'paid', $today)
		);
		return $row ? intval($row['c']) : 0;
	}

	private static function checkOwnLimit($uid, $add = 1) {
		$max = intval(self::settings()['shop_max_own']);
		if ($max > 0 && self::ownCount($uid) + $add > $max) {
			return array('ok' => false, 'message' => '最多拥有 ' . $max . ' 个靓号，请先回收不用的号码');
		}
		return array('ok' => true);
	}

	private static function expireAt() {
		$days = intval(self::settings()['default_expire_days']);
		return $days > 0 ? time() + $days * 86400 : 0;
	}

	/** 事务包裹非积分更新；失败返回 false。 */
	public static function transaction($callback) {
		db_exec('START TRANSACTION');
		try {
			$r = call_user_func($callback);
			if ($r === false) {
				db_exec('ROLLBACK');
				return false;
			}
			db_exec('COMMIT');
			return $r;
		} catch (Throwable $e) {
			db_exec('ROLLBACK');
			error_log('[laity_vanity] transaction failed: ' . $e->getMessage());
			return false;
		}
	}

	// ---------- 商城购买 ----------
	public static function buy($uid, $numberId, $clientIdem) {
		$uid = intval($uid); $numberId = intval($numberId);
		$s = self::settings();
		if (empty($s['shop_enabled'])) return array('ok' => false, 'message' => '靓号商城已关闭');
		$elig = self::eligibility($uid);
		if (empty($elig['ok'])) return $elig;
		$idem = self::idemKey($uid, 'buy', $clientIdem);
		$existing = self::findOrderByIdem($idem);
		if ($existing && $existing['status'] === 'paid') {
			return array('ok' => true, 'message' => '购买成功，靓号 ' . $existing['number'] . ' 已到账', 'number' => $existing['number'], 'idempotent' => true);
		}
		if (!self::acquireLock(self::userLockKey($uid))) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			$existing = self::findOrderByIdem($idem);
			if ($existing && $existing['status'] === 'paid') {
				return array('ok' => true, 'message' => '购买成功，靓号 ' . $existing['number'] . ' 已到账', 'number' => $existing['number'], 'idempotent' => true);
			}
			if ($existing && $existing['status'] === 'pending') {
				return array('ok' => false, 'message' => '订单处理中，请勿重复提交');
			}
			$limit = self::checkOwnLimit($uid);
			if (empty($limit['ok'])) return $limit;
			if (intval($s['shop_daily_limit']) > 0 && self::dailyOrderCount($uid, 'buy') >= intval($s['shop_daily_limit'])) {
				return array('ok' => false, 'message' => '今日购买次数已达上限');
			}
			$row = db_find_one('laity_vanity_numbers', array('id' => $numberId));
			if (empty($row) || intval($row['status']) !== self::STATUS_SHOP) {
				return array('ok' => false, 'message' => '该靓号已售出或已下架');
			}
			$price = intval($row['price']);
			if ($price < 0) return array('ok' => false, 'message' => '价格异常');
			// CAS 预留：并发购买只有一人成功
			$affected = db_update('laity_vanity_numbers',
				array('id' => $numberId, 'status' => self::STATUS_SHOP, 'price' => $price),
				array('status' => self::STATUS_RESERVED, 'prev_status' => self::STATUS_SHOP,
					'reserved_uid' => $uid, 'reserved_until' => time() + 120, 'update_date' => time(), 'version+' => 1));
			if (!$affected) return array('ok' => false, 'message' => '手慢了，该靓号已被抢先购买');
			$order = $existing ? $existing : self::createOrder($uid, 'buy', -$price, $idem, $numberId, $row['number']);
			if (empty($order)) {
				self::releaseReservation($numberId, $uid);
				return array('ok' => false, 'message' => '订单创建失败，请重试');
			}
			if ($existing) self::updateOrder($order['id'], 'pending');
			$charge = self::charge($uid, $price, '靓号购买 ' . $row['number'] . '（订单 ' . $order['order_no'] . '）');
			if (empty($charge['ok'])) {
				self::releaseReservation($numberId, $uid);
				self::updateOrder($order['id'], 'failed');
				return array('ok' => false, 'message' => isset($charge['message']) ? $charge['message'] : '积分不足');
			}
			$first = self::ownCount($uid) === 0;
			$done = self::transaction(function () use ($uid, $numberId, $order, $first, $price) {
				$a = db_update('laity_vanity_numbers',
					array('id' => $numberId, 'status' => self::STATUS_RESERVED, 'reserved_uid' => $uid),
					array('status' => self::STATUS_OWNED, 'owner_uid' => $uid, 'is_worn' => $first ? 1 : 0,
						'source' => 'shop', 'acquired_price' => $price, 'acquired_date' => time(), 'expire_date' => self::expireAt(),
						'reminded_date' => 0, 'reserved_uid' => 0, 'reserved_until' => 0, 'update_date' => time(), 'version+' => 1));
				if (!$a) return false;
				self::updateOrder($order['id'], 'paid');
				return true;
			});
			if (!$done) {
				self::refund($uid, $price, '靓号购买失败退款 ' . $row['number'] . '（订单 ' . $order['order_no'] . '）');
				self::releaseReservation($numberId, $uid);
				self::updateOrder($order['id'], 'refunded');
				return array('ok' => false, 'message' => '购买失败，积分已退回');
			}
			self::clearDisplayCache($uid);
			self::log($uid, $uid, 'buy', $numberId, $row['number'], -$price, $order['order_no']);
			self::notify($uid, '靓号购买成功', '靓号 ' . $row['number'] . ' 已到账，可在靓号中心佩戴展示。');
			return array('ok' => true, 'message' => '购买成功，靓号 ' . $row['number'] . ' 已到账', 'number' => $row['number'], 'balance' => isset($charge['balance']) ? $charge['balance'] : null);
		} finally {
			self::releaseLock(self::userLockKey($uid));
		}
	}

	public static function releaseReservation($numberId, $uid = 0) {
		$row = db_find_one('laity_vanity_numbers', array('id' => intval($numberId)));
		if (empty($row) || intval($row['status']) !== self::STATUS_RESERVED) return 0;
		if ($uid > 0 && intval($row['reserved_uid']) !== intval($uid)) return 0;
		$prev = intval($row['prev_status']);
		if (!in_array($prev, array(self::STATUS_UNLISTED, self::STATUS_SHOP, self::STATUS_DRAW, self::STATUS_AUCTION), true)) $prev = self::STATUS_UNLISTED;
		return db_update('laity_vanity_numbers',
			array('id' => intval($numberId), 'status' => self::STATUS_RESERVED),
			array('status' => $prev, 'reserved_uid' => 0, 'reserved_until' => 0, 'update_date' => time(), 'version+' => 1));
	}

	// ---------- 佩戴与展示模式 ----------
	public static function wear($uid, $numberId, $actorUid = 0) {
		$uid = intval($uid); $numberId = intval($numberId);
		if (!self::acquireLock(self::userLockKey($uid))) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			if ($numberId > 0) {
				$row = db_find_one('laity_vanity_numbers', array('id' => $numberId, 'owner_uid' => $uid, 'status' => self::STATUS_OWNED));
				if (empty($row)) return array('ok' => false, 'message' => '该靓号不属于你或已被冻结/过期');
				if (intval($row['expire_date']) > 0 && intval($row['expire_date']) < time()) {
					return array('ok' => false, 'message' => '该靓号已过期，请先续费');
				}
			}
			$done = self::transaction(function () use ($uid, $numberId) {
				db_update('laity_vanity_numbers', array('owner_uid' => $uid, 'is_worn' => 1), array('is_worn' => 0, 'update_date' => time()));
				if ($numberId > 0) {
					$a = db_update('laity_vanity_numbers',
						array('id' => $numberId, 'owner_uid' => $uid, 'status' => self::STATUS_OWNED),
						array('is_worn' => 1, 'update_date' => time(), 'version+' => 1));
					if (!$a) return false;
				}
				return true;
			});
			if (!$done) return array('ok' => false, 'message' => '佩戴失败，请重试');
			// 主动佩戴即视为要展示：旧展示值迁移成不展示的用户点佩戴后徽章必须回来；
			// 佩戴后再选「不展示」仍可隐藏（setDisplayMode 不受影响）。
			if ($numberId > 0) {
				try { self::ensureVanityDisplayVisible($uid); } catch (Throwable $e) {}
			}
			self::clearDisplayCache($uid);
			$actorUid = intval($actorUid) > 0 ? intval($actorUid) : $uid;
			$action = $actorUid !== $uid ? ($numberId > 0 ? 'admin_wear' : 'admin_unwear') : ($numberId > 0 ? 'wear' : 'unwear');
			self::log($uid, $actorUid, $action, $numberId, $numberId > 0 ? $row['number'] : '');
			return array('ok' => true, 'message' => $numberId > 0 ? '已佩戴靓号 ' . $row['number'] : '已取消佩戴');
		} finally {
			self::releaseLock(self::userLockKey($uid));
		}
	}

	public static function setDisplayMode($uid, $mode, $actorUid = 0) {
		$uid = intval($uid);
		if (!in_array(intval($mode), array(1, 2, 3, 4), true)) return array('ok' => false, 'message' => '展示方式无效');
		$mode = self::normalizeDisplayMode($mode, 1); // 旧表单值兼容映射，落库只有 1/4
		$exists = db_find_one('laity_vanity_user_state', array('uid' => $uid));
		if ($exists) {
			db_update('laity_vanity_user_state', array('uid' => $uid), array('display_mode' => $mode, 'update_date' => time()));
		} else {
			db_insert('laity_vanity_user_state', array('uid' => $uid, 'pity_count' => 0, 'display_mode' => $mode, 'update_date' => time()));
		}
		self::clearDisplayCache($uid);
		if (intval($actorUid) > 0 && intval($actorUid) !== $uid) {
			self::log($uid, intval($actorUid), 'admin_display_mode', 0, '', 0, 'display_mode=' . self::displayModeLabel($mode));
		}
		return array('ok' => true, 'message' => '展示设置已保存', 'display_mode' => $mode);
	}

	/** 后台设置/发放靓号即视为要前台展示：展示方式切到「佩戴靓号」。 */
	private static function ensureVanityDisplayVisible($uid) {
		$uid = intval($uid);
		$row = db_find_one('laity_vanity_user_state', array('uid' => $uid));
		if ($row) {
			if (self::normalizeDisplayMode($row['display_mode'], 1) === 1 && intval($row['display_mode']) === 1) return true;
			return db_update('laity_vanity_user_state', array('uid' => $uid),
				array('display_mode' => 1, 'update_date' => time())) !== false;
		}
		return db_insert('laity_vanity_user_state',
			array('uid' => $uid, 'pity_count' => 0, 'display_mode' => 1, 'update_date' => time())) !== false;
	}

	public static function userState($uid) {
		$row = db_find_one('laity_vanity_user_state', array('uid' => intval($uid)));
		$default = self::normalizeDefaultDisplayMode(self::settings()['display_mode_default']);
		if (!$row) return array('uid' => intval($uid), 'pity_count' => 0, 'display_mode' => $default, 'rank_number_id' => 0);
		$row['display_mode'] = intval($row['display_mode']) === 0
			? $default : self::normalizeDisplayMode($row['display_mode'], $default);
		return $row;
	}

	// ---------- 回收 / 续费 / 转让 ----------
	// 回收/续费计价基准：以实际取得成本封顶，防止抽号低价获得高稀有度后回收套利；管理员发放成本为 0
	public static function recycleBase($row) {
		// 回收只按实际取得成本：0 成本（发放/转让/免费抽/0 价购买）回收不返积分，防凭空造积分。
		// 历史商城购买因闭包缺 $price 导致 acquired_price 为 0 的行，upgrade 时按 price 回填。
		return max(0, intval($row['acquired_price'] ?? 0));
	}

	public static function recycleValue($row) {
		$s = self::settings();
		$base = self::recycleBase($row);
		return max(0, intval(floor($base * intval($s['recycle_percent']) / 100)));
	}

	public static function recycle($uid, $numberId, $clientIdem) {
		$uid = intval($uid); $numberId = intval($numberId);
		$s = self::settings();
		if (empty($s['recycle_enabled'])) return array('ok' => false, 'message' => '靓号回收已关闭');
		$idem = self::idemKey($uid, 'recycle', $clientIdem);
		$existing = self::findOrderByIdem($idem);
		if ($existing && $existing['status'] === 'paid') return array('ok' => true, 'message' => '回收成功', 'idempotent' => true);
		if (!self::acquireLock(self::userLockKey($uid))) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			$existing = self::findOrderByIdem($idem);
			if ($existing && $existing['status'] === 'paid') return array('ok' => true, 'message' => '回收成功', 'idempotent' => true);
			if (intval($s['recycle_daily_limit']) > 0 && self::dailyOrderCount($uid, 'recycle') >= intval($s['recycle_daily_limit'])) {
				return array('ok' => false, 'message' => '今日回收次数已达上限');
			}
			$row = db_find_one('laity_vanity_numbers', array('id' => $numberId, 'owner_uid' => $uid, 'status' => self::STATUS_OWNED));
			if (empty($row)) return array('ok' => false, 'message' => '该靓号不属于你');
			if (intval($row['expire_date']) > 0 && intval($row['expire_date']) < time()) return array('ok' => false, 'message' => '该靓号已过期，不能回收');
			$value = self::recycleValue($row);
			$affected = db_update('laity_vanity_numbers',
				array('id' => $numberId, 'owner_uid' => $uid, 'status' => self::STATUS_OWNED),
				array('status' => self::STATUS_RECYCLED, 'owner_uid' => 0, 'is_worn' => 0,
					'prev_status' => self::STATUS_OWNED, 'reserved_uid' => $uid, 'update_date' => time(), 'version+' => 1));
			if (!$affected) return array('ok' => false, 'message' => '回收失败，请重试');
			$order = $existing ? $existing : self::createOrder($uid, 'recycle', $value, $idem, $numberId, $row['number']);
			if (empty($order)) {
				self::restoreRecycled($numberId, $uid, $row);
				return array('ok' => false, 'message' => '订单创建失败');
			}
			if ($existing) self::updateOrder($order['id'], 'pending');
			$refund = self::refund($uid, $value, '靓号回收 ' . $row['number'] . '（订单 ' . $order['order_no'] . '）');
			if (empty($refund['ok'])) {
				self::restoreRecycled($numberId, $uid, $row);
				self::updateOrder($order['id'], 'failed');
				return array('ok' => false, 'message' => '回收入账失败，靓号已保留');
			}
			db_update('laity_vanity_numbers', array('id' => $numberId, 'status' => self::STATUS_RECYCLED),
				array('reserved_uid' => 0, 'expire_date' => 0, 'acquired_price' => 0, 'source' => '', 'update_date' => time()));
			self::updateOrder($order['id'], 'paid');
			self::clearDisplayCache($uid);
			self::log($uid, $uid, 'recycle', $numberId, $row['number'], $value, $order['order_no']);
			return array('ok' => true, 'message' => '回收成功，返还 ' . $value . ' ' . self::creditsTypeLabel());
		} finally {
			self::releaseLock(self::userLockKey($uid));
		}
	}

	private static function restoreRecycled($numberId, $uid, $row) {
		db_update('laity_vanity_numbers', array('id' => intval($numberId), 'status' => self::STATUS_RECYCLED),
			array('status' => self::STATUS_OWNED, 'owner_uid' => intval($uid), 'is_worn' => intval($row['is_worn']),
				'reserved_uid' => 0, 'update_date' => time(), 'version+' => 1));
	}

	public static function renewPrice($row) {
		$s = self::settings();
		$base = self::recycleBase($row);
		if ($base <= 0) $base = VanityPatternService::suggestedPrice($row['number'], intval($row['rarity']));
		return max(1, intval(ceil($base * intval($s['renew_percent']) / 100)));
	}

	public static function renew($uid, $numberId, $clientIdem) {
		$uid = intval($uid); $numberId = intval($numberId);
		$s = self::settings();
		if (empty($s['renew_enabled'])) return array('ok' => false, 'message' => '靓号续费已关闭');
		$idem = self::idemKey($uid, 'renew', $clientIdem);
		$existing = self::findOrderByIdem($idem);
		if ($existing && $existing['status'] === 'paid') return array('ok' => true, 'message' => '续费成功', 'idempotent' => true);
		if (!self::acquireLock(self::userLockKey($uid))) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			$existing = self::findOrderByIdem($idem);
			if ($existing && $existing['status'] === 'paid') return array('ok' => true, 'message' => '续费成功', 'idempotent' => true);
			$row = db_find_one('laity_vanity_numbers', array('id' => $numberId, 'owner_uid' => $uid, 'status' => self::STATUS_OWNED));
			if (empty($row)) return array('ok' => false, 'message' => '该靓号不属于你');
			if (intval($row['expire_date']) === 0) return array('ok' => false, 'message' => '该靓号为永久有效，无需续费');
			$price = self::renewPrice($row);
			$order = $existing ? $existing : self::createOrder($uid, 'renew', -$price, $idem, $numberId, $row['number']);
			if (empty($order)) return array('ok' => false, 'message' => '订单创建失败');
			if ($existing) self::updateOrder($order['id'], 'pending');
			$charge = self::charge($uid, $price, '靓号续费 ' . $row['number'] . '（订单 ' . $order['order_no'] . '）');
			if (empty($charge['ok'])) {
				self::updateOrder($order['id'], 'failed');
				return array('ok' => false, 'message' => isset($charge['message']) ? $charge['message'] : '积分不足');
			}
			$newExpire = max(time(), intval($row['expire_date'])) + intval($s['renew_days']) * 86400;
			$affected = db_update('laity_vanity_numbers',
				array('id' => $numberId, 'owner_uid' => $uid, 'status' => self::STATUS_OWNED, 'expire_date' => intval($row['expire_date'])),
				array('expire_date' => $newExpire, 'reminded_date' => 0, 'update_date' => time(), 'version+' => 1));
			if (!$affected) {
				self::refund($uid, $price, '靓号续费失败退款 ' . $row['number']);
				self::updateOrder($order['id'], 'refunded');
				return array('ok' => false, 'message' => '续费失败，积分已退回');
			}
			self::updateOrder($order['id'], 'paid', array('new_expire' => $newExpire));
			self::log($uid, $uid, 'renew', $numberId, $row['number'], -$price, date('Y-m-d', $newExpire));
			return array('ok' => true, 'message' => '续费成功，有效期至 ' . date('Y-m-d', $newExpire));
		} finally {
			self::releaseLock(self::userLockKey($uid));
		}
	}

	public static function transfer($uid, $numberId, $toUid, $clientIdem) {
		$uid = intval($uid); $numberId = intval($numberId); $toUid = intval($toUid);
		$s = self::settings();
		if (empty($s['transfer_enabled'])) return array('ok' => false, 'message' => '靓号转让已关闭');
		if ($toUid <= 0 || $toUid === $uid) return array('ok' => false, 'message' => '接收用户无效');
		$toUser = user_read($toUid);
		if (empty($toUser)) return array('ok' => false, 'message' => '接收用户不存在');
		$idem = self::idemKey($uid, 'transfer', $clientIdem);
		$existing = self::findOrderByIdem($idem);
		if ($existing && $existing['status'] === 'paid') return array('ok' => true, 'message' => '转让成功', 'idempotent' => true);
		if (!self::acquireLock(self::userLockKey($uid))) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			$existing = self::findOrderByIdem($idem);
			if ($existing && $existing['status'] === 'paid') return array('ok' => true, 'message' => '转让成功', 'idempotent' => true);
			$limit = self::checkOwnLimit($toUid);
			if (empty($limit['ok'])) return array('ok' => false, 'message' => '对方靓号数量已达上限');
			$row = db_find_one('laity_vanity_numbers', array('id' => $numberId, 'owner_uid' => $uid, 'status' => self::STATUS_OWNED));
			if (empty($row)) return array('ok' => false, 'message' => '该靓号不属于你');
			if (intval($row['expire_date']) > 0 && intval($row['expire_date']) < time()) return array('ok' => false, 'message' => '该靓号已过期，请先续费再转让');
			$base = intval($row['price']) > 0 ? intval($row['price']) : VanityPatternService::suggestedPrice($row['number'], intval($row['rarity']));
			$fee = intval(ceil($base * intval($s['transfer_fee_percent']) / 100));
			$affected = db_update('laity_vanity_numbers',
				array('id' => $numberId, 'owner_uid' => $uid, 'status' => self::STATUS_OWNED),
				array('status' => self::STATUS_RESERVED, 'prev_status' => self::STATUS_OWNED,
					'reserved_uid' => $uid, 'reserved_until' => time() + 120, 'is_worn' => 0, 'update_date' => time(), 'version+' => 1));
			if (!$affected) return array('ok' => false, 'message' => '转让失败，请重试');
			$order = $existing ? $existing : self::createOrder($uid, 'transfer', -$fee, $idem, $numberId, $row['number'], array('to_uid' => $toUid));
			if (empty($order)) {
				self::restoreTransfer($numberId, $uid, $row);
				return array('ok' => false, 'message' => '订单创建失败');
			}
			if ($existing) self::updateOrder($order['id'], 'pending');
			$charge = self::charge($uid, $fee, '靓号转让手续费 ' . $row['number'] . '（订单 ' . $order['order_no'] . '）');
			if (empty($charge['ok'])) {
				self::restoreTransfer($numberId, $uid, $row);
				self::updateOrder($order['id'], 'failed');
				return array('ok' => false, 'message' => isset($charge['message']) ? $charge['message'] : '积分不足');
			}
			$done = db_update('laity_vanity_numbers',
				array('id' => $numberId, 'status' => self::STATUS_RESERVED, 'reserved_uid' => $uid),
				array('status' => self::STATUS_OWNED, 'owner_uid' => $toUid, 'is_worn' => 0, 'source' => 'transfer', 'acquired_price' => 0,
					'acquired_date' => time(), 'reserved_uid' => 0, 'reserved_until' => 0, 'update_date' => time(), 'version+' => 1));
			if (!$done) {
				self::refund($uid, $fee, '靓号转让失败退款 ' . $row['number']);
				self::restoreTransfer($numberId, $uid, $row);
				self::updateOrder($order['id'], 'refunded');
				return array('ok' => false, 'message' => '转让失败，手续费已退回');
			}
			self::updateOrder($order['id'], 'paid', array('to_uid' => $toUid));
			self::clearDisplayCache($uid); self::clearDisplayCache($toUid);
			self::log($uid, $uid, 'transfer_out', $numberId, $row['number'], -$fee, 'to_uid=' . $toUid);
			self::log($toUid, $uid, 'transfer_in', $numberId, $row['number'], 0, 'from_uid=' . $uid);
			self::notify($toUid, '收到靓号转让', '靓号 ' . $row['number'] . ' 已转让到你的账号，可在靓号中心佩戴。');
			return array('ok' => true, 'message' => '转让成功，手续费 ' . $fee . ' ' . self::creditsTypeLabel());
		} finally {
			self::releaseLock(self::userLockKey($uid));
		}
	}

	private static function restoreTransfer($numberId, $uid, $row) {
		db_update('laity_vanity_numbers', array('id' => intval($numberId), 'status' => self::STATUS_RESERVED),
			array('status' => self::STATUS_OWNED, 'owner_uid' => intval($uid), 'is_worn' => intval($row['is_worn']),
				'reserved_uid' => 0, 'reserved_until' => 0, 'update_date' => time(), 'version+' => 1));
	}

	// ---------- 展示 ----------
	public static function clearDisplayCache($uid = 0) {
		if ($uid > 0) unset(self::$displayCache[intval($uid)]);
		else self::$displayCache = array();
	}

	public static function badgeHtml($number, $rarity, $label = '') {
		$meta = self::rarityMeta($rarity);
		$s = self::settings();
		$rarity = max(1, min(5, intval($rarity)));
		$effect = !empty($s['effects_enabled']) && $rarity >= 4 ? ' laity-vanity-shine' : '';
		// 香槟金统一徽章（v1.0.17 缩小 30% 并优化配色）：[深棕方块:靓] + 深棕粗体文字。
		// 佩戴靓号显示 UID:888（号码按存储原样显示，不补零；
		// 后台本身设 000888 则显示 UID:000888，设多少显示多少）；
		// 非数字入参（如后台稀有度名称预览）原样显示，不加 UID: 前缀。
		$digits = preg_replace('/\D+/', '', strval($number));
		$text = $digits !== '' ? 'UID:' . $digits : strval($number);
		$title = '靓号 ' . $text . ' · ' . $meta['name'] . ($label !== '' ? ' · ' . $label : '');
		return '<span class="laity-vanity-badge laity-vanity-r' . $rarity .
			' laity-vanity-badge--worn' . $effect .
			'" title="' . esc_attr($title) . '" aria-label="' . esc_attr($title) . '">' .
			'<span class="laity-vanity-badge__liang" aria-hidden="true">靓</span>' .
			'<span class="laity-vanity-badge__num">' . esc_html($text) . '</span></span>';
	}

	/**
	 * 批量预取一组用户的佩戴靓号徽章（帖子楼层列表用，避免每层查库 N+1）：
	 * user_state / 佩戴号码各一条 IN 查询，结果写入展示缓存。
	 * 展示方式只有佩戴靓号(1)/不展示(4)，旧值运行时映射。
	 */
	public static function prefetchDisplay($uids) {
		try {
			$s = self::settings();
			if (empty($s['enabled'])) return;
			$ids = array();
			foreach ((array)$uids as $u) { $u = intval($u); if ($u > 0 && !isset(self::$displayCache[$u])) $ids[$u] = $u; }
			if (!$ids) return;
			$in = implode(',', array_fill(0, count($ids), '?'));
			$params = array_values($ids);
			$modes = array(); $worn = array();
			$rows = db_sql_find_prepared('SELECT uid,display_mode FROM ' . self::table('laity_vanity_user_state') . ' WHERE uid IN (' . $in . ')', $params);
			if ($rows) foreach ($rows as $r) $modes[intval($r['uid'])] = intval($r['display_mode']);
			$rows = db_sql_find_prepared('SELECT * FROM ' . self::table('laity_vanity_numbers') .
				' WHERE owner_uid IN (' . $in . ') AND status=? AND is_worn=1', array_merge($params, array(self::STATUS_OWNED)));
			if ($rows) foreach ($rows as $r) $worn[intval($r['owner_uid'])] = $r;
			$default = self::normalizeDefaultDisplayMode($s['display_mode_default']);
			foreach ($ids as $uid) {
				$mode = isset($modes[$uid]) && $modes[$uid] !== 0
					? self::normalizeDisplayMode($modes[$uid], $default) : $default;
				$html = '';
				if ($mode === 1 && isset($worn[$uid])) {
					$w = $worn[$uid];
					if (intval($w['expire_date']) === 0 || intval($w['expire_date']) >= time()) {
						$html = self::badgeHtml($w['number'], $w['rarity'], $w['pattern_label']);
					}
				}
				self::$displayCache[$uid] = $html;
			}
		} catch (Throwable $e) {
			// 表未建/插件未安装时不拖垮全站，但要留日志便于排查徽章消失
			if (function_exists('xn_log')) {
				try { xn_log('[laity_vanity] prefetchDisplay exception: ' . $e->getMessage(), 'plugin_upgrade_error'); } catch (Throwable $e2) {}
			}
		}
	}

	public static function displayHtml($uid, $context = '') {
		$uid = intval($uid);
		if ($uid <= 0) return '';
		if (!isset(self::$displayCache[$uid])) self::prefetchDisplay(array($uid));
		if (!isset(self::$displayCache[$uid])) {
			// 预取异常未写缓存时直查兜底，避免一次异常让徽章整页消失
			try {
				$s = self::settings();
				$html = '';
				if (!empty($s['enabled']) && self::userState($uid)['display_mode'] === 1) {
					$w = self::wornNumber($uid);
					if (!empty($w) && (intval($w['expire_date']) === 0 || intval($w['expire_date']) >= time())) {
						$html = self::badgeHtml($w['number'], $w['rarity'], isset($w['pattern_label']) ? $w['pattern_label'] : '');
					}
				}
				self::$displayCache[$uid] = $html;
			} catch (Throwable $e) {
				if (function_exists('xn_log')) {
					try { xn_log('[laity_vanity] displayHtml fallback exception: ' . $e->getMessage(), 'plugin_upgrade_error'); } catch (Throwable $e2) {}
				}
				return '';
			}
		}
		$html = isset(self::$displayCache[$uid]) ? self::$displayCache[$uid] : '';
		if ($html === '') return '';
		$cls = 'laity-vanity-display' . ($context !== '' ? ' laity-vanity-display--' . preg_replace('/[^a-z0-9_-]/', '', $context) : '');
		return '<span class="' . $cls . '">' . $html . '</span>';
	}

	public static function wornNumber($uid) {
		return db_find_one('laity_vanity_numbers', array('owner_uid' => intval($uid), 'status' => self::STATUS_OWNED, 'is_worn' => 1));
	}

	/** 通过靓号查佩戴者（仅公开佩戴中号码，保护未佩戴资产隐私）。 */
	public static function searchWorn($number) {
		$number = trim(strval($number));
		if (!VanityPatternService::isValidNumber($number)) return null;
		$row = db_find_one('laity_vanity_numbers', array('number' => $number, 'status' => self::STATUS_OWNED, 'is_worn' => 1));
		if (empty($row)) return null;
		if (intval($row['expire_date']) > 0 && intval($row['expire_date']) < time()) return null;
		if (self::userState(intval($row['owner_uid']))['display_mode'] !== 1) return null; // 不展示的用户不通过搜索泄露
		$user = user_read(intval($row['owner_uid']));
		if (empty($user)) return null;
		return array('number' => $row, 'user' => $user);
	}

	// ---------- 列表查询 ----------
	public static function shopList($filters, $page, $pagesize = 24) {
		$where = array('status=?'); $params = array(self::STATUS_SHOP);
		if (!empty($filters['keyword'])) { $where[] = 'number LIKE ?'; $params[] = '%' . $filters['keyword'] . '%'; }
		if (!empty($filters['digits'])) { $where[] = 'digits=?'; $params[] = intval($filters['digits']); }
		if (!empty($filters['rarity'])) { $where[] = 'rarity=?'; $params[] = intval($filters['rarity']); }
		if (!empty($filters['pattern'])) { $where[] = 'pattern=?'; $params[] = $filters['pattern']; }
		if (isset($filters['min_price']) && $filters['min_price'] !== '') { $where[] = 'price>=?'; $params[] = intval($filters['min_price']); }
		if (isset($filters['max_price']) && $filters['max_price'] !== '') { $where[] = 'price<=?'; $params[] = intval($filters['max_price']); }
		$sortMap = array('price_asc' => 'price ASC', 'price_desc' => 'price DESC', 'rarity_desc' => 'rarity DESC, price ASC',
			'new' => 'create_date DESC', 'digits_asc' => 'digits ASC, price ASC');
		$sort = isset($sortMap[$filters['sort']]) ? $sortMap[$filters['sort']] : 'rarity DESC, price ASC';
		$whereSql = implode(' AND ', $where);
		$countRow = db_sql_find_one_prepared('SELECT COUNT(*) AS c FROM ' . self::table('laity_vanity_numbers') . ' WHERE ' . $whereSql, $params);
		$total = $countRow ? intval($countRow['c']) : 0;
		$page = max(1, intval($page));
		$offset = ($page - 1) * $pagesize;
		$list = db_sql_find_prepared('SELECT * FROM ' . self::table('laity_vanity_numbers') . ' WHERE ' . $whereSql .
			' ORDER BY ' . $sort . ' LIMIT ' . intval($offset) . ',' . intval($pagesize), $params);
		return array('list' => $list ? $list : array(), 'total' => $total);
	}

	public static function mineList($uid) {
		$list = db_find('laity_vanity_numbers', array('owner_uid' => intval($uid), 'status' => self::STATUS_OWNED),
			array('is_worn' => -1, 'rarity' => -1, 'acquired_date' => -1), 1, 200);
		return $list ? $list : array();
	}

	/** 我的记录类型分类（筛选胶囊）：key => 文案 key/图标/色调/订单 type 列表；refund 按状态筛。 */
	public static function recordCategories() {
		return array(
			'buy' => array('label_key' => 'laity_vanity_records_cat_buy', 'icon' => 'ti-shopping-cart', 'tone' => 'gold', 'types' => array('buy')),
			'draw' => array('label_key' => 'laity_vanity_records_cat_draw', 'icon' => 'ti-dice', 'tone' => 'green', 'types' => array('draw')),
			'prize' => array('label_key' => 'laity_vanity_records_cat_prize', 'icon' => 'ti-trophy', 'tone' => 'gold', 'types' => array('prize_draw')),
			'auction' => array('label_key' => 'laity_vanity_records_cat_auction', 'icon' => 'ti-gavel', 'tone' => 'violet', 'types' => array('auction', 'auction_sale')),
			'recycle' => array('label_key' => 'laity_vanity_records_cat_recycle', 'icon' => 'ti-refresh', 'tone' => 'red', 'types' => array('recycle')),
			'renew' => array('label_key' => 'laity_vanity_records_cat_renew', 'icon' => 'ti-calendar', 'tone' => 'blue', 'types' => array('renew')),
			'transfer' => array('label_key' => 'laity_vanity_records_cat_transfer', 'icon' => 'ti-arrows-exchange', 'tone' => 'teal', 'types' => array('transfer')),
			'refund' => array('label_key' => 'laity_vanity_records_cat_refund', 'icon' => 'ti-arrow-back-up', 'tone' => 'orange', 'types' => array()),
		);
	}

	/** 单条记录展示元信息：色调/图标/文案 key/大奖中未中/轮次/抽号次数（与审计日志语义配色一致）。 */
	public static function recordDisplay($row) {
		$type = isset($row['type']) ? strval($row['type']) : '';
		$detail = array();
		if (!empty($row['detail'])) {
			$decoded = json_decode(strval($row['detail']), true);
			if (is_array($decoded)) $detail = $decoded;
		}
		$map = array(
			'buy' => array('gold', 'ti-shopping-cart', 'laity_vanity_records_type_buy'),
			'draw' => array('green', 'ti-dice', 'laity_vanity_records_type_draw'),
			'auction' => array('violet', 'ti-gavel', 'laity_vanity_records_type_auction'),
			'auction_sale' => array('violet', 'ti-gavel', 'laity_vanity_records_type_auction_sale'),
			'recycle' => array('red', 'ti-refresh', 'laity_vanity_records_type_recycle'),
			'renew' => array('blue', 'ti-calendar', 'laity_vanity_records_type_renew'),
			'transfer' => array('teal', 'ti-arrows-exchange', 'laity_vanity_records_type_transfer'),
		);
		$won = null;
		$isExtra = !empty($detail['extra']) ? 1 : 0;
		if ($type === 'prize_draw') {
			if (isset($detail['won'])) $won = !empty($detail['won']) ? 1 : 0;
			if ($won === 1) $meta = array('gold', 'ti-crown', $isExtra ? 'laity_vanity_records_type_prize_extra_win' : 'laity_vanity_records_type_prize_win');
			elseif ($won === 0) $meta = array('gray', 'ti-mood-smile', $isExtra ? 'laity_vanity_records_type_prize_extra_miss' : 'laity_vanity_records_type_prize_miss');
			else $meta = array('gold', 'ti-trophy', $isExtra ? 'laity_vanity_records_type_prize_extra' : 'laity_vanity_records_type_prize');
		} else {
			$meta = isset($map[$type]) ? $map[$type] : array('gray', 'ti-list', 'laity_vanity_records_type_other');
		}
		return array('tone' => $meta[0], 'icon' => $meta[1], 'label_key' => $meta[2], 'won' => $won,
			'round' => isset($detail['round']) ? intval($detail['round']) : 0,
			'count' => isset($detail['count']) ? intval($detail['count']) : 0, 'is_extra' => $isExtra);
	}

	/**
	 * 我的记录：类型分类 + 日期范围筛选，附全时段统计。
	 * 统计口径（真实订单）：总消费/总获得只算已完成（paid）订单的负/正金额，
	 * 已退款/失败/处理中不计入；记录数=全部订单数；大奖中奖=prize_draws 中奖次数。
	 */
	public static function records($uid, $page = 1, $pagesize = 20, $filters = array()) {
		$uid = intval($uid);
		$pagesize = max(1, min(100, intval($pagesize)));
		$cats = self::recordCategories();
		$cat = isset($filters['cat']) && isset($cats[$filters['cat']]) ? $filters['cat'] : 'all';
		$range = isset($filters['range']) && in_array($filters['range'], array('today', '7d', '30d'), true) ? $filters['range'] : 'all';
		$where = array('o.uid=?'); $params = array($uid);
		if ($cat === 'refund') {
			$where[] = "o.status='refunded'";
		} elseif ($cat !== 'all') {
			$types = $cats[$cat]['types'];
			$where[] = 'o.type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
			foreach ($types as $t) $params[] = $t;
		}
		if ($range !== 'all') {
			$from = $range === 'today' ? strtotime(date('Y-m-d')) : time() - ($range === '7d' ? 7 : 30) * 86400;
			$where[] = 'o.create_date>=?'; $params[] = intval($from);
		}
		$whereSql = implode(' AND ', $where);
		$orders = self::table('laity_vanity_orders');
		$countRow = db_sql_find_one_prepared('SELECT COUNT(*) AS c FROM ' . $orders . ' o WHERE ' . $whereSql, $params);
		$total = $countRow ? intval($countRow['c']) : 0;
		$page = max(1, intval($page));
		$offset = ($page - 1) * $pagesize;
		$list = db_sql_find_prepared('SELECT o.*, n.rarity AS number_rarity, n.pattern_label AS number_pattern FROM ' . $orders . ' o'
			. ' LEFT JOIN ' . self::table('laity_vanity_numbers') . ' n ON n.id=o.number_id'
			. ' WHERE ' . $whereSql . ' ORDER BY o.id DESC LIMIT ' . intval($offset) . ',' . intval($pagesize), $params);
		$stats = array('spend' => 0, 'income' => 0, 'count' => 0, 'wins' => 0);
		try {
			$agg = db_sql_find_one_prepared("SELECT COUNT(*) AS c,"
				. " COALESCE(SUM(CASE WHEN status='paid' AND amount<0 THEN -amount ELSE 0 END),0) AS spend,"
				. " COALESCE(SUM(CASE WHEN status='paid' AND amount>0 THEN amount ELSE 0 END),0) AS income"
				. ' FROM ' . $orders . ' WHERE uid=?', array($uid));
			if ($agg) {
				$stats['count'] = intval($agg['c']);
				$stats['spend'] = intval($agg['spend']);
				$stats['income'] = intval($agg['income']);
			}
		} catch (Throwable $e) { error_log('[laity_vanity] records stats failed: ' . $e->getMessage()); }
		try {
			$winRow = db_sql_find_one_prepared('SELECT COUNT(*) AS c FROM ' . self::table('laity_vanity_prize_draws')
				. ' WHERE uid=? AND is_winner=1', array($uid));
			if ($winRow) $stats['wins'] = intval($winRow['c']);
		} catch (Throwable $e) { /* 大奖表未建（旧版升级中）时中奖次数按 0 展示，不拖垮记录页 */ }
		return array('list' => $list ? $list : array(), 'total' => $total, 'stats' => $stats,
			'cat' => $cat, 'range' => $range);
	}

	// 排行榜口径（用户定）：只要拥有靓号就上榜——不看是否佩戴、不看展示方式。
	// 算拥有的：status=已拥有、owner_uid>0、未过期。冻结号（管理员冻结、不可用）不算，
	// 竞拍中号码 owner_uid 已清零归竞拍池不算卖家拥有，过期失效不算。
	// 每用户一行展示号：用户自选（我的靓号里设置）优先，未选默认佩戴号，无佩戴取最优号；
	// 排序按展示号本身的稀有度（选什么按什么排）。
	private static $rankColumnReady = null;

	// rank_number_id 列运行时兜底补列（升级脚本也会补；缺列时排行榜按默认展示号兼容运行）
	private static function ensureRankColumn() {
		if (self::$rankColumnReady !== null) return self::$rankColumnReady;
		self::$rankColumnReady = false;
		try {
			if (function_exists('db_check_column_exists')
				&& db_check_column_exists('laity_vanity_user_state', 'rank_number_id')) {
				self::$rankColumnReady = true;
			} else {
				db_exec('ALTER TABLE `' . self::table('laity_vanity_user_state')
					. '` ADD COLUMN `rank_number_id` int(11) unsigned NOT NULL DEFAULT 0');
				self::$rankColumnReady = function_exists('db_check_column_exists')
					&& db_check_column_exists('laity_vanity_user_state', 'rank_number_id');
			}
		} catch (Throwable $e) {
			self::$rankColumnReady = false;
		}
		return self::$rankColumnReady;
	}

	// 设置排行榜展示号：0=恢复默认（佩戴号/最优号）；只能选自己拥有的有效号码
	public static function setRankNumber($uid, $numberId) {
		$uid = intval($uid); $numberId = intval($numberId);
		if ($uid <= 0) return array('ok' => false, 'message' => '请先登录');
		if (!self::ensureRankColumn()) return array('ok' => false, 'message' => '排行榜展示设置暂不可用，请联系管理员升级插件');
		if ($numberId > 0) {
			$row = db_find_one('laity_vanity_numbers', array('id' => $numberId));
			if (!$row || intval($row['owner_uid']) !== $uid
				|| intval($row['status']) !== self::STATUS_OWNED
				|| (intval($row['expire_date']) > 0 && intval($row['expire_date']) < time())) {
				return array('ok' => false, 'message' => '只能选择自己拥有的有效靓号作为排行榜展示');
			}
		}
		$exists = db_find_one('laity_vanity_user_state', array('uid' => $uid));
		if ($exists) {
			db_update('laity_vanity_user_state', array('uid' => $uid),
				array('rank_number_id' => $numberId, 'update_date' => time()));
		} else {
			db_insert('laity_vanity_user_state',
				array('uid' => $uid, 'pity_count' => 0, 'display_mode' => 0, 'rank_number_id' => $numberId, 'update_date' => time()));
		}
		return array('ok' => true,
			'message' => $numberId > 0 ? '已设为排行榜展示号' : '已恢复默认排行榜展示号',
			'rank_number_id' => $numberId);
	}

	// 全部上榜用户的展示号（已按展示号稀有度排序），rarity>0 时只留展示号为该稀有度的
	private static function rankRepresentatives($rarity = 0) {
		$hasRankCol = self::ensureRankColumn();
		$banClause = (function_exists('db_check_column_exists') && db_check_column_exists('user', 'ban_type'))
			? ' AND (u.ban_type IS NULL OR u.ban_type NOT IN (2,3))' : '';
		$chosenExpr = $hasRankCol ? 'COALESCE(s.rank_number_id,0)' : '0';
		// 每用户只取候选行：自选号 / 佩戴号 / 最优号（NOT EXISTS 更优行），避免全表拉取
		$sql = 'SELECT n.*, ' . $chosenExpr . ' AS chosen_id FROM ' . self::table('laity_vanity_numbers') . ' n'
			. ' INNER JOIN ' . self::table('user') . ' u ON u.uid=n.owner_uid'
			. ($hasRankCol ? ' LEFT JOIN ' . self::table('laity_vanity_user_state') . ' s ON s.uid=n.owner_uid' : '')
			. ' WHERE n.status=? AND n.owner_uid>0 AND (n.expire_date=0 OR n.expire_date>=?)' . $banClause
			. ' AND (' . ($hasRankCol ? 'n.id=s.rank_number_id OR ' : '') . 'n.is_worn=1 OR NOT EXISTS ('
			. 'SELECT 1 FROM ' . self::table('laity_vanity_numbers') . ' m'
			. ' WHERE m.owner_uid=n.owner_uid AND m.status=? AND (m.expire_date=0 OR m.expire_date>=?)'
			. ' AND (m.rarity>n.rarity OR (m.rarity=n.rarity AND m.digits<n.digits)'
			. ' OR (m.rarity=n.rarity AND m.digits=n.digits AND m.price>n.price)'
			. ' OR (m.rarity=n.rarity AND m.digits=n.digits AND m.price=n.price AND m.id<n.id))))'
			. ' LIMIT 5000';
		$list = db_sql_find_prepared($sql, array(self::STATUS_OWNED, time(), self::STATUS_OWNED, time()));
		if (!$list) return array();
		$byUser = array();
		foreach ($list as $row) $byUser[intval($row['owner_uid'])][] = $row;
		$reps = array(); $staleChosen = array();
		foreach ($byUser as $owner => $rows) {
			$chosenId = intval($rows[0]['chosen_id']);
			$pick = null;
			if ($chosenId > 0) {
				foreach ($rows as $row) if (intval($row['id']) === $chosenId) { $pick = $row; break; }
				// 自选号已卖出/回收/转让/过期/冻结：清理失效选择，回退默认
				if (!$pick) $staleChosen[] = $owner;
			}
			if (!$pick) foreach ($rows as $row) if (!empty($row['is_worn'])) { $pick = $row; break; }
			if (!$pick) {
				// 候选中的最优号（与 SQL NOT EXISTS 同口径）
				foreach ($rows as $row) {
					if (!$pick || intval($row['rarity']) > intval($pick['rarity'])
						|| (intval($row['rarity']) === intval($pick['rarity']) && intval($row['digits']) < intval($pick['digits']))
						|| (intval($row['rarity']) === intval($pick['rarity']) && intval($row['digits']) === intval($pick['digits']) && intval($row['price']) > intval($pick['price']))) {
						$pick = $row;
					}
				}
			}
			if ($pick) $reps[] = $pick;
		}
		if ($staleChosen && $hasRankCol) {
			try {
				db_sql_find_prepared('UPDATE ' . self::table('laity_vanity_user_state')
					. ' SET rank_number_id=0 WHERE uid IN ('
					. implode(',', array_fill(0, count($staleChosen), '?')) . ')', $staleChosen);
			} catch (Throwable $e) {}
		}
		$rarity = intval($rarity);
		if ($rarity >= 1 && $rarity <= 5) {
			$reps = array_values(array_filter($reps, function ($row) use ($rarity) {
				return intval($row['rarity']) === $rarity;
			}));
		}
		// 按展示号排序：稀有度高>位数少>价格高，id 兜底保证并列稳定
		usort($reps, function ($a, $b) {
			if (intval($a['rarity']) !== intval($b['rarity'])) return intval($b['rarity']) - intval($a['rarity']);
			if (intval($a['digits']) !== intval($b['digits'])) return intval($a['digits']) - intval($b['digits']);
			if (intval($a['price']) !== intval($b['price'])) return intval($b['price']) - intval($a['price']);
			return intval($a['id']) - intval($b['id']);
		});
		return $reps;
	}

	public static function rankList($rarity = 0, $limit = 50) {
		$limit = max(1, min(200, intval($limit)));
		$rows = array_slice(self::rankRepresentatives($rarity), 0, $limit);
		if (!$rows) return array();
		$uids = array();
		foreach ($rows as $row) $uids[intval($row['owner_uid'])] = intval($row['owner_uid']);
		$users = $uids ? user_find_by_uids(implode(',', $uids)) : array();
		// 拥有数量批量查（同口径：已拥有未过期，不受稀有度筛选影响）
		$counts = array();
		if ($uids) {
			$countRows = db_sql_find_prepared(
				'SELECT owner_uid, COUNT(*) AS c FROM ' . self::table('laity_vanity_numbers')
				. ' WHERE status=? AND (expire_date=0 OR expire_date>=?) AND owner_uid IN ('
				. implode(',', array_fill(0, count($uids), '?')) . ') GROUP BY owner_uid',
				array_merge(array(self::STATUS_OWNED, time()), array_values($uids)));
			if ($countRows) foreach ($countRows as $r) $counts[intval($r['owner_uid'])] = intval($r['c']);
		}
		foreach ($rows as &$row) {
			$row['owner'] = isset($users[intval($row['owner_uid'])]) ? $users[intval($row['owner_uid'])] : null;
			$row['own_count'] = isset($counts[intval($row['owner_uid'])]) ? $counts[intval($row['owner_uid'])] : 1;
		}
		unset($row);
		// 用户资料取不到（已注销等）的不上榜，避免只有徽章没有名字
		return array_values(array_filter($rows, function ($row) { return !empty($row['owner']); }));
	}

	// 我的排名：与榜单同一口径（拥有即上榜、按展示号排）；没有任何有效靓号返回 null
	public static function myRank($uid, $rarity = 0) {
		$uid = intval($uid);
		if ($uid <= 0) return null;
		foreach (self::rankRepresentatives($rarity) as $idx => $row) {
			if (intval($row['owner_uid']) === $uid) {
				$row['rank'] = $idx + 1;
				return $row;
			}
		}
		return null;
	}

	// ---------- 后台库存 ----------
	public static function createNumber($number, $status, $price = null, $rarity = 0, $source = 'import') {
		$number = trim(strval($number));
		if (!VanityPatternService::isValidNumber($number)) return array('ok' => false, 'message' => '号码必须是 1-12 位数字');
		if (!in_array(intval($status), array(self::STATUS_UNLISTED, self::STATUS_SHOP, self::STATUS_DRAW, self::STATUS_RECYCLED), true)) {
			return array('ok' => false, 'message' => '状态无效');
		}
		$s = self::settings();
		$a = VanityPatternService::analyze($number, $s);
		$rarity = $rarity > 0 ? max(1, min(5, intval($rarity))) : $a['rarity'];
		if ($price === null || $price === '') $price = VanityPatternService::suggestedPrice($number, $rarity);
		global $db;
		$stmt = $db->prepare('INSERT IGNORE INTO ' . self::table('laity_vanity_numbers') .
			' (number,digits,rarity,pattern,pattern_label,status,price,source,create_date,update_date) VALUES (?,?,?,?,?,?,?,?,?,?)',
			array($number, strlen($number), $rarity, $a['pattern'], $a['label'], intval($status), max(0, intval($price)), $source, time(), time()));
		$inserted = $stmt ? intval($stmt->rowCount()) : 0;
		if ($stmt) $stmt->closeCursor();
		if (!$inserted) return array('ok' => false, 'message' => '号码 ' . $number . ' 已存在');
		return array('ok' => true, 'message' => '已添加靓号 ' . $number, 'id' => intval($db->lastInsertId()));
	}

	public static function importNumbers($text, $status, $priceMode = 'auto', $fixedPrice = 0) {
		$parts = preg_split('/[\s,;，；]+/', trim(strval($text)));
		if (count($parts) > 2000) return array('ok' => false, 'message' => '单次导入最多 2000 个号码，请分批导入');
		$ok = 0; $skip = 0; $errors = array();
		foreach ($parts as $part) {
			$part = trim($part);
			if ($part === '') continue;
			$price = $priceMode === 'fixed' ? intval($fixedPrice) : null;
			$r = self::createNumber($part, $status, $price, 0, 'import');
			if (!empty($r['ok'])) $ok++;
			else { $skip++; if (count($errors) < 5) $errors[] = $r['message']; }
		}
		return array('ok' => true, 'message' => '导入完成：成功 ' . $ok . ' 个，跳过 ' . $skip . ' 个' . ($errors ? '（' . implode('；', $errors) . '）' : ''));
	}

	public static function generateNumbers($count, $digits, $status, $mode = 'random') {
		$count = max(1, min(1000, intval($count)));
		$digits = max(1, min(12, intval($digits)));
		$created = 0; $attempts = 0;
		while ($created < $count && $attempts < $count * 30) {
			$attempts++;
			$number = self::generateOne($digits, $mode);
			$r = self::createNumber($number, $status, null, 0, 'generate');
			if (!empty($r['ok'])) $created++;
		}
		return array('ok' => true, 'message' => '生成完成：成功 ' . $created . ' 个' . ($created < $count ? '，其余因号码空间不足或重复跳过' : ''));
	}

	private static function generateOne($digits, $mode) {
		if ($mode === 'leopard') {
			return str_repeat(strval(random_int(1, 9)), $digits);
		}
		if ($mode === 'sequence') {
			$start = random_int(0, 9);
			$out = '';
			for ($i = 0; $i < $digits; $i++) $out .= strval(($start + $i) % 10);
			return $out;
		}
		if ($mode === 'abab') {
			$a = random_int(1, 9); $b = random_int(0, 9);
			if ($b === $a) $b = ($b + 1) % 10;
			$out = '';
			for ($i = 0; $i < $digits; $i++) $out .= strval($i % 2 === 0 ? $a : $b);
			return $out;
		}
		if ($mode === 'aabb') {
			$a = random_int(1, 9); $b = random_int(0, 9);
			if ($b === $a) $b = ($b + 1) % 10;
			$half = intdiv($digits, 2);
			return str_repeat(strval($a), $half) . str_repeat(strval($b), $digits - $half);
		}
		if ($mode === 'lucky') {
			$pool = array('6', '8', '9');
			$out = '';
			for ($i = 0; $i < $digits; $i++) $out .= $pool[random_int(0, 2)];
			return $out;
		}
		$out = strval(random_int(1, 9));
		for ($i = 1; $i < $digits; $i++) $out .= strval(random_int(0, 9));
		return $out;
	}

	public static function adminUpdateNumber($id, $price, $rarity, $status, $actorUid) {
		$row = db_find_one('laity_vanity_numbers', array('id' => intval($id)));
		if (empty($row)) return array('ok' => false, 'message' => '号码不存在');
		if (in_array(intval($row['status']), array(self::STATUS_OWNED, self::STATUS_RESERVED, self::STATUS_FROZEN, self::STATUS_AUCTION), true)) {
			return array('ok' => false, 'message' => '已拥有/处理中的号码不能直接改状态，请用发放/回收/冻结操作');
		}
		$status = intval($status);
		if (!in_array($status, array(0, 1, 2, 6), true)) return array('ok' => false, 'message' => '状态无效（竞拍请在竞拍管理创建）');
		$a = VanityPatternService::analyze($row['number'], self::settings());
		$affected = db_update('laity_vanity_numbers', array('id' => intval($id), 'status' => intval($row['status'])), array(
			'price' => max(0, intval($price)), 'rarity' => max(1, min(5, intval($rarity))),
			'pattern' => $a['pattern'], 'pattern_label' => $a['label'], 'status' => $status,
			'owner_uid' => 0, 'is_worn' => 0, 'update_date' => time(), 'version+' => 1));
		if (!$affected) return array('ok' => false, 'message' => '保存失败，号码状态已变化');
		self::log(0, $actorUid, 'admin_update_number', $id, $row['number'], intval($price), 'status=' . $status);
		return array('ok' => true, 'message' => '已保存');
	}


	/** 批量删除可删判定（纯函数便于模拟验证）：返回 '' 可删，否则中文跳过原因。 */
	public static function batchDeleteSkipReason($row, $prizeNumberId = 0, $activeAuctionIds = array(), $prizeRoundIds = array()) {
		if (empty($row)) return '号码不存在';
		$id = intval($row['id']); $st = intval($row['status']);
		if ($st === self::STATUS_PRIZE || ($prizeNumberId > 0 && $id === intval($prizeNumberId))
			|| in_array($id, $prizeRoundIds, true)) return '大奖活动锁定';
		if ($st === self::STATUS_AUCTION || in_array($id, $activeAuctionIds, true)) return '竞拍中';
		if (!empty($row['is_worn'])) return '佩戴中';
		if (intval($row['owner_uid']) > 0 || $st === self::STATUS_OWNED) return '已被用户拥有';
		if ($st === self::STATUS_FROZEN) return '已冻结';
		if ($st === self::STATUS_RESERVED) return '处理中';
		if (!in_array($st, array(self::STATUS_UNLISTED, self::STATUS_SHOP, self::STATUS_DRAW, self::STATUS_RECYCLED), true)) {
			return '状态不可删除（' . self::statusLabel($st) . '）';
		}
		return '';
	}

	/**
	 * 后台勾选批量删除库存：只删未售出/未佩戴/未竞拍/非大奖锁定的号码，
	 * 其余逐个跳过并回报原因；逐行 CAS 删除防并发状态变化，审计日志中文汇总。
	 */
	public static function adminBatchDeleteNumbers($ids, $actorUid) {
		$clean = array();
		if (is_array($ids)) foreach ($ids as $v) { $v = intval($v); if ($v > 0) $clean[$v] = $v; }
		$clean = array_slice(array_values($clean), 0, 200);
		if (!$clean) return array('ok' => false, 'message' => '请先勾选要删除的靓号', 'deleted' => 0, 'skipped' => 0);
		$in = implode(',', array_fill(0, count($clean), '?'));
		$rows = db_sql_find_prepared('SELECT * FROM ' . self::table('laity_vanity_numbers') . ' WHERE id IN (' . $in . ')', $clean);
		$byId = array();
		if ($rows) foreach ($rows as $r) $byId[intval($r['id'])] = $r;
		// 进行中/结算中竞拍与未中奖大奖轮次引用的号码一律保护（状态字段异常时也拦）
		$activeAuctionIds = array(); $prizeRoundIds = array();
		try {
			$ar = db_sql_find_prepared('SELECT DISTINCT number_id FROM ' . self::table('laity_vanity_auctions') .
				' WHERE status IN (1,2) AND number_id IN (' . $in . ')', $clean);
			if ($ar) foreach ($ar as $r) $activeAuctionIds[] = intval($r['number_id']);
		} catch (Throwable $e) { error_log('[laity_vanity] batch delete auction check failed: ' . $e->getMessage()); }
		try {
			$pr = db_sql_find_prepared('SELECT DISTINCT number_id FROM ' . self::table('laity_vanity_prize_rounds') .
				' WHERE winner_uid=0 AND number_id IN (' . $in . ')', $clean);
			if ($pr) foreach ($pr as $r) $prizeRoundIds[] = intval($r['number_id']);
		} catch (Throwable $e) { /* 旧站无轮次表时靠状态+settings 锁定判定 */ }
		$s = self::settings();
		$prizeNumberId = intval(isset($s['prize_number_id']) ? $s['prize_number_id'] : 0);
		$deleted = array(); $skipped = array();
		foreach ($clean as $id) {
			$row = isset($byId[$id]) ? $byId[$id] : null;
			$reason = self::batchDeleteSkipReason($row, $prizeNumberId, $activeAuctionIds, $prizeRoundIds);
			if ($reason !== '') {
				$skipped[] = ($row ? $row['number'] : ('ID ' . $id)) . '（' . $reason . '）';
				continue;
			}
			// CAS：状态/拥有者/佩戴与读取时一致才删，并发被买走/发放则跳过
			$affected = db_exec_prepared('DELETE FROM ' . self::table('laity_vanity_numbers') .
				' WHERE id=? AND status=? AND owner_uid=0 AND is_worn=0',
				array($id, intval($row['status'])));
			if ($affected) $deleted[] = strval($row['number']);
			else $skipped[] = $row['number'] . '（状态已变化）';
		}
		$msg = '已删除 ' . count($deleted) . ' 个靓号';
		if ($skipped) $msg .= '，跳过 ' . count($skipped) . ' 个：' . implode('、', array_slice($skipped, 0, 10))
			. (count($skipped) > 10 ? ' 等' : '');
		self::log(0, $actorUid, 'admin_batch_delete_numbers', 0,
			implode(',', array_slice($deleted, 0, 20)), count($deleted),
			'删除' . count($deleted) . '个' . ($deleted ? '：' . implode(',', array_slice($deleted, 0, 30)) : '')
			. ($skipped ? '；跳过' . count($skipped) . '个：' . implode('、', array_slice($skipped, 0, 20)) : ''));
		return array('ok' => count($deleted) > 0, 'message' => $msg,
			'deleted' => count($deleted), 'skipped' => count($skipped),
			'deleted_numbers' => $deleted, 'skipped_detail' => $skipped);
	}

	public static function adminGrant($numberId, $toUid, $actorUid, $reason = '', $wear = false, $bypassLimit = false) {
		$toUid = intval($toUid);
		// 后台设置/发放即自动佩戴（忽略旧调用方未传 wear 的情况），设多少前台就显示多少。
		$wear = true;
		if (empty(user_read($toUid))) return array('ok' => false, 'message' => '目标用户不存在');
		$row = db_find_one('laity_vanity_numbers', array('id' => intval($numberId)));
		if (empty($row)) return array('ok' => false, 'message' => '号码不存在');
		if (!in_array(intval($row['status']), array(self::STATUS_UNLISTED, self::STATUS_SHOP, self::STATUS_DRAW, self::STATUS_RECYCLED), true)) {
			return array('ok' => false, 'message' => '该号码当前状态不可发放：' . self::statusLabel($row['status']));
		}
		if (!$bypassLimit) {
			$limit = self::checkOwnLimit($toUid);
			if (empty($limit['ok'])) return array('ok' => false, 'message' => '对方靓号数量已达上限');
		}
		$number = strval($row['number']);
		$done = self::transaction(function () use ($numberId, $toUid, $row) {
			// 先 CAS 取得目标号码，成功后再切换佩戴，避免发放失败时把原佩戴号摘掉。
			$affected = db_update('laity_vanity_numbers',
				array('id' => intval($numberId), 'status' => intval($row['status'])),
				array('status' => self::STATUS_OWNED, 'owner_uid' => $toUid, 'is_worn' => 1,
					'source' => 'grant', 'acquired_price' => 0, 'acquired_date' => time(), 'expire_date' => self::expireAt(),
					'reminded_date' => 0, 'update_date' => time(), 'version+' => 1));
			if (!$affected) return false;
			db_exec_prepared('UPDATE ' . self::table('laity_vanity_numbers') .
				' SET is_worn=0, update_date=? WHERE owner_uid=? AND is_worn=1 AND id<>?',
				array(time(), $toUid, intval($numberId)));
			return self::ensureVanityDisplayVisible($toUid);
		});
		if (!$done) return array('ok' => false, 'message' => '发放失败，号码状态已变化');
		self::clearDisplayCache($toUid);
		self::log($toUid, $actorUid, 'grant', $numberId, $number, 0, $reason);
		self::notify($toUid, '收到管理员发放的靓号', '靓号 ' . $number . ' 已发放到你的账号并自动佩戴，前台显示 UID:' . $number . '。' . ($reason !== '' ? '原因：' . $reason : ''));
		return array('ok' => true, 'message' => '已发放并佩戴靓号 ' . $number . '，前台显示 UID:' . $number);
	}

	/**
	 * 管理员自定义靓号：手动创建任意号码（可设稀有度/价格/状态），
	 * 或直接设为指定用户（通常是管理员自己）拥有并佩戴。
	 * 号码已被他人拥有/冻结/竞拍中时明确拦截，绝不静默抢夺。
	 * $assignUid=0 仅创建库存；>0 发放给该用户（$wear 是否立即佩戴）。
	 */
	public static function adminCustomNumber($number, $status, $price, $rarity, $actorUid, $assignUid = 0, $wear = false, $reason = '') {
		$number = trim(strval($number));
		if (!VanityPatternService::isValidNumber($number)) return array('ok' => false, 'message' => '号码必须是 1-12 位数字');
		$assignUid = intval($assignUid);
		if ($assignUid > 0) $wear = true; // 后台设置给用户即自动佩戴
		if ($assignUid > 0 && empty(user_read($assignUid))) return array('ok' => false, 'message' => '目标用户不存在');
		$row = db_find_one('laity_vanity_numbers', array('number' => $number));
		if (!empty($row)) {
			$st = intval($row['status']); $owner = intval($row['owner_uid']);
			if ($assignUid > 0 && $st === self::STATUS_OWNED && $owner === $assignUid) {
				// 已是自己的号码：后台再次设置即直接佩戴并确保前台可见
				$wear = true;
				if (empty($row['is_worn'])) {
					$r = self::wear($assignUid, intval($row['id']));
					if (empty($r['ok'])) return $r;
					self::ensureVanityDisplayVisible($assignUid);
					self::clearDisplayCache($assignUid);
					self::log($assignUid, $actorUid, 'admin_custom_wear', intval($row['id']), $number, 0, $reason);
					return array('ok' => true, 'message' => '靓号 ' . $number . ' 已设为你的佩戴靓号');
				}
				self::ensureVanityDisplayVisible($assignUid);
				self::clearDisplayCache($assignUid);
				return array('ok' => true, 'message' => '靓号 ' . $number . ' 已设为佩戴，前台显示 UID:' . $number);
			}
			if ($assignUid > 0 && in_array($st, array(self::STATUS_UNLISTED, self::STATUS_SHOP, self::STATUS_DRAW, self::STATUS_RECYCLED), true)) {
				// 号码已在库存：按管理员意愿发放并佩戴（管理员操作不受拥有上限限制）
				$r = self::adminGrant(intval($row['id']), $assignUid, $actorUid, $reason !== '' ? $reason : '管理员自定义设置', $wear, true);
				if (!empty($r['ok'])) {
					self::log($assignUid, $actorUid, 'admin_custom_assign', intval($row['id']), $number, 0, $reason);
					$r['message'] = '靓号 ' . $number . ' 已设置给 UID ' . $assignUid . ($wear ? ' 并佩戴' : '');
				}
				return $r;
			}
			$who = $owner > 0 ? '，当前拥有者 UID ' . $owner : '';
			return array('ok' => false, 'message' => '号码 ' . $number . ' 已存在（状态：' . self::statusLabel($st) . $who . '），不能重复创建或抢夺；如需调整请在库存列表中操作');
		}
		$status = intval($status);
		if ($assignUid > 0) $status = self::STATUS_UNLISTED; // 先入库存再发放，保证状态机一致
		if (!in_array($status, array(self::STATUS_UNLISTED, self::STATUS_SHOP, self::STATUS_DRAW), true)) {
			return array('ok' => false, 'message' => '状态无效（竞拍请先创建为未上架，再到竞拍管理上架）');
		}
		$r = self::createNumber($number, $status, $price, $rarity, 'custom');
		if (empty($r['ok'])) return $r;
		self::log($assignUid, $actorUid, 'admin_custom_create', intval($r['id']), $number, intval($price ? $price : 0), 'status=' . $status . ($reason !== '' ? ' ' . $reason : ''));
		if ($assignUid > 0) {
			$g = self::adminGrant(intval($r['id']), $assignUid, $actorUid, $reason !== '' ? $reason : '管理员自定义设置', $wear, true);
			if (empty($g['ok'])) return array('ok' => false, 'message' => '号码已创建为未上架，但发放失败：' . $g['message']);
			return array('ok' => true, 'message' => '自定义靓号 ' . $number . ' 已设置给 UID ' . $assignUid . ($wear ? ' 并佩戴' : ''));
		}
		return array('ok' => true, 'message' => '自定义靓号 ' . $number . ' 已创建（' . self::statusLabel($status) . '）');
	}

	public static function adminRevoke($numberId, $actorUid, $reason = '', $freeze = false) {
		$row = db_find_one('laity_vanity_numbers', array('id' => intval($numberId)));
		if (empty($row)) return array('ok' => false, 'message' => '号码不存在');
		if (intval($row['status']) === self::STATUS_AUCTION || intval($row['status']) === self::STATUS_RESERVED) {
			return array('ok' => false, 'message' => '竞拍中/处理中的号码请先取消竞拍或等待处理完成');
		}
		$owner = intval($row['owner_uid']);
		$newStatus = $freeze ? self::STATUS_FROZEN : self::STATUS_UNLISTED;
		$affected = db_update('laity_vanity_numbers',
			array('id' => intval($numberId), 'status' => intval($row['status'])),
			array('status' => $newStatus, 'owner_uid' => $freeze ? $owner : 0, 'is_worn' => 0,
				'acquired_price' => $freeze ? intval($row['acquired_price'] ?? 0) : 0,
				'expire_date' => $freeze ? intval($row['expire_date']) : 0, 'update_date' => time(), 'version+' => 1));
		if (!$affected) return array('ok' => false, 'message' => '操作失败，状态已变化');
		if ($owner > 0) {
			self::clearDisplayCache($owner);
			self::notify($owner, $freeze ? '靓号已被冻结' : '靓号已被回收', '靓号 ' . $row['number'] . ($freeze ? ' 已被管理员冻结。' : ' 已被管理员回收。') . ($reason !== '' ? '原因：' . $reason : ''));
		}
		self::log($owner, $actorUid, $freeze ? 'freeze' : 'admin_revoke', $numberId, $row['number'], 0, $reason);
		return array('ok' => true, 'message' => $freeze ? '已冻结' : '已回收');
	}

	public static function adminUnfreeze($numberId, $actorUid) {
		$row = db_find_one('laity_vanity_numbers', array('id' => intval($numberId), 'status' => self::STATUS_FROZEN));
		if (empty($row)) return array('ok' => false, 'message' => '号码不存在或未冻结');
		$owner = intval($row['owner_uid']);
		$newStatus = $owner > 0 ? self::STATUS_OWNED : self::STATUS_UNLISTED;
		$affected = db_update('laity_vanity_numbers', array('id' => intval($numberId), 'status' => self::STATUS_FROZEN),
			array('status' => $newStatus, 'update_date' => time(), 'version+' => 1));
		if (!$affected) return array('ok' => false, 'message' => '解冻失败，状态已变化');
		if ($owner > 0) {
			self::clearDisplayCache($owner);
			self::notify($owner, '靓号已解冻', '靓号 ' . $row['number'] . ' 已恢复正常。');
		}
		self::log($owner, $actorUid, 'unfreeze', $numberId, $row['number']);
		return array('ok' => true, 'message' => '已解冻');
	}

	// ---------- 维护：过期 / 提醒 / 预留清理 / 竞拍结算 ----------
	public static function processMaintenance($limit = 50) {
		$result = array('released' => 0, 'expired' => 0, 'reminded' => 0, 'auctions' => 0);
		try {
			$stale = db_sql_find_prepared('SELECT id FROM ' . self::table('laity_vanity_numbers') .
				' WHERE status=? AND reserved_until>0 AND reserved_until<? LIMIT ' . intval($limit),
				array(self::STATUS_RESERVED, time()));
			if ($stale) foreach ($stale as $r) $result['released'] += self::releaseReservation(intval($r['id'])) ? 1 : 0;

			$expired = db_sql_find_prepared('SELECT * FROM ' . self::table('laity_vanity_numbers') .
				' WHERE status=? AND expire_date>0 AND expire_date<? LIMIT ' . intval($limit),
				array(self::STATUS_OWNED, time()));
			if ($expired) foreach ($expired as $row) {
				$a = db_update('laity_vanity_numbers',
					array('id' => intval($row['id']), 'status' => self::STATUS_OWNED, 'owner_uid' => intval($row['owner_uid']), 'expire_date' => intval($row['expire_date'])),
					array('status' => self::STATUS_RECYCLED, 'owner_uid' => 0, 'is_worn' => 0, 'acquired_price' => 0, 'expire_date' => 0, 'update_date' => time(), 'version+' => 1));
				if ($a) {
					$result['expired']++;
					self::clearDisplayCache(intval($row['owner_uid']));
					self::log(intval($row['owner_uid']), 0, 'expired', intval($row['id']), $row['number']);
					self::notify(intval($row['owner_uid']), '靓号已过期回收', '靓号 ' . $row['number'] . ' 已到期并自动回收。');
				}
			}
			$soon = db_sql_find_prepared('SELECT * FROM ' . self::table('laity_vanity_numbers') .
				' WHERE status=? AND expire_date>? AND expire_date<? AND reminded_date=0 LIMIT ' . intval($limit),
				array(self::STATUS_OWNED, time(), time() + 3 * 86400));
			if ($soon) foreach ($soon as $row) {
				db_update('laity_vanity_numbers', array('id' => intval($row['id'])), array('reminded_date' => time()));
				$result['reminded']++;
				self::notify(intval($row['owner_uid']), '靓号即将到期', '靓号 ' . $row['number'] . ' 将于 ' . date('Y-m-d', intval($row['expire_date'])) . ' 到期，请及时续费。');
			}
			// 孤儿恢复：状态竞拍中但无进行中/结算中竞拍的号码（创建竞拍中途中断）回未上架
			$orphans = db_sql_find_prepared('SELECT n.id FROM ' . self::table('laity_vanity_numbers') . ' n' .
				' LEFT JOIN ' . self::table('laity_vanity_auctions') . ' a ON a.number_id=n.id AND a.status IN (1,2)' .
				' WHERE n.status=? AND a.id IS NULL AND n.update_date<? LIMIT ' . intval($limit),
				array(self::STATUS_AUCTION, time() - 600));
			if ($orphans) foreach ($orphans as $r) {
				db_update('laity_vanity_numbers', array('id' => intval($r['id']), 'status' => self::STATUS_AUCTION),
					array('status' => self::STATUS_UNLISTED, 'owner_uid' => 0, 'is_worn' => 0, 'update_date' => time(), 'version+' => 1));
			}
			if (class_exists('VanityAuctionService', false)) {
				$result['auctions'] = VanityAuctionService::settleExpired($limit);
			}
		} catch (Throwable $e) {
			error_log('[laity_vanity] maintenance failed: ' . $e->getMessage());
		}
		return $result;
	}


	// ---------- 后台用户管理 ----------
	/** 用户列表（分页+搜索+筛选，参数绑定防注入；字段均为核心 user 表真实字段）。 */
	public static function adminUserList($keyword, $filter, $page = 1, $pagesize = 20) {
		$keyword = trim(strval($keyword));
		$page = max(1, intval($page)); $pagesize = max(1, min(100, intval($pagesize)));
		$where = array(); $params = array();
		if ($keyword !== '') {
			$like = '%' . addcslashes($keyword, '%_\\') . '%';
			$cond = array('u.username LIKE ?', 'u.nickname LIKE ?');
			$params[] = $like; $params[] = $like;
			if (preg_match('/^\d{1,12}$/', $keyword)) {
				$cond[] = 'u.uid=?'; $params[] = intval($keyword);
				$cond[] = 'EXISTS (SELECT 1 FROM ' . self::table('laity_vanity_numbers') . ' wn WHERE wn.owner_uid=u.uid AND wn.status=? AND wn.is_worn=1 AND wn.number=?)';
				$params[] = self::STATUS_OWNED; $params[] = $keyword;
			}
			$where[] = '(' . implode(' OR ', $cond) . ')';
		}
		if ($filter === 'has_number') {
			$where[] = 'EXISTS (SELECT 1 FROM ' . self::table('laity_vanity_numbers') . ' hn WHERE hn.owner_uid=u.uid AND hn.status=?)';
			$params[] = self::STATUS_OWNED;
		} elseif ($filter === 'wearing') {
			$where[] = 'worn.id IS NOT NULL';
		}
		$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
		$joins = ' FROM ' . self::table('user') . ' u'
			. ' LEFT JOIN ' . self::table('laity_vanity_numbers') . ' worn ON worn.owner_uid=u.uid AND worn.status=' . self::STATUS_OWNED . ' AND worn.is_worn=1'
			. ' LEFT JOIN ' . self::table('laity_vanity_user_state') . ' s ON s.uid=u.uid';
		$countRow = db_sql_find_one_prepared('SELECT COUNT(DISTINCT u.uid) AS c' . $joins . $whereSql, $params);
		$total = $countRow ? intval($countRow['c']) : 0;
		$offset = ($page - 1) * $pagesize;
		$list = db_sql_find_prepared(
			'SELECT u.uid,u.gid,u.username,u.nickname,u.create_date,u.login_date,u.last_login_time,'
			. '(SELECT COUNT(*) FROM ' . self::table('laity_vanity_numbers') . ' n WHERE n.owner_uid=u.uid AND n.status=' . self::STATUS_OWNED . ') AS own_count,'
			. 'worn.number AS worn_number,worn.rarity AS worn_rarity,worn.pattern_label AS worn_label,'
			. 's.display_mode'
			. $joins . $whereSql . ' ORDER BY u.uid ASC LIMIT ' . intval($offset) . ',' . intval($pagesize), $params);
		$list = $list ? $list : array();
		foreach ($list as &$row) {
			$row['display_name'] = !empty($row['nickname']) ? $row['nickname'] : $row['username'];
			$row['group_name'] = function_exists('group_name') ? group_name(intval($row['gid'])) : ('用户组 ' . intval($row['gid']));
			$row['display_mode'] = !empty($row['display_mode'])
				? self::normalizeDisplayMode($row['display_mode'], 1)
				: self::normalizeDefaultDisplayMode(self::settings()['display_mode_default']);
		}
		unset($row);
		return array('list' => $list, 'total' => $total);
	}

	/** 单个用户详情：基本信息 + 全部号码（含冻结/竞拍中）+ 展示方式 + 可发放库存。 */
	public static function adminUserDetail($uid) {
		$uid = intval($uid);
		$user = user_read($uid);
		if (empty($user)) return null;
		$numbers = db_find('laity_vanity_numbers', array('owner_uid' => $uid),
			array('is_worn' => -1, 'rarity' => -1, 'id' => -1), 1, 200);
		$inventory = db_find('laity_vanity_numbers',
			array('status' => array(self::STATUS_UNLISTED, self::STATUS_SHOP, self::STATUS_DRAW, self::STATUS_RECYCLED)),
			array('rarity' => -1, 'id' => 1), 1, 100);
		return array(
			'user' => $user,
			'group_name' => function_exists('group_name') ? group_name(intval($user['gid'])) : ('用户组 ' . intval($user['gid'])),
			'numbers' => $numbers ? $numbers : array(),
			'state' => self::userState($uid),
			'inventory' => $inventory ? $inventory : array(),
		);
	}

	public static function stats() {
		$today = strtotime(date('Y-m-d'));
		$one = function ($sql, $params = array()) {
			$row = db_sql_find_one_prepared($sql, $params);
			return $row ? $row : array();
		};
		$byStatus = db_sql_find_prepared('SELECT status, COUNT(*) AS c FROM ' . self::table('laity_vanity_numbers') . ' GROUP BY status');
		$byRarity = db_sql_find_prepared('SELECT rarity, COUNT(*) AS c, SUM(CASE WHEN status=4 THEN 1 ELSE 0 END) AS owned FROM ' .
			self::table('laity_vanity_numbers') . ' GROUP BY rarity ORDER BY rarity ASC');
		$todayOrders = $one('SELECT COUNT(*) AS c, COALESCE(SUM(CASE WHEN amount<0 THEN -amount ELSE 0 END),0) AS spent, COALESCE(SUM(CASE WHEN amount>0 THEN amount ELSE 0 END),0) AS returned FROM ' .
			self::table('laity_vanity_orders') . ' WHERE status=? AND create_date>=?', array('paid', $today));
		$allOrders = $one('SELECT COUNT(*) AS c, COALESCE(SUM(CASE WHEN amount<0 THEN -amount ELSE 0 END),0) AS spent, COALESCE(SUM(CASE WHEN amount>0 THEN amount ELSE 0 END),0) AS returned FROM ' .
			self::table('laity_vanity_orders') . ' WHERE status=?', array('paid'));
		$drawToday = $one('SELECT COUNT(*) AS c FROM ' . self::table('laity_vanity_draw_logs') . ' WHERE create_date>=?', array($today));
		$auction = $one('SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN status=3 THEN current_price ELSE 0 END),0) AS volume FROM ' . self::table('laity_vanity_auctions'));
		return array('by_status' => $byStatus ? $byStatus : array(), 'by_rarity' => $byRarity ? $byRarity : array(),
			'today' => $todayOrders, 'all' => $allOrders, 'draw_today' => isset($drawToday['c']) ? intval($drawToday['c']) : 0,
			'auction' => $auction);
	}

	public static function seedNumbers() {
		$shop = array('520', '1314', '8888', '6666', '9999', '1234', '5678', '10000', '2026', '88888', '66666', '12345',
			'1122', '3344', '1212', '3434', '5200', '13140', '1688', '1888', '2888', '5888', '6888', '7888', '9888',
			'10086', '10010', '7777', '5555', '3333', '2222', '1111', '0000', '4321', '8765', '1357', '2468');
		foreach ($shop as $n) self::createNumber($n, self::STATUS_SHOP, null, 0, 'seed');
		// 抽号奖池：普通号为主，混入少量规律号；已存在则跳过
		for ($i = 0; $i < 160; $i++) {
			$digits = $i < 100 ? 6 : ($i < 140 ? 5 : 7);
			self::createNumber(self::generateOne($digits, 'random'), self::STATUS_DRAW, null, 0, 'seed');
		}
		foreach (array('112233', '123123', '666888', '520520', '131313', '888999', '123456', '654321', '112211', '998899') as $n) {
			self::createNumber($n, self::STATUS_DRAW, null, 0, 'seed');
		}
	}
}
