<?php exit;
// 注册打赏插件相关路由到路由表
// URL 第一段统一为 "laity" + "-tip"，由 index_route_case_end.php 中的 case 'laity' 派发
$routes['laity_tip']              = 'laity-tip-{tid}';
$routes['laity_tip_open']         = 'laity-tip-open-{tid}';
$routes['laity_tip_sent']         = 'laity-tip-sent';
$routes['laity_tip_sent_page']    = 'laity-tip-sent-{page}';
$routes['laity_tip_received']     = 'laity-tip-received';
$routes['laity_tip_received_page']= 'laity-tip-received-{page}';
$routes['laity_tip_rank']         = 'laity-tip-rank';
$routes['laity_tip_thread_rank']  = 'laity-tip-rank-{tid}';
// 以下三条为后台路由（admin 派发器处理），注册仅供后台 route_url 生成链接，前台访问 404
$routes['laity_tip_log']          = 'laity-tip-log';
$routes['laity_tip_revoke']       = 'laity-tip-revoke-{id}';
$routes['laity_tip_label']       = 'laity-tip-label-{tid}';
$routes['laity_tip_status']      = 'laity-tip-status';
$routes['laity_tip_pending_retry'] = 'laity-tip-pending-retry-{id}';
