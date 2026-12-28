<?php exit;
// 删用户全部回帖：按已收集 pid 清标记与奖励记录
if (!empty($all_pids) && is_array($all_pids) && class_exists('AiBrService', false)) {
    AiBrService::clearByPids($all_pids);
}
