<?php

/**
 * 打赏提交路由
 * 入参由 index_route_case_end.php 派发器注入：$laity_tid
 *
 * 框架入口已统一处理 CSRF（index.php 第 459-461 行）
 * 这里只做业务逻辑
 *
 * 请求头：
 *   - HX-Request: htmx 调用，触发客户端事件 + 返回短 HTML
 *   - X-Requested-With: XMLHttpRequest  调用（来自 JS fetch），返回 JSON
 *   - 普通 form submit：返回 message() 重定向
 *
 * 设计要点：
 *  1) 任何 Throwable（PDO 异常、CreditsService 内部错误、TypeError 等）
 *     被 catch 后转为友好错误响应，绝不让 500 错误页返回给浏览器
 *  2) 三通道响应统一封装在 _laity_tip_respond_ok / _laity_tip_respond_error
 *  3) 成功响应的 htmx/ajax 通道由前端 JS 触发 reload，无需在服务端输出 HTML 片段
 *     （避免 htmx swap 后再次点击新按钮报"服务器错误"——之前实现犯了这个错）
 */

!defined('DEBUG') AND exit('Access Denied.');

global $db, $conf, $time, $user;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$tid    = isset($laity_tid) ? intval($laity_tid) : 0;

if ($method !== 'POST') {
    $isHtmxReq = function_exists('is_htmx_request') && is_htmx_request();
    $isAjaxReq = !$isHtmxReq && (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');
    if ($isHtmxReq) {
        if (!headers_sent()) http_response_code(405);
        exit;
    }
    if ($isAjaxReq) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(200);
        }
        echo json_encode(array('code' => -1, 'message' => lang('laity_tip_method_error')));
        exit;
    }
    if (function_exists('message')) {
        message(-1, lang('laity_tip_method_error'));
    }
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        http_response_code(200);
    }
    echo lang('laity_tip_method_error');
    exit;
}

$fromUid = isset($user['uid']) ? intval($user['uid']) : 0;
$gid     = isset($user['gid']) ? intval($user['gid']) : 0;
$amount  = intval(param('amount', 0));
if ($amount <= 0) $amount = intval(param('custom_amount', 0)); // 兜底：前端隐藏金额字段未同步时用自定义输入
$message = param('message', '', FALSE);
$idemKey = param('idem_key', '', FALSE);

// 手机端 fetch 提交恒带 X-Requested-With，必须优先按 AJAX 返回 JSON（含 card 数据）；
// 若先判 htmx，boost 拦截表单时响应会变成 HTML 注释，榜单数据丢失、只能刷新才显示。
$isAjax   = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');
$isHtmx   = !$isAjax && function_exists('is_htmx_request') && is_htmx_request();

/**
 * 错误响应
 */
function _laity_tip_respond_error($code, $err, $isHtmx, $isAjax) {
    $code = intval($code);
    if ($isAjax) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(200);
        }
        echo json_encode(array('code' => $code, 'message' => $err));
        exit;
    }
    if ($isHtmx) {
        if (function_exists('htmx_trigger')) {
            htmx_trigger('showToast', array('message' => $err, 'type' => 'danger'));
        }
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
            http_response_code(200);
        }
        echo '<!--laity-tip-err-->';
        exit;
    }
    if (function_exists('message')) {
        message($code, $err);
    }
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        http_response_code(200);
    }
    echo $err;
    exit;
}

/**
 * 成功响应
 */
function _laity_tip_respond_ok($msg, $isHtmx, $isAjax, $extra = array()) {
    if ($isAjax) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, no-cache, max-age=0');
            http_response_code(200);
        }
        // card：最新打赏榜数据，前端无刷新本地渲染新行/统计/名次，
        // 不再只靠整页抓取替换（抓取失败/缓存旧页时榜单不更新的根因）
        echo json_encode(array_merge(array('code' => 0, 'message' => $msg), is_array($extra) ? $extra : array()));
        exit;
    }
    if ($isHtmx) {
        if (function_exists('htmx_trigger')) {
            htmx_trigger('showToast', array('message' => $msg, 'type' => 'success'));
            htmx_trigger('laityTipRefresh', array(
                'tid' => isset($GLOBALS['laity_tid']) ? intval($GLOBALS['laity_tid']) : 0,
                'count' => (isset($extra['card']['count']) ? intval($extra['card']['count']) : null),
                'tip_id' => (isset($extra['tip']['id']) ? intval($extra['tip']['id']) : 0),
                'card' => (isset($extra['card']) ? $extra['card'] : null),
            ));
        }
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
            http_response_code(200);
        }
        // 返回一个特殊标记，客户端 JS 检测后 reload 页面
        echo '<!--laity-tip-ok-->';
        exit;
    }
    if (function_exists('message')) {
        message(0, $msg);
    }
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        http_response_code(200);
    }
    echo $msg;
    exit;
}

if ($tid <= 0 || $amount <= 0) {
$err = $tid <= 0 ? lang('laity_tip_thread_not_found') : lang('laity_tip_amount_too_small', array('min' => 1));
    _laity_tip_respond_error(-1, $err, $isHtmx, $isAjax);
}

$thread = function_exists('thread__read') ? thread__read($tid) : thread_read($tid);
if (!$thread) {
    _laity_tip_respond_error(-1, lang('laity_tip_thread_not_found'), $isHtmx, $isAjax);
}

$toUid = intval($thread['uid']);
$pid   = !empty($thread['firstpid']) ? intval($thread['firstpid']) : 0;

try {
    $result = LaityTipService::tip($fromUid, $toUid, $tid, $pid, $amount, $message, $gid, is_string($idemKey) ? $idemKey : '');
} catch (Throwable $e) {
    @error_log('[laity_tip] tip_throwable: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    _laity_tip_respond_error(-1, lang('laity_tip_send_failed'), $isHtmx, $isAjax);
}

if (!is_array($result) || !isset($result['code'])) {
    @error_log('[laity_tip] tip_invalid_result: ' . var_export($result, true));
    _laity_tip_respond_error(-1, lang('laity_tip_send_failed'), $isHtmx, $isAjax);
}

if (intval($result['code']) === 0) {
    $extra = array();
    try {
        $extra['card'] = LaityTipService::getThreadCardData($tid);
        $extra['tip'] = array(
            'id' => isset($result['tip_id']) ? intval($result['tip_id']) : 0,
            'amount' => intval($amount),
            'message' => is_string($message) ? $message : '',
            'from_uid' => intval($fromUid),
            'balance' => isset($result['balance']) ? intval($result['balance']) : null,
        );
    } catch (Throwable $e) {
        @error_log('[laity_tip] card_data_failed: ' . $e->getMessage());
    }
    _laity_tip_respond_ok(lang('laity_tip_send_success'), $isHtmx, $isAjax, $extra);
}

$err = isset($result['message']) ? $result['message'] : lang('laity_tip_send_failed');
_laity_tip_respond_error(intval($result['code']), $err, $isHtmx, $isAjax);
