<?php
// 头像右下角认证徽章：累加模式，多插件角标共存（与靓号徽章不冲突，靓号在用户名后）
$laity_verify_uid = isset($data['uid']) ? intval($data['uid']) : 0;
if ($laity_verify_uid > 0 && class_exists('VerifyService', false)) {
	try {
		$data['badges_html'] .= VerifyService::avatarBadgeHtml($laity_verify_uid);
	} catch (Throwable $laity_verify_e) {
	}
}
unset($laity_verify_uid, $laity_verify_e);
