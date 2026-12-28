<?php
!defined('DEBUG') AND exit('Access Denied.');

/**
 * 五子棋核心服务：对局（服务端权威校验 + AI 应招）、投入金币押注
 * （开局扣除、获胜按单一倍率赔付、和棋退回、落败没收）、战绩、
 * 排行榜、额外金币奖励、后台管理、审计日志。
 * 并发：同对局 GET_LOCK 串行化 + move_count 期望步数校验（重复提交返回
 * 当前状态，不重复落子）；结算以 counted 标志 CAS 抢占，只计一次战绩。
 * CreditsService 内部自带事务，故奖励在对局结算落库后发放，失败记待补发。
 */
class GomokuService {
	const RESULT_NONE = 0;
	const RESULT_WIN = 1;
	const RESULT_LOSE = 2;
	const RESULT_DRAW = 3;
	const RESULT_ABANDONED = 4;
	const RESULT_VOID = 5;

	private static $settingsCache = null;

	public static function defaults() {
		return array(
			'enabled' => 1,
			'difficulty_easy' => 1, 'difficulty_normal' => 1, 'difficulty_hard' => 1,
			'guest_trial' => 1, // 游客试玩（不计战绩）
			'allowed_gids' => '', // 可参与用户组，留空全部登录用户
			'undo_limit' => 3, // 每局悔棋次数，0=不限，-1=禁用
			'stale_hours' => 24, // 未完成对局自动作废小时数，0=不作废
			'score_win' => 100, // 战胜最强AI得分（旧三档键保留兼容降级，保存时同步）
			'score_win_easy' => 10, 'score_win_normal' => 30, 'score_win_hard' => 100,
			'score_lose' => 0, 'score_draw' => 2,
			'rank_winrate_min_games' => 10,
			'bet_enabled' => 1, // 投入金币参与对局（押注制），关闭则免费对局
			'bet_min' => 10, 'bet_max' => 10000, 'bet_default' => 50,
			'bet_multiplier' => 300, // 最强AI单一赔付倍率百分比，300=3倍（默认沿用原困难倍率）
			'bet_multiplier_easy' => 150, 'bet_multiplier_normal' => 200, 'bet_multiplier_hard' => 300,
			'bet_daily_net_profit_max' => 2000, // 每日净盈利上限，0=不限，达上限当日不可再开局
			'bet_reward_stack' => 0, // 押注模式下是否叠加原固定奖励，默认关防双重发放
			'reward_enabled' => 1, 'credits_type' => 'golds',
			'reward_amount' => 50, // 战胜最强AI固定奖励（旧三档键保留兼容降级）
			'reward_easy' => 5, 'reward_normal' => 15, 'reward_hard' => 50,
			'reward_daily_max_amount' => 200, 'reward_daily_max_count' => 10,
			'discover_name' => '五子棋', 'discover_icon' => 'ti-layout-grid', 'discover_rank' => 51,
		);
	}

	public static function settings($force = false) {
		if (self::$settingsCache !== null && !$force) return self::$settingsCache;
		$saved = function_exists('setting_get') ? setting_get('laity_gomoku') : null;
		$settings = self::defaults();
		if (is_array($saved)) {
			foreach ($saved as $k => $v) $settings[$k] = $v;
			// v1.0.7 单一设置迁移：旧站无单一键时取原困难档的值
			if (!isset($saved['bet_multiplier']) && isset($saved['bet_multiplier_hard'])) $settings['bet_multiplier'] = $saved['bet_multiplier_hard'];
			if (!isset($saved['score_win']) && isset($saved['score_win_hard'])) $settings['score_win'] = $saved['score_win_hard'];
			if (!isset($saved['reward_amount']) && isset($saved['reward_hard'])) $settings['reward_amount'] = $saved['reward_hard'];
		}
		// v1.0.8 防御：新单一键缺失/null/非数值时回退默认值，杜绝 null 运算
		foreach (array('bet_multiplier' => 300, 'score_win' => 100, 'reward_amount' => 50) as $nk => $nv) {
			if (!isset($settings[$nk]) || !is_numeric($settings[$nk])) $settings[$nk] = $nv;
			$settings[$nk] = intval($settings[$nk]);
		}
		if (!in_array($settings['credits_type'], array('credits', 'golds', 'rmbs'), true)) {
			$settings['credits_type'] = 'golds';
		}
		$settings['bet_min'] = max(1, intval($settings['bet_min']));
		$settings['bet_max'] = max($settings['bet_min'], intval($settings['bet_max']));
		$settings['bet_default'] = max($settings['bet_min'], min($settings['bet_max'], intval($settings['bet_default'])));
		foreach (array('bet_multiplier', 'bet_multiplier_easy', 'bet_multiplier_normal', 'bet_multiplier_hard') as $mk) {
			$settings[$mk] = max(100, min(1000, intval($settings[$mk])));
		}
		$settings['bet_daily_net_profit_max'] = max(0, intval($settings['bet_daily_net_profit_max']));
		$settings['discover_icon'] = self::normalizeDiscoverIcon(isset($settings['discover_icon']) ? $settings['discover_icon'] : '');
		self::$settingsCache = $settings;
		return $settings;
	}

	/** 发现页可选图标：均为核心 view/vendor/tabler-icons 子集内真实存在的官方图标。 */
	public static function discoverIcons() {
		return array(
			'ti-layout-grid' => '棋盘网格', 'ti-grid-dots' => '点阵棋盘',
			'ti-circle-dot' => '黑白棋子', 'ti-target' => '靶心',
			'ti-puzzle' => '拼图', 'ti-dice' => '骰子',
			'ti-trophy' => '奖杯', 'ti-medal' => '勋章',
		);
	}

	public static function normalizeDiscoverIcon($icon) {
		$icon = strtolower(trim(strval($icon)));
		$icon = preg_replace('/^ti\\s+/', '', $icon);
		if ($icon !== '' && strpos($icon, 'ti-') !== 0) $icon = 'ti-' . $icon;
		return isset(self::discoverIcons()[$icon]) ? $icon : 'ti-layout-grid';
	}

	public static function saveSettings($settings) {
		$merged = array_merge(self::settings(true), $settings);
		// 同步旧三档键的困难值，降级回旧版时倍率/得分/奖励不丢
		if (isset($merged['bet_multiplier'])) $merged['bet_multiplier_hard'] = intval($merged['bet_multiplier']);
		if (isset($merged['score_win'])) $merged['score_win_hard'] = intval($merged['score_win']);
		if (isset($merged['reward_amount'])) $merged['reward_hard'] = intval($merged['reward_amount']);
		setting_set('laity_gomoku', $merged);
		self::$settingsCache = $merged;
		return $merged;
	}

	/** 对手标识：新对局统一最强AI；旧对局历史难度兼容显示。 */
	public static function difficultyLabel($d) {
		$map = array(1 => '简单（旧）', 2 => '普通（旧）', 3 => '最强AI');
		return isset($map[intval($d)]) ? $map[intval($d)] : '最强AI';
	}
	public static function resultLabel($r) {
		$map = array(0 => '进行中', 1 => '获胜', 2 => '落败', 3 => '和棋', 4 => '已放弃', 5 => '已作废');
		return isset($map[intval($r)]) ? $map[intval($r)] : '未知';
	}
	public static function colorLabel($c) { return intval($c) === 1 ? '执黑先手' : '执白后手'; }

	public static function creditsTypeLabel() {
		global $conf;
		$type = self::settings()['credits_type'];
		if ($type === 'golds') return !empty($conf['golds_name']) ? $conf['golds_name'] : '金币';
		if ($type === 'rmbs') return !empty($conf['rmbs_name']) ? $conf['rmbs_name'] : 'RMB';
		return !empty($conf['credits_name']) ? $conf['credits_name'] : '积分';
	}
	public static function creditsFieldLabel($type) {
		global $conf;
		if ($type === 'golds') return !empty($conf['golds_name']) ? $conf['golds_name'] : '金币';
		if ($type === 'rmbs') return !empty($conf['rmbs_name']) ? $conf['rmbs_name'] : 'RMB';
		return !empty($conf['credits_name']) ? $conf['credits_name'] : '积分';
	}
	public static function balance($uid) {
		$user = user_read(intval($uid));
		if (empty($user)) return 0;
		$type = self::settings()['credits_type'];
		return isset($user[$type]) ? intval($user[$type]) : 0;
	}

	public static function table($name) {
		global $db;
		return $db->tablepre . $name;
	}

	private static $betColumnsReady = false;
	/** 运行时兜底补押注字段（未点升级时首次使用自动补列，幂等）。 */
	public static function ensureBetColumns() {
		if (self::$betColumnsReady) return;
		self::$betColumnsReady = true;
		try {
			$cols = db_sql_find_prepared('SHOW COLUMNS FROM ' . self::table('laity_gomoku_games'));
			if (!$cols) return;
			$existing = array();
			foreach ((array)$cols as $c) $existing[$c['Field']] = true;
			$wanted = array(
				'bet_amount' => "ADD COLUMN `bet_amount` int(11) NOT NULL DEFAULT 0 AFTER `reward_status`",
				'bet_multiplier' => "ADD COLUMN `bet_multiplier` int(11) NOT NULL DEFAULT 0 AFTER `bet_amount`",
				'payout_amount' => "ADD COLUMN `payout_amount` int(11) NOT NULL DEFAULT 0 AFTER `bet_multiplier`",
				'bet_status' => "ADD COLUMN `bet_status` tinyint(3) unsigned NOT NULL DEFAULT 0 AFTER `payout_amount`",
				'payout_status' => "ADD COLUMN `payout_status` tinyint(3) unsigned NOT NULL DEFAULT 0 AFTER `bet_status`, ADD KEY `payout_status` (`payout_status`)",
				'bet_request_id' => "ADD COLUMN `bet_request_id` varchar(64) DEFAULT NULL AFTER `payout_status`, ADD UNIQUE KEY `uid_bet_request` (`uid`,`bet_request_id`)",
			);
			foreach ($wanted as $col => $ddl) {
				if (!isset($existing[$col])) {
					db_exec('ALTER TABLE ' . self::table('laity_gomoku_games') . ' ' . $ddl);
				}
			}
		} catch (Throwable $e) {
			error_log('[laity_gomoku] ensureBetColumns failed: ' . $e->getMessage());
		}
	}

	/** 单一赔付倍率（参数为旧版兼容，已忽略难度）。 */
	public static function betMultiplier($difficulty = 3) {
		$s = self::settings(); return intval(isset($s['bet_multiplier']) ? $s['bet_multiplier'] : 300);
	}
	public static function expectedPayout($bet, $multiplier) {
		return intval(floor(intval($bet) * intval($multiplier) / 100));
	}
	/** 今日押注净盈利（到账-投入，含没收为负、待补发按应到账计）。 */
	public static function todayNetProfit($uid) {
		self::ensureBetColumns();
		$today = strtotime(date('Y-m-d'));
		try {
			$row = db_sql_find_one_prepared(
				'SELECT COALESCE(SUM(payout_amount - bet_amount),0) AS net FROM ' . self::table('laity_gomoku_games')
				. ' WHERE uid=? AND bet_amount>0 AND bet_status=2 AND end_date>=?',
				array(intval($uid), $today));
			return $row ? intval($row['net']) : 0;
		} catch (Throwable $e) { return 0; }
	}

	/**
	 * 单局金币净额统一口径（战绩卡与盈利/亏损榜共用同一表达式，保证完全一致）：
	 * 单局净额 = 实际到账（含已到账固定奖励）- 投入，只算已结算且实际到账/没收的对局
	 * ——押注 bet_status=2 且 payout_status=1（已到账）或 3（没收/无赔付）；进行中
	 * （bet_status=1）、待补发/补发中（payout_status=2/4）未实际到账不提前计入，补发
	 * 到账后才计入；作废退回同理（到账后净额为 0，和棋退回净额亦为 0）。
	 * 固定奖励只算 reward_status=1 已到账。$p 为列名前缀（'' 或 'g.'）。
	 * 盈利与亏损分开算、互不抵消：累计盈利 = 单局净额>0 之和，累计亏损 = 单局净额<0
	 * 的绝对值之和；累计展示只显示累计盈利与累计亏损两个数，不做抵消。
	 */
	private static function settledBetCond($p) {
		return '(' . $p . 'bet_amount>0 AND ' . $p . 'bet_status=2 AND ' . $p . 'payout_status IN (1,3))';
	}
	private static function moneyNetExpr($p) {
		return '(CASE WHEN ' . self::settledBetCond($p) . ' THEN ' . $p . 'payout_amount - ' . $p . 'bet_amount ELSE 0 END)'
			. ' + (CASE WHEN ' . $p . 'reward_status=1 THEN ' . $p . 'reward ELSE 0 END)';
	}

	/**
	 * 累计盈利/亏损（分开算、互不抵消），供前台战绩卡展示：
	 * profit = 单局净额>0 之和，loss = 单局净额<0 的绝对值之和。
	 */
	public static function totalMoneySummary($uid) {
		self::ensureBetColumns();
		$expr = self::moneyNetExpr('');
		try {
			$row = db_sql_find_one_prepared(
				'SELECT COALESCE(SUM(CASE WHEN ' . $expr . ' > 0 THEN ' . $expr . ' ELSE 0 END),0) AS profit'
				. ', COALESCE(SUM(CASE WHEN ' . $expr . ' < 0 THEN -(' . $expr . ') ELSE 0 END),0) AS loss'
				. ' FROM ' . self::table('laity_gomoku_games') . ' WHERE uid=?',
				array(intval($uid)));
			$profit = $row ? intval($row['profit']) : 0;
			$loss = $row ? intval($row['loss']) : 0;
			return array('profit' => $profit, 'loss' => $loss);
		} catch (Throwable $e) { return array('profit' => 0, 'loss' => 0); }
	}


	private static function acquireLock($key, $timeout = 5) {
		global $db;
		$key = substr(preg_replace('/[^a-zA-Z0-9_]/', '_', strval($key)), 0, 64);
		try {
			if (empty($db->wlink) && method_exists($db, 'connect_master')) $db->connect_master();
			if (empty($db->wlink)) return false;
			$stmt = $db->wlink->prepare('SELECT GET_LOCK(?, ?) AS lk');
			$stmt->execute(array($key, intval($timeout)));
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			$stmt->closeCursor();
			return !empty($row) && intval($row['lk']) === 1;
		} catch (Throwable $e) {
			error_log('[laity_gomoku] GET_LOCK failed: ' . $e->getMessage());
			return false;
		}
	}
	private static function releaseLock($key) {
		global $db;
		$key = substr(preg_replace('/[^a-zA-Z0-9_]/', '_', strval($key)), 0, 64);
		try {
			if (!empty($db->wlink)) {
				$stmt = $db->wlink->prepare('SELECT RELEASE_LOCK(?)');
				$stmt->execute(array($key));
				$stmt->closeCursor();
			}
		} catch (Throwable $e) {
			error_log('[laity_gomoku] RELEASE_LOCK failed: ' . $e->getMessage());
		}
	}

	public static function log($uid, $actorUid, $action, $gameId = 0, $amount = 0, $detail = '') {
		global $longip;
		try {
			db_insert('laity_gomoku_logs', array(
				'uid' => intval($uid), 'actor_uid' => intval($actorUid),
				'action' => substr(strval($action), 0, 64), 'game_id' => intval($gameId),
				'amount' => intval($amount), 'detail' => substr(strval($detail), 0, 1000),
				'ip' => intval(isset($longip) ? $longip : 0), 'create_date' => time(),
			));
		} catch (Throwable $e) {
			error_log('[laity_gomoku] log failed: ' . $e->getMessage());
		}
	}

	public static function logActionLabels() {
		return array(
			'game_start' => '开始对局', 'game_win' => '对局获胜', 'game_lose' => '对局落败',
			'game_draw' => '对局和棋', 'game_resign' => '认输', 'game_abandon' => '放弃对局',
			'game_undo' => '悔棋', 'reward_paid' => '金币奖励到账', 'reward_pending' => '金币奖励待补发',
			'reward_retry' => '管理员补发金币奖励', 'bet_deduct' => '投入金币扣除',
			'bet_payout' => '获胜赔付到账', 'bet_refund' => '投入金币退回',
			'bet_forfeit' => '投入金币没收', 'bet_payout_pending' => '赔付待补发',
			'bet_payout_retry' => '管理员补发赔付',
			'admin_save_settings' => '管理员保存插件设置',
			'admin_reset_stats' => '管理员重置用户战绩', 'admin_ban_rank' => '管理员封禁用户排行',
			'admin_unban_rank' => '管理员解封用户排行', 'admin_void_game' => '管理员作废对局',
			'admin_delete_game' => '管理员删除对局',
		);
	}
	public static function logActionLabel($action) {
		$map = self::logActionLabels();
		return isset($map[$action]) ? $map[$action] : '其他操作';
	}
	public static function logDetailText($detail) {
		$detail = trim(strval($detail));
		if ($detail === '') return '—';
		$labels = array('difficulty' => '难度', 'result' => '结果', 'score' => '得分',
			'reward' => '奖励', 'moves' => '步数', 'reason' => '原因', 'changes' => '修改内容',
			'bet' => '投入', 'payout' => '到账', 'multiplier' => '赔付倍率(%)');
		$parts = array();
		$rest = $detail;
		if (preg_match_all('/\\b([a-z_]+)=([^\\s]+)/', $detail, $m, PREG_SET_ORDER)) {
			foreach ($m as $pair) {
				$label = isset($labels[$pair[1]]) ? $labels[$pair[1]] : '其他信息';
				$val = $pair[2];
				if ($pair[1] === 'difficulty') $val = self::difficultyLabel(intval($val));
				if ($pair[1] === 'result') $val = self::resultLabel(intval($val));
				$parts[] = $label . '：' . $val;
			}
			$rest = trim(preg_replace('/\\b[a-z_]+=[^\\s]+/', '', $detail));
		}
		if ($rest !== '') $parts[] = '说明：' . $rest;
		return $parts ? implode('；', $parts) : '—';
	}

	// ---------- 棋盘工具 ----------
	public static function boardFromMoves($moves) {
		$board = array_fill(0, 225, 0);
		foreach ($moves as $i => $m) {
			$x = intval($m[0]); $y = intval($m[1]);
			if (GomokuAi::inBoard($x, $y)) $board[GomokuAi::idx($x, $y)] = ($i % 2 === 0) ? 1 : 2;
		}
		return $board;
	}
	public static function decodeMoves($json) {
		$moves = json_decode(strval($json), true);
		if (!is_array($moves)) return array();
		$out = array();
		foreach ($moves as $m) {
			if (is_array($m) && count($m) >= 2) $out[] = array(intval($m[0]), intval($m[1]));
		}
		return $out;
	}

	public static function eligibility($uid) {
		$s = self::settings();
		if (empty($s['enabled'])) return array('ok' => false, 'message' => '五子棋已关闭');
		$user = user_read(intval($uid));
		if (empty($user)) return array('ok' => false, 'message' => '请先登录');
		if (!empty($user['ban_type']) && intval($user['ban_type']) >= 2) {
			return array('ok' => false, 'message' => '账号状态异常，无法参与对局');
		}
		$allowed = trim(strval($s['allowed_gids']));
		if ($allowed !== '') {
			$gids = array_filter(array_map('intval', explode(',', $allowed)));
			if (!in_array(intval($user['gid']), $gids, true) && intval($user['gid']) !== 1) {
				return array('ok' => false, 'message' => '当前用户组暂无参与资格');
			}
		}
		return array('ok' => true, 'user' => $user);
	}

	/** 超时未完成对局自动作废（不计战绩）。投入处理：玩家尚未落子退回，已落子没收。 */
	public static function processStale($uid = 0) {
		$hours = intval(self::settings()['stale_hours']);
		if ($hours <= 0) return;
		self::ensureBetColumns();
		$deadline = time() - $hours * 3600;
		$sql = 'SELECT * FROM ' . self::table('laity_gomoku_games')
			. ' WHERE result=0 AND update_date<?';
		$params = array($deadline);
		if ($uid > 0) { $sql .= ' AND uid=?'; $params[] = intval($uid); }
		$sql .= ' ORDER BY id ASC LIMIT 100';
		try { $rows = db_sql_find_prepared($sql, $params); } catch (Throwable $e) { return; }
		foreach ((array)$rows as $game) {
			$moves = self::decodeMoves($game['moves_json']);
			$playerMoves = intval($game['player_color']) === 1
				? intval(ceil(count($moves) / 2)) : intval(floor(count($moves) / 2));
			$bet = isset($game['bet_amount']) ? intval($game['bet_amount']) : 0;
			$refund = $bet > 0 && $playerMoves === 0;
			// CAS 抢占结算权，防与落子结算/重复处理并发时重复退回
			$affected = db_update('laity_gomoku_games',
				array('id' => intval($game['id']), 'result' => 0),
				array('result' => self::RESULT_ABANDONED, 'status' => 2,
					'end_date' => time(), 'update_date' => time(),
					'bet_status' => $bet > 0 ? 2 : 0,
					'payout_amount' => $refund ? $bet : 0,
					'payout_status' => $bet > 0 ? ($refund ? 2 : 3) : 0));
			if (!$affected) continue;
			self::log(intval($game['uid']), 0, 'game_abandon', intval($game['id']), 0, '超时未完成自动作废');
			if ($bet > 0 && $refund) {
				self::creditPayout($game, $bet, 'bet_refund', '五子棋对局超时未落子退回投入');
			} elseif ($bet > 0) {
				self::log(intval($game['uid']), 0, 'bet_forfeit', intval($game['id']), -$bet,
					'bet=' . $bet . ' 超时已落子投入不退');
			}
		}
	}

	/**
	 * 赔付/退回入账（调用前 payout_status 应已置 2 待补发）：
	 * 成功置 1 并记中文日志，失败保持 2 待后台补发，CAS 防重复入账。
	 */
	private static function creditPayout($game, $amount, $action, $reason) {
		$gameId = intval($game['id']);
		$claimed = db_update('laity_gomoku_games',
			array('id' => $gameId, 'payout_status' => 2), array('payout_status' => 4));
		if (!$claimed) return false;
		$r = self::creditsAdd(intval($game['uid']), intval($amount), $reason);
		if (!empty($r['ok'])) {
			db_update('laity_gomoku_games', array('id' => $gameId), array('payout_status' => 1));
			self::log(intval($game['uid']), 0, $action, $gameId, intval($amount),
				'bet=' . (isset($game['bet_amount']) ? intval($game['bet_amount']) : 0) . ' payout=' . intval($amount));
			return true;
		}
		db_update('laity_gomoku_games', array('id' => $gameId), array('payout_status' => 2));
		self::log(intval($game['uid']), 0, 'bet_payout_pending', $gameId, intval($amount),
			isset($r['message']) ? strval($r['message']) : '赔付发放失败');
		return false;
	}

	public static function currentGame($uid) {
		self::ensureBetColumns();
		self::processStale($uid);
		$row = db_sql_find_one_prepared(
			'SELECT * FROM ' . self::table('laity_gomoku_games')
			. ' WHERE uid=? AND result=0 ORDER BY id DESC LIMIT 1', array(intval($uid)));
		return $row ? $row : null;
	}

	public static function gameState($game) {
		if (empty($game)) return null;
		$moves = self::decodeMoves($game['moves_json']);
		$playerColor = intval($game['player_color']);
		$turnColor = (count($moves) % 2 === 0) ? 1 : 2;
		return array(
			'id' => intval($game['id']), 'difficulty' => intval($game['difficulty']),
			'difficulty_label' => self::difficultyLabel($game['difficulty']),
			'player_color' => $playerColor, 'moves' => $moves,
			'move_count' => count($moves), 'result' => intval($game['result']),
			'result_label' => self::resultLabel($game['result']),
			'player_turn' => intval($game['result']) === 0 && $turnColor === $playerColor,
			'undo_used' => intval($game['undo_used']),
			'undo_limit' => intval(self::settings()['undo_limit']),
			'score' => intval($game['score']), 'reward' => intval($game['reward']),
			'reward_status' => intval($game['reward_status']),
			'bet_amount' => isset($game['bet_amount']) ? intval($game['bet_amount']) : 0,
			'bet_multiplier' => isset($game['bet_multiplier']) ? intval($game['bet_multiplier']) : 0,
			'payout_amount' => isset($game['payout_amount']) ? intval($game['payout_amount']) : 0,
			'bet_status' => isset($game['bet_status']) ? intval($game['bet_status']) : 0,
			'payout_status' => isset($game['payout_status']) ? intval($game['payout_status']) : 0,
			'expected_payout' => isset($game['bet_amount']) && intval($game['bet_amount']) > 0
				? self::expectedPayout($game['bet_amount'], isset($game['bet_multiplier']) && intval($game['bet_multiplier']) > 0
					? $game['bet_multiplier'] : self::betMultiplier($game['difficulty'])) : 0,
			'credits_label' => self::creditsTypeLabel(),
			'win_line' => $game['win_line'] ? json_decode($game['win_line'], true) : null,
			'start_date' => intval($game['start_date']), 'end_date' => intval($game['end_date']),
		);
	}

	// ---------- 对局操作 ----------
	public static function startGame($uid, $difficulty, $playerColor, $abandonCurrent = false, $betAmount = 0, $requestId = '') {
		$uid = intval($uid);
		$difficulty = 3; // v1.0.7 起无难度选择，开局直接最强AI（旧参数忽略）
		$playerColor = intval($playerColor) === 2 ? 2 : 1;
		$requestId = substr(preg_replace('/[^a-zA-Z0-9_-]/', '', strval($requestId)), 0, 64);
		$elig = self::eligibility($uid);
		if (empty($elig['ok'])) return $elig;
		self::ensureBetColumns();
		$settings = self::settings();
		$betEnabled = !empty($settings['bet_enabled']);
		$bet = $betEnabled ? intval($betAmount) : 0;
		$multiplier = $betEnabled ? self::betMultiplier($difficulty) : 0;
		$label = self::creditsTypeLabel();
		if ($betEnabled) {
			if ($bet < intval($settings['bet_min']) || $bet > intval($settings['bet_max'])) {
				return array('ok' => false, 'message' => '投入' . $label . '需在 '
					. intval($settings['bet_min']) . ' - ' . intval($settings['bet_max']) . ' 之间');
			}
		}
		$lock = 'laity_gomoku_u_' . $uid;
		if (!self::acquireLock($lock)) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			// 幂等：同一开局请求重复提交（连点/重试）直接返回已建对局，不重复扣款
			if ($requestId !== '') {
				$exists = db_sql_find_one_prepared(
					'SELECT * FROM ' . self::table('laity_gomoku_games')
					. ' WHERE uid=? AND bet_request_id=? LIMIT 1', array($uid, $requestId));
				if ($exists) {
					return array('ok' => true, 'message' => '对局已开始', 'game' => self::gameState($exists),
						'resumed' => true, 'balance' => self::balance($uid));
				}
			}
			$current = self::currentGame($uid);
			if ($current && !$abandonCurrent) {
				return array('ok' => true, 'message' => '已恢复未完成的对局', 'game' => self::gameState($current),
					'resumed' => true, 'balance' => self::balance($uid));
			}
			if ($betEnabled) {
				$cap = intval($settings['bet_daily_net_profit_max']);
				if ($cap > 0 && self::todayNetProfit($uid) >= $cap) {
					return array('ok' => false, 'message' => '今日净盈利已达上限 ' . $cap . ' ' . $label . '，请明日再来');
				}
				$balance = self::balance($uid);
				if ($balance < $bet) {
					return array('ok' => false, 'message' => $label . '不足，无法参与对局：需投入 '
						. $bet . '，当前余额 ' . $balance);
				}
			}
			$moves = array();
			if ($playerColor === 2) {
				$board = array_fill(0, 225, 0);
				$moves[] = GomokuAi::chooseMove($board, 1, $difficulty);
			}
			// 先扣投入再建局：扣款失败不开局（旧局保留）；建局失败自动退回投入
			if ($bet > 0) {
				$r = self::creditsSub($uid, $bet, '五子棋对局投入（最强AI）');
				if (empty($r['ok'])) {
					$balance = self::balance($uid);
					if ($balance < $bet) {
						return array('ok' => false, 'message' => $label . '不足，无法参与对局：需投入 '
							. $bet . '，当前余额 ' . $balance);
					}
					return array('ok' => false, 'message' => '投入' . $label . '扣除失败，未开局'
						. (!empty($r['message']) ? '：' . $r['message'] : ''));
				}
			}
			$now = time();
			try {
				$id = db_insert('laity_gomoku_games', array(
					'uid' => $uid, 'difficulty' => $difficulty, 'player_color' => $playerColor,
					'status' => 1, 'result' => 0, 'moves_json' => xn_json_encode($moves),
					'move_count' => count($moves), 'undo_used' => 0, 'score' => 0, 'reward' => 0,
					'reward_status' => 0,
					'bet_amount' => $bet, 'bet_multiplier' => $multiplier, 'payout_amount' => 0,
					'bet_status' => $bet > 0 ? 1 : 0, 'payout_status' => 0,
					'bet_request_id' => $requestId !== '' ? $requestId : null,
					'win_line' => '', 'counted' => 0,
					'start_date' => $now, 'end_date' => 0, 'update_date' => $now,
				));
			} catch (Throwable $e) {
				$id = 0;
				error_log('[laity_gomoku] startGame insert failed: ' . $e->getMessage());
			}
			if (!$id) {
				if ($bet > 0) {
					$refund = self::creditsAdd($uid, $bet, '五子棋开局失败退回投入');
					self::log($uid, 0, 'bet_refund', 0, $bet, 'bet=' . $bet . ' 开局失败自动退回'
						. (empty($refund['ok']) ? '（退回失败，请联系管理员）' : ''));
				}
				return array('ok' => false, 'message' => '开局失败，投入已退回，请重试');
			}
			if ($bet > 0) {
				self::log($uid, $uid, 'bet_deduct', intval($id), -$bet,
					'difficulty=' . $difficulty . ' bet=' . $bet . ' multiplier=' . $multiplier);
			}
			// 新局建成后再放弃旧局（投入不退），避免扣款/建局失败时误伤旧局
			if ($current) self::forfeitAbandon($current, '重开放弃');
			self::log($uid, $uid, 'game_start', intval($id), 0, 'difficulty=' . $difficulty . ($bet > 0 ? ' bet=' . $bet : ''));
			$game = db_find_one('laity_gomoku_games', array('id' => intval($id)));
			$message = '对局开始，' . self::colorLabel($playerColor);
			if ($bet > 0) {
				$message .= '，已投入 ' . $bet . ' ' . $label . '，获胜预计到账 '
					. self::expectedPayout($bet, $multiplier) . ' ' . $label;
			}
			return array('ok' => true, 'message' => $message, 'game' => self::gameState($game),
				'balance' => self::balance($uid));
		} finally {
			self::releaseLock($lock);
		}
	}

	/** 放弃/重开放弃：标记已放弃，投入没收不退（CAS 防重复没收日志）。 */
	private static function forfeitAbandon($game, $reason) {
		$bet = isset($game['bet_amount']) ? intval($game['bet_amount']) : 0;
		$affected = db_update('laity_gomoku_games',
			array('id' => intval($game['id']), 'result' => 0),
			array('result' => self::RESULT_ABANDONED, 'status' => 2,
				'end_date' => time(), 'update_date' => time(),
				'bet_status' => $bet > 0 ? 2 : 0, 'payout_amount' => 0,
				'payout_status' => $bet > 0 ? 3 : 0));
		if (!$affected) return false;
		self::log(intval($game['uid']), intval($game['uid']), 'game_abandon', intval($game['id']));
		if ($bet > 0) {
			self::log(intval($game['uid']), intval($game['uid']), 'bet_forfeit', intval($game['id']), -$bet,
				'bet=' . $bet . ' ' . $reason . '投入不退');
		}
		return true;
	}

	public static function move($uid, $gameId, $x, $y, $expectedSeq) {
		self::ensureBetColumns();
		$uid = intval($uid); $gameId = intval($gameId);
		$x = intval($x); $y = intval($y); $expectedSeq = intval($expectedSeq);
		$lock = 'laity_gomoku_g_' . $gameId;
		if (!self::acquireLock($lock)) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			$game = db_find_one('laity_gomoku_games', array('id' => $gameId));
			if (empty($game) || intval($game['uid']) !== $uid) return array('ok' => false, 'message' => '对局不存在');
			if (intval($game['result']) !== 0) {
				return array('ok' => true, 'message' => '本局已结束：' . self::resultLabel($game['result']),
					'game' => self::gameState($game), 'finished' => true);
			}
			$moves = self::decodeMoves($game['moves_json']);
			// 幂等：步数对不上说明已提交过/状态已更新，返回当前状态不重复落子
			if ($expectedSeq !== count($moves)) {
				return array('ok' => true, 'message' => '已同步最新棋盘', 'game' => self::gameState($game), 'synced' => true);
			}
			$playerColor = intval($game['player_color']);
			$turnColor = (count($moves) % 2 === 0) ? 1 : 2;
			if ($turnColor !== $playerColor) return array('ok' => false, 'message' => '还没轮到你落子');
			if (!GomokuAi::inBoard($x, $y)) return array('ok' => false, 'message' => '落子位置超出棋盘');
			$board = self::boardFromMoves($moves);
			if (intval($board[GomokuAi::idx($x, $y)]) !== 0) return array('ok' => false, 'message' => '该位置已有棋子');

			$moves[] = array($x, $y);
			$board[GomokuAi::idx($x, $y)] = $playerColor;
			$win = GomokuAi::winLine($board, $x, $y, $playerColor);
			if ($win) return self::finishGame($game, $moves, self::RESULT_WIN, $win, '恭喜获胜！');
			if (count($moves) >= 225) return self::finishGame($game, $moves, self::RESULT_DRAW, null, '棋盘下满，和棋');

			$aiColor = 3 - $playerColor;
			$aiMove = GomokuAi::chooseMove($board, $aiColor); // 进行中旧对局也按最强AI继续，投入倍率按开局锁定值
			if ($aiMove === null) return self::finishGame($game, $moves, self::RESULT_DRAW, null, '和棋');
			$moves[] = $aiMove;
			$board[GomokuAi::idx($aiMove[0], $aiMove[1])] = $aiColor;
			$aiWin = GomokuAi::winLine($board, $aiMove[0], $aiMove[1], $aiColor);
			if ($aiWin) return self::finishGame($game, $moves, self::RESULT_LOSE, $aiWin, 'AI 获胜，再接再厉');
			if (count($moves) >= 225) return self::finishGame($game, $moves, self::RESULT_DRAW, null, '棋盘下满，和棋');

			db_update('laity_gomoku_games', array('id' => $gameId, 'result' => 0), array(
				'moves_json' => xn_json_encode($moves), 'move_count' => count($moves),
				'update_date' => time(), 'version+' => 1,
			));
			$game = db_find_one('laity_gomoku_games', array('id' => $gameId));
			return array('ok' => true, 'message' => '已落子', 'game' => self::gameState($game), 'ai_move' => $aiMove);
		} finally {
			self::releaseLock($lock);
		}
	}

	/** 游客试玩：无状态校验 + AI 应招，不落库不计战绩。 */
	public static function guestMove($movesInput, $difficulty, $playerColor) {
		$s = self::settings();
		if (empty($s['enabled'])) return array('ok' => false, 'message' => '五子棋已关闭');
		if (empty($s['guest_trial'])) return array('ok' => false, 'message' => '请先登录再开始对局');
		$difficulty = 3; // 游客试玩同样直接最强AI
		$playerColor = intval($playerColor) === 2 ? 2 : 1;
		$moves = array();
		if (is_array($movesInput)) {
			foreach ($movesInput as $m) {
				if (is_array($m) && count($m) >= 2) $moves[] = array(intval($m[0]), intval($m[1]));
			}
		}
		if (count($moves) > 225) return array('ok' => false, 'message' => '棋谱异常');
		$board = array_fill(0, 225, 0);
		foreach ($moves as $i => $m) {
			if (!GomokuAi::inBoard($m[0], $m[1]) || intval($board[GomokuAi::idx($m[0], $m[1])]) !== 0) {
				return array('ok' => false, 'message' => '棋谱异常，请重开一局');
			}
			$board[GomokuAi::idx($m[0], $m[1])] = ($i % 2 === 0) ? 1 : 2;
		}
		$last = count($moves) ? $moves[count($moves) - 1] : null;
		if ($last) {
			$lastColor = ((count($moves) - 1) % 2 === 0) ? 1 : 2;
			$win = GomokuAi::winLine($board, $last[0], $last[1], $lastColor);
			if ($win) {
				return array('ok' => true, 'message' => $lastColor === $playerColor ? '恭喜获胜！登录后对局可计入排行榜' : 'AI 获胜，再接再厉',
					'game' => self::guestState($moves, $difficulty, $playerColor,
						$lastColor === $playerColor ? self::RESULT_WIN : self::RESULT_LOSE, $win));
			}
		}
		if (count($moves) >= 225) {
			return array('ok' => true, 'message' => '和棋',
				'game' => self::guestState($moves, $difficulty, $playerColor, self::RESULT_DRAW, null));
		}
		$turnColor = (count($moves) % 2 === 0) ? 1 : 2;
		if ($turnColor === $playerColor) {
			return array('ok' => true, 'message' => '轮到你落子',
				'game' => self::guestState($moves, $difficulty, $playerColor, 0, null));
		}
		$aiColor = 3 - $playerColor;
		$aiMove = GomokuAi::chooseMove($board, $aiColor, $difficulty);
		if ($aiMove === null) {
			return array('ok' => true, 'message' => '和棋',
				'game' => self::guestState($moves, $difficulty, $playerColor, self::RESULT_DRAW, null));
		}
		$moves[] = $aiMove;
		$board[GomokuAi::idx($aiMove[0], $aiMove[1])] = $aiColor;
		$aiWin = GomokuAi::winLine($board, $aiMove[0], $aiMove[1], $aiColor);
		$result = $aiWin ? self::RESULT_LOSE : (count($moves) >= 225 ? self::RESULT_DRAW : 0);
		return array('ok' => true, 'message' => $result === self::RESULT_LOSE ? 'AI 获胜，再接再厉' : ($result === self::RESULT_DRAW ? '和棋' : '已落子'),
			'game' => self::guestState($moves, $difficulty, $playerColor, $result, $aiWin), 'ai_move' => $aiMove);
	}
	private static function guestState($moves, $difficulty, $playerColor, $result, $winLine) {
		$turnColor = (count($moves) % 2 === 0) ? 1 : 2;
		return array('id' => 0, 'difficulty' => $difficulty, 'difficulty_label' => self::difficultyLabel($difficulty),
			'player_color' => $playerColor, 'moves' => $moves, 'move_count' => count($moves),
			'result' => $result, 'result_label' => self::resultLabel($result),
			'player_turn' => $result === 0 && $turnColor === $playerColor,
			'undo_used' => 0, 'undo_limit' => intval(self::settings()['undo_limit']),
			'score' => 0, 'reward' => 0, 'reward_status' => 0,
			'bet_amount' => 0, 'bet_multiplier' => 0, 'payout_amount' => 0,
			'bet_status' => 0, 'payout_status' => 0, 'expected_payout' => 0,
			'credits_label' => self::creditsTypeLabel(),
			'win_line' => $winLine, 'guest' => 1);
	}

	public static function undo($uid, $gameId) {
		$uid = intval($uid); $gameId = intval($gameId);
		$limit = intval(self::settings()['undo_limit']);
		if ($limit < 0) return array('ok' => false, 'message' => '悔棋功能已关闭');
		$lock = 'laity_gomoku_g_' . $gameId;
		if (!self::acquireLock($lock)) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			$game = db_find_one('laity_gomoku_games', array('id' => $gameId));
			if (empty($game) || intval($game['uid']) !== $uid) return array('ok' => false, 'message' => '对局不存在');
			if (intval($game['result']) !== 0) return array('ok' => false, 'message' => '本局已结束，不能悔棋');
			if ($limit > 0 && intval($game['undo_used']) >= $limit) {
				return array('ok' => false, 'message' => '本局悔棋次数已用完（上限 ' . $limit . ' 次）');
			}
			$moves = self::decodeMoves($game['moves_json']);
			$playerColor = intval($game['player_color']);
			// 退一轮：弹出至轮到玩家且至少退掉玩家一步
			$removedPlayer = false;
			while (!empty($moves)) {
				$lastIdx = count($moves) - 1;
				$lastColor = ($lastIdx % 2 === 0) ? 1 : 2;
				array_pop($moves);
				if ($lastColor === $playerColor) { $removedPlayer = true; break; }
			}
			// 退掉玩家一步后若轮到 AI（玩家执白时），再退 AI 一步回到玩家回合
			$turnColor = (count($moves) % 2 === 0) ? 1 : 2;
			if ($removedPlayer && $turnColor !== $playerColor && !empty($moves)) array_pop($moves);
			if (!$removedPlayer) return array('ok' => false, 'message' => '还没有可悔的棋');
			db_update('laity_gomoku_games', array('id' => $gameId, 'result' => 0), array(
				'moves_json' => xn_json_encode($moves), 'move_count' => count($moves),
				'undo_used' => intval($game['undo_used']) + 1, 'update_date' => time(), 'version+' => 1,
			));
			self::log($uid, $uid, 'game_undo', $gameId);
			$game = db_find_one('laity_gomoku_games', array('id' => $gameId));
			$left = $limit > 0 ? '，本局还可悔棋 ' . max(0, $limit - intval($game['undo_used'])) . ' 次' : '';
			return array('ok' => true, 'message' => '已悔棋' . $left, 'game' => self::gameState($game));
		} finally {
			self::releaseLock($lock);
		}
	}

	public static function resign($uid, $gameId) {
		self::ensureBetColumns();
		$uid = intval($uid); $gameId = intval($gameId);
		$lock = 'laity_gomoku_g_' . $gameId;
		if (!self::acquireLock($lock)) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			$game = db_find_one('laity_gomoku_games', array('id' => $gameId));
			if (empty($game) || intval($game['uid']) !== $uid) return array('ok' => false, 'message' => '对局不存在');
			if (intval($game['result']) !== 0) return array('ok' => true, 'message' => '本局已结束', 'game' => self::gameState($game));
			$moves = self::decodeMoves($game['moves_json']);
			self::log($uid, $uid, 'game_resign', $gameId);
			return self::finishGame($game, $moves, self::RESULT_LOSE, null, '已认输，本局落败');
		} finally {
			self::releaseLock($lock);
		}
	}

	public static function abandon($uid, $gameId) {
		$uid = intval($uid); $gameId = intval($gameId);
		self::ensureBetColumns();
		$lock = 'laity_gomoku_g_' . $gameId;
		if (!self::acquireLock($lock)) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			$game = db_find_one('laity_gomoku_games', array('id' => $gameId));
			if (empty($game) || intval($game['uid']) !== $uid) return array('ok' => false, 'message' => '对局不存在');
			if (intval($game['result']) !== 0) return array('ok' => true, 'message' => '本局已结束', 'game' => self::gameState($game));
			self::forfeitAbandon($game, '放弃对局');
			$bet = isset($game['bet_amount']) ? intval($game['bet_amount']) : 0;
			$game = db_find_one('laity_gomoku_games', array('id' => $gameId));
			$message = '已放弃本局（不计战绩）'
				. ($bet > 0 ? '，投入 ' . $bet . ' ' . self::creditsTypeLabel() . '不退' : '');
			return array('ok' => true, 'message' => $message, 'game' => self::gameState($game),
				'balance' => self::balance($uid));
		} finally {
			self::releaseLock($lock);
		}
	}

	private static function scoreFor($difficulty, $result) {
		$s = self::settings();
		if ($result === self::RESULT_WIN) return intval(isset($s['score_win']) ? $s['score_win'] : 100);
		if ($result === self::RESULT_DRAW) return intval($s['score_draw']);
		if ($result === self::RESULT_LOSE) return intval($s['score_lose']);
		return 0;
	}
	private static function rewardFor($difficulty = 3) {
		$s = self::settings(); return intval(isset($s['reward_amount']) ? $s['reward_amount'] : 50);
	}

	/** 结算：落库结果 + 计战绩（counted CAS 只计一次）+ 发金币奖励。 */
	private static function finishGame($game, $moves, $result, $winLine, $message) {
		$uid = intval($game['uid']);
		$gameId = intval($game['id']);
		$score = self::scoreFor($game['difficulty'], $result);
		$now = time();
		$bet = isset($game['bet_amount']) ? intval($game['bet_amount']) : 0;
		$multiplier = isset($game['bet_multiplier']) && intval($game['bet_multiplier']) > 0
			? intval($game['bet_multiplier']) : self::betMultiplier($game['difficulty']);
		$payout = 0;
		if ($bet > 0 && $result === self::RESULT_WIN) $payout = self::expectedPayout($bet, $multiplier);
		elseif ($bet > 0 && $result === self::RESULT_DRAW) $payout = $bet;
		$affected = db_update('laity_gomoku_games',
			array('id' => $gameId, 'result' => 0, 'counted' => 0),
			array('result' => $result, 'status' => 2, 'moves_json' => xn_json_encode($moves),
				'move_count' => count($moves), 'score' => $score,
				'win_line' => $winLine ? xn_json_encode($winLine) : '',
				'bet_status' => $bet > 0 ? 2 : 0, 'payout_amount' => $payout,
				'payout_status' => $bet > 0 ? ($payout > 0 ? 2 : 3) : 0,
				'counted' => 1, 'end_date' => $now, 'update_date' => $now, 'version+' => 1));
		if (!$affected) {
			$fresh = db_find_one('laity_gomoku_games', array('id' => $gameId));
			return array('ok' => true, 'message' => '本局已结束：' . self::resultLabel($fresh['result']),
				'game' => self::gameState($fresh), 'finished' => true);
		}
		self::applyStats($uid, $result, $score, 1);
		$action = $result === self::RESULT_WIN ? 'game_win' : ($result === self::RESULT_DRAW ? 'game_draw' : 'game_lose');
		self::log($uid, $uid, $action, $gameId, $score,
			'difficulty=' . intval($game['difficulty']) . ' result=' . $result . ' score=' . $score . ' moves=' . count($moves));

		$label = self::creditsTypeLabel();
		$betMsg = '';
		if ($bet > 0) {
			$settled = db_find_one('laity_gomoku_games', array('id' => $gameId));
			if ($result === self::RESULT_WIN) {
				$paid = self::creditPayout($settled, $payout, 'bet_payout',
					'五子棋获胜赔付（投入' . $bet . '，最强AI）');
				$betMsg = $paid
					? '赔付到账 ' . $payout . ' ' . $label . '（净赚 ' . ($payout - $bet) . '）'
					: '赔付 ' . $payout . ' ' . $label . '发放失败，已记录待补发';
			} elseif ($result === self::RESULT_DRAW) {
				$paid = self::creditPayout($settled, $payout, 'bet_refund', '五子棋和棋退回投入');
				$betMsg = $paid ? '投入 ' . $bet . ' ' . $label . '已退回'
					: '投入 ' . $bet . ' ' . $label . '退回失败，已记录待补发';
			} else {
				self::log($uid, $uid, 'bet_forfeit', $gameId, -$bet,
					'bet=' . $bet . ' result=' . $result . ' 落败投入不退');
				$betMsg = '投入 ' . $bet . ' ' . $label . '不退';
			}
		}
		$rewardMsg = '';
		if ($result === self::RESULT_WIN) {
			$rewardMsg = self::grantReward($uid, $gameId, intval($game['difficulty']));
		}
		$fresh = db_find_one('laity_gomoku_games', array('id' => $gameId));
		$full = $message . '，得分 +' . $score
			. ($betMsg !== '' ? '，' . $betMsg : '')
			. ($rewardMsg !== '' ? '，' . $rewardMsg : '');
		return array('ok' => true, 'message' => $full, 'game' => self::gameState($fresh),
			'finished' => true, 'stats' => self::userStats($uid), 'balance' => self::balance($uid));
	}

	private static function applyStats($uid, $result, $score, $delta) {
		$row = db_find_one('laity_gomoku_stats', array('uid' => intval($uid)));
		if (!$row) {
			db_insert('laity_gomoku_stats', array('uid' => intval($uid), 'games' => 0, 'wins' => 0,
				'losses' => 0, 'draws' => 0, 'score' => 0, 'cur_streak' => 0, 'best_streak' => 0,
				'banned_rank' => 0, 'last_play_date' => 0, 'update_date' => time()));
			$row = db_find_one('laity_gomoku_stats', array('uid' => intval($uid)));
		}
		if ($delta > 0) {
			$cur = $result === self::RESULT_WIN ? intval($row['cur_streak']) + 1 : 0;
			db_update('laity_gomoku_stats', array('uid' => intval($uid)), array(
				'games' => intval($row['games']) + 1,
				'wins' => intval($row['wins']) + ($result === self::RESULT_WIN ? 1 : 0),
				'losses' => intval($row['losses']) + ($result === self::RESULT_LOSE ? 1 : 0),
				'draws' => intval($row['draws']) + ($result === self::RESULT_DRAW ? 1 : 0),
				'score' => intval($row['score']) + intval($score),
				'cur_streak' => $cur,
				'best_streak' => max(intval($row['best_streak']), $cur),
				'last_play_date' => time(), 'update_date' => time(),
			));
		} else {
			// 回滚（作废/删除）：计数回退，连胜按剩余已计对局重算
			db_update('laity_gomoku_stats', array('uid' => intval($uid)), array(
				'games' => max(0, intval($row['games']) - 1),
				'wins' => max(0, intval($row['wins']) - ($result === self::RESULT_WIN ? 1 : 0)),
				'losses' => max(0, intval($row['losses']) - ($result === self::RESULT_LOSE ? 1 : 0)),
				'draws' => max(0, intval($row['draws']) - ($result === self::RESULT_DRAW ? 1 : 0)),
				'score' => intval($row['score']) - intval($score),
				'update_date' => time(),
			));
			self::recomputeStreak($uid);
		}
	}

	private static function recomputeStreak($uid) {
		$rows = db_sql_find_prepared(
			'SELECT result FROM ' . self::table('laity_gomoku_games')
			. ' WHERE uid=? AND counted=1 ORDER BY end_date ASC, id ASC', array(intval($uid)));
		$cur = 0; $best = 0;
		foreach ((array)$rows as $r) {
			$cur = intval($r['result']) === self::RESULT_WIN ? $cur + 1 : 0;
			if ($cur > $best) $best = $cur;
		}
		db_update('laity_gomoku_stats', array('uid' => intval($uid)),
			array('cur_streak' => $cur, 'best_streak' => $best, 'update_date' => time()));
	}

	private static function grantReward($uid, $gameId, $difficulty) {
		$s = self::settings();
		if (empty($s['reward_enabled'])) return '';
		// 押注模式以赔付为准，固定奖励默认不叠加，避免双重发放
		if (!empty($s['bet_enabled']) && empty($s['bet_reward_stack'])) return '';
		$amount = self::rewardFor($difficulty);
		if ($amount <= 0) return '';
		$today = strtotime(date('Y-m-d'));
		$row = db_sql_find_one_prepared(
			'SELECT COALESCE(SUM(reward),0) AS amt, COUNT(*) AS c FROM ' . self::table('laity_gomoku_games')
			. ' WHERE uid=? AND reward_status=1 AND end_date>=?', array(intval($uid), $today));
		$paidAmt = $row ? intval($row['amt']) : 0;
		$paidCount = $row ? intval($row['c']) : 0;
		$maxAmt = intval($s['reward_daily_max_amount']);
		$maxCount = intval($s['reward_daily_max_count']);
		if (($maxCount > 0 && $paidCount >= $maxCount) || ($maxAmt > 0 && $paidAmt >= $maxAmt)) {
			db_update('laity_gomoku_games', array('id' => $gameId), array('reward' => 0, 'reward_status' => 3));
			return '今日' . self::creditsTypeLabel() . '奖励已达上限';
		}
		if ($maxAmt > 0) $amount = min($amount, $maxAmt - $paidAmt);
		if ($amount <= 0) {
			db_update('laity_gomoku_games', array('id' => $gameId), array('reward' => 0, 'reward_status' => 3));
			return '今日' . self::creditsTypeLabel() . '奖励已达上限';
		}
		$r = self::creditsAdd($uid, $amount, '五子棋战胜最强AI奖励');
		if (!empty($r['ok'])) {
			db_update('laity_gomoku_games', array('id' => $gameId),
				array('reward' => $amount, 'reward_status' => 1));
			self::log($uid, 0, 'reward_paid', $gameId, $amount, 'difficulty=' . $difficulty . ' reward=' . $amount);
			return self::creditsTypeLabel() . '奖励 +' . $amount;
		}
		db_update('laity_gomoku_games', array('id' => $gameId),
			array('reward' => $amount, 'reward_status' => 2));
		self::log($uid, 0, 'reward_pending', $gameId, $amount,
			isset($r['message']) ? strval($r['message']) : '发放失败');
		return self::creditsTypeLabel() . '奖励发放失败，已记录待补发';
	}

	private static function creditsSub($uid, $amount, $reason) {
		global $db, $conf;
		if (!class_exists('CreditsService', false)) include_once APP_PATH . 'lib/CreditsService.php';
		$service = new CreditsService($db, $conf);
		return $service->sub(intval($uid), self::settings()['credits_type'], intval($amount), $reason, -1, true);
	}

	private static function creditsAdd($uid, $amount, $reason) {
		global $db, $conf;
		if (!class_exists('CreditsService', false)) include_once APP_PATH . 'lib/CreditsService.php';
		$service = new CreditsService($db, $conf);
		return $service->add(intval($uid), self::settings()['credits_type'], intval($amount), $reason, -1, true);
	}

	/** 管理员补发待发款项（押注赔付/退回 + 额外固定奖励）。 */
	public static function retryRewards($actorUid) {
		self::ensureBetColumns();
		$done = 0; $failed = 0;
		$payoutRows = db_sql_find_prepared(
			'SELECT * FROM ' . self::table('laity_gomoku_games')
			. ' WHERE payout_status=2 ORDER BY id ASC LIMIT 100', array());
		foreach ((array)$payoutRows as $game) {
			$action = intval($game['result']) === self::RESULT_WIN ? 'bet_payout' : 'bet_refund';
			if (self::creditPayout($game, intval($game['payout_amount']), $action, '五子棋赔付补发')) {
				self::log(intval($game['uid']), $actorUid, 'bet_payout_retry',
					intval($game['id']), intval($game['payout_amount']));
				$done++;
			} else $failed++;
		}
		$rows = db_sql_find_prepared(
			'SELECT * FROM ' . self::table('laity_gomoku_games')
			. ' WHERE reward_status=2 ORDER BY id ASC LIMIT 100', array());
		foreach ((array)$rows as $game) {
			// CAS 抢占防重复补发
			$claimed = db_update('laity_gomoku_games',
				array('id' => intval($game['id']), 'reward_status' => 2), array('reward_status' => 4));
			if (!$claimed) continue;
			$r = self::creditsAdd(intval($game['uid']), intval($game['reward']), '五子棋战胜AI奖励补发');
			if (!empty($r['ok'])) {
				db_update('laity_gomoku_games', array('id' => intval($game['id'])), array('reward_status' => 1));
				self::log(intval($game['uid']), $actorUid, 'reward_retry', intval($game['id']), intval($game['reward']));
				$done++;
			} else {
				db_update('laity_gomoku_games', array('id' => intval($game['id'])), array('reward_status' => 2));
				$failed++;
			}
		}
		return array('ok' => true, 'message' => '补发完成：成功 ' . $done . ' 笔' . ($failed ? '，仍失败 ' . $failed . ' 笔' : ''));
	}

	// ---------- 战绩与排行榜 ----------
	public static function userStats($uid) {
		$row = db_find_one('laity_gomoku_stats', array('uid' => intval($uid)));
		if (!$row) {
			return array('uid' => intval($uid), 'games' => 0, 'wins' => 0, 'losses' => 0, 'draws' => 0,
				'score' => 0, 'cur_streak' => 0, 'best_streak' => 0, 'banned_rank' => 0, 'winrate' => 0);
		}
		$row['winrate'] = intval($row['games']) > 0 ? round(intval($row['wins']) * 1000 / intval($row['games'])) / 10 : 0;
		return $row;
	}

	private static function weekStart() {
		$day = strtotime(date('Y-m-d'));
		$dow = intval(date('N', $day)); // 1 周一
		return $day - ($dow - 1) * 86400;
	}

	/**
	 * 排行榜：$type score/wins/winrate/profit（盈利）/loss（亏损），$period all/week。
	 * 返回 list（含用户信息）+ 我的排名（$myUid>0 时）。
	 */
	public static function rankList($type, $period, $myUid = 0, $limit = 50) {
		$type = in_array($type, array('score', 'wins', 'winrate', 'profit', 'loss'), true) ? $type : 'score';
		$period = $period === 'week' ? 'week' : 'all';
		if ($type === 'profit' || $type === 'loss') {
			return self::moneyRankList($type, $period, $myUid, $limit);
		}
		$minGames = intval(self::settings()['rank_winrate_min_games']);
		$limit = max(1, min(100, intval($limit)));
		if ($period === 'all') {
			$where = 's.games>0 AND s.banned_rank=0';
			if ($type === 'winrate') $where .= ' AND s.games>=' . $minGames;
			$order = $type === 'score' ? 's.score DESC, s.wins DESC'
				: ($type === 'wins' ? 's.wins DESC, s.score DESC'
				: '(s.wins*1.0/s.games) DESC, s.wins DESC');
			$rows = db_sql_find_prepared(
				'SELECT s.* FROM ' . self::table('laity_gomoku_stats') . ' s WHERE ' . $where
				. ' ORDER BY ' . $order . ', s.uid ASC LIMIT ' . $limit, array());
		} else {
			$having = $type === 'winrate' ? ' HAVING games>=' . $minGames : '';
			$order = $type === 'score' ? 'score DESC, wins DESC'
				: ($type === 'wins' ? 'wins DESC, score DESC'
				: '(wins*1.0/games) DESC, wins DESC');
			$rows = db_sql_find_prepared(
				'SELECT g.uid AS uid, COUNT(*) AS games,'
				. ' SUM(CASE WHEN g.result=1 THEN 1 ELSE 0 END) AS wins,'
				. ' SUM(CASE WHEN g.result=2 THEN 1 ELSE 0 END) AS losses,'
				. ' SUM(CASE WHEN g.result=3 THEN 1 ELSE 0 END) AS draws,'
				. ' COALESCE(SUM(g.score),0) AS score'
				. ' FROM ' . self::table('laity_gomoku_games') . ' g'
				. ' LEFT JOIN ' . self::table('laity_gomoku_stats') . ' s ON s.uid=g.uid'
				. ' WHERE g.counted=1 AND g.end_date>=? AND COALESCE(s.banned_rank,0)=0'
				. ' GROUP BY g.uid' . $having . ' ORDER BY ' . $order . ', g.uid ASC LIMIT ' . $limit,
				array(self::weekStart()));
		}
		$list = array();
		foreach ((array)$rows as $i => $row) {
			$user = user_read(intval($row['uid']));
			$games = intval($row['games']);
			$list[] = array(
				'rank' => $i + 1, 'uid' => intval($row['uid']),
				'display_name' => $user ? $user['display_name'] : '用户' . intval($row['uid']),
				'username' => $user ? $user['username'] : '',
				'games' => $games, 'wins' => intval($row['wins']),
				'losses' => intval($row['losses']), 'draws' => intval($row['draws']),
				'score' => intval($row['score']),
				'winrate' => $games > 0 ? round(intval($row['wins']) * 1000 / $games) / 10 : 0,
				'cur_streak' => isset($row['cur_streak']) ? intval($row['cur_streak']) : 0,
				'best_streak' => isset($row['best_streak']) ? intval($row['best_streak']) : 0,
			);
		}
		$myRank = 0; $myRow = null;
		if ($myUid > 0) {
			foreach ($list as $item) {
				if ($item['uid'] === intval($myUid)) { $myRank = $item['rank']; $myRow = $item; break; }
			}
			if (!$myRank) {
				$stats = self::userStats($myUid);
				if ($period === 'week') {
					// 本周榜的「我的数据」按本周已计对局统计，与榜单口径一致
					$week = db_sql_find_one_prepared(
						'SELECT COUNT(*) AS games,'
						. ' SUM(CASE WHEN result=1 THEN 1 ELSE 0 END) AS wins,'
						. ' SUM(CASE WHEN result=2 THEN 1 ELSE 0 END) AS losses,'
						. ' SUM(CASE WHEN result=3 THEN 1 ELSE 0 END) AS draws,'
						. ' COALESCE(SUM(score),0) AS score FROM ' . self::table('laity_gomoku_games')
						. ' WHERE uid=? AND counted=1 AND end_date>=?',
						array(intval($myUid), self::weekStart()));
					if ($week && intval($week['games']) > 0 && empty($stats['banned_rank'])) {
						$myRank = -1; // 未进前 50
						$myRow = array('uid' => intval($myUid), 'games' => intval($week['games']),
							'wins' => intval($week['wins']), 'losses' => intval($week['losses']),
							'draws' => intval($week['draws']), 'score' => intval($week['score']),
							'winrate' => round(intval($week['wins']) * 1000 / intval($week['games'])) / 10);
					}
				} elseif (intval($stats['games']) > 0 && empty($stats['banned_rank'])) {
					$myRank = self::myRankPosition($type, $period, $stats, $myUid);
					$myRow = array('uid' => intval($myUid), 'games' => intval($stats['games']),
						'wins' => intval($stats['wins']), 'losses' => intval($stats['losses']),
						'draws' => intval($stats['draws']), 'score' => intval($stats['score']),
						'winrate' => $stats['winrate']);
				}
			}
		}
		return array('list' => $list, 'my_rank' => $myRank, 'my_row' => $myRow,
			'type' => $type, 'period' => $period, 'min_games' => $minGames);
	}

	/**
	 * 盈利榜/亏损榜：盈利与亏损分开算、互不抵消（单局净额口径与战绩卡共用 moneyNetExpr）。
	 * 累计盈利 = 单局净额>0 之和，累计亏损 = 单局净额<0 的绝对值之和；
	 * 盈利榜按累计盈利高到低、只显示累计盈利>0，亏损榜按累计亏损高到低（亏最多在前）、
	 * 只显示累计亏损>0，同一用户可同时上两个榜；榜单只显示累计盈利与累计亏损。
	 * 本周按对局结束时间 end_date 在本周内聚合，与现有周榜一致；封禁排行榜用户排除，游客无对局不计。
	 * 同额按押注局数多者在前、再按 uid 升序，排序稳定。押注关闭期间历史数据仍可看。
	 */
	private static function moneyRankList($type, $period, $myUid, $limit) {
		self::ensureBetColumns();
		$profit = $type === 'profit';
		$week = $period === 'week';
		$limit = max(1, min(100, intval($limit)));
		$cond = self::settledBetCond('g.');
		$netExpr = self::moneyNetExpr('g.');
		$aggCols = 'g.uid AS uid'
			. ', COALESCE(SUM(CASE WHEN ' . $netExpr . ' > 0 THEN ' . $netExpr . ' ELSE 0 END),0) AS profit_total'
			. ', COALESCE(SUM(CASE WHEN ' . $netExpr . ' < 0 THEN -(' . $netExpr . ') ELSE 0 END),0) AS loss_total'
			. ', COALESCE(SUM(CASE WHEN ' . $cond . ' THEN g.bet_amount ELSE 0 END),0) AS bet_total'
			. ', COALESCE(SUM((CASE WHEN ' . $cond . ' THEN g.payout_amount ELSE 0 END)'
			. ' + (CASE WHEN g.reward_status=1 THEN g.reward ELSE 0 END)),0) AS paid_total'
			. ', COALESCE(SUM(CASE WHEN ' . $cond . ' THEN 1 ELSE 0 END),0) AS bet_games'
			. ', COALESCE(SUM(CASE WHEN g.counted=1 THEN 1 ELSE 0 END),0) AS games'
			. ', COALESCE(SUM(CASE WHEN g.counted=1 AND g.result=1 THEN 1 ELSE 0 END),0) AS wins'
			. ', COALESCE(SUM(CASE WHEN g.counted=1 AND g.result=2 THEN 1 ELSE 0 END),0) AS losses'
			. ', COALESCE(SUM(CASE WHEN g.counted=1 AND g.result=3 THEN 1 ELSE 0 END),0) AS draws'
			. ', COALESCE(SUM(CASE WHEN g.counted=1 THEN g.score ELSE 0 END),0) AS score';
		$aggFrom = ' FROM ' . self::table('laity_gomoku_games') . ' g'
			. ' LEFT JOIN ' . self::table('laity_gomoku_stats') . ' s ON s.uid=g.uid'
			. ' WHERE COALESCE(s.banned_rank,0)=0' . ($week ? ' AND g.end_date>=?' : '');
		$aggParams = $week ? array(self::weekStart()) : array();
		$amountCol = $profit ? 'profit_total' : 'loss_total';
		$having = ' HAVING ' . $amountCol . ' > 0';
		$rows = db_sql_find_prepared(
			'SELECT ' . $aggCols . $aggFrom . ' GROUP BY g.uid' . $having
			. ' ORDER BY ' . $amountCol . ' DESC, bet_games DESC, g.uid ASC LIMIT ' . $limit,
			$aggParams);
		$makeRow = function ($row, $rank) {
			$user = user_read(intval($row['uid']));
			$games = intval($row['games']);
			return array(
				'rank' => $rank, 'uid' => intval($row['uid']),
				'display_name' => $user ? $user['display_name'] : '用户' . intval($row['uid']),
				'username' => $user ? $user['username'] : '',
				'profit_total' => intval($row['profit_total']), 'loss_total' => intval($row['loss_total']),
				'bet_total' => intval($row['bet_total']),
				'paid_total' => intval($row['paid_total']), 'bet_games' => intval($row['bet_games']),
				'games' => $games, 'wins' => intval($row['wins']),
				'losses' => intval($row['losses']), 'draws' => intval($row['draws']),
				'score' => intval($row['score']),
				'winrate' => $games > 0 ? round(intval($row['wins']) * 1000 / $games) / 10 : 0,
				'cur_streak' => 0, 'best_streak' => 0,
			);
		};
		$list = array();
		foreach ((array)$rows as $i => $row) $list[] = $makeRow($row, $i + 1);

		$myRank = 0; $myRow = null; $myReason = '';
		if ($myUid > 0) {
			$myParams = $aggParams;
			$myParams[] = intval($myUid);
			// 我的数据不受封禁过滤影响（封禁时仍显示本人累计盈利/亏损并提示未上榜原因）
			$mine = db_sql_find_one_prepared(
				'SELECT ' . $aggCols . str_replace('COALESCE(s.banned_rank,0)=0', '1=1', $aggFrom)
				. ' AND g.uid=? GROUP BY g.uid', $myParams);
			if (!$mine) {
				$mine = array('uid' => intval($myUid), 'profit_total' => 0, 'loss_total' => 0,
					'bet_total' => 0, 'paid_total' => 0,
					'bet_games' => 0, 'games' => 0, 'wins' => 0, 'losses' => 0, 'draws' => 0, 'score' => 0);
			}
			$myRow = $makeRow($mine, 0);
			$stats = self::userStats($myUid);
			// 分开算：盈利榜只看累计盈利、亏损榜只看累计亏损，为 0 才未上榜（净亏损也可上盈利榜）
			$myAmount = intval($mine[$amountCol]);
			if (!empty($stats['banned_rank'])) {
				$myReason = '已被管理员封禁排行榜';
			} elseif ($myAmount <= 0) {
				$myReason = ($week ? '本周' : '') . '累计' . ($profit ? '盈利' : '亏损') . '为 0，未上'
					. ($profit ? '盈利榜' : '亏损榜');
			} else {
				// 精确名次：数本榜累计额更高（同额押注局数更多、再 uid 更小）的上榜用户
				$countRow = db_sql_find_one_prepared(
					'SELECT COUNT(*) AS c FROM (SELECT ' . $aggCols . $aggFrom
					. ' GROUP BY g.uid' . $having . ') t'
					. ' WHERE (t.' . $amountCol . ' > ?'
					. ' OR (t.' . $amountCol . ' = ? AND t.bet_games > ?)'
					. ' OR (t.' . $amountCol . ' = ? AND t.bet_games = ? AND t.uid < ?))',
					array_merge($aggParams, array($myAmount, $myAmount, intval($mine['bet_games']),
						$myAmount, intval($mine['bet_games']), intval($myUid))));
				$myRank = ($countRow ? intval($countRow['c']) : 0) + 1;
				$myRow['rank'] = $myRank;
			}
		}
		return array('list' => $list, 'my_rank' => $myRank, 'my_row' => $myRow, 'my_reason' => $myReason,
			'type' => $type, 'period' => $period,
			'min_games' => intval(self::settings()['rank_winrate_min_games']));
	}

	private static function myRankPosition($type, $period, $stats, $myUid) {
		// 仅全部时间榜精确计算名次；本周榜未进前 50 显示「50+」由模板处理（返回 -1）
		if ($period !== 'all') return -1;
		$minGames = intval(self::settings()['rank_winrate_min_games']);
		if ($type === 'winrate' && intval($stats['games']) < $minGames) return 0;
		if ($type === 'score') {
			$row = db_sql_find_one_prepared(
				'SELECT COUNT(*) AS c FROM ' . self::table('laity_gomoku_stats')
				. ' WHERE games>0 AND banned_rank=0 AND (score>? OR (score=? AND wins>?))',
				array(intval($stats['score']), intval($stats['score']), intval($stats['wins'])));
		} elseif ($type === 'wins') {
			$row = db_sql_find_one_prepared(
				'SELECT COUNT(*) AS c FROM ' . self::table('laity_gomoku_stats')
				. ' WHERE games>0 AND banned_rank=0 AND (wins>? OR (wins=? AND score>?))',
				array(intval($stats['wins']), intval($stats['wins']), intval($stats['score'])));
		} else {
			$rate = intval($stats['games']) > 0 ? intval($stats['wins']) / intval($stats['games']) : 0;
			$row = db_sql_find_one_prepared(
				'SELECT COUNT(*) AS c FROM ' . self::table('laity_gomoku_stats')
				. ' WHERE games>=? AND banned_rank=0 AND (wins*1.0/games)>?',
				array($minGames, $rate));
		}
		return ($row ? intval($row['c']) : 0) + 1;
	}

	public static function myRecords($uid, $page = 1, $pagesize = 20) {
		self::ensureBetColumns();
		$page = max(1, intval($page)); $pagesize = max(1, min(50, intval($pagesize)));
		$total = intval(db_count('laity_gomoku_games', array('uid' => intval($uid))));
		$rows = db_sql_find_prepared(
			'SELECT * FROM ' . self::table('laity_gomoku_games')
			. ' WHERE uid=? ORDER BY id DESC LIMIT ' . $pagesize . ' OFFSET ' . (($page - 1) * $pagesize),
			array(intval($uid)));
		$list = array();
		foreach ((array)$rows as $row) {
			$row['moves'] = self::decodeMoves($row['moves_json']);
			$row['duration'] = intval($row['end_date']) > 0 ? max(0, intval($row['end_date']) - intval($row['start_date'])) : 0;
			$list[] = $row;
		}
		return array('list' => $list, 'total' => $total);
	}

	// ---------- 后台 ----------
	public static function adminStats() {
		self::ensureBetColumns();
		$today = strtotime(date('Y-m-d'));
		$g = self::table('laity_gomoku_games');
		$one = function ($sql, $params = array()) {
			$row = db_sql_find_one_prepared($sql, $params);
			return $row ? $row : array();
		};
		$total = $one('SELECT COUNT(*) AS c, SUM(CASE WHEN counted=1 THEN 1 ELSE 0 END) AS finished,'
			. ' SUM(CASE WHEN result=0 THEN 1 ELSE 0 END) AS playing,'
			. ' SUM(CASE WHEN result=1 THEN 1 ELSE 0 END) AS wins,'
			. ' SUM(CASE WHEN result=2 THEN 1 ELSE 0 END) AS losses,'
			. ' SUM(CASE WHEN result=3 THEN 1 ELSE 0 END) AS draws,'
			. ' COALESCE(SUM(CASE WHEN reward_status=1 THEN reward ELSE 0 END),0) AS reward_paid,'
			. ' SUM(CASE WHEN reward_status=2 THEN 1 ELSE 0 END) AS reward_pending,'
			. ' COALESCE(SUM(CASE WHEN bet_status IN (1,2) THEN bet_amount ELSE 0 END),0) AS bet_total,'
			. ' COALESCE(SUM(CASE WHEN payout_status=1 THEN payout_amount ELSE 0 END),0) AS payout_paid,'
			. ' COALESCE(SUM(CASE WHEN payout_status=2 THEN payout_amount ELSE 0 END),0) AS payout_pending_amount,'
			. ' SUM(CASE WHEN payout_status=2 THEN 1 ELSE 0 END) AS payout_pending FROM ' . $g);
		$todayRow = $one('SELECT COUNT(*) AS c, COUNT(DISTINCT uid) AS players FROM ' . $g . ' WHERE start_date>=?', array($today));
		$players = $one('SELECT COUNT(*) AS c FROM ' . self::table('laity_gomoku_stats') . ' WHERE games>0');
		$byDiff = db_sql_find_prepared(
			'SELECT difficulty, COUNT(*) AS c, SUM(CASE WHEN result=1 THEN 1 ELSE 0 END) AS wins'
			. ' FROM ' . $g . ' WHERE counted=1 GROUP BY difficulty', array());
		return array('total' => $total, 'today' => $todayRow,
			'players' => isset($players['c']) ? intval($players['c']) : 0, 'by_difficulty' => (array)$byDiff);
	}

	public static function adminUsers($keyword, $page = 1, $pagesize = 20) {
		$page = max(1, intval($page)); $pagesize = max(1, min(50, intval($pagesize)));
		$keyword = trim(strval($keyword));
		$where = '1=1'; $params = array();
		if ($keyword !== '') {
			if (is_numeric($keyword)) { $where .= ' AND u.uid=?'; $params[] = intval($keyword); }
			else {
				$like = '%' . str_replace(array('%', '_', '\\'), array('\\%', '\\_', '\\\\'), $keyword) . '%';
				$where .= ' AND (u.username LIKE ? OR u.nickname LIKE ?)';
				$params[] = $like; $params[] = $like;
			}
		}
		$join = ' FROM ' . self::table('user') . ' u LEFT JOIN ' . self::table('laity_gomoku_stats')
			. ' s ON s.uid=u.uid WHERE ' . $where;
		// 只列有战绩的用户；搜索时可搜到无战绩用户以便封禁/查看
		if ($keyword === '') $join .= ' AND COALESCE(s.games,0)>0';
		$countRow = db_sql_find_one_prepared('SELECT COUNT(*) AS c' . $join, $params);
		$rows = db_sql_find_prepared(
			'SELECT u.uid, u.gid, u.username, u.nickname, u.create_date,'
			. ' COALESCE(s.games,0) AS games, COALESCE(s.wins,0) AS wins, COALESCE(s.losses,0) AS losses,'
			. ' COALESCE(s.draws,0) AS draws, COALESCE(s.score,0) AS score,'
			. ' COALESCE(s.cur_streak,0) AS cur_streak, COALESCE(s.best_streak,0) AS best_streak,'
			. ' COALESCE(s.banned_rank,0) AS banned_rank, COALESCE(s.last_play_date,0) AS last_play_date'
			. $join . ' ORDER BY score DESC, u.uid ASC LIMIT ' . $pagesize . ' OFFSET ' . (($page - 1) * $pagesize),
			$params);
		$list = array();
		foreach ((array)$rows as $row) {
			$user = user_read(intval($row['uid']));
			$row['display_name'] = $user ? $user['display_name'] : $row['username'];
			$row['winrate'] = intval($row['games']) > 0 ? round(intval($row['wins']) * 1000 / intval($row['games'])) / 10 : 0;
			$list[] = $row;
		}
		return array('list' => $list, 'total' => $countRow ? intval($countRow['c']) : 0);
	}

	public static function adminResetStats($targetUid, $actorUid) {
		$targetUid = intval($targetUid);
		$user = user_read($targetUid);
		if (empty($user)) return array('ok' => false, 'message' => '用户不存在');
		// 战绩清零 + 历史对局取消计入（本周榜也不再出现），对局记录本身保留
		db_exec_prepared('UPDATE ' . self::table('laity_gomoku_games') . ' SET counted=0 WHERE uid=?', array($targetUid));
		$row = db_find_one('laity_gomoku_stats', array('uid' => $targetUid));
		if ($row) {
			db_update('laity_gomoku_stats', array('uid' => $targetUid), array(
				'games' => 0, 'wins' => 0, 'losses' => 0, 'draws' => 0, 'score' => 0,
				'cur_streak' => 0, 'best_streak' => 0, 'update_date' => time()));
		}
		self::log($targetUid, $actorUid, 'admin_reset_stats');
		return array('ok' => true, 'message' => '已重置该用户战绩');
	}

	public static function adminBanRank($targetUid, $ban, $actorUid) {
		$targetUid = intval($targetUid);
		$user = user_read($targetUid);
		if (empty($user)) return array('ok' => false, 'message' => '用户不存在');
		$row = db_find_one('laity_gomoku_stats', array('uid' => $targetUid));
		if (!$row) {
			db_insert('laity_gomoku_stats', array('uid' => $targetUid, 'games' => 0, 'wins' => 0,
				'losses' => 0, 'draws' => 0, 'score' => 0, 'cur_streak' => 0, 'best_streak' => 0,
				'banned_rank' => $ban ? 1 : 0, 'last_play_date' => 0, 'update_date' => time()));
		} else {
			db_update('laity_gomoku_stats', array('uid' => $targetUid),
				array('banned_rank' => $ban ? 1 : 0, 'update_date' => time()));
		}
		self::log($targetUid, $actorUid, $ban ? 'admin_ban_rank' : 'admin_unban_rank');
		return array('ok' => true, 'message' => $ban ? '已封禁该用户参与排行榜' : '已解封该用户排行');
	}

	public static function adminGames($filters, $page = 1, $pagesize = 20) {
		self::ensureBetColumns();
		$page = max(1, intval($page)); $pagesize = max(1, min(50, intval($pagesize)));
		$where = array('1=1'); $params = array();
		if (!empty($filters['uid'])) { $where[] = 'g.uid=?'; $params[] = intval($filters['uid']); }
		if (isset($filters['result']) && $filters['result'] !== '' && $filters['result'] !== null) {
			$where[] = 'g.result=?'; $params[] = intval($filters['result']);
		}
		if (!empty($filters['difficulty'])) { $where[] = 'g.difficulty=?'; $params[] = intval($filters['difficulty']); }
		$whereSql = implode(' AND ', $where);
		$countRow = db_sql_find_one_prepared(
			'SELECT COUNT(*) AS c FROM ' . self::table('laity_gomoku_games') . ' g WHERE ' . $whereSql, $params);
		$rows = db_sql_find_prepared(
			'SELECT g.* FROM ' . self::table('laity_gomoku_games') . ' g WHERE ' . $whereSql
			. ' ORDER BY g.id DESC LIMIT ' . $pagesize . ' OFFSET ' . (($page - 1) * $pagesize), $params);
		$list = array();
		foreach ((array)$rows as $row) {
			$user = user_read(intval($row['uid']));
			$row['display_name'] = $user ? $user['display_name'] : '用户' . intval($row['uid']);
			$list[] = $row;
		}
		return array('list' => $list, 'total' => $countRow ? intval($countRow['c']) : 0);
	}

	/** 作废/删除对局：已计战绩的先回滚（金币奖励不自动追回，日志注明）。 */
	public static function adminVoidGame($gameId, $actorUid, $delete = false) {
		$gameId = intval($gameId);
		self::ensureBetColumns();
		$lock = 'laity_gomoku_g_' . $gameId;
		if (!self::acquireLock($lock)) return array('ok' => false, 'message' => '系统繁忙，请稍后重试');
		try {
			$game = db_find_one('laity_gomoku_games', array('id' => $gameId));
			if (empty($game)) return array('ok' => false, 'message' => '对局不存在');
			if ($delete && isset($game['payout_status']) && intval($game['payout_status']) === 2) {
				return array('ok' => false, 'message' => '该对局有待补发赔付，请先补发再删除');
			}
			if (intval($game['counted']) === 1) {
				db_update('laity_gomoku_games', array('id' => $gameId), array('counted' => 0));
				self::applyStats(intval($game['uid']), intval($game['result']), intval($game['score']), -1);
			}
			// 进行中对局被作废/删除：投入退回玩家（已结算赔付不追回）
			$heldBet = isset($game['bet_amount']) && intval($game['bet_status']) === 1
				? intval($game['bet_amount']) : 0;
			if ($heldBet > 0) {
				db_update('laity_gomoku_games', array('id' => $gameId), array(
					'bet_status' => 2, 'payout_amount' => $heldBet, 'payout_status' => 2));
				$settled = db_find_one('laity_gomoku_games', array('id' => $gameId));
				$refunded = self::creditPayout($settled, $heldBet, 'bet_refund', '五子棋对局作废退回投入');
				if (!$refunded && $delete) {
					return array('ok' => false, 'message' => '投入退回失败，已记待补发，对局未删除，请补发后再处理');
				}
			}
			if ($delete) {
				db_delete('laity_gomoku_games', array('id' => $gameId));
				self::log(intval($game['uid']), $actorUid, 'admin_delete_game', $gameId,
					intval($game['reward']), 'result=' . intval($game['result']) . ' score=' . intval($game['score']));
				return array('ok' => true, 'message' => '对局已删除，战绩影响已回滚（已结算赔付/奖励不自动追回）');
			}
			db_update('laity_gomoku_games', array('id' => $gameId), array(
				'result' => self::RESULT_VOID, 'status' => 2, 'score' => 0,
				'end_date' => intval($game['end_date']) > 0 ? intval($game['end_date']) : time(),
				'update_date' => time()));
			self::log(intval($game['uid']), $actorUid, 'admin_void_game', $gameId,
				intval($game['reward']), 'result=' . intval($game['result']) . ' score=' . intval($game['score']));
			return array('ok' => true, 'message' => '对局已作废，战绩影响已回滚（进行中投入已退回，已结算赔付/奖励不自动追回）');
		} finally {
			self::releaseLock($lock);
		}
	}

	public static function adminLogs($filters, $page = 1, $pagesize = 30) {
		$page = max(1, intval($page)); $pagesize = max(1, min(50, intval($pagesize)));
		$where = array('1=1'); $params = array();
		if (!empty($filters['uid'])) { $where[] = 'uid=?'; $params[] = intval($filters['uid']); }
		if (!empty($filters['action'])) { $where[] = 'action=?'; $params[] = strval($filters['action']); }
		$whereSql = implode(' AND ', $where);
		$countRow = db_sql_find_one_prepared(
			'SELECT COUNT(*) AS c FROM ' . self::table('laity_gomoku_logs') . ' WHERE ' . $whereSql, $params);
		$rows = db_sql_find_prepared(
			'SELECT * FROM ' . self::table('laity_gomoku_logs') . ' WHERE ' . $whereSql
			. ' ORDER BY id DESC LIMIT ' . $pagesize . ' OFFSET ' . (($page - 1) * $pagesize), $params);
		$list = array();
		foreach ((array)$rows as $row) {
			$user = intval($row['uid']) > 0 ? user_read(intval($row['uid'])) : null;
			$actor = intval($row['actor_uid']) > 0 ? user_read(intval($row['actor_uid'])) : null;
			$row['display_name'] = $user ? $user['display_name'] : '系统';
			$row['actor_name'] = $actor ? $actor['display_name'] : '系统';
			$list[] = $row;
		}
		return array('list' => $list, 'total' => $countRow ? intval($countRow['c']) : 0);
	}
}
