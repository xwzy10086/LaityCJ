// xnx_lottery 語言包（zh-tw）- 必須使用 $lang['key'] = 'value'; 格式
// Xiuno 編譯器對語言 hook 有安全檢查：只允許 $lang['key']='value'; 賦值，不能用 include/array_merge

// 通用
$lang['xnx_lottery_name'] = '抽獎插件';
$lang['xnx_lottery_brief'] = '帖子回覆抽獎';
$lang['xnx_lottery_invalid_param'] = '參數錯誤';
$lang['xnx_lottery_login_required'] = '請先登入';
$lang['xnx_lottery_load_failed'] = '載入失敗，請稍後重試';
$lang['xnx_lottery_cancel'] = '取消';
$lang['xnx_lottery_close'] = '關閉';
$lang['xnx_lottery_save_ok'] = '儲存成功';

// 帖子抽獎 - 發帖配置
$lang['xnx_lottery_post_config_title'] = '抽獎活動';
$lang['xnx_lottery_post_config_toggle'] = '發起抽獎';
$lang['xnx_lottery_post_config_toggle_help'] = '開啟後在帖子中發起抽獎活動';
$lang['xnx_lottery_prize_type'] = '獎品類型';
$lang['xnx_lottery_prize_type_credits'] = '積分';
$lang['xnx_lottery_prize_type_medal'] = '勳章';
$lang['xnx_lottery_prize_type_custom'] = '自定義物品';
$lang['xnx_lottery_prize_name'] = '獎品名稱';
$lang['xnx_lottery_prize_icon'] = '獎品圖示';
$lang['xnx_lottery_prize_image'] = '獎品圖片';
$lang['xnx_lottery_prize_amount'] = '數量';
$lang['xnx_lottery_prize_credits_type'] = '積分類型';
$lang['xnx_lottery_prize_credits_type_credits'] = '經驗值';
$lang['xnx_lottery_prize_credits_type_golds'] = '金幣';
$lang['xnx_lottery_prize_credits_type_rmbs'] = 'R幣';
$lang['xnx_lottery_prize_image_upload'] = '上傳圖片';
$lang['xnx_lottery_winner_count'] = '中獎人數';
$lang['xnx_lottery_draw_mode'] = '開獎方式';
$lang['xnx_lottery_draw_mode_manual'] = '手動開獎';
$lang['xnx_lottery_draw_mode_auto'] = '自動開獎';
$lang['xnx_lottery_draw_hours'] = '倒計時小時數';
$lang['xnx_lottery_join_mode_free'] = '免費';
$lang['xnx_lottery_allow_groups'] = '允許參與的用戶組';
$lang['xnx_lottery_allow_groups_help'] = '不選表示不限制';
$lang['xnx_lottery_admin_allow_forums'] = '允許發起抽獎的版塊';
$lang['xnx_lottery_allow_forums_help'] = '不選表示所有版塊都允許發起抽獎';
$lang['xnx_lottery_exclude_author'] = '排除作者本人';
$lang['xnx_lottery_insufficient_credits'] = '積分餘額不足';

// 帖子抽獎 - 提交校驗提示
$lang['xnx_lottery_create_cost_tip'] = '發起將扣除 {n} {type}';
$lang['xnx_lottery_post_winner_count_range'] = '中獎人數需在 {min}-{max} 之間';
$lang['xnx_lottery_post_prize_credits_range'] = '獎品積分需在 {min}-{max} 之間';
$lang['xnx_lottery_post_prize_name_required'] = '請填寫獎品名稱';

// 帖子抽獎 - 展示與參與
$lang['xnx_lottery_card_title'] = '抽獎活動';
$lang['xnx_lottery_card_ended'] = '已結束';
$lang['xnx_lottery_card_waiting_draw'] = '等待手動開獎';
$lang['xnx_lottery_card_countdown'] = '距離開獎';
$lang['xnx_lottery_card_participants'] = '參與人數';
$lang['xnx_lottery_card_join'] = '回帖參與';
$lang['xnx_lottery_card_joined'] = '已參與';
$lang['xnx_lottery_card_group_not_allowed'] = '當前用戶組無法參與';
$lang['xnx_lottery_card_draw_now'] = '立即開獎';
$lang['xnx_lottery_card_winners'] = '中獎名單';
$lang['xnx_lottery_card_drawn_label'] = '已開獎';
$lang['xnx_lottery_card_no_winners'] = '暫無中獎者';
$lang['xnx_lottery_card_reply_to_join'] = '回覆即可參與抽獎';
$lang['xnx_lottery_card_reply_toast'] = '請回帖後參與抽獎';
$lang['xnx_lottery_card_persons'] = '人';

// 帖子抽獎 - Service 消息
$lang['xnx_lottery_activity_not_found_or_ended'] = '抽獎不存在或已結束';
$lang['xnx_lottery_group_not_allowed'] = '當前用戶組無法參與';
$lang['xnx_lottery_author_excluded'] = '作者不參與抽獎';
$lang['xnx_lottery_already_joined'] = '已參與';
$lang['xnx_lottery_join_success'] = '參與成功';
$lang['xnx_lottery_activity_not_found'] = '抽獎活動不存在';
$lang['xnx_lottery_activity_already_ended'] = '抽獎已結束';
$lang['xnx_lottery_draw_locked'] = '抽獎正在開獎中';
$lang['xnx_lottery_no_participants'] = '暫無參與者';
$lang['xnx_lottery_draw_success'] = '開獎成功';
$lang['xnx_lottery_prize_default'] = '神秘獎品';
$lang['xnx_lottery_no_draw_permission'] = '無開獎權限';

$lang['xnx_lottery_rate_limited'] = '操作過於頻繁，請稍後再試';
$lang['xnx_lottery_modal_title'] = '抽獎結果';

// 後台管理
$lang['xnx_lottery_admin_tab_basic'] = '基本設定';
$lang['xnx_lottery_admin_tab_thread'] = '帖子抽獎管理';
$lang['xnx_lottery_admin_tab_winners'] = '中獎記錄';
$lang['xnx_lottery_admin_enabled_thread'] = '啟用帖子抽獎';
$lang['xnx_lottery_admin_allow_groups'] = '允許發起的用戶組';
$lang['xnx_lottery_admin_prize_credits_types'] = '獎品積分允許類型';
$lang['xnx_lottery_admin_prize_credits_types_help'] = '勾選後發帖時僅允許選擇這些積分類型';
$lang['xnx_lottery_admin_prize_credits_min'] = '獎品積分單份最低';
$lang['xnx_lottery_admin_prize_credits_max'] = '獎品積分單份最高';
$lang['xnx_lottery_admin_winner_count_min'] = '中獎人數最低';
$lang['xnx_lottery_admin_winner_count_max'] = '中獎人數最高';
$lang['xnx_lottery_admin_prize_credits_amount_required'] = '積分獎品金額必須大於 0';
$lang['xnx_lottery_admin_notify'] = '中獎發送通知';
$lang['xnx_lottery_admin_notify_help'] = '中獎後給中獎用戶發系統通知';
$lang['xnx_lottery_admin_consume_config'] = '抽獎消耗配置';
$lang['xnx_lottery_admin_consume_amount'] = '消耗數量';
$lang['xnx_lottery_admin_consume_amount_help'] = '每次抽獎扣除該數量積分，設為 0 表示免費';
$lang['xnx_lottery_admin_stock_unlimited'] = '不限';
$lang['xnx_lottery_admin_activity_list'] = '抽獎活動列表';
$lang['xnx_lottery_admin_activity_tid'] = '帖子';
$lang['xnx_lottery_admin_activity_uid'] = '發起人';
$lang['xnx_lottery_admin_activity_status'] = '狀態';
$lang['xnx_lottery_admin_activity_status_0'] = '未開獎';
$lang['xnx_lottery_admin_activity_status_1'] = '已開獎';
$lang['xnx_lottery_admin_activity_status_2'] = '已結束';
$lang['xnx_lottery_admin_activity_draw'] = '立即開獎';
$lang['xnx_lottery_admin_activity_force_end'] = '強制結束';
$lang['xnx_lottery_admin_activity_draw_ok'] = '開獎成功';
$lang['xnx_lottery_admin_activity_end_ok'] = '已強制結束';
$lang['xnx_lottery_admin_winner_list'] = '中獎記錄';
$lang['xnx_lottery_admin_winner_uid'] = '用戶';
$lang['xnx_lottery_admin_winner_prize'] = '獎品';
$lang['xnx_lottery_admin_winner_source'] = '來源';
$lang['xnx_lottery_admin_winner_source_thread'] = '帖子';
$lang['xnx_lottery_admin_winner_time'] = '時間';
$lang['xnx_lottery_admin_winner_regrant'] = '補發獎品';
$lang['xnx_lottery_admin_winner_regrant_ok'] = '補發成功';
$lang['xnx_lottery_admin_no_records'] = '暫無記錄';

// 通知
$lang['xnx_lottery_win_notify'] = '恭喜您在抽獎中中獎，獎品：{prize}';
$lang['xnx_lottery_medal_already_owned'] = '用戶已擁有該勳章';
$lang['xnx_lottery_medal_plugin_disabled'] = '勳章插件未啟用';
$lang['xnx_lottery_regrant_success'] = '補發成功';
$lang['xnx_lottery_winner_not_found'] = '中獎記錄不存在';

// 扣費彈窗提醒
$lang['xnx_lottery_confirm_create_cost'] = '發起抽獎將消耗 {n} {type}，確認繼續？';
$lang['xnx_lottery_confirm_prize_credits'] = '獎品包含積分，將在開獎時發放給中獎者，確認繼續？';
$lang['xnx_lottery_confirm_deduct_title'] = '扣費確認';
$lang['xnx_lottery_confirm_deduct_ok'] = '確認扣費';

// 獎品圖片上傳
$lang['xnx_lottery_upload_uploading'] = '上傳中...';
$lang['xnx_lottery_upload_success'] = '上傳成功';
$lang['xnx_lottery_upload_fail'] = '上傳失敗';

// 抽獎記錄 tab
$lang['xnx_lottery_admin_tab_logs'] = '抽獎記錄';
$lang['xnx_lottery_admin_tab_logs_thread'] = '帖子參與記錄';
$lang['xnx_lottery_admin_log_winner'] = '已中獎';
$lang['xnx_lottery_admin_log_not_winner'] = '未中獎';
$lang['xnx_lottery_admin_log_join_time'] = '參與時間';
$lang['xnx_lottery_admin_log_create_time'] = '抽獎時間';
$lang['xnx_lottery_admin_log_is_winner'] = '是否中獎';
$lang['xnx_lottery_admin_log_prize'] = '獎品';
$lang['xnx_lottery_admin_log_consume'] = '消耗積分';

// 積分事件描述（credits_event_name() 查找）
$lang['credits_event_lottery_win'] = '抽獎中獎';
$lang['credits_event_lottery_create'] = '發起抽獎';
$lang['credits_event_lottery_join'] = '參與抽獎';
$lang['credits_event_lottery_regrant'] = '補發獎品';

// 編輯頁
$lang['xnx_lottery_edit_locked_hint'] = '已有用戶參與抽獎或活動已結束，配置不可修改';
$lang['xnx_lottery_already_granted'] = '獎品已發放，不能重複補發';
$lang['xnx_lottery_upload_too_large'] = '圖片不能超過 5MB';
$lang['xnx_lottery_upload_not_image'] = '請選擇 JPG/PNG/GIF/WEBP 圖片';
$lang['xnx_lottery_upload_hint'] = '支援 JPG/PNG/GIF/WEBP，最大 5MB，可換圖或刪除';
$lang['xnx_lottery_admin_edit'] = '編輯抽獎';
$lang['xnx_lottery_admin_edit_ok'] = '抽獎已保存';
$lang['xnx_lottery_admin_edit_locked_ended'] = '抽獎已開獎或已結束，內容已鎖定不能編輯';
$lang['xnx_lottery_admin_edit_locked_participants'] = '已有用戶參與，獎品類型、積分金額和中獎名額已鎖定';
$lang['xnx_lottery_admin_edit_lock_note'] = '已有用戶參與：獎品類型/積分/名額已鎖定，名稱、圖片、開獎時間和參與條件仍可改';
$lang['xnx_lottery_admin_edit_escrow_note'] = '無人參與時改積分獎金會自動補扣或退回託管差額（發起人帳戶）';
$lang['xnx_lottery_admin_edit_escrow_deduct'] = '已從發起人補扣託管 {n} {type}';
$lang['xnx_lottery_admin_edit_escrow_refund'] = '已退回發起人託管差額 {n} {type}';
$lang['xnx_lottery_admin_edit_draw_time'] = '開獎時間';
$lang['xnx_lottery_admin_edit_draw_time_invalid'] = '開獎時間需在未來 1 分鐘到 1 年內';
$lang['xnx_lottery_admin_search_keyword'] = '帖子/發起人/ID';
$lang['xnx_lottery_admin_overview'] = '概覽';
$lang['xnx_lottery_admin_group_switch'] = '開關';
$lang['xnx_lottery_admin_group_limits'] = '獎品與名額限制';
$lang['xnx_lottery_admin_group_permission'] = '發起權限';
$lang['xnx_lottery_reset'] = '重置';
$lang['xnx_lottery_delete_image'] = '刪除圖片';
$lang['xnx_lottery_admin_locked'] = '已鎖定';
$lang['xnx_lottery_admin_total_records'] = '共 {n} 條';
$lang['xnx_lottery_admin_confirm_draw'] = '確定立即開獎？開獎後不能撤銷。';
$lang['xnx_lottery_admin_confirm_force_end'] = '確定強制結束？未發出的託管積分將退回發起人。';
$lang['xnx_lottery_admin_confirm_regrant'] = '確定補發這份獎品？';
$lang['xnx_lottery_admin_confirm_recover'] = '確定恢復這個卡住的活動？無中獎記錄將回到進行中，已有中獎記錄將落到已結束。';
$lang['xnx_lottery_admin_recover'] = '恢復活動';
$lang['xnx_lottery_admin_recover_ok'] = '活動已恢復';
$lang['xnx_lottery_admin_recover_not_needed'] = '活動不在卡住狀態，無需恢復';
$lang['xnx_lottery_admin_refund_failed'] = '活動已結束，但託管退款失敗，請查日誌後手動處理';
$lang['xnx_lottery_admin_grant_partial'] = '開獎成功，但有 {n} 份獎品發放失敗，請到中獎記錄補發';
$lang['xnx_lottery_admin_network_error'] = '網路錯誤，請稍後重試';
$lang['xnx_lottery_admin_stuck_note'] = '開獎中斷卡住，可恢復或強制結束';
$lang['xnx_lottery_admin_participants_winners'] = '參與 / 名額';
$lang['xnx_lottery_admin_grant_status'] = '發放狀態';
$lang['xnx_lottery_admin_granted'] = '已發放';
$lang['xnx_lottery_admin_grant_pending'] = '待補發';
$lang['xnx_lottery_admin_grant_save'] = '儲存狀態';
$lang['xnx_lottery_admin_grant_edit_ok'] = '發放狀態已儲存（僅標記，未發放或扣除任何獎品）';
$lang['xnx_lottery_admin_grant_edit_unchanged'] = '發放狀態未變化';
$lang['xnx_lottery_admin_grant_busy'] = '該記錄正在補發中，請稍後再改狀態';
$lang['xnx_lottery_admin_confirm_grant_granted'] = '確定標記為「已發放」？這只是改標記，不會真的發放獎品，也不會扣錢。標記後不能再補發。';
$lang['xnx_lottery_admin_confirm_grant_pending'] = '確定改回「待補發」？這只是改標記，不會扣回已發的獎品。之後再補發會再次發放，請確認不會重複發。';
$lang['xnx_lottery_admin_grant_custom_placeholder'] = '自訂狀態，如：已發貨';
$lang['xnx_lottery_admin_grant_custom_hint'] = '直接填寫發放狀態，前台中獎人後顯示該文字；留空顯示預設狀態。只改展示，不會真的發放或扣錢';
$lang['xnx_lottery_admin_confirm_grant_custom'] = '確定保存自訂發放狀態？這只是改前台展示標記，不會真的發放獎品，也不會扣錢。';
