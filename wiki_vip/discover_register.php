<?php
!defined('DEBUG') AND exit('Access Denied.');
if (class_exists('DiscoverService', false)) {
	$wv_cfg = function_exists('setting_get') ? setting_get('wiki_vip') : null;
	$wv_on = !is_array($wv_cfg) || !isset($wv_cfg['enabled']) || !empty($wv_cfg['enabled']);
	if ($wv_on) {
		DiscoverService::register('wiki_vip', array(
			'url' => 'wiki_vip', 'icon' => 'ti-crown',
			'name_lang' => 'wiki_vip_discover', 'rank' => 40,
		));
	}
}
