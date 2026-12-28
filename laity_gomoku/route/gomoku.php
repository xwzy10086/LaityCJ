<?php
!defined('DEBUG') AND exit('Access Denied.');

$header['title'] = '五子棋 - ' . $conf['sitename'];
$laity_settings = GomokuService::settings();
if (empty($laity_settings['enabled']) && $gid != 1) {
	message(-1, '五子棋已关闭');
}

$laity_tab = param('tab', 'play');
if (!in_array($laity_tab, array('play', 'rank', 'records'), true)) $laity_tab = 'play';

// ---------- POST 操作（全部无刷新 AJAX，中央 CSRF 已校验，这里再显式校验） ----------
if ($method == 'POST') {
	CsrfService::check();
	$laity_op = param('op', '');
	// 游客试玩：不落库、不计战绩
	if ($laity_op === 'guest_move' || $laity_op === 'guest_start') {
		if (!empty($uid)) message(-1, '已登录请直接开始正式对局');
		$laity_moves_in = param('moves', '', false);
		if (is_string($laity_moves_in)) $laity_moves_in = json_decode($laity_moves_in, true);
		$laity_result = GomokuService::guestMove($laity_moves_in, param('difficulty', 2), param('player_color', 1));
		message(!empty($laity_result['ok']) ? 0 : -1, $laity_result['message'], array(
			'game' => isset($laity_result['game']) ? $laity_result['game'] : null,
			'ai_move' => isset($laity_result['ai_move']) ? $laity_result['ai_move'] : null,
			'op' => $laity_op,
		));
	}
	if (empty($uid)) message(-1, '请先登录');
	// 路由层限频：同用户 60 秒最多 120 次写操作（落子频繁，放宽于普通插件）
	$laity_rate_key = 'laity_gomoku_rate_' . intval($uid) . '_' . intval(isset($longip) ? $longip : 0);
	$laity_rate = function_exists('cache_get') ? cache_get($laity_rate_key) : null;
	if ($laity_rate !== null && $laity_rate !== false && intval($laity_rate) >= 120) {
		message(-1, '操作太频繁，请稍后再试');
	}
	if (function_exists('cache_set')) cache_set($laity_rate_key, intval($laity_rate) + 1, 60);

	$laity_result = array('ok' => false, 'message' => '未知操作');
	if ($laity_op === 'start') {
		$laity_result = GomokuService::startGame($uid, param('difficulty', 2), param('player_color', 1),
			param('abandon_current', 0) ? true : false, param('bet_amount', 0), param_word('bet_request_id', 64));
	} elseif ($laity_op === 'move') {
		$laity_result = GomokuService::move($uid, param('game_id', 0), param('x', -1), param('y', -1), param('seq', -1));
	} elseif ($laity_op === 'undo') {
		$laity_result = GomokuService::undo($uid, param('game_id', 0));
	} elseif ($laity_op === 'resign') {
		$laity_result = GomokuService::resign($uid, param('game_id', 0));
	} elseif ($laity_op === 'abandon') {
		$laity_result = GomokuService::abandon($uid, param('game_id', 0));
	}
	$laity_extra = array('op' => $laity_op,
		'game' => isset($laity_result['game']) ? $laity_result['game'] : null,
		'ai_move' => isset($laity_result['ai_move']) ? $laity_result['ai_move'] : null,
		'finished' => !empty($laity_result['finished']),
		'balance' => GomokuService::balance($uid),
		'credits_label' => GomokuService::creditsTypeLabel(),
		'redirect_url' => url('laity_gomoku', array('tab' => 'play')),
	);
	if (isset($laity_result['stats'])) $laity_extra['stats'] = $laity_result['stats'];
	message(!empty($laity_result['ok']) ? 0 : -1, $laity_result['message'], $laity_extra);
}

// ---------- GET 数据 ----------
$laity_page = max(1, param('page', 1));
$laity_balance = $uid ? GomokuService::balance($uid) : 0;
$laity_today_net = $uid ? GomokuService::todayNetProfit($uid) : 0;
$laity_money_total = $uid ? GomokuService::totalMoneySummary($uid)
	: array('profit' => 0, 'loss' => 0);
$laity_my_name = !empty($uid) && isset($user['display_name']) && $user['display_name'] !== '' ? $user['display_name'] : '我';
$laity_credits_label = GomokuService::creditsTypeLabel();
$laity_stats = $uid ? GomokuService::userStats($uid) : null;
$laity_current = null;
$laity_rank = null;
$laity_rank_type = param_word('rank_type', 16);
$laity_rank_period = param_word('rank_period', 16);
$laity_records = array('list' => array(), 'total' => 0);

if ($laity_tab === 'play') {
	if ($uid) {
		$laity_game = GomokuService::currentGame($uid);
		$laity_current = $laity_game ? GomokuService::gameState($laity_game) : null;
	}
} elseif ($laity_tab === 'rank') {
	$laity_rank = GomokuService::rankList($laity_rank_type, $laity_rank_period, $uid, 50);
} elseif ($laity_tab === 'records') {
	if (empty($uid)) user_login_check();
	$laity_records = GomokuService::myRecords($uid, $laity_page, 20);
}

include _include(APP_PATH . 'plugin/laity_gomoku/view/htm/gomoku.htm');
