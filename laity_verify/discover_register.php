<?php
!defined('DEBUG') AND exit('Access Denied.');
// 发现页入口注册：核心 DiscoverService 懒扫描已启用插件的本文件，
// 模板以 <i class="ti {icon}"> 渲染，icon 必须是核心自带 Tabler 子集内的类名，
// 白名单外一律回退 ti-rosette-discount-check（认证花章，已核对子集存在）。
if (class_exists('DiscoverService', false)) {
	$laity_verify_cfg = function_exists('setting_get') ? setting_get('laity_verify') : null;
	$laity_verify_name = is_array($laity_verify_cfg) && !empty($laity_verify_cfg['discover_name']) ? $laity_verify_cfg['discover_name'] : '身份认证';
	$laity_verify_icon = is_array($laity_verify_cfg) && !empty($laity_verify_cfg['discover_icon'])
		? strtolower(trim(strval($laity_verify_cfg['discover_icon']))) : 'ti-rosette-discount-check';
	$laity_verify_icon = preg_replace('/^ti\s+/', '', $laity_verify_icon);
	if (strpos($laity_verify_icon, 'ti-') !== 0) $laity_verify_icon = 'ti-' . $laity_verify_icon;
	$laity_verify_icons = array('ti-rosette-discount-check', 'ti-rosette-discount-check-filled',
		'ti-circle-check', 'ti-circle-check-filled', 'ti-shield-check', 'ti-user-check',
		'ti-award', 'ti-medal', 'ti-crown', 'ti-star', 'ti-sparkles', 'ti-briefcase',
		'ti-certificate', 'ti-heart', 'ti-bolt', 'ti-flag');
	if (!in_array($laity_verify_icon, $laity_verify_icons, true)) $laity_verify_icon = 'ti-rosette-discount-check';
	$laity_verify_rank = is_array($laity_verify_cfg) && isset($laity_verify_cfg['discover_rank']) ? intval($laity_verify_cfg['discover_rank']) : 52;
	if (isset($GLOBALS['lang']) && is_array($GLOBALS['lang'])) $GLOBALS['lang']['laity_verify_discover'] = $laity_verify_name;
	DiscoverService::register('laity_verify', array(
		'url' => 'laity_verify',
		'icon' => $laity_verify_icon,
		'name_lang' => 'laity_verify_discover',
		'rank' => $laity_verify_rank,
	));
}
