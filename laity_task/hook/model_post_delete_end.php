<?php exit;
if (!empty($uid) && empty($post['isfirst']) && class_exists('TaskService', false)) TaskService::recordEvent($uid, 'post', -1);
