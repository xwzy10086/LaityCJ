<?php
/** 后台 - 对账队列重试（POST，CSRF 由 admin 入口统一校验） */
!defined('DEBUG') AND exit('Access Denied.');
global $user;
$isAjax = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');
$respond = function ($code, $msg) use ($isAjax) {
    if ($isAjax) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('code' => intval($code), 'message' => $msg));
        exit;
    }
    message(intval($code), $msg);
};
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') $respond(-1, lang('laity_tip_method_error'));
if (!in_array(intval($user['gid'] ?? 0), array(1), true)) $respond(-1, lang('insufficient_privilege'));
$pendingId = isset($laity_id) ? intval($laity_id) : intval(param('id', 0));
if ($pendingId <= 0) $respond(-1, lang('laity_tip_not_found'));
try {
    $result = LaityTipService::retryPending($pendingId);
} catch (Throwable $e) {
    @error_log('[laity_tip] pending_retry_throwable: ' . $e->getMessage());
    $respond(-1, lang('laity_tip_pending_retry_failed'));
}
if (intval($result['code']) === 0 && function_exists('admin_log_create')) {
    admin_log_create('laity_tip_pending_retry', 'plugin', 'Laity_tip', '重试打赏对账记录 ID=' . $pendingId);
}
$respond(intval($result['code']), isset($result['message']) ? $result['message'] : lang('laity_tip_pending_retry_failed'));
