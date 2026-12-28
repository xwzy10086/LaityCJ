<?php

/**
 * 我发出的打赏（独立页面）
 * 入参由派发器注入：$laity_page
 */

!defined('DEBUG') AND exit('Access Denied.');

global $user, $conf;

$uid = isset($user['uid']) ? intval($user['uid']) : 0;
if ($uid <= 0) {
    http_location(user_login_url());
}

if (empty(LaityTipService::getSettings()['enabled'])) http_404();
$page     = max(1, isset($laity_page) ? intval($laity_page) : 1);
$pagesize = 20;
$result   = LaityTipService::getSentList($uid, $page, $pagesize);
$list     = $result['list'];
$total    = $result['total'];

// 关联帖子 + 接收人
$tids = $toUids = array();
foreach ($list as $r) {
    if (intval($r['tid']) > 0)   $tids[intval($r['tid'])]    = 1;
    if (intval($r['to_uid']) > 0) $toUids[intval($r['to_uid'])] = 1;
}
$threads = $tids ? db_find('thread', array('tid' => array_keys($tids)), array(), 1, count($tids), 'tid') : array();
$toUsers = $toUids ? user_find_by_uids(implode(',', array_keys($toUids))) : array();
$fromUsers = array();

$pagination = pagination(url('laity-tip-sent-{page}'), $total, $page, $pagesize);

$type = 'sent';
$active_tab = 'tip_sent';
$header['title'] = lang('laity_tip_route_sent') . ' - ' . $conf['sitename'];
include _include(APP_PATH . 'plugin/Laity_tip/view/htm/laity_tip_list.htm');
