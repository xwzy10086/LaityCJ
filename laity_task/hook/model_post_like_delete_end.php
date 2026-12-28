<?php exit;
if (!empty($r) && $r > 0 && class_exists('TaskService', false)) TaskService::recordLike($uid, $pid, false);
