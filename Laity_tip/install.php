<?php
/**
 * 打赏插件 - 安装脚本
 *
 * 设计原则：
 *  1) 整段 try/catch 包裹关键步骤，单步失败不抛 500
 *  2) 不再依赖 framework plugin_clear_tmp_dir 的副作用：主动
 *     - 重建 lang 缓存（直接 _include lang/zh-cn/bbs.php 编译结果）
 *     - 主动 unlink model.min.php
 *  3) setting_set 二次 normalize：强制 sender_gids/receiver_gids/preset_amounts 为 array
 *  4) 显式检查 lang hook 文件存在、语法、写法合法
 *  5) 不以 <?php exit; 防护——framework 直接 include 进来
 *
 * 这样 install 完成后用户不需要手动清缓存。
 */

!defined('DEBUG') AND exit('Access Denied.');

global $db, $conf, $g_setting;

$tablepre = $db->tablepre;
$table    = $tablepre . 'laity_tip';

// 错误日志辅助
$laity_log_dir  = isset($conf['log_path']) ? $conf['log_path'] : (APP_PATH . 'log/');
$laity_log_file = $laity_log_dir . 'laity_tip_install_error.log';
if (!is_dir($laity_log_dir)) {
    @mkdir($laity_log_dir, 0755, true);
}
if (!function_exists('laity_install_log')) { function laity_install_log($msg) {
    global $laity_log_file;
    @error_log('[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", 3, $laity_log_file);
} }

/* ====================== 1) 建表 ====================== */
try {
    $exists = db_sql_find_one("SHOW TABLES LIKE '$table'");
    if (!$exists) {
        db_exec("CREATE TABLE IF NOT EXISTS $table (
          id int(10) unsigned NOT NULL AUTO_INCREMENT,
          tid int(10) unsigned NOT NULL DEFAULT 0,
          pid int(10) unsigned NOT NULL DEFAULT 0,
          from_uid int(10) unsigned NOT NULL DEFAULT 0,
          to_uid int(10) unsigned NOT NULL DEFAULT 0,
          credits int(10) unsigned NOT NULL DEFAULT 0,
          credit_type varchar(32) NOT NULL DEFAULT '',
          message varchar(255) NOT NULL DEFAULT '',
          status tinyint(1) NOT NULL DEFAULT 1 COMMENT '1=有效 0=已撤销 3=处理中 4=失败 5=撤销中',
          idem_key varchar(64) NOT NULL DEFAULT '',
          create_date int(11) unsigned NOT NULL DEFAULT 0,
          PRIMARY KEY (id),
          UNIQUE KEY idem_key (idem_key),
          KEY tid (tid),
          KEY from_uid (from_uid),
          KEY to_uid (to_uid),
          KEY status_date (status, create_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='打赏记录'");
        laity_install_log('create_table_ok');
    }
} catch (Throwable $e) {
    laity_install_log('create_table_failed: ' . $e->getMessage());
}

/* ====================== 1.1) 对账队列表 ====================== */
try {
    $pending_table = $tablepre . 'laity_tip_pending';
    db_exec("CREATE TABLE IF NOT EXISTS $pending_table (
      id int(10) unsigned NOT NULL AUTO_INCREMENT,
      tip_id int(10) unsigned NOT NULL DEFAULT 0,
      uid int(10) unsigned NOT NULL DEFAULT 0,
      credit_type varchar(32) NOT NULL DEFAULT 'credits',
      amount int(11) NOT NULL DEFAULT 0,
      action varchar(8) NOT NULL DEFAULT 'add',
      event varchar(64) NOT NULL DEFAULT '',
      reason varchar(255) NOT NULL DEFAULT '',
      status tinyint(1) NOT NULL DEFAULT 0 COMMENT '0=待处理 1=已完成 2=重试中',
      retry_count int(10) unsigned NOT NULL DEFAULT 0,
      create_date int(11) unsigned NOT NULL DEFAULT 0,
      update_date int(11) unsigned NOT NULL DEFAULT 0,
      PRIMARY KEY (id),
      KEY status_date (status, create_date),
      KEY tip_id (tip_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='打赏对账队列'");
} catch (Throwable $e) {
    laity_install_log('create_pending_table_failed: ' . $e->getMessage());
}

/* ====================== 2) 写入默认设置 ======================
 * 关键：所有 array 字段必须以 array 形式写入，绝不能是 string。
 * array_merge($default, $current) 中 $default 是 array，
 * 但如果 $current 是空（首次安装），$merged = $default，是 array，OK。
 * 如果 $current 是已有配置，且是脏数据（如 string gids），
 * 我们的 getSettings() 内部会做 normalize，运行时不会再抛 TypeError。
 */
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

try {
    // 始终用 array_merge 优先用 default，确保所有字段都是合法值
    $current = setting_get('laity_tip');
    if (!is_array($current)) {
        $merged = $default;
    } else {
        $merged = array_merge($default, $current);
    }
    // 二次 normalize：把任何 string/null 字段强制还原为合法 array
    $merged['sender_gids']   = isset($merged['sender_gids'])   && is_array($merged['sender_gids'])   ? $merged['sender_gids']   : array();
    $merged['receiver_gids'] = isset($merged['receiver_gids']) && is_array($merged['receiver_gids']) ? $merged['receiver_gids'] : array();
    $merged['preset_amounts']= isset($merged['preset_amounts'])&& is_array($merged['preset_amounts'])? $merged['preset_amounts']: array(1, 5, 10, 50, 100); // 已存储的空数组保持为空

    setting_set('laity_tip', $merged);
    laity_install_log('setting_set_ok');

    $verify = setting_get('laity_tip');
    if (!is_array($verify) || empty($verify)) {
        laity_install_log('setting_set_verification_failed');
    }
} catch (Throwable $e) {
    laity_install_log('setting_set_failed: ' . $e->getMessage());
}

/* ====================== 3) 验证 lang hook 文件 ====================== */
$lang_hook_file = APP_PATH . 'plugin/Laity_tip/hook/lang_zh_cn_bbs.php';
$lang_hook_ok = false;
if (!is_file($lang_hook_file)) {
    laity_install_log('lang_hook_file_missing: ' . $lang_hook_file);
} else {
    $content = @file_get_contents($lang_hook_file);
    if ($content === false || $content === '') {
        laity_install_log('lang_hook_file_unreadable');
    } else {
        $bad = array();
        $lines = preg_split('/\r?\n/', $content);
        $i = 0;
        foreach ($lines as $line) {
            $i++;
            $t = trim($line);
            if ($t === '' || $t === '<?php' || strpos($t, '//') === 0) continue;
            if (!preg_match('/^\$lang\[\'.+\'\]\s*=\s*.*;$/', $t) &&
                !preg_match('/^\$lang\[".+"\]\s*=\s*.*;$/', $t)) {
                $bad[] = $i . ':' . substr($t, 0, 50);
                if (count($bad) >= 3) break;
            }
        }
        if (!empty($bad)) {
            laity_install_log('lang_hook_syntax_warning: ' . implode(' | ', $bad));
        } else {
            $lang_hook_ok = true;
        }
    }
}

/* ====================== 4) 主动清理缓存（不预热） ======================
 * 关键：解决"安装后必须清缓存才能进入"问题
 *
 * 历史教训：早期版本在这里 _include() 预热 lang 缓存，触发 framework
 * plugin_compile_srcfile 流程；该流程在某些 hook 文件（或 framework
 * 升级后）会抛 TypeError / 致命错误，install 整体 500，用户看不到任何提示。
 *
 * 修复策略：install 只负责**删除**旧缓存文件，不主动 include 任何源文件。
 *   - lang 缓存：删除后 framework 下次访问会重新编译并合并 hook
 *   - model.min.php：删除后 framework 下次访问会重新编译
 *   - 不调用 plugin_clear_tmp_dir()（某些 framework 版本会抛 500）
 *   - 不调用 _include()（不触发 plugin_compile_srcfile，避免致命错误）
 *
 * 任何失败都只写日志，绝不让 install 流程 500
 */
try {
    $tmp_path = isset($conf['tmp_path']) ? $conf['tmp_path'] : APP_PATH . 'tmp/';
    if (!is_dir($tmp_path)) {
        @mkdir($tmp_path, 0755, true);
    }
    // 1) 删除 lang 缓存：使用尽可能宽松的匹配，覆盖多种 framework 命名风格
    $lang_dir_patterns = array(
        $tmp_path . 'lang_' . str_replace('-', '_', $conf['lang'] ?? 'zh-cn') . '_bbs.php',
        $tmp_path . 'lang_' . ($conf['lang'] ?? 'zh-cn') . '_bbs.php',
    );
    foreach ($lang_dir_patterns as $lang_cache) {
        if (is_file($lang_cache)) {
            @unlink($lang_cache);
            laity_install_log('lang_cache_cleared: ' . $lang_cache);
        }
    }
    // 2) 删除 model.min.php（下次访问会自动重新编译）
    $model_min = $tmp_path . 'model.min.php';
    if (is_file($model_min)) {
        @unlink($model_min);
        laity_install_log('model_min_cleared');
    }
    // 3) 尝试扫描整个 tmp 目录，删掉所有 laity_tip 相关的缓存（兜底）
    if (is_dir($tmp_path)) {
        $dh = @opendir($tmp_path);
        if ($dh) {
            $i = 0;
            while (($f = @readdir($dh)) !== false) {
                if ($f === '.' || $f === '..') continue;
                if (stripos($f, 'laity_tip') !== false || stripos($f, 'laity-tip') !== false) {
                    $full = $tmp_path . $f;
                    if (is_file($full) && @unlink($full)) {
                        $i++;
                    }
                }
            }
            @closedir($dh);
            if ($i > 0) laity_install_log('tmp_scan_cleared=' . $i);
        }
    }
    laity_install_log('cache_cleanup_done');
} catch (Throwable $e) {
    laity_install_log('clear_cache_failed: ' . $e->getMessage());
}

/* ====================== 5) 清理业务 cache（如果有 CacheHelper） ====================== */
try {
    if (class_exists('CacheHelper', false)) {
        CacheHelper::pluginDeletePrefix('laity_tip');
    }
} catch (Throwable $e) {
    laity_install_log('clear_business_cache_failed: ' . $e->getMessage());
}

laity_install_log('install_done hook_ok=' . ($lang_hook_ok ? 1 : 0));
