<?php
!defined('DEBUG') AND exit('Access Denied.');
(!isset($gid) || $gid != 1) AND message(-1, lang('clogin_no_perm'));
global $uid, $conf;
if (!class_exists('CloginService', false)) include_once APP_PATH . 'plugin/clogin/model/CloginService.php';

if (isset($method) && $method == 'POST') {
	if (class_exists('CsrfService')) CsrfService::check();
	if (param('action', '') == 'save') {
		$apiurl = trim((string)param('apiurl', ''));
		if ($apiurl !== '' && !preg_match('#^https?://[^\s]+$#i', $apiurl)) {
			message(-1, lang('clogin_bad_apiurl'));
		}
		$r = CloginService::saveSettings(array(
			'enabled' => param('enabled', 0) ? 1 : 0,
			'apiurl' => $apiurl,
			'appid' => param('appid', ''),
			'appkey' => param('appkey', '', false),
			'autoreg' => param('autoreg', 0) ? 1 : 0,
			'opentype' => (array)param('opentype', array()),
		));
		if ($r === false || !is_array($r)
			|| intval($r['enabled']) !== (param('enabled', 0) ? 1 : 0)
			|| intval($r['autoreg']) !== (param('autoreg', 0) ? 1 : 0)) {
			message(-1, lang('clogin_save_fail'));
		}
		try { if (function_exists('admin_log_create')) admin_log_create('clogin_save', 'plugin', 'clogin', lang('clogin_log_save')); } catch (Throwable $e) {}
		message(0, lang('clogin_saved'));
	}
	message(-1, lang('clogin_unknown'));
}
$clogin_settings = CloginService::settings();
$clogin_csrf = class_exists('CsrfService') ? CsrfService::getToken() : '';
$clogin_base = isset($conf['base_path']) ? $conf['base_path'] : '';
$clogin_url = url('plugin-setting-clogin');
// 回调地址按前台口径拼：后台上下文 url()/absolute_url() 会带 /admin/，照填到聚合平台会被拒
$clogin_rw = intval(isset($conf['url_rewrite_on']) ? $conf['url_rewrite_on'] : 0);
$clogin_suffix = array(0=>'?oauth-return.htm',1=>'oauth-return.htm',2=>'?oauth/return',3=>'oauth/return',4=>'oauth-return.html',5=>'oauth/return.html');
$clogin_origin = '';
if (function_exists('http_url_path')) {
	$clogin_parts = parse_url(http_url_path());
	if (!empty($clogin_parts['scheme']) && !empty($clogin_parts['host'])) {
		$clogin_origin = $clogin_parts['scheme'] . '://' . $clogin_parts['host'] . (!empty($clogin_parts['port']) ? ':' . $clogin_parts['port'] : '');
	}
}
$clogin_callback = $clogin_origin . $clogin_base . '/' . (isset($clogin_suffix[$clogin_rw]) ? $clogin_suffix[$clogin_rw] : $clogin_suffix[0]);
include _include(APP_PATH . 'plugin/clogin/setting.htm');
