<?php
!defined('DEBUG') AND exit('Access Denied.');
// 卸载只删插件设置：不改回用户表自增（跳号不可逆），不删任何用户。
try { setting_delete('laity_uidstart'); } catch (Throwable $e) {}
