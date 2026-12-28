<?php exit;
// 批量硬删主题：清标记与奖励记录防孤儿行
if (!empty($valid_tids) && is_array($valid_tids) && class_exists('AiBrService', false)) {
    foreach ($valid_tids as $_ai_br_bt) {
        AiBrService::clearByTid(intval($_ai_br_bt), true);
    }
}
