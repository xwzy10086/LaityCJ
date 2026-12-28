<?php exit;
// 按主题批量删回帖：清标记与奖励记录
if (!empty($tids) && is_array($tids) && class_exists('AiBrService', false)) {
    foreach ($tids as $_ai_br_bt) {
        AiBrService::clearByTid(intval($_ai_br_bt), true);
    }
}
