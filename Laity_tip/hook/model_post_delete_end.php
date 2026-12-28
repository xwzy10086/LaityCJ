<?php exit;
// 删楼不删打赏记录（保留审计/撤销），仅清缓存
$tid = isset($post['tid']) ? intval($post['tid']) : 0;
if ($tid > 0 && class_exists('LaityTipService', false)) {
    try { LaityTipService::clearThreadCache($tid); } catch (Throwable $e) {}
}
