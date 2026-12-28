<?php exit;
if (!empty($isfirst) && !empty($tid) && param('viponly_form', 0) && class_exists('WikiVipService', false)
	&& WikiVipService::canPublishViponly(isset($gid) ? $gid : 0)) {
	WikiVipService::saveViponlyFlags($tid, param('VIPonly', 0) ? 1 : 0, param('VIPonlyA', 0) ? 1 : 0);
}
