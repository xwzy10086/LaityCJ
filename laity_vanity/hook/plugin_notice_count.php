<?php exit;
$laity_vanity_pending = 0;
try {
	$laity_vanity_pending = intval(db_count('laity_vanity_bids', array('status' => 5)))
		+ intval(db_count('laity_vanity_auctions', array('seller_payout_status' => 2)));
} catch (Throwable $laity_vanity_e) {
	$laity_vanity_pending = 0;
}
$data['count'] = $laity_vanity_pending;
$data['url'] = function_exists('admin_url') ? admin_url('laity_vanity_admin', array('tab' => 'auctions')) : '';
