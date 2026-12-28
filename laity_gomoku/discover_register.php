<?php
!defined('DEBUG') AND exit('Access Denied.');
// 发现页入口注册：核心 DiscoverService 懒扫描已启用插件的本文件，
// 模板以 <i class="ti {icon}"> 渲染，icon 必须是核心自带 Tabler 子集内的类名，
// 白名单外一律回退 ti-layout-grid（棋盘网格）。
if (class_exists('DiscoverService', false)) {
	$laity_gomoku_cfg = function_exists('setting_get') ? setting_get('laity_gomoku') : null;
	$laity_gomoku_name = is_array($laity_gomoku_cfg) && !empty($laity_gomoku_cfg['discover_name']) ? $laity_gomoku_cfg['discover_name'] : '五子棋';
	$laity_gomoku_icon = is_array($laity_gomoku_cfg) && !empty($laity_gomoku_cfg['discover_icon'])
		? strtolower(trim(strval($laity_gomoku_cfg['discover_icon']))) : 'ti-layout-grid';
	$laity_gomoku_icon = preg_replace('/^ti\\s+/', '', $laity_gomoku_icon);
	if (strpos($laity_gomoku_icon, 'ti-') !== 0) $laity_gomoku_icon = 'ti-' . $laity_gomoku_icon;
	$laity_gomoku_icons = array('ti-layout-grid', 'ti-grid-dots', 'ti-circle-dot', 'ti-target',
		'ti-puzzle', 'ti-dice', 'ti-trophy', 'ti-medal');
	if (!in_array($laity_gomoku_icon, $laity_gomoku_icons, true)) $laity_gomoku_icon = 'ti-layout-grid';
	$laity_gomoku_rank = is_array($laity_gomoku_cfg) && isset($laity_gomoku_cfg['discover_rank']) ? intval($laity_gomoku_cfg['discover_rank']) : 51;
	if (isset($GLOBALS['lang']) && is_array($GLOBALS['lang'])) $GLOBALS['lang']['laity_gomoku_discover'] = $laity_gomoku_name;
	DiscoverService::register('laity_gomoku', array(
		'url' => 'laity_gomoku',
		'icon' => $laity_gomoku_icon,
		'name_lang' => 'laity_gomoku_discover',
		'rank' => $laity_gomoku_rank,
	));
}
