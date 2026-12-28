<?php exit;
if (!empty($uid) && (!isset($audit_status) || $audit_status == 1) && class_exists('TaskService', false)) TaskService::recordEvent($uid, 'thread', 1);
