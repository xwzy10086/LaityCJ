<?php exit;
// 批量软删主题：逐个清最佳标记，保留奖励记录
$_ai_br_batch_tids = array();
if (!empty($soften_tids) && is_array($soften_tids)) {
    $_ai_br_batch_tids = $soften_tids;
} elseif (!empty($valid_tids) && is_array($valid_tids)) {
    $_ai_br_batch_tids = $valid_tids;
}
if (!empty($_ai_br_batch_tids) && class_exists('AiBrService', false)) {
    foreach ($_ai_br_batch_tids as $_ai_br_bt) {
        AiBrService::clearByTid(intval($_ai_br_bt), false);
    }
}
