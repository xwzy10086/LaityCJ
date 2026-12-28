<?php

/**
 * 全站打赏排行榜
 * 入参由派发器注入：$laity_tid, $laity_page
 *  - $laity_tid = 0  → 全站排行榜（受后台 enable_ranking_page 开关控制）
 *  - $laity_tid > 0  → 单帖打赏记录页（始终可访问，不受 enable_ranking_page 影响）
 */

!defined('DEBUG') AND exit('Access Denied.');

global $conf, $user;
if (!headers_sent()) header('Cache-Control: no-store, no-cache, max-age=0'); // 查看全部/排行榜恒显示最新，不吃浏览器缓存

$s = LaityTipService::getSettings();

$tid   = isset($laity_tid) ? intval($laity_tid) : 0;
$page  = max(1, isset($laity_page) ? intval($laity_page) : 1);
$type  = param('type', 'thread');
if (!in_array($type, array('thread', 'user'), true)) {
    $type = 'thread';
}

if ($tid > 0) {
    // ===== 单帖打赏记录页：始终可访问，不受 enable_ranking_page 控制 =====
    if (empty($s['enabled'])) http_404();
    $thread = function_exists('thread__read') ? thread__read($tid) : thread_read($tid);
    if (!$thread || !empty($thread['is_deleted']) || (isset($thread['audit_status']) && $thread['audit_status'] != 1)) {
        http_404();
    }
    if (!empty($thread['fid']) && function_exists('forum_access_user') && !forum_access_user(intval($thread['fid']), intval($user['gid'] ?? 0), 'allowread')) http_404();
    $pagesize = max(5, intval($s['ranking_page_size']));
    $cond     = array('tid' => $tid, 'status' => LaityTipService::STATUS_ACTIVE);
    $total    = intval(db_count('laity_tip', $cond));
    // 不传 key：db_find 传 'id' 会以记录 id 为键，模板序号会被误当名次（第一条显示第 2 名）
    // v1.0.28 与帖子打赏列表同序：按打赏时间从早到晚，最新在最下面（末页底部）
    $list     = db_find('laity_tip', $cond, array('id' => 1), $page, $pagesize);
    $list     = is_array($list) ? array_values($list) : array();
    $fromUids = array();
    foreach ($list as $r) $fromUids[intval($r['from_uid'])] = 1;
    $users     = $fromUids ? user_find_by_uids(implode(',', array_keys($fromUids))) : array();
    $pagination= pagination(url('laity-tip-rank-' . $tid . '-{page}'), $total, $page, $pagesize);

    // 积分名称
    $credit_label = LaityTipService::getCreditLabel(!empty($s['credit_type']) ? $s['credit_type'] : 'credits');

    $header['title'] = lang('laity_tip_leaderboard') . ' - ' . $thread['subject'] . ' - ' . $conf['sitename'];
    include _include(APP_PATH . 'plugin/Laity_tip/view/htm/laity_tip_thread_rank.htm');
} else {
    // ===== 全站排行榜：受后台 enable_ranking_page 开关控制 =====
    if (empty($s['enabled']) || empty($s['enable_ranking_page'])) {
        http_404();
    }

    // 积分名称
    $credit_label = LaityTipService::getCreditLabel(!empty($s['credit_type']) ? $s['credit_type'] : 'credits');

    $pagesize = max(5, min(100, intval($s['ranking_page_size'])));
    $offset = ($page - 1) * $pagesize;
    if ($type === 'thread') {
        // 单帖打赏榜：按帖子统计（分页；私密版块过滤后本页可能少于每页条数）
        $rank_total = LaityTipService::getThreadRankTotal();
        $rows = LaityTipService::getThreadRank($pagesize, $offset);
        $tids = array();
        foreach ($rows as $r) {
            if (intval($r['tid']) > 0) $tids[intval($r['tid'])] = 1;
        }
        $threads = $tids ? db_find('thread', array('tid' => array_keys($tids)), array(), 1, count($tids), 'tid') : array();
        foreach ($threads as $_tid2 => $t2) {
            if (!empty($t2['fid']) && function_exists('forum_access_user') && !forum_access_user(intval($t2['fid']), intval($user['gid'] ?? 0), 'allowread')) unset($threads[$_tid2]);
        }
        $rows = array_values(array_filter($rows, function($r) use ($threads) { return isset($threads[intval($r['tid'])]); }));
        $authorUids = array();
        foreach ($threads as $t) if (intval($t['uid']) > 0) $authorUids[intval($t['uid'])] = 1;
        $thread_authors = $authorUids ? user_find_by_uids(implode(',', array_keys($authorUids))) : array();
    } else {
        // 全站达人榜：按打赏人统计（分页）
        $rank_total = LaityTipService::getSenderRankTotal();
        $rows = LaityTipService::getSenderRank($pagesize, $offset);
        $uids = array();
        foreach ($rows as $r) {
            $u = intval($r['from_uid']);
            if ($u > 0) $uids[$u] = 1;
        }
        $users = $uids ? user_find_by_uids(implode(',', array_keys($uids))) : array();
    }

    $rank_offset = $offset;
    $pagination = pagination(url('laity-tip-rank') . '?type=' . $type . '&page={page}', $rank_total, $page, $pagesize);
    $header['title'] = lang('laity_tip_route_rank') . ' - ' . $conf['sitename'];
    include _include(APP_PATH . 'plugin/Laity_tip/view/htm/laity_tip_rank.htm');
}
