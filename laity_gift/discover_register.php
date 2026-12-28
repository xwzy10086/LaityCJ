<?php
!defined('DEBUG') AND exit('Access Denied.');
// 发现页入口注册：icon 必须是核心自带 Tabler 子集内的类名（ti-gift 已核对存在）。
if (class_exists('DiscoverService', false)) {
	$laity_gift_cfg = function_exists('setting_get') ? setting_get('laity_gift') : null;
	$laity_gift_name = is_array($laity_gift_cfg) && !empty($laity_gift_cfg['discover_name']) ? $laity_gift_cfg['discover_name'] : '礼物打赏';
	$laity_gift_icon = is_array($laity_gift_cfg) && !empty($laity_gift_cfg['discover_icon'])
		? strtolower(trim(strval($laity_gift_cfg['discover_icon']))) : 'ti-gift';
	$laity_gift_icon = preg_replace('/^ti\s+/', '', $laity_gift_icon);
	if (strpos($laity_gift_icon, 'ti-') !== 0) $laity_gift_icon = 'ti-' . $laity_gift_icon;
	$laity_gift_icons = array('ti-gift', 'ti-gift-filled', 'ti-heart', 'ti-heart-filled',
		'ti-sparkles', 'ti-crown', 'ti-star', 'ti-flame', 'ti-confetti', 'ti-rocket',
		'ti-plane', 'ti-car', 'ti-flower', 'ti-candy', 'ti-diamond', 'ti-coin');
	// 白名单外回退 ti-gift；个别图标若不在子集由后台下拉限制，这里再兜底常见项
	if (!in_array($laity_gift_icon, array('ti-gift', 'ti-gift-filled', 'ti-heart', 'ti-sparkles', 'ti-crown', 'ti-star', 'ti-flame'), true)) {
		$laity_gift_icon = 'ti-gift';
	}
	$laity_gift_rank = is_array($laity_gift_cfg) && isset($laity_gift_cfg['discover_rank']) ? intval($laity_gift_cfg['discover_rank']) : 53;
	if (isset($GLOBALS['lang']) && is_array($GLOBALS['lang'])) $GLOBALS['lang']['laity_gift_discover'] = $laity_gift_name;
	DiscoverService::register('laity_gift', array(
		'url' => 'laity_gift',
		'icon' => $laity_gift_icon,
		'name_lang' => 'laity_gift_discover',
		'rank' => $laity_gift_rank,
	));
}
