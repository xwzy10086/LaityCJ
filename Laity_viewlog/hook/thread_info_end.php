<?php
// 只对登录用户记录访客
if (!empty($user['uid']) && !empty($tid)) {
    $log_exists = db_find_one('Laity_viewlog', array('uid' => $user['uid'], 'tid' => $tid));
    if ($log_exists) {
        db_update('Laity_viewlog', array('uid' => $user['uid'], 'tid' => $tid), array('dateline' => $time));
    } else {
        db_insert('Laity_viewlog', array('uid' => $user['uid'], 'username' => $user['username'], 'tid' => $tid, 'dateline' => $time));
    }
}

// 获取配置（使用 setting_get 替代 kv_get）
$viewlog = setting_get('Laity_viewlog');
if (empty($viewlog) || !is_array($viewlog)) $viewlog = setting_get('Laity-viewlog');
if (empty($viewlog) || !is_array($viewlog)) {
    $viewlog = array('title' => '看过的人', 'maxnum' => 10, 'days' => 0);
}

// 清理过期数据
if (!empty($viewlog['days']) && $viewlog['days'] > 0) {
    $deletetime = $time - $viewlog['days'] * 86400;
    $tablepre = $db->tablepre;
    db_exec('DELETE FROM ' . $tablepre . 'Laity_viewlog WHERE dateline <= ' . $deletetime);
}

// 获取访客列表
$maxnum = isset($viewlog['maxnum']) ? intval($viewlog['maxnum']) : 10;
if ($maxnum < 1) $maxnum = 10;
if ($maxnum > 100) $maxnum = 100;
$logs = db_find('Laity_viewlog', array('tid' => $tid), array('dateline' => -1), 1, $maxnum);
$logs_count = db_count('Laity_viewlog', array('tid' => $tid));
?>