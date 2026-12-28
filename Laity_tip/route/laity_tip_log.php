<?php

/**
 * 后台 - 打赏记录列表
 * 入参由派发器注入：$laity_page
 */

!defined('DEBUG') AND exit('Access Denied.');

global $user, $conf, $time;

if (!in_array(intval($user['gid'] ?? 0), array(1), true)) {
    message(-1, lang('insufficient_privilege'));
}

$page     = max(1, isset($laity_page) ? intval($laity_page) : 1);
$pagesize = 20;

$cond   = array();
$status = intval(param('status', -1));
if (in_array($status, array(0, 1, 3, 4, 5), true)) $cond['status'] = $status; else $status = -1;
$fuid = intval(param('uid', 0));
if ($fuid > 0) $cond['from_uid'] = $fuid;
$ftid = intval(param('tid', 0));
if ($ftid > 0) $cond['tid'] = $ftid;

$result = LaityTipService::getAdminList($cond, $page, $pagesize);
$list   = $result['list'];
$total  = $result['total'];

$uids = $tids = array();
foreach ($list as $r) {
    if (intval($r['from_uid']) > 0) $uids[intval($r['from_uid'])] = 1;
    if (intval($r['to_uid']) > 0)   $uids[intval($r['to_uid'])]   = 1;
    if (intval($r['tid']) > 0)      $tids[intval($r['tid'])]      = 1;
}
$users = $uids ? user_find_by_uids(implode(',', array_keys($uids))) : array();
$threads = $tids ? db_find('thread', array('tid' => array_keys($tids)), array(), 1, count($tids), 'tid') : array();

$pending = LaityTipService::getPendingList(1, 20);
$pending_list = $pending['list']; $pending_total = $pending['total'];
$stale_list = LaityTipService::getStaleProcessing(10);
$pagination = pagination(url('laity-tip-log-{page}') . '?status=' . $status . '&uid=' . $fuid . '&tid=' . $ftid, $total, $page, $pagesize);

$header['title'] = lang('laity_tip_route_log') . ' - ' . $conf['sitename'];
include _include(APP_PATH . 'plugin/Laity_tip/view/htm/laity_tip_log.htm');
