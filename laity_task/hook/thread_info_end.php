<?php exit;
if (!empty($uid) && !empty($tid) && class_exists('TaskService', false)) TaskService::recordView($uid, $tid);
