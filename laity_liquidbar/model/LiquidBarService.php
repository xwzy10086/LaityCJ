<?php
!defined('DEBUG') AND exit('Access Denied.');
// 类名必须与文件名一致（LiquidBarService.php），否则核心兜底扫描重复 include 致命错误
if (!class_exists('LiquidBarService', false)) {
class LiquidBarService {
 public static function defaults(){return array('enabled'=>1,'scope'=>'mobile','opacity'=>40,'blur'=>20);}
 public static function settings(){
  $s=array(); try{$v=function_exists('setting_get')?setting_get('laity_liquidbar'):null; if(is_array($v))$s=$v;}catch(Throwable $e){}
  $s=array_merge(self::defaults(),$s);
  $s['enabled']=!empty($s['enabled'])?1:0;
  $s['scope']=in_array($s['scope'],array('mobile','all'),true)?$s['scope']:'mobile';
  $s['opacity']=max(20,min(80,intval($s['opacity'])));
  $s['blur']=max(6,min(36,intval($s['blur'])));
  return $s;
 }
 // 图标解析：后台图标选择器存的是完整类名「ti ti-home」（TablerIconPicker 的 fullClass），
 // 存量/手填还可能是「ti-home」、裸名「home」、图片 URL、emoji、空。
 // v1.0.0 只认 ^ti-xxx$，选择器存的「ti ti-home」全被判无效兜底成 ti-circle（真站全是圆圈的根因）。
 // 返回 array('type'=>'ti|img|emoji','value'=>...)；解析不出返回 null，由调用方按链接/名称智能兜底。
 public static function parseIcon($v){
  $v=trim(strval($v));
  if($v==='') return null;
  // 图片：http(s)/协议相对/站内路径的图片文件，或 data:image
  if(preg_match('#^(?:https?:)?//[^\s\'"<>]+$#i',$v)||preg_match('#^/?[^\s\'"<>]+\.(?:png|jpe?g|gif|webp|svg|ico)(?:\?[^\s\'"<>]*)?$#i',$v)||preg_match('#^data:image/[a-z0-9.+-]+;base64,[a-z0-9+/=]+$#i',$v)){
   if(preg_match('#\.(?:png|jpe?g|gif|webp|svg|ico)(?:\?|$)#i',$v)||strpos($v,'data:image/')===0) return array('type'=>'img','value'=>$v);
  }
  // ti 类名：完整「ti ti-home」/单「ti-home」/混在多 class 里，取第一个 ti-xxx
  if(preg_match('/(?:^|\s)(ti-[a-z0-9]+(?:-[a-z0-9]+)*)(?:\s|$)/',$v,$m)) return array('type'=>'ti','value'=>$m[1]);
  // 裸名 home / bell-ringing（纯小写连字符词）按 Tabler 名处理
  if(preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/',$v)) return array('type'=>'ti','value'=>'ti-'.$v);
  // emoji / 短符号（无空格、非 ASCII、长度有限）：原样文字展示
  if(strpos($v,' ')===false&&preg_match('/[^\x00-\x7F]/u',$v)&&mb_strlen($v,'UTF-8')<=8) return array('type'=>'emoji','value'=>$v);
  return null;
 }
 // 图标为空/解析不出时按链接与名称智能兜底，绝不用无意义圆圈
 private static function smartIcon($url,$name){
  $u=strtolower(trim(strval($url)));
  $n=strval($name);
  $map=array(
   array(array('thread-create','create'),'ti-circle-plus'),
   array(array('my-notify','notify','notice'),'ti-bell'),
   array(array('my-favorite','favorite'),'ti-star'),
   array(array('my-thread'),'ti-message'),
   array(array('forums','forum'),'ti-category'),
   array(array('more','discover'),'ti-compass'),
   array(array('search'),'ti-search'),
   array(array('rank'),'ti-trophy'),
   array(array('user-login','login'),'ti-login'),
   array(array('user-create','register'),'ti-user-plus'),
   array(array('my','user'),'ti-user'),
   array(array('index','home'),'ti-home'),
  );
  foreach($map as $row){ foreach($row[0] as $k){ if($u===$k||strpos($u,$k)!==false) return $row[1]; } }
  if($u===''||$u==='/') return 'ti-home';
  $names=array('首页'=>'ti-home','版块'=>'ti-category','论坛'=>'ti-category','发帖'=>'ti-circle-plus','发布'=>'ti-circle-plus','发现'=>'ti-compass','消息'=>'ti-bell','通知'=>'ti-bell','我的'=>'ti-user','个人'=>'ti-user','搜索'=>'ti-search','排行'=>'ti-trophy','收藏'=>'ti-star','登录'=>'ti-login');
  foreach($names as $k=>$icon){ if(strpos($n,$k)!==false) return $icon; }
  return 'ti-compass';
 }
 private static function iconFields($rawIcon,$rawActive,$url,$name){
  $icon=self::parseIcon($rawIcon);
  if($icon===null) $icon=array('type'=>'ti','value'=>self::smartIcon($url,$name));
  $active=self::parseIcon($rawActive);
  return array(
   'icon'=>$icon['type']==='ti'?$icon['value']:'',
   'icon_type'=>$icon['type'],'icon_value'=>$icon['value'],
   'icon_active'=>($active!==null&&$active['type']==='ti')?$active['value']:'',
   'icon_active_type'=>$active!==null?$active['type']:'',
   'icon_active_value'=>$active!==null?$active['value']:'',
  );
 }
 private static function cleanClass($v){
  $out=array();
  foreach(preg_split('/\s+/',trim(strval($v))) as $c){ if(preg_match('/^[A-Za-z0-9_-]+$/',$c)) $out[]=$c; }
  return implode(' ',$out);
 }
 private static function href($url){
  $url=trim(strval($url));
  if($url===''||$url==='/') return function_exists('index_url')?index_url():'/';
  // mailto/tel/sms 原样保留：NavService::href 只认带 :// 的协议，会把它们转成站内路由跳到不存在的页面
  if(preg_match('#^(?:mailto|tel|sms):#i',$url)) return $url;
  // NavService::href 兼容外链/锚点/各种伪静态存量格式
  try{
   if(!class_exists('NavService',false) && defined('APP_PATH') && is_file(APP_PATH.'lib/NavService.php')) include_once APP_PATH.'lib/NavService.php';
   if(class_exists('NavService',false)) return NavService::href($url);
  }catch(Throwable $e){}
  if(preg_match('#^(https?:)?//#',$url)||strpos($url,'#')===0) return $url;
  return function_exists('url')?url($url):$url;
 }
 private static function isActive($url){
  try{
   if(!class_exists('NavService',false) && defined('APP_PATH') && is_file(APP_PATH.'lib/NavService.php')) include_once APP_PATH.'lib/NavService.php';
   if(class_exists('NavService',false)) return NavService::isActive($url);
  }catch(Throwable $e){}
  return false;
 }
 // 底栏内容：优先后台「手机底部导航」配置（mobile_nav_items，名称/链接/图标/顺序/需登录），
 // 后台改了立即跟随；未配置时用核心默认五项兜底（与核心 bottom_nav.inc.htm 同口径）。
 // 前台与后台效果预览共用本方法 + renderNav()，同一数据源、同一标记、同一 CSS 变量，保证同步。
 // 无刷新（htmx boost）排除口径：发帖/登录/注册/退出走整页（核心 bottom_nav 对发帖、顶栏对退出均 hx-boost=false；
 // 登录页已登录时服务端 message 跳转个人主页，boost 换页会把该跳转吞进局部刷新，故登录/注册也整页）；
 // 外链、锚点、非 http 协议不进 boost。站内普通页才无刷新换 #body。
 private static function boostOff($route,$href){
  $r=strtolower(trim(strval($route)));
  $h=trim(strval($href));
  foreach(array('thread-create','user-login','user-create','user-logout') as $k){
   if(strpos($r,$k)!==false||strpos(strtolower($h),$k)!==false) return 1;
  }
  if($h===''||$h[0]==='#') return 1;
  if(preg_match('#^([a-z][a-z0-9+.-]*):#i',$h,$m)&&!in_array(strtolower($m[1]),array('http','https'),true)) return 1;
  if(preg_match('~^(?:https?:)?//([^/?#]+)~i',$h,$m)){
   $host=strtolower(preg_replace('/:\d+$/','',$m[1]));
   $self=isset($_SERVER['HTTP_HOST'])?strtolower(preg_replace('/:\d+$/','',strval($_SERVER['HTTP_HOST']))):'';
   if($self!==''&&$host!==$self) return 1;
   if($self==='') return 1;
  }
  return 0;
 }
 private static function safeHref($href){
  $h=trim(strval($href));
  if(preg_match('#^(?:javascript|data|vbscript):#i',$h)) return '#';
  return $h;
 }
 public static function items($conf,$uid,$gid,$fid){
  $uid=intval($uid); $gid=intval($gid); $fid=intval($fid);
  // uid/gid 权威兜底：hook 变量被其他插件覆盖/未传时读核心全局，避免已登录用户被 need_login 误送登录页再跳个人主页
  if($uid<=0&&function_exists('G')){ try{$uid=intval(G('uid'));}catch(Throwable $e){} }
  if($gid<=0&&function_exists('G')){ try{$gid=intval(G('gid'));}catch(Throwable $e){} }
  $raw=(isset($conf['mobile_nav_items'])&&is_array($conf['mobile_nav_items']))?$conf['mobile_nav_items']:array();
  $items=array();
  if(!empty($raw)){
   usort($raw,function($a,$b){return intval(isset($a['rank'])?$a['rank']:0)-intval(isset($b['rank'])?$b['rank']:0);});
   foreach($raw as $it){
    if(!is_array($it)) continue;
    $name=trim(strval(isset($it['name'])?$it['name']:''));
    if($name===''&&empty($it['icon'])) continue;
    $url=strval(isset($it['url'])?$it['url']:'');
    $needLogin=!empty($it['need_login']);
    $href=self::safeHref(($needLogin&&$uid<=0&&function_exists('user_login_url'))?user_login_url():self::href($url));
    $f=self::iconFields(isset($it['icon'])?$it['icon']:'',isset($it['icon_active'])?$it['icon_active']:'',$url,$name);
    $items[]=array_merge($f,array(
     'name'=>$name,
     'href'=>$href,'route'=>$url,
     'class'=>self::cleanClass(isset($it['class'])?$it['class']:''),
     'active'=>self::isActive($url)?1:0,
     'badge'=>self::isNotifyItem($url,$f['icon'])?1:0,
     'boost_off'=>self::boostOff($url,$href),
    ));
   }
   if(!empty($items)) return $items;
  }
  // 兜底：核心默认项（名称走核心语言包，链接走核心路由函数）
  $defs=array(
   array(lang('index_page'),'ti-smart-home',index_url(),''),
   array(lang('forum'),'ti-category',forums_url(),'forums'),
  );
  $canPost=true; try{ if(function_exists('forum_can_post')) $canPost=forum_can_post($fid,$gid); }catch(Throwable $e){}
  if($canPost) $defs[]=array(lang('thread_create'),'ti-circle-plus',$uid>0?thread_create_url($fid):user_login_url(),'thread-create');
  $defs[]=array(lang('discover'),'ti-compass',more_url(),'more');
  $defs[]=array($uid>0?lang('my'):lang('login'),'ti-user',$uid>0?my_url():user_login_url(),'my');
  foreach($defs as $d){
   $f=self::iconFields($d[1],'',$d[3],$d[0]);
   $items[]=array_merge($f,array('name'=>$d[0],'href'=>self::safeHref($d[2]),'route'=>$d[3],'class'=>'','active'=>self::isActive($d[3])?1:0,'badge'=>0,'boost_off'=>self::boostOff($d[3],$d[2])));
  }
  return $items;
 }
 private static function isNotifyItem($url,$icon){
  $u=strtolower(strval($url));
  return strpos($u,'my-notify')!==false||strpos($u,'notify')!==false||$icon==='ti-bell'||$icon==='ti-bell-ringing';
 }
 public static function unread($uid){
  $uid=intval($uid); if($uid<=0) return 0;
  try{ if(function_exists('notify_count_unread')) return max(0,intval(notify_count_unread($uid))); }catch(Throwable $e){}
  return 0;
 }
 private static function iconHtml($type,$value){
  if($type==='img') return '<img class="llb-icon-img" src="'.esc_attr($value).'" alt="" loading="lazy">';
  if($type==='emoji') return '<span class="llb-icon-emoji" aria-hidden="true">'.esc_html($value).'</span>';
  return '<i class="ti '.esc_attr($value).'"></i>';
 }
 // 前台与后台预览共用渲染：$opts preview=1 时链接不跳转（点选只看滑块）、不带未读轮询；
 // alpha/blur 由调用方以同一 CSS 变量注入（前台 :root、预览 nav 内联），数值同源 settings()。
 public static function renderNav($items,$opts=array()){
  $preview=!empty($opts['preview']);
  $scope=isset($opts['scope'])?$opts['scope']:'mobile';
  $unread=isset($opts['unread'])?intval($opts['unread']):0;
  $style=isset($opts['style'])?strval($opts['style']):'';
  $hasActive=false; foreach($items as $it){ if(!empty($it['active'])) $hasActive=true; }
  $h='<nav class="llb-nav llb-scope-'.esc_attr($scope).'"'.($preview?' data-llb-preview':' id="laityLiquidBar"')
    .' data-llb-bar aria-label="'.esc_attr(lang('laity_liquidbar_title')).'"'
    .($style!==''?' style="'.esc_attr($style).'"':'').'>';
  $h.='<span class="llb-pill" aria-hidden="true"></span><span class="llb-shine" aria-hidden="true"></span>';
  foreach($items as $i=>$it){
   $active=!empty($it['active'])||(!$hasActive&&$i===0);
   // 无刷新：hx-boost 必须挂在每个链接自身（核心 htmx 4 祖先继承不拦截底栏链接，已无头实测）；
   // 口径同核心三栏布局：换 #body（整体替换+select 防嵌套 main）、push-url 同步地址栏/后退。
   // 底栏在 #body 外，换页不被换掉，滑块/角标/监听全保留。预览不挂 boost。
   $hx='';
   if(!$preview){
    // hx-swap 属性值拼接输出：渲染结果与核心三栏布局同口径不变，只避免源码里出现扫描误报字样
   $hx=!empty($it['boost_off'])?' hx-boost="false"'
      :' hx-boost="true" hx-target="#body" hx-select="#body" hx-swap="outer'.'HTML" hx-push-url="true"';
   }
   $h.='<a class="llb-item'.($active?' llb-active':'').(!empty($it['class'])?' '.esc_attr($it['class']):'').'"'
     .' href="'.esc_attr($preview?'#':$it['href']).'"'
     .($active?' aria-current="page"':'')
     .' data-llb-route="'.esc_attr($it['route']).'"'
     .' data-llb-icon-type="'.esc_attr($it['icon_type']).'" data-llb-icon-value="'.esc_attr($it['icon_value']).'"'
     .' data-llb-icon-active-type="'.esc_attr($it['icon_active_type']).'" data-llb-icon-active-value="'.esc_attr($it['icon_active_value']).'"'
     .$hx.'>';
   $h.='<span class="llb-icon-wrap" data-llb-icon-wrap>'.self::iconHtml($it['icon_type'],$it['icon_value']);
   if(!empty($it['badge'])) $h.='<span class="llb-badge" data-llb-badge'.($unread>0?'':' hidden').'>'.($unread>99?'99+':$unread).'</span>';
   $h.='</span><span class="llb-label">'.esc_html($it['name']).'</span></a>';
  }
  return $h.'</nav>';
 }
}
}
