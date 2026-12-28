<?php exit;
if (isset($thread['uid']) && $thread['uid'] && class_exists('TaskService', false)) TaskService::recordEvent($thread['uid'], 'thread', -1);
