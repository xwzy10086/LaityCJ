<?php
!defined('DEBUG') AND exit('Access Denied.');
// 卸载删除在线活动表与设置（活动记录无保留价值）
try{global $db;$pre=isset($db->tablepre)?$db->tablepre:'bbs_';if(function_exists('db_exec'))db_exec("DROP TABLE IF EXISTS `{$pre}laity_online`");}catch(Throwable $e){}
try{if(function_exists('setting_delete'))setting_delete('laity_online');}catch(Throwable $e){}
