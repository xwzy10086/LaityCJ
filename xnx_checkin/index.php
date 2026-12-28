<?php
!defined('DEBUG') AND exit('Forbidden');

$checkinService = new CheckinService();

// 获取签到状态
$checkinStatus = array();
$recentRecords = array();
$rankList = array();
if (!empty($uid)) {
    $checkinStatus = $checkinService->getCheckinStatus($uid);
    $recentRecords = $checkinService->getRecentRecords($uid, 10);
}
$rankList = $checkinService->getRankList('total', 1, 10);

// 日历数据
$year = intval(param('year', date('Y')));
$month = intval(param('month', date('m')));
$calendarData = array('checkin_map' => array(), 'days_in_month' => date('t'));
if (!empty($uid)) {
    $calendarData = $checkinService->getCalendarData($uid, $year, $month);
}

// 用户信息
$userInfo = array();
$creditsType = $checkinService->getRewardCreditsType();
$creditsTypeName = $checkinService->getRewardCreditsTypeName();
if (!empty($uid)) {
    $user = user_read($uid);
    if (!empty($user)) {
        $userInfo = array(
            'uid' => $uid,
            'username' => $user['display_name'] ?? $user['username'],
            'avatar_url' => $user['avatar_url'],
            'credits' => intval($user[$creditsType] ?? 0),
        );
    }
}

// 侧栏共用组件变量
$sidebar_ttype = 'checkin';
$sidebar_stats = array(
    array('label' => '累计签到', 'value' => intval($checkinStatus['total_days'] ?? 0), 'key' => 'total_days'),
    array('label' => '连续签到', 'value' => intval($checkinStatus['continuous_days'] ?? 0), 'key' => 'continuous_days'),
    array('label' => $creditsTypeName, 'value' => intval($userInfo['credits'] ?? 0), 'key' => 'credits'),
    array('label' => '排行', 'value' => intval($checkinStatus['total_rank'] ?? 0) > 0 ? '#' . intval($checkinStatus['total_rank']) : '--', 'key' => 'total_rank'),
);
$sidebar_btn = null;

include _include(APP_PATH . 'view/htm/header.inc.htm');
include _include(APP_PATH . 'plugin/xnx_checkin/view/htm/checkin_index.htm');
include _include(APP_PATH . 'view/htm/footer.inc.htm');
