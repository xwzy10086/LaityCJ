<?php

/**
 * 打赏插件 - 帖子列表标题徽章实时累计接口（批量，只读）
 * URL: /laity-tip-totals.htm?tids=1,2,3
 *
 * 用途：列表页停留时前端约 10 秒轮询一次当前页 tid 的累计打赏，
 * 金额变化就地更新徽章、新增打赏出现徽章、撤销归零移除徽章，无刷新。
 * 返回 JSON：{code:0, enabled:1, label, title_tpl, totals:{tid:total,...}}
 * totals 含 0（前端据此移除徽章）；不可见帖子（已删/待审/无版块读权限）
 * 不在 totals 里，前端同样移除其徽章。全部直查不走缓存。
 */

!defined('DEBUG') AND exit('Access Denied.');

global $db, $user;

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, max-age=0');
    header('Pragma: no-cache');
}

try {
    $s = LaityTipService::getSettings();
    if (empty($s['enabled'])) {
        echo json_encode(array('code' => 0, 'enabled' => 0, 'totals' => new stdClass()));
        exit;
    }

    $ids = array();
    foreach (explode(',', (string)param('tids', '')) as $t) {
        $t = intval(trim($t));
        if ($t > 0) $ids[$t] = $t;
        if (count($ids) >= 100) break;
    }

    $totals = array();
    if (!empty($ids)) {
        // 可见性批量过滤：已删/待审不返回，无版块读权限不返回
        $visible = array();
        $rows = db_sql_find(
            "SELECT tid, fid, is_deleted, audit_status FROM " . $db->tablepre . "thread"
            . " WHERE tid IN (" . implode(',', $ids) . ")"
        );
        $fid_ok = array();
        $gid = intval(isset($user['gid']) ? $user['gid'] : 0);
        foreach ((array)$rows as $r) {
            if (!empty($r['is_deleted'])) continue;
            if (intval(isset($r['audit_status']) ? $r['audit_status'] : 1) !== 1) continue;
            $fid = intval(isset($r['fid']) ? $r['fid'] : 0);
            if ($fid > 0 && function_exists('forum_access_user')) {
                if (!isset($fid_ok[$fid])) $fid_ok[$fid] = forum_access_user($fid, $gid, 'allowread');
                if (!$fid_ok[$fid]) continue;
            }
            $visible[intval($r['tid'])] = 0;
        }
        if (!empty($visible)) {
            foreach (LaityTipService::getThreadTipTotals(array_keys($visible)) as $tid => $total) {
                $visible[intval($tid)] = intval($total);
            }
        }
        $totals = $visible;
    }

    echo json_encode(array(
        'code'      => 0,
        'enabled'   => 1,
        'label'     => LaityTipService::getCreditLabel(),
        'title_tpl' => lang('laity_tip_title_total'),
        // 空 map 必须编码成 {} 而不是 []，前端按对象读
        'totals'    => empty($totals) ? new stdClass() : $totals,
        'time'      => time(),
    ));
} catch (Throwable $e) {
    @error_log('[laity_tip] totals_endpoint_failed: ' . $e->getMessage());
    echo json_encode(array('code' => -1, 'message' => lang('laity_tip_send_failed')));
}
