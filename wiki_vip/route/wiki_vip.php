<?php
!defined('DEBUG') AND exit('Access Denied.');
$header['title'] = lang('wiki_vip_title') . ' - ' . $conf['sitename'];
$wv_set = WikiVipService::settings();
$wv_closed = empty($wv_set['enabled']);

if ($method == 'POST') {
	CsrfService::check();
	if ($wv_closed) message(-1, lang('wiki_vip_closed'));
	if (empty($uid)) message(-1, lang('wiki_vip_login_first'));
	$op = param('op', '');
	if ($op === 'buy') {
		$r = WikiVipService::buy($uid, param('buy_type', 'month'), param('buy_num', 1),
			param('idem', ''), $conf);
		message(!empty($r['ok']) ? 0 : -1, $r['message'],
			isset($r['end']) ? array('end' => $r['end']) : array());
	}
	message(-1, lang('wiki_vip_unknown_op'));
}

$wv_mine = (!$wv_closed && !empty($uid)) ? WikiVipService::read($uid) : null;
$wv_is_vip = WikiVipService::isVipRow($wv_mine);
if ($wv_mine) $wv_mine['level'] = WikiVipService::levelOfRow($wv_mine, $wv_set);
$wv_current_end = $wv_is_vip ? intval($wv_mine['end']) : 0;
$wv_balance = 0;
if (!empty($uid) && !empty($user)) {
	$wv_type = WikiVipService::feeTypeName($wv_set['fee_type']);
	$wv_balance = isset($user[$wv_type]) ? intval($user[$wv_type]) : 0;
}
$wv_rankings = $wv_closed ? array('level'=>array(),'days'=>array(),'grow'=>array())
	: WikiVipService::rankings($wv_set);
include _include(APP_PATH . 'plugin/wiki_vip/view/htm/wiki_vip.htm');
