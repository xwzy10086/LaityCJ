<?php
!defined('DEBUG') AND exit('Forbidden');

/**
 * CheckinService 签到服务类
 * 管理签到逻辑、奖励计算、排行榜查询
 */
class CheckinService {

    private $db;
    private $tablepre;
    private $conf;
    private $globalConf;

    // 积分类型名称映射
    private static $creditsTypeNames = array(
        'credits' => '积分',
        'golds' => '金币',
        'rmbs' => '点券',
    );

    // 缓存键注册表：声明本插件用到的所有缓存键
    // 用于后台统计面板显示和批量清理
    private static $cacheKeys = array(
        'status'        => array(60,  '用户签到状态'),
        'today_stats'   => array(60,  '今日签到统计'),
        'last'          => array(5,   '签到防刷锁'),
        'rank_total'    => array(300, '签到总排行'),
        'rank_continuous' => array(300, '签到连续排行'),
        'stats'         => array(60,  '签到统计概览'),
        'today_users'   => array(60,  '今日签到用户'),
        'mood_stats'    => array(60,  '今日心情统计'),
    );

    public function __construct() {
        global $db, $conf;
        $this->db = $db;
        $this->tablepre = $db->tablepre;
        $this->conf = setting_get('xnx_checkin') ?: array();
        $this->globalConf = $conf;

        // 注册缓存键到 CacheHelper，用于后台统计面板和批量清理
        if(class_exists('CacheHelper', false)) {
            CacheHelper::registerKeys('checkin', self::$cacheKeys);
        }
    }

    /**
     * 获取当前配置的积分类型
     */
    public function getRewardCreditsType(): string {
        $type = $this->conf['reward_credits_type'] ?? 'credits';
        $validTypes = $this->globalConf['credits_types'] ?? array('credits', 'golds', 'rmbs');
        return in_array($type, $validTypes) ? $type : 'credits';
    }

    /**
     * 获取当前积分类型的显示名称
     */
    public function getRewardCreditsTypeName(): string {
        $type = $this->getRewardCreditsType();
        // 优先使用全局配置的自定义名称
        $nameKey = $type . '_name';
        if (isset($this->globalConf[$nameKey]) && $this->globalConf[$nameKey] !== '') {
            return $this->globalConf[$nameKey];
        }
        return self::$creditsTypeNames[$type] ?? '积分';
    }

    /**
     * 获取所有可用积分类型（用于后台选择）
     */
    public static function getAvailableCreditsTypes(): array {
        global $conf;
        $types = $conf['credits_types'] ?? array('credits', 'golds', 'rmbs');
        $nameMap = array(
            'credits' => '积分',
            'golds' => '金币',
            'rmbs' => '点券',
        );
        $result = array();
        foreach ($types as $t) {
            $nameKey = $t . '_name';
            $displayName = isset($conf[$nameKey]) && $conf[$nameKey] !== '' ? $conf[$nameKey] : ($nameMap[$t] ?? $t);
            $result[] = array('value' => $t, 'label' => $displayName);
        }
        return $result;
    }

    /**
     * 获取今日日期时间戳（Ymd 格式）
     */
    public function getTodayDate(): int {
        return strtotime(date('Ymd'));
    }

    /**
     * 获取昨日日期时间戳
     */
    public function getYesterdayDate(): int {
        return strtotime(date('Ymd', strtotime('-1 day')));
    }

    /**
     * 获取用户今日签到状态（优化版：合并查询，消除 N+1）
     * 原逻辑：今日签到1次 + calculateContinuousDays逐天循环N次 + calculateTotalDays 1次 + getCalendarData 1次 + 排名1次 = N+4次查询
     * 优化后：1次批量查询当月记录 + 1次查上月末记录（算连续天数）+ 1次排名 = 3次查询
     */
    public function getCheckinStatus(int $uid): array {
        if ($uid <= 0) return array('is_checkin' => false, 'continuous_days' => 0, 'total_days' => 0);

        $today = $this->getTodayDate();
        $year = intval(date('Y'));
        $month = intval(date('m'));

        // 1. 一次查出当月所有签到记录（用于日历、今日状态、连续天数基础计算）
        $monthStart = strtotime(sprintf('%04d-%02d-01', $year, $month));
        $daysInMonth = date('t', $monthStart);
        $monthEnd = strtotime(sprintf('%04d-%02d-%02d', $year, $month, $daysInMonth));

        $cond = array(
            'uid' => $uid,
            'checkin_date' => array('>=' => $monthStart, '<=' => $monthEnd),
        );
        $monthLogs = db_find('xnx_checkin_log', $cond, array('checkin_date' => 1), 1, 31);

        // 构建日期索引
        $dateIndex = array();
        $totalDays = 0;
        $todayLog = array();
        foreach ($monthLogs as $log) {
            $dateIndex[$log['checkin_date']] = $log;
            $totalDays++;
            if ($log['checkin_date'] == $today) {
                $todayLog = $log;
            }
        }

        // 2. 计算连续签到天数（优先用内存中的月记录，月前部分查库）
        $continuousDays = $this->calculateContinuousDaysFromLogs($uid, $dateIndex, $todayLog, $monthStart);

        // 3. 累计天数查全部记录（当月还没签到时也不能归零，如每月1日签到前）
        $totalDays = db_count('xnx_checkin_log', array('uid' => $uid));

        // 4. 构建日历数据（直接用已查出的月记录）
        $checkinMap = array();
        foreach ($monthLogs as $log) {
            $dateStr = date('Ymd', $log['checkin_date']);
            $checkinMap[$dateStr] = array(
                'credits' => intval($log['reward_amount']),
                'continuous' => intval($log['continuous_days']),
                'is_top3' => intval($log['is_top3']),
                'top3_rank' => intval($log['top3_rank']),
                'mood' => isset($log['mood']) ? $log['mood'] : '',
            );
        }

        // 5. 奖励预览
        $rewardPreview = $this->getRewardPreview($continuousDays);

        // 6. 计算累计签到排名
        // 用 db_find + uid 作 key 去重，PHP 端 count() 替代 COUNT(DISTINCT uid) + 1
        $totalRank = 0;
        if ($totalDays > 0) {
            $higherUsers = db_find('xnx_checkin_log', array('total_days' => array('>' => intval($totalDays))), array(), 1, 1000000, 'uid');
            $totalRank = (is_array($higherUsers) ? count($higherUsers) : 0) + 1;
        }

        return array(
            'is_checkin' => !empty($todayLog),
            'continuous_days' => $continuousDays,
            'total_days' => $totalDays,
            'total_rank' => $totalRank,
            'reward_preview' => $rewardPreview,
            'reward' => !empty($todayLog) ? $todayLog['reward_amount'] : 0,
            'is_top3' => !empty($todayLog) ? $todayLog['is_top3'] : 0,
            'top3_rank' => !empty($todayLog) ? $todayLog['top3_rank'] : 0,
            'checkin_map' => $checkinMap,
        );
    }

    /**
     * 基于已查出的月记录计算连续签到天数（避免逐天查库）
     */
    private function calculateContinuousDaysFromLogs(int $uid, array $dateIndex, array $todayLog, int $monthStart): int {
        $today = $this->getTodayDate();
        $continuous = 0;

        // 从今天往前推
        $checkDate = $today;
        // 如果今天没签到，从昨天开始算
        if (empty($todayLog)) {
            $checkDate = strtotime(date('Ymd', $today - 86400));
        }

        // 先在内存中的月记录里查找
        while (isset($dateIndex[$checkDate])) {
            $continuous++;
            $checkDate = strtotime(date('Ymd', $checkDate - 86400));
        }

        // 如果已推到月初之前，需要查库补全上月末的连续天数
        if ($continuous > 0 && $checkDate < $monthStart) {
            // 批量查上月最后几天的记录（最多31天）
            $prevMonthEnd = $monthStart - 86400;
            $prevMonthStart = strtotime(date('Ymd', strtotime('first day of previous month', $monthStart)));
            $prevLogs = db_find('xnx_checkin_log', array(
                'uid' => $uid,
                'checkin_date' => array('>=' => $prevMonthStart, '<=' => $prevMonthEnd),
            ), array('checkin_date' => 1), 1, 31);

            $prevDateIndex = array();
            foreach ($prevLogs as $log) {
                $prevDateIndex[$log['checkin_date']] = $log;
            }

            while (isset($prevDateIndex[$checkDate])) {
                $continuous++;
                $checkDate = strtotime(date('Ymd', $checkDate - 86400));
            }
        }

        return $continuous;
    }

    /**
     * 计算用户连续签到天数
     */
    public function calculateContinuousDays(int $uid): int {
        if ($uid <= 0) return 0;

        $checkDate = $this->getYesterdayDate();
        $continuous = 0;

        // 查询今日是否已签到，如果已签到，则从今天开始算
        $today = $this->getTodayDate();
        $todayLog = db_find_one('xnx_checkin_log', array('uid' => $uid, 'checkin_date' => $today));
        if (!empty($todayLog)) {
            $continuous = 1;
            $checkDate = strtotime(date('Ymd', $today - 86400));
        }

        // 从昨天往前递推，直到找不到签到记录
        while (true) {
            $log = db_find_one('xnx_checkin_log', array('uid' => $uid, 'checkin_date' => $checkDate));
            if (empty($log)) break;
            $continuous++;
            $checkDate = strtotime(date('Ymd', $checkDate - 86400));
        }

        return $continuous;
    }

    /**
     * 计算用户累计签到天数
     */
    public function calculateTotalDays(int $uid): int {
        if ($uid <= 0) return 0;
        return db_count('xnx_checkin_log', array('uid' => $uid));
    }

    /**
     * 获取奖励预览字符串（含连续签到奖励提示）
     */
    public function getRewardPreview(int $continuousDays = 0): string {
        $min = intval($this->conf['reward_base_min'] ?? 1);
        $max = intval($this->conf['reward_base_max'] ?? 10);
        return $min . '~' . $max;
    }

    /**
     * 计算签到奖励
     * @param int $newContinuousDays 签到后的连续天数（含今天）
     */
    public function calculateReward(int $newContinuousDays): array {
        $reward = 0;
        $details = array();

        // 1. 基础奖励（随机）
        $min = intval($this->conf['reward_base_min'] ?? 1);
        $max = intval($this->conf['reward_base_max'] ?? 10);
        $baseReward = mt_rand($min, $max);
        $reward += $baseReward;
        $details[] = array('type' => 'base', 'label' => '基础奖励', 'amount' => $baseReward);

        // 2. 连续签到额外奖励（签到后的连续天数）
        $continuousReward = 0;
        $continuousLabel = '';
        if ($newContinuousDays >= 30) {
            $continuousReward = intval($this->conf['reward_continuous_30'] ?? 50);
            $continuousLabel = '连续签到30天';
        } elseif ($newContinuousDays >= 15) {
            $continuousReward = intval($this->conf['reward_continuous_15'] ?? 20);
            $continuousLabel = '连续签到15天';
        } elseif ($newContinuousDays >= 7) {
            $continuousReward = intval($this->conf['reward_continuous_7'] ?? 10);
            $continuousLabel = '连续签到7天';
        } elseif ($newContinuousDays >= 3) {
            $continuousReward = intval($this->conf['reward_continuous_3'] ?? 5);
            $continuousLabel = '连续签到3天';
        }
        if ($continuousReward > 0) {
            $reward += $continuousReward;
            $details[] = array('type' => 'continuous', 'label' => $continuousLabel, 'days' => $newContinuousDays, 'amount' => $continuousReward);
        }

        return array('total' => $reward, 'details' => $details);
    }

    /**
     * 获取今日签到人数
     */
    public function getTodayCheckinCount(): int {
        $today = $this->getTodayDate();
        return db_count('xnx_checkin_log', array('checkin_date' => $today));
    }

    /**
     * 执行签到
     */
    public function doCheckin(int $uid, string $mood = ''): array {
        if ($uid <= 0) return array('ok' => false, 'message' => '无效的用户ID');

        // 验证 mood 参数
        $validMoods = array('happy', 'calm', 'tired', 'sad', 'excited');
        if (!in_array($mood, $validMoods)) {
            $mood = '';
        }

        // 防刷检查：3秒内只能请求一次
        // 使用 CacheHelper 生成插件命名空间键名 p_checkin_last_{uid}
        $cacheKey = CacheHelper::pluginKey('last_' . $uid, 'checkin');
        $lastTime = CacheHelper::get($cacheKey, 'checkin');
        if ($lastTime && (time() - $lastTime < 3)) {
            return array('ok' => false, 'message' => '操作太频繁了，请稍后再试');
        }

        $today = $this->getTodayDate();

        // 检查今日是否已签到
        $todayLog = db_find_one('xnx_checkin_log', array('uid' => $uid, 'checkin_date' => $today));
        if (!empty($todayLog)) {
            return array('ok' => false, 'message' => '今日已签到');
        }

        // 检查用户是否存在
        $user = user_read($uid);
        if (empty($user)) {
            return array('ok' => false, 'message' => '用户不存在');
        }

        try {
            $this->beginTransaction();

            // 计算签到后的连续天数（今天算1天）
            // 批量查最近60天记录，内存中计算连续天数（避免逐天查库的 N+1 问题）
            $recentStart = strtotime(date('Ymd', strtotime('-60 day')));
            $recentLogs = db_find('xnx_checkin_log', array(
                'uid' => $uid,
                'checkin_date' => array('>=' => $recentStart),
            ), array('checkin_date' => 1), 1, 60);

            $dateIndex = array();
            foreach ($recentLogs as $log) {
                $dateIndex[$log['checkin_date']] = $log;
            }

            $yesterdayContinuous = 0;
            $checkDate = $this->getYesterdayDate();
            while (isset($dateIndex[$checkDate])) {
                $yesterdayContinuous++;
                $checkDate = strtotime(date('Ymd', $checkDate - 86400));
            }
            $newContinuous = $yesterdayContinuous + 1;

            // 计算累计签到天数（全部记录+今天，不能只数近60天窗口）
            $newTotal = db_count('xnx_checkin_log', array('uid' => $uid)) + 1;

            // 计算奖励（传入签到后的连续天数）
            $rewardData = $this->calculateReward($newContinuous);
            $totalReward = $rewardData['total'];

            // 检查今日排名（前三名额外奖励）
            $todayCountBefore = $this->getTodayCheckinCount();
            $top3Rank = 0;
            $isTop3 = 0;
            $top3Reward = 0;

            if ($todayCountBefore < 3) {
                $top3Rank = $todayCountBefore + 1;
                $isTop3 = 1;
                if ($top3Rank == 1) {
                    $top3Reward = intval($this->conf['reward_top1'] ?? 20);
                } elseif ($top3Rank == 2) {
                    $top3Reward = intval($this->conf['reward_top2'] ?? 15);
                } elseif ($top3Rank == 3) {
                    $top3Reward = intval($this->conf['reward_top3'] ?? 10);
                }
                $totalReward += $top3Reward;
                $rewardData['details'][] = array('type' => 'top3', 'label' => '第' . $top3Rank . '名签到', 'rank' => $top3Rank, 'amount' => $top3Reward);
            }

            // 写入签到日志
            $logData = array(
                'uid' => $uid,
                'checkin_date' => $today,
                'checkin_time' => time(),
                'continuous_days' => $newContinuous,
                'total_days' => $newTotal,
                'reward_amount' => $totalReward,
                'is_top3' => $isTop3,
                'top3_rank' => $top3Rank,
                'mood' => $mood,
                'ip' => isset($GLOBALS['longip']) ? intval($GLOBALS['longip']) : 0,
            );
            $logid = db_insert('xnx_checkin_log', $logData);
            if (!$logid) {
                $this->rollback();
                return array('ok' => false, 'message' => '签到失败');
            }

            // 记录心情
            if (!empty($mood)) {
                $this->recordMood($uid, $mood, $today);
            }

            $this->commit();

            // 发放积分（在事务外，避免与 CreditsService 事务冲突）
            $creditsType = $this->getRewardCreditsType();
            include_once APP_PATH . 'lib/CreditsService.php';
            $creditsService = new CreditsService($this->db, $this->globalConf);
            $creditsResult = $creditsService->add($uid, $creditsType, $totalReward, '签到奖励');

            // 精准清除首页右侧栏 + 签到页相关缓存
            // 不用 pluginDeletePrefix 全清，避免误清其他用户的 status 缓存（降低命中率）和防刷锁
            // 清除范围：当前用户状态 + 首页今日统计（含嵌套 today_users_5）+ 排行榜 + 心情统计
            $clearKeys = array(
                'status_' . $uid,   // 当前用户签到状态（首页右侧栏按钮）
                'today_stats',       // 首页今日签到统计（人数+头像）
                'today_users_5',     // 今日签到用户列表（today_stats 回调内嵌套缓存，不清则首页仍显示旧列表）
                'stats',             // 签到统计概览
                'mood_stats',        // 今日心情统计
                'rank_total',        // 累计签到排行榜
                'rank_continuous',   // 连续签到排行榜
            );
            foreach ($clearKeys as $_ck) {
                CacheHelper::delete(CacheHelper::pluginKey($_ck, 'checkin'));
            }
            // 防刷锁：精准清除不影响 last_{uid}，直接更新时间戳即可
            CacheHelper::set($cacheKey, time(), 5, 'checkin');
            // hook: xnx_checkin_do_checkin_end.php

            return array(
                'ok' => true,
                'message' => '签到成功',
                'reward' => $totalReward,
                'continuous_days' => $newContinuous,
                'total_days' => $newTotal,
                'is_top3' => $isTop3,
                'top3_rank' => $top3Rank,
                'credits_type' => $creditsType,
                'credits_type_name' => $this->getRewardCreditsTypeName(),
                'credits_balance' => $creditsResult['balance'] ?? 0,
                'details' => $rewardData['details'],
            );

        } catch (Exception $e) {
            $this->rollback();
            return array('ok' => false, 'message' => '签到失败: ' . $e->getMessage());
        }
    }

    /**
     * 获取排行榜数据
     */
    public function getRankList(string $type = 'total', int $page = 1, int $pagesize = 20): array {
        if (!in_array($type, array('total', 'continuous'))) $type = 'total';

        // 使用 CacheHelper::remember 简化缓存读写
        // 缓存键：p_checkin_rank_{type}，签到时通过 pluginDeletePrefix('checkin') 主动失效
        $rankData = CacheHelper::remember('rank_' . $type, 300, function() use ($type) {
            $sortField = ($type == 'total') ? 'total_days' : 'continuous_days';

            // 用聚合查询 GROUP BY uid + MAX()，避免全表扫描
            // 只取前 200 条，足够覆盖排行榜显示 + 分页
            $col = array('uid', "MAX($sortField) as days");
            $rankLogs = db_find_group('xnx_checkin_log', array(), array('uid'), array(), array('days' => -1), 1, 200, 'uid', $col);

            // 获取去重 uid 总数（用于分页显示）
            // 保留 db_sql_find_one：COUNT(DISTINCT) 聚合，db_find_one_group 不支持 COUNT(DISTINCT)
            $countRow = db_sql_find_one("SELECT COUNT(DISTINCT uid) as cnt FROM " . $this->tablepre . "xnx_checkin_log");
            $totalCount = $countRow ? intval($countRow['cnt']) : 0;

            $list = array();
            if ($rankLogs) {
                foreach ($rankLogs as $uid => $log) {
                    $list[] = array(
                        'uid' => intval($uid),
                        'days' => intval($log['days']),
                    );
                }
                usort($list, function($a, $b) {
                    return $b['days'] - $a['days'];
                });
            }

            return array('list' => $list, 'count' => $totalCount);
        }, 'checkin');

        $list = $rankData['list'];
        $totalCount = $rankData['count'];

        // 分页
        $offset = ($page - 1) * $pagesize;
        $pageList = array_slice($list, $offset, $pagesize);

        $creditsType = $this->getRewardCreditsType();
        $result = array();
        if ($pageList) {
            foreach ($pageList as $item) {
                $uid = intval($item['uid']);
                $user = user_read($uid);
                if (!empty($user)) {
                    $result[] = array(
                        'uid' => $uid,
                        'username' => $user['display_name'] ?? $user['username'],
                        'avatar_url' => $user['avatar_url'],
                        'gid' => intval(isset($user['gid']) ? $user['gid'] : 0),
                        'group_icon_class' => isset($user['group_icon_class']) ? $user['group_icon_class'] : '',
                        'group_color' => isset($user['group_color']) ? $user['group_color'] : '',
                        'days' => intval($item['days']),
                        'credits' => intval($user[$creditsType] ?? 0),
                    );
                }
            }
        }

        return array(
            'list' => $result,
            'count' => $totalCount,
            'page' => $page,
            'pagesize' => $pagesize,
        );
    }

    /**
     * 获取日历数据
     */
    public function getCalendarData(int $uid, int $year, int $month): array {
        if ($uid <= 0) return array('days' => array(), 'checkin_count' => 0, 'checkin_map' => array());

        $startDate = strtotime(sprintf('%04d-%02d-01', $year, $month));
        $daysInMonth = date('t', $startDate);
        $endDate = strtotime(sprintf('%04d-%02d-%02d', $year, $month, $daysInMonth));

        $cond = array(
            'uid' => $uid,
            'checkin_date' => array('>=' => $startDate, '<=' => $endDate),
        );
        $logs = db_find('xnx_checkin_log', $cond, array('checkin_date' => 1), 1, 31);

        // 整理成日期字符串索引（Ymd格式），方便前端 JS 匹配
        $checkinMap = array();
        foreach ($logs as $log) {
            $dateStr = date('Ymd', $log['checkin_date']);
            $checkinMap[$dateStr] = array(
                'credits' => intval($log['reward_amount']),
                'continuous' => intval($log['continuous_days']),
                'is_top3' => intval($log['is_top3']),
                'top3_rank' => intval($log['top3_rank']),
                'mood' => isset($log['mood']) ? $log['mood'] : '',
            );
        }

        return array(
            'year' => $year,
            'month' => $month,
            'days_in_month' => $daysInMonth,
            'checkin_map' => $checkinMap,
            'checkin_count' => count($logs),
        );
    }

    /**
     * 手动补签（后台使用）
     */
    public function manualCheckin(int $uid, int $checkinDate): array {
        if ($uid <= 0) return array('ok' => false, 'message' => '无效的用户ID');

        $existLog = db_find_one('xnx_checkin_log', array('uid' => $uid, 'checkin_date' => $checkinDate));
        if (!empty($existLog)) {
            return array('ok' => false, 'message' => '该日期已签到');
        }

        $user = user_read($uid);
        if (empty($user)) {
            return array('ok' => false, 'message' => '用户不存在');
        }

        $newContinuous = $this->calculateContinuousDays($uid) + 1;
        $newTotal = $this->calculateTotalDays($uid) + 1;
        $reward = intval($this->conf['reward_base_min'] ?? 1);

        $logData = array(
            'uid' => $uid,
            'checkin_date' => $checkinDate,
            'checkin_time' => time(),
            'continuous_days' => $newContinuous,
            'total_days' => $newTotal,
            'reward_amount' => $reward,
            'is_top3' => 0,
            'top3_rank' => 0,
            'ip' => isset($GLOBALS['longip']) ? intval($GLOBALS['longip']) : 0,
        );
        $logid = db_insert('xnx_checkin_log', $logData);
        if (!$logid) {
            return array('ok' => false, 'message' => '补签失败');
        }

        include_once APP_PATH . 'lib/CreditsService.php';
        $creditsService = new CreditsService($this->db, $this->globalConf);
        $creditsType = $this->getRewardCreditsType();
        $creditsResult = $creditsService->add($uid, $creditsType, $reward, '手动补签奖励');

        // 清除本插件所有缓存（排行榜、统计、今日用户列表、心情统计）
        CacheHelper::pluginDeletePrefix('checkin');

        return array(
            'ok' => true,
            'message' => '补签成功',
            'reward' => $reward,
            'continuous_days' => $newContinuous,
            'total_days' => $newTotal,
        );
    }

    /**
     * 获取签到统计（60s 缓存）
     */
    public function getStats(): array {
        return CacheHelper::remember('stats', 60, function() {
            $today = $this->getTodayDate();
            $todayCount = db_count('xnx_checkin_log', array('checkin_date' => $today));
            $totalCount = db_count('xnx_checkin_log');

            return array(
                'today_count' => $todayCount,
                'total_count' => $totalCount,
            );
        }, 'checkin');
    }

    /**
     * 获取今日签到用户列表（60s 缓存）
     * @param int $limit 返回用户数量
     * @return array 包含 count 和 users
     */
    public function getTodayCheckinUsers(int $limit = 5): array {
        return CacheHelper::remember('today_users_' . intval($limit), 60, function() use ($limit) {
            $today = $this->getTodayDate();
            $count = db_count('xnx_checkin_log', array('checkin_date' => $today));

            $logs = db_find('xnx_checkin_log', array('checkin_date' => $today), array('checkin_time' => 1), 1, $limit);

            $users = array();
            $creditsType = $this->getRewardCreditsType();
            if ($logs) {
                foreach ($logs as $log) {
                    $user = user_read(intval($log['uid']));
                    if (!empty($user)) {
                        $users[] = array(
                            'uid' => intval($log['uid']),
                            'username' => $user['display_name'] ?? $user['username'],
                            'avatar_url' => $user['avatar_url'],
                            'gid' => intval(isset($user['gid']) ? $user['gid'] : 0),
                            'group_icon_class' => isset($user['group_icon_class']) ? $user['group_icon_class'] : '',
                            'group_color' => isset($user['group_color']) ? $user['group_color'] : '',
                            'checkin_time' => intval($log['checkin_time']),
                            'reward_amount' => intval($log['reward_amount']),
                            'credits' => intval($user[$creditsType] ?? 0),
                        );
                    }
                }
            }

            return array(
                'count' => intval($count),
                'users' => $users,
            );
        }, 'checkin');
    }

    /**
     * 获取用户最近签到记录
     * @param int $uid 用户ID
     * @param int $limit 返回记录数量
     * @return array 签到记录列表
     */
    public function getRecentRecords(int $uid, int $limit = 10): array {
        if ($uid <= 0) return array();

        $logs = db_find('xnx_checkin_log', array('uid' => $uid), array('checkin_date' => -1), 1, $limit);

        $records = array();
        if ($logs) {
            foreach ($logs as $log) {
                $records[] = array(
                    'checkin_date' => date('Ymd', $log['checkin_date']),
                    'mood' => isset($log['mood']) ? $log['mood'] : '',
                    'reward_amount' => intval($log['reward_amount']),
                    'continuous_days' => intval($log['continuous_days']),
                );
            }
        }

        return $records;
    }

    /**
     * 记录签到心情
     */
    public function recordMood(int $uid, string $mood, int $checkinDate): bool {
        if ($uid <= 0 || empty($mood)) return false;

        $validMoods = array('happy', 'calm', 'tired', 'sad', 'excited');
        if (!in_array($mood, $validMoods)) return false;

        $exists = db_find_one('xnx_checkin_mood', array('uid' => $uid, 'checkin_date' => $checkinDate));
        if (!empty($exists)) {
            db_update('xnx_checkin_mood', array('id' => $exists['id']), array('mood' => $mood));
        } else {
            db_insert('xnx_checkin_mood', array(
                'uid' => $uid,
                'mood' => $mood,
                'checkin_date' => $checkinDate,
                'checkin_time' => time(),
            ));
        }
        return true;
    }

    /**
     * 获取今日心情统计（60s 缓存，1次 GROUP BY 查询替代5次循环查库）
     */
    public function getMoodStats(): array {
        return CacheHelper::remember('mood_stats', 60, function() {
            $today = $this->getTodayDate();
            $validMoods = array('happy', 'calm', 'tired', 'sad', 'excited');
            $moodLabels = array(
                'happy' => '开心',
                'calm' => '平静',
                'tired' => '疲惫',
                'sad' => '难过',
                'excited' => '兴奋',
            );
            $moodEmojis = array(
                'happy' => '😊',
                'calm' => '😌',
                'tired' => '😴',
                'sad' => '😢',
                'excited' => '🤩',
            );

            // 用 db_find 查今日所有心情记录，PHP 端按 mood 分组计数（替代 GROUP BY mood + COUNT(*)）
            $todayMoods = db_find('xnx_checkin_mood', array('checkin_date' => intval($today)), array(), 1, 1000000);
            $moodCounts = array();
            if ($todayMoods) {
                foreach ($todayMoods as $row) {
                    $mood = $row['mood'];
                    if (!isset($moodCounts[$mood])) {
                        $moodCounts[$mood] = 0;
                    }
                    $moodCounts[$mood]++;
                }
            }

            $stats = array();
            $total = 0;
            foreach ($validMoods as $mood) {
                $count = isset($moodCounts[$mood]) ? $moodCounts[$mood] : 0;
                $stats[] = array(
                    'mood' => $mood,
                    'label' => $moodLabels[$mood],
                    'emoji' => $moodEmojis[$mood],
                    'count' => $count,
                );
                $total += $count;
            }

            return array(
                'total' => $total,
                'moods' => $stats,
            );
        }, 'checkin');
    }

    private function beginTransaction(): void {
        $this->db->exec("START TRANSACTION");
    }

    private function commit(): void {
        $this->db->exec("COMMIT");
    }

    private function rollback(): void {
        $this->db->exec("ROLLBACK");
    }
}
