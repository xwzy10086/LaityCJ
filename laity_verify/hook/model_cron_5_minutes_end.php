<?php exit;
if (class_exists('VerifyService', false)) {
	try { VerifyService::processMaintenance(100); } catch (Throwable $laity_verify_e) {}
}
