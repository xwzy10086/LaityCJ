<?php
!defined('DEBUG') AND exit('Access Denied.');
(!isset($gid) || $gid != 1) AND message(-1, lang('locationdisplay_no_perm'));
global $uid, $conf;

if(isset($method) && $method == 'POST') {
	if(class_exists('CsrfService')) CsrfService::check();
	$action = param('ld_action', '');
	if($action === '') $action = param('action', ''); // 兼容旧版表单字段名
	if($action == 'save') {
		$source = param('source', 'network');
		if(!in_array($source, array('network', 'localdb'), true)) $source = 'network';
		$s = array(
			'enable' => param('enable', 0) ? 1 : 0,
			'source' => $source,
			'show_thread' => param('show_thread', 0) ? 1 : 0,
			'show_post' => param('show_post', 0) ? 1 : 0,
			'show_profile' => param('show_profile', 0) ? 1 : 0,
			'show_my' => param('show_my', 0) ? 1 : 0,
		);
		$r = setting_set('locationdisplay', $s);
		if($r === FALSE) message(-1, lang('locationdisplay_save_fail'));
		try { if(function_exists('admin_log_create')) admin_log_create('locationdisplay_save', 'plugin', 'LocationDisplay', lang('locationdisplay_log_save')); } catch(Throwable $e) {}
		message(0, lang('locationdisplay_saved'));
	} elseif($action == 'clear_cache') {
		if(!class_exists('LocationDisplayService', false) || !LocationDisplayService::clearCache()) message(-1, lang('locationdisplay_cache_fail'));
		try { if(function_exists('admin_log_create')) admin_log_create('locationdisplay_clear', 'plugin', 'LocationDisplay', lang('locationdisplay_log_clear')); } catch(Throwable $e) {}
		message(0, lang('locationdisplay_cache_cleared'));
	} elseif($action == 'test') {
		$ip = trim((string)param('ip', '', FALSE));
		if(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) message(-1, lang('locationdisplay_test_invalid'));
		$loc = class_exists('LocationDisplayService', false) ? LocationDisplayService::resolve(ip2long($ip)) : '';
		if($loc === '') message(-1, lang('locationdisplay_test_none'));
		message(0, lang('locationdisplay_test_result', array('loc' => $loc)));
	}
	message(-1, lang('locationdisplay_unknown'));
}

$ld_settings = class_exists('LocationDisplayService', false) ? LocationDisplayService::settings()
	: array('enable'=>1,'source'=>'network','show_thread'=>1,'show_post'=>1,'show_profile'=>1,'show_my'=>1);
$ld_dat_ok = class_exists('LocationDisplayService', false) && LocationDisplayService::datExists();
$ld_cache_count = class_exists('LocationDisplayService', false) ? LocationDisplayService::cacheCount() : 0;
$ld_csrf = class_exists('CsrfService') ? CsrfService::getToken() : '';
$ld_base = isset($conf['base_path']) ? $conf['base_path'] : '';
$ld_url = url('plugin-setting-LocationDisplay');
include _include(APP_PATH.'plugin/LocationDisplay/setting.htm');
