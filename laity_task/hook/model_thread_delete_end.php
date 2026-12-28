<?php exit;
if (!empty($uid) && (!isset($is_deleted) || $is_deleted == 0) && class_exists('TaskService', false)) TaskService::recordEvent($uid, 'thread', -1);
