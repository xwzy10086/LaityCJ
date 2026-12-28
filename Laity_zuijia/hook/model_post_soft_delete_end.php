<?php exit;
// 软删回复：清最佳标记，保留奖励记录防恢复后重复领奖
if (!empty($pid) && class_exists('AiBrService', false)) {
    AiBrService::clearByPid(intval($pid), false);
}
