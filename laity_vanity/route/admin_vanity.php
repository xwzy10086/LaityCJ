<?php
!defined('DEBUG') AND exit('Access Denied.');
// 靓号中心后台：setting.php 嵌入式与 laity_vanity_admin 独立入口共用本文件
$gid != 1 && $gid != 2 AND message(-1, lang('user_group_insufficient_privilege'));

$laity_admin_tab = param('tab', 'dashboard');
if (!in_array($laity_admin_tab, array('dashboard', 'generate', 'numbers', 'prize', 'auctions', 'users', 'orders', 'logs', 'settings'), true)) {
	$laity_admin_tab = 'dashboard';
}
$laity_is_setting = (param(0, '') === 'plugin');
$laity_admin_base = $laity_is_setting ? 'plugin-setting-laity_vanity' : 'laity_vanity_admin';
$laity_admin_url = function ($tab, $extra = array()) use ($laity_admin_base) {
	return url($laity_admin_base, array_merge(array('tab' => $tab), $extra));
};

if ($method == 'POST') {
	CsrfService::check();
	$laity_op = param('op', '');
	$laity_result = array('ok' => false, 'message' => '未知操作');
	$laity_redirect = $laity_admin_tab;
	$laity_redirect_url = '';
	$laity_return_user_uid = param('return_user_uid', 0);
	// 无刷新保存（AJAX）附加数据：实际保存值回填表单/列表行；非 AJAX 走原跳转兜底
	$laity_ajax_data = array();

	if ($laity_op === 'save_settings') {
		$laity_int_fields = array('enabled', 'shop_enabled', 'draw_enabled', 'draw_ticker_enabled', 'draw_ticker_count', 'auction_enabled',
			'transfer_enabled', 'recycle_enabled', 'renew_enabled', 'effects_enabled', 'pattern_special', 'pattern_birthday',
			'display_mode_default', 'shop_max_own', 'shop_daily_limit', 'min_register_days',
			'min_posts', 'default_expire_days', 'draw_price', 'draw_multi_count', 'draw_multi_price', 'draw_daily_limit',
			'pity_threshold', 'pity_rarity', 'recycle_percent', 'recycle_daily_limit', 'renew_days', 'renew_percent',
			'transfer_fee_percent', 'auction_extend_window', 'auction_extend_seconds', 'discover_rank',
			'user_auction_enabled', 'user_auction_min_start', 'user_auction_max_start', 'user_auction_max_hours', 'user_auction_max_active');
		$laity_new = array();
		foreach ($laity_int_fields as $laity_field) {
			$laity_new[$laity_field] = intval(param($laity_field, 0));
		}
		$laity_new['credits_type'] = param_word('credits_type', 16);
		$laity_new['allowed_gids'] = preg_replace('/[^0-9,]/', '', param('allowed_gids', ''));
		$laity_new['discover_name'] = trim(param('discover_name', '靓号中心'));
		// 发现页图标只允许核心自带 Tabler 子集内的图标（旧 ti-diamond 核心不存在，自动纠正为皇冠）
		$laity_new['discover_icon'] = VanityService::normalizeDiscoverIcon(param('discover_icon', 'ti-crown'));
		// 抽号概率：后台以百分比填写（70 = 70%，可填 0.5），换算回内部万分比整数存储，
		// 旧设置与抽取算法不变；合计不必为 100%，抽取/展示按比例归一化。
		$laity_weights_pct = param('draw_weights_pct', array());
		$laity_weights_legacy = param('draw_weights', array());
		$laity_new['draw_weights'] = array();
		for ($laity_r = 1; $laity_r <= 5; $laity_r++) {
			if (is_array($laity_weights_pct) && isset($laity_weights_pct[$laity_r]) && $laity_weights_pct[$laity_r] !== '') {
				$laity_new['draw_weights'][$laity_r] = VanityService::percentToWeight($laity_weights_pct[$laity_r]);
			} elseif (is_array($laity_weights_legacy) && isset($laity_weights_legacy[$laity_r])) {
				$laity_new['draw_weights'][$laity_r] = max(0, intval($laity_weights_legacy[$laity_r]));
			} else {
				$laity_new['draw_weights'][$laity_r] = 0;
			}
		}
		if (array_sum($laity_new['draw_weights']) <= 0) {
			message(-1, lang('laity_vanity_admin_draw_weight_invalid'));
		}
		if (!in_array($laity_new['draw_ticker_count'], array(5, 10, 20, 30, 50), true)) $laity_new['draw_ticker_count'] = 20;
		// 稀有度名称/颜色/图标
		$laity_names = param('rarity_name', array());
		$laity_colors = param('rarity_color', array());
		$laity_icons = param('rarity_icon', array());
		$laity_meta = VanityPatternService::rarityDefaults();
		for ($laity_r = 1; $laity_r <= 5; $laity_r++) {
			if (!empty($laity_names[$laity_r])) $laity_meta[$laity_r]['name'] = trim($laity_names[$laity_r]);
			if (!empty($laity_colors[$laity_r]) && preg_match('/^#[0-9a-fA-F]{6}$/', trim($laity_colors[$laity_r]))) {
				$laity_meta[$laity_r]['color'] = trim($laity_colors[$laity_r]);
			}
			if (!empty($laity_icons[$laity_r]) && preg_match('/^ti-[a-z0-9-]+$/', trim($laity_icons[$laity_r]))) {
				$laity_meta[$laity_r]['icon'] = trim($laity_icons[$laity_r]);
			}
		}
		$laity_new['rarity_meta'] = $laity_meta;
		// 数值钳制
		$laity_new['display_mode_default'] = VanityService::normalizeDisplayMode($laity_new['display_mode_default'], 1);
		$laity_new['pity_rarity'] = max(1, min(5, $laity_new['pity_rarity']));
		$laity_new['recycle_percent'] = max(0, min(100, $laity_new['recycle_percent']));
		$laity_new['renew_percent'] = max(0, min(500, $laity_new['renew_percent']));
		$laity_new['transfer_fee_percent'] = max(0, min(100, $laity_new['transfer_fee_percent']));
		$laity_new['draw_multi_count'] = max(1, min(50, $laity_new['draw_multi_count']));
		$laity_new['renew_days'] = max(1, $laity_new['renew_days']);
		foreach (array('shop_max_own', 'shop_daily_limit', 'min_register_days', 'min_posts', 'default_expire_days',
			'draw_price', 'draw_multi_price', 'draw_daily_limit', 'pity_threshold', 'recycle_daily_limit',
			'auction_extend_window', 'auction_extend_seconds') as $laity_nonneg) {
			$laity_new[$laity_nonneg] = max(0, $laity_new[$laity_nonneg]);
		}
		$laity_new['user_auction_min_start'] = max(1, $laity_new['user_auction_min_start']);
		$laity_new['user_auction_max_start'] = max(0, $laity_new['user_auction_max_start']);
		if ($laity_new['user_auction_max_start'] > 0 && $laity_new['user_auction_max_start'] < $laity_new['user_auction_min_start']) $laity_new['user_auction_max_start'] = $laity_new['user_auction_min_start'];
		$laity_new['user_auction_max_hours'] = max(1, min(8760, $laity_new['user_auction_max_hours']));
		$laity_new['user_auction_max_active'] = max(0, min(100, $laity_new['user_auction_max_active']));
		// 大奖活动已移到独立「大奖抽奖」页（save_prize），功能设置保存不再触碰大奖设置
		VanityService::saveSettings($laity_new);
		VanityService::log(0, $uid, 'admin_save_settings');
		$laity_result = array('ok' => true, 'message' => '设置已保存');
		$laity_saved = VanityService::settings(true);
		$laity_values = array();
		foreach ($laity_int_fields as $laity_field) $laity_values[$laity_field] = intval($laity_saved[$laity_field]);
		$laity_values['credits_type'] = $laity_saved['credits_type'];
		$laity_values['allowed_gids'] = $laity_saved['allowed_gids'];
		$laity_values['discover_name'] = $laity_saved['discover_name'];
		$laity_values['discover_icon'] = $laity_saved['discover_icon'];
		for ($laity_r = 1; $laity_r <= 5; $laity_r++) {
			$laity_values['draw_weights[' . $laity_r . ']'] = intval($laity_saved['draw_weights'][$laity_r]);
			$laity_values['draw_weights_pct[' . $laity_r . ']'] = VanityService::weightToPercent($laity_saved['draw_weights'][$laity_r]);
			$laity_values['rarity_name[' . $laity_r . ']'] = $laity_saved['rarity_meta'][$laity_r]['name'];
			$laity_values['rarity_color[' . $laity_r . ']'] = $laity_saved['rarity_meta'][$laity_r]['color'];
			$laity_values['rarity_icon[' . $laity_r . ']'] = $laity_saved['rarity_meta'][$laity_r]['icon'];
		}
		$laity_ajax_data = array('values' => $laity_values, 'discover_icon' => $laity_saved['discover_icon']);
		$laity_redirect = 'settings';
	} elseif ($laity_op === 'save_prize') {
		$laity_prize_start_dt = trim(param('prize_start_dt', ''));
		$laity_prize_end_dt = trim(param('prize_end_dt', ''));
		$laity_result = VanityDrawService::adminSavePrize(array(
			'enabled' => param('prize_enabled', 0),
			'title' => param('prize_title', ''),
			'number' => param('prize_number', ''),
			'start' => $laity_prize_start_dt !== '' ? strtotime($laity_prize_start_dt) : 0,
			'end' => $laity_prize_end_dt !== '' ? strtotime($laity_prize_end_dt) : 0,
			'chance_percent' => param('prize_chance_percent', ''),
			'cost' => param('prize_cost', 0),
			'extra_enabled' => param('prize_extra_enabled', 0),
			'extra_cost' => param('prize_extra_cost', 0),
			'extra_max' => param('prize_extra_max', 1),
		), $uid);
		if (!empty($laity_result['ok'])) {
			$laity_saved = VanityService::settings(true);
			$laity_ps = VanityDrawService::prizeState(0);
			$laity_status_labels = array('disabled' => '未开启', 'not_started' => '未开始', 'running' => '进行中', 'won' => '已被抽走', 'ended' => '已结束');
			$laity_ajax_data = array(
				'values' => array(
					'prize_enabled' => !empty($laity_saved['prize_enabled']) ? 1 : 0,
					'prize_title' => isset($laity_saved['prize_title']) ? $laity_saved['prize_title'] : '',
					'prize_number' => isset($laity_saved['prize_number']) ? $laity_saved['prize_number'] : '',
					'prize_start_dt' => !empty($laity_saved['prize_start']) ? date('Y-m-d\TH:i', intval($laity_saved['prize_start'])) : '',
					'prize_end_dt' => !empty($laity_saved['prize_end']) ? date('Y-m-d\TH:i', intval($laity_saved['prize_end'])) : '',
					'prize_chance_percent' => VanityDrawService::prizeChancePercentText(isset($laity_saved['prize_chance_bp']) ? $laity_saved['prize_chance_bp'] : 100),
					'prize_cost' => intval(isset($laity_saved['prize_cost']) ? $laity_saved['prize_cost'] : 0),
					'prize_extra_enabled' => !empty($laity_saved['prize_extra_enabled']) ? 1 : 0,
					'prize_extra_cost' => intval(isset($laity_saved['prize_extra_cost']) ? $laity_saved['prize_extra_cost'] : 0),
					'prize_extra_max' => intval(isset($laity_saved['prize_extra_max']) ? $laity_saved['prize_extra_max'] : 1),
				),
				'prize_overview' => array(
					'round' => '第 ' . intval($laity_ps['round']) . ' 轮',
					'status' => isset($laity_status_labels[$laity_ps['status']]) ? $laity_status_labels[$laity_ps['status']] : $laity_ps['status'],
					'number' => $laity_ps['number'] !== '' ? $laity_ps['number'] : '未设置',
					'participants' => intval($laity_ps['participants']) . ' 人',
					'winner' => intval($laity_ps['winner_uid']) > 0 ? $laity_ps['winner_name'] : '暂无',
					'time_range' => (!empty($laity_ps['start']) ? date('m-d H:i', intval($laity_ps['start'])) : '立即')
						. ' ~ ' . (!empty($laity_ps['end']) ? date('m-d H:i', intval($laity_ps['end'])) : '不限'),
					'extra' => !empty($laity_ps['extra_enabled'])
						? '开 · ' . intval($laity_ps['extra_cost']) . '/次 · 最多' . intval($laity_ps['extra_max']) . '次' : '关',
				),
			);
		}
		$laity_redirect = 'prize';
	} elseif ($laity_op === 'prize_new_round') {
		$laity_result = VanityDrawService::adminPrizeNewRound($uid);
		$laity_redirect = 'prize';
	} elseif ($laity_op === 'prize_extend') {
		$laity_extend_dt = trim(param('extend_end_dt', ''));
		$laity_result = VanityDrawService::adminPrizeExtend(param('round', 0), param('extend_seconds', 0),
			$laity_extend_dt !== '' ? strtotime($laity_extend_dt) : 0, $uid);
		$laity_redirect = 'prize';
	} elseif ($laity_op === 'prize_edit_round') {
		// 禁用字段不提交：只传实际提交的字段，服务层缺失沿用原值（锁定规则）
		$laity_edit = array();
		foreach (array('title' => 'edit_title', 'number' => 'edit_number',
			'chance_percent' => 'edit_chance_percent', 'cost' => 'edit_cost',
			'extra_cost' => 'edit_extra_cost', 'extra_max' => 'edit_extra_max') as $laity_k => $laity_f) {
			if (isset($_POST[$laity_f])) $laity_edit[$laity_k] = param($laity_f, '');
		}
		if (isset($_POST['edit_enabled'])) $laity_edit['enabled'] = param('edit_enabled', 0);
		if (isset($_POST['edit_extra_enabled'])) $laity_edit['extra_enabled'] = param('edit_extra_enabled', 0);
		if (isset($_POST['edit_start_dt'])) {
			$laity_dt = trim(param('edit_start_dt', ''));
			$laity_edit['start'] = $laity_dt !== '' ? strtotime($laity_dt) : 0;
		}
		if (isset($_POST['edit_end_dt'])) {
			$laity_dt = trim(param('edit_end_dt', ''));
			$laity_edit['end'] = $laity_dt !== '' ? strtotime($laity_dt) : 0;
		}
		$laity_result = VanityDrawService::adminPrizeEditRound(param('round', 0), $laity_edit, $uid);
		$laity_redirect = 'prize';
	} elseif ($laity_op === 'add_number') {
		$laity_price = param('price', '');
		$laity_result = VanityService::createNumber(param('number', ''), param('status', 1),
			$laity_price === '' ? null : intval($laity_price), param('rarity', 0), 'import');
		$laity_redirect = 'generate';
	} elseif ($laity_op === 'import_numbers') {
		$laity_result = VanityService::importNumbers(param('numbers_text', '', false), param('status', 1),
			param_word('price_mode', 16), param('fixed_price', 0));
		$laity_redirect = 'generate';
	} elseif ($laity_op === 'generate_numbers') {
		$laity_result = VanityService::generateNumbers(param('count', 20), param('digits', 6),
			param('status', 2), param_word('mode', 16));
		$laity_redirect = 'generate';
	} elseif ($laity_op === 'update_number') {
		$laity_result = VanityService::adminUpdateNumber(param('id', 0), param('price', 0),
			param('rarity', 1), param('status', 0), $uid);
		if (!empty($laity_result['ok'])) {
			$laity_saved_row = db_find_one('laity_vanity_numbers', array('id' => param('id', 0)));
			if ($laity_saved_row) {
				$laity_ajax_data = array(
					'values' => array('price' => intval($laity_saved_row['price']),
						'rarity' => intval($laity_saved_row['rarity']), 'status' => intval($laity_saved_row['status'])),
					'number' => array('id' => intval($laity_saved_row['id']), 'price' => intval($laity_saved_row['price']),
						'rarity_label' => VanityService::rarityMeta($laity_saved_row['rarity'])['name'] . ' · ' . $laity_saved_row['pattern_label'],
						'status_label' => VanityService::statusLabel($laity_saved_row['status'])),
				);
			}
		}
		$laity_redirect = 'numbers';
	} elseif ($laity_op === 'batch_delete_numbers') {
		$laity_ids = param('ids', array());
		$laity_result = VanityService::adminBatchDeleteNumbers(is_array($laity_ids) ? $laity_ids : array(), $uid);
		$laity_ajax_data = array('deleted' => intval($laity_result['deleted']), 'skipped' => intval($laity_result['skipped']));
		$laity_redirect = 'numbers';
	} elseif ($laity_op === 'custom_number') {
		$laity_assign_mode = param_word('assign_mode', 16);
		$laity_assign_uid = $laity_assign_mode === 'self' ? intval($uid) : ($laity_assign_mode === 'user' ? param('to_uid', 0) : 0);
		if ($laity_assign_mode === 'user' && intval($laity_assign_uid) <= 0) {
			$laity_result = array('ok' => false, 'message' => '请选择发放给指定用户时必须填写目标用户 UID');
		} else {
			$laity_price = param('price', '');
			$laity_result = VanityService::adminCustomNumber(param('number', ''), param('status', 0),
				$laity_price === '' ? null : intval($laity_price), param('rarity', 0), $uid,
				$laity_assign_uid, $laity_assign_uid > 0, trim(param('reason', '')));
		}
		$laity_redirect = 'generate';
	} elseif ($laity_op === 'grant_self') {
		$laity_row = db_find_one('laity_vanity_numbers', array('id' => param('id', 0)));
		if (empty($laity_row)) {
			$laity_result = array('ok' => false, 'message' => '号码不存在');
		} else {
			$laity_result = VanityService::adminCustomNumber($laity_row['number'], 0, null, 0, $uid, intval($uid), true, '后台设为我的靓号');
		}
		$laity_redirect = 'numbers';
	} elseif ($laity_op === 'grant') {
		$laity_result = VanityService::adminGrant(param('id', 0), param('to_uid', 0), $uid, trim(param('reason', '')), true);
		$laity_redirect = 'numbers';
	} elseif ($laity_op === 'revoke') {
		$laity_result = VanityService::adminRevoke(param('id', 0), $uid, trim(param('reason', '')), false);
		$laity_redirect = 'numbers';
		if ($laity_return_user_uid > 0) $laity_redirect_url = $laity_admin_url('users', array('user_uid' => intval($laity_return_user_uid)));
	} elseif ($laity_op === 'freeze') {
		$laity_result = VanityService::adminRevoke(param('id', 0), $uid, trim(param('reason', '')), true);
		$laity_redirect = 'numbers';
		if ($laity_return_user_uid > 0) $laity_redirect_url = $laity_admin_url('users', array('user_uid' => intval($laity_return_user_uid)));
	} elseif ($laity_op === 'unfreeze') {
		$laity_result = VanityService::adminUnfreeze(param('id', 0), $uid);
		$laity_redirect = 'numbers';
		if ($laity_return_user_uid > 0) $laity_redirect_url = $laity_admin_url('users', array('user_uid' => intval($laity_return_user_uid)));
	} elseif ($laity_op === 'auction_create') {
		$laity_starts = param('starts_date', '');
		$laity_ends = param('ends_date', '');
		$laity_result = VanityAuctionService::create(param('number_id', 0), param('start_price', 0),
			param('step', 1), param('buyout_price', 0),
			$laity_starts !== '' ? strtotime($laity_starts) : time(),
			$laity_ends !== '' ? strtotime($laity_ends) : 0, $uid);
		$laity_redirect = 'auctions';
	} elseif ($laity_op === 'auction_cancel') {
		$laity_result = VanityAuctionService::cancel(param('auction_id', 0), $uid, trim(param('reason', '')));
		$laity_redirect = 'auctions';
	} elseif ($laity_op === 'auction_settle') {
		$laity_count = VanityAuctionService::settleExpired(100);
		$laity_result = array('ok' => true, 'message' => '已结算到期竞拍 ' . $laity_count . ' 场');
		$laity_redirect = 'auctions';
	} elseif ($laity_op === 'retry_refunds') {
		$laity_result = VanityAuctionService::retryRefunds($uid);
		$laity_redirect = 'auctions';
	} elseif ($laity_op === 'auction_edit') {
		$laity_ends = param('ends_date', '');
		$laity_start = param('start_price', '');
		$laity_result = VanityAuctionService::edit(param('auction_id', 0), $uid,
			$laity_start === '' ? null : intval($laity_start), param('step', 0), param('buyout_price', 0),
			$laity_ends !== '' ? strtotime($laity_ends) : 0, true);
		if (isset($laity_result['auction'])) $laity_ajax_data['auction'] = $laity_result['auction'];
		$laity_redirect = 'auctions';
	} elseif (in_array($laity_op, array('user_wear', 'user_unwear', 'user_grant', 'user_custom', 'user_display_mode'), true)) {
		$laity_target_uid = param('target_uid', 0);
		if (empty(user_read($laity_target_uid))) {
			$laity_result = array('ok' => false, 'message' => '目标用户不存在');
		} elseif ($laity_op === 'user_wear') {
			$laity_result = VanityService::wear($laity_target_uid, param('id', 0), $uid);
		} elseif ($laity_op === 'user_unwear') {
			$laity_result = VanityService::wear($laity_target_uid, 0, $uid);
		} elseif ($laity_op === 'user_grant') {
			$laity_result = VanityService::adminGrant(param('id', 0), $laity_target_uid, $uid, trim(param('reason', '')), true, true);
		} elseif ($laity_op === 'user_custom') {
			$laity_result = VanityService::adminCustomNumber(param('number', ''), 0, null, param('rarity', 0),
				$uid, $laity_target_uid, true, trim(param('reason', '')));
		} else {
			$laity_result = VanityService::setDisplayMode($laity_target_uid, param('display_mode', 1), $uid);
			if (!empty($laity_result['ok'])) $laity_ajax_data = array('values' => array('display_mode' => intval($laity_result['display_mode'])));
		}
		$laity_redirect = 'users';
		$laity_redirect_url = $laity_admin_url('users', array('user_uid' => intval($laity_target_uid)));
	} elseif ($laity_op === 'maintenance') {
		$laity_m = VanityService::processMaintenance(200);
		$laity_result = array('ok' => true, 'message' => '维护完成：释放预留 ' . $laity_m['released'] . '，过期回收 ' . $laity_m['expired'] . '，到期提醒 ' . $laity_m['reminded'] . '，结算竞拍 ' . $laity_m['auctions']);
		$laity_redirect = 'dashboard';
	} elseif ($laity_op === 'seed') {
		VanityService::seedNumbers();
		$laity_result = array('ok' => true, 'message' => '种子库存已补充（已存在的号码自动跳过）');
		$laity_redirect = 'generate';
	}
	if ($laity_redirect === 'prize' && $laity_redirect_url === '') {
		$laity_sub = param('prize_sub', 'current');
		if (!in_array($laity_sub, array('current', 'history', 'records'), true)) $laity_sub = 'current';
		$laity_redirect_url = $laity_admin_url('prize', array('prize_sub' => $laity_sub));
	}
	$laity_ajax_data['op'] = $laity_op;
	message(!empty($laity_result['ok']) ? 0 : -1, $laity_result['message'], array_merge(array(
		'redirect_url' => $laity_redirect_url !== '' ? $laity_redirect_url : $laity_admin_url($laity_redirect),
	), $laity_ajax_data));
}

// ---------- GET ----------
$laity_settings = VanityService::settings();
$laity_prize = VanityDrawService::prizeState(0);
$laity_page = max(1, param('page', 1));
$laity_stats = VanityService::stats();
$laity_numbers = array('list' => array(), 'total' => 0);
$laity_number_filters = array('keyword' => trim(param('keyword', '')), 'status' => param('status', ''), 'rarity' => param('rarity', 0), 'owner_uid' => param('owner_uid', 0), 'digits' => param('digits', 0), 'sort' => param_word('sort', 16), 'per' => param('per', 30));
$laity_auctions = array();
$laity_auction_total = 0;
$laity_logs = array();
$laity_log_total = 0;
$laity_log_filters = array('cat' => '', 'keyword' => '', 'range' => '', 'per' => 20);
$laity_log_rarity = array();
$laity_orders = array();
$laity_order_total = 0;
$laity_users = array('list' => array(), 'total' => 0);
$laity_user_filters = array('keyword' => trim(param('user_keyword', '')), 'filter' => param_word('user_filter', 16));
$laity_user_detail = null;
$laity_prize_records = array('list' => array(), 'total' => 0, 'rounds' => array());
$laity_prize_rounds = array();
$laity_prize_round_filter = param('prize_round', -1);
$laity_prize_sub = param('prize_sub', 'current');
if (!in_array($laity_prize_sub, array('current', 'history', 'records'), true)) $laity_prize_sub = 'current';

if ($laity_admin_tab === 'prize') {
	// 默认看当前轮次；prize_round=0 全部轮次，>0 指定轮次
	if ($laity_prize_round_filter < 0) $laity_prize_round_filter = intval($laity_prize['round']);
	$laity_prize_records = VanityDrawService::adminPrizeRecords($laity_prize_round_filter, $laity_page, 20);
	$laity_prize_rounds = VanityDrawService::adminPrizeRounds();
} elseif ($laity_admin_tab === 'numbers') {
	$laity_where = array(); $laity_params = array();
	if ($laity_number_filters['keyword'] !== '') { $laity_where[] = 'number LIKE ?'; $laity_params[] = '%' . $laity_number_filters['keyword'] . '%'; }
	if ($laity_number_filters['status'] !== '') { $laity_where[] = 'status=?'; $laity_params[] = intval($laity_number_filters['status']); }
	if (!empty($laity_number_filters['rarity'])) { $laity_where[] = 'rarity=?'; $laity_params[] = intval($laity_number_filters['rarity']); }
	if (!empty($laity_number_filters['owner_uid'])) { $laity_where[] = 'owner_uid=?'; $laity_params[] = intval($laity_number_filters['owner_uid']); }
	$laity_digits = max(0, min(12, intval($laity_number_filters['digits'])));
	$laity_number_filters['digits'] = $laity_digits;
	if ($laity_digits > 0) { $laity_where[] = 'digits=?'; $laity_params[] = $laity_digits; }
	$laity_sorts = array('rarity' => 'rarity DESC, digits ASC, price DESC, id DESC',
		'price_desc' => 'price DESC, id DESC', 'price_asc' => 'price ASC, id DESC',
		'digits_asc' => 'digits ASC, rarity DESC, id DESC', 'newest' => 'id DESC', 'oldest' => 'id ASC');
	if (!isset($laity_sorts[$laity_number_filters['sort']])) $laity_number_filters['sort'] = 'rarity';
	$laity_per = intval($laity_number_filters['per']);
	if (!in_array($laity_per, array(20, 30, 50, 100), true)) $laity_per = 30;
	$laity_number_filters['per'] = $laity_per;
	$laity_where_sql = $laity_where ? ' WHERE ' . implode(' AND ', $laity_where) : '';
	$laity_count_row = db_sql_find_one_prepared('SELECT COUNT(*) AS c FROM ' . VanityService::table('laity_vanity_numbers') . $laity_where_sql, $laity_params);
	$laity_numbers['total'] = $laity_count_row ? intval($laity_count_row['c']) : 0;
	// 删除后当前页可能超界：钳制到最后一页，分页正确
	$laity_max_page = max(1, intval(ceil($laity_numbers['total'] / $laity_per)));
	if ($laity_page > $laity_max_page) $laity_page = $laity_max_page;
	$laity_offset = ($laity_page - 1) * $laity_per;
	$laity_list = db_sql_find_prepared('SELECT * FROM ' . VanityService::table('laity_vanity_numbers') . $laity_where_sql .
		' ORDER BY ' . $laity_sorts[$laity_number_filters['sort']] . ' LIMIT ' . intval($laity_offset) . ',' . intval($laity_per), $laity_params);
	$laity_numbers['list'] = $laity_list ? $laity_list : array();
} elseif ($laity_admin_tab === 'users') {
	$laity_detail_uid = param('user_uid', 0);
	if ($laity_detail_uid > 0) {
		$laity_user_detail = VanityService::adminUserDetail($laity_detail_uid);
		if (empty($laity_user_detail)) message(-1, '用户不存在');
	} else {
		$laity_users = VanityService::adminUserList($laity_user_filters['keyword'], $laity_user_filters['filter'], $laity_page, 20);
	}
} elseif ($laity_admin_tab === 'auctions') {
	$laity_auction_total = intval(db_count('laity_vanity_auctions'));
	$laity_auction_candidates = db_find('laity_vanity_numbers',
		array('status' => array(0, 1, 2, 6)), array('rarity' => -1, 'id' => 1), 1, 100);
	if (!$laity_auction_candidates) $laity_auction_candidates = array();
	VanityAuctionService::ensureSchema();
	$laity_list = db_find('laity_vanity_auctions', array(), array('id' => -1), $laity_page, 20);
	$laity_auctions = $laity_list ? $laity_list : array();
	foreach ($laity_auctions as &$laity_auction_row) {
		$laity_seller_uid = isset($laity_auction_row['seller_uid']) ? intval($laity_auction_row['seller_uid']) : 0;
		$laity_seller = $laity_seller_uid > 0 ? user_read($laity_seller_uid) : null;
		$laity_auction_row['seller_name'] = $laity_seller ? $laity_seller['display_name'] : '';
		$laity_leader = intval($laity_auction_row['leader_uid']) > 0 ? user_read(intval($laity_auction_row['leader_uid'])) : null;
		$laity_auction_row['leader_name'] = $laity_leader ? $laity_leader['display_name'] : '';
	}
	unset($laity_auction_row);
} elseif ($laity_admin_tab === 'logs') {
	// 审计日志筛选：分类下拉 + 操作人/关键词 + 日期范围 + 每页条数（兼容旧 log_uid/action/log_number 参数）
	$laity_log_cats = VanityService::logActionCategories();
	$laity_log_cat = param_word('log_cat', 16);
	if ($laity_log_cat !== '' && !isset($laity_log_cats[$laity_log_cat])) $laity_log_cat = '';
	$laity_log_keyword = trim(param('log_keyword', ''));
	if ($laity_log_keyword === '' && param('log_uid', 0) > 0) $laity_log_keyword = (string)param('log_uid', 0);
	if ($laity_log_keyword === '' && trim(param('log_number', '')) !== '') $laity_log_keyword = trim(param('log_number', ''));
	$laity_log_action_exact = param_word('action', 64);
	if ($laity_log_cat === '' && $laity_log_action_exact !== '') {
		$laity_log_cat = VanityService::logActionCategoryKey($laity_log_action_exact);
	}
	$laity_log_range = param_word('log_range', 8);
	if (!in_array($laity_log_range, array('today', '7d', '30d'), true)) $laity_log_range = '';
	$laity_log_per = param('log_per', 20);
	if (!in_array($laity_log_per, array(20, 50, 100), true)) $laity_log_per = 20;
	$laity_log_filters = array('cat' => $laity_log_cat, 'keyword' => $laity_log_keyword,
		'range' => $laity_log_range, 'per' => $laity_log_per);
	$laity_where = array(); $laity_params = array();
	if ($laity_log_cat !== '') {
		$laity_cat_actions = $laity_log_cats[$laity_log_cat]['actions'];
		if ($laity_log_cat === 'other') {
			// 其他 = 异常动作 + 未登记的未知动作
			$laity_known = array_keys(VanityService::logActionLabels());
			$laity_where[] = '(l.action IN (' . implode(',', array_fill(0, count($laity_cat_actions), '?')) . ')' .
				' OR l.action NOT IN (' . implode(',', array_fill(0, count($laity_known), '?')) . '))';
			$laity_params = array_merge($laity_params, $laity_cat_actions, $laity_known);
		} else {
			$laity_where[] = 'l.action IN (' . implode(',', array_fill(0, count($laity_cat_actions), '?')) . ')';
			$laity_params = array_merge($laity_params, $laity_cat_actions);
		}
	}
	if ($laity_log_range === 'today') {
		$laity_where[] = 'l.create_date>=?'; $laity_params[] = strtotime(date('Y-m-d'));
	} elseif ($laity_log_range === '7d') {
		$laity_where[] = 'l.create_date>=?'; $laity_params[] = time() - 7 * 86400;
	} elseif ($laity_log_range === '30d') {
		$laity_where[] = 'l.create_date>=?'; $laity_params[] = time() - 30 * 86400;
	}
	if ($laity_log_keyword !== '') {
		$laity_kw_like = '%' . $laity_log_keyword . '%';
		if (preg_match('/^\d+$/', $laity_log_keyword)) {
			$laity_where[] = '(l.uid=? OR l.actor_uid=? OR l.number LIKE ? OR l.detail LIKE ?)';
			array_push($laity_params, intval($laity_log_keyword), intval($laity_log_keyword), $laity_kw_like, $laity_kw_like);
		} else {
			$laity_where[] = '(l.number LIKE ? OR l.detail LIKE ? OR tu.username LIKE ? OR tu.nickname LIKE ?' .
				' OR au.username LIKE ? OR au.nickname LIKE ?)';
			array_push($laity_params, $laity_kw_like, $laity_kw_like, $laity_kw_like, $laity_kw_like, $laity_kw_like, $laity_kw_like);
		}
	}
	$laity_where_sql = $laity_where ? ' WHERE ' . implode(' AND ', $laity_where) : '';
	$laity_from_sql = ' FROM ' . VanityService::table('laity_vanity_logs') . ' l' .
		' LEFT JOIN ' . VanityService::table('user') . ' tu ON tu.uid=l.uid' .
		' LEFT JOIN ' . VanityService::table('user') . ' au ON au.uid=l.actor_uid';
	if (param_word('log_export', 8) === 'csv') {
		// 导出当前筛选结果（上限 5000 条）：后台权限已在文件头校验，GET 导出再验 CSRF
		CsrfService::check();
		$laity_export = db_sql_find_prepared('SELECT l.*, COALESCE(NULLIF(tu.nickname,\'\'),tu.username) AS target_name, COALESCE(NULLIF(au.nickname,\'\'),au.username) AS actor_name' .
			$laity_from_sql . $laity_where_sql . ' ORDER BY l.id DESC LIMIT 5000', $laity_params);
		$laity_export = $laity_export ? $laity_export : array();
		header('Content-Type: text/csv; charset=UTF-8');
		header('Content-Disposition: attachment; filename="laity_vanity_logs_' . date('Ymd_His') . '.csv"');
		$laity_out = fopen('php://output', 'w');
		fwrite($laity_out, "\xEF\xBB\xBF"); // BOM 防 Excel 中文乱码
		fputcsv($laity_out, array('时间', '动作分类', '动作', '目标用户', '目标UID', '操作者', '操作者UID', '靓号', '金额', '货币', '详情'));
		$laity_csv_cats = VanityService::logActionCategories();
		foreach ($laity_export as $laity_row) {
			$laity_row_cat = VanityService::logActionCategoryKey($laity_row['action']);
			fputcsv($laity_out, array(
				date('Y-m-d H:i:s', intval($laity_row['create_date'])),
				lang($laity_csv_cats[$laity_row_cat]['label_key']),
				VanityService::logActionLabel($laity_row['action']),
				isset($laity_row['target_name']) && $laity_row['target_name'] !== null ? $laity_row['target_name'] : '',
				intval($laity_row['uid']),
				isset($laity_row['actor_name']) && $laity_row['actor_name'] !== null ? $laity_row['actor_name'] : (intval($laity_row['actor_uid']) > 0 ? '' : '系统'),
				intval($laity_row['actor_uid']),
				$laity_row['number'], intval($laity_row['amount']),
				VanityService::creditsTypeLabel(),
				VanityService::logDetailText($laity_row['detail']),
			));
		}
		fclose($laity_out);
		exit;
	}
	$laity_count_row = db_sql_find_one_prepared('SELECT COUNT(*) AS c' . $laity_from_sql . $laity_where_sql, $laity_params);
	$laity_log_total = $laity_count_row ? intval($laity_count_row['c']) : 0;
	$laity_offset = ($laity_page - 1) * $laity_log_per;
	$laity_list = db_sql_find_prepared('SELECT l.*, COALESCE(NULLIF(tu.nickname,\'\'),tu.username) AS target_name, COALESCE(NULLIF(au.nickname,\'\'),au.username) AS actor_name' .
		$laity_from_sql . $laity_where_sql . ' ORDER BY l.id DESC LIMIT ' . intval($laity_offset) . ',' . intval($laity_log_per), $laity_params);
	$laity_logs = $laity_list ? $laity_list : array();
	// 号码稀有度批量查（徽章配色），避免逐行查库
	$laity_log_rarity = array();
	$laity_log_number_ids = array();
	foreach ($laity_logs as $laity_row) {
		if (intval($laity_row['number_id']) > 0) $laity_log_number_ids[intval($laity_row['number_id'])] = intval($laity_row['number_id']);
	}
	if ($laity_log_number_ids) {
		$laity_rrows = db_sql_find_prepared('SELECT id,rarity FROM ' . VanityService::table('laity_vanity_numbers') .
			' WHERE id IN (' . implode(',', array_fill(0, count($laity_log_number_ids), '?')) . ')',
			array_values($laity_log_number_ids));
		if ($laity_rrows) foreach ($laity_rrows as $laity_rrow) {
			$laity_log_rarity[intval($laity_rrow['id'])] = intval($laity_rrow['rarity']);
		}
	}
} elseif ($laity_admin_tab === 'orders') {
	$laity_order_filters = array('uid' => param('order_uid', 0), 'type' => param_word('type', 32), 'number' => trim(param('order_number', '')));
	$laity_where = array(); $laity_params = array();
	if (!empty($laity_order_filters['uid'])) { $laity_where[] = 'uid=?'; $laity_params[] = intval($laity_order_filters['uid']); }
	if ($laity_order_filters['type'] !== '') { $laity_where[] = 'type=?'; $laity_params[] = $laity_order_filters['type']; }
	if ($laity_order_filters['number'] !== '') { $laity_where[] = 'number=?'; $laity_params[] = $laity_order_filters['number']; }
	$laity_where_sql = $laity_where ? ' WHERE ' . implode(' AND ', $laity_where) : '';
	$laity_count_row = db_sql_find_one_prepared('SELECT COUNT(*) AS c FROM ' . VanityService::table('laity_vanity_orders') . $laity_where_sql, $laity_params);
	$laity_order_total = $laity_count_row ? intval($laity_count_row['c']) : 0;
	$laity_offset = ($laity_page - 1) * 30;
	$laity_list = db_sql_find_prepared('SELECT * FROM ' . VanityService::table('laity_vanity_orders') . $laity_where_sql .
		' ORDER BY id DESC LIMIT ' . intval($laity_offset) . ',30', $laity_params);
	$laity_orders = $laity_list ? $laity_list : array();
}

include _include(ADMIN_PATH . 'view/htm/header.inc.htm');
include _include(APP_PATH . 'plugin/laity_vanity/admin/view/htm/vanity_admin.htm');
include _include(ADMIN_PATH . 'view/htm/footer.inc.htm');
