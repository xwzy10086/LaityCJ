<?php

/**
 * 打赏插件 - 帖子打赏榜最新数据路由（无刷新兜底拉取）
 * 入参由派发器注入：$laity_tid
 * URL: /laity-tip-card-{tid}.htm
 *
 * 用途：打赏成功响应自带 card 数据是主路径；若响应数据缺失/本地渲染校验
 * 不通过（手机端旧缓存 JS、榜卡被局部替换等），前端再拉本接口拿最新榜单
 * 本地渲染，最后才整页抓取片段。全部绕过缓存直查，刚打赏的记录立刻在榜。
 * 返回 JSON：{code:0, card:{...}}，结构与打赏成功响应里的 card 一致。
 * 只读接口，游客可调；帖子不可见（已删/待审/无版块读权限）时拒绝。
 */

!defined('DEBUG') AND exit('Access Denied.');

global $user;

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, max-age=0');
}

try {
    $s = LaityTipService::getSettings();
    $tid = isset($laity_tid) ? intval($laity_tid) : 0;
    if ($tid <= 0 || empty($s['enabled']) || empty($s['show_in_thread'])) {
        echo json_encode(array('code' => -1, 'message' => lang('laity_tip_thread_not_found')));
        exit;
    }
    $th = function_exists('thread__read') ? thread__read($tid) : (function_exists('thread_read') ? thread_read($tid) : null);
    $visible = $th && empty($th['is_deleted']) && intval(isset($th['audit_status']) ? $th['audit_status'] : 1) === 1;
    if ($visible && !empty($th['fid']) && function_exists('forum_access_user')) {
        $visible = forum_access_user(intval($th['fid']), intval(isset($user['gid']) ? $user['gid'] : 0), 'allowread');
    }
    if (!$visible) {
        echo json_encode(array('code' => -1, 'message' => lang('laity_tip_thread_not_found')));
        exit;
    }
    echo json_encode(array(
        'code' => 0,
        'message' => 'ok',
        'card' => LaityTipService::getThreadCardData($tid),
    ));
} catch (Throwable $e) {
    @error_log('[laity_tip] card_endpoint_failed: ' . $e->getMessage());
    echo json_encode(array('code' => -1, 'message' => lang('laity_tip_send_failed')));
}
