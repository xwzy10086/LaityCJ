<?php
!defined('DEBUG') AND exit('Forbidden');
// 卸载：删除插件设置。帖子里的音乐短代码保留，重新安装后可继续播放。
try { setting_delete('wiki_music'); } catch (Throwable $e) {}
