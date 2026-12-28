<?php
!defined('DEBUG') AND exit('Access Denied.');

try {
    $tablepre = $db->tablepre;
    db_exec("DROP TABLE IF EXISTS {$tablepre}Laity_viewlog");
} catch (Throwable $e) {
    if (function_exists('xn_log')) xn_log('Laity_viewlog uninstall table: ' . $e->getMessage(), 'plugin_error');
}
try { setting_delete('Laity_viewlog'); } catch (Throwable $e) {}
try { setting_delete('Laity-viewlog'); } catch (Throwable $e) {}
