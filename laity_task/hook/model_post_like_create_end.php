<?php exit;
if (!empty($r) && $r == 1 && class_exists('TaskService', false)) TaskService::recordLike($uid, $pid, true);
