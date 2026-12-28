<?php

/**
 * 打赏插件 Service
 * 严格遵循框架 CreditsService 规范，使用事务保证原子性
 */

!defined('DEBUG') AND exit('Access Denied.');

class LaityTipService
{
    const PLUGIN = 'laity_tip';
    const STATUS_ACTIVE = 1;
    const STATUS_REVOKED = 0;
    const STATUS_PROCESSING = 3;
    const STATUS_FAILED = 4;
    const STATUS_REVOKING = 5;

    /**
     * 缓存 key 注册
     */
    public static function registerCacheKeys()
    {
        if (!class_exists('CacheHelper', false)) return;
        CacheHelper::registerKeys(self::PLUGIN, array(
            'thread_total' => array(60, '帖子打赏总额'),
            'thread_count' => array(60, '帖子打赏次数'),
            'thread_top'   => array(60, '帖子打赏榜 Top N'),
            'thread_rank'  => array(300, '单帖打赏榜'),
            'sender_rank'  => array(300, '全站达人榜'),
            'receiver_rank'=> array(300, '收赏达人榜'),
        ));
    }

    /* ====================== 设置 ====================== */

    /**
     * 取设置并强制 normalize 所有 array 字段
     * 关键：防止脏数据（string/null 类型的 gids）触发 in_array() TypeError
     */
    public static function getSettings()
    {
        static $registered = false; if (!$registered) { $registered = true; self::registerCacheKeys(); }
        $s = setting_get('laity_tip');
        if (!is_array($s)) $s = array();
        $defaults = array(
            'enabled' => 1,
            'credit_type' => 'credits',
            'min_amount' => 1,
            'max_amount' => 10000,
            'daily_limit' => 0,
            'preset_amounts' => array(1, 5, 10, 50, 100),
            'message_enabled' => 1,
            'message_max_len' => 50,
            'cooldown_seconds' => 60,
            'thread_age_min_minutes' => 5,
            'self_tip_allowed' => 0,
            'sender_gids' => array(),
            'receiver_gids' => array(),
            'leaderboard_count' => 5,
            'show_in_thread' => 1,
            'show_button_on_thread' => 1,
            'enable_ranking_page' => 1,
            'ranking_page_size' => 20,
        );
        foreach ($defaults as $k => $v) {
            if (!array_key_exists($k, $s)) {
                $s[$k] = $v;
            }
        }
        if (!in_array(isset($s['credit_type']) ? $s['credit_type'] : '', array('credits', 'golds', 'rmbs'), true)) $s['credit_type'] = 'credits';
        // **关键** 强制 normalize 所有 array 字段，杜绝 string/null 触发 in_array/implode TypeError
        $s['sender_gids']   = self::normalizeGids(isset($s['sender_gids']) ? $s['sender_gids'] : array());
        $s['receiver_gids'] = self::normalizeGids(isset($s['receiver_gids']) ? $s['receiver_gids'] : array());
        $s['preset_amounts']= self::normalizePresets(isset($s['preset_amounts']) ? $s['preset_amounts'] : array());
        return $s;
    }

    /**
     * 把任意输入（array / string "1,2,3" / int / null）规范化为 gid 数组
     */
    public static function normalizeGids($val)
    {
        if (is_array($val)) {
            $arr = $val;
        } elseif (is_string($val) && $val !== '') {
            $arr = explode(',', $val);
        } elseif (is_int($val) || is_float($val)) {
            $arr = array($val);
        } else {
            return array();
        }
        $out = array();
        foreach ($arr as $v) {
            if (!is_scalar($v)) continue;
            $gid = intval($v);
            if ($gid > 0) $out[$gid] = $gid; // 用 gid 做 key 去重
        }
        return array_values($out);
    }

    /**
     * 把任意输入规范化为正整数金额数组
     */
    public static function normalizePresets($val)
    {
        if (is_string($val) && $val !== '') {
            $arr = explode(',', $val);
        } elseif (is_array($val)) {
            $arr = $val;
        } elseif (is_int($val) || is_float($val)) {
            $arr = array($val);
        } elseif ($val === array() || $val === '') {
            return array(); // 后台清空预设金额时保持为空，不恢复默认
        } else {
            return array(1, 5, 10, 50, 100);
        }
        $out = array();
        foreach ($arr as $v) {
            if (!is_scalar($v)) continue;
            $n = intval($v);
            if ($n > 0) $out[] = $n;
            if (count($out) >= 12) break; // 上限 12 个
        }
        return $out; // 全部无效/清空时保持为空
    }

    public static function saveSettings($input)
    {
        if (!is_array($input)) $input = array();
        $s = self::getSettings();
        // 类型守卫：字段被构造成数组时 intval(array) 在 PHP8 直接 TypeError 导致保存失败
        $int = function ($key, $def) use ($input) {
            $v = isset($input[$key]) ? $input[$key] : $def;
            return is_scalar($v) ? intval($v) : intval($def);
        };
        $bool = function ($key) use ($input) {
            return !empty($input[$key]) && is_scalar($input[$key]) ? 1 : 0;
        };
        $creditType = isset($input['credit_type']) && is_scalar($input['credit_type'])
            ? strtolower(trim((string)$input['credit_type'])) : 'credits';
        $s['enabled']               = $bool('enabled');
        $s['credit_type']           = in_array($creditType, array('credits', 'golds', 'rmbs'), true) ? $creditType : 'credits';
        $s['min_amount']            = max(1, min(100000000, $int('min_amount', 1)));
        $s['max_amount']            = max($s['min_amount'], min(100000000, $int('max_amount', 10000)));
        $s['daily_limit']           = max(0, min(100000000, $int('daily_limit', 0)));
        $s['message_enabled']       = $bool('message_enabled');
        $s['message_max_len']       = max(0, min(255, $int('message_max_len', 50)));
        $s['cooldown_seconds']      = max(0, min(86400, $int('cooldown_seconds', 60)));
        $s['thread_age_min_minutes']= max(0, min(525600, $int('thread_age_min_minutes', 5)));
        $s['self_tip_allowed']      = 0; // 自打赏一律拦截，开关已停用
        $s['show_in_thread']        = $bool('show_in_thread');
        $s['show_button_on_thread'] = $bool('show_button_on_thread');
        $s['enable_ranking_page']   = $bool('enable_ranking_page');
        $s['leaderboard_count']     = max(1, min(50, $int('leaderboard_count', 5))); // 至少显示 1 条，0 会导致有打赏却榜单为空
        $s['ranking_page_size']     = max(5, min(100, $int('ranking_page_size', 20)));

        // 预设金额
        $presets = array();
        if (!empty($input['preset_amounts']) && is_array($input['preset_amounts'])) {
            foreach ($input['preset_amounts'] as $v) {
                if (!is_scalar($v)) continue;
                $n = intval($v);
                if ($n > 0) $presets[$n] = $n;
            }
            ksort($presets);
            $presets = array_values(array_slice($presets, 0, 6));
        }
        $s['preset_amounts'] = $presets;

        // 用户组
        $s['sender_gids']   = self::normalizeGids(isset($input['sender_gids']) ? $input['sender_gids'] : array());
        $s['receiver_gids'] = self::normalizeGids(isset($input['receiver_gids']) ? $input['receiver_gids'] : array());

        try {
            // setting_set 底层 db_replace 返回 last_insert_id，kv 表无自增主键时成功也返回 0，
            // 只有严格 FALSE 才是失败；按真值判断会把保存成功误报为失败
            if (setting_set('laity_tip', $s) === false) {
                throw new RuntimeException('setting_set returned false');
            }
        } catch (Throwable $e) {
            @error_log('[laity_tip] saveSettings_setting_set_failed: ' . $e->getMessage());
            throw $e;
        }
        if (class_exists('CacheHelper', false)) {
            try {
                CacheHelper::pluginDeletePrefix(self::PLUGIN);
            } catch (Throwable $e) {
                @error_log('[laity_tip] saveSettings_cache_clear_failed: ' . $e->getMessage());
            }
        }
        return $s;
    }

    /* ====================== 校验 ====================== */

    public static function validateTip($fromUid, $toUid, $tid, $amount, $gid = 0)
    {
        // 防御：tid 必须 > 0
        $tid = intval($tid);
        if ($tid <= 0) {
            return array('code' => -1, 'message' => lang('laity_tip_thread_not_found'));
        }
        try {
            $s = self::getSettings();
        } catch (Throwable $e) {
            @error_log('[laity_tip] getSettings_throwable: ' . $e->getMessage());
            return array('code' => -1, 'message' => lang('laity_tip_send_failed'));
        }

        if (empty($s['enabled'])) {
            return array('code' => -1, 'message' => lang('laity_tip_disabled'));
        }
        if ($fromUid <= 0) {
            return array('code' => -2, 'message' => lang('laity_tip_login_required'));
        }
        if ($fromUid == $toUid) { // 自打赏一律拦截：不销毁积分、不计榜单
            return array('code' => -3, 'message' => lang('laity_tip_self_not_allowed'));
        }
        // sender_gids 已是 array（getSettings 已 normalize）
        $senderGids = is_array($s['sender_gids']) ? $s['sender_gids'] : array();
        if (!empty($senderGids) && !in_array(intval($gid), $senderGids, true)) {
            return array('code' => -4, 'message' => lang('laity_tip_group_not_allowed'));
        }
        if ($toUid > 0 && !empty($s['receiver_gids'])) {
            try {
                // 使用业务层 user_read（含 display_name 派生字段）。
                // 修复历史 Bug：原本三元两个分支都写 user_read，是无意义死代码。
                $receiver = user_read($toUid);
            } catch (Throwable $e) {
                @error_log('[laity_tip] user_read_throwable: ' . $e->getMessage());
                $receiver = false;
            }
            if (!$receiver) {
                return array('code' => -5, 'message' => lang('laity_tip_receiver_not_found'));
            }
            // receiver_gids 已是 array（getSettings 已 normalize）
            $receiverGids = is_array($s['receiver_gids']) ? $s['receiver_gids'] : array();
            if (!empty($receiverGids) && !in_array(intval($receiver['gid']), $receiverGids, true)) {
                return array('code' => -6, 'message' => lang('laity_tip_receiver_group_not_allowed'));
            }
        }
        try {
            // 修复历史 Bug：原本三元两个分支都写 thread_read，是无意义死代码。
            $thread = function_exists('thread__read') ? thread__read($tid) : thread_read($tid);
        } catch (Throwable $e) {
            @error_log('[laity_tip] thread_read_throwable: ' . $e->getMessage());
            $thread = false;
        }
        if (!$thread) {
            return array('code' => -7, 'message' => lang('laity_tip_thread_not_found'));
        }
        if (!empty($thread['is_deleted'])) {
            return array('code' => -7, 'message' => lang('laity_tip_thread_not_found'));
        }
        if (!empty($thread['fid']) && function_exists('forum_access_user') && !forum_access_user(intval($thread['fid']), intval($gid), 'allowread')) {
            return array('code' => -7, 'message' => lang('laity_tip_thread_not_found'));
        }
        if (!empty($thread['closed']) || (isset($thread['audit_status']) && $thread['audit_status'] != 1)) {
            return array('code' => -8, 'message' => lang('laity_tip_thread_locked'));
        }
        // 帖子发布时间限制：0=不限。
        // 不再依赖某个版本 thread_read() 是否返回 create_date，统一由服务层兜底读取。
        $minAge = max(0, intval($s['thread_age_min_minutes']));
        if ($minAge > 0) {
            $threadCreateTime = self::getThreadCreateTime($tid, $thread);
            if ($threadCreateTime <= 0) {
                // 无法取得发布时间时拒绝，而不是把时间 0 当成“很老的帖子”。
                return array('code' => -9, 'message' => lang('laity_tip_thread_age_unavailable'));
            }
            $ageSec = max(0, time() - $threadCreateTime);
            if ($ageSec < ($minAge * 60)) {
                $remainMinutes = max(1, (int)ceil((($minAge * 60) - $ageSec) / 60));
                return array('code' => -9, 'message' => lang('laity_tip_thread_too_new', array('min' => $minAge, 'remain' => $remainMinutes)));
            }
        }
        $amount = intval($amount);
        $minAmount = intval($s['min_amount']);
        $maxAmount = intval($s['max_amount']);
        if ($amount < $minAmount) {
            return array('code' => -10, 'message' => lang('laity_tip_amount_too_small', array('min' => $minAmount)));
        }
        if ($amount > $maxAmount) {
            return array('code' => -11, 'message' => lang('laity_tip_amount_too_large', array('max' => $maxAmount)));
        }
        $dailyLimit = intval($s['daily_limit']);
        if ($dailyLimit > 0) {
            try {
                $today = self::getUserDailyTotal($fromUid);
            } catch (Throwable $e) {
                @error_log('[laity_tip] daily_total_throwable: ' . $e->getMessage());
                return array('code' => -15, 'message' => lang('laity_tip_check_failed'));
            }
            if (($today + $amount) > $dailyLimit) {
                return array('code' => -12, 'message' => lang('laity_tip_daily_limit_exceed', array('limit' => $dailyLimit)));
            }
        }
        $cooldown = intval($s['cooldown_seconds']);
        if ($cooldown > 0) {
            try {
                $last = self::getLastTipTime($fromUid, $tid);
            } catch (Throwable $e) {
                @error_log('[laity_tip] last_tip_throwable: ' . $e->getMessage());
                return array('code' => -15, 'message' => lang('laity_tip_check_failed'));
            }
            if ($last > 0 && (time() - $last) < $cooldown) {
                $remain = $cooldown - (time() - $last);
                return array('code' => -13, 'message' => lang('laity_tip_cooldown', array('seconds' => intval($remain))));
            }
        }
        // 余额（通过 CreditsService 检查）
        $creditType = !empty($s['credit_type']) ? $s['credit_type'] : 'credits';
        try {
            $balance = self::getUserCreditsStrict($fromUid, $creditType);
        } catch (Throwable $e) {
            @error_log('[laity_tip] get_balance_throwable: ' . $e->getMessage());
            return array('code' => -15, 'message' => lang('laity_tip_check_failed'));
        }
        if ($balance < $amount) {
            return array('code' => -14, 'message' => lang('laity_tip_insufficient_balance'));
        }
        return array('code' => 0, 'data' => array('thread' => $thread, 'amount' => $amount, 'credit_type' => $creditType));
    }

    public static function getUserCredits($uid, $creditType = 'credits')
    {
        global $db, $conf;
        if (!class_exists('CreditsService', false)) {
            include_once APP_PATH . 'lib/CreditsService.php';
        }
        try {
            $cs = new CreditsService($db, $conf);
            $bal = $cs->get(intval($uid), $creditType);
            if (is_array($bal) && isset($bal['balance'])) {
                return intval($bal['balance']);
            }
            return 0;
        } catch (Throwable $e) {
            @error_log('[laity_tip] getUserCredits_throwable: ' . $e->getMessage());
            return 0;
        }
    }

    /** 严格版余额查询：失败抛异常，供校验 fail-closed 使用 */
    public static function getUserCreditsStrict($uid, $creditType = 'credits')
    {
        global $db, $conf;
        if (!class_exists('CreditsService', false)) include_once APP_PATH . 'lib/CreditsService.php';
        $cs = new CreditsService($db, $conf);
        $bal = $cs->get(intval($uid), $creditType);
        if (!is_array($bal) || !isset($bal['balance'])) throw new RuntimeException('balance query failed');
        return intval($bal['balance']);
    }

    /* ====================== 打赏事务 ====================== */

    public static function tip($fromUid, $toUid, $tid, $pid, $amount, $message, $gid = 0, $idemKey = '')
    {
        $lockKey = 'laity_tip_u_' . intval($fromUid);
        if (!self::acquireLock($lockKey)) return array('code' => -16, 'message' => lang('laity_tip_send_failed'));
        try { return self::tipLocked($fromUid, $toUid, $tid, $pid, $amount, $message, $gid, $idemKey); }
        finally { self::releaseLock($lockKey); }
    }
    private static function acquireLock($key, $timeout = 5) {
        global $db;
        try {
            if (empty($db->wlink) && method_exists($db, 'connect_master')) $db->connect_master();
            if (empty($db->wlink)) return false;
            $stmt = $db->wlink->prepare('SELECT GET_LOCK(?, ?) AS lk');
            $stmt->execute(array($key, intval($timeout)));
            $row = $stmt->fetch(PDO::FETCH_ASSOC); $stmt->closeCursor();
            return !empty($row) && intval($row['lk']) === 1;
        } catch (Throwable $e) { @error_log('[laity_tip] GET_LOCK failed: ' . $e->getMessage()); return false; }
    }
    private static function releaseLock($key) {
        global $db;
        try { if (!empty($db->wlink)) { $stmt = $db->wlink->prepare('SELECT RELEASE_LOCK(?)'); $stmt->execute(array($key)); $stmt->closeCursor(); } }
        catch (Throwable $e) { @error_log('[laity_tip] RELEASE_LOCK failed: ' . $e->getMessage()); }
    }

    /** 补偿失败入对账队列；入队也失败只记日志 */
    public static function enqueuePending($tipId, $uid, $creditType, $amount, $action, $event, $reason)
    {
        global $time;
        try {
            return db_insert('laity_tip_pending', array(
                'tip_id' => intval($tipId), 'uid' => intval($uid),
                'credit_type' => (string)$creditType, 'amount' => intval($amount),
                'action' => ($action === 'sub' ? 'sub' : 'add'), 'event' => (string)$event,
                'reason' => mb_substr((string)$reason, 0, 255), 'status' => 0,
                'retry_count' => 0, 'create_date' => $time, 'update_date' => $time,
            ));
        } catch (Throwable $e) {
            @error_log('[laity_tip] enqueue_pending_failed: ' . $e->getMessage());
            return false;
        }
    }

    /** 执行一笔积分变动并校验实际额；成功 true，失败 false（不做补偿） */
    private static function creditMove($cs, $uid, $creditType, $amount, $event, $isAdd)
    {
        try {
            $res = $isAdd ? $cs->add(intval($uid), $creditType, intval($amount), $event, -1)
                          : $cs->sub(intval($uid), $creditType, intval($amount), $event, -1);
        } catch (Throwable $e) {
            @error_log('[laity_tip] credit_move_throwable: ' . $e->getMessage());
            return array('ok' => false, 'actual' => 0, 'message' => '');
        }
        $actual = isset($res['change']) ? abs(intval($res['change'])) : 0;
        if (empty($res['ok'])) return array('ok' => false, 'actual' => $actual, 'message' => isset($res['message']) ? $res['message'] : '');
        if (isset($res['change']) && $actual !== intval($amount)) return array('ok' => false, 'actual' => $actual, 'message' => '');
        return array('ok' => true, 'actual' => $actual, 'message' => '', 'balance' => isset($res['balance']) ? intval($res['balance']) : 0);
    }

    /** 补偿一笔变动：失败入对账队列 */
    private static function compensate($cs, $tipId, $uid, $creditType, $amount, $event, $isAdd, $reason)
    {
        if (intval($amount) <= 0) return true;
        $r = self::creditMove($cs, $uid, $creditType, $amount, $event, $isAdd);
        if ($r['ok']) return true;
        // 部分变动：差额入队
        $diff = intval($amount) - intval($r['actual']);
        if ($diff !== 0) self::enqueuePending($tipId, $uid, $creditType, abs($diff), $diff > 0 ? ($isAdd ? 'add' : 'sub') : ($isAdd ? 'sub' : 'add'), $event, $reason);
        return false;
    }

    private static function tipLocked($fromUid, $toUid, $tid, $pid, $amount, $message, $gid = 0, $idemKey = '')
    {
        global $db, $conf, $time;
        $idemKey = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$idemKey);
        if (strlen($idemKey) > 64) $idemKey = substr($idemKey, 0, 64);
        if ($idemKey === '') $idemKey = 'srv_' . intval($fromUid) . '_' . $time . '_' . mt_rand(100000, 999999);

        // 幂等：同 key 已有记录直接返回既有结果，防顺序重试重复打赏
        try {
            $exist = db_find_one('laity_tip', array('idem_key' => $idemKey));
        } catch (Throwable $e) { $exist = null; }
        if (is_array($exist) && !empty($exist)) {
            if (intval($exist['from_uid']) !== intval($fromUid)) return array('code' => -17, 'message' => lang('laity_tip_send_failed'));
            $st = intval($exist['status']);
            if ($st === self::STATUS_ACTIVE || $st === self::STATUS_REVOKED) {
                return array('code' => 0, 'tip_id' => intval($exist['id']), 'duplicate' => 1);
            }
            if ($st === self::STATUS_PROCESSING || $st === self::STATUS_REVOKING) {
                return array('code' => -17, 'message' => lang('laity_tip_processing'));
            }
            return array('code' => -17, 'message' => lang('laity_tip_send_failed'));
        }

        $check = self::validateTip($fromUid, $toUid, $tid, $amount, $gid);
        if ($check['code'] !== 0) return $check;
        $amount = intval($check['data']['amount']);
        $creditType = $check['data']['credit_type'];
        $message = self::sanitizeMessage($message);

        if (!class_exists('CreditsService', false)) include_once APP_PATH . 'lib/CreditsService.php';
        try { $cs = new CreditsService($db, $conf); }
        catch (Throwable $e) {
            @error_log('[laity_tip] cs_construct_failed: ' . $e->getMessage());
            return array('code' => -150, 'message' => lang('laity_tip_send_failed'));
        }
        $sendEvent = 'laity_tip_send'; $receiveEvent = 'laity_tip_receive';

        // 先落处理中记录（幂等键唯一），再动钱；崩溃后后台对账可见
        try {
            $tipId = db_insert('laity_tip', array(
                'tid' => intval($tid), 'pid' => intval($pid),
                'from_uid' => intval($fromUid), 'to_uid' => intval($toUid),
                'credits' => $amount, 'credit_type' => $creditType,
                'message' => $message, 'status' => self::STATUS_PROCESSING,
                'idem_key' => $idemKey, 'create_date' => $time,
            ));
        } catch (Throwable $e) {
            @error_log('[laity_tip] insert_throwable: ' . $e->getMessage());
            // 唯一键冲突 = 并发同 key，按既有结果返回
            try { $exist = db_find_one('laity_tip', array('idem_key' => $idemKey)); } catch (Throwable $e2) { $exist = null; }
            if (is_array($exist) && !empty($exist) && intval($exist['from_uid']) === intval($fromUid)) {
                return intval($exist['status']) === self::STATUS_ACTIVE
                    ? array('code' => 0, 'tip_id' => intval($exist['id']), 'duplicate' => 1)
                    : array('code' => -17, 'message' => lang('laity_tip_processing'));
            }
            return array('code' => -102, 'message' => lang('laity_tip_record_failed'));
        }
        if (!$tipId) return array('code' => -102, 'message' => lang('laity_tip_record_failed'));
        $failRecord = function () use ($tipId) {
            try { db_update('laity_tip', array('id' => intval($tipId), 'status' => self::STATUS_PROCESSING), array('status' => self::STATUS_FAILED)); } catch (Throwable $e) {}
        };

        // 1) 扣款
        $sub = self::creditMove($cs, $fromUid, $creditType, $amount, $sendEvent, false);
        if (!$sub['ok']) {
            if ($sub['actual'] > 0) self::compensate($cs, $tipId, $fromUid, $creditType, $sub['actual'], $sendEvent . '_rollback', true, '打赏扣款金额异常回滚');
            $failRecord();
            return array('code' => -100, 'message' => $sub['message'] !== '' ? $sub['message'] : lang('laity_tip_deduct_failed'));
        }
        // 2) 入账
        $add = self::creditMove($cs, $toUid, $creditType, $amount, $receiveEvent, true);
        if (!$add['ok']) {
            if ($add['actual'] > 0) self::compensate($cs, $tipId, $toUid, $creditType, $add['actual'], $receiveEvent . '_rollback', false, '打赏入账金额异常回滚');
            self::compensate($cs, $tipId, $fromUid, $creditType, $amount, $sendEvent . '_rollback', true, '打赏入账失败退回打赏人');
            $failRecord();
            return array('code' => -101, 'message' => $add['message'] !== '' ? $add['message'] : lang('laity_tip_increase_failed'));
        }
        // 3) 置为有效
        try {
            $done = db_update('laity_tip', array('id' => intval($tipId), 'status' => self::STATUS_PROCESSING), array('status' => self::STATUS_ACTIVE));
        } catch (Throwable $e) { $done = false; }
        if (!$done) {
            // 钱已到账但状态未更新：入对账队列提醒后台核对，不重复动钱
            self::enqueuePending($tipId, $fromUid, $creditType, 0, 'add', 'laity_tip_status_fix', '打赏已扣款入账但记录状态更新失败，请后台核对后将记录置为有效');
            @error_log('[laity_tip] activate_failed tip_id=' . intval($tipId));
        }

        // 4) 通知：系统通知（from_uid=0 + type=system，与 laity_gift/vanity/verify 一致）。
        //    旧版用 from_uid=打赏人 + 未注册 type=laity_tip，核心消息页模板对非 system 类型
        //    只显示兜底标签「通知」+帖子标题链接、头像/名字显示打赏人，看起来像用户通知，
        //    金额文案也不展示。改系统通知后显示铃铛图标+「系统」+完整文案，归系统 tab。
        //    写清谁打赏了哪个帖子、多少货币（货币名按后台设置动态显示），有留言附留言。
        //    点击跳转由核心 notify_format 按 tid/pid 生成帖子链接并定位楼层（pid 为首楼）。
        //    文案存纯文本（去标签/控制字符、标题截断），核心通知页输出时 htmlspecialchars 转义。
        try {
            $from = user_read($fromUid);
            $fromName = $from ? (!empty($from['display_name']) ? $from['display_name'] : (!empty($from['username']) ? $from['username'] : ('UID ' . intval($fromUid)))) : ('UID ' . intval($fromUid));
            $fromName = self::notifyPlainText($fromName, 30);
            if ($fromName === '') $fromName = 'UID ' . intval($fromUid);
            $subject = '';
            try {
                $thread = function_exists('thread__read') ? thread__read($tid) : thread_read($tid);
                if (is_array($thread) && isset($thread['subject'])) $subject = self::notifyPlainText($thread['subject'], 30);
            } catch (Throwable $e) { $subject = ''; }
            if ($subject === '') $subject = lang('laity_tip_notify_subject_fallback');
            $content = lang('laity_tip_notify_content', array(
                'user' => $fromName,
                'subject' => $subject,
                'amount' => number_format(intval($amount)),
                'label' => self::getCreditLabel($creditType),
            ));
            $notifyMessage = self::notifyPlainText($message, 100);
            if ($notifyMessage !== '') {
                $content .= lang('laity_tip_notify_message', array('message' => $notifyMessage));
            }
            if (function_exists('notify_create')) {
                notify_create(intval($toUid), 0, 'system', intval($tid), intval($pid), $content, array('message' => $content, 'icon' => 'ti-coin'));
            }
        } catch (Throwable $e) { @error_log('[laity_tip] notify_failed: ' . $e->getMessage()); }

        try { self::clearThreadCache($tid); self::clearUserCache($fromUid, $toUid); }
        catch (Throwable $e) { @error_log('[laity_tip] clear_cache_failed: ' . $e->getMessage()); }

        return array('code' => 0, 'tip_id' => intval($tipId), 'balance' => isset($sub['balance']) ? intval($sub['balance']) : 0);
    }

    /* ====================== 对账队列 ====================== */
    public static function getPendingList($page = 1, $pagesize = 20)
    {
        $page = max(1, intval($page)); $pagesize = max(1, min(100, intval($pagesize)));
        try {
            $total = intval(db_count('laity_tip_pending', array('status' => 0)));
            $list = db_find('laity_tip_pending', array('status' => 0), array('id' => -1), $page, $pagesize, 'id');
        } catch (Throwable $e) {
            @error_log('[laity_tip] pending_list_failed: ' . $e->getMessage());
            return array('list' => array(), 'total' => 0);
        }
        return array('list' => is_array($list) ? $list : array(), 'total' => $total);
    }
    public static function getStaleProcessing($minutes = 10)
    {
        global $time;
        try {
            $rows = db_sql_find("SELECT * FROM " . $GLOBALS['db']->tablepre . "laity_tip WHERE status IN (" . self::STATUS_PROCESSING . "," . self::STATUS_REVOKING . ") AND create_date<" . intval($time - $minutes * 60) . " ORDER BY id DESC LIMIT 50");
            return is_array($rows) ? $rows : array();
        } catch (Throwable $e) { return array(); }
    }
    /** 后台重试一笔待对账；amount=0 的状态核对项直接标记完成（不自动动钱） */
    public static function retryPending($pendingId)
    {
        global $db, $conf, $time;
        try { $row = db_find_one('laity_tip_pending', array('id' => intval($pendingId))); }
        catch (Throwable $e) { $row = null; }
        if (!is_array($row) || empty($row)) return array('code' => -1, 'message' => lang('laity_tip_not_found'));
        if (intval($row['status']) !== 0) return array('code' => -2, 'message' => lang('laity_tip_pending_done'));
        // CAS 占位防并发重复重试
        try { $claimed = db_update('laity_tip_pending', array('id' => intval($row['id']), 'status' => 0), array('status' => 2, 'update_date' => $time)); }
        catch (Throwable $e) { $claimed = false; }
        if (!$claimed) return array('code' => -2, 'message' => lang('laity_tip_pending_done'));
        $restore = function () use ($row, $time) {
            try { db_update('laity_tip_pending', array('id' => intval($row['id']), 'status' => 2), array('status' => 0, 'retry_count' => intval($row['retry_count']) + 1, 'update_date' => $time)); } catch (Throwable $e) {}
        };
        if (intval($row['amount']) <= 0) {
            // 状态核对项：尝试把对应记录置为有效后标记完成
            if (intval($row['tip_id']) > 0) {
                try { db_update('laity_tip', array('id' => intval($row['tip_id']), 'status' => self::STATUS_PROCESSING), array('status' => self::STATUS_ACTIVE)); } catch (Throwable $e) {}
            }
            try { db_update('laity_tip_pending', array('id' => intval($row['id']), 'status' => 2), array('status' => 1, 'retry_count' => intval($row['retry_count']) + 1, 'update_date' => $time)); } catch (Throwable $e) {}
            return array('code' => 0, 'message' => lang('laity_tip_pending_ok'));
        }
        if (!class_exists('CreditsService', false)) include_once APP_PATH . 'lib/CreditsService.php';
        try { $cs = new CreditsService($db, $conf); }
        catch (Throwable $e) { $restore(); return array('code' => -3, 'message' => lang('laity_tip_pending_retry_failed')); }
        $r = self::creditMove($cs, $row['uid'], $row['credit_type'], $row['amount'], $row['event'], $row['action'] === 'add');
        if (!$r['ok']) {
            if ($r['actual'] > 0) {
                // 部分成功：剩余金额更新回队列
                try { db_update('laity_tip_pending', array('id' => intval($row['id']), 'status' => 2), array('status' => 0, 'amount' => abs(intval($row['amount']) - $r['actual']), 'retry_count' => intval($row['retry_count']) + 1, 'update_date' => $time)); } catch (Throwable $e) {}
            } else $restore();
            return array('code' => -3, 'message' => $r['message'] !== '' ? $r['message'] : lang('laity_tip_pending_retry_failed'));
        }
        try { db_update('laity_tip_pending', array('id' => intval($row['id']), 'status' => 2), array('status' => 1, 'retry_count' => intval($row['retry_count']) + 1, 'update_date' => $time)); } catch (Throwable $e) {}
        return array('code' => 0, 'message' => lang('laity_tip_pending_ok'));
    }

    public static function revoke($tipId, $reason = '')
    {
        global $db, $conf, $time;
        try { $tip = self::getById($tipId); }
        catch (Throwable $e) { return array('code' => -1, 'message' => lang('laity_tip_not_found')); }
        if (!$tip) return array('code' => -1, 'message' => lang('laity_tip_not_found'));
        if (intval($tip['status']) === self::STATUS_REVOKED) return array('code' => -2, 'message' => lang('laity_tip_already_revoked'));
        if (intval($tip['status']) !== self::STATUS_ACTIVE) return array('code' => -2, 'message' => lang('laity_tip_processing'));
        $creditType = !empty($tip['credit_type']) ? $tip['credit_type'] : 'credits';
        $amount = intval($tip['credits']);
        if (!class_exists('CreditsService', false)) include_once APP_PATH . 'lib/CreditsService.php';
        try { $cs = new CreditsService($db, $conf); }
        catch (Throwable $e) { return array('code' => -150, 'message' => lang('laity_tip_update_failed')); }

        // CAS 占位为撤销中，防并发重复撤销
        $reasonClean = mb_substr(trim((string)$reason), 0, 100);
        $newMessage = mb_substr($tip['message'] . ' [REVOKED:' . $reasonClean . ']', 0, 255);
        try { $claimed = db_update('laity_tip', array('id' => intval($tip['id']), 'status' => self::STATUS_ACTIVE), array('status' => self::STATUS_REVOKING, 'message' => $newMessage)); }
        catch (Throwable $e) { $claimed = false; }
        if (!$claimed) return array('code' => -2, 'message' => lang('laity_tip_already_revoked'));
        $restoreClaim = function () use ($tip) {
            try { db_update('laity_tip', array('id' => intval($tip['id']), 'status' => self::STATUS_REVOKING), array('status' => self::STATUS_ACTIVE, 'message' => $tip['message'])); } catch (Throwable $e) {}
        };
        $revokeRefundEvent = 'laity_tip_revoke_refund';
        $revokeDeductEvent = 'laity_tip_revoke_deduct';
        $isSelf = intval($tip['to_uid']) === intval($tip['from_uid']);

        // 1) 先扣回收款人（自打赏历史记录未入账，跳过扣回与退款，只标记撤销）
        if (!$isSelf && intval($tip['to_uid']) > 0) {
            try { $recvBalance = self::getUserCreditsStrict($tip['to_uid'], $creditType); }
            catch (Throwable $e) { $restoreClaim(); return array('code' => -15, 'message' => lang('laity_tip_check_failed')); }
            if ($recvBalance < $amount) {
                $restoreClaim();
                return array('code' => -101, 'message' => lang('laity_tip_revoke_receiver_insufficient', array('balance' => $recvBalance, 'amount' => $amount)));
            }
            $sub = self::creditMove($cs, $tip['to_uid'], $creditType, $amount, $revokeDeductEvent, false);
            if (!$sub['ok']) {
                if ($sub['actual'] > 0) self::compensate($cs, $tip['id'], $tip['to_uid'], $creditType, $sub['actual'], $revokeDeductEvent . '_rollback', true, '撤销扣回金额异常回滚');
                $restoreClaim();
                return array('code' => -101, 'message' => $sub['message'] !== '' ? $sub['message'] : lang('laity_tip_revoke_deduct_failed'));
            }
        }
        // 2) 再退款给打赏人；失败入对账队列，记录仍标记已撤销（钱已扣回，不重复扣）
        if (!$isSelf) {
            $add = self::creditMove($cs, $tip['from_uid'], $creditType, $amount, $revokeRefundEvent, true);
            if (!$add['ok']) {
                if ($add['actual'] > 0) self::compensate($cs, $tip['id'], $tip['from_uid'], $creditType, $add['actual'], $revokeRefundEvent . '_rollback', false, '撤销退款金额异常回滚');
                self::enqueuePending($tip['id'], $tip['from_uid'], $creditType, $amount, 'add', $revokeRefundEvent, '撤销已扣回收款人，退款给打赏人失败待重试');
                try { db_update('laity_tip', array('id' => intval($tip['id']), 'status' => self::STATUS_REVOKING), array('status' => self::STATUS_REVOKED)); } catch (Throwable $e) {}
                try { self::clearThreadCache($tip['tid']); self::clearUserCache($tip['from_uid'], $tip['to_uid']); } catch (Throwable $e) {}
                return array('code' => -100, 'message' => lang('laity_tip_revoke_refund_pending'));
            }
        }
        try { db_update('laity_tip', array('id' => intval($tip['id']), 'status' => self::STATUS_REVOKING), array('status' => self::STATUS_REVOKED)); }
        catch (Throwable $e) {
            self::enqueuePending($tip['id'], $tip['from_uid'], $creditType, 0, 'add', 'laity_tip_status_fix', '撤销已完成但记录状态更新失败，请后台核对');
        }
        try { self::clearThreadCache($tip['tid']); self::clearUserCache($tip['from_uid'], $tip['to_uid']); }
        catch (Throwable $e) { @error_log('[laity_tip] revoke_clear_cache_failed: ' . $e->getMessage()); }
        return array('code' => 0);
    }

    /**
     * 获取积分名称（自动识别后台设置：credits_name / golds_name / rmbs_name）
     * 优先用 setting_get（动态），fallback 到 $conf
     * 后台修改 → 刷新页面即生效（$conf 每次请求重载；setting_get 缓存已清）
     *
     * @param string|null $creditType credits/golds/rmbs；空则从插件设置读
     * @return string
     */
    public static function getCreditLabel($creditType = null)
    {
        global $conf;
        if (empty($creditType)) {
            $s = self::getSettings();
            $creditType = !empty($s['credit_type']) ? $s['credit_type'] : 'credits';
        }
        $key = $creditType . '_name';
        // 1) 优先从 setting 表读（admin 后台 save 后自动 cache clear）
        if (function_exists('setting_get')) {
            try {
                $v = setting_get($key);
                if ($v !== '' && $v !== null) return (string)$v;
            } catch (Throwable $e) {
                // ignore
            }
        }
        // 2) fallback 到 $conf
        if (!empty($conf[$key])) return (string)$conf[$key];
        // 3) 核心语言包标签（credits_label/golds_label/rmb_label，核心确实存在；
        //    旧版误用 credits_name 等不存在的 key，前台会显示 lang[credits_name]）
        if (function_exists('lang')) {
            $labelKey = array('credits' => 'credits_label', 'golds' => 'golds_label', 'rmbs' => 'rmb_label');
            if (isset($labelKey[$creditType])) {
                $label = lang($labelKey[$creditType]);
                if ($label !== '' && strpos($label, 'lang[') !== 0) return $label;
            }
            // 4) 插件语言包兜底（任何语言环境下都不裸露 key）
            $fallback = lang('laity_tip_' . $creditType . '_name_default');
            if ($fallback !== '' && strpos($fallback, 'lang[') !== 0) return $fallback;
        }
        return $creditType;
    }

    /**
     * 用户组默认图标映射（与官方 1.1.1 lib/avatar_component.php 对齐）
     * 当用户组未配置 group_icon_class 时使用
     */
    private static function _avatarGroupDefaults()
    {
        return array(
            0 => array('icon' => 'ti ti-user',         'color' => '#adb5bd'), // 游客
            1 => array('icon' => 'ti ti-shield',       'color' => '#dc3545'), // 管理员
            2 => array('icon' => 'ti ti-star',         'color' => '#0d6efd'), // 超级版主
            4 => array('icon' => 'ti ti-award',        'color' => '#198754'), // 版主
            5 => array('icon' => 'ti ti-user-check',   'color' => '#6c757d'), // 实习版主
            6 => array('icon' => 'ti ti-user-x',       'color' => '#dc3545'), // 待验证
            7 => array('icon' => 'ti ti-ban',          'color' => '#6c757d'), // 禁止用户
        );
    }

    /**
     * 拉取用户数据 — 4 级回退（确保任意版本 xiunox 都能拿到用户数组）
     * 1) user_read($uid)        业务层（含 display_name 等派生字段）
     * 2) user__read($uid)       原始层（纯 DB，未走 user_format）
     * 3) user_read_cache($uid)  缓存层
     * 4) 通过传入的 fallback 数组
     *
     * 修复历史 Bug：原本第 1、2 级都是 user_read，二级回退失效。
     *
     * @param int $uid
     * @param array $fallback 外部已知数据（如当前登录用户 $user）
     * @return array 用户数据，空数组代表没找到
     */
    public static function readUserRobust($uid, $fallback = array())
    {
        $uid = intval($uid);
        if ($uid <= 0) return is_array($fallback) ? $fallback : array();
        // 1) 业务层 user_read（含 display_name）
        if (function_exists('user_read')) {
            try {
                $u = user_read($uid);
                if (is_array($u) && !empty($u)) return $u;
            } catch (Throwable $e) {
                @error_log('[laity_tip] user_read_throwable: ' . $e->getMessage());
            }
        }
        // 2) 原始层 user__read（纯 DB，不含派生字段但一定能拿到基础数据）
        if (function_exists('user__read')) {
            try {
                $u = user__read($uid);
                if (is_array($u) && !empty($u)) return $u;
            } catch (Throwable $e) {
                @error_log('[laity_tip] user__read_throwable: ' . $e->getMessage());
            }
        }
        // 3) 缓存层 user_read_cache
        if (function_exists('user_read_cache')) {
            try {
                $u = user_read_cache($uid);
                if (is_array($u) && !empty($u)) return $u;
            } catch (Throwable $e) {
                @error_log('[laity_tip] user_read_cache_throwable: ' . $e->getMessage());
            }
        }
        return is_array($fallback) ? $fallback : array();
    }

    /**
     * 标准化 avatar URL：相对路径补 view_url、data: URL 透传、空值返回默认
     * @param string $raw
     * @return string 完整 URL
     */
    public static function normalizeAvatarUrl($raw)
    {
        global $conf;
        $raw = is_string($raw) ? trim($raw) : '';
        if ($raw === '') {
            return self::_defaultAvatarUrl();
        }
        // 已是完整 URL / data URL / 协议无关 // 开头
        if (strpos($raw, 'http://') === 0 || strpos($raw, 'https://') === 0
            || strpos($raw, 'data:image') === 0
            || strpos($raw, '//') === 0) {
            return $raw;
        }
        // 根路径
        if ($raw[0] === '/') {
            return $raw;
        }
        // 系统 avatar_url 本就是站点根相对路径（upload/avatar/... 或
        // view/img/avatars/...，见核心 user_format），原样返回。
        // 旧版一律补 view_url 会拼成 view/upload/... 404，头像变默认图。
        if (strpos($raw, 'img/') === 0) {
            $base = (is_array($conf) && !empty($conf['view_url'])) ? rtrim($conf['view_url'], '/') : 'view';
            return $base . '/' . $raw;
        }
        return $raw;
    }

    /**
     * 系统头像 URL：走核心 user_read（user_format 生成 avatar_url，
     * 含上传头像/预设头像/默认头像规则），不自拼路径。
     * 原始层 user__read 没有 avatar_url 字段，拿它取头像恒为空→默认图，
     * 这正是打赏成功后列表头像变默认论坛头像的根因。
     */
    public static function systemAvatarUrl($uid, $userData = null)
    {
        $uid = intval($uid);
        $u = is_array($userData) ? $userData : array();
        if (empty($u['avatar_url']) && $uid > 0) {
            $u2 = self::readUserRobust($uid, $u);
            if (!empty($u2['avatar_url'])) $u = $u2;
        }
        if (!empty($u['avatar_url'])) return self::normalizeAvatarUrl($u['avatar_url']);
        return self::_defaultAvatarUrl();
    }

    /**
     * 内部：获取默认头像 URL（绝对）
     */
    private static function _defaultAvatarUrl()
    {
        global $conf;
        if (is_array($conf) && !empty($conf['view_url'])) {
            return rtrim($conf['view_url'], '/') . '/img/avatar.png';
        }
        if (function_exists('default_avatar_url')) {
            try { return (string)default_avatar_url(); } catch (Throwable $e) {}
        }
        return 'view/img/avatar.png';
    }

    /**
     * 内联 SVG 文字头像（base64 data URL） — 最终兜底
     * @param string $name 显示名
     * @param int $px 像素
     * @return string data:image/svg+xml;base64,... URL
     */
    public static function inlineSvgAvatarDataUrl($name, $px = 32)
    {
        $px = max(16, min(96, intval($px)));
        $initial = mb_substr((string)$name, 0, 1, 'UTF-8');
        if (!function_exists('mb_substr')) $initial = substr((string)$name, 0, 1);
        if ($initial === '') $initial = '?';
        // 浅蓝灰背景 + 白字
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $px . '" height="' . $px . '" viewBox="0 0 ' . $px . ' ' . $px . '">'
             . '<rect width="' . $px . '" height="' . $px . '" fill="#94a3b8"/>'
             . '<text x="50%" y="50%" dy=".35em" text-anchor="middle" font-family="system-ui,sans-serif" font-size="' . round($px * 0.45) . '" fill="#fff">' . esc_html($initial) . '</text>'
             . '</svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /* ====================== 头像辅助 ====================== */

    /**
     * 渲染头像 HTML — 多级兜底（按用户要求："想方设法把用户头像显示搞出来"）
     *
     * 兜底链：
     *   1) framework avatar_component($uid)  [官方代码]
     *   2) user_read / user_read / user_read_cache 多级读取 → 自己渲染
     *   3) framework 默认头像
     *   4) inline SVG 文字头像
     *
     * @param int $uid 用户 UID（0=游客）
     * @param string $size 尺寸：xs/sm/md/lg/xl
     * @param int $gid 用户组 ID（可选）
     * @param array $opts 选项：fallback_uid 兜底 UID（找不到头像时用它）
     * @return string HTML
     */
    public static function formatAvatar($uid, $size = 'md', $gid = 0, $opts = array())
    {
        $uid = intval($uid);
        $size = (string)$size;
        if (!in_array($size, array('xs', 'sm', 'md', 'lg', 'xl'), true)) {
            $size = 'md';
        }
        $defaultUrl = self::_defaultAvatarUrl();

        if ($uid <= 0) {
            // 游客：framework 默认头像
            return self::_renderAvatarHtmlInternal($defaultUrl, $size, 'ti ti-user', '#adb5bd', 0);
        }

        // 1) 优先 framework avatar_component
        if (function_exists('avatar_component')) {
            try {
                $h = (string)avatar_component($uid, $size, intval($gid));
                if ($h !== '' && strpos($h, 'avatar-') !== false) return $h;
            } catch (Throwable $e) {
                @error_log('[laity_tip] avatar_component_throwable: ' . $e->getMessage());
            }
        }

        // 2) 多级读取 user 数据
        $u = self::readUserRobust($uid);
        $avatarUrl = !empty($u['avatar_url']) ? self::normalizeAvatarUrl($u['avatar_url']) : '';
        $gIcon = isset($u['group_icon_class']) ? $u['group_icon_class'] : '';
        $gColor = isset($u['group_color']) ? $u['group_color'] : '';
        $g = $gid > 0 ? $gid : (isset($u['gid']) ? intval($u['gid']) : 0);
        $name = !empty($u['username']) ? $u['username'] : ('UID ' . $uid);

        // 没头像就用系统默认，绝不拿别人的头像兜底
        if ($avatarUrl === '') $avatarUrl = $defaultUrl;

        return self::_renderAvatarHtmlInternal($avatarUrl, $size, $gIcon, $gColor, $g, $name);
    }

    /**
     * 从已有 user 数据渲染头像 HTML
     * @param array $userData 用户数组（可为 null/空）
     * @param string $size 尺寸
     * @param array $opts 选项：fallback_uid 兜底 UID
     * @return string HTML
     */
    public static function formatAvatarFromData($userData, $size = 'md', $opts = array())
    {
        $size = (string)$size;
        if (!in_array($size, array('xs', 'sm', 'md', 'lg', 'xl'), true)) {
            $size = 'md';
        }
        $defaultUrl = self::_defaultAvatarUrl();
        $u = (is_array($userData) && !empty($userData)) ? $userData : array();
        $uid = isset($u['uid']) ? intval($u['uid']) : 0;
        // 系统头像组件优先：形状/用户组角标/在线绿点等 hook 与全站一致
        if ($uid > 0 && function_exists('avatar_component')) {
            try {
                $h = (string)avatar_component($uid, $size, isset($u['gid']) ? intval($u['gid']) : 0);
                if ($h !== '' && strpos($h, 'avatar-') !== false) return $h;
            } catch (Throwable $e) {
                @error_log('[laity_tip] avatar_component_from_data_uid_throwable: ' . $e->getMessage());
            }
        }
        $avatarUrl = !empty($u['avatar_url']) ? self::normalizeAvatarUrl($u['avatar_url']) : '';
        $gIcon = isset($u['group_icon_class']) ? $u['group_icon_class'] : '';
        $gColor = isset($u['group_color']) ? $u['group_color'] : '';
        $gid = isset($u['gid']) ? intval($u['gid']) : 0;
        $name = !empty($u['username']) ? $u['username'] : (!empty($u['display_name']) ? $u['display_name'] : ($uid > 0 ? ('UID ' . $uid) : '?'));

        // 数据缺头像 → 用 readUserRobust 重读一次（防止数据来源不可靠）
        if (($avatarUrl === '' || $gIcon === '') && $uid > 0) {
            $u2 = self::readUserRobust($uid, $u);
            if (!empty($u2['avatar_url'])) $avatarUrl = self::normalizeAvatarUrl($u2['avatar_url']);
            if ($gIcon === '' && !empty($u2['group_icon_class'])) $gIcon = $u2['group_icon_class'];
            if ($gColor === '' && !empty($u2['group_color'])) $gColor = $u2['group_color'];
            if ($gid === 0 && !empty($u2['gid'])) $gid = intval($u2['gid']);
        }

        // 没头像就用系统默认，绝不拿别人的头像兜底
        if ($avatarUrl === '') $avatarUrl = $defaultUrl;

        if (function_exists('avatar_component_from_data') && $avatarUrl !== $defaultUrl) {
            try {
                return (string)avatar_component_from_data($avatarUrl, $size, $gIcon, $gColor, $gid, array('_uid' => $uid));
            } catch (Throwable $e) {
                @error_log('[laity_tip] avatar_component_from_data_throwable: ' . $e->getMessage());
            }
        }
        return self::_renderAvatarHtmlInternal($avatarUrl, $size, $gIcon, $gColor, $gid, $name);
    }

    /**
     * 内部统一渲染 fallback（与官方 1.1.1 lib/avatar_component.php::avatar_component_from_data 对齐）
     * 输出：position-relative 包裹，rounded-1 头像（带 border，与官方 my_avatar_page.htm 一致）
     *       默认用户组图标角标，fetchpriority=low
     * onerror 包含 3 级 fallback：原图 → 框架默认 → 内联 SVG 文字头像
     */
    private static function _renderAvatarHtmlInternal($avatarUrl, $size, $groupIcon, $groupColor, $gid, $name = '')
    {
        // 尺寸配置（与官方对齐，扩展 xs 用于紧凑场景）
        $sizes = array(
            'xs' => array('css' => 'laity-tip-avatar-xs', 'icon_font' => 6,  'px' => 24),
            'sm' => array('css' => 'avatar-sm',           'icon_font' => 7,  'px' => 32),
            'md' => array('css' => 'avatar-md',           'icon_font' => 8,  'px' => 40),
            'lg' => array('css' => 'avatar-lg',           'icon_font' => 12, 'px' => 52),
            'xl' => array('css' => 'avatar-xl',           'icon_font' => 16, 'px' => 96),
        );
        if (!isset($sizes[$size])) $size = 'md';
        $conf_size = $sizes[$size];

        // 默认头像 URL：优先用 framework 的 default_avatar_url()，fallback $conf/view_url
        $defaultAvatarUrl = '';
        if (function_exists('default_avatar_url')) {
            try { $defaultAvatarUrl = (string)default_avatar_url(); } catch (Throwable $e) {}
        }
        if ($defaultAvatarUrl === '') {
            $defaultAvatarUrl = self::_defaultAvatarUrl();
        }
        // 内联 SVG 兜底
        $svgFallback = self::inlineSvgAvatarDataUrl($name, $conf_size['px']);
        $safeAvatar   = esc_attr($avatarUrl);
        $safeDefault  = esc_attr($defaultAvatarUrl);
        $safeSvg      = esc_attr($svgFallback);

        // 用户组图标：优先用户组配置，否则按 gid 匹配默认映射
        $show_icon = false;
        $icon = '';
        $bg = '';
        if (!empty($groupIcon)) {
            $show_icon = true;
            $icon = $groupIcon;
            $bg = !empty($groupColor) ? $groupColor : '#6c757d';
        } else {
            $defaults = self::_avatarGroupDefaults();
            $gidKey = intval($gid);
            if (isset($defaults[$gidKey])) {
                $show_icon = true;
                $icon = $defaults[$gidKey]['icon'];
                $bg = $defaults[$gidKey]['color'];
            }
        }

        // onerror 多级 fallback：原图 → 框架默认 → 内联 SVG（与官方 my_avatar_page.htm 同源）
        $onerror = "this.onerror=null;this.src='" . $safeDefault . "';this.onerror=function(){this.onerror=null;this.src='" . $safeSvg . "';};";

        // 形状跟随论坛设置 avatar_shape，与核心 avatar_component 同结构
        $shape = function_exists('avatar_component_get_shape') ? avatar_component_get_shape() : 'rounded';
        if (!in_array($shape, array('rounded', 'circle', 'square'), true)) $shape = 'rounded';
        $s = '<div class="avatar-wrap avatar-wrap-' . $size . ' avatar-shape-' . $shape . '">';
        $s .= '<div class="position-relative d-inline-block">';
        $s .= '<img class="' . $conf_size['css'] . ' laity-tip-avatar-img" src="' . $safeAvatar . '" alt="' . esc_attr($name) . '" width="' . $conf_size['px'] . '" height="' . $conf_size['px'] . '" decoding="async" fetchpriority="low" onerror="' . esc_attr($onerror) . '" loading="lazy">';
        if ($show_icon) {
            $s .= '<span class="avatar-group-icon" style="background-color:' . esc_attr($bg) . ';">';
            $s .= '<i class="' . esc_attr($icon) . '" style="font-size:' . $conf_size['icon_font'] . 'px;color:#fff;"></i>';
            $s .= '</span>';
        }
        $s .= '</div></div>';
        return $s;
    }

    /* ====================== 查询 ====================== */

    public static function getById($id)
    {
        try {
            $r = db_find_one('laity_tip', array('id' => intval($id)));
        } catch (Throwable $e) {
            @error_log('[laity_tip] getById_throwable: ' . $e->getMessage());
            return null;
        }
        return is_array($r) ? $r : null;
    }

    public static function getLastTipTime($uid, $tid)
    {
        global $db;
        try {
            // 直接查询 MAX(create_date)，避免 db_find_one 的排序/分页参数
            // 在不同 XIUNOX 版本中签名差异导致冷却时间失效。
            $table = $db->tablepre . 'laity_tip';
            $sql = "SELECT MAX(create_date) AS last_tip FROM {$table}"
                 . " WHERE from_uid=" . intval($uid)
                 . " AND tid=" . intval($tid)
                 . " AND status IN (" . self::STATUS_ACTIVE . "," . self::STATUS_PROCESSING . "," . self::STATUS_REVOKING . ")";
            $r = db_sql_find_one($sql);
            return ($r && isset($r['last_tip'])) ? intval($r['last_tip']) : 0;
        } catch (Throwable $e) {
            @error_log('[laity_tip] getLastTipTime_sql_throwable: ' . $e->getMessage());
            throw $e; // fail-closed：查询失败不放行
        }
    }

    public static function getThreadCreateTime($tid, $thread = array())
    {
        global $db;
        $tid = intval($tid);
        if ($tid <= 0) return 0;

        // 优先使用 thread_read() 返回的 create_date。
        if (is_array($thread) && !empty($thread['create_date'])) {
            return intval($thread['create_date']);
        }

        // 某些 XIUNOX 版本返回字段不同，直接从 thread 表读取。
        try {
            $table = $db->tablepre . 'thread';
            $r = db_sql_find_one(
                "SELECT create_date FROM {$table} WHERE tid={$tid} LIMIT 1"
            );
            if ($r && isset($r['create_date'])) {
                return intval($r['create_date']);
            }
        } catch (Throwable $e) {
            @error_log('[laity_tip] getThreadCreateTime_throwable: ' . $e->getMessage());
        }
        return 0;
    }

    public static function getUserDailyTotal($uid)
    {
        global $time, $db;
        $start = strtotime(date('Y-m-d'));
        try {
            // 保留 db_sql_find
            $rows = db_sql_find(
                "SELECT SUM(credits) AS total FROM " . $db->tablepre . "laity_tip WHERE from_uid=" . intval($uid) .
                " AND status IN (" . self::STATUS_ACTIVE . "," . self::STATUS_PROCESSING . "," . self::STATUS_REVOKING . ") AND create_date>=" . $start
            );
        } catch (Throwable $e) {
            @error_log('[laity_tip] getUserDailyTotal_throwable: ' . $e->getMessage());
            throw $e; // fail-closed
        }
        if (is_array($rows) && isset($rows[0]['total'])) {
            return intval($rows[0]['total']);
        }
        return 0;
    }

    public static function getThreadTotal($tid)
    {
        $compute = function () use ($tid) {
            global $db;
            try {
                // 保留 db_sql_find
                $rows = db_sql_find(
                    "SELECT SUM(credits) AS total FROM " . $db->tablepre . "laity_tip" .
                    " WHERE tid=" . intval($tid) . " AND status=" . self::STATUS_ACTIVE
                );
            } catch (Throwable $e) {
                @error_log('[laity_tip] getThreadTotal_throwable: ' . $e->getMessage());
                return 0;
            }
            if (is_array($rows) && isset($rows[0]['total'])) {
                return intval($rows[0]['total']);
            }
            return 0;
        };
        if (class_exists('CacheHelper', false)) {
            return CacheHelper::remember('thread_total_' . intval($tid), 60, $compute, self::PLUGIN);
        }
        return $compute();
    }

    public static function getThreadCount($tid)
    {
        $compute = function () use ($tid) {
            try {
                return intval(db_count('laity_tip', array('tid' => intval($tid), 'status' => self::STATUS_ACTIVE)));
            } catch (Throwable $e) {
                @error_log('[laity_tip] getThreadCount_throwable: ' . $e->getMessage());
                return 0;
            }
        };
        if (class_exists('CacheHelper', false)) {
            return CacheHelper::remember('thread_count_' . intval($tid), 60, $compute, self::PLUGIN);
        }
        return $compute();
    }

    public static function getThreadTop($tid, $limit = 5, $fresh = false)
    {
        $tid = intval($tid);
        $limit = max(1, min(50, intval($limit)));
        // 逐条打赏记录：同一人多次打赏逐条显示，带留言。
        // v1.0.28 按打赏时间从早到晚排，最新一条在最下面：
        // 先按 id 降序取最新 $limit 条，再反转成时间升序
        // （超过展示条数时最新一条仍在列表底部，不被最早记录挤掉）。
        // db_find 传 'id' 会以记录 id 为键，模板把键当序号会让第一条
        // 显示成第 2 名，故 array_values 重排。
        $compute = function () use ($tid, $limit) {
            try {
                $r = db_find('laity_tip', array(
                    'tid' => $tid,
                    'status' => self::STATUS_ACTIVE,
                ), array('id' => -1), 1, $limit, 'id');
            } catch (Throwable $e) {
                @error_log('[laity_tip] getThreadTop_throwable: ' . $e->getMessage());
                return array();
            }
            return is_array($r) ? array_reverse(array_values($r)) : array();
        };
        if (!$fresh && class_exists('CacheHelper', false)) {
            return CacheHelper::remember('thread_top_v128_' . $tid . '_' . $limit, 60, $compute, self::PLUGIN);
        }
        return $compute();
    }

    /**
     * 批量取帖子累计打赏金额（帖子列表标题后小图标+金额用，防 N+1）。
     * 一次 GROUP BY 查询整页 tid；只算有效记录；总开关关闭返回空。
     * 返回 array(tid => total)，无打赏的 tid 不在结果里。
     */
    public static function getThreadTipTotals($tids)
    {
        $ids = array();
        foreach ((array)$tids as $t) {
            $t = intval($t);
            if ($t > 0) $ids[$t] = $t;
        }
        if (empty($ids)) return array();
        try {
            $s = self::getSettings();
            if (empty($s['enabled'])) return array();
            global $db;
            $rows = db_sql_find(
                "SELECT tid, SUM(credits) AS total FROM " . $db->tablepre . "laity_tip"
                . " WHERE tid IN (" . implode(',', $ids) . ") AND status=" . self::STATUS_ACTIVE
                . " GROUP BY tid"
            );
            $out = array();
            foreach ((array)$rows as $r) {
                $total = isset($r['total']) ? intval($r['total']) : 0;
                if ($total > 0 && !empty($r['tid'])) $out[intval($r['tid'])] = $total;
            }
            return $out;
        } catch (Throwable $e) {
            return array();
        }
    }

    /** 帖子列表标题后的累计打赏小徽章：ti-coin 图标 + 千分位金额，0 不显示 */
    public static function titleBadgeHtml($total)
    {
        $total = intval($total);
        if ($total <= 0) return '';
        $label = self::getCreditLabel();
        $title = str_replace(
            array('{total}', '{label}'),
            array(number_format($total), $label),
            lang('laity_tip_title_total')
        );
        return '<span class="laity-tip-title-badge" title="' . esc_attr($title) . '" aria-label="' . esc_attr($title) . '">'
            . '<i class="ti ti-coin"></i><span>' . number_format($total) . '</span></span>';
    }

    /** 帖子打赏记录总条数（逐条），用于判断是否需要「查看全部」 */
    public static function getThreadTopTotal($tid)
    {
        try {
            return intval(db_count('laity_tip', array('tid' => intval($tid), 'status' => self::STATUS_ACTIVE)));
        } catch (Throwable $e) { return 0; }
    }

    /**
     * 帖子打赏榜卡片数据（打赏/撤销成功后随 JSON 返回，前端无刷新本地渲染）。
     * 全部绕过缓存直查，保证刚写入的记录立刻在榜；行结构与模板一致：
     * 逐条记录、按打赏时间从早到晚（最新在最下面）、序号由前端按顺序从 1 起。
     */
    public static function getThreadCardData($tid)
    {
        $tid = intval($tid);
        $s = self::getSettings();
        $showCount = 10; // 列表固定最多展示10条卡内滚动，超过10条才查看全部
        $creditType = !empty($s['credit_type']) ? $s['credit_type'] : 'credits';
        $label = self::getCreditLabel($creditType);
        $count = 0; $total = 0; $rows = array();
        try { $count = intval(db_count('laity_tip', array('tid' => $tid, 'status' => self::STATUS_ACTIVE))); } catch (Throwable $e) {}
        try {
            global $db;
            $rowsSum = db_sql_find("SELECT SUM(credits) AS total FROM " . $db->tablepre . "laity_tip WHERE tid=" . $tid . " AND status=" . self::STATUS_ACTIVE);
            if (is_array($rowsSum) && isset($rowsSum[0]['total'])) $total = intval($rowsSum[0]['total']);
        } catch (Throwable $e) {}
        $top = self::getThreadTop($tid, $showCount, true);
        foreach ((array)$top as $row) {
            $fromUid = intval($row['from_uid']);
            // 必须走 user_read（user_format 生成 display_name/avatar_url）；
            // user__read 原始层没有这两个字段，头像恒变默认图、名字也丢昵称。
            $fu = self::readUserRobust($fromUid);
            $name = '';
            if (is_array($fu) && !empty($fu)) {
                $name = !empty($fu['display_name']) ? $fu['display_name'] : (!empty($fu['username']) ? $fu['username'] : '');
            }
            if ($name === '') $name = 'UID ' . $fromUid;
            $avatar = self::systemAvatarUrl($fromUid, is_array($fu) ? $fu : null);
            $rows[] = array(
                'id' => intval($row['id']),
                'from_uid' => $fromUid,
                'username' => $name,
                'user_url' => function_exists('user_url') ? user_url($fromUid) : '',
                'avatar_url' => $avatar,
                // 系统头像组件字段：JS 按 avatar_component 原样结构渲染（形状/角标与论坛一致）
                'avatar_shape' => function_exists('avatar_component_get_shape') ? avatar_component_get_shape() : 'rounded',
                'gid' => is_array($fu) && isset($fu['gid']) ? intval($fu['gid']) : 0,
                'group_icon_class' => is_array($fu) && isset($fu['group_icon_class']) ? (string)$fu['group_icon_class'] : '',
                'group_color' => is_array($fu) && isset($fu['group_color']) ? (string)$fu['group_color'] : '',
                'default_avatar_url' => function_exists('default_avatar_url') ? default_avatar_url() : '',
                'message' => isset($row['message']) ? (string)$row['message'] : '',
                'credits' => intval($row['credits']),
            );
        }
        return array(
            'tid' => $tid,
            'count' => $count,
            'total' => $total,
            'label' => $label,
            'stats_text' => lang('laity_tip_total', array('count' => $count, 'total' => $total, 'label' => $label)),
            'show_count' => $showCount,
            'view_all' => $count > 10, // 超过10条才出现查看全部，10以内不出现（卡内滚动看完）
            'rows' => $rows,
            'col_rank' => lang('laity_tip_rank_index'),
            'col_user' => lang('laity_tip_col_user'),
            'col_message' => lang('laity_tip_col_message'),
            'col_amount' => lang('laity_tip_col_amount'),
            'view_all_text' => lang('laity_tip_view_all'),
            'no_records_text' => lang('laity_tip_no_records'),
            // 前端卡片缺失时自建卡片/兜底拉取所需（手机端榜卡不在 DOM 时也能长出来）
            'title' => lang('laity_tip_leaderboard'),
            'rank_text' => lang('laity_tip_route_rank'),
            'show_rank_link' => !empty($s['enable_ranking_page']) ? 1 : 0,
            'rank_url' => function_exists('url') ? url('laity-tip-rank') : '',
            'view_all_url' => function_exists('url') ? url('laity-tip-rank-' . $tid) : '',
            'card_url' => function_exists('url') ? url('laity-tip-card-' . $tid) : '',
        );
    }

    public static function getSentList($uid, $page = 1, $pagesize = 20)
    {
        $uid = intval($uid);
        $page = max(1, intval($page));
        $pagesize = max(1, intval($pagesize));
        $cond = array('from_uid' => $uid, 'status' => self::STATUS_ACTIVE);
        try {
            $total = intval(db_count('laity_tip', $cond));
            $list = db_find('laity_tip', $cond, array('id' => -1), $page, $pagesize, 'id');
        } catch (Throwable $e) {
            @error_log('[laity_tip] getSentList_throwable: ' . $e->getMessage());
            return array('list' => array(), 'total' => 0);
        }
        return array('list' => is_array($list) ? $list : array(), 'total' => $total);
    }

    public static function getReceivedList($uid, $page = 1, $pagesize = 20)
    {
        $uid = intval($uid);
        $page = max(1, intval($page));
        $pagesize = max(1, intval($pagesize));
        $cond = array('to_uid' => $uid, 'status' => self::STATUS_ACTIVE);
        try {
            $total = intval(db_count('laity_tip', $cond));
            $list = db_find('laity_tip', $cond, array('id' => -1), $page, $pagesize, 'id');
        } catch (Throwable $e) {
            @error_log('[laity_tip] getReceivedList_throwable: ' . $e->getMessage());
            return array('list' => array(), 'total' => 0);
        }
        return array('list' => is_array($list) ? $list : array(), 'total' => $total);
    }

    public static function getAdminList($cond = array(), $page = 1, $pagesize = 20)
    {
        $page = max(1, intval($page));
        $pagesize = max(1, intval($pagesize));
        $cond = is_array($cond) ? $cond : array();
        try {
            $total = intval(db_count('laity_tip', $cond));
            $list = db_find('laity_tip', $cond, array('id' => -1), $page, $pagesize, 'id');
        } catch (Throwable $e) {
            @error_log('[laity_tip] getAdminList_throwable: ' . $e->getMessage());
            return array('list' => array(), 'total' => 0);
        }
        return array('list' => is_array($list) ? $list : array(), 'total' => $total);
    }

    public static function getSenderRank($limit = 20, $offset = 0)
    {
        global $db;
        $limit = max(1, min(100, intval($limit))); $offset = max(0, intval($offset));
        $compute = function () use ($limit, $offset, $db) {
            $rows = db_sql_find(
                "SELECT from_uid, SUM(credits) AS total, COUNT(*) AS cnt FROM " . $db->tablepre . "laity_tip" .
                " WHERE status=" . self::STATUS_ACTIVE . " AND from_uid<>to_uid GROUP BY from_uid ORDER BY total DESC, cnt DESC, from_uid ASC LIMIT " . $limit . " OFFSET " . $offset
            );
            return is_array($rows) ? $rows : array();
        };
        if (class_exists('CacheHelper', false)) return CacheHelper::remember('sender_rank_' . $limit . '_' . $offset, 300, $compute, self::PLUGIN);
        return $compute();
    }
    public static function getSenderRankTotal()
    {
        global $db;
        try {
            $r = db_sql_find_one("SELECT COUNT(DISTINCT from_uid) AS c FROM " . $db->tablepre . "laity_tip WHERE status=" . self::STATUS_ACTIVE . " AND from_uid<>to_uid");
            return $r ? intval($r['c']) : 0;
        } catch (Throwable $e) { return 0; }
    }
    public static function getReceiverRank($limit = 20, $offset = 0)
    {
        global $db;
        $limit = max(1, min(100, intval($limit))); $offset = max(0, intval($offset));
        $compute = function () use ($limit, $offset, $db) {
            $rows = db_sql_find(
                "SELECT to_uid, SUM(credits) AS total, COUNT(*) AS cnt FROM " . $db->tablepre . "laity_tip" .
                " WHERE status=" . self::STATUS_ACTIVE . " AND to_uid>0 AND from_uid<>to_uid GROUP BY to_uid ORDER BY total DESC, cnt DESC, to_uid ASC LIMIT " . $limit . " OFFSET " . $offset
            );
            return is_array($rows) ? $rows : array();
        };
        if (class_exists('CacheHelper', false)) return CacheHelper::remember('receiver_rank_' . $limit . '_' . $offset, 300, $compute, self::PLUGIN);
        return $compute();
    }
    public static function getReceiverRankTotal()
    {
        global $db;
        try {
            $r = db_sql_find_one("SELECT COUNT(DISTINCT to_uid) AS c FROM " . $db->tablepre . "laity_tip WHERE status=" . self::STATUS_ACTIVE . " AND to_uid>0 AND from_uid<>to_uid");
            return $r ? intval($r['c']) : 0;
        } catch (Throwable $e) { return 0; }
    }
    public static function getThreadRank($limit = 20, $offset = 0)
    {
        global $db;
        $limit = max(1, min(100, intval($limit))); $offset = max(0, intval($offset));
        $compute = function () use ($limit, $offset, $db) {
            $rows = db_sql_find(
                "SELECT t.tid, SUM(t.credits) AS total, COUNT(*) AS cnt FROM " . $db->tablepre . "laity_tip t" .
                " INNER JOIN " . $db->tablepre . "thread th ON th.tid=t.tid" .
                " WHERE t.status=" . self::STATUS_ACTIVE . " AND t.tid>0 AND t.from_uid<>t.to_uid AND th.is_deleted=0 AND th.audit_status=1 GROUP BY t.tid ORDER BY total DESC, cnt DESC, t.tid ASC LIMIT " . $limit . " OFFSET " . $offset
            );
            return is_array($rows) ? $rows : array();
        };
        if (class_exists('CacheHelper', false)) return CacheHelper::remember('thread_rank_' . $limit . '_' . $offset, 300, $compute, self::PLUGIN);
        return $compute();
    }
    public static function getThreadRankTotal()
    {
        global $db;
        try {
            $r = db_sql_find_one("SELECT COUNT(DISTINCT t.tid) AS c FROM " . $db->tablepre . "laity_tip t INNER JOIN " . $db->tablepre . "thread th ON th.tid=t.tid WHERE t.status=" . self::STATUS_ACTIVE . " AND t.tid>0 AND t.from_uid<>t.to_uid AND th.is_deleted=0 AND th.audit_status=1");
            return $r ? intval($r['c']) : 0;
        } catch (Throwable $e) { return 0; }
    }

    /* ====================== 缓存清理 ====================== */

    public static function clearThreadCache($tid)
    {
        if (!class_exists('CacheHelper', false)) return;
        $tid = intval($tid);
        CacheHelper::delete(CacheHelper::pluginKey('thread_total_' . $tid, self::PLUGIN));
        CacheHelper::delete(CacheHelper::pluginKey('thread_count_' . $tid, self::PLUGIN));
        CacheHelper::pluginDeletePrefix(self::PLUGIN);
        CacheHelper::delete(CacheHelper::pluginKey('thread_rank', self::PLUGIN));
    }

    public static function clearUserCache($fromUid, $toUid)
    {
        if (!class_exists('CacheHelper', false)) return;
        CacheHelper::delete(CacheHelper::pluginKey('sender_rank', self::PLUGIN));
        CacheHelper::delete(CacheHelper::pluginKey('receiver_rank', self::PLUGIN));
        CacheHelper::delete(CacheHelper::pluginKey('thread_rank', self::PLUGIN));
    }

    /* ====================== 工具 ====================== */

    /** 通知文案纯文本化：去标签/控制字符、合并空白、超长截断加省略号 */
    private static function notifyPlainText($text, $maxLen)
    {
        $text = strip_tags((string)$text);
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);
        $text = preg_replace('/\s+/u', ' ', (string)$text);
        $text = trim((string)$text);
        if (mb_strlen($text) > $maxLen) $text = mb_substr($text, 0, $maxLen) . '…';
        return $text;
    }

    private static function sanitizeMessage($message)
    {
        $s = self::getSettings();
        if (empty($s['message_enabled'])) return '';
        $message = is_string($message) ? trim($message) : '';
        $wordsFile = APP_PATH . 'config/sensitive_words.txt';
        if (is_file($wordsFile)) {
            $words = @file($wordsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($words)) foreach ($words as $w) { $w = trim($w); if ($w !== '') $message = str_ireplace($w, '***', $message); }
        }
        $message = preg_replace('/[\x00-\x1F\x7F]/u', '', $message);
        $max = intval($s['message_max_len']);
        if ($max > 0 && mb_strlen($message) > $max) {
            $message = mb_substr($message, 0, $max);
        }
        return $message;
    }
}
