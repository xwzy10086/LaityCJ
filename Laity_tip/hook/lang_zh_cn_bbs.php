<?php
// 打赏插件语言包
// 框架 lang() 使用 {key} 占位符（不是 %s），安全校验只允许空行/<?php///$lang 赋值

$lang['laity_tip_btn']                 = '打赏';
$lang['laity_tip_btn_tip']             = '为这个帖子打赏';
$lang['laity_tip_title']               = '打赏';
$lang['laity_tip_amount']              = '打赏金额';
$lang['laity_tip_message']             = '留言';
$lang['laity_tip_message_ph']          = '留下你想对作者说的话（可选）';
$lang['laity_tip_balance']             = '当前余额：{balance}';
$lang['laity_tip_balance_short']       = '余额';
$lang['laity_tip_confirm']             = '立即打赏';
$lang['laity_tip_sending']             = '打赏中…';
$lang['laity_tip_cancel']              = '取消';
$lang['laity_tip_preset_label']         = '快捷金额（点击选择）';
$lang['laity_tip_custom']              = '自定义';
$lang['laity_tip_leaderboard']         = '打赏榜';
$lang['laity_tip_total']               = '共 {count} 次打赏，累计 {total} {label}';
$lang['laity_tip_view_all']            = '查看全部';
$lang['laity_tip_title_total']        = '累计打赏 {total} {label}';
$lang['laity_tip_no_records']          = '暂无打赏';
$lang['laity_tip_received_total']      = '本帖赞赏收入：{total}';
$lang['laity_tip_received_total_label'] = '本帖赞赏收入';
$lang['laity_tip_send_success']        = '打赏成功';
$lang['laity_tip_send_failed']         = '打赏失败';
$lang['laity_tip_disabled']            = '打赏功能未开启';
$lang['laity_tip_login_required']      = '请先登录';
$lang['laity_tip_self_not_allowed']    = '不能给自己打赏';
$lang['laity_tip_group_not_allowed']   = '您所在用户组不能打赏';
$lang['laity_tip_receiver_not_found']  = '被打赏人不存在';
$lang['laity_tip_receiver_group_not_allowed'] = '被打赏人所在用户组不允许接收打赏';
$lang['laity_tip_thread_not_found']    = '帖子不存在';
$lang['laity_tip_thread_locked']       = '帖子已锁定，不能打赏';
$lang['laity_tip_thread_too_new']      = '帖子发布 {min} 分钟内不能被打赏';
$lang['laity_tip_amount_too_small']    = '打赏金额不能小于 {min}';
$lang['laity_tip_amount_too_large']    = '打赏金额不能大于 {max}';
$lang['laity_tip_daily_limit_exceed']  = '今日累计打赏已达上限 {limit}';
$lang['laity_tip_cooldown']            = '请等待 {seconds} 秒后再试';
$lang['laity_tip_insufficient_balance'] = '余额不足';
$lang['laity_tip_deduct_failed']       = '扣款失败';
$lang['laity_tip_increase_failed']     = '入账失败';
$lang['laity_tip_record_failed']       = '记录写入失败';
$lang['laity_tip_refund_failed']       = '退款失败';
$lang['laity_tip_revoke_deduct_failed'] = '扣回失败';
$lang['laity_tip_update_failed']       = '更新记录失败';
$lang['laity_tip_not_found']           = '记录不存在';
$lang['laity_tip_already_revoked']     = '该记录已撤销';
$lang['laity_tip_notify_content']      = '{user} 打赏了你的帖子《{subject}》 {amount} {label}';
$lang['laity_tip_notify_message']      = '，留言：{message}';
$lang['laity_tip_notify_subject_fallback'] = '未命名帖子';
$lang['laity_tip_notify_label'] = '打赏通知';
$lang['laity_tip_message_too_long']    = '留言最多 {max} 字';
$lang['laity_tip_credit_label']        = '积分';
$lang['laity_tip_credits_name_default']= '积分';
$lang['laity_tip_golds_name_default']  = '金币';
$lang['laity_tip_rmbs_name_default']   = '人民币';
// 积分记录事件语言包
// 格式：{credit_type}_event_{event_key}，框架积分记录页按 event 字段自动 lang()
$lang['credits_event_laity_tip_send']            = '打赏帖子';
$lang['golds_event_laity_tip_send']              = '打赏帖子';
$lang['rmbs_event_laity_tip_send']               = '打赏帖子';

$lang['credits_event_laity_tip_receive']         = '帖子收到打赏';
$lang['golds_event_laity_tip_receive']           = '帖子收到打赏';
$lang['rmbs_event_laity_tip_receive']            = '帖子收到打赏';

$lang['credits_event_laity_tip_send_rollback']   = '打赏回滚';
$lang['golds_event_laity_tip_send_rollback']     = '打赏回滚';
$lang['rmbs_event_laity_tip_send_rollback']      = '打赏回滚';

$lang['credits_event_laity_tip_receive_rollback']= '打赏入账回滚';
$lang['golds_event_laity_tip_receive_rollback']  = '打赏入账回滚';
$lang['rmbs_event_laity_tip_receive_rollback']   = '打赏入账回滚';

$lang['credits_event_laity_tip_revoke_refund']   = '打赏撤销退款';
$lang['golds_event_laity_tip_revoke_refund']     = '打赏撤销退款';
$lang['rmbs_event_laity_tip_revoke_refund']      = '打赏撤销退款';

$lang['credits_event_laity_tip_revoke_deduct']   = '打赏撤销扣回';
$lang['golds_event_laity_tip_revoke_deduct']     = '打赏撤销扣回';
$lang['rmbs_event_laity_tip_revoke_deduct']      = '打赏撤销扣回';

$lang['credits_event_laity_tip_revoke_refund_rollback'] = '打赏撤销退款回滚';
$lang['golds_event_laity_tip_revoke_refund_rollback']   = '打赏撤销退款回滚';
$lang['rmbs_event_laity_tip_revoke_refund_rollback']    = '打赏撤销退款回滚';

// 路由 / 列表
$lang['laity_tip_route_sent']          = '我发出的打赏';
$lang['laity_tip_route_received']      = '我收到的打赏';
$lang['laity_tip_route_rank']          = '打赏排行榜';
$lang['laity_tip_route_log']           = '打赏记录';

$lang['laity_tip_col_from']            = '打赏人';
$lang['laity_tip_col_to']              = '被打赏人';
$lang['laity_tip_col_thread']          = '帖子';
$lang['laity_tip_col_amount']          = '金额';
$lang['laity_tip_col_message']         = '留言';
$lang['laity_tip_col_time']            = '时间';
$lang['laity_tip_col_status']          = '状态';
$lang['laity_tip_col_action']          = '操作';
$lang['laity_tip_col_user']            = '用户';

$lang['laity_tip_status_active']       = '有效';
$lang['laity_tip_status_revoked']      = '已撤销';

$lang['laity_tip_rank_sender']         = '单帖打赏榜';
$lang['laity_tip_rank_receiver']       = '全站达人榜';
$lang['laity_tip_rank_empty']          = '暂无数据';
$lang['laity_tip_rank_index']          = '排名';
$lang['laity_tip_rank_tab_thread']     = '单帖打赏榜';
$lang['laity_tip_rank_tab_user']       = '全站达人榜';
$lang['laity_tip_nav_tip']             = '打赏记录';

// 后台
$lang['laity_tip_admin_settings']      = '打赏设置';
$lang['laity_tip_admin_settings_brief'] = '配置打赏功能、积分类型、限制参数、防刷策略等。';
$lang['laity_tip_setting_basic']       = '基本设置';
$lang['laity_tip_enabled']             = '启用打赏';
$lang['laity_tip_enabled_tip']         = '关闭后前台所有打赏相关 UI 隐藏';
$lang['laity_tip_credit_type']         = '使用积分类型';
$lang['laity_tip_credit_type_tip']     = '从下拉中选择打赏使用的货币类型';
$lang['laity_tip_min_amount']          = '单次最小金额';
$lang['laity_tip_max_amount']          = '单次最大金额';
$lang['laity_tip_daily_limit']         = '每日单用户打赏上限（0=不限）';
$lang['laity_tip_setting_presets']     = '预设金额';
$lang['laity_tip_preset_amounts_tip']  = '最多 6 个，将作为打赏弹窗的快捷金额按钮';
$lang['laity_tip_setting_message']     = '留言设置';
$lang['laity_tip_message_enabled']     = '允许留言';
$lang['laity_tip_message_max_len']     = '留言最大字符数';
$lang['laity_tip_setting_antispam']    = '防刷设置';
$lang['laity_tip_cooldown_seconds']    = '同一用户对同一帖子的打赏冷却时间（秒，0=不限）';
$lang['laity_tip_thread_age_min']      = '帖子发布多久后才允许被打赏（分钟，0=不限）';
$lang['laity_tip_self_tip_allowed']    = '允许作者给自己帖子打赏（已停用：自打赏一律拦截，不销毁积分、不计榜单）';
$lang['laity_tip_setting_permission']  = '权限控制';
$lang['laity_tip_sender_gids']         = '允许打赏的用户组（留空=不限）';
$lang['laity_tip_receiver_gids']       = '允许被打赏的用户组（留空=不限）';
$lang['laity_tip_group_empty']         = '暂无用户组数据';
$lang['laity_tip_group_select_tip']    = '可多选，留空表示不限制';
$lang['laity_tip_setting_display']     = '展示设置';
$lang['laity_tip_leaderboard_count']   = '帖子页打赏榜显示条数';
$lang['laity_tip_show_in_thread']      = '在帖子页显示打赏信息';
$lang['laity_tip_show_button_on_thread'] = '在帖子页底部互动区显示打赏按钮';
$lang['laity_tip_enable_ranking_page'] = '启用全站打赏排行页';
$lang['laity_tip_ranking_page_size']   = '排行页每页条数';
$lang['laity_tip_save']                = '保存设置';
$lang['laity_tip_reset']               = '恢复默认';
$lang['laity_tip_reset_confirm']       = '确定要恢复默认设置吗？';
$lang['laity_tip_save_ok']             = '设置已保存';
$lang['laity_tip_preview_tip']         = '预览';
$lang['laity_tip_revoke']              = '撤销';
$lang['laity_tip_revoke_confirm']      = '确定要撤销这条打赏吗？';
$lang['laity_tip_revoke_reason']       = '撤销原因';
$lang['laity_tip_revoke_ok']           = '已撤销';

$lang['laity_tip_thread_age_unavailable'] = '无法获取帖子发布时间，请稍后再试。';
$lang['laity_tip_processing'] = '打赏正在处理中，请勿重复提交';
$lang['laity_tip_check_failed'] = '系统繁忙，校验失败，请稍后再试';
$lang['laity_tip_revoke_receiver_insufficient'] = '撤销失败：收款人当前余额 {balance}，不足以扣回 {amount}，记录保持有效';
$lang['laity_tip_revoke_refund_pending'] = '已扣回收款人，退款给打赏人失败，已进入后台对账队列待重试';
$lang['laity_tip_pending_title'] = '待对账队列';
$lang['laity_tip_pending_empty'] = '暂无待对账记录';
$lang['laity_tip_pending_retry'] = '重试';
$lang['laity_tip_pending_ok'] = '对账处理完成';
$lang['laity_tip_pending_done'] = '该对账记录已处理';
$lang['laity_tip_pending_retry_failed'] = '重试失败，已保留在对账队列';
$lang['laity_tip_stale_title'] = '长时间处理中记录（请核对积分流水后处理）';
$lang['laity_tip_status_processing'] = '处理中';
$lang['laity_tip_status_failed'] = '失败';
$lang['laity_tip_status_revoking'] = '撤销中';
$lang['laity_tip_save_failed'] = '保存失败，请重试';
$lang['laity_tip_saving'] = '保存中…';
$lang['laity_tip_network_error'] = '网络错误，请重试';
$lang['laity_tip_filter'] = '筛选';
$lang['laity_tip_filter_reset'] = '重置';
$lang['laity_tip_all'] = '全部';
$lang['laity_tip_back'] = '返回';
$lang['laity_tip_records'] = '打赏记录';
$lang['laity_tip_thread_records_total'] = '共 {total} 条打赏记录';
$lang['laity_tip_rank_times'] = '{count} 次打赏';
$lang['laity_tip_tip_times'] = '打赏 {count} 次';
$lang['laity_tip_cooldown_wait'] = '还需等待 {seconds} 秒后可再次打赏';
$lang['laity_tip_cooldown_title'] = '冷却中，请等待 {seconds} 秒';
$lang['laity_tip_modal_load_failed'] = '打赏弹窗加载失败';
$lang['laity_tip_empty_response'] = '服务器返回空内容';
$lang['laity_tip_retry_times'] = '重试 {count} 次';
$lang['laity_tip_loading'] = '加载中…';
$lang['laity_tip_card_refresh_failed'] = '打赏成功，榜单刷新失败，请下拉刷新页面查看';
$lang['laity_tip_reset_ok'] = '已恢复默认设置';
$lang['credits_event_laity_tip_revoke_deduct_rollback'] = '打赏撤销扣回回滚';
$lang['golds_event_laity_tip_revoke_deduct_rollback'] = '打赏撤销扣回回滚';
$lang['rmbs_event_laity_tip_revoke_deduct_rollback'] = '打赏撤销扣回回滚';
$lang['laity_tip_method_error'] = '请求方式不正确';
$lang['laity_tip_invalid_params'] = '参数不正确';
$lang['laity_tip_close'] = '关闭';
$lang['laity_tip_rank_me'] = '我';
