<?php
!defined('DEBUG') AND exit('Forbidden');

$checkinService = new CheckinService();

$action = param('action', '');
$method = $_SERVER['REQUEST_METHOD'];

// 输出 JSON 的辅助函数
function xnx_checkin_json($arr) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}

// 处理签到请求
if ($action == 'do' && $method == 'POST') {
    if (empty($uid)) {
        xnx_checkin_json(array('code' => -1, 'message' => '请先登录'));
    }

    // CSRF 验证
    CsrfService::check();

    $mood = param('mood', '');
    $result = $checkinService->doCheckin($uid, $mood);
    if ($result['ok']) {
        xnx_checkin_json(array(
            'code' => 0,
            'message' => $result['message'],
            'data' => array(
                'reward' => $result['reward'],
                'continuous_days' => $result['continuous_days'],
                'total_days' => $result['total_days'],
                'is_top3' => $result['is_top3'],
                'top3_rank' => $result['top3_rank'],
                'credits_type' => $result['credits_type'],
                'credits_type_name' => $result['credits_type_name'],
                'credits_balance' => $result['credits_balance'],
                'details' => $result['details'],
            ),
        ));
    } else {
        xnx_checkin_json(array('code' => -1, 'message' => $result['message']));
    }
}

// 获取签到状态
if ($action == 'status' && $method == 'GET') {
    if (empty($uid)) {
        xnx_checkin_json(array('code' => 0, 'data' => array('is_checkin' => false)));
    }

    $status = $checkinService->getCheckinStatus($uid);
    xnx_checkin_json(array('code' => 0, 'data' => $status));
}

// 获取日历数据
if ($action == 'calendar' && $method == 'GET') {
    if (empty($uid)) {
        xnx_checkin_json(array('code' => 0, 'data' => array('checkin_map' => array())));
    }

    $year = intval(param('year', date('Y')));
    $month = intval(param('month', date('m')));
    $calendarData = $checkinService->getCalendarData($uid, $year, $month);
    xnx_checkin_json(array('code' => 0, 'data' => $calendarData));
}

// 获取排行榜
if ($action == 'rank' && $method == 'GET') {
    $type = param('type', 'total');
    $page = intval(param('page', 1));
    $pagesize = 20;

    $rankData = $checkinService->getRankList($type, $page, $pagesize);
    // 为每个用户预渲染头像 HTML（含头像框 hook 注入 + 用户组图标）
    // JS 端无法调用 PHP 的 plugin_hook 机制，必须后端预生成
    if (!empty($rankData['list']) && function_exists('avatar_component_from_data')) {
        foreach ($rankData['list'] as &$_u) {
            $_u['avatar_html'] = avatar_component_from_data(
                isset($_u['avatar_url']) ? $_u['avatar_url'] : '',
                'sm',
                isset($_u['group_icon_class']) ? $_u['group_icon_class'] : '',
                isset($_u['group_color']) ? $_u['group_color'] : '',
                isset($_u['gid']) ? intval($_u['gid']) : 0,
                array('_uid' => isset($_u['uid']) ? intval($_u['uid']) : 0)
            );
        }
        unset($_u);
    }
    xnx_checkin_json(array('code' => 0, 'data' => $rankData));
}

// 获取今日签到用户
if ($action == 'today' && $method == 'GET') {
    $todayData = $checkinService->getTodayCheckinUsers(5);
    // 为每个用户预渲染头像 HTML（含头像框 hook 注入 + 用户组图标）
    if (!empty($todayData['users']) && function_exists('avatar_component_from_data')) {
        foreach ($todayData['users'] as &$_u) {
            $_u['avatar_html'] = avatar_component_from_data(
                isset($_u['avatar_url']) ? $_u['avatar_url'] : '',
                'sm',
                isset($_u['group_icon_class']) ? $_u['group_icon_class'] : '',
                isset($_u['group_color']) ? $_u['group_color'] : '',
                isset($_u['gid']) ? intval($_u['gid']) : 0,
                array('_uid' => isset($_u['uid']) ? intval($_u['uid']) : 0)
            );
        }
        unset($_u);
    }
    xnx_checkin_json(array('code' => 0, 'data' => $todayData));
}

// 获取用户最近签到记录
if ($action == 'records' && $method == 'GET') {
    if (empty($uid)) {
        xnx_checkin_json(array('code' => -1, 'message' => '请先登录'));
    }

    $records = $checkinService->getRecentRecords($uid, 10);
    xnx_checkin_json(array('code' => 0, 'data' => $records));
}

// 获取心情统计
if ($action == 'mood_stats' && $method == 'GET') {
    $moodStats = $checkinService->getMoodStats();
    xnx_checkin_json(array('code' => 0, 'data' => $moodStats));
}

xnx_checkin_json(array('code' => -1, 'message' => '无效请求'));
