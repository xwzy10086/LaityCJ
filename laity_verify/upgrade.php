<?php
!defined('DEBUG') AND exit('Access Denied.');
// 幂等升级：建表 IF NOT EXISTS + 补缺失设置键 + 补默认类型，已有数据不覆盖
include _include(APP_PATH.'plugin/laity_verify/install.php');
