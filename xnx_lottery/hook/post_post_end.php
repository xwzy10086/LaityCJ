<?php exit;
// 回帖成功后自动参与（待审回复不算）；失败不影响回帖
if (!empty($tid) && !empty($uid)
    && (!isset($post['audit_status']) || intval($post['audit_status']) === 1)
    && (!isset($post['is_deleted']) || intval($post['is_deleted']) === 0)) {
    $activity = LotteryService::getActivityByTid(intval($tid));
    if (!empty($activity) && intval($activity['status']) === 0) {
        LotteryService::joinThreadLottery(intval($tid), intval($uid), isset($pid) ? intval($pid) : 0);
    }
}
