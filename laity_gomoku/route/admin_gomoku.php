<?php
!defined('DEBUG') AND exit('Access Denied.');
// 五子棋后台：setting.php 嵌入式与 laity_gomoku_admin 独立入口共用本文件
$gid != 1 && $gid != 2 AND message(-1, lang('user_group_insufficient_privilege'));

$laity_admin_tab = param('tab', 'dashboard');
if (!in_array($laity_admin_tab, array('dashboard', 'settings', 'users', 'games', 'logs'), true)) {
	$laity_admin_tab = 'dashboard';
}
$laity_is_setting = (param(0, '') === 'plugin');
$laity_admin_base = $laity_is_setting ? 'plugin-setting-laity_gomoku' : 'laity_gomoku_admin';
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
		$laity_int_fields = array('enabled',
			'guest_trial', 'undo_limit', 'stale_hours',
			'score_win', 'score_lose', 'score_draw',
			'rank_winrate_min_games', 'reward_enabled',
			'bet_enabled', 'bet_min', 'bet_max', 'bet_default',
			'bet_multiplier',
			'bet_daily_net_profit_max', 'bet_reward_stack',
			'reward_amount',
			'reward_daily_max_amount', 'reward_daily_max_count', 'discover_rank');
		$laity_new = array();
		foreach ($laity_int_fields as $laity_field) {
			$laity_new[$laity_field] = intval(param($laity_field, 0));
		}
		foreach (array('enabled', 'guest_trial', 'reward_enabled', 'bet_enabled', 'bet_reward_stack') as $laity_sw) {
			$laity_new[$laity_sw] = $laity_new[$laity_sw] ? 1 : 0;
		}
		$laity_new['undo_limit'] = max(-1, min(100, $laity_new['undo_limit']));
		$laity_new['stale_hours'] = max(0, min(8760, $laity_new['stale_hours']));
		foreach (array('score_win', 'score_lose', 'score_draw',
			'reward_amount', 'reward_daily_max_amount', 'reward_daily_max_count') as $laity_nf) {
			$laity_new[$laity_nf] = max(0, min(1000000, $laity_new[$laity_nf]));
		}
		$laity_new['rank_winrate_min_games'] = max(0, min(10000, $laity_new['rank_winrate_min_games']));
		$laity_new['bet_min'] = max(1, min(1000000, $laity_new['bet_min']));
		$laity_new['bet_max'] = max($laity_new['bet_min'], min(10000000, $laity_new['bet_max']));
		$laity_new['bet_default'] = max($laity_new['bet_min'], min($laity_new['bet_max'], $laity_new['bet_default']));
		foreach (array('bet_multiplier') as $laity_mk) {
			$laity_new[$laity_mk] = max(100, min(1000, $laity_new[$laity_mk]));
		}
		$laity_new['bet_daily_net_profit_max'] = max(0, min(10000000, $laity_new['bet_daily_net_profit_max']));
		$laity_new['credits_type'] = param_word('credits_type', 16);
		$laity_new['allowed_gids'] = preg_replace('/[^0-9,]/', '', param('allowed_gids', ''));
		$laity_new['discover_name'] = trim(param('discover_name', '五子棋'));
		if ($laity_new['discover_name'] === '') $laity_new['discover_name'] = '五子棋';
		$laity_new['discover_icon'] = GomokuService::normalizeDiscoverIcon(param('discover_icon', 'ti-layout-grid'));
		GomokuService::saveSettings($laity_new);
		GomokuService::log(0, $uid, 'admin_save_settings');
		$laity_result = array('ok' => true, 'message' => '设置已保存');
		$laity_saved = GomokuService::settings(true);
		$laity_values = array();
		foreach ($laity_int_fields as $laity_field) $laity_values[$laity_field] = intval($laity_saved[$laity_field]);
		$laity_values['credits_type'] = $laity_saved['credits_type'];
		$laity_values['allowed_gids'] = $laity_saved['allowed_gids'];
		$laity_values['discover_name'] = $laity_saved['discover_name'];
		$laity_values['discover_icon'] = $laity_saved['discover_icon'];
		$laity_ajax_data = array('values' => $laity_values, 'discover_icon' => $laity_saved['discover_icon']);
		$laity_redirect = 'settings';
	} elseif ($laity_op === 'reset_stats') {
		$laity_result = GomokuService::adminResetStats(param('target_uid', 0), $uid);
		$laity_redirect = 'users';
	} elseif ($laity_op === 'ban_rank') {
		$laity_result = GomokuService::adminBanRank(param('target_uid', 0), true, $uid);
		$laity_redirect = 'users';
	} elseif ($laity_op === 'unban_rank') {
		$laity_result = GomokuService::adminBanRank(param('target_uid', 0), false, $uid);
		$laity_redirect = 'users';
	} elseif ($laity_op === 'void_game') {
		$laity_result = GomokuService::adminVoidGame(param('game_id', 0), $uid, false);
		$laity_redirect = 'games';
	} elseif ($laity_op === 'delete_game') {
		$laity_result = GomokuService::adminVoidGame(param('game_id', 0), $uid, true);
		$laity_redirect = 'games';
	} elseif ($laity_op === 'retry_rewards') {
		$laity_result = GomokuService::retryRewards($uid);
		$laity_redirect = 'dashboard';
	} elseif ($laity_op === 'maintenance') {
		GomokuService::processStale(0);
		$laity_result = array('ok' => true, 'message' => '维护完成：超时未完成对局已作废');
		$laity_redirect = 'dashboard';
	}
	$laity_ajax_data['op'] = $laity_op;
	message(!empty($laity_result['ok']) ? 0 : -1, $laity_result['message'], array_merge(array(
		'redirect_url' => $laity_admin_url($laity_redirect),
	), $laity_ajax_data));
}

// ---------- GET 数据 ----------
$laity_page = max(1, param('page', 1));
$laity_settings = GomokuService::settings();
$laity_stats = array();
$laity_users = array('list' => array(), 'total' => 0);
$laity_user_keyword = trim(param('user_keyword', ''));
$laity_games = array('list' => array(), 'total' => 0);
$laity_game_filters = array('uid' => param('game_uid', 0),
	'result' => param('game_result', ''), 'difficulty' => param('game_difficulty', 0));
$laity_logs = array('list' => array(), 'total' => 0);
$laity_log_filters = array('uid' => param('log_uid', 0), 'action' => param_word('log_action', 64));

if ($laity_admin_tab === 'dashboard') {
	GomokuService::processStale(0);
	$laity_stats = GomokuService::adminStats();
} elseif ($laity_admin_tab === 'users') {
	$laity_users = GomokuService::adminUsers($laity_user_keyword, $laity_page, 20);
} elseif ($laity_admin_tab === 'games') {
	$laity_games = GomokuService::adminGames($laity_game_filters, $laity_page, 20);
} elseif ($laity_admin_tab === 'logs') {
	$laity_logs = GomokuService::adminLogs($laity_log_filters, $laity_page, 30);
}

// 必须包裹核心后台 header/footer：Bootstrap、后台框架与插件 CSS/JS hook 都在其中，
// 漏掉会只输出裸 HTML（v1.0.0 后台无 UI 的根因，与 laity_vanity 后台一致）
include _include(ADMIN_PATH . 'view/htm/header.inc.htm');
include _include(APP_PATH . 'plugin/laity_gomoku/admin/view/htm/gomoku_admin.htm');
include _include(ADMIN_PATH . 'view/htm/footer.inc.htm');
