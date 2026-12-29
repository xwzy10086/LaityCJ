<?php
!defined('DEBUG') AND exit('Access Denied.');
(!isset($gid) || $gid != 1) AND message(-1, lang('laity_liquidbar_no_perm'));
global $uid;
if(isset($method) && $method=='POST'){
 if(class_exists('CsrfService')) CsrfService::check();
 $scope=strval(param('scope','mobile'));
 if(!in_array($scope,array('mobile','all'),true))$scope='mobile';
 $s=array(
  'enabled'=>param('enabled',0)?1:0,
  'scope'=>$scope,
  'opacity'=>max(20,min(80,intval(param('opacity',40)))),
  'blur'=>max(6,min(36,intval(param('blur',20)))),
 );
 $r=false;try{$r=setting_set('laity_liquidbar',$s);}catch(Throwable $e){}
 if($r===false)message(-1,lang('laity_liquidbar_save_fail'));
 // 回读校验，写不进去不报成功
 $back=null;try{$back=setting_get('laity_liquidbar');}catch(Throwable $e){}
 if(!is_array($back)||intval(isset($back['enabled'])?$back['enabled']:-1)!==$s['enabled']||intval($back['opacity'])!==$s['opacity']||intval($back['blur'])!==$s['blur']||strval($back['scope'])!==$s['scope'])message(-1,lang('laity_liquidbar_save_fail'));
 try{if(function_exists('admin_log_create'))admin_log_create('laity_liquidbar_save','plugin','laity_liquidbar','管理员（UID '.intval($uid).'）保存液态玻璃底栏设置：'.($s['enabled']?'已开启':'已关闭').'，显示范围 '.($s['scope']==='all'?'手机和电脑':'仅手机').'，不透明度 '.$s['opacity'].'%，模糊 '.$s['blur'].'px');}catch(Throwable $e){}
 message(0,lang('laity_liquidbar_saved'),array('settings'=>$s));
}
$llb_s=class_exists('LiquidBarService',false)?LiquidBarService::settings():array('enabled'=>1,'scope'=>'mobile','opacity'=>40,'blur'=>20);
// 预览与前台同源：同一 items() 数据（后台手机底部导航）+ 同一 renderNav() 标记
$llb_items=array();
try{ if(class_exists('LiquidBarService',false)) $llb_items=LiquidBarService::items(isset($conf)?$conf:array(),isset($uid)?$uid:0,isset($gid)?$gid:0,isset($fid)?$fid:0); }catch(Throwable $llb_e){}
$llb_unread=0;
try{ if(class_exists('LiquidBarService',false)) $llb_unread=LiquidBarService::unread(isset($uid)?$uid:0); }catch(Throwable $llb_e2){}
$llb_csrf=class_exists('CsrfService')?CsrfService::getToken():'';
include _include(APP_PATH.'plugin/laity_liquidbar/setting.htm');
