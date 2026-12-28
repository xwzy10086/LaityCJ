<?php exit;
$laity_gift_pending = 0;
try {
	if (class_exists('GiftService', false)) $laity_gift_pending = GiftService::pendingPayoutCount();
} catch (Throwable $laity_gift_e) {
	$laity_gift_pending = 0;
}
$data['count'] = $laity_gift_pending;
$data['url'] = function_exists('admin_url') ? admin_url('laity_gift_admin', array('tab' => 'orders')) : '';
