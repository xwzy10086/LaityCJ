<?php
!defined('DEBUG') AND exit('Access Denied.');
try{if(function_exists('setting_get')&&function_exists('setting_set')){$s=setting_get('laity_liquidbar');$d=array('enabled'=>1,'scope'=>'mobile','opacity'=>40,'blur'=>20);if(!is_array($s))setting_set('laity_liquidbar',$d);elseif(array_diff_key($d,$s))setting_set('laity_liquidbar',array_merge($d,$s));}}catch(Throwable $e){}
