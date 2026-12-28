<?php
!defined('DEBUG') AND exit('Forbidden');
try {
	if (!class_exists('CloginService', false)) include_once APP_PATH.'plugin/clogin/model/CloginService.php';
	CloginService::ensureTable();
	if (!setting_get('clogin')) {
		$old = null;
		try { $old = kv_get('clogin'); } catch (Throwable $e) {}
		setting_set('clogin', is_array($old) ? CloginService::settings() : CloginService::defaults());
	}
} catch (Throwable $e) {}
