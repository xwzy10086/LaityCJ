<?php exit;
if (class_exists('WikiVipService',false) && isset($_user['uid'])) { try { WikiVipService::dailyGrow($_user['uid']); } catch (Throwable $wv_e) {} }
