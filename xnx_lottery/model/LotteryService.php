<?php
!defined('DEBUG') AND exit('Access Denied');

/** LotteryService 帖子回复抽奖：创建托管/回帖参与/开奖/发奖/退款 */
class LotteryService {
    private static $defaultSettings = array(
        'enabled_thread' => 1,
        'allow_groups' => array(1, 2, 3),
        'allow_forums' => array(),
        'notify_on_win' => 1,
        'prize_credits_types' => array('credits', 'golds', 'rmbs'),
        'prize_credits_min' => 1,
        'prize_credits_max' => 1000,
        'winner_count_min' => 1,
        'winner_count_max' => 100,
    );
    private static $schemaChecked = false;
    private static $hasGrantStatus = false;
    private static $hasGrantStatusText = false;
    private static $hasParticipantPid = false;
    private static $openTidQueried = array();
    private static $tidStatusSet = array();

    public static function getSettings() {
        $s = setting_get('xnx_lottery');
        if (empty($s) || !is_array($s)) return self::$defaultSettings;
        unset($s['enabled_sidebar'], $s['sidebar_daily_limit'], $s['winners_show_sources'], $s['join_credits_max']);
        return array_merge(self::$defaultSettings, $s);
    }
    public static function saveSettings($arr) {
        unset($arr['enabled_sidebar'], $arr['sidebar_daily_limit'], $arr['winners_show_sources'], $arr['join_credits_max']);
        return setting_set('xnx_lottery', $arr) !== FALSE;
    }
    public static function isThreadLotteryEnabled() {
        $s = self::getSettings();
        return !empty($s['enabled_thread']);
    }
    public static function formatCountdown($seconds) {
        $seconds = intval($seconds);
        if ($seconds <= 0) return '00:00:00';
        $d = intval(floor($seconds / 86400));
        $h = intval(floor(($seconds % 86400) / 3600));
        $m = intval(floor(($seconds % 3600) / 60));
        $s = $seconds % 60;
        $pad = function($n) { return $n < 10 ? '0' . $n : '' . $n; };
        return ($d > 0 ? $d . 'd ' : '') . $pad($h) . ':' . $pad($m) . ':' . $pad($s);
    }
    public static function isMedalPluginEnabled() {
        if (function_exists('plugin_paths_enabled')) {
            foreach (plugin_paths_enabled() as $path => $pconf) {
                if (file_name($path) === 'xnx_medal') return true;
            }
        }
        return class_exists('MedalService', false);
    }
    public static function getCreditsTypeLabel($ctype) {
        global $conf;
        $ctype = strval($ctype);
        if (isset($conf[$ctype . '_name']) && $conf[$ctype . '_name'] !== '') return $conf[$ctype . '_name'];
        $core = lang($ctype . '_label');
        if (strpos($core, 'lang[') !== 0) return $core;
        $plugin = lang('xnx_lottery_prize_credits_type_' . $ctype);
        if (strpos($plugin, 'lang[') !== 0) return $plugin;
        $d = array('credits' => '积分', 'golds' => '金币', 'rmbs' => 'R币');
        return isset($d[$ctype]) ? $d[$ctype] : $ctype;
    }
    public static function formatPrizeName($prize) {
        if (!is_array($prize)) return lang('xnx_lottery_prize_default');
        $type = isset($prize['type']) ? $prize['type'] : 'custom';
        if ($type === 'credits') {
            return intval(isset($prize['amount']) ? $prize['amount'] : 0) . ' '
                . self::getCreditsTypeLabel(isset($prize['credits_type']) ? $prize['credits_type'] : 'credits');
        }
        if ($type === 'medal') {
            if (!empty($prize['medal_name'])) return $prize['medal_name'];
            if (!empty($prize['name'])) return $prize['name'];
            return lang('xnx_lottery_prize_type_medal');
        }
        return !empty($prize['name']) ? $prize['name'] : lang('xnx_lottery_prize_default');
    }
    // 新图走本站上传目录；旧 http(s)/相对链接兼容显示；其余协议丢弃
    public static function sanitizePrizeImage($url) {
        $url = trim(strval($url));
        if ($url === '' || strlen($url) > 500) return '';
        if (preg_match('/[\s"\'<>\\\\]/', $url)) return '';
        if (preg_match('#^https?://#i', $url)) return $url;
        if (strpos($url, '//') === 0) return '';
        // 本站相对路径；子目录安装时 upload_url 带 base_path 前缀（如 /demo/upload/...），一并放行
        if (preg_match('#^(/?upload/|/?plugin/)#', $url)) return $url;
        if (preg_match('#^/[^/]+/(upload|plugin)/#', $url)) return $url;
        return '';
    }
    // 运行时补表/补列兜底，升级脚本没跑到后台也不白屏；每请求最多查一次
    public static function ensureSchema() {
        if (self::$schemaChecked) return;
        self::$schemaChecked = true;
        global $db;
        try {
            db_exec("CREATE TABLE IF NOT EXISTS {$db->tablepre}xnx_lottery_activity (
                id int unsigned NOT NULL AUTO_INCREMENT, tid int unsigned NOT NULL DEFAULT 0,
                uid int unsigned NOT NULL DEFAULT 0, prizes text NOT NULL,
                winner_count int unsigned NOT NULL DEFAULT 1, draw_mode tinyint unsigned NOT NULL DEFAULT 0,
                draw_time int unsigned NOT NULL DEFAULT 0, status tinyint unsigned NOT NULL DEFAULT 0,
                join_mode tinyint unsigned NOT NULL DEFAULT 0, join_credits_type varchar(20) NOT NULL DEFAULT '',
                join_credits_amount int unsigned NOT NULL DEFAULT 0, allow_groups text NOT NULL,
                exclude_author tinyint unsigned NOT NULL DEFAULT 0, participants_count int unsigned NOT NULL DEFAULT 0,
                create_time int unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (id), KEY tid (tid), KEY uid (uid), KEY status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            db_exec("CREATE TABLE IF NOT EXISTS {$db->tablepre}xnx_lottery_participant (
                id int unsigned NOT NULL AUTO_INCREMENT, activity_id int unsigned NOT NULL DEFAULT 0,
                uid int unsigned NOT NULL DEFAULT 0, pid int unsigned NOT NULL DEFAULT 0,
                join_time int unsigned NOT NULL DEFAULT 0, is_winner tinyint unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (id), UNIQUE KEY uk_activity_uid (activity_id, uid),
                KEY activity_id (activity_id), KEY uid (uid)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            db_exec("CREATE TABLE IF NOT EXISTS {$db->tablepre}xnx_lottery_winner (
                id int unsigned NOT NULL AUTO_INCREMENT, activity_id int unsigned NOT NULL DEFAULT 0,
                uid int unsigned NOT NULL DEFAULT 0, prize_type varchar(20) NOT NULL DEFAULT '',
                prize_data text NOT NULL, prize_time int unsigned NOT NULL DEFAULT 0,
                source varchar(20) NOT NULL DEFAULT 'thread',
                grant_status tinyint unsigned NOT NULL DEFAULT 1,
                grant_status_text varchar(100) NOT NULL DEFAULT '',
                PRIMARY KEY (id), KEY activity_id (activity_id), KEY uid (uid), KEY source (source)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) { error_log('xnx_lottery ensure tables failed: ' . $e->getMessage()); }
        try {
            $names = array();
            $cols = db_sql_find("SHOW COLUMNS FROM {$db->tablepre}xnx_lottery_winner");
            if ($cols) foreach ($cols as $c) $names[$c['Field']] = 1;
            if (!isset($names['grant_status'])) {
                db_exec("ALTER TABLE {$db->tablepre}xnx_lottery_winner ADD COLUMN grant_status tinyint unsigned NOT NULL DEFAULT 1");
            }
            self::$hasGrantStatus = true;
            try {
                if (!isset($names['grant_status_text'])) {
                    db_exec("ALTER TABLE {$db->tablepre}xnx_lottery_winner ADD COLUMN grant_status_text varchar(100) NOT NULL DEFAULT ''");
                }
                self::$hasGrantStatusText = true;
            } catch (Throwable $e2) { self::$hasGrantStatusText = false; }
        } catch (Throwable $e) { self::$hasGrantStatus = false; self::$hasGrantStatusText = false; }
        try {
            $names = array();
            $cols = db_sql_find("SHOW COLUMNS FROM {$db->tablepre}xnx_lottery_participant");
            if ($cols) foreach ($cols as $c) $names[$c['Field']] = 1;
            if (!isset($names['pid'])) {
                db_exec("ALTER TABLE {$db->tablepre}xnx_lottery_participant ADD COLUMN pid int unsigned NOT NULL DEFAULT 0");
            }
            self::$hasParticipantPid = true;
        } catch (Throwable $e) { self::$hasParticipantPid = false; }
    }
    // 活动级互斥锁（编辑/开奖/强制结束共用）：不用 status 当锁，
    // 旧版编辑把 status 改成 1 当锁，进程中断就永久卡在「已开奖」且后台无按钮可救
    private static function lockActivity($activity_id) {
        global $db;
        $key = 'xnx_lottery_act_' . intval($activity_id);
        try {
            if (empty($db->wlink) && method_exists($db, 'connect_master')) $db->connect_master();
            if (empty($db->wlink)) return array(-1, $key); // 锁不可用：降级靠 CAS
            $stmt = $db->wlink->prepare('SELECT GET_LOCK(?, ?) AS lk');
            $stmt->execute(array($key, 5));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            return array(!empty($row) && intval($row['lk']) === 1 ? 1 : 0, $key); // 1 已锁 / 0 忙
        } catch (Throwable $e) {
            error_log('xnx_lottery GET_LOCK failed: ' . $e->getMessage());
            return array(-1, $key);
        }
    }
    private static function unlockActivity($key) {
        global $db;
        try {
            if (!empty($db->wlink)) {
                $stmt = $db->wlink->prepare('SELECT RELEASE_LOCK(?)');
                $stmt->execute(array($key));
                $stmt->closeCursor();
            }
        } catch (Throwable $e) { /* 释放失败连接关闭时自动释放 */ }
    }
    public static function createActivity($data) {
        $prizes = isset($data['prizes']) ? $data['prizes'] : array();
        $allow_groups = isset($data['allow_groups']) ? $data['allow_groups'] : array();
        if (is_array($allow_groups)) $allow_groups = array_values(array_map('intval', $allow_groups));
        $draw_mode = intval(isset($data['draw_mode']) ? $data['draw_mode'] : 0) === 1 ? 1 : 0;
        $r = db_insert('xnx_lottery_activity', array(
            'tid' => intval(isset($data['tid']) ? $data['tid'] : 0),
            'uid' => intval(isset($data['uid']) ? $data['uid'] : 0),
            'prizes' => is_string($prizes) ? $prizes : xn_json_encode($prizes),
            'winner_count' => max(1, intval(isset($data['winner_count']) ? $data['winner_count'] : 1)),
            'draw_mode' => $draw_mode,
            'draw_time' => $draw_mode === 1 ? intval(isset($data['draw_time']) ? $data['draw_time'] : 0) : 0,
            'status' => 0,
            'join_mode' => 0, 'join_credits_type' => '', 'join_credits_amount' => 0,
            'allow_groups' => is_string($allow_groups) ? $allow_groups : xn_json_encode($allow_groups),
            'exclude_author' => intval(isset($data['exclude_author']) ? $data['exclude_author'] : 0) ? 1 : 0,
            'participants_count' => 0,
            'create_time' => time(),
        ));
        return $r ? intval($r) : 0;
    }
    public static function getActivity($id) {
        return db_find_one('xnx_lottery_activity', array('id' => intval($id)));
    }
    public static function getActivityByTid($tid) {
        return db_find_one('xnx_lottery_activity', array('tid' => intval($tid)));
    }
    // 批量查抽奖帖状态（列表标题图标，防 N+1）：0 进行中 / 1 已开奖 / 2 已结束
    public static function getLotteryTidStatuses($tids) {
        if (!self::isThreadLotteryEnabled()) return array();
        $want = array();
        foreach ((array)$tids as $tid) {
            $tid = intval($tid);
            if ($tid > 0 && !isset(self::$openTidQueried[$tid])) $want[$tid] = $tid;
        }
        if (!empty($want)) {
            foreach ($want as $tid) self::$openTidQueried[$tid] = true;
            try {
                global $db;
                $in = implode(',', array_map('intval', array_values($want)));
                $rows = db_sql_find("SELECT tid, status FROM {$db->tablepre}xnx_lottery_activity WHERE tid IN (" . $in . ")");
                foreach ((array)$rows as $row) self::$tidStatusSet[intval($row['tid'])] = intval($row['status']);
            } catch (Throwable $e) { /* 表未建等异常时不显示图标，不影响列表 */ }
        }
        $out = array();
        foreach ((array)$tids as $tid) {
            $tid = intval($tid);
            if (isset(self::$tidStatusSet[$tid])) $out[$tid] = self::$tidStatusSet[$tid];
        }
        return $out;
    }
    public static function updateActivity($id, $data) {
        return db_update('xnx_lottery_activity', array('id' => intval($id)), $data);
    }
    // 列表参与人数以参与表实际计数为准（批量一次查询），列值漂移不误导后台锁定判断
    private static function fillParticipantsCount($list) {
        if (empty($list)) return $list;
        $ids = array();
        foreach ($list as $row) $ids[] = intval($row['id']);
        try {
            global $db;
            $rows = db_sql_find("SELECT activity_id, COUNT(*) AS c FROM {$db->tablepre}xnx_lottery_participant"
                . " WHERE activity_id IN (" . implode(',', $ids) . ") GROUP BY activity_id");
            $map = array();
            foreach ((array)$rows as $r) $map[intval($r['activity_id'])] = intval($r['c']);
            foreach ($list as &$row) $row['participants_count'] = isset($map[intval($row['id'])]) ? $map[intval($row['id'])] : 0;
            unset($row);
        } catch (Throwable $e) { /* 计数失败保留列值 */ }
        return $list;
    }
    public static function getActivitiesByStatus($status, $page = 1, $pagesize = 20) {
        self::ensureSchema();
        $cond = array();
        if ($status !== null) $cond['status'] = intval($status);
        $list = db_find('xnx_lottery_activity', $cond, array('id' => -1), $page, $pagesize, 'id');
        return array('list' => self::fillParticipantsCount($list ?: array()),
            'count' => intval(db_count('xnx_lottery_activity', $cond)));
    }
    public static function getThreadActivities($page = 1, $pagesize = 20, $status = null, $keyword = '') {
        self::ensureSchema();
        $keyword = trim(strval($keyword));
        if ($keyword === '') return self::getActivitiesByStatus($status, $page, $pagesize);
        global $db;
        $page = max(1, intval($page)); $pagesize = max(1, intval($pagesize));
        $where = array(); $params = array();
        if ($status !== null) { $where[] = 'a.status = ?'; $params[] = intval($status); }
        if (ctype_digit($keyword)) {
            $where[] = '(a.id = ? OR a.tid = ? OR a.uid = ?)';
            $params[] = intval($keyword); $params[] = intval($keyword); $params[] = intval($keyword);
        } else {
            // user 表没有 display_name 列（那是运行时拼的），昵称列是 nickname；
            // 旧版写 u.display_name 一搜索就 SQL 报错白屏
            $like = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $keyword) . '%';
            $where[] = '(t.subject LIKE ? OR u.username LIKE ? OR u.nickname LIKE ? OR a.prizes LIKE ?)';
            $params[] = $like; $params[] = $like; $params[] = $like; $params[] = $like;
        }
        $from = "FROM {$db->tablepre}xnx_lottery_activity a"
            . " LEFT JOIN {$db->tablepre}thread t ON t.tid = a.tid"
            . " LEFT JOIN {$db->tablepre}user u ON u.uid = a.uid"
            . ' WHERE ' . implode(' AND ', $where);
        $count_row = db_sql_find_one_prepared("SELECT COUNT(*) AS c $from", $params);
        $list = db_sql_find_prepared("SELECT a.* $from ORDER BY a.id DESC LIMIT " . (($page - 1) * $pagesize) . ", $pagesize", $params);
        return array('list' => self::fillParticipantsCount($list ?: array()),
            'count' => intval(isset($count_row['c']) ? $count_row['c'] : 0));
    }
    public static function joinThreadLottery($tid, $uid, $pid = 0) {
        $tid = intval($tid); $uid = intval($uid);
        if ($tid <= 0 || $uid <= 0) return array('ok' => false, 'message' => lang('xnx_lottery_invalid_param'));
        if (!self::isThreadLotteryEnabled()) return array('ok' => false, 'message' => lang('xnx_lottery_activity_not_found_or_ended'));
        $activity = self::getActivityByTid($tid);
        if (empty($activity)) return array('ok' => false, 'message' => lang('xnx_lottery_activity_not_found_or_ended'));
        if (self::maybeAutoDraw($activity)) return array('ok' => false, 'message' => lang('xnx_lottery_activity_not_found_or_ended'));
        if (intval($activity['status']) !== 0) return array('ok' => false, 'message' => lang('xnx_lottery_activity_not_found_or_ended'));
        $activity_id = intval($activity['id']);
        // 用户组以数据库为准；游客/待验证/禁止组不参与
        $user = function_exists('user_read_cache') ? user_read_cache($uid) : array();
        $gid = isset($user['gid']) ? intval($user['gid']) : 0;
        if ($gid === 0 || $gid === 6 || $gid === 7) return array('ok' => false, 'message' => lang('xnx_lottery_group_not_allowed'));
        if (function_exists('thread_read_cache')) {
            $thread = thread_read_cache($tid);
            if (empty($thread)
                || (isset($thread['is_deleted']) && intval($thread['is_deleted']) === 1)
                || (isset($thread['audit_status']) && intval($thread['audit_status']) !== 1)) {
                return array('ok' => false, 'message' => lang('xnx_lottery_activity_not_found_or_ended'));
            }
            if (function_exists('forum_access_user') && !forum_access_user(intval($thread['fid']), $gid, 'allowread')) {
                return array('ok' => false, 'message' => lang('xnx_lottery_group_not_allowed'));
            }
        }
        $allow_groups = json_decode($activity['allow_groups'], true);
        if (is_array($allow_groups) && !empty($allow_groups)
            && !in_array($gid, array_map('intval', $allow_groups), true)) {
            return array('ok' => false, 'message' => lang('xnx_lottery_group_not_allowed'));
        }
        if (intval($activity['exclude_author']) === 1 && $uid === intval($activity['uid'])) {
            return array('ok' => false, 'message' => lang('xnx_lottery_author_excluded'));
        }
        if (!empty(db_find_one('xnx_lottery_participant', array('activity_id' => $activity_id, 'uid' => $uid)))) {
            return array('ok' => true, 'message' => lang('xnx_lottery_already_joined'));
        }
        self::ensureSchema();
        global $db;
        $row = array('activity_id' => $activity_id, 'uid' => $uid, 'join_time' => time(), 'is_winner' => 0);
        if (self::$hasParticipantPid) $row['pid'] = intval($pid);
        list($sqladd, $params) = db_array_to_insert_sqladd($row);
        $inserted = 0;
        if ($sqladd) {
            $stmt = $db->prepare("INSERT IGNORE INTO {$db->tablepre}xnx_lottery_participant $sqladd", $params);
            if ($stmt) { $inserted = intval($stmt->rowCount()); $stmt->closeCursor(); }
        }
        if ($inserted === 0) return array('ok' => true, 'message' => lang('xnx_lottery_already_joined'));
        db_update('xnx_lottery_activity', array('id' => $activity_id), array('participants_count+' => 1));
        return array('ok' => true, 'message' => lang('xnx_lottery_join_success'));
    }
    // 删回复取消资格（已开奖不动）；还有其他有效回复则换绑保留
    public static function removeParticipantByPid($pid, $tid, $uid) {
        $pid = intval($pid); $tid = intval($tid); $uid = intval($uid);
        if ($pid <= 0 || $tid <= 0 || $uid <= 0) return;
        $activity = self::getActivityByTid($tid);
        if (empty($activity) || intval($activity['status']) !== 0) return;
        self::ensureSchema();
        if (!self::$hasParticipantPid) return;
        $row = db_find_one('xnx_lottery_participant', array('activity_id' => intval($activity['id']), 'uid' => $uid, 'pid' => $pid));
        if (empty($row)) return;
        $rows = db_find('post', array('tid' => $tid, 'uid' => $uid, 'isfirst' => 0), array('pid' => 1), 1, 20, 'pid');
        if ($rows) foreach ($rows as $r) {
            if (intval($r['pid']) !== $pid
                && (!isset($r['is_deleted']) || intval($r['is_deleted']) === 0)
                && (!isset($r['audit_status']) || intval($r['audit_status']) === 1)) {
                db_update('xnx_lottery_participant', array('id' => intval($row['id'])), array('pid' => intval($r['pid'])));
                return;
            }
        }
        db_delete('xnx_lottery_participant', array('id' => intval($row['id'])));
        $count = db_count('xnx_lottery_participant', array('activity_id' => intval($activity['id'])));
        db_update('xnx_lottery_activity', array('id' => intval($activity['id'])), array('participants_count' => intval($count)));
    }
    // 到时自动开奖（系统触发，无需操作人权限）
    public static function maybeAutoDraw($activity) {
        if (empty($activity)) return false;
        if (intval($activity['draw_mode']) === 1 && intval($activity['status']) === 0
            && intval($activity['draw_time']) > 0 && intval($activity['draw_time']) <= time()) {
            self::drawThreadLottery(intval($activity['id']), 0);
            return true;
        }
        return false;
    }
    public static function drawThreadLottery($activity_id, $operator_uid = 0) {
        $activity_id = intval($activity_id);
        list($lock_state, $lock_key) = self::lockActivity($activity_id);
        if ($lock_state === 0) return array('ok' => false, 'message' => lang('xnx_lottery_draw_locked'));
        try {
            $activity = self::getActivity($activity_id);
            if (empty($activity)) return array('ok' => false, 'message' => lang('xnx_lottery_activity_not_found'));
            if (intval($activity['status']) !== 0) return array('ok' => false, 'message' => lang('xnx_lottery_activity_already_ended'));
            if (!db_update('xnx_lottery_activity', array('id' => $activity_id, 'status' => 0), array('status' => 1))) {
                return array('ok' => false, 'message' => lang('xnx_lottery_draw_locked'));
            }
            $participants = db_find('xnx_lottery_participant', array('activity_id' => $activity_id), array('id' => 1), 1, 1000000, 'id');
            $candidates = array();
            $exclude_author = intval($activity['exclude_author']) === 1;
            if (!empty($participants)) foreach ($participants as $p) {
                $p_uid = intval($p['uid']);
                if ($exclude_author && $p_uid === intval($activity['uid'])) continue;
                $u = function_exists('user_read_cache') ? user_read_cache($p_uid) : array();
                if (empty($u)) continue;
                $g = isset($u['gid']) ? intval($u['gid']) : 0;
                if ($g === 0 || $g === 7) continue;
                $candidates[] = $p_uid;
            }
            $prizes = json_decode($activity['prizes'], true);
            $prize = (is_array($prizes) && !empty($prizes) && is_array($prizes[0]))
                ? $prizes[0] : array('type' => 'custom', 'name' => lang('xnx_lottery_prize_default'));
            if (empty($candidates)) {
                $refund_ok = self::refundEscrow($activity, intval($activity['winner_count']));
                db_update('xnx_lottery_activity', array('id' => $activity_id), array('status' => 2));
                return array('ok' => true, 'winners' => array(), 'refund_ok' => $refund_ok,
                    'message' => lang('xnx_lottery_no_participants'));
            }
            $winner_count = intval($activity['winner_count']);
            $actual = max(0, min($winner_count, count($candidates)));
            $winner_uids = array();
            $keys = array_keys($candidates);
            for ($i = 0; $i < $actual; $i++) {
                $idx = random_int(0, count($keys) - 1);
                $winner_uids[] = $candidates[$keys[$idx]];
                array_splice($keys, $idx, 1);
            }
            $winners = array();
            foreach ($winner_uids as $w_uid) $winners[] = array('uid' => $w_uid, 'prize' => $prize);
            $grant_failed = self::grantPrizes($activity, $winners);
            foreach ($winner_uids as $w_uid) {
                db_update('xnx_lottery_participant', array('activity_id' => $activity_id, 'uid' => intval($w_uid)), array('is_winner' => 1));
            }
            $refund_ok = true;
            if ($actual < $winner_count) $refund_ok = self::refundEscrow($activity, $winner_count - $actual);
            db_update('xnx_lottery_activity', array('id' => $activity_id), array('status' => 2));
            return array('ok' => true, 'winners' => $winners, 'grant_failed' => $grant_failed,
                'refund_ok' => $refund_ok, 'message' => lang('xnx_lottery_draw_success'));
        } catch (Throwable $e) {
            // Error 也要兜底，否则活动永久卡在 status=1 后台无按钮可救
            error_log('xnx_lottery draw failed activity=' . $activity_id . ' ' . $e->getMessage());
            try {
                $activity = self::getActivity($activity_id);
                if (!empty($activity) && intval($activity['status']) === 1) {
                    // 已生成的中奖行份额留给补发，只退还没生成中奖行的份额，防退款+补发双发
                    $shares = max(0, intval($activity['winner_count']) - self::countWinnerRows($activity_id));
                    self::refundEscrow($activity, $shares);
                    db_update('xnx_lottery_activity', array('id' => $activity_id), array('status' => 2));
                }
            } catch (Throwable $e2) { error_log('xnx_lottery draw recover failed: ' . $e2->getMessage()); }
            return array('ok' => false, 'message' => lang('xnx_lottery_load_failed'));
        } finally {
            if ($lock_state === 1) self::unlockActivity($lock_key);
        }
    }
    // 强制结束：未生成中奖行的托管份额退回（未发成功的中奖行留给补发，不退防双发）
    public static function forceEndActivity($activity_id) {
        $activity_id = intval($activity_id);
        list($lock_state, $lock_key) = self::lockActivity($activity_id);
        if ($lock_state === 0) return array('ok' => false, 'message' => lang('xnx_lottery_draw_locked'));
        try {
            $activity = self::getActivity($activity_id);
            if (empty($activity) || intval($activity['status']) === 2) {
                return array('ok' => false, 'message' => lang('xnx_lottery_activity_already_ended'));
            }
            $affected = db_update('xnx_lottery_activity',
                array('id' => $activity_id, 'status' => intval($activity['status'])), array('status' => 2));
            if (!$affected) return array('ok' => false, 'message' => lang('xnx_lottery_draw_locked'));
            $shares = max(0, intval($activity['winner_count']) - self::countWinnerRows($activity_id));
            return array('ok' => true, 'refund_ok' => self::refundEscrow($activity, $shares));
        } catch (Throwable $e) {
            error_log('xnx_lottery force end failed activity=' . $activity_id . ' ' . $e->getMessage());
            return array('ok' => false, 'message' => lang('xnx_lottery_load_failed'));
        } finally {
            if ($lock_state === 1) self::unlockActivity($lock_key);
        }
    }
    // 恢复卡死活动：status=1 且无中奖记录（旧版编辑锁/开奖中断）→ 回到进行中；
    // 已有中奖记录 → 落到已结束，未发成功的在中奖记录里补发
    public static function recoverActivity($activity_id) {
        $activity_id = intval($activity_id);
        list($lock_state, $lock_key) = self::lockActivity($activity_id);
        if ($lock_state === 0) return array('ok' => false, 'message' => lang('xnx_lottery_draw_locked'));
        try {
            $activity = self::getActivity($activity_id);
            if (empty($activity)) return array('ok' => false, 'message' => lang('xnx_lottery_activity_not_found'));
            if (intval($activity['status']) !== 1) {
                return array('ok' => false, 'message' => lang('xnx_lottery_admin_recover_not_needed'));
            }
            $target = self::countWinnerRows($activity_id) > 0 ? 2 : 0;
            if (!db_update('xnx_lottery_activity', array('id' => $activity_id, 'status' => 1), array('status' => $target))) {
                return array('ok' => false, 'message' => lang('xnx_lottery_draw_locked'));
            }
            return array('ok' => true, 'message' => lang('xnx_lottery_admin_recover_ok'));
        } catch (Throwable $e) {
            error_log('xnx_lottery recover failed activity=' . $activity_id . ' ' . $e->getMessage());
            return array('ok' => false, 'message' => lang('xnx_lottery_load_failed'));
        } finally {
            if ($lock_state === 1) self::unlockActivity($lock_key);
        }
    }
    private static function countWinnerRows($activity_id) {
        self::ensureSchema();
        return intval(db_count('xnx_lottery_winner', array('activity_id' => intval($activity_id), 'source' => 'thread')));
    }
    public static function refundEscrow($activity, $shares) {
        $shares = intval($shares);
        if ($shares <= 0 || empty($activity)) return true;
        $prizes = json_decode(isset($activity['prizes']) ? $activity['prizes'] : '', true);
        $prize = (is_array($prizes) && !empty($prizes) && is_array($prizes[0])) ? $prizes[0] : array();
        if (!isset($prize['type']) || $prize['type'] !== 'credits') return true;
        $amount = intval(isset($prize['amount']) ? $prize['amount'] : 0) * $shares;
        if ($amount <= 0) return true;
        global $db, $conf;
        include_once APP_PATH . 'lib/CreditsService.php';
        $cs = new CreditsService($db, $conf);
        $r = $cs->add(intval($activity['uid']), isset($prize['credits_type']) ? $prize['credits_type'] : 'credits', $amount, 'lottery_refund', -1);
        $ok = !empty($r['ok']) && isset($r['change']) && intval($r['change']) === $amount;
        if (!$ok) error_log('xnx_lottery refund failed activity=' . intval($activity['id']) . ' amount=' . $amount);
        return $ok;
    }
    // 返回发奖失败人数（后台开奖提示用，失败的在中奖记录里补发）
    public static function grantPrizes($activity, $winners) {
        if (empty($winners) || !is_array($winners)) return 0;
        $failed = 0;
        self::ensureSchema();
        $settings = self::getSettings();
        $activity_id = intval(isset($activity['id']) ? $activity['id'] : 0);
        $tid = intval(isset($activity['tid']) ? $activity['tid'] : 0);
        global $db, $conf;
        include_once APP_PATH . 'lib/CreditsService.php';
        $cs = new CreditsService($db, $conf);
        $medal_enabled = self::isMedalPluginEnabled();
        foreach ($winners as $w) {
            $uid = intval(isset($w['uid']) ? $w['uid'] : 0);
            if ($uid <= 0) continue;
            $prize = isset($w['prize']) && is_array($w['prize']) ? $w['prize'] : array();
            // 幂等：同一活动同一人只发一次
            $existing = db_find_one('xnx_lottery_winner', array('activity_id' => $activity_id, 'uid' => $uid, 'source' => 'thread'));
            if (!empty($existing) && (!self::$hasGrantStatus || intval($existing['grant_status']) === 1)) continue;
            $winner_id = !empty($existing) ? intval($existing['id']) : 0;
            if ($winner_id <= 0) {
                $row = array('activity_id' => $activity_id, 'uid' => $uid,
                    'prize_type' => isset($prize['type']) ? $prize['type'] : 'custom',
                    'prize_data' => xn_json_encode($prize), 'prize_time' => time(), 'source' => 'thread');
                if (self::$hasGrantStatus) $row['grant_status'] = 0;
                $winner_id = intval(db_insert('xnx_lottery_winner', $row));
            }
            $ok = self::dispatchPrize($uid, $prize, $cs, $medal_enabled, 'lottery_win');
            if (!$ok) $failed++;
            if (self::$hasGrantStatus && $winner_id > 0) {
                db_update('xnx_lottery_winner', array('id' => $winner_id), array('grant_status' => $ok ? 1 : 0));
            }
            if ($ok && !empty($settings['notify_on_win'])) {
                self::sendWinNotify($uid, $tid, $prize);
                // hook: xnx_lottery_grant_end.php
            }
        }
        return $failed;
    }
    private static function dispatchPrize($uid, $prize, $cs, $medal_enabled, $reason) {
        $type = isset($prize['type']) ? $prize['type'] : 'custom';
        if ($type === 'credits') {
            $ctype = isset($prize['credits_type']) ? $prize['credits_type'] : (isset($prize['ctype']) ? $prize['ctype'] : 'credits');
            if (!in_array($ctype, array('credits', 'golds', 'rmbs'), true)) return false;
            $amount = intval(isset($prize['amount']) ? $prize['amount'] : (isset($prize['value']) ? $prize['value'] : 0));
            if ($amount <= 0) return false;
            $r = $cs->add($uid, $ctype, $amount, $reason, -1);
            return !empty($r['ok']) && isset($r['change']) && intval($r['change']) === $amount;
        }
        if ($type === 'medal') {
            $medal_id = intval(isset($prize['medal_id']) ? $prize['medal_id'] : (isset($prize['id']) ? $prize['id'] : 0));
            if ($medal_id <= 0 || !$medal_enabled || !class_exists('MedalService')) return false;
            MedalService::getInstance()->grantMedal($uid, $medal_id, $reason); // false=已拥有，视为已发
            return true;
        }
        return true;
    }
    private static function sendWinNotify($uid, $tid, $prize) {
        if (!function_exists('notify_create')) return;
        $prize_name = self::formatPrizeName($prize);
        global $conf;
        $tmpl = '';
        $file = APP_PATH . 'plugin/xnx_lottery/lang/' . (isset($conf['lang']) ? $conf['lang'] : 'zh-cn') . '.php';
        if (is_file($file)) {
            $pack = include $file;
            if (is_array($pack) && isset($pack['xnx_lottery_win_notify'])) $tmpl = $pack['xnx_lottery_win_notify'];
        }
        if ($tmpl === '') $tmpl = lang('xnx_lottery_win_notify');
        $content = strpos($tmpl, 'lang[') === 0
            ? '恭喜您在帖子抽奖中获奖，奖品：' . $prize_name
            : str_replace('{prize}', $prize_name, $tmpl);
        notify_create($uid, 0, 'system', intval($tid), 0, $content);
    }

    // 后台编辑抽奖：已开奖全锁；有人参与锁奖品类型/积分/名额；无人参与改积分自动补扣/退差额
    public static function editActivity($activity_id, $data, $operator_uid = 0) {
        $activity_id = intval($activity_id);
        list($lock_state, $lock_key) = self::lockActivity($activity_id);
        if ($lock_state === 0) return array('ok' => false, 'message' => lang('xnx_lottery_draw_locked'));
        try {
            return self::editActivityInner($activity_id, $data, $operator_uid);
        } catch (Throwable $e) {
            error_log('xnx_lottery edit failed activity=' . $activity_id . ' ' . $e->getMessage());
            return array('ok' => false, 'message' => lang('xnx_lottery_load_failed'));
        } finally {
            if ($lock_state === 1) self::unlockActivity($lock_key);
        }
    }
    private static function editActivityInner($activity_id, $data, $operator_uid = 0) {
        $activity = self::getActivity($activity_id);
        if (empty($activity)) return array('ok' => false, 'message' => lang('xnx_lottery_activity_not_found'));
        if (intval($activity['status']) !== 0) {
            return array('ok' => false, 'message' => lang('xnx_lottery_admin_edit_locked_ended'));
        }
        $participants = intval(db_count('xnx_lottery_participant', array('activity_id' => $activity_id)));
        $settings = self::getSettings();
        $old_prizes = json_decode($activity['prizes'], true);
        $old = (is_array($old_prizes) && !empty($old_prizes) && is_array($old_prizes[0])) ? $old_prizes[0] : array('type' => 'custom');
        $old_type = isset($old['type']) ? $old['type'] : 'custom';
        $new_type = isset($data['prize_type']) ? strval($data['prize_type']) : $old_type;
        if (!in_array($new_type, array('credits', 'custom', 'medal'), true)) $new_type = $old_type;
        $winner_count = intval(isset($data['winner_count']) ? $data['winner_count'] : $activity['winner_count']);
        $credits_type = isset($data['credits_type']) ? strval($data['credits_type']) : (isset($old['credits_type']) ? $old['credits_type'] : 'credits');
        $amount = intval(isset($data['amount']) ? $data['amount'] : (isset($old['amount']) ? $old['amount'] : 0));
        if ($participants > 0) {
            // 有人参与：奖金相关字段服务端强制锁定为原值，提交什么都不生效
            $new_type = $old_type; $winner_count = intval($activity['winner_count']);
            $credits_type = isset($old['credits_type']) ? $old['credits_type'] : 'credits';
            $amount = intval(isset($old['amount']) ? $old['amount'] : 0);
        }
        $wc_min = intval(isset($settings['winner_count_min']) ? $settings['winner_count_min'] : 1);
        $wc_max = intval(isset($settings['winner_count_max']) ? $settings['winner_count_max'] : 100);
        if ($winner_count !== intval($activity['winner_count'])
            && ($winner_count < $wc_min || $winner_count > $wc_max)) {
            return array('ok' => false, 'message' => str_replace(array('{min}', '{max}'), array($wc_min, $wc_max), lang('xnx_lottery_post_winner_count_range')));
        }
        $new_prize = array('type' => $new_type);
        if ($new_type === 'credits') {
            $allowed = isset($settings['prize_credits_types']) && is_array($settings['prize_credits_types'])
                ? $settings['prize_credits_types'] : array('credits', 'golds', 'rmbs');
            $old_ctype0 = isset($old['credits_type']) ? $old['credits_type'] : 'credits';
            if ($credits_type !== $old_ctype0 && !in_array($credits_type, $allowed, true)) {
                return array('ok' => false, 'message' => lang('xnx_lottery_invalid_param'));
            }
            $min = intval(isset($settings['prize_credits_min']) ? $settings['prize_credits_min'] : 1);
            $max = intval(isset($settings['prize_credits_max']) ? $settings['prize_credits_max'] : 1000);
            if ($amount !== intval(isset($old['amount']) ? $old['amount'] : 0)
                && ($amount < $min || $amount > $max)) {
                return array('ok' => false, 'message' => str_replace(array('{min}', '{max}'), array($min, $max), lang('xnx_lottery_post_prize_credits_range')));
            }
            $new_prize['credits_type'] = $credits_type;
            $new_prize['amount'] = $amount;
            $name = isset($data['name']) ? mb_substr(trim(strval($data['name'])), 0, 100) : '';
            if ($name !== '') $new_prize['name'] = $name;
        } elseif ($new_type === 'medal') {
            $new_prize = $old; // 勋章奖品保留原勋章，只允许改名称/图片
            $name = isset($data['name']) ? mb_substr(trim(strval($data['name'])), 0, 100) : '';
            if ($name !== '') $new_prize['name'] = $name;
        } else {
            $name = isset($data['name']) ? mb_substr(trim(strval($data['name'])), 0, 100) : '';
            if ($name === '') return array('ok' => false, 'message' => lang('xnx_lottery_post_prize_name_required'));
            $new_prize['name'] = $name;
        }
        $image = self::sanitizePrizeImage(isset($data['image']) ? $data['image'] : '');
        if ($image !== '') $new_prize['image'] = $image; else unset($new_prize['image']);
        $draw_mode = intval(isset($data['draw_mode']) ? $data['draw_mode'] : 0) === 1 ? 1 : 0;
        $draw_time = 0;
        if ($draw_mode === 1) {
            $draw_time = intval(isset($data['draw_time']) ? $data['draw_time'] : 0);
            if ($draw_time !== intval($activity['draw_time'])
                && ($draw_time <= time() + 60 || $draw_time > time() + 365 * 86400)) {
                return array('ok' => false, 'message' => lang('xnx_lottery_admin_edit_draw_time_invalid'));
            }
        }
        $allow_groups = array();
        foreach ((array)(isset($data['allow_groups']) ? $data['allow_groups'] : array()) as $g) {
            if (intval($g) > 0) $allow_groups[] = intval($g);
        }
        // 并发靠活动级 GET_LOCK（editActivity 外层），不再拿 status 当锁
        // 托管差额：旧托管 vs 新托管（单份金额 × 名额）
        $old_escrow = $old_type === 'credits' ? intval(isset($old['amount']) ? $old['amount'] : 0) * intval($activity['winner_count']) : 0;
        $old_ctype = isset($old['credits_type']) ? $old['credits_type'] : 'credits';
        $new_escrow = $new_type === 'credits' ? $amount * $winner_count : 0;
        $author_uid = intval($activity['uid']);
        global $db, $conf;
        include_once APP_PATH . 'lib/CreditsService.php';
        $cs = new CreditsService($db, $conf);
        $money_note = '';
        $moved = array(); // 已发生的资金动作，失败时逆向补偿
        $move = function($ctype, $delta) use ($cs, $author_uid, &$moved) {
            if ($delta === 0) return true;
            if ($delta > 0) { // 补扣
                $chk = $cs->checkNegative($author_uid, $ctype, $delta);
                if (empty($chk['sufficient'])) return false;
                $r = $cs->sub($author_uid, $ctype, $delta, 'lottery_edit', -1);
                $ok = !empty($r['ok']) && isset($r['change']) && intval($r['change']) === -$delta;
            } else { // 退回
                $r = $cs->add($author_uid, $ctype, -$delta, 'lottery_edit_refund', -1);
                $ok = !empty($r['ok']) && isset($r['change']) && intval($r['change']) === -$delta;
            }
            if ($ok) $moved[] = array($ctype, $delta);
            return $ok;
        };
        $money_ok = true;
        try {
        if ($old_ctype === $credits_type || $old_escrow === 0 || $new_escrow === 0) {
            $ctype = $new_escrow > 0 ? $credits_type : $old_ctype;
            $diff = $new_escrow - $old_escrow;
            $money_ok = $move($ctype, $diff);
            if ($money_ok && $diff !== 0) {
                $money_note = str_replace(array('{n}', '{type}'),
                    array(abs($diff), self::getCreditsTypeLabel($ctype)),
                    lang($diff > 0 ? 'xnx_lottery_admin_edit_escrow_deduct' : 'xnx_lottery_admin_edit_escrow_refund'));
            }
        } else {
            // 换积分类型：先补扣新托管，成功再退旧托管
            $money_ok = $move($credits_type, $new_escrow) && $move($old_ctype, -$old_escrow);
            if ($money_ok) {
                $money_note = str_replace(array('{n}', '{type}'),
                    array($new_escrow, self::getCreditsTypeLabel($credits_type)),
                    lang('xnx_lottery_admin_edit_escrow_deduct'));
            }
        }
        if (!$money_ok) {
            foreach (array_reverse($moved) as $m) $move($m[0], -$m[1]);
            return array('ok' => false, 'message' => lang('xnx_lottery_insufficient_credits'));
        }
        $updated = db_update('xnx_lottery_activity', array('id' => $activity_id, 'status' => 0), array(
            'prizes' => xn_json_encode(array($new_prize)),
            'winner_count' => $winner_count,
            'draw_mode' => $draw_mode,
            'draw_time' => $draw_time,
            'allow_groups' => xn_json_encode($allow_groups),
            'exclude_author' => intval(isset($data['exclude_author']) ? $data['exclude_author'] : 0) ? 1 : 0,
            'participants_count' => $participants,
        ));
        if (!$updated) {
            // 值没变时 affected rows=0 不是失败，回读确认仍是进行中且奖品已是新值
            $check = self::getActivity($activity_id);
            $same = !empty($check) && intval($check['status']) === 0
                && $check['prizes'] === xn_json_encode(array($new_prize))
                && intval($check['winner_count']) === $winner_count;
            if (!$same) {
                foreach (array_reverse($moved) as $m) $move($m[0], -$m[1]);
                return array('ok' => false, 'message' => lang('xnx_lottery_load_failed'));
            }
        }
        } catch (Throwable $e) {
            foreach (array_reverse($moved) as $m) { try { $move($m[0], -$m[1]); } catch (Throwable $e2) {} }
            throw $e;
        }
        $detail = '管理员编辑抽奖活动 #' . $activity_id . '（帖子 ' . intval($activity['tid']) . '）：奖品「'
            . self::formatPrizeName($new_prize) . '」，中奖名额 ' . $winner_count
            . '，开奖方式 ' . ($draw_mode === 1 ? '自动（' . date('Y-m-d H:i', $draw_time) . '）' : '手动')
            . ($money_note !== '' ? '，' . $money_note : '');
        if (function_exists('admin_log_create')) admin_log_create('lottery_edit', 'xnx_lottery_activity', strval($activity_id), $detail);
        error_log('xnx_lottery 审计：' . $detail . '，操作人 UID ' . intval($operator_uid));
        return array('ok' => true, 'message' => lang('xnx_lottery_admin_edit_ok') . ($money_note !== '' ? '，' . $money_note : ''));
    }
    public static function getWinners($page = 1, $pagesize = 20, $filter = array()) {
        self::ensureSchema();
        $cond = array('source' => 'thread');
        if (isset($filter['uid']) && intval($filter['uid']) > 0) $cond['uid'] = intval($filter['uid']);
        if (isset($filter['prize_type']) && $filter['prize_type'] !== '') $cond['prize_type'] = $filter['prize_type'];
        if (isset($filter['activity_id'])) $cond['activity_id'] = intval($filter['activity_id']);
        $list = db_find('xnx_lottery_winner', $cond, array('id' => -1), $page, $pagesize, 'id');
        return array('list' => $list ?: array(), 'total' => intval(db_count('xnx_lottery_winner', $cond)));
    }
    public static function getActivityWinners($activity_id) {
        $list = db_find('xnx_lottery_winner', array('activity_id' => intval($activity_id), 'source' => 'thread'), array('id' => 1), 1, 1000, 'id');
        return $list ?: array();
    }
    // 管理员直接自定义发放状态文字：只改前台展示，绝不发钱/扣钱；
    // 内部 grant_status 补发防重复标记保持不变，补发仍走 regrantPrize 的 CAS 抢占
    public static function editGrantStatus($winner_id, $status, $operator_uid = 0, $status_text = null) {
        self::ensureSchema();
        $winner_id = intval($winner_id);
        if ($winner_id <= 0) {
            return array('ok' => false, 'message' => lang('xnx_lottery_invalid_param'));
        }
        if (!self::$hasGrantStatus) return array('ok' => false, 'message' => lang('xnx_lottery_load_failed'));
        $winner = db_find_one('xnx_lottery_winner', array('id' => $winner_id));
        if (empty($winner)) return array('ok' => false, 'message' => lang('xnx_lottery_winner_not_found'));
        $old = isset($winner['grant_status']) ? intval($winner['grant_status']) : 1;
        if ($old === 3) return array('ok' => false, 'message' => lang('xnx_lottery_admin_grant_busy'));
        // 自定义发放状态文字：只改前台展示，不发钱/扣钱；留空前台显示内部状态对应的默认文字
        $old_text = isset($winner['grant_status_text']) ? trim(strval($winner['grant_status_text'])) : '';
        $new_text = $old_text;
        if ($status_text !== null) {
            $new_text = trim(strval($status_text));
            $new_text = preg_replace('/[\x00-\x1F\x7F]/u', '', $new_text);
            if (function_exists('mb_substr')) $new_text = mb_substr($new_text, 0, 50, 'UTF-8');
            else $new_text = substr($new_text, 0, 150);
        }
        if ($old_text === $new_text) {
            return array('ok' => true, 'message' => lang('xnx_lottery_admin_grant_edit_unchanged'));
        }
        global $db;
        // 只更新自定义文字，内部 grant_status 不动；补发抢占中（3）不许改，避免和真发放打架
        if (!self::$hasGrantStatusText) return array('ok' => false, 'message' => lang('xnx_lottery_load_failed'));
        $changed = db_exec_prepared(
            "UPDATE {$db->tablepre}xnx_lottery_winner SET grant_status_text=? WHERE id=? AND grant_status IN (0,1,2)",
            array($new_text, $winner_id));
        if (!$changed) return array('ok' => false, 'message' => lang('xnx_lottery_admin_grant_busy'));
        $prize = json_decode($winner['prize_data'], true);
        if (!is_array($prize)) $prize = array();
        if (!isset($prize['type'])) $prize['type'] = $winner['prize_type'];
        $old_label = $old_text !== '' ? $old_text : ($old === 1 ? '已发放' : '待补发');
        $new_label = $new_text !== '' ? $new_text : ($old === 1 ? '已发放' : '待补发');
        $detail = '管理员修改中奖记录 #' . $winner_id . '（中奖用户 UID ' . intval($winner['uid'])
            . '，奖品「' . self::formatPrizeName($prize) . '」）发放状态：' . $old_label . ' → ' . $new_label
            . '。仅修改标记，未发放或扣除任何奖品。';
        if (function_exists('admin_log_create')) admin_log_create('lottery_grant_status', 'xnx_lottery_winner', strval($winner_id), $detail);
        error_log('xnx_lottery 审计：' . $detail . '，操作人 UID ' . intval($operator_uid));
        return array('ok' => true, 'message' => lang('xnx_lottery_admin_grant_edit_ok'));
    }
    // 补发只补未成功的，已发过拒绝，CAS 防双击双发
    public static function regrantPrize($winner_id) {
        self::ensureSchema();
        $winner_id = intval($winner_id);
        $winner = db_find_one('xnx_lottery_winner', array('id' => $winner_id));
        if (empty($winner)) return array('ok' => false, 'message' => lang('xnx_lottery_winner_not_found'));
        if (self::$hasGrantStatus && isset($winner['grant_status']) && intval($winner['grant_status']) === 1) {
            return array('ok' => false, 'message' => lang('xnx_lottery_already_granted'));
        }
        if (self::$hasGrantStatus) {
            // 抢占：0 未发 / 2 上次补发中断卡死 都可再补（旧版只认 0，卡在 2 永远补不了）；
            // 置 3 为本次补发中，防双击双发
            global $db;
            $claimed = db_exec_prepared(
                "UPDATE {$db->tablepre}xnx_lottery_winner SET grant_status=3 WHERE id=? AND grant_status IN (0,2)",
                array($winner_id));
            if (!$claimed) return array('ok' => false, 'message' => lang('xnx_lottery_already_granted'));
        }
        $prize = json_decode($winner['prize_data'], true);
        if (!is_array($prize)) $prize = array();
        if (!isset($prize['type'])) $prize['type'] = $winner['prize_type'];
        global $db, $conf;
        include_once APP_PATH . 'lib/CreditsService.php';
        $ok = self::dispatchPrize(intval($winner['uid']), $prize, new CreditsService($db, $conf), self::isMedalPluginEnabled(), 'lottery_regrant');
        if (self::$hasGrantStatus) {
            $upd = array('grant_status' => $ok ? 1 : 0);
            // 补发成功后清掉存成自定义文字的默认「待补发」预填值，
            // 否则前台徽章仍显示待补发（自定义文字优先于内部状态）；真自定义文字不动
            $cur_text = isset($winner['grant_status_text']) ? trim(strval($winner['grant_status_text'])) : '';
            if ($ok && self::$hasGrantStatusText
                && in_array($cur_text, array('待补发', '待補發', 'Pending re-issue'), true)) {
                $upd['grant_status_text'] = '';
            }
            db_update('xnx_lottery_winner', array('id' => $winner_id), $upd);
        }
        return $ok
            ? array('ok' => true, 'message' => lang('xnx_lottery_regrant_success'))
            : array('ok' => false, 'message' => lang('xnx_lottery_load_failed'));
    }
    public static function getThreadParticipants($page = 1, $pagesize = 20, $filter = array()) {
        $cond = array();
        if (isset($filter['uid']) && intval($filter['uid']) > 0) $cond['uid'] = intval($filter['uid']);
        if (isset($filter['activity_id']) && intval($filter['activity_id']) > 0) $cond['activity_id'] = intval($filter['activity_id']);
        if (isset($filter['is_winner']) && $filter['is_winner'] !== '') $cond['is_winner'] = intval($filter['is_winner']);
        $list = db_find('xnx_lottery_participant', $cond, array('id' => -1), $page, $pagesize, 'id');
        return array('list' => $list ?: array(), 'total' => intval(db_count('xnx_lottery_participant', $cond)));
    }
}
