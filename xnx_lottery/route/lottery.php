<?php
/*
    xnx_lottery 前台路由
      lottery-drawthread  POST 手动开奖（楼主/管理员），返回卡片片段
      lottery-refreshcard GET  刷新卡片片段（到时自动开奖）
      lottery-cardstatus  GET  实时状态 JSON（倒计时/参与人数/状态，到时自动开奖）
      lottery-uploadimage POST 奖品图片上传，返回 JSON
*/
!defined('DEBUG') AND exit('Access Denied');

$action = param(1, '');
if ($method == 'POST') {
    CsrfService::check();
}

// 渲染卡片片段（drawthread/refreshcard 共用）
if (!function_exists('xnx_lottery_render_card')) {
    function xnx_lottery_render_card($tid) {
        global $uid, $gid;
        $lottery_activity = LotteryService::getActivityByTid($tid);
        if (empty($lottery_activity)) {
            echo '<div id="lottery-card-' . intval($tid) . '" class="alert alert-danger mb-0"><i class="ti ti-alert-circle me-1"></i>' . esc_html(lang('xnx_lottery_activity_not_found')) . '</div>';
            return;
        }
        LotteryService::maybeAutoDraw($lottery_activity);
        $lottery_activity = LotteryService::getActivityByTid($tid);
        $_lt_aid = intval($lottery_activity['id']);
        $_lt_status = intval($lottery_activity['status']);
        $lottery_prizes = json_decode($lottery_activity['prizes'], true);
        if (!is_array($lottery_prizes)) $lottery_prizes = array();
        $lottery_winners = $_lt_status !== 0 ? LotteryService::getActivityWinners($_lt_aid) : array();
        $lottery_is_participant = false;
        if (!empty($uid)) {
            $lottery_is_participant = !empty(db_find_one('xnx_lottery_participant', array(
                'activity_id' => $_lt_aid, 'uid' => intval($uid))));
        }
        $lottery_can_draw = (!empty($uid) && (intval($uid) === intval($lottery_activity['uid']) || intval($gid) === 1 || intval($gid) === 2));
        $lottery_can_join = true;
        $_lt_allow_groups = json_decode($lottery_activity['allow_groups'], true);
        if (is_array($_lt_allow_groups) && !empty($_lt_allow_groups)) {
            $lottery_can_join = in_array(intval($gid), array_map('intval', $_lt_allow_groups), true);
        }
        if (intval($gid) === 6 || intval($gid) === 7) $lottery_can_join = false;
        $lottery_participant_avatars = array();
        if (intval($lottery_activity['participants_count']) > 0) {
            $_rows = db_find('xnx_lottery_participant', array('activity_id' => $_lt_aid), array('id' => -1), 1, 5, 'uid');
            if (!empty($_rows)) foreach ($_rows as $_r) {
                $_u = user_read_cache(intval($_r['uid']));
                if (empty($_u)) continue;
                $lottery_participant_avatars[] = array(
                    'uid' => intval($_r['uid']),
                    'username' => !empty($_u['display_name']) ? $_u['display_name'] : $_u['username'],
                    'avatar_url' => !empty($_u['avatar_url']) ? $_u['avatar_url'] : '',
                    'user_url' => user_url(intval($_r['uid'])),
                );
            }
        }
        include _include(APP_PATH . 'plugin/xnx_lottery/view/htm/lottery_card.htm');
    }
    // 帖子可读校验：私密版块的卡片/状态不外泄
    function xnx_lottery_thread_readable($tid) {
        global $gid;
        if (!function_exists('thread_read_cache')) return true;
        $thread = thread_read_cache(intval($tid));
        if (empty($thread)) return false;
        if (isset($thread['is_deleted']) && intval($thread['is_deleted']) === 1) return false;
        if (function_exists('forum_access_user')) {
            return forum_access_user(intval($thread['fid']), intval($gid), 'allowread');
        }
        return true;
    }
}

if ($action == 'drawthread') {
    $tid = intval(param('tid', 0));
    if (empty($uid)) {
        echo '<div id="lottery-card-' . $tid . '" class="alert alert-warning mb-0"><i class="ti ti-alert-circle me-1"></i>' . esc_html(lang('xnx_lottery_login_required')) . '</div>';
        exit;
    }
    if ($tid <= 0 || !xnx_lottery_thread_readable($tid)) {
        echo '<div id="lottery-card-' . $tid . '" class="alert alert-danger mb-0"><i class="ti ti-alert-circle me-1"></i>' . esc_html(lang('xnx_lottery_invalid_param')) . '</div>';
        exit;
    }
    $activity = LotteryService::getActivityByTid($tid);
    if (empty($activity)) {
        echo '<div id="lottery-card-' . $tid . '" class="alert alert-danger mb-0"><i class="ti ti-alert-circle me-1"></i>' . esc_html(lang('xnx_lottery_activity_not_found')) . '</div>';
        exit;
    }
    if (intval($uid) !== intval($activity['uid']) && intval($gid) !== 1 && intval($gid) !== 2) {
        echo '<div id="lottery-card-' . $tid . '" class="alert alert-danger mb-0"><i class="ti ti-alert-circle me-1"></i>' . esc_html(lang('xnx_lottery_no_draw_permission')) . '</div>';
        exit;
    }
    $result = LotteryService::drawThreadLottery(intval($activity['id']), $uid);
    if (empty($result['ok'])) {
        // 已被自动开奖等情况直接回最新卡片，不把卡片换成报错
        xnx_lottery_render_card($tid);
        exit;
    }
    xnx_lottery_render_card($tid);
    exit;

} elseif ($action == 'refreshcard') {
    $tid = intval(param('tid', 0));
    if ($tid <= 0 || !xnx_lottery_thread_readable($tid)) exit('');
    if (empty(LotteryService::getActivityByTid($tid))) exit('');
    xnx_lottery_render_card($tid);
    exit;

} elseif ($action == 'cardstatus') {
    // 实时轮询：只回状态数字；到开奖时间由服务端自动开奖，前端再拉卡片
    header('Content-Type: application/json; charset=utf-8');
    $tid = intval(param('tid', 0));
    if ($tid <= 0 || !xnx_lottery_thread_readable($tid)) {
        echo xn_json_encode(array('code' => -1));
        exit;
    }
    $activity = LotteryService::getActivityByTid($tid);
    if (empty($activity)) {
        echo xn_json_encode(array('code' => -1));
        exit;
    }
    $just_drawn = LotteryService::maybeAutoDraw($activity);
    if ($just_drawn) $activity = LotteryService::getActivityByTid($tid);
    $is_participant = false;
    if (!empty($uid)) {
        $is_participant = !empty(db_find_one('xnx_lottery_participant', array(
            'activity_id' => intval($activity['id']), 'uid' => intval($uid))));
    }
    echo xn_json_encode(array(
        'code' => 0,
        'status' => intval($activity['status']),
        'draw_mode' => intval($activity['draw_mode']),
        'draw_time' => intval($activity['draw_time']),
        'server_time' => time(),
        'participants_count' => intval($activity['participants_count']),
        'is_participant' => $is_participant ? 1 : 0,
    ));
    exit;

} elseif ($action == 'uploadimage') {
    // 奖品图片上传：登录 + 有发起权限 + 真实图片校验，存本站 upload/xnx_lottery/
    if (empty($uid)) message(-1, lang('xnx_lottery_login_required'));
    $is_admin = intval($gid) === 1 || intval($gid) === 2; // 后台编辑抽奖时也可上传奖品图
    if (!$is_admin && !LotteryService::isThreadLotteryEnabled()) message(-1, lang('xnx_lottery_invalid_param'));
    $settings = LotteryService::getSettings();
    $allow_groups = isset($settings['allow_groups']) && is_array($settings['allow_groups']) ? $settings['allow_groups'] : array();
    if (!$is_admin && !empty($allow_groups) && !in_array(intval($gid), array_map('intval', $allow_groups), true)) {
        message(-1, lang('xnx_lottery_group_not_allowed'));
    }
    if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        message(-1, lang('xnx_lottery_upload_fail'));
    }
    $file = $_FILES['file'];
    if (intval($file['size']) <= 0 || intval($file['size']) > 5 * 1024 * 1024) {
        message(-1, lang('xnx_lottery_upload_too_large'));
    }
    $info = @getimagesize($file['tmp_name']);
    $ext_map = array(IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp');
    if (!$info || !isset($ext_map[$info[2]])) {
        message(-1, lang('xnx_lottery_upload_not_image'));
    }
    global $conf;
    $dir = $conf['upload_path'] . 'xnx_lottery/';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext_map[$info[2]];
    if (!move_uploaded_file($file['tmp_name'], $dir . $name)) {
        message(-1, lang('xnx_lottery_upload_fail'));
    }
    message(0, array('url' => $conf['upload_url'] . 'xnx_lottery/' . $name));

} else {
    http_response_code(404);
    exit('Not Found');
}
