<?php exit;
// 注册抽奖插件前台路由到 $routes 数组
// 编译后此行会拼接到 route_table() 函数内，可直接修改 $routes
$routes['lottery'] = 'lottery-{action}';
