<?php
!defined('DEBUG') AND exit('Access Denied.');

$header['title'] = '礼物打赏 - ' . $conf['sitename'];
$laity_settings = GiftService::settings();
if (empty($laity_settings['enabled']) && $gid != 1) {
	message(-1, '礼物打赏已关闭');
}

// 礼物中心搜索收礼人（用户名/昵称模糊或 UID 精确）
if (param('op', '') === 'search_users') {
	if (empty($uid)) message(-1, '请先登录');
	$laity_q = trim(strval(param('q', '')));
	// 空关键词返回最近收礼人，前端聚焦输入框即可快捷点选
	message(0, 'ok', array('users' => $laity_q === ''
		? GiftService::recentRecipients($uid)
		: GiftService::searchUsers($laity_q, $uid),
		'recent' => $laity_q === '' ? 1 : 0));
}

// ---------- POST 送礼（无刷新 AJAX，显式 CSRF） ----------
if ($method == 'POST') {
	CsrfService::check();
	if (empty($uid)) message(-1, '请先登录');
	$laity_rate_key = 'laity_gift_rate_' . intval($uid) . '_' . intval(isset($longip) ? $longip : 0);
	$laity_rate = function_exists('cache_get') ? cache_get($laity_rate_key) : null;
	if ($laity_rate !== null && $laity_rate !== false && intval($laity_rate) >= 30) {
		message(-1, '操作太频繁，请稍后再试');
	}
	if (function_exists('cache_set')) cache_set($laity_rate_key, intval($laity_rate) + 1, 60);

	$laity_op = param('op', '');
	if ($laity_op !== 'send') message(-1, '未知操作');
	// v1.0.9 起只能在礼物中心送礼：来源标记必填，帖子关联一律清零
	if (param('source', '') !== 'center') message(-1, '请到礼物中心送礼');
	$laity_result = GiftService::send($uid, $gid, param('receiver_uid', 0), param('gift_id', 0),
		param('qty', 1), param('message', ''), 0, 0,
		param('idem_key', ''));
	$laity_data = $laity_result;
	unset($laity_data['ok'], $laity_data['message']);
	message(!empty($laity_result['ok']) ? 0 : -1, $laity_result['message'], $laity_data);
}

// ---------- GET 礼物中心 ----------
$laity_tab = param('tab', 'send');
if (!in_array($laity_tab, array('send', 'rank', 'mine', 'wall'), true)) $laity_tab = 'send';
$laity_rank_type = param('rank_type', 'sender');
if (!in_array($laity_rank_type, array('sender', 'receiver'), true)) $laity_rank_type = 'sender';
$laity_range = param('range', 'all');
if (!in_array($laity_range, array('all', 'week'), true)) $laity_range = 'all';
$laity_dir = param('dir', 'sent');
if (!in_array($laity_dir, array('sent', 'received'), true)) $laity_dir = 'sent';
$laity_page = max(1, param('page', 1));
$laity_gifts = GiftService::gifts(true);
$laity_recent = ($laity_tab === 'send' && !empty($uid)) ? GiftService::recentRecipients($uid) : array();
$laity_fee_label = GiftService::feeLabel();
$laity_balance = !empty($uid) ? GiftService::balance($uid) : 0;
$laity_csrf = !empty($uid) ? CsrfService::generate() : '';
$laity_ranking = array();
$laity_my_orders = array('list' => array(), 'total' => 0);
$laity_my_stats = array('sent_amount' => 0, 'sent_qty' => 0, 'received_amount' => 0, 'received_qty' => 0);
$laity_wall = array('summary' => array(), 'recent' => array(), 'total_qty' => 0, 'total_amount' => 0);

if ($laity_tab === 'rank') {
	$laity_ranking = GiftService::ranking($laity_rank_type, $laity_range, 50);
} elseif ($laity_tab === 'mine') {
	if (empty($uid)) user_login_check();
	$laity_my_orders = GiftService::myOrders($uid, $laity_dir, $laity_page, 20);
	$laity_my_stats = GiftService::myStats($uid);
} elseif ($laity_tab === 'wall') {
	if (empty($uid)) user_login_check();
	$laity_wall = GiftService::wallData('receiver_uid', $uid, 20);
	$laity_my_stats = GiftService::myStats($uid);
}

include _include(APP_PATH . 'plugin/laity_gift/view/htm/gift.htm');
