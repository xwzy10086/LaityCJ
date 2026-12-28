<?php
!defined('DEBUG') AND exit('Access Denied.');
(!isset($gid) || $gid != 1) AND message(-1, lang('wiki_music_no_perm'));
global $uid, $conf, $grouplist;
if (!class_exists('WikiMusicService', false)) include_once APP_PATH . 'plugin/wiki_music/model/WikiMusicService.php';

if (isset($method) && $method == 'POST') {
	if (class_exists('CsrfService')) CsrfService::check();
	if (param('action', '') == 'save') {
		$in = array('groups' => (array)param('groups', array()));
		foreach (array('enabled', 'src_song', 'src_playlist', 'src_kuwo', 'src_mp3', 'lyric', 'autoplay') as $k) {
			$in[$k] = param($k, 0) ? 1 : 0;
		}
		$r = WikiMusicService::saveSettings($in);
		if ($r === false || !is_array($r) || intval($r['enabled']) !== $in['enabled']
			|| intval($r['src_song']) !== $in['src_song'] || intval($r['src_playlist']) !== $in['src_playlist']
			|| intval($r['src_kuwo']) !== $in['src_kuwo'] || intval($r['src_mp3']) !== $in['src_mp3']) {
			message(-1, lang('wiki_music_save_fail'));
		}
		try { if (function_exists('admin_log_create')) admin_log_create('wiki_music_save', 'plugin', 'wiki_music', lang('wiki_music_log_save')); } catch (Throwable $e) {}
		message(0, lang('wiki_music_saved'));
	}
	message(-1, lang('wiki_music_unknown'));
}
$wm_settings = WikiMusicService::settings();
$wm_csrf = class_exists('CsrfService') ? CsrfService::getToken() : '';
$wm_base = isset($conf['base_path']) ? $conf['base_path'] : '';
$wm_url = url('plugin-setting-wiki_music');
$wm_groups = array();
if (isset($grouplist) && is_array($grouplist)) {
	foreach ($grouplist as $g) {
		if (!empty($g['gid'])) $wm_groups[] = $g;
	}
}
if (empty($wm_groups) && function_exists('group_list_cache')) {
	try {
		foreach ((array)group_list_cache() as $g) if (!empty($g['gid'])) $wm_groups[] = $g;
	} catch (Throwable $e) {}
}
include _include(APP_PATH . 'plugin/wiki_music/setting.htm');
