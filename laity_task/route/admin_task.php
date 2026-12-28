<?php
!defined('DEBUG') AND exit('Access Denied.');
$gid != 1 AND message(-1, lang('user_group_insufficient_privilege'));
$laity_admin_tab = param('tab', 'dashboard');
if (!in_array($laity_admin_tab, array('dashboard','tasks','chests','claims','logs','settings'), true)) $laity_admin_tab = 'dashboard';
$laity_is_setting = (param(0, '') === 'plugin');
$laity_admin_base = $laity_is_setting ? 'plugin-setting-laity_task' : 'laity_task_admin';
$laity_admin_url = function ($tab, $extra = array()) use ($laity_admin_base) {
	return url($laity_admin_base, array_merge(array('tab' => $tab), $extra));
};

if ($method == 'POST') {
	CsrfService::check();
	$op = param('op', '');
	$r = array('ok'=>false,'message'=>'未知操作');
	if ($op === 'save_settings') {
		$ct = param_word('credits_type', 16);
		TaskService::saveSettings(array(
			'enabled' => param('enabled', 0) ? 1 : 0,
			'chest_enabled' => param('chest_enabled', 0) ? 1 : 0,
			'credits_type' => in_array($ct, array('credits','golds','rmbs'), true) ? $ct : 'golds',
			'view_interval' => max(0, min(3600, intval(param('view_interval', 5)))),
			'discover_name' => trim(param('discover_name', '任务中心')) ?: '任务中心',
			'discover_icon' => trim(param('discover_icon', 'ti-list-check')),
			'discover_rank' => intval(param('discover_rank', 52)),
		));
		TaskService::log(0, $uid, 'admin_settings', '管理员保存任务中心设置');
		$r = array('ok'=>true,'message'=>'设置已保存，任务中心' . (param('enabled', 0) ? '已开启' : '已关闭'));
	} elseif ($op === 'save_task') {
		$id = intval(param('id', 0));
		$period = param_word('period', 16);
		$action = param_word('task_action', 16) ?: param_word('action', 16);
		if (!isset(TaskService::periods()[$period])) $period = 'daily';
		if (!isset(TaskService::actions()[$action])) $action = 'signin';
		$data = array(
			'title' => mb_substr(trim(param('title', '')), 0, 128) ?: '未命名任务',
			'descr' => mb_substr(trim(param('descr', '')), 0, 255),
			'period' => $period, 'action' => $action,
			'target' => max(1, min(1000000, intval(param('target', 1)))),
			'reward' => max(0, min(1000000, intval(param('reward', 0)))),
			'activity' => max(0, min(10000, intval(param('activity', 0)))),
			'icon' => trim(param('icon', 'ti-list-check')) ?: 'ti-list-check',
			'sort' => intval(param('sort', 0)),
			'enabled' => param('enabled', 0) ? 1 : 0,
		);
		if ($id > 0) { db_update('laity_task_defs', array('id'=>$id), $data); $r = array('ok'=>true,'message'=>'任务已保存'); }
		else { $data['create_date'] = time(); db_insert('laity_task_defs', $data); $r = array('ok'=>true,'message'=>'任务已新增'); }
		TaskService::log(0, $uid, 'admin_task', '管理员' . ($id ? '编辑' : '新增') . '任务「' . $data['title'] . '」');
	} elseif ($op === 'delete_task') {
		$id = intval(param('id', 0));
		$row = db_find_one('laity_task_defs', array('id'=>$id));
		if ($row) {
			db_delete('laity_task_defs', array('id'=>$id));
			db_delete('laity_task_progress', array('task_id'=>$id));
			TaskService::log(0, $uid, 'admin_task_delete', '管理员删除任务「' . $row['title'] . '」');
			$r = array('ok'=>true,'message'=>'任务已删除');
		} else $r = array('ok'=>false,'message'=>'任务不存在');

	} elseif ($op === 'toggle_task') {
		$id = intval(param('id', 0));
		$row = db_find_one('laity_task_defs', array('id'=>$id));
		if ($row) {
			$on = empty($row['enabled']) ? 1 : 0;
			db_update('laity_task_defs', array('id'=>$id), array('enabled'=>$on));
			TaskService::log(0, $uid, 'admin_task_toggle', '管理员' . ($on ? '启用' : '停用') . '任务「' . $row['title'] . '」');
			$r = array('ok'=>true,'message'=>$on ? '任务已启用' : '任务已停用');
		} else $r = array('ok'=>false,'message'=>'任务不存在');
	} elseif ($op === 'batch_tasks') {
		$mode = param_word('mode', 16);
		$ids = array_values(array_unique(array_filter(array_map('intval', explode(',', param('ids', ''))))));
		$ids = array_slice($ids, 0, 500);
		if (!$ids || !in_array($mode, array('enable','disable','delete'), true)) {
			$r = array('ok'=>false,'message'=>'请先勾选任务');
		} else {
			$n = 0;
			foreach ($ids as $id) {
				$row = db_find_one('laity_task_defs', array('id'=>$id));
				if (!$row) continue;
				if ($mode === 'delete') { db_delete('laity_task_defs', array('id'=>$id)); db_delete('laity_task_progress', array('task_id'=>$id)); }
				else db_update('laity_task_defs', array('id'=>$id), array('enabled'=> $mode === 'enable' ? 1 : 0));
				$n++;
			}
			$verb = $mode === 'delete' ? '批量删除' : ($mode === 'enable' ? '批量启用' : '批量停用');
			TaskService::log(0, $uid, 'admin_task_batch', '管理员' . $verb . ' ' . $n . ' 个任务');
			$r = array('ok'=>true,'message'=>'已' . $verb . ' ' . $n . ' 个任务');
		}
	} elseif ($op === 'save_chest') {
		$id = intval(param('id', 0));
		$data = array(
			'threshold' => max(1, min(100000, intval(param('threshold', 30)))),
			'reward' => max(0, min(1000000, intval(param('reward', 0)))),
			'sort' => intval(param('sort', 0)),
			'enabled' => param('enabled', 0) ? 1 : 0,
		);
		if ($id > 0) { db_update('laity_task_chests', array('id'=>$id), $data); $r = array('ok'=>true,'message'=>'宝箱已保存'); }
		else { db_insert('laity_task_chests', $data); $r = array('ok'=>true,'message'=>'宝箱已新增'); }
		TaskService::log(0, $uid, 'admin_chest', '管理员保存活跃宝箱（' . $data['threshold'] . ' 活跃）');
	} elseif ($op === 'delete_chest') {
		$id = intval(param('id', 0));
		db_delete('laity_task_chests', array('id'=>$id));
		TaskService::log(0, $uid, 'admin_chest_delete', '管理员删除活跃宝箱');
		$r = array('ok'=>true,'message'=>'宝箱已删除');
	} elseif ($op === 'retry_pending') {
		$r = TaskService::retryPending($uid);
	}
	if (!empty($r['ok']) && in_array($op, array('save_settings','save_task','delete_task','toggle_task','batch_tasks','save_chest','delete_chest'), true)) TaskService::clearDefsCache();
	message(!empty($r['ok']) ? 0 : -1, $r['message']);
}

// 只查当前 tab 需要的数据，切 tab 不再把统计/任务/宝箱/记录/日志全查一遍
$laity_settings = TaskService::settings();
$laity_stats = array('tasks'=>0,'claims_today'=>0,'paid_today'=>0,'pending'=>0,'signin_today'=>0);
$laity_all_tasks = array(); $laity_all_chests = array();
$laity_page = max(1, param('page', 1));
$laity_claims = array('list'=>array(),'total'=>0);
$laity_logs = array('list'=>array(),'total'=>0);
if ($laity_admin_tab === 'dashboard') $laity_stats = TaskService::stats();
elseif ($laity_admin_tab === 'tasks') $laity_all_tasks = TaskService::tasks(null, false);
elseif ($laity_admin_tab === 'chests') $laity_all_chests = TaskService::chests(false);
elseif ($laity_admin_tab === 'claims') $laity_claims = TaskService::claims($laity_page, 20, intval(param('uid_filter', 0)));
elseif ($laity_admin_tab === 'logs') $laity_logs = TaskService::logs($laity_page, 20);
$laity_label = TaskService::creditsLabel();
include _include(APP_PATH . 'plugin/laity_task/admin/view/htm/task_admin.htm');
