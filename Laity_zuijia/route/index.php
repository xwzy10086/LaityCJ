<?php
!defined('DEBUG') AND exit('Access Denied');

if (!class_exists('CsrfService')) {
    include_once APP_PATH . 'lib/CsrfService.php';
}

function ai_br_json($code, $message, $extra = array())
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    $arr = $extra;
    $arr['code'] = (string) $code;
    $arr['message'] = $message;
    echo function_exists('xn_json_encode') ? xn_json_encode($arr) : json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}

$ai_br_action = param(1, '');
$ai_br_tid = intval(param(2, 0));
$ai_br_pid = intval(param(3, 0));

if (!in_array($ai_br_action, array('mark', 'unmark'), true) || empty($ai_br_tid) || empty($ai_br_pid)) {
    ai_br_json(-1, lang('ai_br_param_error'));
}
if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ai_br_json(-1, lang('ai_br_param_error'));
}

user_login_check();
CsrfService::check();

$ai_br_uid = intval($uid);
$ai_br_gid = intval($gid);

if ($ai_br_action === 'mark') {
    $ai_br_result = AiBrService::mark($ai_br_tid, $ai_br_pid, $ai_br_uid, $ai_br_gid);
    if (empty($ai_br_result['ok'])) {
        ai_br_json(-1, $ai_br_result['message'] ?? lang('ai_br_param_error'));
    }
    $ai_br_msg = lang('ai_br_marked');
    if (!empty($ai_br_result['rewarded']) && intval($ai_br_result['reward_amount'] ?? 0) > 0) {
        $ai_br_names = array('credits' => lang('ai_br_credits'), 'golds' => lang('ai_br_golds'), 'rmbs' => lang('ai_br_rmbs'));
        $ai_br_name = $ai_br_names[$ai_br_result['reward_type'] ?? ''] ?? '';
        $ai_br_msg .= ' +' . intval($ai_br_result['reward_amount']) . ' ' . $ai_br_name;
    }
    ai_br_json(0, $ai_br_msg, array('best_pid' => intval($ai_br_result['best_pid'] ?? $ai_br_pid)));
}

$ai_br_result = AiBrService::unmark($ai_br_tid, $ai_br_pid, $ai_br_uid, $ai_br_gid);
if (empty($ai_br_result['ok'])) {
    ai_br_json(-1, $ai_br_result['message'] ?? lang('ai_br_param_error'));
}
ai_br_json(0, lang('ai_br_unmarked'), array('best_pid' => 0));
