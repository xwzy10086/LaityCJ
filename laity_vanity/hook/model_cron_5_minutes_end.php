<?php exit;
if (class_exists('VanityService', false)) {
	try { VanityService::processMaintenance(50); } catch (Throwable $laity_vanity_e) {}
}
