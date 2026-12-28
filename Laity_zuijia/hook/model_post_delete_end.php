<?php exit;
$_ai_br_del_pid = 0;
if (!empty($pid)) {
    $_ai_br_del_pid = intval($pid);
} elseif (!empty($post['pid'])) {
    $_ai_br_del_pid = intval($post['pid']);
}
if ($_ai_br_del_pid > 0 && class_exists('AiBrService', false)) {
    AiBrService::clearByPid($_ai_br_del_pid, true);
}
