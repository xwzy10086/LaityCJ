<?php
!defined('DEBUG') AND exit('Access Denied.');

$header['title'] = '靓号中心 - ' . $conf['sitename'];
$laity_settings = VanityService::settings();
if (empty($laity_settings['enabled']) && $gid != 1) {
	message(-1, '靓号中心已关闭');
}

// 竞拍实时轮询（只读 GET，返回公开字段：当前价/最高出价人/结束时间/状态）
if ($method == 'GET' && param('op', '') === 'auction_poll') {
	$laity_poll_ids = array_filter(array_map('intval', explode(',', param('ids', '', false))));
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	echo json_encode(array('ok' => true, 'data' => VanityAuctionService::poll($laity_poll_ids), 'server_time' => time()), JSON_UNESCAPED_UNICODE);
	exit;
}

// 到期竞拍/过期号码懒维护（另有 5 分钟 cron hook）
VanityService::processMaintenance(20);

$laity_tab = param('tab', 'shop');
if (!in_array($laity_tab, array('shop', 'draw', 'prize', 'auction', 'mine', 'rank', 'records'), true)) $laity_tab = 'shop';

// ---------- POST 操作（中央 CSRF 已校验，这里再显式校验一次） ----------
if ($method == 'POST') {
	CsrfService::check();
	if (empty($uid)) message(-1, '请先登录');
	// 路由层限频：同用户 60 秒最多 30 次写操作
	$laity_rate_key = 'laity_vanity_rate_' . intval($uid) . '_' . intval(isset($longip) ? $longip : 0);
	$laity_rate = function_exists('cache_get') ? cache_get($laity_rate_key) : null;
	if ($laity_rate !== null && $laity_rate !== false && intval($laity_rate) >= 30) {
		message(-1, '操作太频繁，请稍后再试');
	}
	if (function_exists('cache_set')) cache_set($laity_rate_key, intval($laity_rate) + 1, 60);

	$laity_op = param('op', '');
	$laity_ajax_data = array(); // 无刷新保存附加数据（实际保存值），非 AJAX 走原跳转
	$laity_idem = param('idem', '', false);
	$laity_result = array('ok' => false, 'message' => '未知操作');
	if ($laity_op === 'buy') {
		$laity_result = VanityService::buy($uid, param('number_id', 0), $laity_idem);
	} elseif ($laity_op === 'draw') {
		$laity_result = VanityDrawService::draw($uid, false, $laity_idem);
	} elseif ($laity_op === 'draw_multi') {
		$laity_result = VanityDrawService::draw($uid, true, $laity_idem);
	} elseif ($laity_op === 'prize_draw') {
		$laity_result = VanityDrawService::drawPrize($uid);
	} elseif ($laity_op === 'prize_extra_draw') {
		$laity_result = VanityDrawService::drawPrize($uid, true);
	} elseif ($laity_op === 'bid') {
		$laity_result = VanityAuctionService::bid($uid, param('auction_id', 0), param('amount', 0), $laity_idem);
	} elseif ($laity_op === 'auction_create_user') {
		$laity_result = VanityAuctionService::createUserAuction($uid, param('number_id', 0),
			param('start_price', 0), param('step', 0), param('buyout_price', 0), param('hours', 24));
	} elseif ($laity_op === 'auction_edit_user') {
		$laity_ends = param('ends_date', '');
		$laity_result = VanityAuctionService::editUserAuction($uid, param('auction_id', 0),
			param('start_price', 0), param('step', 0), param('buyout_price', 0),
			$laity_ends !== '' ? strtotime($laity_ends) : 0);
	} elseif ($laity_op === 'auction_cancel_user') {
		$laity_result = VanityAuctionService::cancelUserAuction($uid, param('auction_id', 0));
	} elseif ($laity_op === 'wear') {
		$laity_result = VanityService::wear($uid, param('number_id', 0));
	} elseif ($laity_op === 'recycle') {
		$laity_result = VanityService::recycle($uid, param('number_id', 0), $laity_idem);
	} elseif ($laity_op === 'renew') {
		$laity_result = VanityService::renew($uid, param('number_id', 0), $laity_idem);
	} elseif ($laity_op === 'transfer') {
		$laity_to = trim(param('to_user', ''));
		$laity_to_uid = 0;
		if (is_numeric($laity_to)) {
			$laity_to_uid = intval($laity_to);
		} elseif ($laity_to !== '' && function_exists('user_read_by_username')) {
			$laity_to_user = user_read_by_username($laity_to);
			$laity_to_uid = $laity_to_user ? intval($laity_to_user['uid']) : 0;
		}
		$laity_result = $laity_to_uid > 0
			? VanityService::transfer($uid, param('number_id', 0), $laity_to_uid, $laity_idem)
			: array('ok' => false, 'message' => '接收用户不存在');
	} elseif ($laity_op === 'rank_number') {
		$laity_result = VanityService::setRankNumber($uid, param('number_id', 0));
		if (!empty($laity_result['ok'])) $laity_ajax_data = array('values' => array('rank_number_id' => intval($laity_result['rank_number_id'])));
	} elseif ($laity_op === 'display_mode') {
		$laity_result = VanityService::setDisplayMode($uid, param('display_mode', 1));
		if (!empty($laity_result['ok'])) $laity_ajax_data = array('values' => array('display_mode' => intval($laity_result['display_mode'])));
	}
	if (isset($laity_result['auction'])) $laity_ajax_data['auction'] = $laity_result['auction'];
	// 无刷新操作附加数据：操作标识、最新余额、抽号结果（前端弹窗展示抽到什么号）
	$laity_ajax_data['op'] = $laity_op;
	$laity_ajax_data['balance'] = VanityService::balance($uid);
	$laity_ajax_data['credits_label'] = VanityService::creditsTypeLabel();
	if (!empty($laity_result['results']) && is_array($laity_result['results'])) {
		$laity_ajax_data['draw_results'] = array_map(function ($laity_r) {
			return array('id' => intval($laity_r['id']), 'number' => strval($laity_r['number']),
				'rarity' => intval($laity_r['rarity']), 'pattern_label' => strval($laity_r['pattern_label']));
		}, $laity_result['results']);
	}
	if (isset($laity_result['number'])) $laity_ajax_data['number'] = strval($laity_result['number']);
	if (isset($laity_result['won'])) {
		$laity_ajax_data['prize_won'] = !empty($laity_result['won']) ? 1 : 0;
		$laity_ajax_data['prize_number'] = isset($laity_result['number']) ? strval($laity_result['number']) : '';
		$laity_ajax_data['prize_number_id'] = isset($laity_result['number_id']) ? intval($laity_result['number_id']) : 0;
	}
	$laity_redirect_tab = $laity_tab;
	if (in_array($laity_op, array('buy', 'draw', 'draw_multi', 'wear', 'recycle', 'renew', 'transfer', 'display_mode', 'rank_number'), true) && !empty($laity_result['ok'])) {
		$laity_redirect_tab = 'mine';
	}
	if ($laity_op === 'prize_draw' || $laity_op === 'prize_extra_draw') $laity_redirect_tab = 'prize';
	if ($laity_op === 'bid' || ($laity_op === 'auction_create_user' && !empty($laity_result['ok']))) $laity_redirect_tab = 'auction';
	if ($laity_op === 'auction_cancel_user' || $laity_op === 'auction_edit_user' || ($laity_op === 'auction_create_user' && empty($laity_result['ok']))) $laity_redirect_tab = 'mine';
	message(!empty($laity_result['ok']) ? 0 : -1, $laity_result['message'], array_merge(array(
		'redirect_url' => url('laity_vanity', array('tab' => $laity_redirect_tab)),
	), $laity_ajax_data));
}

// ---------- GET 数据 ----------
$laity_page = max(1, param('page', 1));
$laity_balance = $uid ? VanityService::balance($uid) : 0;
$laity_credits_label = VanityService::creditsTypeLabel();
$laity_worn = $uid ? VanityService::wornNumber($uid) : null;
$laity_state = $uid ? VanityService::userState($uid) : array('pity_count' => 0, 'display_mode' => 1);
$laity_idem_new = function () { return bin2hex(random_bytes(16)); };

$laity_shop = array('list' => array(), 'total' => 0);
$laity_filters = array('keyword' => '', 'digits' => 0, 'rarity' => 0, 'pattern' => '', 'sort' => 'rarity_desc', 'min_price' => '', 'max_price' => '');
$laity_auctions = array('list' => array(), 'total' => 0);
$laity_mine = array();
$laity_my_auctions = array();
$laity_records = array('list' => array(), 'total' => 0);
$laity_rank = array();
$laity_my_rank = null;
$laity_search_result = null;
$laity_search_number = trim(param('search_number', ''));

if ($laity_tab === 'shop') {
	$laity_filters = array(
		'keyword' => preg_replace('/[^0-9]/', '', param('keyword', '')),
		'digits' => param('digits', 0),
		'rarity' => param('rarity', 0),
		'pattern' => param_word('pattern', 64),
		'sort' => param_word('sort', 32),
		'min_price' => param('min_price', ''),
		'max_price' => param('max_price', ''),
	);
	$laity_shop = VanityService::shopList($laity_filters, $laity_page, 24);
} elseif ($laity_tab === 'auction') {
	$laity_auctions = VanityAuctionService::listActive($laity_page, 20);
	foreach ($laity_auctions['list'] as &$laity_auction_row) {
		$laity_auction_row['history'] = VanityAuctionService::bidHistory(intval($laity_auction_row['id']), 5);
	}
	unset($laity_auction_row);
} elseif ($laity_tab === 'mine') {
	if (empty($uid)) user_login_check();
	$laity_mine = VanityService::mineList($uid);
	$laity_my_auctions = VanityAuctionService::myAuctions($uid);
} elseif ($laity_tab === 'records') {
	if (empty($uid)) user_login_check();
	$laity_record_per = param('per', 20);
	$laity_record_per = in_array(intval($laity_record_per), array(10, 20, 50), true) ? intval($laity_record_per) : 20;
	$laity_records = VanityService::records($uid, $laity_page, $laity_record_per, array(
		'cat' => param_word('cat', 16), 'range' => param_word('range', 8)));
} elseif ($laity_tab === 'rank') {
	$laity_rank_rarity = max(0, min(5, param('rarity', 0)));
	$laity_rank = VanityService::rankList($laity_rank_rarity, 50);
	$laity_my_rank = $uid ? VanityService::myRank($uid, $laity_rank_rarity) : null;
}
if ($laity_search_number !== '') {
	$laity_search_result = VanityService::searchWorn($laity_search_number);
}
$laity_probabilities = VanityDrawService::probabilities();
$laity_pool = VanityDrawService::poolCounts();
$laity_draw_today = $uid ? VanityDrawService::todayCount($uid) : 0;
$laity_prize = $laity_tab === 'prize' ? VanityDrawService::prizeState($uid) : null;
$laity_draw_ticker = (in_array($laity_tab, array('draw', 'prize'), true) && !empty($laity_settings['draw_ticker_enabled']))
	? VanityDrawService::recentDraws(isset($laity_settings['draw_ticker_count']) ? $laity_settings['draw_ticker_count'] : 20) : array();
// 大奖抽奖人员（本轮分页）+ 历届中奖人；prize_page 独立于商城 page，避免互相串页
$laity_prize_people = array('list' => array(), 'total' => 0, 'page' => 1, 'per_page' => 24);
$laity_prize_past_winners = array();
if (!empty($laity_prize)) {
	$laity_prize_people = VanityDrawService::prizeParticipants(intval($laity_prize['round']), max(1, param('prize_page', 1)), 24, $uid);
	$laity_prize_past_winners = VanityDrawService::prizePastWinners(intval($laity_prize['round']), 10, $uid);
}

if ($laity_tab === 'mine' || $laity_tab === 'records') {
	include _include(APP_PATH . 'plugin/laity_vanity/view/htm/vanity_mine.htm');
} else {
	include _include(APP_PATH . 'plugin/laity_vanity/view/htm/vanity.htm');
}
