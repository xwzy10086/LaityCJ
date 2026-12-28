<?php
!defined('DEBUG') AND exit('Access Denied.');

// 赞助（项目收支）前台：首页卡入口 + 查看详情页 + 赞助我们弹窗 AJAX。
// 不放发现页/导航/个人中心，详情页仅从首页卡进入。
$laity_settings = SponsorService::settings();
if (empty($laity_settings['enabled']) && $gid != 1) {
	message(-1, lang('laity_sponsor_err_disabled'));
}

$laity_op = param('op', '');

// 查看详情页：三张大卡 + 支出明细 + 捐助记录（照参考图结构）
if ($laity_op === 'detail') {
	$laity_totals = SponsorService::totals();
	$laity_expenses = SponsorService::visibleExpenses($laity_settings['detail_limit']);
	$laity_donations = SponsorService::paidDonations($laity_settings['detail_limit']);
	$header['title'] = SponsorService::cardTitle() . ' - ' . $conf['sitename'];
	include _include(APP_PATH . 'plugin/laity_sponsor/view/htm/sponsor_detail.htm');
	exit;
}

// 弹窗数据：收款码/说明/登记开关/截图选填必填/CSRF/幂等键（昵称默认空白，留空服务端兜底用户名）
if ($laity_op === 'panel') {
	message(0, 'ok', array(
		'wechat_qr' => SponsorService::qrImageUrl(),
		'pay_note' => $laity_settings['pay_note'] !== ''
			? $laity_settings['pay_note'] : lang('laity_sponsor_scan_tip'),
		'allow_register' => !empty($laity_settings['allow_register']) ? 1 : 0,
		'proof_mode' => $laity_settings['proof_mode'],
		'message_max' => intval($laity_settings['message_max']),
		'nickname' => '',
		'csrf_token' => CsrfService::generate(),
		'idem_key' => 'reg' . intval($uid) . '_' . time() . '_' . mt_rand(100000, 999999),
	));
}

if ($method == 'POST') {
	CsrfService::check();
	// 频率限制：同一用户/IP 每分钟最多 5 次登记
	$laity_rate_key = 'laity_sponsor_rate_' . intval($uid) . '_'
		. intval(isset($longip) ? $longip : 0);
	$laity_rate = function_exists('cache_get') ? cache_get($laity_rate_key) : null;
	if ($laity_rate !== null && $laity_rate !== false && intval($laity_rate) >= 5) {
		message(-1, lang('laity_sponsor_err_rate'));
	}
	if (function_exists('cache_set')) cache_set($laity_rate_key, intval($laity_rate) + 1, 60);
	if ($laity_op !== 'register') message(-1, lang('laity_sponsor_err_unknown'));
	$laity_result = SponsorService::registerDonation(
		$uid, $gid,
		param('nickname', ''),
		param('amount', ''),
		param('message', ''),
		param_word('pay_method', 16),
		param('idem_key', ''),
		isset($_FILES['proof_image']) ? $_FILES['proof_image'] : null);
	message(!empty($laity_result['ok']) ? 0 : -1, $laity_result['message']);
}

// 无独立赞助中心页：直接访问回首页
header('Location: ' . url('./'));
exit;
