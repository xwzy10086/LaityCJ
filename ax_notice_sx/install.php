<?php
!defined('DEBUG') AND exit('Forbidden');
try {
	if (!class_exists('AxNoticeSxService', false)) include_once APP_PATH.'plugin/ax_notice_sx/model/AxNoticeSxService.php';
	AxNoticeSxService::ensureTable();
	if (!setting_get('ax_notice_sx')) setting_set('ax_notice_sx', AxNoticeSxService::defaults());
} catch (Throwable $e) {}
