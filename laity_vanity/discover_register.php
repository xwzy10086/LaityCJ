<?php
!defined('DEBUG') AND exit('Access Denied.');
// 发现页入口注册：核心 DiscoverService 懒扫描已启用插件的本文件，
// 模板以 <i class="ti {icon}"> 渲染，icon 必须是核心自带 Tabler 子集内的类名。
// 注意：ti-diamond 不在核心子集（view/vendor/tabler-icons）内，填了会显示为空白，
// 故这里只接受官方子集白名单，其余一律回退官方图标 ti-crown。
if (class_exists('DiscoverService', false)) {
	$laity_vanity_cfg = function_exists('setting_get') ? setting_get('laity_vanity') : null;
	$laity_vanity_name = is_array($laity_vanity_cfg) && !empty($laity_vanity_cfg['discover_name']) ? $laity_vanity_cfg['discover_name'] : '靓号中心';
	$laity_vanity_icon = is_array($laity_vanity_cfg) && !empty($laity_vanity_cfg['discover_icon'])
		? strtolower(trim(strval($laity_vanity_cfg['discover_icon']))) : 'ti-crown';
	$laity_vanity_icon = preg_replace('/^ti\s+/', '', $laity_vanity_icon);
	if (strpos($laity_vanity_icon, 'ti-') !== 0) $laity_vanity_icon = 'ti-' . $laity_vanity_icon;
	$laity_vanity_icons = array('ti-crown', 'ti-medal', 'ti-coins', 'ti-shopping-bag', 'ti-hash',
		'ti-sparkles', 'ti-trophy', 'ti-gift', 'ti-star', 'ti-ticket', 'ti-award', 'ti-gavel');
	if (!in_array($laity_vanity_icon, $laity_vanity_icons, true)) $laity_vanity_icon = 'ti-crown';
	$laity_vanity_rank = is_array($laity_vanity_cfg) && isset($laity_vanity_cfg['discover_rank']) ? intval($laity_vanity_cfg['discover_rank']) : 50;
	if (isset($GLOBALS['lang']) && is_array($GLOBALS['lang'])) $GLOBALS['lang']['laity_vanity_discover'] = $laity_vanity_name;
	DiscoverService::register('laity_vanity', array(
		'url' => 'laity_vanity',
		'icon' => $laity_vanity_icon,
		'name_lang' => 'laity_vanity_discover',
		'rank' => $laity_vanity_rank,
	));
}
