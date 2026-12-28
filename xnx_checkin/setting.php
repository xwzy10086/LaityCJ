<?php
!defined('DEBUG') AND exit('Forbidden');
$gid != 1 && $gid != 2 AND message(-1, lang('user_group_insufficient_privilege'));

$checkinService = new CheckinService();

// URL 格式：plugin-setting-xnx_checkin-{sub_action}
// param(0)=plugin, param(1)=setting, param(2)=xnx_checkin, param(3)=sub_action
$sub_action = param(3);
if (empty($sub_action)) {
    $sub_action = 'setting';
}

// ========== POST 操作（必须在 include header 之前，message() 会发送 303 header）==========
if ($method == 'POST') {
    CsrfService::check();
    $op = param('op', '');

    if ($op == 'save_config') {
        $conf_data = array(
            'reward_credits_type' => trim(param('reward_credits_type', 'credits')),
            'reward_base_min' => intval(param('reward_base_min', 1)),
            'reward_base_max' => intval(param('reward_base_max', 10)),
            'reward_continuous_3' => intval(param('reward_continuous_3', 5)),
            'reward_continuous_7' => intval(param('reward_continuous_7', 10)),
            'reward_continuous_15' => intval(param('reward_continuous_15', 20)),
            'reward_continuous_30' => intval(param('reward_continuous_30', 50)),
            'reward_weekly_full' => intval(param('reward_weekly_full', 30)),
            'reward_monthly_full' => intval(param('reward_monthly_full', 100)),
            'reward_top1' => intval(param('reward_top1', 20)),
            'reward_top2' => intval(param('reward_top2', 15)),
            'reward_top3' => intval(param('reward_top3', 10)),
        );
        setting_set('xnx_checkin', $conf_data);
        // 发现页设置（独立存储到 plugin_discover_items）
        include APP_PATH . 'lib/DiscoverService.php';
        DiscoverService::savePluginDiscoverConfig('xnx_checkin', array(
            'enabled' => intval(param('discover_enabled', 0)),
            'icon'    => trim(param('discover_icon', '')),
            'name'    => trim(param('discover_name', '')),
            'rank'    => intval(param('discover_rank', 0)),
        ));
        message(0, '保存成功');
    }

    if ($op == 'manual_checkin') {
        $target_uid = intval(param('target_uid', 0));
        $checkin_date_str = param('checkin_date', '');
        if (empty($checkin_date_str)) {
            message(-1, '请选择日期');
        }
        $checkin_date = strtotime(date('Ymd', strtotime($checkin_date_str)));
        $result = $checkinService->manualCheckin($target_uid, $checkin_date);
        if (!$result['ok']) {
            message(-1, $result['message']);
        }
        message(0, '补签成功');
    }

    message(-1, '未知操作');
}

// ========== GET 数据准备 ==========
include _include(ADMIN_PATH . 'view/htm/header.inc.htm');

// 顶部 Tab 切换（页面跳转，非 Bootstrap Tab 组件）
$checkin_tabs = array(
    'setting'  => array('url' => url('plugin-setting-xnx_checkin-setting'),  'text' => lang('xnx_checkin_config')),
    'records'  => array('url' => url('plugin-setting-xnx_checkin-records'),  'text' => lang('xnx_checkin_admin')),
);
echo admin_tab_active($checkin_tabs, $sub_action);

switch ($sub_action) {

    // ===== 配置页 =====
    case 'setting':
        // 获取当前配置
        $config = setting_get('xnx_checkin') ?: array();

        // 读取发现页配置
        include APP_PATH . 'lib/DiscoverService.php';
        $discover_config = DiscoverService::getPluginDiscoverConfig('xnx_checkin');

        // 获取统计数据
        $stats = $checkinService->getStats();

        include _include(APP_PATH . 'plugin/xnx_checkin/view/htm/checkin_setting.htm');
        break;

    // ===== 签到记录页 =====
    case 'records':
        $checkin_records = array();
        $checkin_records_total = 0;
        $checkin_records_page = intval(param('cr_page', 1));
        $checkin_records_pagesize = 20;
        $cr_uid = intval(param('cr_uid', 0));
        $cr_date_start = param('cr_date_start', '');
        $cr_date_end = param('cr_date_end', '');

        $cr_cond = array();
        if ($cr_uid > 0) $cr_cond['uid'] = $cr_uid;
        if (!empty($cr_date_start)) {
            $cr_cond['checkin_date']['>='] = strtotime($cr_date_start);
        }
        if (!empty($cr_date_end)) {
            $cr_cond['checkin_date']['<='] = strtotime($cr_date_end . ' 23:59:59');
        }

        $checkin_records_total = db_count('xnx_checkin_log', $cr_cond);
        $checkin_records = db_find('xnx_checkin_log', $cr_cond, array('checkin_date' => -1), $checkin_records_page, $checkin_records_pagesize);

        // 附加用户名（避免 N+1，批量查询）
        if ($checkin_records) {
            $_uids = array();
            foreach ($checkin_records as $_cr) {
                $_uids[intval($_cr['uid'])] = 1;
            }
            $_users_map = array();
            if (!empty($_uids)) {
                $_users = user_find_by_uids(implode(',', array_keys($_uids)));
                if (!empty($_users)) {
                    foreach ($_users as $_u) {
                        $_users_map[intval($_u['uid'])] = $_u;
                    }
                }
            }
            foreach ($checkin_records as &$_cr) {
                $_u = isset($_users_map[intval($_cr['uid'])]) ? $_users_map[intval($_cr['uid'])] : null;
                $_cr['username'] = !empty($_u) ? ($_u['display_name'] ?? $_u['username']) : 'Unknown';
            }
            unset($_cr);
        }

        // 构建分页URL（保留筛选参数）
        // 注意：不能用 url(..., $cr_url_params) 传 {page}，http_build_query 会把 {page} 编码为 %7Bpage%7D，
        // pagination() 无法替换。手动拼接 query string。
        $cr_pagination_base = url('plugin-setting-xnx_checkin-records');
        $cr_pagination_qs = '?';
        if ($cr_uid > 0) $cr_pagination_qs .= 'cr_uid=' . intval($cr_uid) . '&';
        if (!empty($cr_date_start)) $cr_pagination_qs .= 'cr_date_start=' . urlencode($cr_date_start) . '&';
        if (!empty($cr_date_end)) $cr_pagination_qs .= 'cr_date_end=' . urlencode($cr_date_end) . '&';
        $cr_pagination_qs .= 'cr_page={page}';
        $checkin_records_pagination = pagination($cr_pagination_base . $cr_pagination_qs, $checkin_records_total, $checkin_records_page, $checkin_records_pagesize);

        include _include(APP_PATH . 'plugin/xnx_checkin/view/htm/checkin_records.htm');
        break;

    default:
        message(-1, '未知操作');
        break;
}

include _include(ADMIN_PATH . 'view/htm/footer.inc.htm');
