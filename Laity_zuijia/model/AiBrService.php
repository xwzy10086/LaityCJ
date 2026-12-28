<?php

class AiBrService
{
    const TABLE = 'ai_br_mark';
    const REWARD_TABLE = 'ai_br_reward';
    const MAX_REWARD = 1000000;

    public static function settings()
    {
        $settings = setting_get('Laity_zuijia');
        if (empty($settings) || !is_array($settings)) $settings = array();
        $type = $settings['reward_type'] ?? 'credits';
        if (!in_array($type, array('credits', 'golds', 'rmbs'), true)) $type = 'credits';
        $gids = isset($settings['allowed_gids']) && is_array($settings['allowed_gids']) ? $settings['allowed_gids'] : array(1, 2);
        $gids = array_values(array_unique(array_filter(array_map('intval', $gids), function ($gid) {
            return $gid > 0;
        })));
        return array(
            'enabled' => !isset($settings['enabled']) || !empty($settings['enabled']),
            'reward_type' => $type,
            'reward_amount' => max(0, min(self::MAX_REWARD, intval($settings['reward_amount'] ?? 10))),
            'allowed_gids' => $gids,
        );
    }

    public static function getByTid($tid)
    {
        $tid = intval($tid);
        if (empty($tid)) return 0;
        try {
            $row = db_find_one(self::TABLE, array('tid' => $tid));
        } catch (Throwable $e) {
            return 0;
        }
        return empty($row) ? 0 : intval($row['pid']);
    }

    private static function invalidateThreadViewCache($tid)
    {
        $tid = intval($tid);
        if ($tid <= 0) return;
        try {
            if (function_exists('post_list_cache_bump_version')) {
                post_list_cache_bump_version($tid);
            }
        } catch (Throwable $e) {
        }
        try {
            if (class_exists('CacheHelper', false) && method_exists('CacheHelper', 'pluginDeletePrefix')) {
                CacheHelper::pluginDeletePrefix('Laity_zuijia');
            }
        } catch (Throwable $e) {
        }
    }

    public static function allowedGids()
    {
        $settings = self::settings();
        return $settings['allowed_gids'];
    }

    /**
     * 是否可操作最佳回复：后台勾选用户组 + 帖子作者 + 版主（叠加权限）。
     * 另查版块读权限与封禁状态，禁止组/待验证组（gid 6/7）永不放行。
     */
    public static function canMark($tid, $uid, $gid)
    {
        $tid = intval($tid);
        $uid = intval($uid);
        $gid = intval($gid);
        if (empty($tid) || empty($uid) || $gid <= 0) return false;
        if ($gid === 6 || $gid === 7) return false;

        $settings = self::settings();
        if (empty($settings['enabled'])) return false;

        $thread = thread_read_cache($tid);
        if (empty($thread)) return false;
        if (!empty($thread['is_deleted'])) return false;
        if (isset($thread['audit_status']) && intval($thread['audit_status']) !== 1 && $gid > 2) return false;

        // 无版块读权限者不能操作私密版块主题（gid1/2 在核心内直接放行）
        if (function_exists('forum_access_user') && !forum_access_user(intval($thread['fid']), $gid, 'allowread')) {
            return false;
        }

        // 被封禁/禁言用户不能操作（管理员组豁免，与核心口径一致）
        if ($gid > 2 && function_exists('user_read_cache')) {
            $user = user_read_cache($uid);
            if (!empty($user) && !empty($user['ban_type'])) return false;
        }

        if (in_array($gid, $settings['allowed_gids'], true)) return true;
        if (!empty($thread['uid']) && intval($thread['uid']) === $uid) return true;
        if (function_exists('forum_is_mod') && forum_is_mod($thread['fid'], $gid, $uid)) return true;

        return false;
    }

    public static function rewardSettings()
    {
        $settings = self::settings();
        return array(
            'type' => $settings['reward_type'],
            'amount' => $settings['reward_amount'],
        );
    }

    /**
     * 主题级锁：仅 MySQL 驱动使用 GET_LOCK；其他驱动/连接异常时降级为无锁
     * （唯一键仍保证一帖一最佳、同一回复只奖一次），绝不因取锁抛错 500。
     * 返回锁名（已加锁）或空字符串（未加锁）；false 表示等待超时繁忙。
     */
    private static function acquireLock($tid)
    {
        global $db, $conf;
        $dbType = isset($conf['db']['type']) ? (string) $conf['db']['type'] : '';
        if ($dbType !== '' && strpos($dbType, 'mysql') === false) return '';
        if (empty($db) || !isset($db->wlink) || !is_object($db->wlink) || !method_exists($db->wlink, 'query')) return '';
        $lock = 'ai_br_tid_' . intval($tid);
        try {
            $stmt = $db->wlink->query("SELECT GET_LOCK(" . $db->wlink->quote($lock) . ", 5) AS lk");
            if (!$stmt) return '';
            $val = $stmt->fetchColumn();
            if ($val === false || $val === null) return '';
            return intval($val) === 1 ? $lock : false;
        } catch (Throwable $e) {
            return '';
        }
    }

    private static function releaseLock($lock)
    {
        if (empty($lock)) return;
        global $db;
        try {
            if (!empty($db) && isset($db->wlink) && is_object($db->wlink) && method_exists($db->wlink, 'query')) {
                $db->wlink->query("SELECT RELEASE_LOCK(" . $db->wlink->quote($lock) . ")");
            }
        } catch (Throwable $e) {
        }
    }

    /**
     * 发放奖励：先写幂等占位记录（tid+pid 唯一键），再走 CreditsService。
     * 发放失败删除占位可重试；占位写失败绝不发钱，杜绝重复领奖。
     */
    private static function rewardAuthor($tid, $pid, $authorUid)
    {
        $reward = self::rewardSettings();
        $amount = intval($reward['amount']);
        $type = $reward['type'];
        if ($amount <= 0 || $authorUid <= 0) {
            return array('ok' => true, 'rewarded' => false, 'type' => $type, 'amount' => 0);
        }

        $exists = db_find_one(self::REWARD_TABLE, array('tid' => intval($tid), 'pid' => intval($pid)));
        if (!empty($exists)) {
            return array('ok' => true, 'rewarded' => false, 'duplicate' => true, 'type' => $type, 'amount' => 0);
        }

        global $db, $conf;
        if (empty($db)) {
            return array('ok' => false, 'message' => lang('ai_br_reward_failed'));
        }
        if (!class_exists('CreditsService')) {
            $creditsFile = APP_PATH . 'lib/CreditsService.php';
            if (is_file($creditsFile)) include_once $creditsFile;
        }
        if (!class_exists('CreditsService')) {
            return array('ok' => false, 'message' => lang('ai_br_credits_service_missing'));
        }
        if (!class_exists('DatabaseInterface')) {
            $interfaceFile = APP_PATH . 'lib/DatabaseInterface.php';
            if (is_file($interfaceFile)) include_once $interfaceFile;
        }

        // 先占位：唯一键冲突/写失败都不发钱
        try {
            $claim = db_insert(self::REWARD_TABLE, array(
                'tid' => intval($tid),
                'pid' => intval($pid),
                'uid' => intval($authorUid),
                'type' => $type,
                'amount' => $amount,
                'created' => time(),
            ));
        } catch (Throwable $e) {
            $claim = false;
        }
        if ($claim === false) {
            // 可能并发已占位：复查，存在则视为已奖励
            $exists = db_find_one(self::REWARD_TABLE, array('tid' => intval($tid), 'pid' => intval($pid)));
            if (!empty($exists)) {
                return array('ok' => true, 'rewarded' => false, 'duplicate' => true, 'type' => $type, 'amount' => 0);
            }
            return array('ok' => false, 'message' => lang('ai_br_reward_failed'));
        }

        try {
            $creditsService = new CreditsService($db, is_array($conf) ? $conf : array());
            // -1 = 不受全局每日积分操作次数限制；raw = 原样记录奖励原因
            $result = $creditsService->add(
                intval($authorUid),
                $type,
                $amount,
                lang('ai_br_reward_reason'),
                -1,
                true
            );
        } catch (Throwable $e) {
            $result = array('ok' => false, 'message' => lang('ai_br_reward_failed'));
        }

        if (empty($result['ok'])) {
            // 发放失败回滚占位，允许重试；不回显内部异常细节
            try {
                db_delete(self::REWARD_TABLE, array('tid' => intval($tid), 'pid' => intval($pid)));
            } catch (Throwable $e) {
            }
            return array('ok' => false, 'message' => lang('ai_br_reward_failed'));
        }

        // 校验实际变动额（credits_before_change 钩子可能改额）
        $change = isset($result['change']) ? intval($result['change']) : $amount;
        if ($change !== $amount) {
            try {
                db_update(self::REWARD_TABLE, array('tid' => intval($tid), 'pid' => intval($pid)), array('amount' => max(0, $change)));
            } catch (Throwable $e) {
            }
        }

        return array(
            'ok' => true,
            'rewarded' => $change > 0,
            'type' => $type,
            'amount' => max(0, $change),
            'balance' => intval($result['balance'] ?? 0),
        );
    }

    private static function notifyBestReply($tid, $pid, $actorUid, $authorUid)
    {
        try {
            $tid = intval($tid); $pid = intval($pid); $actorUid = intval($actorUid); $authorUid = intval($authorUid);
            if ($authorUid <= 0 || $authorUid === $actorUid) return;
            if (!function_exists('notify_create')) {
                $notifyFile = APP_PATH . 'model/notify.func.php';
                if (is_file($notifyFile)) include_once $notifyFile;
            }
            if (!function_exists('notify_create')) return;

            // 防重复通知：同一人对同一回复已通知过则不再刷屏（取消再标记场景）
            try {
                $dup = db_find_one('notify', array('uid' => $authorUid, 'from_uid' => $actorUid, 'type' => 'best_reply', 'tid' => $tid, 'pid' => $pid));
                if (!empty($dup)) return;
            } catch (Throwable $e) {
            }
            $actor = user_read_cache($actorUid);
            $actorName = !empty($actor['display_name']) ? $actor['display_name'] : (!empty($actor['username']) ? $actor['username'] : lang('guest'));
            $content = str_replace('{name}', $actorName, lang('ai_br_notify_content'));
            $url = thread_url($tid) . '#pid' . $pid;
            notify_create($authorUid, $actorUid, 'best_reply', $tid, $pid, $content, array(
                'message' => $content,
                'icon' => 'ti ti-medal',
                'url' => $url,
            ));
        } catch (Throwable $e) {
            // 通知失败不影响标记主流程
        }
    }

    public static function mark($tid, $pid, $uid, $gid)
    {
        $tid = intval($tid); $pid = intval($pid); $uid = intval($uid); $gid = intval($gid);
        if (empty($tid) || empty($pid) || empty($uid)) return array('ok' => false, 'message' => lang('ai_br_param_error'));
        if (!self::canMark($tid, $uid, $gid)) return array('ok' => false, 'message' => lang('ai_br_no_permission'));

        $thread = thread_read_cache($tid);
        if (empty($thread) || !empty($thread['is_deleted'])
            || (isset($thread['audit_status']) && intval($thread['audit_status']) !== 1 && $gid > 2)) {
            return array('ok' => false, 'message' => lang('ai_br_thread_invalid'));
        }

        $post = post_read_cache($pid);
        if (empty($post) || intval($post['tid']) !== $tid) return array('ok' => false, 'message' => lang('ai_br_post_not_found'));
        if (!empty($post['isfirst']) || !empty($post['is_deleted'])
            || (isset($post['audit_status']) && intval($post['audit_status']) !== 1)) {
            return array('ok' => false, 'message' => lang('ai_br_post_invalid'));
        }
        $authorUid = intval($post['uid'] ?? 0);
        if ($authorUid <= 0) return array('ok' => false, 'message' => lang('ai_br_author_not_found'));
        if ($authorUid === $uid) return array('ok' => false, 'message' => lang('ai_br_self_not_allowed'));

        $lock = self::acquireLock($tid);
        if ($lock === false) return array('ok' => false, 'message' => lang('ai_br_busy'));
        try {
            // 锁内复查，避免校验后回复被删/改审仍发奖
            $post2 = post_read_cache($pid);
            if (empty($post2) || intval($post2['tid']) !== $tid || !empty($post2['isfirst'])
                || !empty($post2['is_deleted'])
                || (isset($post2['audit_status']) && intval($post2['audit_status']) !== 1)) {
                return array('ok' => false, 'message' => lang('ai_br_post_invalid'));
            }

            $currentPid = self::getByTid($tid);
            if ($currentPid === $pid) {
                return array('ok' => true, 'rewarded' => false, 'best_pid' => $pid);
            }

            $rewardResult = self::rewardAuthor($tid, $pid, $authorUid);
            if (empty($rewardResult['ok'])) return array('ok' => false, 'message' => $rewardResult['message']);

            try {
                db_delete(self::TABLE, array('tid' => $tid));
                $inserted = db_insert(self::TABLE, array('tid' => $tid, 'pid' => $pid, 'uid' => $uid, 'created' => time()));
            } catch (Throwable $e) {
                $inserted = false;
            }
            if ($inserted === false) {
                // 奖励已占位防重复，重试同一回复可补写标记且不重复发奖
                return array('ok' => false, 'message' => lang('ai_br_busy'));
            }
            self::invalidateThreadViewCache($tid);
            self::notifyBestReply($tid, $pid, $uid, $authorUid);

            return array(
                'ok' => true,
                'best_pid' => $pid,
                'rewarded' => !empty($rewardResult['rewarded']),
                'reward_type' => $rewardResult['type'] ?? '',
                'reward_amount' => intval($rewardResult['amount'] ?? 0),
            );
        } finally {
            self::releaseLock($lock);
        }
    }

    public static function unmark($tid, $pid, $uid, $gid)
    {
        $tid = intval($tid); $pid = intval($pid); $uid = intval($uid); $gid = intval($gid);
        if (empty($tid) || empty($pid) || empty($uid)) return array('ok' => false, 'message' => lang('ai_br_param_error'));
        if (!self::canMark($tid, $uid, $gid)) return array('ok' => false, 'message' => lang('ai_br_no_permission'));

        $lock = self::acquireLock($tid);
        if ($lock === false) return array('ok' => false, 'message' => lang('ai_br_busy'));
        try {
            if (self::getByTid($tid) !== $pid) {
                return array('ok' => false, 'message' => lang('ai_br_not_best'));
            }
            db_delete(self::TABLE, array('tid' => $tid, 'pid' => $pid));
            self::invalidateThreadViewCache($tid);
            return array('ok' => true, 'best_pid' => 0);
        } finally {
            self::releaseLock($lock);
        }
    }

    /** 硬删主题：清标记与奖励记录 */
    public static function clearByTid($tid, $withReward = true)
    {
        $tid = intval($tid); if (empty($tid)) return;
        try {
            db_delete(self::TABLE, array('tid' => $tid));
            if ($withReward) db_delete(self::REWARD_TABLE, array('tid' => $tid));
        } catch (Throwable $e) {
        }
        self::invalidateThreadViewCache($tid);
    }

    public static function clearByPids($pids)
    {
        if (empty($pids) || !is_array($pids)) return;
        foreach (array_chunk(array_values(array_unique(array_map('intval', $pids))), 500) as $chunk) {
            $chunk = array_filter($chunk);
            if (empty($chunk)) continue;
            try {
                db_delete(self::TABLE, array('pid' => $chunk));
                db_delete(self::REWARD_TABLE, array('pid' => $chunk));
            } catch (Throwable $e) {
            }
        }
    }

    /** 硬删回复：清标记与该回复奖励记录；软删只清标记（保留奖励防恢复后重复领） */
    public static function clearByPid($pid, $withReward = true)
    {
        $pid = intval($pid); if (empty($pid)) return;
        try {
            $row = db_find_one(self::TABLE, array('pid' => $pid));
            db_delete(self::TABLE, array('pid' => $pid));
            if ($withReward) db_delete(self::REWARD_TABLE, array('pid' => $pid));
            if (!empty($row)) self::invalidateThreadViewCache(intval($row['tid']));
        } catch (Throwable $e) {
        }
    }
}
