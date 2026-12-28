<?php
!defined('DEBUG') AND exit('Access Denied');

global $gid;
if (!class_exists('AiBrService')) {
    include_once APP_PATH . 'plugin/Laity_zuijia/model/AiBrService.php';
}
// 奖励金额与授权用户组属资金/权限配置，仅管理员可改（超级版主不可）
intval($gid) !== 1 AND message(-1, lang('ai_br_no_permission'));

$ai_br_settings = AiBrService::settings();

// 用户组列表：排除游客组(0)、待验证组(6)、禁止组(7)，勾了也无效/危险
$ai_br_groups = array();
if (function_exists('group_find')) {
    foreach (group_find(array(), array('gid' => 1), 1, 1000) as $_g) {
        $_gid = intval($_g['gid']);
        if ($_gid <= 0 || $_gid === 6 || $_gid === 7) continue;
        $ai_br_groups[] = $_g;
    }
}
$ai_br_selected_gids = $ai_br_settings['allowed_gids'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CsrfService::check();
    $ai_br_enabled_raw = param('enabled', 0);
    $ai_br_enabled = is_array($ai_br_enabled_raw) ? 0 : (intval($ai_br_enabled_raw) ? 1 : 0);
    $ai_br_reward_type = param('reward_type', 'credits');
    if (!is_string($ai_br_reward_type) || !in_array($ai_br_reward_type, array('credits', 'golds', 'rmbs'), true)) {
        $ai_br_reward_type = 'credits';
    }
    $ai_br_amount_raw = param('reward_amount', 0);
    $ai_br_reward_amount = is_array($ai_br_amount_raw) ? 0 : max(0, min(AiBrService::MAX_REWARD, intval($ai_br_amount_raw)));

    $ai_br_post_gids = isset($_POST['allowed_gids']) && is_array($_POST['allowed_gids']) ? $_POST['allowed_gids'] : array();
    $ai_br_valid_gids = array();
    foreach ($ai_br_post_gids as $v) {
        if (is_array($v)) continue;
        $v = intval($v);
        if ($v > 0 && $v !== 6 && $v !== 7) $ai_br_valid_gids[] = $v;
    }
    $ai_br_valid_gids = array_values(array_unique($ai_br_valid_gids));

    $ai_br_new = array(
        'enabled' => $ai_br_enabled,
        'reward_type' => $ai_br_reward_type,
        'reward_amount' => $ai_br_reward_amount,
        'allowed_gids' => $ai_br_valid_gids,
    );
    $ai_br_saved = setting_set('Laity_zuijia', $ai_br_new);
    // setting_set 底层 db_replace 成功可能返回 0，仅严格 FALSE 判失败
    if ($ai_br_saved === false) {
        message(-1, lang('ai_br_save_failed'));
    }
    message(0, lang('ai_br_save_success'), array('settings' => $ai_br_new));
}

include _include(APP_PATH . 'plugin/Laity_zuijia/view/htm/setting.htm');
