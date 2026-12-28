<?php exit;
if (isset($action) && $action == 'pm') {
	global $uid, $gid, $user, $conf, $db, $header;
	if (!class_exists('AxNoticeSxService', false)) include_once APP_PATH.'plugin/ax_notice_sx/model/AxNoticeSxService.php';
	$ax_peer = intval(param(2, 0));
	if (empty($uid)) {
		if ($method == 'POST' || param('op', '') !== '') message(-1, lang('ax_notice_sx_login_first'));
		http_location(url('user-login'));
	}
	if (!AxNoticeSxService::enabled()) message(-1, lang('ax_notice_sx_closed'));
	if ($ax_peer <= 0) message(-1, lang('ax_notice_sx_user_not_exists'));
	if ($ax_peer === intval($uid)) message(-1, lang('ax_notice_sx_cant_self'));
	$ax_peer_user = user_read($ax_peer);
	if (empty($ax_peer_user)) message(-1, lang('ax_notice_sx_user_not_exists'));

	if ($method == 'POST') {
		if (class_exists('CsrfService')) CsrfService::check();
		$ax_op = param('op', 'send');
		if ($ax_op === 'poll') {
			$ax_after = intval(param('after_nid', 0));
			$ax_msgs = AxNoticeSxService::history($uid, $ax_peer, $ax_after, 100);
			AxNoticeSxService::markReadFrom($uid, $ax_peer);
			$ax_base = isset($conf['base_path']) ? $conf['base_path'] : '';
			foreach ($ax_msgs as &$ax_m) { $ax_m['html'] = AxNoticeSxService::renderText($ax_m['text'], $ax_base); $ax_m['avatar_html'] = function_exists('avatar_component') ? avatar_component(intval($ax_m['from_uid']), 'sm') : ''; }
			unset($ax_m);
			message(0, array('messages'=>$ax_msgs));
		}
		// param 默认转义会把原文存成实体、渲染再转义一次显示乱码，必须取原文
		$ax_text = trim((string)preg_replace('/\[\/?aximg(?:=\d+x\d+)?\]/', '', (string)param('ax_message', '', false)));
		// 后台关表情时服务端剥除手打的表情代码，不能只隐藏面板
		if (empty(AxNoticeSxService::settings()['enable_emoji'])) $ax_text = trim((string)preg_replace('/\[img=\d{1,2}\]/', '', $ax_text));
		$ax_file = isset($_FILES['ax_image']) ? $_FILES['ax_image'] : null;
		$ax_has_file = is_array($ax_file) && intval(isset($ax_file['error']) ? $ax_file['error'] : 4) !== UPLOAD_ERR_NO_FILE;
		if (!$ax_has_file && param('ax_has_image', '') !== '') message(-1, lang('ax_notice_sx_image_upload_fail'));
		if ($ax_text === '' && !$ax_has_file) message(-1, lang('ax_notice_sx_empty_msg'));
		if (mb_strlen($ax_text, 'UTF-8') > 2000) message(-1, lang('ax_notice_sx_too_long'));
		$ax_banned = AxNoticeSxService::bannedHit($ax_text);
		if ($ax_banned !== '') message(-1, str_replace('{word}', $ax_banned, lang('ax_notice_sx_banned_hit')));
		// 图片先校验（类型/大小/开关），校验不过不扣费；落盘在扣费后，失败退款并删图
		$ax_img_sub = '';
		$ax_img_dim = '';
		if ($ax_has_file) {
			$ax_settings_now = AxNoticeSxService::settings();
			if (empty($ax_settings_now['enable_image'])) message(-1, lang('ax_notice_sx_image_disabled'));
			$ax_err = intval(isset($ax_file['error']) ? $ax_file['error'] : 4);
			$ax_max = intval($ax_settings_now['image_max_mb']) * 1024 * 1024;
			if ($ax_err === UPLOAD_ERR_INI_SIZE || $ax_err === UPLOAD_ERR_FORM_SIZE || intval(isset($ax_file['size']) ? $ax_file['size'] : 0) > $ax_max) {
				message(-1, str_replace('{n}', intval($ax_settings_now['image_max_mb']), lang('ax_notice_sx_image_too_big')));
			}
			if ($ax_err === UPLOAD_ERR_PARTIAL) message(-1, lang('ax_notice_sx_image_partial'));
			if ($ax_err !== UPLOAD_ERR_OK || empty($ax_file['tmp_name']) || !is_uploaded_file($ax_file['tmp_name'])) message(-1, lang('ax_notice_sx_image_upload_fail'));
			$ax_info_img = @getimagesize($ax_file['tmp_name']);
			$ax_mimes = array('image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp', 'image/avif');
			if (!$ax_info_img || !in_array(isset($ax_info_img['mime']) ? $ax_info_img['mime'] : '', $ax_mimes, true)) message(-1, lang('ax_notice_sx_image_bad_type'));
		}
		$ax_info = AxNoticeSxService::chargeInfo($uid, $gid);
		$ax_charged = 0;
		$ax_reserved = false;
		if (!empty($ax_info['applies']) && intval($ax_info['free_left']) > 0) {
			// 先原子预占免费次数，预占失败说明并发已用完，转扣费
			$ax_reserved = AxNoticeSxService::reserveFree($uid, intval(AxNoticeSxService::settings()['free_times']));
			if (!$ax_reserved && intval($ax_info['amount']) > 0) $ax_info['charge'] = true;
		}
		if (!empty($ax_info['charge'])) {
			// 扣费走 CreditsService（事务/行锁/日志），dailyLimit=-1
			if (!class_exists('CreditsService')) include_once APP_PATH.'lib/CreditsService.php';
			$ax_svc = new CreditsService($db, is_array($conf) ? $conf : array());
			$ax_r = $ax_svc->sub(intval($uid), $ax_info['credit'], intval($ax_info['amount']), 'ax_notice_sx_pm', -1);
			if (empty($ax_r['ok'])) {
				message(-1, str_replace(array('{name}','{amount}'), array(AxNoticeSxService::creditName($ax_info['credit']), intval($ax_info['amount'])), lang('ax_notice_sx_insufficient')));
			}
			$ax_charged = intval($ax_info['amount']);
		}
		$ax_refund = function () use (&$ax_charged, &$ax_reserved, &$ax_svc, $uid, $ax_info) {
			if ($ax_reserved) { AxNoticeSxService::releaseFree($uid); $ax_reserved = false; }
			if ($ax_charged > 0) {
				try {
					$ax_rr = $ax_svc->add(intval($uid), $ax_info['credit'], $ax_charged, 'ax_notice_sx_pm_refund', -1);
					if (empty($ax_rr['ok']) && function_exists('xn_log')) xn_log('ax_notice_sx refund failed uid='.$uid.' amount='.$ax_charged, 'ax_notice_sx');
				} catch (Throwable $e) {
					if (function_exists('xn_log')) xn_log('ax_notice_sx refund exception uid='.$uid.' amount='.$ax_charged, 'ax_notice_sx');
				}
				$ax_charged = 0;
			}
		};
		if ($ax_has_file) {
			$ax_saved = AxNoticeSxService::saveUploadedImage($ax_file, $uid);
			if (empty($ax_saved['sub'])) {
				$ax_refund();
				$ax_err_key = isset($ax_saved['err']) ? $ax_saved['err'] : 'ax_notice_sx_image_upload_fail';
				$ax_err_msg = lang($ax_err_key);
				if (isset($ax_saved['mb'])) $ax_err_msg = str_replace('{n}', intval($ax_saved['mb']), $ax_err_msg);
				message(-1, $ax_err_msg);
			}
			$ax_img_sub = $ax_saved['sub'];
			$ax_img_dim = (isset($ax_saved['w']) && isset($ax_saved['h'])) ? '='.intval($ax_saved['w']).'x'.intval($ax_saved['h']) : '';
		}
		$ax_store_text = $ax_text;
		$ax_notify_content = mb_substr($ax_text, 0, 200, 'UTF-8');
		if ($ax_img_sub !== '') {
			$ax_store_text = ($ax_text !== '' ? $ax_text."\n" : '').'[aximg'.$ax_img_dim.']'.$ax_img_sub.'[/aximg]';
			$ax_notify_content = lang('ax_notice_sx_image_placeholder').($ax_text !== '' ? ' '.mb_substr($ax_text, 0, 180, 'UTF-8') : '');
		}
		try {
			$ax_nid = function_exists('notify_create')
				? notify_create($ax_peer, intval($uid), 'pm', 0, 0, $ax_notify_content, array('message'=>$ax_store_text, 'icon'=>'ti-mail', 'url'=>url('user-pm-'.intval($uid))))
				: false;
		} catch (Throwable $e) { $ax_nid = false; }
		if (!$ax_nid) {
			// 发送失败退回已扣积分/预占免费次数并删掉已存图片
			if ($ax_img_sub !== '') AxNoticeSxService::deleteImage($ax_img_sub);
			$ax_refund();
			message(-1, lang('ax_notice_sx_send_fail'));
		}
		if (!empty($ax_info['applies']) && $ax_charged > 0) AxNoticeSxService::addCharged($uid, $ax_charged);
		$ax_info2 = AxNoticeSxService::chargeInfo($uid, $gid);
		$ax_base = isset($conf['base_path']) ? $conf['base_path'] : '';
		message(0, array(
			'message'=>array(
				'nid'=>intval($ax_nid),
				'from_uid'=>intval($uid),
				'text'=>$ax_store_text,
				'html'=>AxNoticeSxService::renderText($ax_store_text, $ax_base),
				'avatar_html'=>function_exists('avatar_component') ? avatar_component(intval($uid), 'sm') : '',
				'time_fmt'=>date('Y-m-d H:i'),
			),
			'free_left'=>intval($ax_info2['free_left']),
			'total_credit'=>intval($ax_info2['total_credit']),
		));
	}

	// GET 聊天页
	AxNoticeSxService::markReadFrom($uid, $ax_peer);
	$ax_messages = AxNoticeSxService::history($uid, $ax_peer, 0, 200);
	$ax_settings = AxNoticeSxService::settings();
	$ax_info = AxNoticeSxService::chargeInfo($uid, $gid);
	$ax_base = isset($conf['base_path']) ? $conf['base_path'] : '';
	$ax_csrf = class_exists('CsrfService') ? CsrfService::getToken() : '';
	$ax_peer_name = isset($ax_peer_user['display_name']) && $ax_peer_user['display_name'] !== '' ? $ax_peer_user['display_name'] : $ax_peer_user['username'];
	$header['title'] = str_replace('{name}', $ax_peer_name, lang('ax_notice_sx_chat_with'));
	include _include(APP_PATH.'plugin/ax_notice_sx/htm/user_pm.htm');
	exit;
}
