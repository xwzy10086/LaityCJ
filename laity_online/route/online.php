<?php
!defined('DEBUG') AND exit('Access Denied.');
// 无前台页面/入口：只提供心跳与批量在线查询两个 POST 接口
if(!isset($method) || $method!='POST') message(-1,lang('laity_online_no_page'));
if(class_exists('CsrfService')) CsrfService::check();
$op=param('op','');
if($op==='heartbeat'){
 if(empty($uid)) message(0,'ok',array('online'=>false));
 message(0,'ok',array('online'=>class_exists('OnlineService',false)?OnlineService::heartbeat($uid):false));
}
if($op==='status'){
 $raw=param('uids','');$uids=array();
 foreach(explode(',',strval($raw)) as $u){$u=intval(trim($u));if($u>0)$uids[]=$u;}
 message(0,'ok',array('map'=>class_exists('OnlineService',false)?OnlineService::onlineMap($uids):array()));
}
message(-1,lang('laity_online_unknown'));
