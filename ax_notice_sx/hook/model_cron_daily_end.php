<?php exit;
try { db_update('notice_freetimes', array(), array('free_times'=>0)); } catch (Throwable $e) {}
