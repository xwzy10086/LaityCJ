<?php exit;
$laity_verify_pending = 0;
try {
	if (class_exists('VerifyService', false)) $laity_verify_pending = VerifyService::pendingCount();
} catch (Throwable $laity_verify_e) {
	$laity_verify_pending = 0;
}
$data['count'] = $laity_verify_pending;
$data['url'] = function_exists('admin_url') ? admin_url('laity_verify_admin', array('tab' => 'pending')) : '';
