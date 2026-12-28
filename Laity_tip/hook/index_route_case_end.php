<?php
/**
 * 打赏插件 - 前台路由派发
 *
 * 框架的 xn_url_parse 会按 '-' 把 URL 拆段，param(0) 是第一段。
 * 我们的所有 URL 都以 laity-tip- 开头，因此 case 'laity' 会命中所有打赏路由，
 * 然后根据 param(1)='tip' + param(2) 派发到具体的 route 文件。
 *
 * URL → param 分段映射：
 *   /laity-tip-{tid}.htm                param(1)='tip',  param(2)={tid}        → thread_tip
 *   /laity-tip-open-{tid}.htm           param(1)='tip',  param(2)='open', param(3)={tid}  → laity_tip_open
 *   /laity-tip-sent{page}.htm           param(1)='tip',  param(2)='sent', param(3)={page} → laity_tip_sent
 *   /laity-tip-received{page}.htm       param(1)='tip',  param(2)='received', param(3)={page} → laity_tip_received
 *   /laity-tip-rank.htm                 param(1)='tip',  param(2)='rank'       → laity_tip_rank (总榜)
 *   /laity-tip-rank-{tid}{page}.htm     param(1)='tip',  param(2)='rank', param(3)={tid} → laity_tip_rank (单帖榜)
 *   /laity-tip-log.htm                  param(1)='tip',  param(2)='log', param(3)={page} → laity_tip_log
 *   /laity-tip-revoke-{id}.htm          param(1)='tip',  param(2)='revoke', param(3)={id} → laity_tip_revoke
 *   /laity-tip-label.htm                param(1)='tip',  param(2)='label'     → laity_tip_label (实时刷新积分名称)
 *
 * 个别 route 文件统一从 $laity_tid / $laity_pid / $laity_page / $laity_id 取值（由派发器注入）
 */

case 'laity':
    if (param(1) !== 'tip') { break; } // 不劫持其他 laity- 前缀路由
    $laity_p2 = param(2);
    $laity_p3 = param(3, '');
    $laity_p4 = param(4, '');

    $laity_route_file = null;

    if (ctype_digit((string)$laity_p2)) {
        // laity-tip-{tid} - 打赏提交
        $laity_tid = intval($laity_p2);
        $laity_pid = ctype_digit((string)$laity_p3) ? intval($laity_p3) : 0;
        $laity_route_file = 'thread_tip.php';
    } elseif ($laity_p2 === 'open' && ctype_digit((string)$laity_p3)) {
        // laity-tip-open-{tid} - 弹窗 HTML
        $laity_tid = intval($laity_p3);
        $laity_route_file = 'laity_tip_open.php';
    } elseif ($laity_p2 === 'sent') {
        // laity-tip-sent{page}
        $laity_page = ctype_digit((string)$laity_p3) ? intval($laity_p3) : 1;
        $laity_route_file = 'laity_tip_sent.php';
    } elseif ($laity_p2 === 'received') {
        $laity_page = ctype_digit((string)$laity_p3) ? intval($laity_p3) : 1;
        $laity_route_file = 'laity_tip_received.php';
    } elseif ($laity_p2 === 'rank') {
        // laity-tip-rank.htm → param(3) 为空 → 全站榜
        // laity-tip-rank-{tid}.htm → param(3) 为数字 → 单帖榜
        // laity-tip-rank-{tid}-{page}.htm → param(4) 为数字 → 单帖榜分页
        $laity_p3_raw = param(3, '');
        $laity_p4_raw = param(4, '');
        if (ctype_digit((string)$laity_p3_raw) && $laity_p3_raw !== '') {
            $laity_tid = intval($laity_p3_raw);
            $laity_page = (ctype_digit((string)$laity_p4_raw) && $laity_p4_raw !== '') ? intval($laity_p4_raw) : 1;
        } else {
            $laity_tid = 0;
            $laity_page = max(1, intval(param('page', 1)));
        }
        $laity_route_file = 'laity_tip_rank.php';
    } elseif ($laity_p2 === 'status') {
        $laity_route_file = 'laity_tip_status.php';
    } elseif ($laity_p2 === 'card' && ctype_digit((string)$laity_p3)) {
        // laity-tip-card-{tid} - 帖子打赏榜最新数据（无刷新兜底拉取，GET only）
        $laity_tid = intval($laity_p3);
        $laity_route_file = 'laity_tip_card.php';
    } elseif ($laity_p2 === 'totals') {
        // laity-tip-totals?tids=1,2,3 - 列表标题徽章实时累计（批量，GET only）
        $laity_route_file = 'laity_tip_totals.php';
    } elseif ($laity_p2 === 'label') {
        // laity-tip-label - 实时刷新积分名称（GET only）
        $laity_tid = ctype_digit((string)$laity_p3) ? intval($laity_p3) : 0;
        $laity_route_file = 'laity_tip_label.php';
    }

    if (empty($laity_route_file) || !is_file(APP_PATH . 'plugin/Laity_tip/route/' . $laity_route_file)) {
        http_404();
    }
    include _include(APP_PATH . 'plugin/Laity_tip/route/' . $laity_route_file);
    break;
