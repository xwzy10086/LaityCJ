<?php exit;
// 物理删回复（含批量逐个调用）：清标记与奖励记录
if (!empty($pid) && class_exists('AiBrService', false)) {
    AiBrService::clearByPid(intval($pid), true);
}
