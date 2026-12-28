<?php
!defined('DEBUG') AND exit('Access Denied.');
(!isset($gid) || $gid != 1) AND message(-1, lang('ax_notice_sx_no_perm'));
global $uid, $conf, $grouplist;
if (!class_exists('AxNoticeSxService', false)) include_once APP_PATH.'plugin/ax_notice_sx/model/AxNoticeSxService.php';

if (isset($method) && $method == 'POST') {
	if (class_exists('CsrfService')) CsrfService::check();
	if (param('action', '') == 'save') {
		$gids = array();
		foreach ((array)param('deduct_credit', array()) as $g) { $g = intval($g); if ($g > 0) $gids[$g] = $g; }
		$credit = param('credit', 'golds');
		if (!in_array($credit, array('credits','golds','rmbs'), true)) $credit = 'golds';
		$r = AxNoticeSxService::saveSettings(array(
			'enabled' => param('enabled', 0) ? 1 : 0,
			'exemptnew' => param('exemptnew', 0) ? 1 : 0,
			'credit' => $credit,
			'credit_number' => max(0, intval(param('credit_number', 0))),
			'deduct_credit' => array_values($gids),
			'free_times' => max(0, intval(param('free_times', 0))),
			'self_bubble_color' => param('self_bubble_color', '#0d6efd'),
			'other_bubble_color' => param('other_bubble_color', '#f1f3f5'),
			'enable_emoji' => param('enable_emoji', 0) ? 1 : 0,
			'enable_image' => param('enable_image', 0) ? 1 : 0,
			'image_max_mb' => max(1, min(20, intval(param('image_max_mb', 5)))),
			'enable_banned' => param('enable_banned', 0) ? 1 : 0,
			'banned_words' => (function_exists('mb_substr') ? mb_substr((string)param('banned_words', '', false), 0, 10000, 'UTF-8') : substr((string)param('banned_words', '', false), 0, 30000)),
		));
		if ($r === false || !is_array($r)
			|| intval($r['exemptnew']) !== (param('exemptnew', 0) ? 1 : 0)
			|| intval($r['free_times']) !== max(0, intval(param('free_times', 0)))
			|| intval($r['credit_number']) !== max(0, intval(param('credit_number', 0)))) {
			message(-1, lang('ax_notice_sx_save_fail'));
		}
		try { if (function_exists('admin_log_create')) admin_log_create('ax_notice_sx_save', 'plugin', 'ax_notice_sx', lang('ax_notice_sx_log_save')); } catch (Throwable $e) {}
		message(0, lang('ax_notice_sx_saved'));
	}
	message(-1, lang('ax_notice_sx_unknown'));
}
$ax_settings = AxNoticeSxService::settings();
$ax_csrf = class_exists('CsrfService') ? CsrfService::getToken() : '';
$ax_base = isset($conf['base_path']) ? $conf['base_path'] : '';
$ax_url = url('plugin-setting-ax_notice_sx');
include _include(APP_PATH.'plugin/ax_notice_sx/setting.htm');
