<?php
!defined('DEBUG') AND exit('Forbidden');
// 卸载：删除免费次数表与设置（私信记录在核心通知表内，保留不动）。卸载前请备份。
global $db;
$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
try { db_exec("DROP TABLE IF EXISTS `{$pre}notice_freetimes`"); } catch (Throwable $e) {}
try { setting_delete('ax_notice_sx'); } catch (Throwable $e) {}
