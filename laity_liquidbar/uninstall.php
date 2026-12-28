<?php
!defined('DEBUG') AND exit('Access Denied.');
// 卸载删除本插件设置（底栏内容在后台导航设置里，不受影响）
try{if(function_exists('setting_delete'))setting_delete('laity_liquidbar');}catch(Throwable $e){}
