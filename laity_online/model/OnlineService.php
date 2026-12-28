<?php
!defined('DEBUG') AND exit('Access Denied.');
// 类名必须与文件名一致（OnlineService.php）：核心兜底扫描按文件名判 class_exists，
// 不一致会重复 include 本文件导致 Cannot declare class fatal（v1.0.0 服务器错误根因）
if (!class_exists('OnlineService', false)) {
class OnlineService {
 public static function defaults(){return array('enabled'=>1,'minutes'=>5,'dot_size'=>10,'dot_color'=>'#22c55e');}
 public static function settings(){
  $s=array(); try{$v=function_exists('setting_get')?setting_get('laity_online'):null; if(is_array($v))$s=$v;}catch(Throwable $e){}
  $s=array_merge(self::defaults(),$s);
  $s['enabled']=!empty($s['enabled'])?1:0;
  $s['minutes']=in_array(intval($s['minutes']),array(1,3,5,10,15),true)?intval($s['minutes']):5;
  $s['dot_size']=max(6,min(16,intval($s['dot_size'])));
  if(!preg_match('/^#[0-9a-fA-F]{6}$/',strval($s['dot_color'])))$s['dot_color']='#22c55e';
  return $s;
 }
 public static function table(){global $db;$p=isset($db->tablepre)?$db->tablepre:'bbs_';if(!preg_match('/^[A-Za-z0-9_]*$/',$p))$p='bbs_';return $p.'laity_online';}
 public static function ensureTable(){
  try{if(function_exists('db_exec'))db_exec("CREATE TABLE IF NOT EXISTS `".self::table()."` (`uid` int(11) unsigned NOT NULL,`last_active` int(11) unsigned NOT NULL DEFAULT '0',PRIMARY KEY (`uid`),KEY `last_active` (`last_active`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");}catch(Throwable $e){}
 }
 // 节流写库：50 秒内重复心跳不真正更新
 public static function heartbeat($uid){
  $uid=intval($uid); if($uid<=0)return false;
  $s=self::settings(); if(empty($s['enabled']))return false;
  $now=time();
  try{
   db_exec_prepared("INSERT INTO `".self::table()."` (`uid`,`last_active`) VALUES (?,?) ON DUPLICATE KEY UPDATE `last_active`=IF(`last_active`<? ,?,`last_active`)",array($uid,$now,$now-50,$now));
   return true;
  }catch(Throwable $e){self::ensureTable();return false;}
 }
 // 只返回在线布尔，绝不暴露最后活动时间；同时兼顾核心 session 表（db 驱动时）作为补充信号
 public static function onlineMap($uids){
  $out=array();$clean=array();
  foreach((array)$uids as $u){$u=intval($u);if($u>0)$clean[$u]=$u;}
  $clean=array_slice(array_values($clean),0,200);
  foreach($clean as $u)$out[strval($u)]=false;
  if(!$clean)return $out;
  $s=self::settings(); if(empty($s['enabled']))return $out;
  $since=time()-intval($s['minutes'])*60;
  $ph=implode(',',array_fill(0,count($clean),'?'));
  try{
   $rows=db_sql_find_prepared("SELECT `uid` FROM `".self::table()."` WHERE `uid` IN ($ph) AND `last_active`>=?",array_merge($clean,array($since)));
   foreach((array)$rows as $r)$out[strval(intval($r['uid']))]=true;
  }catch(Throwable $e){self::ensureTable();}
  // 核心 session（仅 db 驱动有表数据）补充：刚登录还没心跳的用户也能亮
  try{
   global $db;$p=isset($db->tablepre)?$db->tablepre:'bbs_';if(!preg_match('/^[A-Za-z0-9_]*$/',$p))$p='bbs_';
   $rows=db_sql_find_prepared("SELECT DISTINCT `uid` FROM `{$p}session` WHERE `uid` IN ($ph) AND `last_date`>=?",array_merge($clean,array($since)));
   foreach((array)$rows as $r)if(intval($r['uid'])>0)$out[strval(intval($r['uid']))]=true;
  }catch(Throwable $e){}
  return $out;
 }
 public static function dotHtml($uid){
  $uid=intval($uid);if($uid<=0)return '';
  $s=self::settings();if(empty($s['enabled']))return '';
  return '<span class="laity-online-dot" data-laity-online-uid="'.$uid.'" hidden aria-hidden="true"></span>';
 }
}
}
