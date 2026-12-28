<?php exit;
$laity_sponsor_pending = 0;
try {
	if (class_exists('SponsorService', false)) $laity_sponsor_pending = SponsorService::pendingCount();
} catch (Throwable $laity_sponsor_e) {
	$laity_sponsor_pending = 0;
}
$data['count'] = $laity_sponsor_pending;
$data['url'] = function_exists('admin_url') ? admin_url('laity_sponsor_admin', array('tab' => 'donations', 'status' => '0')) : '';
