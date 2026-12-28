<?php exit;
// 编辑主帖时更新抽奖配置（仅非积分字段：draw_mode/draw_time/allow_groups/exclude_author）
// 此 hook 编译到 route/post.php 的 post_update_post_end 标记位置
// 上下文变量：$pid, $tid, $fid, $uid, $gid, $post, $isfirst
// 注意：此 hook 位于 route 文件顶层作用域，禁止使用 return；用 if 包裹整个逻辑
// 奖品/winner_count 不在编辑页修改（积分锁定），仅允许修改开奖方式与参与条件
if (!empty($isfirst) && !empty($tid) && !empty($uid)) {
    if (!class_exists('LotteryService', false)) {
        include_once APP_PATH . 'plugin/xnx_lottery/model/LotteryService.php';
    }
    if (class_exists('LotteryService', false) && LotteryService::isThreadLotteryEnabled()) {

        // 读取表单隐藏字段 lottery_data（JSON 字符串，关闭转义）
        $lottery_data_raw = param('lottery_data', '', FALSE);
        if ($lottery_data_raw === '') {
            $lottery_data_raw = isset($_POST['lottery_data']) ? $_POST['lottery_data'] : '';
        }

        if ($lottery_data_raw !== '') {
            $lottery_data = json_decode($lottery_data_raw, true);

            if (is_array($lottery_data)) {
                // 读取已有活动
                $lottery_existing = LotteryService::getActivityByTid(intval($tid));
                // 可修改检查：进行中且无人参与
                if (!empty($lottery_existing)
                    && intval($lottery_existing['status']) === 0
                    && intval($lottery_existing['participants_count']) === 0) {

                    // 权限检查
                    $lottery_settings = LotteryService::getSettings();
                    $lottery_allow_groups = isset($lottery_settings['allow_groups']) ? $lottery_settings['allow_groups'] : array();
                    $lottery_can_edit = (intval($uid) === intval($lottery_existing['uid']) || intval($gid) === 1 || intval($gid) === 2)
                        && (empty($lottery_allow_groups) || in_array(intval($gid), array_map('intval', $lottery_allow_groups), true));

                    if ($lottery_can_edit) {
                        // 仅更新非积分字段（奖品和 winner_count 保持原值）
                        $lottery_update_data = array(
                            'draw_mode' => intval(isset($lottery_data['draw_mode']) ? $lottery_data['draw_mode'] : 0),
                            'draw_time' => (function() use ($lottery_data) {
                                if (intval(isset($lottery_data['draw_mode']) ? $lottery_data['draw_mode'] : 0) !== 1) return 0;
                                $t = intval(isset($lottery_data['draw_time']) ? $lottery_data['draw_time'] : 0);
                                return max(time() + 60, min(time() + 365 * 86400, $t));
                            })(),
                            'allow_groups' => xn_json_encode(isset($lottery_data['allow_groups']) && is_array($lottery_data['allow_groups']) ? array_values(array_map('intval', $lottery_data['allow_groups'])) : array()),
                            'exclude_author' => intval(isset($lottery_data['exclude_author']) ? $lottery_data['exclude_author'] : 0),
                        );
                        LotteryService::updateActivity(intval($lottery_existing['id']), $lottery_update_data);
                    }
                }
            }
        }
    }
}
