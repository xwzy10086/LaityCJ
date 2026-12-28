<?php
!defined('DEBUG') AND exit('Access Denied.');
// 礼物打赏后台：setting.php 嵌入式与 laity_gift_admin 独立入口共用本文件
$gid != 1 && $gid != 2 AND message(-1, lang('user_group_insufficient_privilege'));

$laity_admin_tab = param('tab', 'dashboard');
if (!in_array($laity_admin_tab, array('dashboard', 'gifts', 'orders', 'settings', 'logs'), true)) {
	$laity_admin_tab = 'dashboard';
}
$laity_is_setting = (param(0, '') === 'plugin');
$laity_admin_base = $laity_is_setting ? 'plugin-setting-laity_gift' : 'laity_gift_admin';
$laity_admin_url = function ($tab, $extra = array()) use ($laity_admin_base) {
	return url($laity_admin_base, array_merge(array('tab' => $tab), $extra));
};

if ($method == 'POST') {
	CsrfService::check();
	$laity_op = param('op', '');
	$laity_result = array('ok' => false, 'message' => '未知操作');
	$laity_redirect = $laity_admin_tab;
	$laity_ajax_data = array();

	if ($laity_op === 'save_settings') {
		$laity_int_fields = array('enabled', 'receiver_percent', 'effect_enabled',
			'wall_thread',
			'max_qty', 'daily_max_amount', 'daily_max_count', 'message_max', 'discover_rank');
		$laity_new = array();
		foreach ($laity_int_fields as $laity_field) {
			$laity_new[$laity_field] = intval(param($laity_field, 0));
		}
		foreach (array('enabled', 'effect_enabled', 'wall_thread') as $laity_sw) {
			$laity_new[$laity_sw] = $laity_new[$laity_sw] ? 1 : 0;
		}
		$laity_new['receiver_percent'] = max(0, min(100, $laity_new['receiver_percent']));
		$laity_new['max_qty'] = max(1, min(99999, $laity_new['max_qty']));
		$laity_new['daily_max_amount'] = max(0, $laity_new['daily_max_amount']);
		$laity_new['daily_max_count'] = max(0, $laity_new['daily_max_count']);
		$laity_new['message_max'] = max(0, min(200, $laity_new['message_max']));
		$laity_new['fee_type'] = param_word('fee_type', 16);
		if (!in_array($laity_new['fee_type'], array('credits', 'golds', 'rmbs'), true)) {
			$laity_new['fee_type'] = 'golds';
		}
		$laity_new['allowed_gids'] = preg_replace('/[^0-9,]/', '', param('allowed_gids', ''));
		$laity_new['discover_name'] = trim(param('discover_name', '礼物打赏'));
		if ($laity_new['discover_name'] === '') $laity_new['discover_name'] = '礼物打赏';
		$laity_new['discover_icon'] = GiftService::normalizeIcon(param('discover_icon', 'ti-gift'));
		GiftService::saveSettings($laity_new);
		GiftService::log(0, $uid, 'admin_save_settings');
		$laity_result = array('ok' => true, 'message' => '设置已保存');
		$laity_saved = GiftService::settings(true);
		$laity_values = array();
		foreach ($laity_int_fields as $laity_field) $laity_values[$laity_field] = intval($laity_saved[$laity_field]);
		$laity_values['fee_type'] = $laity_saved['fee_type'];
		$laity_values['allowed_gids'] = $laity_saved['allowed_gids'];
		$laity_values['discover_name'] = $laity_saved['discover_name'];
		$laity_values['discover_icon'] = $laity_saved['discover_icon'];
		$laity_ajax_data = array('values' => $laity_values, 'discover_icon' => $laity_saved['discover_icon']);
		$laity_redirect = 'settings';
	} elseif ($laity_op === 'save_gift') {
		$laity_result = GiftService::saveGift(param('gift_id', 0), param('name', ''),
			param('icon', ''), param('effect', 'flower'), param('price', 0),
			param('enabled', 0), param('sort', 0), $uid);
		$laity_redirect = 'gifts';
	} elseif ($laity_op === 'delete_gift') {
		$laity_result = GiftService::deleteGift(param('gift_id', 0), $uid);
		$laity_redirect = 'gifts';
	} elseif ($laity_op === 'retry_payout') {
		$laity_result = GiftService::retryPayout(param('order_id', 0), $uid);
		$laity_redirect = 'orders';
	}
	$laity_ajax_data['op'] = $laity_op;
	message(!empty($laity_result['ok']) ? 0 : -1, $laity_result['message'], array_merge(array(
		'redirect_url' => $laity_admin_url($laity_redirect),
	), $laity_ajax_data));
}

// ---------- GET 数据 ----------
$laity_page = max(1, param('page', 1));
$laity_settings = GiftService::settings();
$laity_fee_label = GiftService::feeLabel();
$laity_stats = array();
$laity_gifts_all = GiftService::gifts(false);
$laity_orders = array('list' => array(), 'total' => 0);
$laity_order_status = param('order_status', '');
if ($laity_order_status !== '' && !in_array($laity_order_status, array('0', '1', '2', '3'), true)) $laity_order_status = '';
$laity_order_keyword = trim(param('order_keyword', ''));
$laity_logs = array('list' => array(), 'total' => 0);
$laity_log_filters = array('uid' => param('log_uid', 0), 'action' => param_word('log_action', 64));

if ($laity_admin_tab === 'dashboard') {
	$laity_stats = GiftService::adminStats();
} elseif ($laity_admin_tab === 'orders') {
	$laity_orders = GiftService::adminOrders($laity_order_status, $laity_order_keyword, $laity_page, 20);
} elseif ($laity_admin_tab === 'logs') {
	$laity_logs = GiftService::adminLogs($laity_log_filters, $laity_page, 30);
}

// 必须包裹核心后台 header/footer：Bootstrap、后台框架与插件 CSS/JS hook 都在其中
include _include(ADMIN_PATH . 'view/htm/header.inc.htm');
include _include(APP_PATH . 'plugin/laity_gift/admin/view/htm/gift_admin.htm');
include _include(ADMIN_PATH . 'view/htm/footer.inc.htm');
