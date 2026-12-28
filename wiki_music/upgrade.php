<?php
!defined('DEBUG') AND exit('Forbidden');
try {
	$s = setting_get('wiki_music');
	if (!is_array($s)) {
		// 不依赖可能已加载的旧版类方法
		setting_set('wiki_music', array('enabled' => 1, 'src_song' => 1, 'src_playlist' => 1, 'src_kuwo' => 1, 'src_mp3' => 1, 'lyric' => 1, 'autoplay' => 0, 'groups' => array()));
	} elseif (isset($s['api_template'])) {
		// v1.4.1 删除自定义 API：清掉旧设置
		unset($s['api_template']);
		setting_set('wiki_music', $s);
	}
} catch (Throwable $e) {}
