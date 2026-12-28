<?php
!defined('DEBUG') AND exit('Access Denied.');
(!isset($gid) || $gid != 1) AND message(-1, lang('laity_online_no_perm'));
global $uid;
if(isset($method) && $method=='POST'){
 if(class_exists('CsrfService')) CsrfService::check();
 $minutes=intval(param('minutes',5));
 if(!in_array($minutes,array(1,3,5,10,15),true))$minutes=5;
 $size=max(6,min(16,intval(param('dot_size',10))));
 $color=strval(param('dot_color','#22c55e'));
 if(!preg_match('/^#[0-9a-fA-F]{6}$/',$color))$color='#22c55e';
 $s=array('enabled'=>param('enabled',0)?1:0,'minutes'=>$minutes,'dot_size'=>$size,'dot_color'=>$color);
 $r=false;try{$r=setting_set('laity_online',$s);}catch(Throwable $e){}
 if($r===false)message(-1,lang('laity_online_save_fail'));
 try{if(function_exists('admin_log_create'))admin_log_create('laity_online_save','plugin','laity_online','管理员（UID '.intval($uid).'）保存在线绿点设置：'.($s['enabled']?'已开启':'已关闭').'，最近 '.$minutes.' 分钟有活动判定为在线，绿点大小 '.$size.'px，颜色 '.$color);}catch(Throwable $e){}
 message(0,lang('laity_online_saved'),array('settings'=>$s));
}
$lo_s=class_exists('OnlineService',false)?OnlineService::settings():array('enabled'=>1,'minutes'=>5,'dot_size'=>10,'dot_color'=>'#22c55e');
$lo_csrf=class_exists('CsrfService')?CsrfService::getToken():'';
include _include(APP_PATH.'plugin/laity_online/setting.htm');
