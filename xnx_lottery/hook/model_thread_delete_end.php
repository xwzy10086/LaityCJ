<?php exit;
// 删帖清理抽奖：未开奖的托管先退回发起人，再删记录
if (!empty($tid)) {
    $activity = LotteryService::getActivityByTid(intval($tid));
    if (!empty($activity)) {
        if (intval($activity['status']) === 0) {
            LotteryService::refundEscrow($activity, intval($activity['winner_count']));
        } elseif (intval($activity['status']) === 1) {
            LotteryService::forceEndActivity(intval($activity['id']));
        }
        $activity_id = intval($activity['id']);
        db_delete('xnx_lottery_participant', array('activity_id' => $activity_id));
        db_delete('xnx_lottery_winner', array('activity_id' => $activity_id, 'source' => 'thread'));
        db_delete('xnx_lottery_activity', array('id' => $activity_id));
    }
}
