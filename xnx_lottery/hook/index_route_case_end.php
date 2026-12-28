<?php exit;
// 注册抽奖插件前台路由 case 分发
// 编译后此 case 会拼接到 index.inc.php 的 switch($route) 中
case 'lottery': include _include(APP_PATH.'plugin/xnx_lottery/route/lottery.php'); break;
