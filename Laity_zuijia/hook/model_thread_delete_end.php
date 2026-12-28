<?php exit;
$_ai_br_del_tid = 0;
if (!empty($tid)) {
    $_ai_br_del_tid = intval($tid);
} elseif (!empty($thread['tid'])) {
    $_ai_br_del_tid = intval($thread['tid']);
}
if ($_ai_br_del_tid > 0 && class_exists('AiBrService', false)) {
    AiBrService::clearByTid($_ai_br_del_tid, true);
}
