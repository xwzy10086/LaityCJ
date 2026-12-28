<?php
/**
 * 打赏插件 - 升级脚本
 * 幂等迁移
 * 1.1.11：修复冷却时间/帖子年龄校验并移除后台预览
 *
 * 不以 <?php exit; 防护——framework 直接 include 进来
 */

!defined('DEBUG') AND exit('Access Denied.');

global $db, $conf;
try {
// 表不存在时先走 install 建表（全防御）
try { include _include(APP_PATH . 'plugin/Laity_tip/install.php'); } catch (Throwable $e) { @error_log('[laity_tip upgrade install] ' . $e->getMessage()); }


$table = $db->tablepre . 'laity_tip';

// 逐列补齐，每步独立容错，失败只记日志不回滚整包
foreach (array(
    'status' => "ALTER TABLE $table ADD COLUMN status tinyint(1) NOT NULL DEFAULT 1 COMMENT '1=有效 0=已撤销 3=处理中 4=失败 5=撤销中' AFTER message",
    'credit_type' => "ALTER TABLE $table ADD COLUMN credit_type varchar(32) NOT NULL DEFAULT '' AFTER credits",
    'create_date' => "ALTER TABLE $table ADD COLUMN create_date int(11) unsigned NOT NULL DEFAULT 0 AFTER status",
    'idem_key' => "ALTER TABLE $table ADD COLUMN idem_key varchar(64) NOT NULL DEFAULT '' AFTER status",
) as $laity_col => $laity_ddl) {
    try {
        $col = db_sql_find_one("SHOW COLUMNS FROM $table LIKE '$laity_col'");
        if (empty($col)) db_exec($laity_ddl);
    } catch (Throwable $e) { @error_log('[laity_tip upgrade col ' . $laity_col . '] ' . $e->getMessage()); }
}
// idem_key 唯一索引（历史空值先回填唯一占位，避免唯一键冲突）
try {
    $idx = db_sql_find("SHOW INDEX FROM $table");
    $has_idem = false;
    if ($idx) foreach ($idx as $i) { if ($i['Key_name'] === 'idem_key') { $has_idem = true; break; } }
    if (!$has_idem) {
        db_exec("UPDATE $table SET idem_key=CONCAT('legacy_', id) WHERE idem_key=''");
        db_exec("ALTER TABLE $table ADD UNIQUE KEY idem_key (idem_key)");
    }
} catch (Throwable $e) { @error_log('[laity_tip upgrade idem_idx] ' . $e->getMessage()); }
// 对账队列表
try {
    $pending_table = $db->tablepre . 'laity_tip_pending';
    db_exec("CREATE TABLE IF NOT EXISTS $pending_table (
      id int(10) unsigned NOT NULL AUTO_INCREMENT,
      tip_id int(10) unsigned NOT NULL DEFAULT 0,
      uid int(10) unsigned NOT NULL DEFAULT 0,
      credit_type varchar(32) NOT NULL DEFAULT 'credits',
      amount int(11) NOT NULL DEFAULT 0,
      action varchar(8) NOT NULL DEFAULT 'add',
      event varchar(64) NOT NULL DEFAULT '',
      reason varchar(255) NOT NULL DEFAULT '',
      status tinyint(1) NOT NULL DEFAULT 0,
      retry_count int(10) unsigned NOT NULL DEFAULT 0,
      create_date int(11) unsigned NOT NULL DEFAULT 0,
      update_date int(11) unsigned NOT NULL DEFAULT 0,
      PRIMARY KEY (id), KEY status_date (status, create_date), KEY tip_id (tip_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='打赏对账队列'");
} catch (Throwable $e) { @error_log('[laity_tip upgrade pending] ' . $e->getMessage()); }

// 检查索引
try {
$idx = db_sql_find("SHOW INDEX FROM $table");
$has_idx = false;
if ($idx) {
    foreach ($idx as $i) {
        if ($i['Key_name'] === 'status_date') { $has_idx = true; break; }
    }
}
if (!$has_idx) {
    db_exec("ALTER TABLE $table ADD INDEX status_date (status, create_date)");
}
} catch (Throwable $e) { @error_log('[laity_tip upgrade idx] ' . $e->getMessage()); }

// 合并新配置
$current = setting_get('laity_tip');
if (!is_array($current)) {
    $current = array();
}
$default = array(
    'enabled' => 1,
    'credit_type' => 'credits',
    'min_amount' => 1,
    'max_amount' => 10000,
    'daily_limit' => 0,
    'preset_amounts' => array(1, 5, 10, 50, 100),
    'message_enabled' => 1,
    'message_max_len' => 50,
    'cooldown_seconds' => 60,
    'thread_age_min_minutes' => 5,
    'self_tip_allowed' => 0,
    'sender_gids' => array(),
    'receiver_gids' => array(),
    'leaderboard_count' => 5,
    'show_in_thread' => 1,
    'show_button_on_thread' => 1,
    'enable_ranking_page' => 1,
    'ranking_page_size' => 20,
);
$merged = array_merge($default, $current);
try { setting_set('laity_tip', $merged); } catch (Throwable $e) { @error_log('[laity_tip upgrade setting] ' . $e->getMessage()); }

// 清缓存
try { if (class_exists('CacheHelper', false)) CacheHelper::pluginDeletePrefix('laity_tip'); } catch (Throwable $e) {}
// 不调用 plugin_clear_tmp_dir()（某些 framework 版本会抛 500，install 阶段已删 model.min.php）
try {
    $model_min = (isset($conf['tmp_path']) ? $conf['tmp_path'] : APP_PATH . 'tmp/') . 'model.min.php';
    if (is_file($model_min)) {
        @unlink($model_min);
    }
} catch (Throwable $e) {
    // 忽略
}

} catch (Throwable $e) { @error_log('[laity_tip upgrade] ' . $e->getMessage()); }
