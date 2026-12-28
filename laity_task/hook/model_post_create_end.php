<?php exit;
if (!empty($arr['uid']) && !empty($arr['tid']) && (!isset($arr['audit_status']) || $arr['audit_status'] == 1) && class_exists('TaskService', false)) TaskService::recordEvent($arr['uid'], 'post', 1);
