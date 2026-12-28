<?php exit;
// 删帖不删打赏记录（保留审计/撤销/防刷口径），仅清缓存
$tid = isset($thread['tid']) ? intval($thread['tid']) : 0;
if ($tid > 0 && class_exists('LaityTipService', false)) {
    try { LaityTipService::clearThreadCache($tid); } catch (Throwable $e) {}
}
