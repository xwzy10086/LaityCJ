<?php
!defined('DEBUG') AND exit('Forbidden');
// 卸载：删除绑定表与设置。卸载前请备份，删表后已绑定关系无法恢复。
global $db;
$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
try { db_exec("DROP TABLE IF EXISTS `{$pre}user_clogin_connect`"); } catch (Throwable $e) {}
try { setting_delete('clogin'); } catch (Throwable $e) {}
try { kv_delete('clogin'); } catch (Throwable $e) {}
