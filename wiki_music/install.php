<?php
!defined('DEBUG') AND exit('Forbidden');
try {
	if (!class_exists('WikiMusicService', false)) include_once APP_PATH.'plugin/wiki_music/model/WikiMusicService.php';
	if (!setting_get('wiki_music')) setting_set('wiki_music', WikiMusicService::defaults());
} catch (Throwable $e) {}
