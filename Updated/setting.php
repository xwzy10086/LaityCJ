<?php
!defined('DEBUG') AND exit('Access Denied.');
(!isset($gid) || $gid != 1) AND message(-1, lang('updated_no_perm'));
global $uid, $conf;

if(isset($method) && $method == 'POST') {
	if(class_exists('CsrfService')) CsrfService::check();
	$action = param('action', '');
	if($action == 'add' || $action == 'edit') {
		// 原文存储（核心已 strip_tags），输出时统一转义；param 默认转义会双重转义，故取原文
		$text = trim((string)param('text', '', FALSE));
		if($text === '') message(-1, lang('updated_text_empty'));
		$len = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
		if($len > 255) message(-1, lang('updated_text_long'));
		if($action == 'add') {
			$r = FALSE;
			try { $r = db_insert('Updated', array('text' => $text, 'create_date' => time())); } catch(Throwable $e) {}
			if($r === FALSE) message(-1, lang('updated_add_fail'));
			try { if(function_exists('admin_log_create')) admin_log_create('updated_add', 'plugin', 'Updated', lang('updated_log_add', array('text' => $text))); } catch(Throwable $e) {}
			message(0, lang('updated_added'));
		} else {
			$eid = intval(param('eid', 0));
			$row = $eid > 0 ? db_find_one('Updated', array('id' => $eid)) : FALSE;
			if(empty($row)) message(-1, lang('updated_not_found'));
			$r = FALSE;
			try { $r = db_update('Updated', array('id' => $eid), array('text' => $text, 'create_date' => time())); } catch(Throwable $e) {}
			if($r === FALSE) message(-1, lang('updated_edit_fail'));
			try { if(function_exists('admin_log_create')) admin_log_create('updated_edit', 'plugin', 'Updated', lang('updated_log_edit', array('text' => $text))); } catch(Throwable $e) {}
			message(0, lang('updated_edited'));
		}
	} elseif($action == 'delete') {
		$eid = intval(param('eid', 0));
		$row = $eid > 0 ? db_find_one('Updated', array('id' => $eid)) : FALSE;
		if(empty($row)) message(-1, lang('updated_not_found'));
		$r = FALSE;
		try { $r = db_delete('Updated', array('id' => $eid)); } catch(Throwable $e) {}
		if($r === FALSE) message(-1, lang('updated_delete_fail'));
		try { if(function_exists('admin_log_create')) admin_log_create('updated_delete', 'plugin', 'Updated', lang('updated_log_delete', array('text' => $row['text']))); } catch(Throwable $e) {}
		message(0, lang('updated_deleted'));
	}
	message(-1, lang('updated_unknown'));
}

$page = intval(param('page', 0));
if($page < 1) $page = intval(param(3, 1));
if($page < 1) $page = 1;
$pagesize = 20;
$n = 0;
$list = array();
try {
	$n = intval(db_count('Updated'));
	$totalpage = max(1, (int)ceil($n / $pagesize));
	if($page > $totalpage) $page = $totalpage;
	$list = db_find('Updated', array(), array('id' => -1), $page, $pagesize);
	if(!is_array($list)) $list = array();
} catch(Throwable $e) {}
$pagination = pagination(url('plugin-setting-Updated-{page}'), $n, $page, $pagesize);
$updated_csrf = class_exists('CsrfService') ? CsrfService::getToken() : '';
$updated_base = isset($conf['base_path']) ? $conf['base_path'] : '';
$updated_url = url('plugin-setting-Updated');

if(param('fragment', 0)) {
	include _include(APP_PATH.'plugin/Updated/view/htm/list.inc.htm');
	exit;
}
include _include(APP_PATH.'plugin/Updated/setting.htm');
