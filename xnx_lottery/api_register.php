<?php exit;
// xnx_lottery 插件 API 路由注册
// 由 PluginApiRegistry::init() 扫描已启用插件时 include 本文件
// 编译期 plugin.func.php 会自动剥掉 `<?php exit;` 开头
PluginApiRegistry::register('lottery', __DIR__ . '/api/lottery.php');
