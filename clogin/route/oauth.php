<?php
!defined('DEBUG') AND exit('Access Denied.');
if (!class_exists('CloginService', false)) include_once APP_PATH . 'plugin/clogin/model/CloginService.php';

global $uid, $conf;
$action = param(1, '');
$type = param('type', '');
$s = CloginService::settings();
$typename = in_array($type, CloginService::types(), true) ? lang('clogin_' . $type) : '';

if ($action === 'unbind') {
	if (empty($uid)) message(-1, lang('clogin_login_first'));
	if (!in_array($type, CloginService::types(), true)) message(-1, lang('clogin_bad_type'));
	if (isset($method) && $method !== 'POST') message(-1, lang('clogin_bad_type'));
	if (class_exists('CsrfService')) CsrfService::check();
	// 自动注册账号邮箱是假的、密码随机，解绑唯一登录方式后将永久锁死，拦截
	$clogin_me = user_read(intval($uid));
	if (!empty($clogin_me['email']) && substr(strval($clogin_me['email']), -13) === '@clogin.local'
		&& CloginService::boundCount($uid) <= 1) {
		message(-1, lang('clogin_unbind_last'));
	}
	CloginService::unbind($uid, $type);
	$clogin_ajax = (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
		|| (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower(trim($_SERVER['HTTP_X_REQUESTED_WITH'])) == 'xmlhttprequest');
	if ($clogin_ajax) {
		if (CloginService::isBound($uid, $type)) message(-1, lang('clogin_unbind_fail'));
		message(0, lang('clogin_unbind_ok', array('name' => $typename)));
	}
	http_location(my_profile_url());
	exit;
}

if (empty($s['enabled'])) message(-1, lang('clogin_closed'));
if (!CloginService::configured($s)) message(-1, lang('clogin_not_configured'));

if ($action === '') {
	// 发起登录 / 已登录时为绑定
	if (!in_array($type, CloginService::types(), true)) message(-1, lang('clogin_bad_type'));
	if (!in_array($type, $s['opentype'], true)) message(-1, lang('clogin_type_disabled'));
	$callback = function_exists('absolute_url') ? absolute_url(url('oauth-return')) : url('oauth-return');
	$login_url = CloginService::loginUrl($type, $callback);
	if ($login_url === '') message(-1, lang('clogin_get_url_fail'));
	http_location($login_url, true);
	exit;
}

if ($action === 'return') {
	$state = param('state', '');
	$saved = isset($_SESSION['clogin_state']) ? (string)$_SESSION['clogin_state'] : '';
	$saved_type = isset($_SESSION['clogin_type']) ? (string)$_SESSION['clogin_type'] : '';
	unset($_SESSION['clogin_state'], $_SESSION['clogin_type']);
	if ($saved === '' || !hash_equals($saved, (string)$state)) message(-1, lang('clogin_state_mismatch'));
	$code = param('code', '');
	if ($code === '') message(-1, lang('clogin_code_missing'));
	$arr = CloginService::callback($code);
	if (!$arr) message(-1, lang('clogin_login_fail'));
	if ($saved_type !== '' && $arr['type'] !== $saved_type) message(-1, lang('clogin_login_fail'));
	$type = $arr['type'];
	$typename = lang('clogin_' . $type);
	$bound_uid = CloginService::boundUid($type, $arr['openid']);

	if (!empty($uid)) {
		// 已登录：绑定
		if ($bound_uid && $bound_uid !== intval($uid)) {
			message(-1, lang('clogin_bound_other', array('name' => $typename)));
		}
		if (!$bound_uid && !CloginService::bind($uid, $type, $arr['openid'])) {
			message(-1, lang('clogin_bind_fail'));
		}
		http_location(my_profile_url());
		exit;
	}

	// 未登录：登录或自动注册
	if (!$bound_uid) {
		if (empty($s['autoreg'])) message(-1, lang('clogin_not_bound', array('name' => $typename)));
		if (empty($conf['user_create_on'])) message(-1, lang('clogin_create_closed', array('name' => $typename)));
		$bound_uid = CloginService::createUser($type, $arr['openid'], $arr['nickname'], $arr['faceimg']);
		if (!$bound_uid) message(-1, lang('clogin_create_fail'));
	}
	$err = CloginService::loginUser($bound_uid);
	if ($err !== '') message(-1, lang($err));
	http_location(url('index'));
	exit;
}

message(-1, lang('clogin_bad_type'));
