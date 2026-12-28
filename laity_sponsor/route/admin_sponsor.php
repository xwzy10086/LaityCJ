<?php
!defined('DEBUG') AND exit('Access Denied.');
// 赞助（项目收支）后台：setting.php 嵌入式与 laity_sponsor_admin 独立入口共用本文件
$gid != 1 AND message(-1, lang('user_group_insufficient_privilege'));

$laity_admin_tab = param('tab', 'dashboard');
if (!in_array($laity_admin_tab, array('dashboard', 'expenses', 'donations', 'settings', 'logs'), true)) {
	$laity_admin_tab = 'dashboard';
}
// 支付截图鉴权输出：仅 gid=1（上方已校验），不裸露 upload 直链给前台
if ($method == 'GET' && param('op', '') === 'proof') {
	SponsorService::outputProofImage(param('donation_id', 0));
}
$laity_is_setting = (param(0, '') === 'plugin');
$laity_admin_base = $laity_is_setting ? 'plugin-setting-laity_sponsor' : 'laity_sponsor_admin';
$laity_admin_url = function ($tab, $extra = array()) use ($laity_admin_base) {
	return url($laity_admin_base, array_merge(array('tab' => $tab), $extra));
};

if ($method == 'POST') {
	CsrfService::check();
	$laity_op = param('op', '');
	$laity_result = array('ok' => false, 'message' => lang('laity_sponsor_err_unknown'));
	$laity_redirect = $laity_admin_tab;
	$laity_ajax_data = array();

	if ($laity_op === 'save_settings') {
		$laity_switches = array('enabled', 'allow_register', 'home_enabled', 'marquee_enabled');
		$laity_new = array();
		foreach ($laity_switches as $laity_f) $laity_new[$laity_f] = param($laity_f, 0) ? 1 : 0;
		$laity_new['message_max'] = max(0, min(200, intval(param('message_max', 60))));
		$laity_new['detail_limit'] = max(5, min(500, intval(param('detail_limit', 50))));
		$laity_new['title'] = SponsorService::cleanText(param('title', ''), 30);
		$laity_new['pay_note'] = SponsorService::cleanText(param('pay_note', ''), 120);
		$laity_new['home_position'] = param_word('home_position', 16);
		if (!in_array($laity_new['home_position'], array('top', 'bottom'), true)) {
			$laity_new['home_position'] = 'top';
		}
		$laity_new['marquee_speed'] = param_word('marquee_speed', 16);
		if (!in_array($laity_new['marquee_speed'], array('slow', 'normal', 'fast'), true)) {
			$laity_new['marquee_speed'] = 'normal';
		}
		$laity_new['proof_mode'] = param_word('proof_mode', 16);
		if (!in_array($laity_new['proof_mode'], array('optional', 'required'), true)) {
			$laity_new['proof_mode'] = 'optional';
		}
		// 收款码走上传图片（upload_wechat_qr），设置表单不再收链接
		{
			$laity_saved = SponsorService::saveSettings($laity_new);
			if ($laity_saved === false) {
				$laity_result = array('ok' => false, 'message' => lang('laity_sponsor_load_failed'));
			} else {
				SponsorService::log(0, $uid, 'settings', 0, 0, '管理员保存赞助设置');
				$laity_result = array('ok' => true, 'message' => lang('laity_sponsor_saved'));
				$laity_values = array();
				foreach (array_merge($laity_switches, array('message_max', 'detail_limit')) as $laity_f) {
					$laity_values[$laity_f] = intval($laity_saved[$laity_f]);
				}
				foreach (array('title', 'pay_note', 'home_position', 'marquee_speed', 'proof_mode') as $laity_f) {
					$laity_values[$laity_f] = $laity_saved[$laity_f];
				}
				$laity_ajax_data = array('values' => $laity_values);
			}
		}
		$laity_redirect = 'settings';
	} elseif ($laity_op === 'upload_wechat_qr') {
		$laity_result = SponsorService::uploadWechatQr(
			isset($_FILES['qr_image']) ? $_FILES['qr_image'] : null, $uid);
		if (isset($laity_result['qr_url'])) $laity_ajax_data['qr_url'] = $laity_result['qr_url'];
		$laity_redirect = 'settings';
	} elseif ($laity_op === 'delete_wechat_qr') {
		$laity_result = SponsorService::deleteWechatQr($uid);
		if (isset($laity_result['qr_url'])) $laity_ajax_data['qr_url'] = $laity_result['qr_url'];
		$laity_redirect = 'settings';
	} elseif ($laity_op === 'save_expense') {
		$laity_id = intval(param('expense_id', 0));
		$laity_result = SponsorService::saveExpense($laity_id, array(
			'category' => param('category', ''),
			'new_category' => param('new_category', ''),
			'name' => param('name', ''),
			'amount' => param('amount', ''),
			'spend_date' => param('spend_date', ''),
			'note' => param('note', ''),
			'sort' => param('sort', 0),
			'is_new' => $laity_id === 0 ? 1 : 0,
		), $uid);
		$laity_redirect = 'expenses';
	} elseif ($laity_op === 'delete_expense') {
		$laity_result = SponsorService::deleteExpense(param('expense_id', 0), $uid);
		$laity_redirect = 'expenses';
	} elseif ($laity_op === 'toggle_expense_hidden') {
		$laity_result = SponsorService::toggleHidden('expenses', param('expense_id', 0), $uid);
		$laity_redirect = 'expenses';
	} elseif ($laity_op === 'save_donation') {
		$laity_id = intval(param('donation_id', 0));
		$laity_result = SponsorService::saveDonation($laity_id, array(
			'nickname' => param('nickname', ''),
			'amount' => param('amount', ''),
			'pay_method' => param_word('pay_method', 16),
			'status' => param('status', 1),
			'paid_date' => param('paid_date', ''),
			'message' => param('message', ''),
			'is_new' => $laity_id === 0 ? 1 : 0,
		), $uid);
		$laity_redirect = 'donations';
	} elseif ($laity_op === 'delete_donation') {
		$laity_result = SponsorService::deleteDonation(param('donation_id', 0), $uid);
		$laity_redirect = 'donations';
	} elseif ($laity_op === 'confirm_donation') {
		$laity_result = SponsorService::confirmDonation(param('donation_id', 0), $uid);
		$laity_redirect = 'donations';
	} elseif ($laity_op === 'reject_donation') {
		$laity_result = SponsorService::rejectDonation(param('donation_id', 0), $uid);
		$laity_redirect = 'donations';
	} elseif ($laity_op === 'toggle_donation_hidden') {
		$laity_result = SponsorService::toggleHidden('donations', param('donation_id', 0), $uid);
		$laity_redirect = 'donations';
	}
	$laity_ajax_data['op'] = $laity_op;
	message(!empty($laity_result['ok']) ? 0 : -1, $laity_result['message'], array_merge(array(
		'redirect_url' => $laity_admin_url($laity_redirect),
	), $laity_ajax_data));
}

// ---------- GET 数据 ----------
$laity_page = max(1, param('page', 1));
$laity_settings = SponsorService::settings();
$laity_stats = array();
$laity_expenses = array('list' => array(), 'total' => 0);
$laity_donations = array('list' => array(), 'total' => 0);
$laity_logs = array('list' => array(), 'total' => 0);
$laity_categories = SponsorService::categories();
$laity_status = param('status', '');
if ($laity_status !== '' && !in_array($laity_status, array('0', '1', '2'), true)) $laity_status = '';
$laity_category = trim(param('category', ''));
$laity_keyword = trim(param('keyword', ''));

if ($laity_admin_tab === 'dashboard') {
	$laity_stats = SponsorService::adminStats();
} elseif ($laity_admin_tab === 'expenses') {
	$laity_expenses = SponsorService::adminExpenses($laity_category, $laity_keyword, $laity_page, 20);
} elseif ($laity_admin_tab === 'donations') {
	$laity_donations = SponsorService::adminDonations($laity_status, $laity_keyword, $laity_page, 20);
} elseif ($laity_admin_tab === 'logs') {
	$laity_logs = SponsorService::adminLogs($laity_page, 30);
}

// 必须包裹核心后台 header/footer：Bootstrap、后台框架与插件 CSS/JS hook 都在其中
include _include(ADMIN_PATH . 'view/htm/header.inc.htm');
include _include(APP_PATH . 'plugin/laity_sponsor/admin/view/htm/sponsor_admin.htm');
include _include(ADMIN_PATH . 'view/htm/footer.inc.htm');
