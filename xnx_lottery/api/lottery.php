<?php
// plugin/xnx_lottery/api/lottery.php
// xnx_lottery 插件 API 路由文件
// 由 bootstrap.php 在插件路由分发时 include
// 可用变量：$db, $conf, $apiAuth, $apiApp, $apiAppServerAuth, $segments, $method, $ip, $authUser

// 加载插件 Service 类（API 模式下 _include 编译机制可能未合并插件 hook）
if (!class_exists('LotteryService')) {
    include_once APP_PATH . 'plugin/xnx_lottery/model/LotteryService.php';
}

// 加载插件语言包到 $_SERVER['lang']（API 模式下未走 index.inc.php 的语言加载流程，
// 插件 lang hook 不会执行，需手动加载确保 Service 内部 lang() 调用可读）
if (!isset($_SERVER['lang']['xnx_lottery_join_success'])) {
    $_langName = isset($conf['lang']) && in_array($conf['lang'], array('zh-cn', 'zh-tw', 'en-us'), true) ? $conf['lang'] : 'zh-cn';
    $_langFile = APP_PATH . 'plugin/xnx_lottery/lang/' . $_langName . '.php';
    if (is_file($_langFile)) {
        $_pluginLang = include $_langFile;
        if (is_array($_pluginLang)) {
            $_SERVER['lang'] = array_merge($_SERVER['lang'] ?? [], $_pluginLang);
        }
    }
}

$action = $segments[1] ?? '';

switch ($action) {
    case 'participate':
        // POST /lottery/participate - 参与帖子抽奖
        if ($method !== 'POST') {
            ApiResponse::error(405, 'Method not allowed');
        }
        if (!$authUser) {
            ApiResponse::error(401, 'Authentication required');
        }

        $tid = intval($_POST['tid'] ?? 0);
        if ($tid <= 0) {
            ApiResponse::validationError('tid is required');
        }

        // Service 内部按 uid 查用户组并校验版块阅读权限
        $result = LotteryService::joinThreadLottery($tid, intval($authUser['uid']));

        if (empty($result['ok'])) {
            ApiResponse::error(400, $result['message']);
        }

        ApiResponse::success([
            'tid' => $tid,
            'uid' => intval($authUser['uid']),
            'message' => $result['message'],
        ]);
        break;

    case 'records':
        // GET /lottery/records - 查询抽奖参与记录（自己的，可按帖子筛选）
        if ($method !== 'GET') {
            ApiResponse::error(405, 'Method not allowed');
        }
        if (!$authUser) {
            ApiResponse::error(401, 'Authentication required');
        }

        $tid = intval($_GET['tid'] ?? 0);
        $page = max(1, intval($_GET['page'] ?? 1));
        $pagesize = min(100, max(1, intval($_GET['pagesize'] ?? 20)));

        // 构建过滤条件：默认查询自己的参与记录
        $filter = ['uid' => intval($authUser['uid'])];
        // 指定 tid 时，按帖子对应的活动筛选
        if ($tid > 0) {
            $activity = LotteryService::getActivityByTid($tid);
            if (empty($activity)) {
                ApiResponse::success([
                    'list' => [],
                    'total' => 0,
                    'page' => $page,
                    'pagesize' => $pagesize,
                ]);
            }
            $filter['activity_id'] = intval($activity['id']);
        }

        $result = LotteryService::getThreadParticipants($page, $pagesize, $filter);

        ApiResponse::success([
            'list' => $result['list'],
            'total' => $result['total'],
            'page' => $page,
            'pagesize' => $pagesize,
        ]);
        break;

    case 'winners':
        // GET /lottery/winners - 查询中奖者列表（公开接口，无需鉴权）
        if ($method !== 'GET') {
            ApiResponse::error(405, 'Method not allowed');
        }

        $tid = intval($_GET['tid'] ?? 0);
        if ($tid <= 0) {
            ApiResponse::validationError('tid is required');
        }

        // 获取活动
        $activity = LotteryService::getActivityByTid($tid);
        if (empty($activity)) {
            ApiResponse::error(404, lang('xnx_lottery_activity_not_found'));
        }

        $winners = array();
        if (intval($activity['status']) !== 0) {
            foreach (LotteryService::getActivityWinners(intval($activity['id'])) as $_w) {
                $_pd = json_decode($_w['prize_data'], true);
                if (!is_array($_pd)) $_pd = array();
                if (!isset($_pd['type'])) $_pd['type'] = $_w['prize_type'];
                $winners[] = array(
                    'uid' => intval($_w['uid']),
                    'prize_type' => $_w['prize_type'],
                    'prize_name' => LotteryService::formatPrizeName($_pd),
                    'create_date' => intval($_w['create_date']),
                );
            }
        }

        ApiResponse::success([
            'tid' => $tid,
            'activity' => [
                'id' => intval($activity['id']),
                'status' => intval($activity['status']),
                'winner_count' => intval($activity['winner_count']),
                'participants_count' => intval($activity['participants_count']),
            ],
            'winners' => $winners,
        ]);
        break;

    default:
        ApiResponse::error(404, 'Endpoint not found');
}
