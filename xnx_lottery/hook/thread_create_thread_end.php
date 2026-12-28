<?php exit;
// 发帖成功后处理抽奖配置：解析隐藏字段 lottery_data 并创建活动
// 此 hook 编译到 route/thread.php 的 thread_create_thread_end 标记位置
// 上下文变量：$tid, $fid, $uid, $gid, $message, $thread 均可用
// 注意：此 hook 位于 route 文件顶层作用域，禁止使用 return；用 if 包裹整个逻辑
// 帖子进入审核（need_audit=true）时也允许创建活动，活动 status=0 等待开奖
//
// 单奖品设计：一个抽奖活动只能设 1 个奖品，去掉 portions 字段
// 发起人扣费 = 奖品积分 amount × 中奖人数 winner_count（仅 credits 类型奖品扣费）
if (!empty($tid) && !empty($uid) && LotteryService::isThreadLotteryEnabled()) {

    // 读取表单隐藏字段 lottery_data（JSON 字符串）
    // 注意：param() 默认会 htmlspecialchars 转义，会破坏 JSON 中的双引号导致 json_decode 失败
    // 必须传第 3 参数 FALSE 关闭转义（与密码等敏感字段处理一致）
    $lottery_data_raw = param('lottery_data', '', FALSE);
    if ($lottery_data_raw === '') {
        // 兜底：兼容直接从 $_POST 读取
        $lottery_data_raw = isset($_POST['lottery_data']) ? $_POST['lottery_data'] : '';
    }

    if ($lottery_data_raw !== '') {
        $lottery_data = json_decode($lottery_data_raw, true);

        // 仅在解析成功且有奖品时创建活动
        if (is_array($lottery_data) && !empty($lottery_data['prizes']) && is_array($lottery_data['prizes'])) {

            // 检查当前用户组是否有发起权限
            $lottery_settings = LotteryService::getSettings();
            $lottery_allow_groups = isset($lottery_settings['allow_groups']) ? $lottery_settings['allow_groups'] : array();
            $lottery_can_create = empty($lottery_allow_groups) || in_array(intval($gid), array_map('intval', $lottery_allow_groups), true);
            $lottery_allow_forums = isset($lottery_settings['allow_forums']) && is_array($lottery_settings['allow_forums']) ? $lottery_settings['allow_forums'] : array();
            if (!empty($lottery_allow_forums) && !in_array(intval($fid), array_map('intval', $lottery_allow_forums), true)) {
                $lottery_can_create = false;
            }
            if (intval($gid) === 6 || intval($gid) === 7) $lottery_can_create = false;
            if (!empty(LotteryService::getActivityByTid(intval($tid)))) $lottery_can_create = false;

            if ($lottery_can_create) {

                // ===== 后端范围校验（前端已校验，这里兜底防绕过）=====
                $winner_count_min = intval(isset($lottery_settings['winner_count_min']) ? $lottery_settings['winner_count_min'] : 1);
                $winner_count_max = intval(isset($lottery_settings['winner_count_max']) ? $lottery_settings['winner_count_max'] : 100);
                $prize_credits_min = intval(isset($lottery_settings['prize_credits_min']) ? $lottery_settings['prize_credits_min'] : 1);
                $prize_credits_max = intval(isset($lottery_settings['prize_credits_max']) ? $lottery_settings['prize_credits_max'] : 1000);
                $prize_credits_types = isset($lottery_settings['prize_credits_types']) ? $lottery_settings['prize_credits_types'] : array('credits', 'golds', 'rmbs');

                $winner_count = intval(isset($lottery_data['winner_count']) ? $lottery_data['winner_count'] : 1);
                if ($winner_count < $winner_count_min || $winner_count > $winner_count_max) {
                    // 越界，跳过抽奖创建（不阻断发帖，发帖已成功）
                    $lottery_can_create = false;
                }

                if ($lottery_can_create) {
                    // 奖品数据清洗：取第一个奖品（单奖品设计），保留所有类型
                    $raw_prize = $lottery_data['prizes'][0];
                    if (!is_array($raw_prize) || empty($raw_prize['type'])) {
                        $lottery_can_create = false;
                    } else {
                        $clean_prize = array('type' => $raw_prize['type']);
                        $total_create_cost = 0;  // 发起人总扣费

                        if ($raw_prize['type'] === 'credits') {
                            $credits_type = isset($raw_prize['credits_type']) ? $raw_prize['credits_type'] : 'credits';
                            // 校验积分类型是否在允许范围内
                            if (!in_array($credits_type, $prize_credits_types, true)) {
                                $lottery_can_create = false;
                            } else {
                                $amount = intval(isset($raw_prize['amount']) ? $raw_prize['amount'] : 0);
                                // 校验单份积分范围
                                if ($amount < $prize_credits_min || $amount > $prize_credits_max) {
                                    $lottery_can_create = false;
                                } else {
                                    $clean_prize['credits_type'] = $credits_type;
                                    $clean_prize['amount'] = $amount;
                                    if (isset($raw_prize['image']) && $raw_prize['image'] !== '') {
                                        $clean_image = LotteryService::sanitizePrizeImage($raw_prize['image']);
                                        if ($clean_image !== '') $clean_prize['image'] = $clean_image;
                                    }
                                    // 发起人扣费 = amount × winner_count
                                    $total_create_cost = $amount * $winner_count;
                                }
                            }
                        } else {
                            // custom
                            $clean_prize['name'] = isset($raw_prize['name']) ? mb_substr(trim(strval($raw_prize['name'])), 0, 100) : '';
                            if (isset($raw_prize['image']) && $raw_prize['image'] !== '') {
                                $clean_image = LotteryService::sanitizePrizeImage($raw_prize['image']);
                                if ($clean_image !== '') $clean_prize['image'] = $clean_image;
                            }
                        }

                        // custom 类型奖品名称必填
                        if ($raw_prize['type'] === 'custom' && $clean_prize['name'] === '') {
                            $lottery_can_create = false;
                        }

                        if ($lottery_can_create) {
                            // 发起抽奖扣费（按 amount × winner_count）
                            $create_ok = true;
                            if ($total_create_cost > 0) {
                                $create_credits_type = $clean_prize['credits_type'];
                                if (!class_exists('CreditsService')) { include_once APP_PATH . 'lib/CreditsService.php'; }
                                global $db, $conf;
                                $creditsService = new CreditsService($db, $conf);
                                // 余额不足时跳过抽奖创建（不阻断发帖，发帖已成功）
                                $balance_check = $creditsService->checkNegative($uid, $create_credits_type, $total_create_cost);
                                if (empty($balance_check['sufficient'])) {
                                    $create_ok = false;
                                } else {
                                    $sub = $creditsService->sub($uid, $create_credits_type, $total_create_cost, 'lottery_create', -1);
                                    if (empty($sub['ok']) || !isset($sub['change']) || intval($sub['change']) !== -$total_create_cost) {
                                        $create_ok = false;
                                    }
                                }
                            }

                            if ($create_ok) {
                                // 单奖品存为数组（兼容老数据结构，drawThreadLottery 取第一个）
                                $clean_prizes = array($clean_prize);
                                $createResult = LotteryService::createActivity(array(
                                'tid' => intval($tid),
                                'uid' => intval($uid),
                                'prizes' => $clean_prizes,
                                'winner_count' => $winner_count,
                                'draw_mode' => intval(isset($lottery_data['draw_mode']) ? $lottery_data['draw_mode'] : 0),
                                'draw_time' => (function() use ($lottery_data) {
                                    $t = intval(isset($lottery_data['draw_time']) ? $lottery_data['draw_time'] : 0);
                                    if (intval(isset($lottery_data['draw_mode']) ? $lottery_data['draw_mode'] : 0) !== 1) return 0;
                                    return max(time() + 60, min(time() + 365 * 86400, $t));
                                })(),
                                'allow_groups' => isset($lottery_data['allow_groups']) && is_array($lottery_data['allow_groups']) ? array_values(array_map('intval', $lottery_data['allow_groups'])) : array(),
                                'exclude_author' => intval(isset($lottery_data['exclude_author']) ? $lottery_data['exclude_author'] : 0),
                            ));
                                // 活动创建失败时退还已扣的发起费用（ponytail: 兜底防资金丢失，DB 异常场景极少见）
                                if (!$createResult && $total_create_cost > 0) {
                                    $creditsService->add($uid, $create_credits_type, $total_create_cost, 'lottery_create_refund', -1);
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}
