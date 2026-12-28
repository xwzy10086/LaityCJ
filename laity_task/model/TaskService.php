<?php
!defined('DEBUG') AND exit('Access Denied.');

class TaskService {
	const VERSION = '1.0.6';
	private static $settings = null;
	private static $tasksCache = array();
	private static $chestsCache = array();

	public static function defaults() {
		return array(
			'enabled' => 1,
			'credits_type' => 'golds',
			'discover_name' => '任务中心',
			'discover_icon' => 'ti-list-check',
			'discover_rank' => 52,
			'chest_enabled' => 1,
			'view_interval' => 5,
			'seeded' => 0,
		);
	}
	public static function settings($force = false) {
		if (self::$settings !== null && !$force) return self::$settings;
		$saved = function_exists('setting_get') ? setting_get('laity_task') : null;
		$s = array_merge(self::defaults(), is_array($saved) ? $saved : array());
		if (!in_array($s['credits_type'], array('credits', 'golds', 'rmbs'), true)) $s['credits_type'] = 'golds';
		self::$settings = $s;
		return $s;
	}
	public static function saveSettings($new) {
		$s = array_merge(self::settings(), $new);
		if (!in_array($s['credits_type'], array('credits', 'golds', 'rmbs'), true)) $s['credits_type'] = 'golds';
		setting_set('laity_task', $s);
		self::$settings = null;
		return self::settings(true);
	}
	public static function isEnabled() { return !empty(self::settings()['enabled']); }
	public static function creditsLabel($type = null) {
		$type = $type ?: self::settings()['credits_type'];
		$map = array('credits' => '积分', 'golds' => '金币', 'rmbs' => '人民币');
		return isset($map[$type]) ? $map[$type] : '金币';
	}
	public static function balance($uid) {
		$u = db_find_one('user', array('uid' => intval($uid)));
		$t = self::settings()['credits_type'];
		return $u && isset($u[$t]) ? intval($u[$t]) : 0;
	}
	public static function periodKey($period, $time = null) {
		$time = $time ?: time();
		if ($period === 'daily') return date('Y-m-d', $time);
		if ($period === 'weekly') return date('o-\WW', $time);
		return 'all';
	}
	public static function actions() {
		return array('signin' => '签到', 'thread' => '发帖', 'post' => '回帖', 'like' => '点赞', 'view' => '浏览帖子', 'liked' => '获得点赞');
	}
	public static function periods() {
		return array('daily' => '每日任务', 'weekly' => '每周任务', 'achieve' => '成就任务');
	}
	public static function seedTasks() {
		return array(
			array('d_signin','每日签到','来任务中心签到一次','daily','signin',1,10,10,'ti-calendar-check',10),
			array('d_thread','发布主题','发布 1 篇新主题','daily','thread',1,20,20,'ti-pencil',20),
			array('d_post','回复帖子','回复 3 次帖子','daily','post',3,15,20,'ti-message',30),
			array('d_like','点赞互动','给帖子点赞 5 次','daily','like',5,10,15,'ti-heart',40),
			array('d_view','浏览帖子','浏览 10 篇不同帖子','daily','view',10,10,15,'ti-eye',50),
			array('w_thread','每周发帖','本周发布 5 篇主题','weekly','thread',5,100,0,'ti-pencil',10),
			array('w_post','每周回帖','本周回复 20 次','weekly','post',20,80,0,'ti-message',20),
			array('w_like','每周点赞','本周点赞 30 次','weekly','like',30,50,0,'ti-heart',30),
			array('a_thread10','发帖达人 I','累计发布 10 篇主题','achieve','thread',10,200,0,'ti-medal',10),
			array('a_thread100','发帖达人 II','累计发布 100 篇主题','achieve','thread',100,1000,0,'ti-trophy',20),
			array('a_post100','回复达人 I','累计回复 100 次','achieve','post',100,300,0,'ti-medal',30),
			array('a_post1000','回复达人 II','累计回复 1000 次','achieve','post',1000,2000,0,'ti-trophy',40),
			array('a_liked100','人气之星','累计获得 100 个点赞','achieve','liked',100,500,0,'ti-star',50),
		);
	}
	public static function seedChests() {
		return array(array('c30',30,20,10),array('c60',60,50,20),array('c100',100,100,30));
	}
	public static function ensureSeed() {
		$s = self::settings();
		if (!empty($s['seeded'])) return;
		try {
			foreach (self::seedTasks() as $t) {
				if (!db_find_one('laity_task_defs', array('seed_key' => $t[0]))) {
					db_insert('laity_task_defs', array('seed_key'=>$t[0],'title'=>$t[1],'descr'=>$t[2],'period'=>$t[3],'action'=>$t[4],'target'=>$t[5],'reward'=>$t[6],'activity'=>$t[7],'icon'=>$t[8],'sort'=>$t[9],'enabled'=>1,'create_date'=>time()));
				}
			}
			foreach (self::seedChests() as $c) {
				if (!db_find_one('laity_task_chests', array('seed_key' => $c[0]))) {
					db_insert('laity_task_chests', array('seed_key'=>$c[0],'threshold'=>$c[1],'reward'=>$c[2],'sort'=>$c[3],'enabled'=>1));
				}
			}
			self::saveSettings(array('seeded' => 1));
		} catch (Exception $e) { error_log('laity_task seed: ' . $e->getMessage()); }
	}
	// 启用中的任务/宝箱定义走核心缓存跨请求复用（帖子页浏览计数等全站 hook 不再每次查定义表），
	// 后台增删改/启停时 clearDefsCache() 立即失效；缓存未开启时自动回退查库。
	public static function clearDefsCache() {
		self::$tasksCache = array(); self::$chestsCache = array();
		if (function_exists('cache_delete')) { cache_delete('laity_task_defs'); cache_delete('laity_task_chests'); }
	}
	private static function cachedDefs($key, $loader) {
		if (function_exists('cache_get')) {
			$hit = cache_get($key);
			if (is_array($hit)) return $hit;
		}
		$rows = $loader();
		if (function_exists('cache_set')) cache_set($key, $rows, 600);
		return $rows;
	}
	public static function tasks($period = null, $onlyEnabled = true) {
		$ck = ($period ?: 'all') . '|' . ($onlyEnabled ? 1 : 0);
		if (isset(self::$tasksCache[$ck])) return self::$tasksCache[$ck];
		if ($onlyEnabled && !$period) {
			$all = self::cachedDefs('laity_task_defs', function () {
				TaskService::ensureSeed();
				$rows = db_find('laity_task_defs', array('enabled' => 1), array('sort' => 1, 'id' => 1), 1, 500);
				return $rows ? array_values($rows) : array();
			});
			return self::$tasksCache[$ck] = $all;
		}
		if ($onlyEnabled) {
			$out = array();
			foreach (self::tasks(null, true) as $t) if ($t['period'] === $period) $out[] = $t;
			return self::$tasksCache[$ck] = $out;
		}
		self::ensureSeed();
		$where = array();
		if ($period) $where['period'] = $period;
		$rows = db_find('laity_task_defs', $where, array('sort' => 1, 'id' => 1), 1, 500);
		return self::$tasksCache[$ck] = $rows ? array_values($rows) : array();
	}
	public static function chests($onlyEnabled = true) {
		$ck = $onlyEnabled ? 1 : 0;
		if (isset(self::$chestsCache[$ck])) return self::$chestsCache[$ck];
		if ($onlyEnabled) {
			return self::$chestsCache[$ck] = self::cachedDefs('laity_task_chests', function () {
				TaskService::ensureSeed();
				$rows = db_find('laity_task_chests', array('enabled' => 1), array('threshold' => 1, 'id' => 1), 1, 100);
				return $rows ? array_values($rows) : array();
			});
		}
		self::ensureSeed();
		$rows = db_find('laity_task_chests', array(), array('threshold' => 1, 'id' => 1), 1, 100);
		return self::$chestsCache[$ck] = $rows ? array_values($rows) : array();
	}
	// 成就累计口径：直接读核心计数，历史数据计入
	public static function achieveCount($uid, $action) {
		global $db;
		$uid = intval($uid);
		try {
			if ($action === 'thread' || $action === 'post') {
				$u = db_find_one('user', array('uid' => $uid));
				return $u ? intval($u[$action === 'thread' ? 'threads' : 'posts']) : 0;
			}
			if ($action === 'liked') {
				$r = db_sql_find_one_prepared('SELECT COALESCE(SUM(likes),0) AS n FROM ' . $db->tablepre . 'post WHERE uid=?', array($uid));
				return $r ? intval($r['n']) : 0;
			}
			if ($action === 'like') {
				$r = db_sql_find_one_prepared('SELECT COUNT(*) AS n FROM ' . $db->tablepre . 'post_like WHERE uid=?', array($uid));
				return $r ? intval($r['n']) : 0;
			}
			if ($action === 'signin') {
				$r = db_sql_find_one_prepared('SELECT COUNT(*) AS n FROM ' . $db->tablepre . 'laity_task_events WHERE uid=? AND action=?', array($uid, 'signin'));
				return $r ? intval($r['n']) : 0;
			}
		} catch (Exception $e) { error_log('laity_task achieve: ' . $e->getMessage()); }
		return 0;
	}
	public static function progressRow($uid, $task) {
		$key = self::periodKey($task['period']);
		$row = db_find_one('laity_task_progress', array('uid'=>intval($uid),'task_id'=>intval($task['id']),'period_key'=>$key));
		$progress = $row ? intval($row['progress']) : 0;
		if ($task['period'] === 'achieve') $progress = max($progress, self::achieveCount($uid, $task['action']));
		return array('progress' => $progress, 'claimed' => $row ? intval($row['claimed']) : 0, 'period_key' => $key);
	}
	public static function taskListForUser($uid, $period) {
		global $db;
		$tasks = self::tasks($period);
		$uid = intval($uid);
		$key = self::periodKey($period);
		$rows = array();
		if ($uid && $tasks) {
			$ids = array();
			foreach ($tasks as $t) $ids[] = intval($t['id']);
			$found = db_sql_find_prepared('SELECT * FROM ' . $db->tablepre . 'laity_task_progress WHERE uid=? AND period_key=? AND task_id IN (' . implode(',', $ids) . ')', array($uid, $key));
			foreach ((array)$found as $r) $rows[intval($r['task_id'])] = $r;
		}
		$achieve = array();
		if ($uid && $period === 'achieve') {
			$need = array();
			foreach ($tasks as $t) $need[$t['action']] = 1;
			foreach (array_keys($need) as $a) $achieve[$a] = self::achieveCount($uid, $a);
		}
		$out = array();
		foreach ($tasks as $t) {
			$row = isset($rows[intval($t['id'])]) ? $rows[intval($t['id'])] : null;
			$progress = $row ? intval($row['progress']) : 0;
			if ($period === 'achieve') $progress = max($progress, isset($achieve[$t['action']]) ? $achieve[$t['action']] : 0);
			$t['progress'] = min($progress, intval($t['target']));
			$t['raw_progress'] = $progress;
			$t['claimed'] = $row ? intval($row['claimed']) : 0;
			$t['done'] = $progress >= intval($t['target']);
			$out[] = $t;
		}
		return $out;
	}
	public static function todayActivity($uid, $dailyList = null) {
		$sum = 0;
		foreach ($dailyList !== null ? $dailyList : self::taskListForUser($uid, 'daily') as $t) if ($t['done']) $sum += intval($t['activity']);
		return $sum;
	}
	public static function chestStates($uid, $dailyList = null) {
		global $db;
		$uid = intval($uid);
		$act = $uid ? self::todayActivity($uid, $dailyList) : 0;
		$claims = array();
		if ($uid) {
			$found = db_sql_find_prepared('SELECT * FROM ' . $db->tablepre . 'laity_task_claims WHERE uid=? AND kind=? AND period_key=?', array($uid, 'chest', self::periodKey('daily')));
			foreach ((array)$found as $r) $claims[intval($r['ref_id'])] = $r;
		}
		$out = array(); $next = 0; $max = 0;
		foreach (self::chests() as $c) {
			$claim = isset($claims[intval($c['id'])]) ? $claims[intval($c['id'])] : null;
			$c['claimed'] = $claim && intval($claim['status']) === 1 ? 1 : 0;
			$c['pending'] = $claim && intval($claim['status']) === 2 ? 1 : 0;
			$c['reachable'] = $act >= intval($c['threshold']);
			if (!$c['claimed'] && !$c['reachable'] && !$next) $next = intval($c['threshold']);
			$max = max($max, intval($c['threshold']));
			$out[] = $c;
		}
		return array('activity' => $act, 'chests' => $out, 'next_threshold' => $next,
			'next_diff' => $next ? max(0, $next - $act) : 0, 'max_threshold' => $max,
			'activity_pct' => $max > 0 ? min(100, round($act * 100 / $max)) : 0);
	}
	// 事件计数：daily/weekly 进度增减，每项任务一条 upsert（已领取不回退、进度不为负）
	public static function recordEvent($uid, $action, $delta = 1) {
		global $db;
		$uid = intval($uid);
		if ($uid <= 0 || !self::isEnabled()) return;
		try {
			$now = time();
			foreach (self::tasks() as $t) {
				if ($t['action'] !== $action || ($t['period'] !== 'daily' && $t['period'] !== 'weekly')) continue;
				db_exec_prepared('INSERT INTO ' . $db->tablepre . 'laity_task_progress (uid,task_id,period_key,progress,claimed,update_date) VALUES (?,?,?,?,0,?)'
					. ' ON DUPLICATE KEY UPDATE progress=IF(claimed=1 AND ?<0,progress,GREATEST(0,progress+?)),update_date=?',
					array($uid, intval($t['id']), self::periodKey($t['period']), max(0, $delta), $now, $delta, $delta, $now));
			}
		} catch (Exception $e) { error_log('laity_task event: ' . $e->getMessage()); }
	}
	public static function signin($uid) {
		if (!self::isEnabled()) return array('ok'=>false,'message'=>'任务中心已关闭');
		$key = self::periodKey('daily');
		$exist = db_find_one('laity_task_events', array('uid'=>intval($uid),'action'=>'signin','ref_id'=>0,'period_key'=>$key));
		if ($exist) return array('ok'=>false,'message'=>'今天已经签到过了');
		try { db_insert('laity_task_events', array('uid'=>intval($uid),'action'=>'signin','ref_id'=>0,'period_key'=>$key,'state'=>1,'create_date'=>time())); }
		catch (Exception $e) { return array('ok'=>false,'message'=>'今天已经签到过了'); }
		self::recordEvent($uid, 'signin', 1);
		return array('ok'=>true,'message'=>'签到成功');
	}
	public static function signedToday($uid) {
		return $uid ? (bool)db_find_one('laity_task_events', array('uid'=>intval($uid),'action'=>'signin','ref_id'=>0,'period_key'=>self::periodKey('daily'))) : false;
	}
	public static function recordView($uid, $tid) {
		$uid = intval($uid); $tid = intval($tid);
		if ($uid <= 0 || $tid <= 0 || !self::isEnabled()) return;
		$key = self::periodKey('daily');
		// 会话内已计过的帖子/今日已达标：零查询直接返回，重复点开帖子不再拖慢页面
		$seen = isset($_SESSION['laity_task_view']) && is_array($_SESSION['laity_task_view']) ? $_SESSION['laity_task_view'] : null;
		if ($seen && isset($seen['date']) && $seen['date'] === $key) {
			if (!empty($seen['done'])) return;
			if (!empty($seen['tids'][$tid])) return;
		} else $seen = array('date' => $key, 'tids' => array(), 'done' => 0);
		$maxTarget = 0;
		foreach (self::tasks() as $t) if ($t['action'] === 'view' && $t['period'] !== 'achieve') $maxTarget = max($maxTarget, intval($t['target']));
		if (!$maxTarget) return;
		// 去重/间隔/今日已计数合并成一次聚合查询（走 uid+action 索引前缀）
		global $db;
		$r = db_sql_find_one_prepared('SELECT MAX(create_date) AS last_t,'
			. ' COALESCE(SUM(period_key=?),0) AS today_n, COALESCE(SUM(period_key=? AND ref_id=?),0) AS dup'
			. ' FROM ' . $db->tablepre . 'laity_task_events WHERE uid=? AND action=?',
			array($key, $key, $tid, $uid, 'view'));
		$todayN = $r ? intval($r['today_n']) : 0;
		if ($todayN >= $maxTarget) { $seen['done'] = 1; $_SESSION['laity_task_view'] = $seen; return; }
		if ($r && intval($r['dup']) > 0) {
			$seen['tids'][$tid] = 1; $_SESSION['laity_task_view'] = $seen; return;
		}
		$interval = max(0, intval(self::settings()['view_interval']));
		if ($interval > 0 && $r && intval($r['last_t']) > 0 && time() - intval($r['last_t']) < $interval) return;
		try { db_insert('laity_task_events', array('uid'=>$uid,'action'=>'view','ref_id'=>$tid,'period_key'=>$key,'state'=>1,'create_date'=>time())); }
		catch (Exception $e) { return; }
		$seen['tids'][$tid] = 1;
		if (count($seen['tids']) > 300) $seen['tids'] = array_slice($seen['tids'], -300, null, true);
		if ($todayN + 1 >= $maxTarget) $seen['done'] = 1;
		$_SESSION['laity_task_view'] = $seen;
		self::recordEvent($uid, 'view', 1);
	}
	public static function recordLike($uid, $pid, $isLike) {
		$uid = intval($uid); $pid = intval($pid);
		if ($uid <= 0 || $pid <= 0 || !self::isEnabled()) return;
		$key = self::periodKey('daily');
		$ev = db_find_one('laity_task_events', array('uid'=>$uid,'action'=>'like','ref_id'=>$pid,'period_key'=>$key));
		if ($isLike) {
			if ($ev && intval($ev['state']) === 1) return;
			if ($ev) db_update('laity_task_events', array('id'=>intval($ev['id'])), array('state'=>1));
			else { try { db_insert('laity_task_events', array('uid'=>$uid,'action'=>'like','ref_id'=>$pid,'period_key'=>$key,'state'=>1,'create_date'=>time())); } catch (Exception $e) { return; } }
			self::recordEvent($uid, 'like', 1);
		} else {
			if (!$ev || intval($ev['state']) !== 1) return;
			db_update('laity_task_events', array('id'=>intval($ev['id'])), array('state'=>0));
			self::recordEvent($uid, 'like', -1);
		}
	}
	private static function creditsAdd($uid, $amount, $reason) {
		global $db, $conf;
		if (!class_exists('CreditsService', false)) include_once APP_PATH . 'lib/CreditsService.php';
		$service = new CreditsService($db, $conf);
		return $service->add(intval($uid), self::settings()['credits_type'], intval($amount), $reason, -1, true);
	}
	private static function payClaim($uid, $kind, $refId, $periodKey, $amount, $reason) {
		// 先落领取记录（唯一键防重复），再发钱；失败标待补发可重试
		$exist = db_find_one('laity_task_claims', array('uid'=>intval($uid),'kind'=>$kind,'ref_id'=>intval($refId),'period_key'=>$periodKey));
		if ($exist && intval($exist['status']) === 1) return array('ok'=>false,'message'=>'已经领取过了');
		if (!$exist) {
			try {
				$id = db_insert('laity_task_claims', array('uid'=>intval($uid),'kind'=>$kind,'ref_id'=>intval($refId),'period_key'=>$periodKey,'amount'=>intval($amount),'credits_type'=>self::settings()['credits_type'],'status'=>2,'create_date'=>time()));
			} catch (Exception $e) {
				$exist = db_find_one('laity_task_claims', array('uid'=>intval($uid),'kind'=>$kind,'ref_id'=>intval($refId),'period_key'=>$periodKey));
				if ($exist && intval($exist['status']) === 1) return array('ok'=>false,'message'=>'已经领取过了');
				$id = $exist ? intval($exist['id']) : 0;
			}
		} else $id = intval($exist['id']);
		if (intval($amount) > 0) {
			$r = self::creditsAdd($uid, $amount, $reason);
			if (empty($r['ok']) || intval(isset($r['change']) ? $r['change'] : 0) !== intval($amount)) {
				self::log($uid, 0, 'claim_pending', $reason . ' 发放失败待补发');
				return array('ok'=>false,'pending'=>true,'message'=>'奖励发放失败，已记录待补发，请稍后重试领取');
			}
		}
		db_update('laity_task_claims', array('id'=>$id), array('status'=>1,'amount'=>intval($amount)));
		return array('ok'=>true,'amount'=>intval($amount));
	}
	public static function claimTask($uid, $taskId) {
		if (!self::isEnabled()) return array('ok'=>false,'message'=>'任务中心已关闭');
		$task = db_find_one('laity_task_defs', array('id'=>intval($taskId),'enabled'=>1));
		if (!$task) return array('ok'=>false,'message'=>'任务不存在或已停用');
		$p = self::progressRow($uid, $task);
		if ($p['claimed'] === 1) return array('ok'=>false,'message'=>'已经领取过了');
		if ($p['progress'] < intval($task['target'])) return array('ok'=>false,'message'=>'任务还没完成');
		$r = self::payClaim($uid, 'task', intval($task['id']), $p['period_key'], intval($task['reward']), '任务奖励：' . $task['title']);
		if (!empty($r['ok'])) {
			$row = db_find_one('laity_task_progress', array('uid'=>intval($uid),'task_id'=>intval($task['id']),'period_key'=>$p['period_key']));
			if ($row) db_update('laity_task_progress', array('id'=>intval($row['id'])), array('claimed'=>1,'progress'=>max(intval($row['progress']),$p['progress']),'update_date'=>time()));
			else db_insert('laity_task_progress', array('uid'=>intval($uid),'task_id'=>intval($task['id']),'period_key'=>$p['period_key'],'progress'=>$p['progress'],'claimed'=>1,'update_date'=>time()));
			self::notify($uid, '任务「' . $task['title'] . '」完成，奖励 ' . intval($task['reward']) . ' ' . self::creditsLabel() . ' 已到账');
			self::log($uid, 0, 'claim_task', '领取任务「' . $task['title'] . '」奖励 ' . intval($task['reward']) . ' ' . self::creditsLabel());
			$r['message'] = '领取成功 +' . intval($task['reward']) . ' ' . self::creditsLabel();
		}
		return $r;
	}
	public static function claimChest($uid, $chestId) {
		if (!self::isEnabled()) return array('ok'=>false,'message'=>'任务中心已关闭');
		if (empty(self::settings()['chest_enabled'])) return array('ok'=>false,'message'=>'活跃宝箱已关闭');
		$chest = db_find_one('laity_task_chests', array('id'=>intval($chestId),'enabled'=>1));
		if (!$chest) return array('ok'=>false,'message'=>'宝箱不存在');
		if (self::todayActivity($uid) < intval($chest['threshold'])) return array('ok'=>false,'message'=>'今日活跃值还没达到 ' . intval($chest['threshold']));
		$r = self::payClaim($uid, 'chest', intval($chest['id']), self::periodKey('daily'), intval($chest['reward']), '活跃宝箱奖励（' . intval($chest['threshold']) . ' 活跃）');
		if (!empty($r['ok'])) {
			self::notify($uid, '活跃宝箱开启，奖励 ' . intval($chest['reward']) . ' ' . self::creditsLabel() . ' 已到账');
			self::log($uid, 0, 'claim_chest', '开启 ' . intval($chest['threshold']) . ' 活跃宝箱，奖励 ' . intval($chest['reward']) . ' ' . self::creditsLabel());
			$r['message'] = '宝箱开启 +' . intval($chest['reward']) . ' ' . self::creditsLabel();
		}
		return $r;
	}
	public static function claimAll($uid) {
		if (!self::isEnabled()) return array('ok'=>false,'message'=>'任务中心已关闭');
		$total = 0; $count = 0;
		foreach (array('daily','weekly','achieve') as $period) {
			foreach (self::taskListForUser($uid, $period) as $t) {
				if ($t['done'] && !$t['claimed']) {
					$r = self::claimTask($uid, intval($t['id']));
					if (!empty($r['ok'])) { $total += intval($t['reward']); $count++; }
				}
			}
		}
		if (!empty(self::settings()['chest_enabled'])) {
			foreach (self::chestStates($uid)['chests'] as $c) {
				if ($c['reachable'] && !$c['claimed']) {
					$r = self::claimChest($uid, intval($c['id']));
					if (!empty($r['ok'])) { $total += intval($c['reward']); $count++; }
				}
			}
		}
		if ($count === 0) return array('ok'=>false,'message'=>'没有可领取的奖励');
		return array('ok'=>true,'message'=>'一键领取完成：' . $count . ' 项，共 +' . $total . ' ' . self::creditsLabel());
	}
	public static function notify($uid, $text) {
		try { if (function_exists('notify_create')) notify_create(intval($uid), 0, 'system', 0, 0, $text); }
		catch (Exception $e) { error_log('laity_task notify: ' . $e->getMessage()); }
	}
	public static function log($uid, $actorUid, $action, $detail = '') {
		try {
			db_insert('laity_task_logs', array('uid'=>intval($uid),'actor_uid'=>intval($actorUid),'action'=>$action,'detail'=>mb_substr(strval($detail),0,900),'create_date'=>time()));
		} catch (Exception $e) { error_log('laity_task log: ' . $e->getMessage()); }
	}
	public static function claims($page, $pagesize, $uidFilter = 0) {
		global $db;
		$where = $uidFilter ? ' WHERE uid=' . intval($uidFilter) : '';
		$total = db_sql_find_one_prepared('SELECT COUNT(*) AS n FROM ' . $db->tablepre . 'laity_task_claims' . $where, array());
		$offset = (max(1,$page)-1) * $pagesize;
		$rows = db_sql_find_prepared('SELECT * FROM ' . $db->tablepre . 'laity_task_claims' . $where . ' ORDER BY id DESC LIMIT ' . intval($offset) . ',' . intval($pagesize), array());
		return array('list' => $rows ? array_values($rows) : array(), 'total' => $total ? intval($total['n']) : 0);
	}
	public static function logs($page, $pagesize) {
		global $db;
		$total = db_sql_find_one_prepared('SELECT COUNT(*) AS n FROM ' . $db->tablepre . 'laity_task_logs', array());
		$offset = (max(1,$page)-1) * $pagesize;
		$rows = db_sql_find_prepared('SELECT * FROM ' . $db->tablepre . 'laity_task_logs ORDER BY id DESC LIMIT ' . intval($offset) . ',' . intval($pagesize), array());
		return array('list' => $rows ? array_values($rows) : array(), 'total' => $total ? intval($total['n']) : 0);
	}
	public static function stats() {
		global $db;
		$out = array('tasks'=>0,'claims_today'=>0,'paid_today'=>0,'pending'=>0,'signin_today'=>0);
		try {
			$r = db_sql_find_one_prepared('SELECT COUNT(*) AS n FROM '.$db->tablepre.'laity_task_defs WHERE enabled=1', array()); $out['tasks'] = intval($r['n']);
			$today = strtotime(date('Y-m-d'));
			$r = db_sql_find_one_prepared('SELECT COUNT(*) AS n, COALESCE(SUM(amount),0) AS s FROM '.$db->tablepre.'laity_task_claims WHERE status=1 AND create_date>=?', array($today));
			$out['claims_today'] = intval($r['n']); $out['paid_today'] = intval($r['s']);
			$r = db_sql_find_one_prepared('SELECT COUNT(*) AS n FROM '.$db->tablepre.'laity_task_claims WHERE status=2', array()); $out['pending'] = intval($r['n']);
			$r = db_sql_find_one_prepared('SELECT COUNT(*) AS n FROM '.$db->tablepre.'laity_task_events WHERE action=? AND period_key=?', array('signin', self::periodKey('daily'))); $out['signin_today'] = intval($r['n']);
		} catch (Exception $e) {}
		return $out;
	}
	public static function retryPending($actorUid) {
		$rows = db_find('laity_task_claims', array('status'=>2), array('id'=>1), 1, 100);
		$done = 0; $failed = 0;
		foreach ((array)$rows as $row) {
			$r = self::creditsAdd(intval($row['uid']), intval($row['amount']), '任务奖励补发');
			if (!empty($r['ok']) && intval(isset($r['change'])?$r['change']:0) === intval($row['amount'])) {
				db_update('laity_task_claims', array('id'=>intval($row['id']),'status'=>2), array('status'=>1));
				$done++;
			} else $failed++;
		}
		self::log(0, $actorUid, 'admin_retry', '补发待发奖励：成功 ' . $done . ' 笔，失败 ' . $failed . ' 笔');
		return array('ok'=>true,'message'=>'补发完成：成功 ' . $done . ' 笔' . ($failed ? '，仍失败 ' . $failed . ' 笔' : ''));
	}
}
