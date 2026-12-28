<?php
!defined('DEBUG') AND exit('Access Denied.');
// 幂等升级：建表/补列/补设置键，已有 VIP 数据与配置不覆盖
include _include(APP_PATH.'plugin/wiki_vip/install.php');
