// xnx_lottery language pack (en-us) - must use $lang['key'] = 'value'; format
// Xiuno compiler enforces lang hook safety: only $lang['key']='value'; assignments allowed, no include/array_merge

// Common
$lang['xnx_lottery_name'] = 'Lottery Plugin';
$lang['xnx_lottery_brief'] = 'Thread reply lottery';
$lang['xnx_lottery_invalid_param'] = 'Invalid parameter';
$lang['xnx_lottery_login_required'] = 'Please login first';
$lang['xnx_lottery_load_failed'] = 'Failed to load, please retry';
$lang['xnx_lottery_cancel'] = 'Cancel';
$lang['xnx_lottery_close'] = 'Close';
$lang['xnx_lottery_save_ok'] = 'Saved successfully';

// Thread Lottery - Post Configuration
$lang['xnx_lottery_post_config_title'] = 'Lottery Activity';
$lang['xnx_lottery_post_config_toggle'] = 'Start Lottery';
$lang['xnx_lottery_post_config_toggle_help'] = 'Enable to start a lottery in this thread';
$lang['xnx_lottery_prize_type'] = 'Prize Type';
$lang['xnx_lottery_prize_type_credits'] = 'Credits';
$lang['xnx_lottery_prize_type_medal'] = 'Medal';
$lang['xnx_lottery_prize_type_custom'] = 'Custom Item';
$lang['xnx_lottery_prize_name'] = 'Prize Name';
$lang['xnx_lottery_prize_icon'] = 'Prize Icon';
$lang['xnx_lottery_prize_image'] = 'Prize Image';
$lang['xnx_lottery_prize_amount'] = 'Amount';
$lang['xnx_lottery_prize_credits_type'] = 'Credits Type';
$lang['xnx_lottery_prize_credits_type_credits'] = 'Credits';
$lang['xnx_lottery_prize_credits_type_golds'] = 'Golds';
$lang['xnx_lottery_prize_credits_type_rmbs'] = 'RMB';
$lang['xnx_lottery_prize_image_upload'] = 'Upload Image';
$lang['xnx_lottery_winner_count'] = 'Winner Count';
$lang['xnx_lottery_draw_mode'] = 'Draw Mode';
$lang['xnx_lottery_draw_mode_manual'] = 'Manual Draw';
$lang['xnx_lottery_draw_mode_auto'] = 'Auto Draw';
$lang['xnx_lottery_draw_hours'] = 'Countdown Hours';
$lang['xnx_lottery_join_mode_free'] = 'Free';
$lang['xnx_lottery_allow_groups'] = 'Allowed Groups';
$lang['xnx_lottery_allow_groups_help'] = 'Empty means no restriction';
$lang['xnx_lottery_admin_allow_forums'] = 'Forums allowed to start lottery';
$lang['xnx_lottery_allow_forums_help'] = 'Empty means all forums are allowed';
$lang['xnx_lottery_exclude_author'] = 'Exclude Author';
$lang['xnx_lottery_insufficient_credits'] = 'Insufficient credits balance';

// Thread Lottery - Submit Validation Messages
$lang['xnx_lottery_create_cost_tip'] = 'Starting will deduct {n} {type}';
$lang['xnx_lottery_post_winner_count_range'] = 'Winner count must be between {min} and {max}';
$lang['xnx_lottery_post_prize_credits_range'] = 'Prize credits must be between {min} and {max}';
$lang['xnx_lottery_post_prize_name_required'] = 'Please enter prize name';

// Thread Lottery - Display & Participation
$lang['xnx_lottery_card_title'] = 'Lottery Activity';
$lang['xnx_lottery_card_ended'] = 'Ended';
$lang['xnx_lottery_card_waiting_draw'] = 'Waiting for manual draw';
$lang['xnx_lottery_card_countdown'] = 'Time until draw';
$lang['xnx_lottery_card_participants'] = 'Participants';
$lang['xnx_lottery_card_join'] = 'Reply to Join';
$lang['xnx_lottery_card_joined'] = 'Joined';
$lang['xnx_lottery_card_group_not_allowed'] = 'Your group cannot participate';
$lang['xnx_lottery_card_draw_now'] = 'Draw Now';
$lang['xnx_lottery_card_winners'] = 'Winners';
$lang['xnx_lottery_card_drawn_label'] = 'Drawn';
$lang['xnx_lottery_card_no_winners'] = 'No winners yet';
$lang['xnx_lottery_card_reply_to_join'] = 'Reply to this thread to join';
$lang['xnx_lottery_card_reply_toast'] = 'Please reply to join the lottery';
$lang['xnx_lottery_card_persons'] = 'persons';

// Thread Lottery - Service Messages
$lang['xnx_lottery_activity_not_found_or_ended'] = 'Lottery not found or ended';
$lang['xnx_lottery_group_not_allowed'] = 'Your group cannot participate';
$lang['xnx_lottery_author_excluded'] = 'Author is excluded';
$lang['xnx_lottery_already_joined'] = 'Already joined';
$lang['xnx_lottery_join_success'] = 'Joined successfully';
$lang['xnx_lottery_activity_not_found'] = 'Lottery activity not found';
$lang['xnx_lottery_activity_already_ended'] = 'Lottery already ended';
$lang['xnx_lottery_draw_locked'] = 'Lottery is being drawn';
$lang['xnx_lottery_no_participants'] = 'No participants';
$lang['xnx_lottery_draw_success'] = 'Draw completed successfully';
$lang['xnx_lottery_prize_default'] = 'Mystery Prize';
$lang['xnx_lottery_no_draw_permission'] = 'No draw permission';

$lang['xnx_lottery_rate_limited'] = 'Too many requests, please try again later';
$lang['xnx_lottery_modal_title'] = 'Lottery Result';

// Admin
$lang['xnx_lottery_admin_tab_basic'] = 'Basic Settings';
$lang['xnx_lottery_admin_tab_thread'] = 'Thread Lottery';
$lang['xnx_lottery_admin_tab_winners'] = 'Winner Records';
$lang['xnx_lottery_admin_enabled_thread'] = 'Enable Thread Lottery';
$lang['xnx_lottery_admin_allow_groups'] = 'Allowed Groups';
$lang['xnx_lottery_admin_prize_credits_types'] = 'Allowed Prize Credits Types';
$lang['xnx_lottery_admin_prize_credits_types_help'] = 'When checked, only these credit types can be selected when posting';
$lang['xnx_lottery_admin_prize_credits_min'] = 'Min Prize Credits (per share)';
$lang['xnx_lottery_admin_prize_credits_max'] = 'Max Prize Credits (per share)';
$lang['xnx_lottery_admin_winner_count_min'] = 'Min Winner Count';
$lang['xnx_lottery_admin_winner_count_max'] = 'Max Winner Count';
$lang['xnx_lottery_admin_prize_credits_amount_required'] = 'Credits prize amount must be greater than 0';
$lang['xnx_lottery_admin_notify'] = 'Notify on Win';
$lang['xnx_lottery_admin_notify_help'] = 'Send a system notification to winners';
$lang['xnx_lottery_admin_consume_config'] = 'Draw Cost Configuration';
$lang['xnx_lottery_admin_consume_amount'] = 'Cost Amount';
$lang['xnx_lottery_admin_consume_amount_help'] = 'Credits deducted per draw; 0 means free';
$lang['xnx_lottery_admin_stock_unlimited'] = 'Unlimited';
$lang['xnx_lottery_admin_activity_list'] = 'Activity List';
$lang['xnx_lottery_admin_activity_tid'] = 'Thread';
$lang['xnx_lottery_admin_activity_uid'] = 'Initiator';
$lang['xnx_lottery_admin_activity_status'] = 'Status';
$lang['xnx_lottery_admin_activity_status_0'] = 'Pending';
$lang['xnx_lottery_admin_activity_status_1'] = 'Drawn';
$lang['xnx_lottery_admin_activity_status_2'] = 'Ended';
$lang['xnx_lottery_admin_activity_draw'] = 'Draw Now';
$lang['xnx_lottery_admin_activity_force_end'] = 'Force End';
$lang['xnx_lottery_admin_activity_draw_ok'] = 'Draw success';
$lang['xnx_lottery_admin_activity_end_ok'] = 'Force ended';
$lang['xnx_lottery_admin_winner_list'] = 'Winner Records';
$lang['xnx_lottery_admin_winner_uid'] = 'User';
$lang['xnx_lottery_admin_winner_prize'] = 'Prize';
$lang['xnx_lottery_admin_winner_source'] = 'Source';
$lang['xnx_lottery_admin_winner_source_thread'] = 'Thread';
$lang['xnx_lottery_admin_winner_time'] = 'Time';
$lang['xnx_lottery_admin_winner_regrant'] = 'Re-grant';
$lang['xnx_lottery_admin_winner_regrant_ok'] = 'Re-granted';
$lang['xnx_lottery_admin_no_records'] = 'No records';

// Notifications
$lang['xnx_lottery_win_notify'] = 'Congratulations! You won: {prize}';
$lang['xnx_lottery_medal_already_owned'] = 'User already owns this medal';
$lang['xnx_lottery_medal_plugin_disabled'] = 'Medal plugin not enabled';
$lang['xnx_lottery_regrant_success'] = 'Re-grant success';
$lang['xnx_lottery_winner_not_found'] = 'Winner record not found';

// Cost confirmation popups
$lang['xnx_lottery_confirm_create_cost'] = 'Starting a lottery will cost {n} {type}, continue?';
$lang['xnx_lottery_confirm_prize_credits'] = 'Prizes include credits, which will be granted to winners at draw time, continue?';
$lang['xnx_lottery_confirm_deduct_title'] = 'Confirm Deduction';
$lang['xnx_lottery_confirm_deduct_ok'] = 'Confirm';

// Prize image upload
$lang['xnx_lottery_upload_uploading'] = 'Uploading...';
$lang['xnx_lottery_upload_success'] = 'Upload successful';
$lang['xnx_lottery_upload_fail'] = 'Upload failed';

// Lottery records tab
$lang['xnx_lottery_admin_tab_logs'] = 'Lottery Records';
$lang['xnx_lottery_admin_tab_logs_thread'] = 'Thread Participation Records';
$lang['xnx_lottery_admin_log_winner'] = 'Won';
$lang['xnx_lottery_admin_log_not_winner'] = 'Not Won';
$lang['xnx_lottery_admin_log_join_time'] = 'Join Time';
$lang['xnx_lottery_admin_log_create_time'] = 'Lottery Time';
$lang['xnx_lottery_admin_log_is_winner'] = 'Is Winner';
$lang['xnx_lottery_admin_log_prize'] = 'Prize';
$lang['xnx_lottery_admin_log_consume'] = 'Credits Cost';

// Credits event names (used by credits_event_name())
$lang['credits_event_lottery_win'] = 'Lottery Win';
$lang['credits_event_lottery_create'] = 'Create Lottery';
$lang['credits_event_lottery_join'] = 'Lottery Join';
$lang['credits_event_lottery_regrant'] = 'Regrant Prize';

// Edit page
$lang['xnx_lottery_edit_locked_hint'] = 'Users have joined or the lottery has ended. Configuration is locked.';
$lang['xnx_lottery_already_granted'] = 'Prize already granted; cannot grant again';
$lang['xnx_lottery_upload_too_large'] = 'Image must be under 5MB';
$lang['xnx_lottery_upload_not_image'] = 'Please choose a JPG/PNG/GIF/WEBP image';
$lang['xnx_lottery_upload_hint'] = 'JPG/PNG/GIF/WEBP, max 5MB. You can replace or remove it';
$lang['xnx_lottery_admin_edit'] = 'Edit lottery';
$lang['xnx_lottery_admin_edit_ok'] = 'Lottery saved';
$lang['xnx_lottery_admin_edit_locked_ended'] = 'This lottery has been drawn or ended and is locked';
$lang['xnx_lottery_admin_edit_locked_participants'] = 'Users have joined, so prize type, amount and winner count are locked';
$lang['xnx_lottery_admin_edit_lock_note'] = 'Users have joined: prize type/amount/winner count are locked; name, image, draw time and conditions can still change';
$lang['xnx_lottery_admin_edit_escrow_note'] = 'With no participants, changing a credits prize deducts or refunds the escrow difference from the creator';
$lang['xnx_lottery_admin_edit_escrow_deduct'] = 'Deducted {n} {type} escrow from the creator';
$lang['xnx_lottery_admin_edit_escrow_refund'] = 'Refunded {n} {type} escrow difference to the creator';
$lang['xnx_lottery_admin_edit_draw_time'] = 'Draw time';
$lang['xnx_lottery_admin_edit_draw_time_invalid'] = 'Draw time must be between 1 minute and 1 year from now';
$lang['xnx_lottery_admin_search_keyword'] = 'Thread / creator / ID';
$lang['xnx_lottery_admin_overview'] = 'Overview';
$lang['xnx_lottery_admin_group_switch'] = 'Switches';
$lang['xnx_lottery_admin_group_limits'] = 'Prize and winner limits';
$lang['xnx_lottery_admin_group_permission'] = 'Creation permission';
$lang['xnx_lottery_reset'] = 'Reset';
$lang['xnx_lottery_delete_image'] = 'Delete image';
$lang['xnx_lottery_admin_locked'] = 'Locked';
$lang['xnx_lottery_admin_total_records'] = '{n} records in total';
$lang['xnx_lottery_admin_confirm_draw'] = 'Draw now? This cannot be undone.';
$lang['xnx_lottery_admin_confirm_force_end'] = 'Force end this lottery? Unissued escrow credits will be refunded to the creator.';
$lang['xnx_lottery_admin_confirm_regrant'] = 'Re-issue this prize?';
$lang['xnx_lottery_admin_confirm_recover'] = 'Recover this stuck lottery? With no winners it returns to running; with winners it moves to ended.';
$lang['xnx_lottery_admin_recover'] = 'Recover';
$lang['xnx_lottery_admin_recover_ok'] = 'Lottery recovered';
$lang['xnx_lottery_admin_recover_not_needed'] = 'This lottery is not stuck';
$lang['xnx_lottery_admin_refund_failed'] = 'Lottery ended, but the escrow refund failed. Check the log and handle it manually.';
$lang['xnx_lottery_admin_grant_partial'] = 'Draw complete, but {n} prize(s) failed to issue. Re-issue them from winner records.';
$lang['xnx_lottery_admin_network_error'] = 'Network error, please retry later';
$lang['xnx_lottery_admin_stuck_note'] = 'Draw interrupted and stuck; recover or force end it';
$lang['xnx_lottery_admin_participants_winners'] = 'Joined / Spots';
$lang['xnx_lottery_admin_grant_status'] = 'Grant status';
$lang['xnx_lottery_admin_granted'] = 'Granted';
$lang['xnx_lottery_admin_grant_pending'] = 'Pending re-issue';
$lang['xnx_lottery_admin_grant_save'] = 'Save status';
$lang['xnx_lottery_admin_grant_edit_ok'] = 'Grant status saved (marker only, nothing issued or deducted)';
$lang['xnx_lottery_admin_grant_edit_unchanged'] = 'Grant status unchanged';
$lang['xnx_lottery_admin_grant_busy'] = 'This record is being re-issued, change its status later';
$lang['xnx_lottery_admin_confirm_grant_granted'] = 'Mark as Granted? This only changes the marker; it does not issue the prize or deduct anything. It cannot be re-issued afterwards.';
$lang['xnx_lottery_admin_confirm_grant_pending'] = 'Change back to Pending re-issue? This only changes the marker and does not take back an issued prize. Re-issuing later will issue it again, make sure it is not a duplicate.';
$lang['xnx_lottery_admin_grant_custom_placeholder'] = 'Custom status, e.g. Shipped';
$lang['xnx_lottery_admin_grant_custom_hint'] = 'Type the grant status directly; it shows after the winner on the front end. Empty shows the default status. Display only, never grants or deducts anything';
$lang['xnx_lottery_admin_confirm_grant_custom'] = 'Save this custom grant status? It only changes the front-end label and never grants or deducts a prize.';
