<?php

/**
 * 打赏插件 - 实时刷新"积分名称"路由
 * 入参由派发器注入：$laity_tid
 *
 * URL: /laity-tip-label.htm
 *
 * 用途：当 admin 在后台把 credits_name / golds_name 改名后，
 *       前端通过 pageshow / visibilitychange 事件 fetch 这个接口，
 *       拿到最新的 credit_label 并就地替换打赏榜 header 的"累计?积分"文案。
 *
 * 关键设计：
 *  - 只读接口（GET），任何来源都可调用
 *  - 不依赖登录态（游客也能看到打赏榜）
 *  - 返回 JSON：{code:0, data:{label, tid, count, total, credit_type}}
 *  - 同时返回 count/total，让前端可以选择"静默刷新整段 header"
 *
 * 注：getCreditLabel 内部会读 setting 表 → $conf → lang 三级 fallback，
 *     所以即使缓存还在，也能拿到最新值（setting_get 不走 kv 缓存）
 */

!defined('DEBUG') AND exit('Access Denied.');

global $conf;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

try {
    $s = LaityTipService::getSettings();
    $creditType = !empty($s['credit_type']) ? $s['credit_type'] : 'credits';
    $label      = LaityTipService::getCreditLabel($creditType);

    // 可选：如果带了 tid，顺便返回该帖的实时统计，方便前端做"整段刷新"
    $tid   = isset($laity_tid) ? intval($laity_tid) : 0;
    $count = 0; $total = 0;
    if ($tid > 0 && !empty($s['enabled']) && function_exists('thread_read')) {
        $th = thread_read($tid);
        $visible = $th && empty($th['is_deleted']) && intval($th['audit_status'] ?? 1) === 1;
        if ($visible && !empty($th['fid']) && function_exists('forum_access_user')) {
            global $user;
            // 核心签名 forum_access_user($fid, $gid, $access) 返回 bool
            $visible = forum_access_user(intval($th['fid']), intval($user['gid'] ?? 0), 'allowread');
        }
        if ($visible) { $count = LaityTipService::getThreadCount($tid); $total = LaityTipService::getThreadTotal($tid); }
        else { $tid = 0; }
    }

    echo json_encode(array(
        'code'    => 0,
        'message' => 'ok',
        'data'    => array(
            'credit_type' => $creditType,
            'label'       => $label,
            'tid'         => $tid,
            'count'       => $count,
            'total'       => $total,
            'time'        => time(),
        ),
    ));
} catch (Throwable $e) {
    @error_log('[laity_tip] label_endpoint_failed: ' . $e->getMessage());
    echo json_encode(array(
        'code'    => -1,
        'message' => lang('laity_tip_send_failed'),
        'data'    => null,
    ));
}
