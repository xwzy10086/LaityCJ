<?php exit;
// 软删主题：清最佳标记，保留奖励记录防恢复后重复领奖
if (!empty($tid) && class_exists('AiBrService', false)) {
    AiBrService::clearByTid(intval($tid), false);
}
