<?php
!defined('DEBUG') AND exit('Access Denied.');
$gid != 1 AND message(-1, lang('user_group_insufficient_privilege'));
$wv_tab = param('tab', 'settings');
if (!in_array($wv_tab, array('settings','users','logs'), true)) $wv_tab = 'settings';
$wv_is_setting = (param(0, '') === 'plugin');
$wv_admin_base = $wv_is_setting ? 'plugin-setting-wiki_vip' : 'wiki_vip_admin';
$wv_admin_url = function ($tab, $extra = array()) use ($wv_admin_base) {
	// 绝对后台地址（admin_url 强制 ? 格式、不受前台伪静态影响），
	// 搜索/分页/表单 action 在两种入口与伪静态开关下都指向同一后台路由
	if (function_exists('admin_url')) {
		return admin_url($wv_admin_base, array_merge(array('tab' => $tab), $extra));
	}
	return url($wv_admin_base, array_merge(array('tab' => $tab), $extra));
};
$wv_set = WikiVipService::settings();
global $grouplist;
$wv_only_plugin_on = WikiVipService::viponlyPluginEnabled();
$wv_only_flagged = WikiVipService::viponlyFlaggedCount();

$wv_search_post = false;
if ($method == 'POST') {
	CsrfService::check();
	$op = param('op', '');
	if ($op === 'suggest') {
		// 输入即弹候选：管理员（上方 gid 校验）+ CSRF（上方 check），只查必要字段
		$wv_kw = trim(param('keyword', '', false));
		$wv_list = array();
		if ($wv_kw !== '') {
			try {
				global $db;
				$wv_pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
				$wv_like = '%' . str_replace(array('\\','%','_'), array('\\\\','\\%','\\_'), $wv_kw) . '%';
				$wv_conds = "(u.`username` LIKE ? OR u.`nickname` LIKE ?";
				$wv_params = array($wv_like, $wv_like);
				$wv_order = "COALESCE(v.`end`,0) DESC, u.`uid` ASC";
				if (ctype_digit($wv_kw)) {
					$wv_conds .= " OR u.`uid`=? OR CAST(u.`uid` AS CHAR) LIKE ?";
					$wv_params[] = intval($wv_kw);
					$wv_params[] = $wv_kw . '%';
					$wv_order = "(u.`uid`=?) DESC, " . $wv_order;
				}
				$wv_conds .= ")";
				$wv_rows_s = db_sql_find_prepared(
					"SELECT u.`uid`, u.`username`, u.`nickname`, u.`avatar`, u.`gid`,"
					." COALESCE(v.`grow`,0) AS `grow`, COALESCE(v.`end`,0) AS `end`"
					." FROM `{$wv_pre}user` u LEFT JOIN `{$wv_pre}user_vip` v ON v.`uid`=u.`uid`"
					." WHERE {$wv_conds} ORDER BY {$wv_order} LIMIT 8",
					ctype_digit($wv_kw) ? array_merge($wv_params, array(intval($wv_kw))) : $wv_params);
				foreach ((array)$wv_rows_s as $wv_r) {
					$wv_u = array('uid'=>intval($wv_r['uid']), 'username'=>$wv_r['username'],
						'nickname'=>isset($wv_r['nickname']) ? $wv_r['nickname'] : '',
						'avatar'=>intval($wv_r['avatar']), 'gid'=>intval($wv_r['gid']),
						'create_ip'=>0, 'login_ip'=>0, 'create_date'=>0, 'login_date'=>0);
					if (function_exists('user_format')) { try { user_format($wv_u); } catch (Throwable $e) {} }
					$wv_on_s = intval($wv_r['end']) > time();
					$wv_list[] = array(
						'uid' => intval($wv_r['uid']),
						'username' => $wv_r['username'],
						'nickname' => isset($wv_r['nickname']) ? $wv_r['nickname'] : '',
						'avatar_url' => isset($wv_u['avatar_url']) ? $wv_u['avatar_url'] : '',
						'vip_on' => $wv_on_s ? 1 : 0,
						'level' => WikiVipService::levelForGrow(intval($wv_r['grow']), $wv_set),
					);
				}
			} catch (Throwable $e) { $wv_list = array(); }
		}
		message(0, '', array('list' => $wv_list));
	} elseif ($op === 'search') {
		// 无 JS 兜底：POST 保留 action 查询串里的后台路由（GET 表单会冲掉路由致 404），直接渲染用户 tab
		$wv_search_post = true;
		$wv_tab = 'users';
	} else {
	$r = array('ok'=>false,'message'=>lang('wiki_vip_unknown_op'));
	if ($op === 'save_settings') {
		$data = array();
		$data['enabled'] = empty(param('enabled', '')) ? 0 : 1;
		$data['badge_enabled'] = empty(param('badge_enabled', '')) ? 0 : 1;
		$data['remind_enabled'] = empty(param('remind_enabled', '')) ? 0 : 1;
		$data['grant_notify'] = empty(param('grant_notify', '')) ? 0 : 1;
		$data['viponly_enabled'] = empty(param('viponly_enabled', '')) ? 0 : 1;
		$wv_only_gids = array();
		foreach ((array)param('viponly_allow_gids', array()) as $wv_only_g) {
			$wv_only_g = intval($wv_only_g);
			if ($wv_only_g > 0) $wv_only_gids[$wv_only_g] = $wv_only_g;
		}
		$data['viponly_allow_gids'] = array_values($wv_only_gids);
		$data['remind_days'] = max(0, min(90, intval(param('remind_days', 3))));
		$ft = intval(param('fee_type', 2));
		$data['fee_type'] = in_array($ft, array(1,2,3), true) ? $ft : 2;
		foreach (array('month_fee','month_grow','month_gift','season_fee','season_grow','season_gift',
			'half_year_fee','half_year_grow','half_year_gift','year_fee','year_grow','year_gift',
			'grow_per_day','decrease_per_day',
			'level2','level3','level4','level5','level6') as $k) {
			$data[$k] = max(0, min(100000000, intval(param($k, 0))));
		}
		foreach (array('month_gift','season_gift','half_year_gift','year_gift') as $k) {
			$data[$k] = min(3650, $data[$k]);
		}
		// 等级阈值必须为正且严格递增，否则等级/进度推导会自相矛盾
		$wv_levels_ok = $data['level2'] > 0;
		for ($wv_i = 3; $wv_i <= 6; $wv_i++) {
			if ($data['level'.$wv_i] <= $data['level'.($wv_i - 1)]) $wv_levels_ok = false;
		}
		if (!$wv_levels_ok) {
			$r = array('ok'=>false,'message'=>lang('wiki_vip_level_order'));
		} elseif (WikiVipService::saveSettings($data) === false) {
			$r = array('ok'=>false,'message'=>lang('wiki_vip_save_fail'));
		} else {
			WikiVipService::log($uid, lang('wiki_vip_log_settings'));
			$r = array('ok'=>true,'message'=>lang('wiki_vip_saved'));
		}
	} elseif ($op === 'order_fix') {
		$wv_fix = param('fix_action', '');
		$ok = WikiVipService::reconcileOrder(param('idem', '', false), $wv_fix, $conf);
		$r = array('ok'=>$ok,'message'=>lang($ok ? 'wiki_vip_order_fix_ok' : 'wiki_vip_order_fix_fail'));
	} elseif ($op === 'admin_set' || $op === 'cancel_vip') {
		$tuid = intval(param('uid', 0));
		$tu = $tuid ? db_find_one('user', array('uid'=>$tuid)) : null;
		if (!$tu) $r = array('ok'=>false,'message'=>lang('wiki_vip_user_not_found'));
		elseif ($op === 'cancel_vip') {
			$new = WikiVipService::cancelVip($tuid);
			if (!$new) {
				$r = array('ok'=>false,'message'=>lang('wiki_vip_save_fail'));
			} else {
				WikiVipService::log($uid, str_replace('{name}', $tu['username'],
					lang('wiki_vip_log_cancel')));
				WikiVipService::notifyUser($tuid, lang('wiki_vip_notify_cancel'));
				$r = array('ok'=>true,'message'=>lang('wiki_vip_cancel_ok'));
			}
		} else {
			$row = WikiVipService::read($tuid);
			$grant = max(-36500, min(36500, intval(param('grant_days', 0))));
			// 到期日期只在管理员改动时生效（与原值比对），只改成长值绝不清空会员
			$wv_end_date = trim(param('end_date', '', false));
			$wv_orig_date = trim(param('orig_end_date', '', false));
			$end = $row ? intval($row['end']) : 0;
			if ($wv_end_date !== $wv_orig_date) {
				$end = $wv_end_date === '' ? 0 : strtotime($wv_end_date . ' 23:59:59');
				if ($end === false) $end = $row ? intval($row['end']) : 0;
			}
			if ($grant !== 0) {
				$base = $end > time() ? $end : time();
				$end = max(0, $base + $grant * 86400);
			}
			// 成长值未改动时用当前行值，避免旧页面把新成长回滚
			$wv_grow = intval(param('grow', 0));
			if ($row && $wv_grow === intval(param('orig_grow', -1))) $wv_grow = intval($row['grow']);
			$new = WikiVipService::adminEdit($tuid, $wv_grow, $end,
				intval(param('level', 0)));
			if (!$new) {
				$r = array('ok'=>false,'message'=>lang('wiki_vip_save_fail'));
			} else {
				WikiVipService::log($uid, str_replace(
					array('{name}','{grow}','{date}'),
					array($tu['username'], $new['grow'], $new['end'] ? date('Y-m-d', $new['end']) : '-'),
					lang('wiki_vip_log_admin_set')));
				if ($grant > 0) {
					WikiVipService::notifyUser($tuid, str_replace(
						array('{days}','{date}'),
						array($grant, date('Y-m-d', intval($new['end']))),
						lang('wiki_vip_notify_grant')));
				}
				$r = array('ok'=>true,'message'=>lang('wiki_vip_admin_set_ok'));
			}
		}
	}
	message(!empty($r['ok']) ? 0 : -1, $r['message']);
	}
}

// 关键词取原始值（模板输出时转义），否则含 &/引号的用户名搜不到且回显双重转义
$wv_keyword = trim(param('keyword', '', false));
$wv_page = max(1, intval(param('page', 1)));
$wv_pagesize = 20;
$wv_rows = array(); $wv_total = 0; $wv_pagination = '';
$wv_status = param('status', 'all');
if (!in_array($wv_status, array('all','on','off','soon'), true)) $wv_status = 'all';
$wv_stats = array('total'=>0,'active'=>0,'soon'=>0);
if ($wv_tab === 'users') {
	$wv_stats = WikiVipService::stats();
	try {
		global $db;
		$wv_pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		$wv_conds = array(); $wv_params = array();
		if ($wv_keyword !== '') {
			$wv_like = '%' . str_replace(array('\\','%','_'), array('\\\\','\\%','\\_'), $wv_keyword) . '%';
			$wv_kw = "(u.`username` LIKE ? OR u.`nickname` LIKE ?";
			$wv_params[] = $wv_like; $wv_params[] = $wv_like;
			if (ctype_digit($wv_keyword)) {
				$wv_kw .= " OR u.`uid`=?";
				$wv_params[] = intval($wv_keyword);
			}
			$wv_conds[] = $wv_kw . ")";
		} else {
			// 无关键词只列有会员记录的用户，不把全站用户都列出来
			$wv_conds[] = "v.`uid` IS NOT NULL";
		}
		if ($wv_status === 'on') {
			$wv_conds[] = "v.`end`>?"; $wv_params[] = time();
		} elseif ($wv_status === 'off') {
			$wv_conds[] = "v.`uid` IS NOT NULL AND v.`end`<=?"; $wv_params[] = time();
		} elseif ($wv_status === 'soon') {
			$wv_conds[] = "v.`end`>? AND v.`end`<=?";
			$wv_params[] = time(); $wv_params[] = time() + 7 * 86400;
		}
		$wv_where = implode(' AND ', $wv_conds);
		$wv_count = db_sql_find_one_prepared(
			"SELECT COUNT(*) AS c FROM `{$wv_pre}user` u"
			." LEFT JOIN `{$wv_pre}user_vip` v ON v.`uid`=u.`uid` WHERE {$wv_where}",
			$wv_params);
		$wv_total = $wv_count ? intval($wv_count['c']) : 0;
		$wv_offset = ($wv_page - 1) * $wv_pagesize;
		$wv_rows = db_sql_find_prepared(
			"SELECT u.`uid`, u.`username`, u.`gid`, COALESCE(v.`grow`,0) AS `grow`,"
			." COALESCE(v.`end`,0) AS `end`, COALESCE(v.`level`,1) AS `level`,"
			." (v.`uid` IS NOT NULL) AS `has_vip`"
			." FROM `{$wv_pre}user` u LEFT JOIN `{$wv_pre}user_vip` v ON v.`uid`=u.`uid`"
			." WHERE {$wv_where} ORDER BY {$wv_order}"
			." LIMIT {$wv_offset},{$wv_pagesize}",
			$wv_row_params);
		if (!is_array($wv_rows)) $wv_rows = array();
		$wv_extra = array('tab'=>'users');
		if ($wv_keyword !== '') $wv_extra['keyword'] = $wv_keyword;
		if ($wv_status !== 'all') $wv_extra['status'] = $wv_status;
		$wv_pagination = $wv_total > $wv_pagesize
			? pagination($wv_admin_url('users', array_diff_key($wv_extra, array('tab'=>1)))
				. '&page={page}', $wv_total, $wv_page, $wv_pagesize) : '';
		foreach ($wv_rows as $wv_i => $wv_r) {
			$wv_rows[$wv_i]['level'] = WikiVipService::levelForGrow(intval($wv_r['grow']), $wv_set);
		}
	} catch (Throwable $e) { $wv_rows = array(); $wv_total = 0; }
} elseif ($wv_tab === 'logs') {
	// 记录统一列表：购买订单（金额/天数/状态）+ 后台操作日志，类型筛选无刷新
	$wv_rtype = param('rtype', 'all');
	if (!in_array($wv_rtype, array('all','buy','admin'), true)) $wv_rtype = 'all';
	WikiVipService::ensureSchema();
	try {
		global $db;
		$wv_pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		$wv_order_sql = "SELECT o.`create_date`, 'buy' AS `kind`, o.`uid`, o.`idem`,"
			." COALESCE(u.`username`,'') AS `username`, '' AS `detail`, o.`fee`, o.`fee_type`,"
			." o.`days`, COALESCE(o.`gift_days`,0) AS `gift_days`, o.`grow`, o.`status`,"
			." o.`type` AS `pkg`, o.`num`, o.`end_after`"
			." FROM `{$wv_pre}wiki_vip_orders` o"
			." LEFT JOIN `{$wv_pre}user` u ON u.`uid`=o.`uid`";
		$wv_log_sql = "SELECT l.`create_date`, 'admin' AS `kind`, l.`actor_uid` AS `uid`, '' AS `idem`,"
			." COALESCE(u.`username`,'') AS `username`, l.`detail`, 0 AS `fee`, 0 AS `fee_type`,"
			." 0 AS `days`, 0 AS `gift_days`, 0 AS `grow`, -1 AS `status`,"
			." '' AS `pkg`, 0 AS `num`, 0 AS `end_after`"
			." FROM `{$wv_pre}wiki_vip_logs` l"
			." LEFT JOIN `{$wv_pre}user` u ON u.`uid`=l.`actor_uid`"
			." WHERE COALESCE(l.`kind`,'admin')<>'buy'";
		$wv_union = $wv_rtype === 'buy' ? $wv_order_sql
			: ($wv_rtype === 'admin' ? $wv_log_sql
			: $wv_order_sql . ' UNION ALL ' . $wv_log_sql);
		$wv_count = db_sql_find_one_prepared(
			"SELECT COUNT(*) AS c FROM ({$wv_union}) t", array());
		$wv_total = $wv_count ? intval($wv_count['c']) : 0;
		$wv_offset = ($wv_page - 1) * $wv_pagesize;
		// 纯数字：精确 UID 排最前，其次用户名/昵称含该数字的模糊匹配
		$wv_order = "COALESCE(v.`end`,0) DESC, u.`uid` ASC";
		$wv_row_params = $wv_params;
		if ($wv_keyword !== '' && ctype_digit($wv_keyword)) {
			$wv_order = "(u.`uid`=?) DESC, " . $wv_order;
			$wv_row_params[] = intval($wv_keyword);
		}
		$wv_rows = db_sql_find_prepared(
			"SELECT * FROM ({$wv_union}) t ORDER BY `create_date` DESC"
			." LIMIT {$wv_offset},{$wv_pagesize}", array());
		if (!is_array($wv_rows)) $wv_rows = array();
		if ($wv_total === 0) {
			// 老表缺新列导致联合查询静默为空时，回退旧日志列表，不显示空白
			$wv_old_total = db_count('wiki_vip_logs', array());
			if ($wv_old_total) {
				$wv_total = intval($wv_old_total);
				$wv_old = db_find('wiki_vip_logs', array(), array('id'=>-1), $wv_page, $wv_pagesize);
				foreach ((array)$wv_old as $wv_o) {
					$wv_rows[] = array('create_date'=>$wv_o['create_date'],'kind'=>'admin',
						'uid'=>$wv_o['actor_uid'],'username'=>'','detail'=>$wv_o['detail'],
						'fee'=>0,'fee_type'=>0,'days'=>0,'gift_days'=>0,'grow'=>0,
						'status'=>-1,'pkg'=>'','num'=>0,'end_after'=>0);
				}
			}
		}
		$wv_extra = array();
		if ($wv_rtype !== 'all') $wv_extra['rtype'] = $wv_rtype;
		$wv_pagination = $wv_total > $wv_pagesize
			? pagination($wv_admin_url('logs', $wv_extra) . '&page={page}',
				$wv_total, $wv_page, $wv_pagesize) : '';
	} catch (Throwable $e) { $wv_rows = array(); $wv_total = 0; }
}
$header['title'] = lang('wiki_vip_admin_title');
include _include(APP_PATH . 'plugin/wiki_vip/admin/view/htm/wiki_vip_admin.htm');
