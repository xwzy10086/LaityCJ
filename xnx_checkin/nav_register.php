<?php
!defined('DEBUG') AND exit('Access Denied');

// ponytail: 由 NavService::ensureRegistered() 在首次访问注册表前 include
// 插件自注册到顶部/左侧/手机导航，避免修改系统核心文件 lib/NavService.php
NavService::register('xnx_checkin', array(
    'position'  => array('top', 'side', 'mobile'),
    'url'        => 'xnx_checkin',
    'icon'       => 'ti-calendar-check',
    'name_lang'  => 'nav_plugin_name_checkin',
    'rank'       => 110,
));
