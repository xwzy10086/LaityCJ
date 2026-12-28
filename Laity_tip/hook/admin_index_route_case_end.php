<?php
/**
 * 打赏插件 - 后台路由派发
 * 所有后台 URL 都以 laity-tip- 开头，$route = param(0) = 'laity'
 *
 * URL → param 分段：
 *   /admin?laity-tip-log.htm          param(1)='tip',  param(2)='log', param(3)={page}
 *   /admin?laity-tip-revoke-{id}.htm  param(1)='tip',  param(2)='revoke', param(3)={id}
 *
 * 派发器注入 $laity_page / $laity_id 后，include 相应的 route 文件
 *
 * 框架自带的 plugin-setting-{dir} 路由由 admin/route/plugin.php 接管
 * (含 CSRF、权限、xss 过滤等完整流程)，不要在此处重复接管，否则会和它冲突导致 404
 */

case 'laity':
    if (param(1) !== 'tip') { break; }
    $laity_p2 = param(2);
    $laity_p3 = param(3, 1);

    $laity_admin_file = null;

    if ($laity_p2 === 'log') {
        $laity_page = ctype_digit((string)$laity_p3) ? intval($laity_p3) : 1;
        $laity_admin_file = 'laity_tip_log.php';
    } elseif ($laity_p2 === 'revoke' && ctype_digit((string)$laity_p3)) {
        $laity_id = intval($laity_p3);
        $laity_admin_file = 'laity_tip_revoke.php';
    } elseif ($laity_p2 === 'pending' && param(3) === 'retry' && ctype_digit((string)param(4, ''))) {
        $laity_id = intval(param(4));
        $laity_admin_file = 'laity_tip_pending_retry.php';
    }

    if (empty($laity_admin_file)) { break; }
    $f = APP_PATH . 'plugin/Laity_tip/route/' . $laity_admin_file;
    if (!is_file($f)) { break; }
    include _include($f);
    break;
