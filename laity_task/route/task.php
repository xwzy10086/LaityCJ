<?php
!defined('DEBUG') AND exit('Access Denied.');
$header['title'] = lang('laity_task_title') . ' - ' . $conf['sitename'];
$laity_settings = TaskService::settings();
$laity_closed = empty($laity_settings['enabled']);
if ($laity_closed && $method == 'POST') message(-1, '任务中心已关闭');

if ($method == 'POST') {
	CsrfService::check();
	if (empty($uid)) message(-1, '请先登录');
	$op = param('op', '');
	if ($op === 'signin') $r = TaskService::signin($uid);
	elseif ($op === 'claim_task') $r = TaskService::claimTask($uid, param('task_id', 0));
	elseif ($op === 'claim_chest') $r = TaskService::claimChest($uid, param('chest_id', 0));
	elseif ($op === 'claim_all') $r = TaskService::claimAll($uid);
	else $r = array('ok'=>false,'message'=>'未知操作');
	$laity_state = TaskService::chestStates($uid);
	message(!empty($r['ok']) ? 0 : -1, $r['message'], array(
		'balance' => TaskService::balance($uid),
		'activity' => $laity_state['activity'],
		'activity_pct' => $laity_state['activity_pct'],
		'next_diff' => $laity_state['next_diff'],
		'next_threshold' => $laity_state['next_threshold'],
	));
}

$laity_tab = param('tab', 'daily');
if (!in_array($laity_tab, array('daily','weekly','achieve'), true)) $laity_tab = 'daily';
$laity_label = TaskService::creditsLabel();
if ($laity_closed) {
	$laity_tasks = array(); $laity_chest = array('activity'=>0,'chests'=>array(),'next_diff'=>0,'next_threshold'=>0,'max_threshold'=>0,'activity_pct'=>0);
	$laity_signed = false; $laity_balance = $uid ? TaskService::balance($uid) : 0;
	include _include(APP_PATH . 'plugin/laity_task/view/htm/task.htm');
	return;
}
$laity_tasks = TaskService::taskListForUser($uid, $laity_tab);
// tab 无刷新切换只返回任务列表片段：先返回，不再白查宝箱/签到/余额
if (!empty($_SERVER['HTTP_X_TASK_PARTIAL'])) {
	include _include(APP_PATH . 'plugin/laity_task/view/htm/task_list.inc.htm');
	return;
}
// 今日活跃始终计算并展示（与宝箱开关无关）；在每日 tab 时复用已查列表，少查一遍
$laity_chest = TaskService::chestStates($uid, $laity_tab === 'daily' ? $laity_tasks : null);
$laity_signed = TaskService::signedToday($uid);
$laity_balance = $uid ? TaskService::balance($uid) : 0;
include _include(APP_PATH . 'plugin/laity_task/view/htm/task.htm');
