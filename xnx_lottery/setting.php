<?php
!defined('DEBUG') AND exit('Access Denied');

// 仅管理员/超级版主
$gid != 1 && $gid != 2 AND message(-1, lang('xnx_lottery_login_required'));

$xnx_is_ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
    && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
if (!function_exists('xnx_lottery_admin_reply')) {
    function xnx_lottery_admin_reply($ok, $msg, $redirect_url, $is_ajax) {
        if ($is_ajax) {
            header('Content-Type: application/json; charset=utf-8');
            echo xn_json_encode(array('code' => $ok ? 0 : -1, 'message' => $msg));
            exit;
        }
        message($ok ? 0 : -1, $msg, $ok ? array('redirect_url' => $redirect_url) : array());
    }
}

if ($method == 'POST') {
    CsrfService::check();
    $lottery_action = param('lottery_action', '');
    $redirect_url = admin_plugin_setting_url('xnx_lottery');
  try {

    if ($lottery_action == 'save_settings') {
        $allow_groups = array();
        foreach ((array)param('allow_groups', array()) as $g) {
            if (intval($g) > 0) $allow_groups[] = intval($g);
        }
        $allow_forums = array();
        foreach ((array)param('allow_forums', array()) as $f) {
            if (intval($f) > 0) $allow_forums[] = intval($f);
        }
        $prize_credits_types = array();
        foreach ((array)param('prize_credits_types', array()) as $ct) {
            $ct = trim(strval($ct));
            if (in_array($ct, array('credits', 'golds', 'rmbs'), true)) $prize_credits_types[$ct] = $ct;
        }
        if (empty($prize_credits_types)) $prize_credits_types = array('credits');
        $prize_credits_min = max(0, intval(param('prize_credits_min', 1)));
        $winner_count_min = max(1, intval(param('winner_count_min', 1)));
        $ok = LotteryService::saveSettings(array(
            'enabled_thread' => intval(param('enabled_thread', 0)) ? 1 : 0,
            'allow_groups' => $allow_groups,
            'allow_forums' => $allow_forums,
            'notify_on_win' => intval(param('notify_on_win', 0)) ? 1 : 0,
            'prize_credits_types' => array_values($prize_credits_types),
            'prize_credits_min' => $prize_credits_min,
            'prize_credits_max' => max($prize_credits_min, intval(param('prize_credits_max', 1000))),
            'winner_count_min' => $winner_count_min,
            'winner_count_max' => max($winner_count_min, intval(param('winner_count_max', 100))),
        ));
        xnx_lottery_admin_reply($ok, lang($ok ? 'xnx_lottery_save_ok' : 'xnx_lottery_load_failed'),
            $redirect_url . '&tab=basic', $xnx_is_ajax);
    }

    if ($lottery_action == 'draw_activity') {
        $activity_id = intval(param('activity_id', 0));
        if ($activity_id <= 0) xnx_lottery_admin_reply(false, lang('xnx_lottery_invalid_param'), $redirect_url, $xnx_is_ajax);
        $result = LotteryService::drawThreadLottery($activity_id, $uid);
        $msg = !empty($result['ok']) ? lang('xnx_lottery_admin_activity_draw_ok')
            : (isset($result['message']) ? $result['message'] : lang('xnx_lottery_load_failed'));
        if (!empty($result['ok']) && !empty($result['grant_failed'])) {
            $msg = str_replace('{n}', intval($result['grant_failed']), lang('xnx_lottery_admin_grant_partial'));
        }
        if (isset($result['refund_ok']) && !$result['refund_ok']) {
            $msg = lang('xnx_lottery_admin_refund_failed');
        }
        xnx_lottery_admin_reply(!empty($result['ok']), $msg,
            $redirect_url . '&tab=thread', $xnx_is_ajax);
    }

    if ($lottery_action == 'force_end_activity') {
        $activity_id = intval(param('activity_id', 0));
        if ($activity_id <= 0) xnx_lottery_admin_reply(false, lang('xnx_lottery_invalid_param'), $redirect_url, $xnx_is_ajax);
        $result = LotteryService::forceEndActivity($activity_id);
        $msg = !empty($result['ok']) ? lang('xnx_lottery_admin_activity_end_ok')
            : (isset($result['message']) && $result['message'] !== '' ? $result['message']
                : lang('xnx_lottery_activity_already_ended'));
        if (!empty($result['ok']) && isset($result['refund_ok']) && !$result['refund_ok']) {
            $msg = lang('xnx_lottery_admin_refund_failed');
        }
        xnx_lottery_admin_reply(!empty($result['ok']), $msg,
            $redirect_url . '&tab=thread', $xnx_is_ajax);
    }

    if ($lottery_action == 'recover_activity') {
        $activity_id = intval(param('activity_id', 0));
        if ($activity_id <= 0) xnx_lottery_admin_reply(false, lang('xnx_lottery_invalid_param'), $redirect_url, $xnx_is_ajax);
        $result = LotteryService::recoverActivity($activity_id);
        xnx_lottery_admin_reply(!empty($result['ok']),
            isset($result['message']) ? $result['message'] : lang('xnx_lottery_load_failed'),
            $redirect_url . '&tab=thread', $xnx_is_ajax);
    }

    if ($lottery_action == 'regrant_winner') {
        $winner_id = intval(param('winner_id', 0));
        if ($winner_id <= 0) xnx_lottery_admin_reply(false, lang('xnx_lottery_invalid_param'), $redirect_url, $xnx_is_ajax);
        $result = LotteryService::regrantPrize($winner_id);
        xnx_lottery_admin_reply(!empty($result['ok']),
            !empty($result['ok']) ? lang('xnx_lottery_admin_winner_regrant_ok') : $result['message'],
            $redirect_url . '&tab=thread', $xnx_is_ajax);
    }

    if ($lottery_action == 'edit_grant_status') {
        $winner_id = intval(param('winner_id', 0));
        if ($winner_id <= 0) xnx_lottery_admin_reply(false, lang('xnx_lottery_invalid_param'), $redirect_url, $xnx_is_ajax);
        $result = LotteryService::editGrantStatus($winner_id, -1, $uid, param('grant_status_text', '', false));
        xnx_lottery_admin_reply(!empty($result['ok']), $result['message'],
            $redirect_url . '&tab=thread', $xnx_is_ajax);
    }

    if ($lottery_action == 'edit_activity') {
        $activity_id = intval(param('activity_id', 0));
        if ($activity_id <= 0) xnx_lottery_admin_reply(false, lang('xnx_lottery_invalid_param'), $redirect_url, $xnx_is_ajax);
        $draw_time_raw = trim(strval(param('edit_draw_time', '')));
        $result = LotteryService::editActivity($activity_id, array(
            'prize_type' => param('edit_prize_type', ''),
            'credits_type' => param('edit_credits_type', 'credits'),
            'amount' => intval(param('edit_amount', 0)),
            'name' => param('edit_name', '', false),
            'image' => param('edit_image', '', false),
            'winner_count' => intval(param('edit_winner_count', 1)),
            'draw_mode' => intval(param('edit_draw_mode', 0)),
            'draw_time' => $draw_time_raw !== '' ? intval(strtotime($draw_time_raw)) : 0,
            'allow_groups' => (array)param('edit_allow_groups', array()),
            'exclude_author' => intval(param('edit_exclude_author', 0)),
        ), $uid);
        xnx_lottery_admin_reply(!empty($result['ok']), $result['message'],
            $redirect_url . '&tab=thread', $xnx_is_ajax);
    }

    xnx_lottery_admin_reply(false, lang('xnx_lottery_invalid_param'), $redirect_url, $xnx_is_ajax);
  } catch (Throwable $e) {
    error_log('xnx_lottery admin post failed action=' . $lottery_action . ' ' . $e->getMessage());
    xnx_lottery_admin_reply(false, lang('xnx_lottery_load_failed'), $redirect_url, $xnx_is_ajax);
  }
}

// GET
$tab = param('tab', 'basic');
if (!in_array($tab, array('basic', 'thread'), true)) $tab = 'basic';
$settings = LotteryService::getSettings();
$credits_types = array(
    'credits' => LotteryService::getCreditsTypeLabel('credits'),
    'golds' => LotteryService::getCreditsTypeLabel('golds'),
    'rmbs' => LotteryService::getCreditsTypeLabel('rmbs'),
);
$prize_types = array(
    'credits' => lang('xnx_lottery_prize_type_credits'),
    'medal' => lang('xnx_lottery_prize_type_medal'),
    'custom' => lang('xnx_lottery_prize_type_custom'),
);

if ($tab === 'basic') {
    $groups = group_list_cache();
    $forumlist = forum_list_cache();
}

$admin_error = '';
if ($tab === 'thread') {
  try {
    $groups = group_list_cache();
    $thread_page = max(1, intval(param('thread_page', 1)));
    $thread_status_param = intval(param('thread_status', -1));
    $thread_status = ($thread_status_param >= 0 && $thread_status_param <= 2) ? $thread_status_param : -1;
    $thread_keyword = trim(strval(param('thread_keyword', '', false)));
    $r = LotteryService::getThreadActivities($thread_page, 20, $thread_status >= 0 ? $thread_status : null, $thread_keyword);
    $thread_activities = $r['list'];
    $thread_activities_total = $r['count'];
    if (!empty($thread_activities)) {
        foreach ($thread_activities as &$_ta) {
            $_u = user_read_cache(intval($_ta['uid']));
            $_ta['username'] = !empty($_u) ? (isset($_u['display_name']) && $_u['display_name'] !== '' ? $_u['display_name'] : $_u['username']) : '';
            $_t = thread_read_cache(intval($_ta['tid']));
            $_ta['thread_subject'] = !empty($_t) ? $_t['subject'] : '';
            $_prizes = json_decode($_ta['prizes'], true);
            $_prize = (is_array($_prizes) && !empty($_prizes) && is_array($_prizes[0])) ? $_prizes[0] : array('type' => 'custom');
            $_ta['prize'] = $_prize;
            $_ta['prize_name'] = LotteryService::formatPrizeName($_prize);
            $_ta['prize_image'] = LotteryService::sanitizePrizeImage(isset($_prize['image']) ? $_prize['image'] : '');
            $_ta['allow_groups_arr'] = json_decode($_ta['allow_groups'], true) ?: array();
        }
        unset($_ta);
    }
    $winner_page = max(1, intval(param('winner_page', 1)));
    $winner_filter_uid = intval(param('filter_uid', 0));
    $winner_filter_prize_type = param('filter_prize_type', '');
    if (!in_array($winner_filter_prize_type, array('', 'credits', 'medal', 'custom'), true)) $winner_filter_prize_type = '';
    // 两个子页分页互相保留对方筛选/页码，翻一页不丢另一子页状态
    $_winner_qs = ($winner_filter_uid > 0 ? '&filter_uid=' . $winner_filter_uid : '')
        . ($winner_filter_prize_type !== '' ? '&filter_prize_type=' . urlencode($winner_filter_prize_type) : '');
    $_thread_qs = ($thread_status >= 0 ? '&thread_status=' . $thread_status : '')
        . ($thread_keyword !== '' ? '&thread_keyword=' . urlencode($thread_keyword) : '');
    $qs = '&tab=thread' . $_thread_qs . $_winner_qs
        . ($winner_page > 1 ? '&winner_page=' . $winner_page : '') . '&thread_page={page}';
    $thread_pagination = pagination(url('plugin-setting-xnx_lottery') . $qs, $thread_activities_total, $thread_page, 20);

    $wr = LotteryService::getWinners($winner_page, 20, array(
        'uid' => $winner_filter_uid, 'prize_type' => $winner_filter_prize_type));
    $winners = $wr['list'];
    $winners_total = $wr['total'];
    if (!empty($winners)) {
        foreach ($winners as &$_w) {
            $_u = user_read_cache(intval($_w['uid']));
            $_w['username'] = !empty($_u) ? (isset($_u['display_name']) && $_u['display_name'] !== '' ? $_u['display_name'] : $_u['username']) : '';
            $_pd = json_decode($_w['prize_data'], true);
            if (!is_array($_pd)) $_pd = array();
            if (!isset($_pd['type'])) $_pd['type'] = $_w['prize_type'];
            $_w['prize_name'] = LotteryService::formatPrizeName($_pd);
            $_w['prize_image'] = LotteryService::sanitizePrizeImage(isset($_pd['image']) ? $_pd['image'] : '');
        }
        unset($_w);
    }
    $wqs = '&tab=thread' . $_thread_qs . $_winner_qs
        . ($thread_page > 1 ? '&thread_page=' . $thread_page : '') . '&winner_page={page}';
    $winner_pagination = pagination(url('plugin-setting-xnx_lottery') . $wqs, $winners_total, $winner_page, 20);
  } catch (Throwable $e) {
    error_log('xnx_lottery admin list failed: ' . $e->getMessage());
    $admin_error = lang('xnx_lottery_load_failed');
    if (!isset($thread_activities)) $thread_activities = array();
    if (!isset($thread_activities_total)) $thread_activities_total = 0;
    if (!isset($thread_pagination)) $thread_pagination = '';
    if (!isset($winners)) $winners = array();
    if (!isset($winners_total)) $winners_total = 0;
    if (!isset($winner_pagination)) $winner_pagination = '';
    if (!isset($thread_status)) $thread_status = -1;
    if (!isset($thread_keyword)) $thread_keyword = '';
    if (!isset($winner_filter_uid)) $winner_filter_uid = 0;
    if (!isset($winner_filter_prize_type)) $winner_filter_prize_type = '';
    if (!isset($groups)) $groups = array();
  }
}

$header['title'] = lang('xnx_lottery_name');
$header['mobile_title'] = lang('xnx_lottery_name');
include _include(APP_PATH . 'plugin/xnx_lottery/view/htm/setting.htm');
