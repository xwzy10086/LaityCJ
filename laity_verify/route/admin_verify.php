<?php
!defined('DEBUG') AND exit('Access Denied.');
// 身份认证后台：setting.php 嵌入式与 laity_verify_admin 独立入口共用本文件
$gid != 1 && $gid != 2 AND message(-1, lang('user_group_insufficient_privilege'));

$laity_admin_tab = param('tab', 'dashboard');
if (!in_array($laity_admin_tab, array('dashboard', 'pending', 'users', 'types', 'settings', 'logs'), true)) {
	$laity_admin_tab = 'dashboard';
}
$laity_is_setting = (param(0, '') === 'plugin');
$laity_admin_base = $laity_is_setting ? 'plugin-setting-laity_verify' : 'laity_verify_admin';
$laity_admin_url = function ($tab, $extra = array()) use ($laity_admin_base) {
	return url($laity_admin_base, array_merge(array('tab' => $tab), $extra));
};

if ($method == 'POST') {
	CsrfService::check();
	$laity_op = param('op', '');
	$laity_result = array('ok' => false, 'message' => '未知操作');
	$laity_redirect = $laity_admin_tab;
	$laity_ajax_data = array();

	if ($laity_op === 'save_settings') {
		$laity_int_fields = array('enabled', 'min_register_days', 'min_posts', 'min_credits',
			'fee', 'refund_on_reject', 'reject_cooldown_days', 'valid_days',
			'expire_notify_days', 'proof_required', 'proof_max_mb',
			'badge_avatar', 'badge_username', 'show_title', 'directory_enabled',
			'discover_rank');
		$laity_new = array();
		foreach ($laity_int_fields as $laity_field) {
			$laity_new[$laity_field] = intval(param($laity_field, 0));
		}
		foreach (array('enabled', 'refund_on_reject', 'proof_required', 'badge_avatar',
			'badge_username', 'show_title', 'directory_enabled') as $laity_sw) {
			$laity_new[$laity_sw] = $laity_new[$laity_sw] ? 1 : 0;
		}
		foreach (array('min_register_days', 'min_posts', 'min_credits', 'fee',
			'reject_cooldown_days', 'valid_days', 'expire_notify_days') as $laity_nf) {
			$laity_new[$laity_nf] = max(0, min(1000000, $laity_new[$laity_nf]));
		}
		$laity_new['proof_max_mb'] = max(1, min(20, $laity_new['proof_max_mb']));
		$laity_new['fee_type'] = param_word('fee_type', 16);
		if (!in_array($laity_new['fee_type'], array('credits', 'golds', 'rmbs'), true)) {
			$laity_new['fee_type'] = 'golds';
		}
		$laity_new['discover_name'] = trim(param('discover_name', '身份认证'));
		if ($laity_new['discover_name'] === '') $laity_new['discover_name'] = '身份认证';
		$laity_new['discover_icon'] = VerifyService::normalizeIcon(param('discover_icon', 'ti-rosette-discount-check'));
		VerifyService::saveSettings($laity_new);
		VerifyService::log(0, $uid, 'admin_save_settings');
		$laity_result = array('ok' => true, 'message' => '设置已保存');
		$laity_saved = VerifyService::settings(true);
		$laity_values = array();
		foreach ($laity_int_fields as $laity_field) $laity_values[$laity_field] = intval($laity_saved[$laity_field]);
		$laity_values['fee_type'] = $laity_saved['fee_type'];
		$laity_values['discover_name'] = $laity_saved['discover_name'];
		$laity_values['discover_icon'] = $laity_saved['discover_icon'];
		$laity_ajax_data = array('values' => $laity_values, 'discover_icon' => $laity_saved['discover_icon']);
		$laity_redirect = 'settings';
	} elseif ($laity_op === 'approve') {
		$laity_result = VerifyService::approveApplication(param('app_id', 0), $uid);
		$laity_redirect = 'pending';
	} elseif ($laity_op === 'reject') {
		$laity_result = VerifyService::rejectApplication(param('app_id', 0), param('reject_reason', ''), $uid);
		$laity_redirect = 'pending';
	} elseif ($laity_op === 'grant') {
		$laity_result = VerifyService::adminGrant(param('target_uid', 0), param('type_id', 0),
			param('title', ''), param('intro', ''), param('valid_days', -1), $uid);
		$laity_redirect = 'users';
	} elseif ($laity_op === 'edit_cert') {
		$laity_result = VerifyService::adminEditCert(param('target_uid', 0), param('type_id', 0),
			param('title', ''), param('intro', ''), $uid);
		$laity_redirect = 'users';
	} elseif ($laity_op === 'extend') {
		$laity_result = VerifyService::adminExtend(param('target_uid', 0), param('days', 0), $uid);
		$laity_redirect = 'users';
	} elseif ($laity_op === 'revoke') {
		$laity_result = VerifyService::adminRevoke(param('target_uid', 0), param('revoke_reason', ''), $uid);
		$laity_redirect = 'users';
	} elseif ($laity_op === 'save_type') {
		$laity_result = VerifyService::saveType(param('type_id', 0), param('name', ''),
			param('icon', ''), param('color', ''), param('open_apply', 0), param('sort', 0), $uid);
		$laity_redirect = 'types';
	} elseif ($laity_op === 'delete_type') {
		$laity_result = VerifyService::deleteType(param('type_id', 0), $uid);
		$laity_redirect = 'types';
	} elseif ($laity_op === 'maintenance') {
		VerifyService::processMaintenance(500);
		$laity_result = array('ok' => true, 'message' => '维护完成：过期认证已失效，到期提醒已发送');
		$laity_redirect = 'dashboard';
	}
	$laity_ajax_data['op'] = $laity_op;
	message(!empty($laity_result['ok']) ? 0 : -1, $laity_result['message'], array_merge(array(
		'redirect_url' => $laity_admin_url($laity_redirect),
	), $laity_ajax_data));
}

// ---------- GET 数据 ----------
$laity_page = max(1, param('page', 1));
$laity_settings = VerifyService::settings();
$laity_types = VerifyService::types();
$laity_stats = array();
$laity_apps = array('list' => array(), 'total' => 0);
$laity_app_status = param('app_status', '0');
if ($laity_app_status !== '' && !in_array($laity_app_status, array('0', '1', '2', '3'), true)) $laity_app_status = '0';
$laity_app_keyword = trim(param('app_keyword', ''));
$laity_users = array('list' => array(), 'total' => 0);
$laity_user_status = param('user_status', '1');
if ($laity_user_status !== '' && !in_array($laity_user_status, array('1', '2', '3', '4'), true)) $laity_user_status = '1';
$laity_user_keyword = trim(param('user_keyword', ''));
$laity_logs = array('list' => array(), 'total' => 0);
$laity_log_filters = array('uid' => param('log_uid', 0), 'action' => param_word('log_action', 64));

if ($laity_admin_tab === 'dashboard') {
	$laity_stats = VerifyService::adminStats();
} elseif ($laity_admin_tab === 'pending') {
	$laity_apps = VerifyService::adminApplications($laity_app_status, $laity_app_keyword, $laity_page, 20);
} elseif ($laity_admin_tab === 'users') {
	$laity_users = VerifyService::adminCertUsers($laity_user_status, $laity_user_keyword, $laity_page, 20);
} elseif ($laity_admin_tab === 'logs') {
	$laity_logs = VerifyService::adminLogs($laity_log_filters, $laity_page, 30);
}

// 必须包裹核心后台 header/footer：Bootstrap、后台框架与插件 CSS/JS hook 都在其中
include _include(ADMIN_PATH . 'view/htm/header.inc.htm');
include _include(APP_PATH . 'plugin/laity_verify/admin/view/htm/verify_admin.htm');
include _include(ADMIN_PATH . 'view/htm/footer.inc.htm');
