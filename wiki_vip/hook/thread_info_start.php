<?php exit;
// 整帖仅VIP判定：生效会员/作者/管理员正常看，没会员提示开通；viponly 插件启用时让行
if (!empty($thread['tid']) && class_exists('WikiVipService', false) && WikiVipService::viponlyActive()) {
	$wv_only_flags = WikiVipService::viponlyFlags($thread['tid']);
	if (!empty($wv_only_flags['viponly'])
		&& !WikiVipService::canViewViponly(isset($uid) ? $uid : 0, isset($gid) ? $gid : 0, isset($thread['uid']) ? $thread['uid'] : 0)) {
		if (empty($uid)) {
			message(-1, jump(lang('wiki_vip_only_need_login'), url('user-login'), 5));
		} else {
			message(-1, jump(lang('wiki_vip_only_need_vip'), url('wiki_vip'), 5));
		}
	}
}
