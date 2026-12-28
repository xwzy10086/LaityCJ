<?php

/**
 * 获取打赏冷却状态（实时）
 * 用于弹窗定时刷新冷却时间
 * 返回 JSON
 */

!defined('DEBUG') AND exit('Access Denied.');
global $user;

$tid = intval(param('tid', 0));
$uid = isset($user['uid']) ? intval($user['uid']) : 0;

if ($tid <= 0 || $uid <= 0) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code' => -1, 'message' => lang('laity_tip_invalid_params')]);
    exit;
}

// 检查插件是否启用
$settings = LaityTipService::getSettings();
if (empty($settings['enabled'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code' => -2, 'message' => lang('laity_tip_disabled')]);
    exit;
}

// 获取冷却剩余时间
$cooldown = intval($settings['cooldown_seconds'] ?? 0);
if ($cooldown <= 0) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code' => 0, 'cooldown_remaining' => 0]);
    exit;
}

// 查询最后打赏时间（实时查数据库）；失败 fail-closed 返回冷却中
try { $lastTip = LaityTipService::getLastTipTime($uid, $tid); }
catch (Throwable $e) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code' => -3, 'message' => lang('laity_tip_check_failed'), 'cooldown_remaining' => $cooldown]);
    exit;
}
$remaining = max(0, $cooldown - (time() - $lastTip));

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'code' => 0,
    'cooldown_remaining' => $remaining
]);
exit;