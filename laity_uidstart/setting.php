<?php
!defined('DEBUG') AND exit('Access Denied.');

// UID 起始号：仅管理员后台工具。原理是调整用户表 uid 列的
// AUTO_INCREMENT 起始值，普通注册、后台建用户、OAuth 等凡是走
// 用户表自增的创建路径都会从新号码依次递增；不改系统源码。

$gid != 1 AND message(-1, lang('laity_uidstart_no_perm'));

global $db, $uid, $conf;
$lus_tablepre = isset($db->tablepre) ? $db->tablepre : '';
// 表前缀只允许字母数字下划线，拼表名前先校验，避免异常配置拼出危险 SQL。
if (!preg_match('/^[A-Za-z0-9_]*$/', $lus_tablepre)) $lus_tablepre = 'bbs_';
$lus_table = $lus_tablepre . 'user';

$lus_state = function () use ($lus_table) {
	$max_uid = 0;
	$next_uid = 1;
	try {
		$r = db_sql_find_one("SELECT COALESCE(MAX(uid), 0) AS max_uid FROM `{$lus_table}`");
		if ($r) $max_uid = intval($r['max_uid']);
	} catch (Throwable $e) {
		if (function_exists('xn_log')) xn_log('laity_uidstart max uid: ' . $e->getMessage(), 'plugin_error');
	}
	try {
		$r = db_sql_find_one_prepared(
			"SELECT AUTO_INCREMENT AS next_uid FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
			array($lus_table)
		);
		if ($r && $r['next_uid'] !== null) $next_uid = intval($r['next_uid']);
	} catch (Throwable $e) {
		if (function_exists('xn_log')) xn_log('laity_uidstart auto increment: ' . $e->getMessage(), 'plugin_error');
	}
	if ($next_uid <= $max_uid) $next_uid = $max_uid + 1;
	return array($max_uid, $next_uid);
};

// uid 列上限按实际列类型算（核心为 int unsigned，上限 4294967295）。
$lus_uid_limit = function () use ($lus_table) {
	try {
		$r = db_sql_find_one_prepared(
			"SELECT DATA_TYPE AS dt, COLUMN_TYPE AS ct FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'uid'",
			array($lus_table)
		);
		if ($r) {
			$unsigned = stripos($r['ct'], 'unsigned') !== false;
			$bits = array('tinyint' => 8, 'smallint' => 16, 'mediumint' => 24, 'int' => 32, 'bigint' => 64);
			$dt = strtolower($r['dt']);
			if (isset($bits[$dt])) {
				$b = $bits[$dt];
				return $unsigned ? (pow(2, $b) - 1) : (pow(2, $b - 1) - 1);
			}
		}
	} catch (Throwable $e) {
		if (function_exists('xn_log')) xn_log('laity_uidstart uid limit: ' . $e->getMessage(), 'plugin_error');
	}
	return 4294967295;
};


// ---- 修改已有用户 UID ----
// 动态扫描本站全部数据表（表前缀圈定）中整型的 uid / *_uid / lastuid / *_by
// （deleted_by、created_by、granted_by 等）/ user_id 等列，核心表与插件表
// 一并迁移；varchar 的第三方 openid 等不碰。视图与生成列不迁移（生成列由
// 源列推导，强行 UPDATE 反而报错）。
$lus_uid_columns = function () use ($lus_tablepre) {
	if ($lus_tablepre === '') return null;
	$like = str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $lus_tablepre) . '%';
	$rows = db_sql_find_prepared(
		"SELECT c.TABLE_NAME AS tn, c.COLUMN_NAME AS cn, t.ENGINE AS engine,"
		. " c.DATA_TYPE AS dt, c.COLUMN_TYPE AS ct"
		. " FROM information_schema.COLUMNS c"
		. " JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME"
		. " WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME LIKE ? ESCAPE '\\\\'"
		. " AND t.TABLE_TYPE = 'BASE TABLE'"
		. " AND c.EXTRA NOT LIKE '%GENERATED%'"
		. " AND c.DATA_TYPE IN ('tinyint','smallint','mediumint','int','bigint')"
		. " AND (c.COLUMN_NAME = 'uid' OR c.COLUMN_NAME LIKE '%\\_uid' ESCAPE '\\\\' OR c.COLUMN_NAME = 'lastuid'"
		. " OR c.COLUMN_NAME LIKE '%\\_by' ESCAPE '\\\\'"
		. " OR c.COLUMN_NAME IN ('user_id','author_id','owner_id','creator_id','member_id'))"
		. " ORDER BY c.TABLE_NAME, c.COLUMN_NAME",
		array($like)
	);
	if (!is_array($rows)) return null;
	$cols = array();
	foreach ($rows as $r) {
		if (!preg_match('/^[A-Za-z0-9_]+$/', $r['tn']) || !preg_match('/^[A-Za-z0-9_]+$/', $r['cn'])) continue;
		$bits = array('tinyint' => 8, 'smallint' => 16, 'mediumint' => 24, 'int' => 32, 'bigint' => 64);
		$b = isset($bits[strtolower($r['dt'])]) ? $bits[strtolower($r['dt'])] : 32;
		$max = stripos($r['ct'], 'unsigned') !== false ? (pow(2, $b) - 1) : (pow(2, $b - 1) - 1);
		$cols[] = array('table' => $r['tn'], 'column' => $r['cn'], 'engine' => isset($r['engine']) ? $r['engine'] : '', 'max' => $max);
	}
	return $cols;
};

$lus_count_ref = function ($cols, $value, $skip_user_uid) use ($lus_table) {
	$total = 0; $tables = array();
	foreach ($cols as $c) {
		if ($skip_user_uid && $c['table'] === $lus_table && $c['column'] === 'uid') continue;
		$r = db_sql_find_one_prepared(
			"SELECT COUNT(*) AS n FROM `{$c['table']}` WHERE `{$c['column']}` = ?",
			array($value)
		);
		if ($r === FALSE || $r === null) return null;
		$n = intval($r['n']);
		if ($n > 0) { $total += $n; $tables[$c['table']] = true; }
	}
	return array($total, count($tables));
};

// 逐列计数（键为 表.列），供列容量与非 InnoDB 的精确判断；失败返回 null。
$lus_count_map = function ($cols, $value, $skip_user_uid) use ($lus_table) {
	$map = array();
	foreach ($cols as $c) {
		if ($skip_user_uid && $c['table'] === $lus_table && $c['column'] === 'uid') continue;
		$r = db_sql_find_one_prepared(
			"SELECT COUNT(*) AS n FROM `{$c['table']}` WHERE `{$c['column']}` = ?",
			array($value)
		);
		if ($r === FALSE || $r === null) return null;
		$map[$c['table'] . '.' . $c['column']] = intval($r['n']);
	}
	return $map;
};

// 头像目录：后台 cwd 在 admin/ 下，相对 upload_path（默认 ./upload/）会落到
// admin/upload/ 与前台对不上，必须以 APP_PATH 锚定站点根。
$lus_upload_base = function () use ($conf) {
	$base = isset($conf['upload_path']) && $conf['upload_path'] !== '' ? strval($conf['upload_path']) : './upload/';
	if (!preg_match('#^([a-zA-Z]:[\\\\/]|/)#', $base) && defined('APP_PATH')) {
		$base = APP_PATH . ltrim(preg_replace('#^\./#', '', $base), '/');
	}
	return rtrim($base, '/') . '/';
};

$lus_avatar_files = function ($for_uid) use ($lus_upload_base) {
	$base = $lus_upload_base();
	$dir = substr(sprintf('%09d', $for_uid), 0, 3);
	$out = array();
	foreach (array('jpg', 'png', 'webp') as $ext) {
		$path = $base . 'avatar/' . $dir . '/' . $for_uid . '.' . $ext;
		if (is_file($path)) $out[$ext] = $path;
	}
	return $out;
};

// 待审头像文件 {uid}_pending_{时间}_{随机}.jpg/png 同样以 UID 命名，一并迁移。
$lus_avatar_pending = function ($for_uid) use ($lus_upload_base) {
	$dir = substr(sprintf('%09d', $for_uid), 0, 3);
	$found = array();
	foreach (array('jpg', 'png') as $ext) {
		$hits = glob($lus_upload_base() . 'avatar/' . $dir . '/' . $for_uid . '_pending_*.' . $ext);
		if (is_array($hits)) $found = array_merge($found, $hits);
	}
	return $found;
};

// 校验修改请求，返回 array(user, old, new, cols, impact_rows, impact_tables) 或直接 message 报错。
$lus_validate_change = function () use ($lus_table, $lus_tablepre, $lus_uid_columns, $lus_count_ref, $lus_count_map, $lus_avatar_files, $lus_avatar_pending, $lus_uid_limit, $uid, $db) {
	$old_raw = trim(param('old_uid', ''));
	$new_raw = trim(param('new_uid', ''));
	if (!preg_match('/^[0-9]+$/', $old_raw) || !preg_match('/^[0-9]+$/', $new_raw)) {
		message(-1, lang('laity_uidstart_err_invalid'));
	}
	if (floatval($old_raw) > $lus_uid_limit()) {
		message(-1, lang('laity_uidstart_err_user_not_found'));
	}
	$old = intval(floatval($old_raw));
	$new_f = floatval($new_raw);
	if ($new_f > $lus_uid_limit()) {
		message(-1, lang('laity_uidstart_err_too_big', array('max' => number_format($lus_uid_limit(), 0, '.', ''))));
	}
	$new = intval($new_f);
	if ($old === 1 || $new === 1) message(-1, lang('laity_uidstart_err_admin_uid'));
	if ($old === intval($uid)) message(-1, lang('laity_uidstart_err_self'));
	if ($new < 2) message(-1, lang('laity_uidstart_err_invalid'));
	if ($new === $old) message(-1, lang('laity_uidstart_err_same'));
	$user = db_sql_find_one_prepared("SELECT uid, username, nickname, gid, avatar FROM `{$lus_table}` WHERE uid = ?", array($old));
	if (!$user) message(-1, lang('laity_uidstart_err_user_not_found'));
	if (intval($user['gid']) === 1) message(-1, lang('laity_uidstart_err_admin_uid'));
	$occupied = db_sql_find_one_prepared("SELECT uid, username FROM `{$lus_table}` WHERE uid = ?", array($new));
	if ($occupied) message(-1, lang('laity_uidstart_err_occupied', array('username' => $occupied['username'])));
	if ($lus_tablepre === '') message(-1, lang('laity_uidstart_err_no_prefix'));
	$cols = $lus_uid_columns();
	if ($cols === null || empty($cols)) message(-1, lang('laity_uidstart_err_change_failed'));
	$fk = db_sql_find_one_prepared(
		"SELECT COUNT(*) AS n FROM information_schema.KEY_COLUMN_USAGE"
		. " WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = 'uid'",
		array($lus_table)
	);
	if ($fk && intval($fk['n']) > 0) message(-1, lang('laity_uidstart_err_fk'));
	$orphan_map = $lus_count_map($cols, $new, true);
	$impact_map = $lus_count_map($cols, $old, true);
	if ($orphan_map === null || $impact_map === null) message(-1, lang('laity_uidstart_err_change_failed'));
	$orphan_n = array_sum($orphan_map);
	if ($orphan_n > 0) message(-1, lang('laity_uidstart_err_orphan', array('n' => $orphan_n)));
	foreach ($cols as $c) {
		$key = $c['table'] . '.' . $c['column'];
		$rows_here = (isset($impact_map[$key]) ? $impact_map[$key] : 0)
			+ (isset($orphan_map[$key]) ? $orphan_map[$key] : 0);
		// 非 InnoDB 只在确有行要迁移时拒绝，空表不挡路。
		if ($rows_here > 0 && strcasecmp((string)$c['engine'], 'InnoDB') !== 0) {
			message(-1, lang('laity_uidstart_err_non_innodb', array('table' => $c['table'])));
		}
		// 列容量装不下新 UID 时拒绝：sql_mode 为空时 UPDATE 会静默截断串号。
		if (isset($impact_map[$key]) && $impact_map[$key] > 0 && $new > $c['max']) {
			message(-1, lang('laity_uidstart_err_too_big', array('max' => number_format($c['max'], 0, '.', ''))));
		}
	}
	if (!empty($lus_avatar_files($new)) || !empty($lus_avatar_pending($new))) {
		message(-1, lang('laity_uidstart_err_avatar_dest'));
	}
	// 版块版主名单（逗号串）：新 UID 已在名单里说明是已删版主残留，拒绝防串版主；
	// 迁移后名单超过列长会被静默截断丢版主，同样拒绝。影响行数一并计入预览。
	$mod_rows = 0;
	$forum_table = $lus_tablepre . 'forum';
	$mod_col = db_sql_find_one_prepared(
		"SELECT CHARACTER_MAXIMUM_LENGTH AS ml FROM information_schema.COLUMNS"
		. " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'moduids'",
		array($forum_table)
	);
	if ($mod_col) {
		$mod_max = intval($mod_col['ml']);
		$forums = db_sql_find_prepared(
			"SELECT fid, moduids FROM `{$forum_table}` WHERE FIND_IN_SET(?, moduids) OR FIND_IN_SET(?, moduids)",
			array($old, $new)
		);
		if (!empty($db->errno)) message(-1, lang('laity_uidstart_err_change_failed'));
		foreach ((array)$forums as $f) {
			$ids = array();
			foreach (explode(',', (string)$f['moduids']) as $id) {
				$id = trim($id);
				if ($id === '') continue;
				if (intval($id) === $new) message(-1, lang('laity_uidstart_err_mod_orphan'));
				$ids[] = (intval($id) === $old) ? (string)$new : $id;
			}
			if ($mod_max > 0 && strlen(implode(',', array_unique($ids))) > $mod_max) {
				message(-1, lang('laity_uidstart_err_too_big', array('max' => $mod_max)));
			}
			$mod_rows++;
		}
	}
	$impact_rows = array_sum($impact_map) + $mod_rows;
	$impact_tables = array();
	foreach ($impact_map as $key => $n) {
		if ($n > 0) $impact_tables[substr($key, 0, strrpos($key, '.'))] = true;
	}
	if ($mod_rows > 0) $impact_tables[$forum_table] = true;
	return array($user, $old, $new, $cols, $impact_rows, count($impact_tables));
};

if ($method == 'POST' && param('op', '') === 'suggest') {
	CsrfService::check();
	$kw = trim(param('keyword', ''));
	$list = array();
	if ($kw !== '') {
		$esc = str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $kw);
		$like = '%' . $esc . '%';
		if (preg_match('/^[0-9]+$/', $kw)) {
			$rows = db_sql_find_prepared(
				"SELECT uid, username, nickname, gid, avatar FROM `{$lus_table}`"
				. " WHERE uid = ? OR username LIKE ? ESCAPE '\\\\' OR nickname LIKE ? ESCAPE '\\\\'"
				. " ORDER BY (uid = ?) DESC, uid ASC LIMIT 8",
				array(floatval($kw) > 4294967295 ? 0 : intval(floatval($kw)), $like, $like, floatval($kw) > 4294967295 ? 0 : intval(floatval($kw)))
			);
		} else {
			$rows = db_sql_find_prepared(
				"SELECT uid, username, nickname, gid, avatar FROM `{$lus_table}`"
				. " WHERE username LIKE ? ESCAPE '\\\\' OR nickname LIKE ? ESCAPE '\\\\'"
				. " ORDER BY uid ASC LIMIT 8",
				array($like, $like)
			);
		}
		foreach ((array)$rows as $r) {
			$avatar_url = '';
			if (function_exists('user_format')) {
				$tmp = $r;
				try { user_format($tmp); $avatar_url = isset($tmp['avatar_url']) ? $tmp['avatar_url'] : ''; } catch (Throwable $e) {}
			}
			$list[] = array(
				'uid' => intval($r['uid']),
				'username' => $r['username'],
				'nickname' => isset($r['nickname']) ? $r['nickname'] : '',
				'gid' => intval($r['gid']),
				'avatar_url' => $avatar_url,
				'disabled' => (intval($r['uid']) === 1 || intval($r['gid']) === 1 || intval($r['uid']) === intval($uid)) ? 1 : 0,
			);
		}
	}
	message(0, '', array('list' => $list));
}

if ($method == 'POST' && param('op', '') === 'preview_change') {
	CsrfService::check();
	list($lus_user, $lus_old, $lus_new, $lus_cols, $lus_rows, $lus_tables) = $lus_validate_change();
	message(0, '', array(
		'username' => $lus_user['username'],
		'old_uid' => $lus_old, 'new_uid' => $lus_new,
		'impact_rows' => $lus_rows, 'impact_tables' => $lus_tables,
	));
}

if ($method == 'POST' && param('op', '') === 'change_uid') {
	CsrfService::check();
	// 读写分离时 SELECT 走从库：事务内的 FOR UPDATE 与回读会跑到另一连接，
	// 锁不住也读不到未提交数据。执行期间把读连接指向主库，结束再恢复。
	$lus_saved_rlink = null;
	$lus_forced_master = false;
	if (isset($db->wlink) && isset($db->rlink) && $db->wlink && $db->rlink !== $db->wlink) {
		$lus_saved_rlink = $db->rlink;
		$db->rlink = $db->wlink;
		$lus_forced_master = true;
	}
	$lus_restore_link = function () use ($db, $lus_saved_rlink, $lus_forced_master) {
		if ($lus_forced_master) $db->rlink = $lus_saved_rlink;
	};
	list($lus_user, $lus_old, $lus_new, $lus_cols, $lus_rows_expect, $lus_tables_expect) = $lus_validate_change();
	$lus_confirm = ltrim(trim(param('confirm_new_uid', '')), '0');
	if ($lus_confirm === '') $lus_confirm = '0';
	if ($lus_confirm !== (string)$lus_new) {
		$lus_restore_link();
		message(-1, lang('laity_uidstart_err_invalid'));
	}
	$lus_username = $lus_user['username'];
	$lus_moved = 0;
	$lus_locked = false;
	$lus_was_locked = false;
	$lus_unlock = function () use (&$lus_locked) {
		if ($lus_locked) {
			try { db_exec('UNLOCK TABLES'); } catch (Throwable $e) {}
			try { db_exec('SET autocommit = 1'); } catch (Throwable $e) {}
			$lus_locked = false;
		}
	};
	$lus_fail = function () use ($lus_unlock, $lus_restore_link) {
		try { db_exec('ROLLBACK'); } catch (Throwable $e) {}
		$lus_unlock();
		$lus_restore_link();
		message(-1, lang('laity_uidstart_err_change_failed'));
	};
	// 先把自增值抬到旧/新 UID 之上再迁移：否则并发注册可能抢到新 UID 撞号，
	// 旧 UID 也可能被新注册复用（旧登录令牌还指向它）。ALTER 会隐式提交，
	// 必须在事务与锁表之前做；抬不上去就中止，不带病迁移。
	list($lus_max_before, $lus_next_before) = $lus_state();
	$lus_floor = max($lus_old, $lus_new);
	if ($lus_next_before <= $lus_floor) {
		$lus_alter = false;
		try { $lus_alter = db_exec("ALTER TABLE `{$lus_table}` AUTO_INCREMENT = " . ($lus_floor + 1)); } catch (Throwable $e) {}
		list($lus_max_before, $lus_next_before) = $lus_state();
		if ($lus_alter === FALSE || $lus_next_before <= $lus_floor) {
			$lus_restore_link();
			message(-1, lang('laity_uidstart_err_change_failed'));
		}
	}
	// 尝试锁住全部相关表，杜绝迁移窗口内并发写入旧 UID 产生孤儿引用；
	// 无 LOCK TABLES 权限时退回事务 + 提交后扫尾。
	// 锁表后不能再访问未锁的表，password_ver 与 session_data 的存在性先查好。
	$pv = db_sql_find_one_prepared(
		"SELECT COUNT(*) AS n FROM information_schema.COLUMNS"
		. " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'password_ver'",
		array($lus_table)
	);
	$lus_has_pwver = $pv && intval($pv['n']) > 0;
	$session_table = $lus_tablepre . 'session';
	$session_data_table = $lus_tablepre . 'session_data';
	$has_session = false;
	foreach ($lus_cols as $c) {
		if ($c['table'] === $session_table && $c['column'] === 'uid') $has_session = true;
	}
	$lus_has_session_data = false;
	if ($has_session) {
		$sd = db_sql_find_one_prepared(
			"SELECT COUNT(*) AS n FROM information_schema.TABLES"
			. " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND TABLE_TYPE = 'BASE TABLE'",
			array($session_data_table)
		);
		$lus_has_session_data = $sd && intval($sd['n']) > 0;
	}
	$lus_lock_tables = array();
	foreach ($lus_cols as $c) $lus_lock_tables[$c['table']] = true;
	$lus_lock_tables[$lus_tablepre . 'forum'] = true;
	if ($lus_has_session_data) $lus_lock_tables[$session_data_table] = true;
	$lus_lock_sql = 'LOCK TABLES ' . implode(', ', array_map(function ($t) { return '`' . $t . '` WRITE'; }, array_keys($lus_lock_tables)));
	// 正确组合是 SET autocommit=0 后 LOCK TABLES：START TRANSACTION 会释放表锁。
	try {
		if (db_exec('SET autocommit = 0') !== FALSE) {
			$lus_locked = db_exec($lus_lock_sql) !== FALSE;
		}
		if (!$lus_locked) db_exec('SET autocommit = 1');
	} catch (Throwable $e) {
		$lus_locked = false;
		try { db_exec('SET autocommit = 1'); } catch (Throwable $e2) {}
	}
	$lus_was_locked = $lus_locked;
	// password_ver 存在时一并 +1，吊销指向旧 UID 的登录令牌（核心改密同口径）。
	try {
		if (!$lus_locked && db_exec('START TRANSACTION') === FALSE) $lus_fail();
		// 事务内复查：锁住旧用户行，新 UID 仍须无人占用。
		$chk = db_sql_find_one_prepared("SELECT uid FROM `{$lus_table}` WHERE uid = ? FOR UPDATE", array($lus_old));
		if (!$chk) $lus_fail();
		$chk2 = db_sql_find_one_prepared("SELECT uid FROM `{$lus_table}` WHERE uid = ? FOR UPDATE", array($lus_new));
		if ($chk2) $lus_fail();
		foreach ($lus_cols as $c) {
			if ($c['table'] === $lus_table && $c['column'] === 'uid') continue;
			$n = db_exec_prepared(
				"UPDATE `{$c['table']}` SET `{$c['column']}` = ? WHERE `{$c['column']}` = ?",
				array($lus_new, $lus_old)
			);
			if ($n === FALSE) $lus_fail();
			$lus_moved += intval($n);
		}
		// 版块版主名单是逗号串，单独迁移；查询失败不能静默跳过。
		$forum_table = $lus_tablepre . 'forum';
		$forums = db_sql_find_prepared(
			"SELECT fid, moduids FROM `{$forum_table}` WHERE FIND_IN_SET(?, moduids)",
			array($lus_old)
		);
		if (!empty($db->errno)) $lus_fail();
		foreach ((array)$forums as $f) {
			$ids = array();
			foreach (explode(',', (string)$f['moduids']) as $id) {
				$id = trim($id);
				if ($id === '') continue;
				$ids[] = (intval($id) === $lus_old) ? (string)$lus_new : $id;
			}
			$n = db_exec_prepared(
				"UPDATE `{$forum_table}` SET moduids = ? WHERE fid = ?",
				array(implode(',', array_unique($ids)), intval($f['fid']))
			);
			if ($n === FALSE) $lus_fail();
			$lus_moved++;
		}
		// 先清 session_data（序列化数据里存着旧 UID），再删会话本身。
		if ($lus_has_session_data) {
			if (db_exec_prepared(
				"DELETE FROM `{$session_data_table}` WHERE sid IN (SELECT sid FROM `{$session_table}` WHERE uid = ?)",
				array($lus_new)
			) === FALSE) $lus_fail();
		}
		$lus_user_sql = "UPDATE `{$lus_table}` SET uid = ?"
			. ($lus_has_pwver ? ", password_ver = password_ver + 1" : "")
			. " WHERE uid = ?";
		$n = db_exec_prepared($lus_user_sql, array($lus_new, $lus_old));
		if ($n === FALSE || intval($n) !== 1) $lus_fail();
		// 吊销该用户全部登录会话与 API 令牌，改后必须重新登录。
		foreach (array('session', 'api_token') as $suffix) {
			$tt = $lus_tablepre . $suffix;
			foreach ($lus_cols as $c) {
				if ($c['table'] === $tt && $c['column'] === 'uid') {
					if (db_exec_prepared("DELETE FROM `{$tt}` WHERE uid = ?", array($lus_new)) === FALSE) $lus_fail();
					break;
				}
			}
		}
		// 事务内回读：旧 UID 不应再有任何引用。
		foreach ($lus_cols as $c) {
			$r = db_sql_find_one_prepared(
				"SELECT COUNT(*) AS n FROM `{$c['table']}` WHERE `{$c['column']}` = ?",
				array($lus_old)
			);
			if ($r === FALSE || $r === null || intval($r['n']) > 0) $lus_fail();
		}
		if (db_exec('COMMIT') === FALSE) $lus_fail();
	} catch (Throwable $e) {
		if (function_exists('xn_log')) xn_log('laity_uidstart change uid: ' . $e->getMessage(), 'plugin_error');
		$lus_fail();
	}
	$lus_unlock();
	// 未能锁表时扫尾：迁移窗口内并发写入的旧 UID 引用再迁一遍（最多三轮）。
	$lus_sweep_warn = '';
	if (!$lus_was_locked) {
		for ($lus_round = 0; $lus_round < 3; $lus_round++) {
			$lus_left = $lus_count_ref($lus_cols, $lus_old, false);
			$lus_mod_left = db_sql_find_prepared(
				"SELECT fid, moduids FROM `{$lus_tablepre}forum` WHERE FIND_IN_SET(?, moduids)",
				array($lus_old)
			);
			if (($lus_left === null || $lus_left[0] === 0) && empty($lus_mod_left)) break;
			try {
				if (db_exec('START TRANSACTION') === FALSE) break;
				foreach ($lus_cols as $c) {
					if ($c['table'] === $lus_table && $c['column'] === 'uid') continue;
					$n = db_exec_prepared(
						"UPDATE `{$c['table']}` SET `{$c['column']}` = ? WHERE `{$c['column']}` = ?",
						array($lus_new, $lus_old)
					);
					if ($n === FALSE) {
						if (function_exists('xn_log')) xn_log('laity_uidstart sweep failed: ' . $c['table'] . '.' . $c['column'], 'plugin_error');
						$lus_sweep_warn = lang('laity_uidstart_ok_sweep_warn');
					} else {
						$lus_moved += intval($n);
					}
				}
				foreach ((array)$lus_mod_left as $f) {
					$ids = array();
					foreach (explode(',', (string)$f['moduids']) as $id) {
						$id = trim($id);
						if ($id === '') continue;
						$ids[] = (intval($id) === $lus_old) ? (string)$lus_new : $id;
					}
					db_exec_prepared(
						"UPDATE `{$lus_tablepre}forum` SET moduids = ? WHERE fid = ?",
						array(implode(',', array_unique($ids)), intval($f['fid']))
					);
				}
				if ($lus_has_session_data) {
					db_exec_prepared(
						"DELETE FROM `{$session_data_table}` WHERE sid IN (SELECT sid FROM `{$session_table}` WHERE uid = ?)",
						array($lus_new)
					);
				}
				foreach (array('session', 'api_token') as $suffix) {
					$tt = $lus_tablepre . $suffix;
					foreach ($lus_cols as $c) {
						if ($c['table'] === $tt && $c['column'] === 'uid') {
							db_exec_prepared("DELETE FROM `{$tt}` WHERE uid = ?", array($lus_new));
							break;
						}
					}
				}
				db_exec('COMMIT');
			} catch (Throwable $e) {
				try { db_exec('ROLLBACK'); } catch (Throwable $e2) {}
				$lus_sweep_warn = lang('laity_uidstart_ok_sweep_warn');
				break;
			}
		}
		$lus_left = $lus_count_ref($lus_cols, $lus_old, false);
		if ($lus_left !== null && $lus_left[0] > 0) $lus_sweep_warn = lang('laity_uidstart_ok_sweep_warn');
	}
	$lus_restore_link();
	// 头像文件跟随迁移（文件不在事务内，失败只警告不回滚数据）。
	$lus_avatar_warn = '';
	$lus_move_file = function ($path, $dest) {
		try {
			$dest_dir = dirname($dest);
			if (!is_dir($dest_dir)) @mkdir($dest_dir, 0777, true);
			if (@rename($path, $dest)) return true;
			if (@copy($path, $dest)) { @unlink($path); return true; }
		} catch (Throwable $e) {}
		return false;
	};
	$lus_new_dir = substr(sprintf('%09d', $lus_new), 0, 3);
	// 两轮：第二轮收迁移窗口内刚上传的旧 UID 头像。
	for ($lus_avatar_round = 0; $lus_avatar_round < 2; $lus_avatar_round++) {
		foreach ($lus_avatar_files($lus_old) as $ext => $path) {
			$dest = $lus_upload_base() . 'avatar/' . $lus_new_dir . '/' . $lus_new . '.' . $ext;
			if (!$lus_move_file($path, $dest)) $lus_avatar_warn = lang('laity_uidstart_ok_avatar_warn');
		}
		foreach ($lus_avatar_pending($lus_old) as $path) {
			$dest_name = preg_replace('/^' . $lus_old . '_pending_/', $lus_new . '_pending_', basename($path));
			$dest = $lus_upload_base() . 'avatar/' . $lus_new_dir . '/' . $dest_name;
			if (!$lus_move_file($path, $dest)) $lus_avatar_warn = lang('laity_uidstart_ok_avatar_warn');
		}
	}
	if (function_exists('cache_delete')) {
		try {
			cache_delete('user-' . $lus_old);
			cache_delete('user-' . $lus_new);
			cache_delete('forumlist');
			cache_delete('core_forum_tree');
		} catch (Throwable $e) {}
	}
	list($lus_max_after, $lus_next_after) = $lus_state();
	try {
		$s = setting_get('laity_uidstart');
		if (!is_array($s)) $s = array();
		$s['last_change'] = array('username' => $lus_username, 'old' => $lus_old, 'new' => $lus_new, 'time' => time());
		setting_set('laity_uidstart', $s);
	} catch (Throwable $e) {}
	try {
		if (function_exists('admin_log_create')) {
			admin_log_create('laity_uidstart_change', 'plugin', 'laity_uidstart',
				'管理员（UID ' . intval($uid) . '）把用户 ' . $lus_username . ' 的 UID 从 ' . $lus_old
				. ' 修改为 ' . $lus_new . '，迁移 ' . $lus_moved . ' 行引用数据，'
				. '已吊销该用户登录会话与 API 令牌，该用户需重新登录');
		}
	} catch (Throwable $e) {}
	try {
		if (function_exists('notify_create')) {
			notify_create($lus_new, 0, 'system', 0, 0,
				lang('laity_uidstart_notify_change', array('old' => $lus_old, 'new' => $lus_new)));
		}
	} catch (Throwable $e) {}
	message(0, lang('laity_uidstart_ok_change', array(
		'username' => $lus_username, 'old' => $lus_old, 'new' => $lus_new, 'rows' => $lus_moved,
	)) . $lus_avatar_warn . $lus_sweep_warn, array('max_uid' => $lus_max_after, 'next_uid' => $lus_next_after));
}

if ($method == 'POST') {
	CsrfService::check();
	list($lus_max_uid, $lus_next_uid) = $lus_state();
	$lus_raw = trim(param('target_uid', ''));
	$lus_extra = array('max_uid' => $lus_max_uid, 'next_uid' => $lus_next_uid);
	if (!preg_match('/^[0-9]+$/', $lus_raw)) {
		message(-1, lang('laity_uidstart_err_invalid'), $lus_extra);
	}
	// 用浮点比较避免超大数字 intval 溢出；校验通过后再转整数。
	$lus_target_f = floatval($lus_raw);
	$lus_limit = $lus_uid_limit();
	if ($lus_target_f > $lus_limit) {
		message(-1, lang('laity_uidstart_err_too_big', array('max' => number_format($lus_limit, 0, '.', ''))), $lus_extra);
	}
	$lus_target = intval($lus_target_f);
	if ($lus_target <= $lus_max_uid) {
		message(-1, lang('laity_uidstart_err_too_small', array(
			'max' => $lus_max_uid, 'min' => $lus_max_uid + 1,
		)), $lus_extra);
	}
	// 核心 db_exec() 失败返回 FALSE、不抛异常，ALTER 成功返回 0，
	// 必须严格判 === FALSE，判真值会把成功的 0 当失败。
	try {
		$lus_alter_result = db_exec("ALTER TABLE `{$lus_table}` AUTO_INCREMENT = " . $lus_target);
	} catch (Throwable $e) {
		if (function_exists('xn_log')) xn_log('laity_uidstart alter: ' . $e->getMessage(), 'plugin_error');
		message(-1, lang('laity_uidstart_err_failed'), $lus_extra);
	}
	if ($lus_alter_result === FALSE) {
		if (function_exists('xn_log')) xn_log('laity_uidstart alter failed: db_exec returned FALSE', 'plugin_error');
		message(-1, lang('laity_uidstart_err_alter_failed'), $lus_extra);
	}
	list($lus_max_after, $lus_next_after) = $lus_state();
	$lus_extra = array('max_uid' => $lus_max_after, 'next_uid' => $lus_next_after);
	// 回读验证：实际下一个 UID 小于目标说明修改没生效，按失败报错；
	// 大于目标是并发注册的正常情况，仍走下面的「已应用，实际为 X」。
	if ($lus_next_after < $lus_target) {
		if (function_exists('xn_log')) xn_log('laity_uidstart alter verify failed: target ' . $lus_target . ', actual next ' . $lus_next_after, 'plugin_error');
		message(-1, lang('laity_uidstart_err_alter_failed'), $lus_extra);
	}
	// 验证通过后才写「上次应用」设置和审计日志，失败不留已设置记录。
	try {
		$s = setting_get('laity_uidstart'); if (!is_array($s)) $s = array(); $s['last_target'] = $lus_target; $s['last_time'] = time(); setting_set('laity_uidstart', $s);
	} catch (Throwable $e) {}
	try {
		if (function_exists('admin_log_create')) {
			admin_log_create('laity_uidstart_apply', 'plugin', 'laity_uidstart',
				'管理员（UID ' . intval($uid) . '）把下一个注册用户的 UID 设置为 ' . $lus_target
				. '（应用前最大 UID ' . $lus_max_uid . '、下一个 UID ' . $lus_next_uid
				. '，应用后下一个 UID ' . $lus_next_after . '），后续注册从该号依次递增');
		}
	} catch (Throwable $e) {}
	if ($lus_next_after === $lus_target) {
		message(0, lang('laity_uidstart_ok', array('n' => $lus_target)), $lus_extra);
	} else {
		message(0, lang('laity_uidstart_ok_actual', array('n' => $lus_next_after)), $lus_extra);
	}
}

list($lus_max_uid, $lus_next_uid) = $lus_state();
$lus_setting = setting_get('laity_uidstart');
$lus_last_target = is_array($lus_setting) ? intval(isset($lus_setting['last_target']) ? $lus_setting['last_target'] : 0) : 0;
$lus_last_time = is_array($lus_setting) ? intval(isset($lus_setting['last_time']) ? $lus_setting['last_time'] : 0) : 0;
$lus_last_change = (is_array($lus_setting) && isset($lus_setting['last_change']) && is_array($lus_setting['last_change'])) ? $lus_setting['last_change'] : array();
$lus_default_target = $lus_max_uid < 1001 ? 1001 : $lus_next_uid;
$lus_csrf_token = class_exists('CsrfService') ? CsrfService::generate() : '';
include _include(APP_PATH . 'plugin/laity_uidstart/setting.htm');
