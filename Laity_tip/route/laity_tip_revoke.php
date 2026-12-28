<?php

/**
 * 后台 - 撤销打赏
 * 入参由派发器注入：$laity_id
 * CSRF already checked in admin/index.inc.php
 *
 * 三通道响应：
 *  - AJAX (X-Requested-With: XMLHttpRequest) → JSON
 *  - 普通表单 POST → message() 友好提示 + 重定向
 *
 * 关键：成功时返回 JSON {code:0, message:'ok'} 让前端 fetch 拿到正确 code，
 * 之前直接 message(0,...) 会输出 HTML 片段，r.json() 走 catch 返回 {}，
 * 导致前端 j.code === 0 判断失败，不会触发 location.reload() —— 这就是
 * "撤销后还是显示，必须手动刷新"的根因。
 */

!defined('DEBUG') AND exit('Access Denied.');

global $user;

$isAjax = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    if ($isAjax) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(200);
        }
        echo json_encode(array('code' => -1, 'message' => lang('laity_tip_method_error')));
        exit;
    }
    message(-1, lang('laity_tip_method_error'));
}
if (!in_array(intval($user['gid'] ?? 0), array(1), true)) {
    if ($isAjax) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(200);
        }
        echo json_encode(array('code' => -1, 'message' => lang('insufficient_privilege')));
        exit;
    }
    message(-1, lang('insufficient_privilege'));
}

$tipId = isset($laity_id) ? intval($laity_id) : intval(param('id', 0));
$reason = param('reason', '', FALSE);

if ($tipId <= 0) {
    if ($isAjax) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(200);
        }
        echo json_encode(array('code' => -1, 'message' => lang('laity_tip_not_found')));
        exit;
    }
    message(-1, lang('laity_tip_not_found'));
}

$laity_tip_revoke_tid = 0;
try { $laity_tip_before = LaityTipService::getById($tipId); if ($laity_tip_before) $laity_tip_revoke_tid = intval($laity_tip_before['tid']); } catch (Throwable $e) {}
try {
    $result = LaityTipService::revoke($tipId, $reason);
} catch (Throwable $e) {
    @error_log('[laity_tip] revoke_throwable: ' . $e->getMessage());
    $errMsg = lang('laity_tip_update_failed');
    if ($isAjax) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(200);
        }
        echo json_encode(array('code' => -1, 'message' => $errMsg));
        exit;
    }
    message(-1, $errMsg);
}

if (!is_array($result)) {
    if ($isAjax) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(200);
        }
        echo json_encode(array('code' => -1, 'message' => lang('laity_tip_update_failed')));
        exit;
    }
    message(-1, lang('laity_tip_update_failed'));
}

if (intval($result['code']) === 0) {
    if (function_exists('admin_log_create')) {
        admin_log_create('laity_tip_revoke', 'plugin', 'Laity_tip', '撤销打赏 ID=' . $tipId . ' 原因=' . $reason);
    }
    if ($isAjax) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(200);
        }
        $laity_tip_extra = array();
        if ($laity_tip_revoke_tid > 0) {
            try { $laity_tip_extra['card'] = LaityTipService::getThreadCardData($laity_tip_revoke_tid); } catch (Throwable $e) {}
        }
        echo json_encode(array_merge(array('code' => 0, 'message' => lang('laity_tip_revoke_ok')), $laity_tip_extra));
        exit;
    }
    message(0, lang('laity_tip_revoke_ok'));
}

$err = isset($result['message']) ? $result['message'] : lang('laity_tip_update_failed');
if ($isAjax) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(200);
    }
    echo json_encode(array('code' => intval($result['code']), 'message' => $err));
    exit;
}
message(-1, $err);
