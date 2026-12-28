<?php
!defined('DEBUG') AND exit('Access Denied.');
if (class_exists('DiscoverService', false)) {
	$cfg = function_exists('setting_get') ? setting_get('laity_task') : null;
	if (is_array($cfg) && isset($cfg['enabled']) && empty($cfg['enabled'])) return;
	$name = is_array($cfg) && !empty($cfg['discover_name']) ? $cfg['discover_name'] : '任务中心';
	$icon = is_array($cfg) && !empty($cfg['discover_icon']) ? strtolower(trim(strval($cfg['discover_icon']))) : 'ti-list-check';
	$icon = preg_replace('/^ti\s+/', '', $icon);
	if (strpos($icon, 'ti-') !== 0) $icon = 'ti-' . $icon;
	if (!in_array($icon, array('ti-list-check','ti-checklist','ti-gift','ti-trophy','ti-medal','ti-calendar-check','ti-target','ti-star'), true)) $icon = 'ti-list-check';
	$rank = is_array($cfg) && isset($cfg['discover_rank']) ? intval($cfg['discover_rank']) : 52;
	if (isset($GLOBALS['lang']) && is_array($GLOBALS['lang'])) $GLOBALS['lang']['laity_task_discover'] = $name;
	DiscoverService::register('laity_task', array('url'=>'laity_task','icon'=>$icon,'name_lang'=>'laity_task_discover','rank'=>$rank));
}
