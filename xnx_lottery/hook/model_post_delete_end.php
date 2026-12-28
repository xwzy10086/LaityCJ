<?php exit;
// 删回复取消参与资格（还有其他有效回复则保留，见 Service）
if (!empty($pid) && !empty($tid) && !empty($uid) && empty($post['isfirst'])) {
    LotteryService::removeParticipantByPid(intval($pid), intval($tid), intval($uid));
}
