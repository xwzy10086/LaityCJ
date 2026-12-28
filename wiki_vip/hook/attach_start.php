<?php exit;
// 附件下载唯一判定点：点下载时判用户有没有生效 VIP，有 VIP/作者/管理员放行给核心
// 正常浏览器下载，没 VIP 才提示开通并阻止；viponly 插件启用时让行避免重复判定。
if (class_exists('WikiVipService', false) && WikiVipService::viponlyActive()) {
	$wv_only_action = isset($action) ? $action : param(1, '');
	if (in_array($wv_only_action, array('read','download','fetch'), true)) {
		$wv_only_aid = intval(param(2, 0));
		if ($wv_only_aid <= 0 && !empty($_SERVER['REQUEST_URI'])
			&& preg_match('#attach-(?:read|download|fetch)-(\d+)#', $_SERVER['REQUEST_URI'], $wv_only_m)) {
			$wv_only_aid = intval($wv_only_m[1]);
		}
		if ($wv_only_aid > 0) {
			$wv_only_attach = attach_read($wv_only_aid);
			if ($wv_only_attach) {
				WikiVipService::guardViponlyAttach($wv_only_attach, isset($uid) ? $uid : 0, isset($gid) ? $gid : 0);
			}
		}
	}
}
