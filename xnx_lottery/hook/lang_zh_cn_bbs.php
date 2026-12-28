// xnx_lottery 语言包（zh-cn）- 必须使用 $lang['key'] = 'value'; 格式
// Xiuno 编译器对语言 hook 有安全检查：只允许 $lang['key']='value'; 赋值，不能用 include/array_merge

// 通用
$lang['xnx_lottery_name'] = '抽奖插件';
$lang['xnx_lottery_brief'] = '帖子回复抽奖';
$lang['xnx_lottery_invalid_param'] = '参数错误';
$lang['xnx_lottery_login_required'] = '请先登录';
$lang['xnx_lottery_load_failed'] = '加载失败，请稍后重试';
$lang['xnx_lottery_cancel'] = '取消';
$lang['xnx_lottery_close'] = '关闭';
$lang['xnx_lottery_save_ok'] = '保存成功';

// 帖子抽奖 - 发帖配置
$lang['xnx_lottery_post_config_title'] = '抽奖活动';
$lang['xnx_lottery_post_config_toggle'] = '发起抽奖';
$lang['xnx_lottery_post_config_toggle_help'] = '开启后在帖子中发起抽奖活动';
$lang['xnx_lottery_prize_type'] = '奖品类型';
$lang['xnx_lottery_prize_type_credits'] = '积分';
$lang['xnx_lottery_prize_type_medal'] = '勋章';
$lang['xnx_lottery_prize_type_custom'] = '自定义物品';
$lang['xnx_lottery_prize_name'] = '奖品名称';
$lang['xnx_lottery_prize_icon'] = '奖品图标';
$lang['xnx_lottery_prize_image'] = '奖品图片';
$lang['xnx_lottery_prize_amount'] = '数量';
$lang['xnx_lottery_prize_credits_type'] = '积分类型';
$lang['xnx_lottery_prize_credits_type_credits'] = '经验值';
$lang['xnx_lottery_prize_credits_type_golds'] = '金币';
$lang['xnx_lottery_prize_credits_type_rmbs'] = 'R币';
$lang['xnx_lottery_prize_image_upload'] = '上传图片';
$lang['xnx_lottery_winner_count'] = '中奖人数';
$lang['xnx_lottery_draw_mode'] = '开奖方式';
$lang['xnx_lottery_draw_mode_manual'] = '手动开奖';
$lang['xnx_lottery_draw_mode_auto'] = '自动开奖';
$lang['xnx_lottery_draw_hours'] = '倒计时小时数';
$lang['xnx_lottery_join_mode_free'] = '免费';
$lang['xnx_lottery_allow_groups'] = '允许参与的用户组';
$lang['xnx_lottery_allow_groups_help'] = '不选表示不限制';
$lang['xnx_lottery_admin_allow_forums'] = '允许发起抽奖的版块';
$lang['xnx_lottery_allow_forums_help'] = '不选表示所有版块都允许发起抽奖';
$lang['xnx_lottery_exclude_author'] = '排除作者本人';
$lang['xnx_lottery_insufficient_credits'] = '积分余额不足';

// 帖子抽奖 - 提交校验提示
$lang['xnx_lottery_create_cost_tip'] = '发起将扣除 {n} {type}';
$lang['xnx_lottery_post_winner_count_range'] = '中奖人数需在 {min}-{max} 之间';
$lang['xnx_lottery_post_prize_credits_range'] = '奖品积分需在 {min}-{max} 之间';
$lang['xnx_lottery_post_prize_name_required'] = '请填写奖品名称';

// 帖子抽奖 - 展示与参与
$lang['xnx_lottery_card_title'] = '抽奖活动';
$lang['xnx_lottery_card_ended'] = '已结束';
$lang['xnx_lottery_card_waiting_draw'] = '等待手动开奖';
$lang['xnx_lottery_card_countdown'] = '距离开奖';
$lang['xnx_lottery_card_participants'] = '参与人数';
$lang['xnx_lottery_card_join'] = '回帖参与';
$lang['xnx_lottery_card_joined'] = '已参与';
$lang['xnx_lottery_card_group_not_allowed'] = '当前用户组无法参与';
$lang['xnx_lottery_card_draw_now'] = '立即开奖';
$lang['xnx_lottery_card_winners'] = '中奖名单';
$lang['xnx_lottery_card_drawn_label'] = '已开奖';
$lang['xnx_lottery_card_no_winners'] = '暂无中奖者';
$lang['xnx_lottery_card_reply_to_join'] = '回帖即可参与抽奖';
$lang['xnx_lottery_card_reply_toast'] = '请回帖后参与抽奖';
$lang['xnx_lottery_card_persons'] = '人';

// 帖子抽奖 - Service 消息
$lang['xnx_lottery_activity_not_found_or_ended'] = '抽奖不存在或已结束';
$lang['xnx_lottery_group_not_allowed'] = '当前用户组无法参与';
$lang['xnx_lottery_author_excluded'] = '作者不参与抽奖';
$lang['xnx_lottery_already_joined'] = '已参与';
$lang['xnx_lottery_join_success'] = '参与成功';
$lang['xnx_lottery_activity_not_found'] = '抽奖活动不存在';
$lang['xnx_lottery_activity_already_ended'] = '抽奖已结束';
$lang['xnx_lottery_draw_locked'] = '抽奖正在开奖中';
$lang['xnx_lottery_no_participants'] = '暂无参与者';
$lang['xnx_lottery_draw_success'] = '开奖成功';
$lang['xnx_lottery_prize_default'] = '神秘奖品';
$lang['xnx_lottery_no_draw_permission'] = '无开奖权限';

$lang['xnx_lottery_rate_limited'] = '操作过于频繁，请稍后再试';
$lang['xnx_lottery_modal_title'] = '抽奖结果';

// 后台管理
$lang['xnx_lottery_admin_tab_basic'] = '基本设置';
$lang['xnx_lottery_admin_tab_thread'] = '帖子抽奖管理';
$lang['xnx_lottery_admin_tab_winners'] = '中奖记录';
$lang['xnx_lottery_admin_enabled_thread'] = '启用帖子抽奖';
$lang['xnx_lottery_admin_allow_groups'] = '允许发起的用户组';
$lang['xnx_lottery_admin_prize_credits_types'] = '奖品积分允许类型';
$lang['xnx_lottery_admin_prize_credits_types_help'] = '勾选后发帖时仅允许选择这些积分类型';
$lang['xnx_lottery_admin_prize_credits_min'] = '奖品积分单份最低';
$lang['xnx_lottery_admin_prize_credits_max'] = '奖品积分单份最高';
$lang['xnx_lottery_admin_winner_count_min'] = '中奖人数最低';
$lang['xnx_lottery_admin_winner_count_max'] = '中奖人数最高';
$lang['xnx_lottery_admin_prize_credits_amount_required'] = '积分奖品金额必须大于 0';
$lang['xnx_lottery_admin_notify'] = '中奖发送通知';
$lang['xnx_lottery_admin_notify_help'] = '中奖后给中奖用户发系统通知';
$lang['xnx_lottery_admin_consume_config'] = '抽奖消耗配置';
$lang['xnx_lottery_admin_consume_amount'] = '消耗数量';
$lang['xnx_lottery_admin_consume_amount_help'] = '每次抽奖扣除该数量积分，设为 0 表示免费';
$lang['xnx_lottery_admin_stock_unlimited'] = '不限';
$lang['xnx_lottery_admin_activity_list'] = '抽奖活动列表';
$lang['xnx_lottery_admin_activity_tid'] = '帖子';
$lang['xnx_lottery_admin_activity_uid'] = '发起人';
$lang['xnx_lottery_admin_activity_status'] = '状态';
$lang['xnx_lottery_admin_activity_status_0'] = '未开奖';
$lang['xnx_lottery_admin_activity_status_1'] = '已开奖';
$lang['xnx_lottery_admin_activity_status_2'] = '已结束';
$lang['xnx_lottery_admin_activity_draw'] = '立即开奖';
$lang['xnx_lottery_admin_activity_force_end'] = '强制结束';
$lang['xnx_lottery_admin_activity_draw_ok'] = '开奖成功';
$lang['xnx_lottery_admin_activity_end_ok'] = '已强制结束';
$lang['xnx_lottery_admin_winner_list'] = '中奖记录';
$lang['xnx_lottery_admin_winner_uid'] = '用户';
$lang['xnx_lottery_admin_winner_prize'] = '奖品';
$lang['xnx_lottery_admin_winner_source'] = '来源';
$lang['xnx_lottery_admin_winner_source_thread'] = '帖子';
$lang['xnx_lottery_admin_winner_time'] = '时间';
$lang['xnx_lottery_admin_winner_regrant'] = '补发奖品';
$lang['xnx_lottery_admin_winner_regrant_ok'] = '补发成功';
$lang['xnx_lottery_admin_no_records'] = '暂无记录';

// 通知
$lang['xnx_lottery_win_notify'] = '恭喜您在抽奖中中奖，奖品：{prize}';
$lang['xnx_lottery_medal_already_owned'] = '用户已拥有该勋章';
$lang['xnx_lottery_medal_plugin_disabled'] = '勋章插件未启用';
$lang['xnx_lottery_regrant_success'] = '补发成功';
$lang['xnx_lottery_winner_not_found'] = '中奖记录不存在';

// 扣费弹窗提醒
$lang['xnx_lottery_confirm_create_cost'] = '发起抽奖将消耗 {n} {type}，确认继续？';
$lang['xnx_lottery_confirm_prize_credits'] = '奖品包含积分，将在开奖时发放给中奖者，确认继续？';
$lang['xnx_lottery_confirm_deduct_title'] = '扣费确认';
$lang['xnx_lottery_confirm_deduct_ok'] = '确认扣费';

// 奖品图片上传
$lang['xnx_lottery_upload_uploading'] = '上传中...';
$lang['xnx_lottery_upload_success'] = '上传成功';
$lang['xnx_lottery_upload_fail'] = '上传失败';

// 抽奖记录 tab
$lang['xnx_lottery_admin_tab_logs'] = '抽奖记录';
$lang['xnx_lottery_admin_tab_logs_thread'] = '帖子参与记录';
$lang['xnx_lottery_admin_log_winner'] = '已中奖';
$lang['xnx_lottery_admin_log_not_winner'] = '未中奖';
$lang['xnx_lottery_admin_log_join_time'] = '参与时间';
$lang['xnx_lottery_admin_log_create_time'] = '抽奖时间';
$lang['xnx_lottery_admin_log_is_winner'] = '是否中奖';
$lang['xnx_lottery_admin_log_prize'] = '奖品';
$lang['xnx_lottery_admin_log_consume'] = '消耗积分';

// 积分事件描述（credits_event_name() 查找）
$lang['credits_event_lottery_win'] = '抽奖中奖';
$lang['credits_event_lottery_create'] = '发起抽奖';
$lang['credits_event_lottery_join'] = '参与抽奖';
$lang['credits_event_lottery_regrant'] = '补发奖品';

// 编辑页
$lang['xnx_lottery_edit_locked_hint'] = '已有用户参与抽奖或活动已结束，配置不可修改';
$lang['xnx_lottery_already_granted'] = '奖品已发放，不能重复补发';
$lang['xnx_lottery_upload_too_large'] = '图片不能超过 5MB';
$lang['xnx_lottery_upload_not_image'] = '请选择 JPG/PNG/GIF/WEBP 图片';
$lang['xnx_lottery_upload_hint'] = '支持 JPG/PNG/GIF/WEBP，最大 5MB，可换图或删除';
$lang['xnx_lottery_admin_edit'] = '编辑抽奖';
$lang['xnx_lottery_admin_edit_ok'] = '抽奖已保存';
$lang['xnx_lottery_admin_edit_locked_ended'] = '抽奖已开奖或已结束，内容已锁定不能编辑';
$lang['xnx_lottery_admin_edit_locked_participants'] = '已有用户参与，奖品类型、积分金额和中奖名额已锁定';
$lang['xnx_lottery_admin_edit_lock_note'] = '已有用户参与：奖品类型/积分/名额已锁定，名称、图片、开奖时间和参与条件仍可改';
$lang['xnx_lottery_admin_edit_escrow_note'] = '无人参与时改积分奖金会自动补扣或退回托管差额（发起人账户）';
$lang['xnx_lottery_admin_edit_escrow_deduct'] = '已从发起人补扣托管 {n} {type}';
$lang['xnx_lottery_admin_edit_escrow_refund'] = '已退回发起人托管差额 {n} {type}';
$lang['xnx_lottery_admin_edit_draw_time'] = '开奖时间';
$lang['xnx_lottery_admin_edit_draw_time_invalid'] = '开奖时间需在未来 1 分钟到 1 年内';
$lang['xnx_lottery_admin_search_keyword'] = '帖子/发起人/ID';
$lang['xnx_lottery_admin_overview'] = '概览';
$lang['xnx_lottery_admin_group_switch'] = '开关';
$lang['xnx_lottery_admin_group_limits'] = '奖品与名额限制';
$lang['xnx_lottery_admin_group_permission'] = '发起权限';
$lang['xnx_lottery_reset'] = '重置';
$lang['xnx_lottery_delete_image'] = '删除图片';
$lang['xnx_lottery_admin_locked'] = '已锁定';
$lang['xnx_lottery_admin_total_records'] = '共 {n} 条';
$lang['xnx_lottery_admin_confirm_draw'] = '确定立即开奖？开奖后不能撤销。';
$lang['xnx_lottery_admin_confirm_force_end'] = '确定强制结束？未发出的托管积分将退回发起人。';
$lang['xnx_lottery_admin_confirm_regrant'] = '确定补发这份奖品？';
$lang['xnx_lottery_admin_confirm_recover'] = '确定恢复这个卡住的活动？无中奖记录将回到进行中，已有中奖记录将落到已结束。';
$lang['xnx_lottery_admin_recover'] = '恢复活动';
$lang['xnx_lottery_admin_recover_ok'] = '活动已恢复';
$lang['xnx_lottery_admin_recover_not_needed'] = '活动不在卡住状态，无需恢复';
$lang['xnx_lottery_admin_refund_failed'] = '活动已结束，但托管退款失败，请查日志后手动处理';
$lang['xnx_lottery_admin_grant_partial'] = '开奖成功，但有 {n} 份奖品发放失败，请到中奖记录补发';
$lang['xnx_lottery_admin_network_error'] = '网络错误，请稍后重试';
$lang['xnx_lottery_admin_stuck_note'] = '开奖中断卡住，可恢复或强制结束';
$lang['xnx_lottery_admin_participants_winners'] = '参与 / 名额';
$lang['xnx_lottery_admin_grant_status'] = '发放状态';
$lang['xnx_lottery_admin_granted'] = '已发放';
$lang['xnx_lottery_admin_grant_pending'] = '待补发';
$lang['xnx_lottery_admin_grant_save'] = '保存状态';
$lang['xnx_lottery_admin_grant_edit_ok'] = '发放状态已保存（仅标记，未发放或扣除任何奖品）';
$lang['xnx_lottery_admin_grant_edit_unchanged'] = '发放状态未变化';
$lang['xnx_lottery_admin_grant_busy'] = '该记录正在补发中，请稍后再改状态';
$lang['xnx_lottery_admin_confirm_grant_granted'] = '确定标记为「已发放」？这只是改标记，不会真的发放奖品，也不会扣钱。标记后不能再补发。';
$lang['xnx_lottery_admin_confirm_grant_pending'] = '确定改回「待补发」？这只是改标记，不会扣回已发的奖品。之后再补发会再次发放，请确认不会重复发。';
$lang['xnx_lottery_admin_grant_custom_placeholder'] = '自定义状态，如：已发货';
$lang['xnx_lottery_admin_grant_custom_hint'] = '直接填写发放状态，前台中奖人后显示该文字；留空显示默认状态。只改展示，不会真的发放或扣钱';
$lang['xnx_lottery_admin_confirm_grant_custom'] = '确定保存自定义发放状态？这只是改前台展示标记，不会真的发放奖品，也不会扣钱。';
