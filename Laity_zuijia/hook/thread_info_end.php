<?php exit;
global $uid, $gid;
$_ai_br_settings = AiBrService::settings();
$_ai_br_enabled = !empty($_ai_br_settings['enabled']);
$_ai_br_best_pid = 0;
$_ai_br_can_mark = false;
if (!empty($thread) && is_array($thread) && $_ai_br_enabled && empty($thread['is_deleted'])) {
    $_ai_br_tid = intval($thread['tid']);
    $_ai_br_best_pid = AiBrService::getByTid($_ai_br_tid);
    if (!empty($uid)) {
        $_ai_br_can_mark = AiBrService::canMark($_ai_br_tid, intval($uid), intval($gid));
    }
}
