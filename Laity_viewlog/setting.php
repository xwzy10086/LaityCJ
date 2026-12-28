<?php
!defined('DEBUG') AND exit('Access Denied.');

$gid != 1 && $gid != 2 AND message(-1, '无权限');

if ($method == 'GET') {
    $viewlog = setting_get('Laity_viewlog');
    if (empty($viewlog) || !is_array($viewlog)) $viewlog = setting_get('Laity-viewlog');
    $title = isset($viewlog['title']) ? $viewlog['title'] : '看过的人';
    $maxnum = isset($viewlog['maxnum']) ? intval($viewlog['maxnum']) : 10;
    $days = isset($viewlog['days']) ? intval($viewlog['days']) : 0;
    include _include(APP_PATH . 'plugin/Laity_viewlog/setting.htm');
} else {
    $title = isset($_POST['title']) ? trim($_POST['title']) : '看过的人';
    $maxnum = isset($_POST['maxnum']) ? intval($_POST['maxnum']) : 10;
    $days = isset($_POST['days']) ? intval($_POST['days']) : 0;
    
    $viewlog = array(
        'title' => $title,
        'maxnum' => $maxnum > 0 ? $maxnum : 10,
        'days' => $days >= 0 ? $days : 0
    );
    
    setting_set('Laity_viewlog', $viewlog);
    
    // AJAX 返回 JSON
    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] == 'XMLHttpRequest') {
        header('Content-Type: application/json');
        echo json_encode(array('code' => 0, 'message' => '提交成功'));
        exit;
    } else {
        message(0, '提交成功');
    }
}