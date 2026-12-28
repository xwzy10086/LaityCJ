<?php
/**
 * 后台 - 打赏插件设置入口
 * 被 admin/route/plugin.php 的 setting action 包含（URL: plugin-setting-Laity_tip.htm）
 *
 * GET  → 显示设置表单
 * POST + action=save  → 保存设置
 * POST + action=reset → 恢复默认
 * CSRF 已在 admin/route/plugin.php + admin/index.inc.php 统一校验
 *
 * 保存/恢复默认均支持 AJAX：返回 JSON {code, message, settings}，
 * 前端就地回填表单值 + 绿色/红色提示，不刷新整页（与靓号/五子棋一致）。
 */

!defined('DEBUG') AND exit('Access Denied.');

global $user, $conf;

$laity_tip_is_ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
    && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
$laity_tip_respond = function ($code, $msg, $settings = null) use ($laity_tip_is_ajax) {
    if ($laity_tip_is_ajax) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        $out = array('code' => intval($code), 'message' => $msg);
        if (is_array($settings)) $out['settings'] = $settings;
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (intval($code) === 0) {
        message(0, $msg, array('redirect_url' => admin_plugin_setting_url('Laity_tip')));
    }
    message(intval($code), $msg);
};

if (!in_array(intval($user['gid'] ?? 0), array(1), true)) {
    $laity_tip_respond(-1, lang('insufficient_privilege'));
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = isset($_POST['action']) && is_scalar($_POST['action']) ? (string)$_POST['action']
    : (isset($_GET['action']) && is_scalar($_GET['action']) ? (string)$_GET['action'] : '');

if ($method === 'POST' && $action === 'save') {
    try {
        $saved = LaityTipService::saveSettings($_POST);
    } catch (Throwable $e) {
        @error_log('[laity_tip setting save] failed: ' . $e->getMessage());
        $laity_tip_respond(-1, lang('laity_tip_save_failed'));
    }
    if (function_exists('admin_log_create')) {
        try { admin_log_create('laity_tip_setting_save', 'plugin', 'Laity_tip', '保存打赏插件设置'); } catch (Throwable $e) {}
    }
    $laity_tip_respond(0, lang('laity_tip_save_ok'), $saved);
}
if ($method === 'POST' && $action === 'reset') {
    $default = array(
        'enabled' => 1,
        'credit_type' => 'credits',
        'min_amount' => 1,
        'max_amount' => 10000,
        'daily_limit' => 0,
        'preset_amounts' => array(1, 5, 10, 50, 100),
        'message_enabled' => 1,
        'message_max_len' => 50,
        'cooldown_seconds' => 60,
        'thread_age_min_minutes' => 5,
        'self_tip_allowed' => 0,
        'sender_gids' => array(),
        'receiver_gids' => array(),
        'leaderboard_count' => 5,
        'show_in_thread' => 1,
        'show_button_on_thread' => 1,
        'enable_ranking_page' => 1,
        'ranking_page_size' => 20,
    );
    try {
        // setting_set 成功可能返回 0（kv 无自增主键），只有严格 FALSE 才是失败
        if (setting_set('laity_tip', $default) === false) {
            throw new RuntimeException('setting_set returned false');
        }
        if (class_exists('CacheHelper', false)) {
            try { CacheHelper::pluginDeletePrefix('laity_tip'); } catch (Throwable $e) {}
        }
    } catch (Throwable $e) {
        @error_log('[laity_tip setting reset] failed: ' . $e->getMessage());
        $laity_tip_respond(-1, lang('laity_tip_save_failed'));
    }
    if (function_exists('admin_log_create')) {
        try { admin_log_create('laity_tip_setting_reset', 'plugin', 'Laity_tip', '恢复打赏插件默认设置'); } catch (Throwable $e) {}
    }
    $laity_tip_respond(0, lang('laity_tip_reset_ok'), $default);
}

$settings = LaityTipService::getSettings();
if (function_exists('group_list_cache')) {
    $groups = group_list_cache();
} elseif (function_exists('group_find')) {
    $groups = group_find(array(), array('gid' => 1), 1, 1000);
} else {
    $groups = array();
}
$header['title'] = lang('laity_tip_admin_settings') . ' - ' . $conf['sitename'];
include _include(APP_PATH . 'plugin/Laity_tip/view/htm/setting.htm');
