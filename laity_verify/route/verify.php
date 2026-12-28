<?php
!defined('DEBUG') AND exit('Access Denied.');

$header['title'] = '身份认证 - ' . $conf['sitename'];
$laity_settings = VerifyService::settings();
if (empty($laity_settings['enabled']) && $gid != 1) {
	message(-1, '身份认证已关闭');
}

// 证明图片鉴权输出（申请人本人/管理员），不公开直链
if (param('op', '') === 'proof') {
	if (empty($uid)) message(-1, '请先登录');
	VerifyService::outputProof(param('app_id', 0), param('index', 0), $uid, $gid);
}

$laity_tab = param('tab', 'mine');
if (!in_array($laity_tab, array('mine', 'apply', 'directory'), true)) $laity_tab = 'mine';
if ($laity_tab === 'directory' && empty($laity_settings['directory_enabled'])) $laity_tab = 'mine';

// ---------- POST 操作（全部无刷新 AJAX，显式 CSRF 校验） ----------
if ($method == 'POST') {
	CsrfService::check();
	if (empty($uid)) message(-1, '请先登录');
	$laity_op = param('op', '');
	// 佩戴开关是幂等轻操作，免限流缓存读写（cache 可能是 MySQL 驱动，每次切换多两次往返）
	if ($laity_op !== 'set_wear') {
		$laity_rate_key = 'laity_verify_rate_' . intval($uid) . '_' . intval(isset($longip) ? $longip : 0);
		$laity_rate = function_exists('cache_get') ? cache_get($laity_rate_key) : null;
		if ($laity_rate !== null && $laity_rate !== false && intval($laity_rate) >= 30) {
			message(-1, '操作太频繁，请稍后再试');
		}
		if (function_exists('cache_set')) cache_set($laity_rate_key, intval($laity_rate) + 1, 60);
	}

	$laity_result = array('ok' => false, 'message' => '未知操作');
	$laity_redirect_tab = 'mine';
	if ($laity_op === 'apply') {
		$laity_kind = param_word('kind', 16);
		$laity_upload = VerifyService::saveProofUploads(isset($_FILES['proof']) ? $_FILES['proof'] : null);
		if (empty($laity_upload['ok'])) {
			$laity_result = $laity_upload;
		} else {
			$laity_result = VerifyService::apply($uid, $laity_kind, param('type_id', 0),
				param('title', ''), param('intro', ''), param('proof_note', ''),
				param('proof_link', ''), $laity_upload['files']);
			if (empty($laity_result['ok']) && !empty($laity_upload['files'])) {
				VerifyService::deleteProofFiles($laity_upload['files']);
			}
		}
		$laity_redirect_tab = !empty($laity_result['ok']) ? 'mine' : 'apply';
	} elseif ($laity_op === 'withdraw') {
		$laity_result = VerifyService::withdrawApplication($uid);
	} elseif ($laity_op === 'cancel_cert') {
		$laity_result = VerifyService::cancelCert($uid);
	} elseif ($laity_op === 'set_wear') {
		$laity_result = VerifyService::setWear($uid, param('wear', 1), param_word('target', 16));
	}
	message(!empty($laity_result['ok']) ? 0 : -1, $laity_result['message'], array(
		'op' => $laity_op,
		'wear' => isset($laity_result['wear']) ? intval($laity_result['wear']) : null,
		'target' => isset($laity_result['target']) ? $laity_result['target'] : null,
		'balance' => $laity_op === 'set_wear' ? null : VerifyService::balance($uid),
		'fee_label' => VerifyService::feeLabel(),
		'redirect_url' => url('laity_verify', array('tab' => $laity_redirect_tab)),
	));
}

// ---------- GET 数据 ----------
$laity_page = max(1, param('page', 1));
$laity_types = VerifyService::types();
$laity_cert = null;
$laity_pending = null;
$laity_my_apps = array();
$laity_elig = array('ok' => false, 'message' => '请先登录');
$laity_balance = 0;
$laity_fee_label = VerifyService::feeLabel();
$laity_directory = array('list' => array(), 'total' => 0);
$laity_dir_keyword = trim(param('keyword', ''));
$laity_dir_type = param('type_id', 0);
$laity_apply_kind = param_word('kind', 16);
if (!in_array($laity_apply_kind, array('apply', 'modify', 'renew'), true)) $laity_apply_kind = 'apply';

if (!empty($uid)) {
	$laity_cert = VerifyService::certOf($uid);
	$laity_pending = VerifyService::pendingApplication($uid);
	$laity_my_apps = VerifyService::myApplications($uid, 20);
	$laity_elig = VerifyService::eligibility($uid);
	$laity_balance = VerifyService::balance($uid);
	// 到期前通知懒触发（维护任务也会处理，这里保证本人访问时及时）
	VerifyService::processMaintenance(20);
	$laity_cert = VerifyService::certOf($uid);
}
if ($laity_tab === 'apply' && empty($uid)) user_login_check();
if ($laity_tab === 'directory') {
	$laity_directory = VerifyService::directory($laity_dir_keyword, $laity_dir_type, $laity_page, 24);
	$laity_dir_uids = array();
	foreach ($laity_directory['list'] as $laity_row) $laity_dir_uids[] = intval($laity_row['uid']);
	VerifyService::prefetchDisplay($laity_dir_uids);
}

include _include(APP_PATH . 'plugin/laity_verify/view/htm/verify.htm');
