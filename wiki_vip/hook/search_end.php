<?php
!defined('DEBUG') AND exit('Access Denied.');
// 会员帖搜索摘要拦截：无权用户搜到会员帖时清掉首帖摘要，避免正文前段泄露
if (!empty($threadlist) && is_array($threadlist)
	&& class_exists('WikiVipService', false) && WikiVipService::viponlyActive()) {
	$wv_uid = isset($uid) ? intval($uid) : 0;
	$wv_gid = isset($gid) ? intval($gid) : 0;
	if (!($wv_gid === 1 || $wv_gid === 2) && !WikiVipService::isVip($wv_uid)) {
		foreach ($threadlist as $wv_i => $wv_t) {
			if (!is_array($wv_t) || empty($wv_t['tid'])) continue;
			if ($wv_uid > 0 && isset($wv_t['uid']) && intval($wv_t['uid']) === $wv_uid) continue;
			$wv_flags = WikiVipService::viponlyFlags(intval($wv_t['tid']));
			if (!empty($wv_flags['viponly'])) {
				$threadlist[$wv_i]['summary'] = '';
				if (isset($threadlist[$wv_i]['message'])) $threadlist[$wv_i]['message'] = '';
			}
		}
	}
}
