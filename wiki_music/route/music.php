<?php
!defined('DEBUG') AND exit('Access Denied.');
if (!class_exists('WikiMusicService', false)) include_once APP_PATH . 'plugin/wiki_music/model/WikiMusicService.php';

global $uid, $gid, $conf;
$action = param(1, '');
$s = WikiMusicService::settings();

if ($action === 'resolve') {
	if (empty($s['enabled'])) message(-1, lang('wiki_music_closed'));
	if (isset($method) && $method !== 'POST') message(-1, lang('wiki_music_unknown'));
	if (class_exists('CsrfService')) CsrfService::check();
	$type = param('type', '');
	$value = trim((string)param('value', '', false));
	if (!in_array($type, WikiMusicService::types(), true)) message(-1, lang('wiki_music_bad_value'));
	$n = WikiMusicService::normalizeInput($type, $value);
	if (empty($n['ok'])) message(-1, lang($n['error']));
	if (!WikiMusicService::sourceEnabled($s, $n['type'])) message(-1, lang('wiki_music_source_closed'));
	$type = $n['type'];
	$value = $n['value'];
	$tracks = WikiMusicService::resolve($type, $value, $s);
	if (empty($tracks)) message(-1, lang('wiki_music_resolve_fail'));
	$base = isset($conf['base_path']) ? $conf['base_path'] : '';
	foreach ($tracks as &$t) {
		if (empty($t['cover'])) $t['cover'] = $base . '/plugin/wiki_music/img/mp3.jpg';
		if (!isset($t['lrc'])) $t['lrc'] = '';
	}
	unset($t);
	message(0, 'ok', array('tracks' => $tracks, 'autoplay' => !empty($s['autoplay']) ? 1 : 0,
		'lyric' => !empty($s['lyric']) ? 1 : 0));
}
// 歌单切歌懒加载单曲歌词
if ($action === 'lyric') {
	if (empty($s['enabled']) || empty($s['lyric'])) message(-1, lang('wiki_music_closed'));
	if (isset($method) && $method !== 'POST') message(-1, lang('wiki_music_unknown'));
	if (class_exists('CsrfService')) CsrfService::check();
	if (!WikiMusicService::sourceEnabled($s, 'playlist') && !WikiMusicService::sourceEnabled($s, 'song')) {
		message(-1, lang('wiki_music_source_closed'));
	}
	$id = preg_replace('/\D+/', '', (string)param('id', ''));
	if ($id === '' || strlen($id) > 20) message(-1, lang('wiki_music_bad_value'));
	message(0, 'ok', array('lrc' => WikiMusicService::neteaseLyricById($id)));
}
message(-1, lang('wiki_music_unknown'));
