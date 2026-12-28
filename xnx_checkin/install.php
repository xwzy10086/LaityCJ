<?php
!defined('DEBUG') AND exit('Forbidden');
$tablepre = $db->tablepre;

// 创建签到日志表（InnoDB 支持事务）
$sql = "CREATE TABLE IF NOT EXISTS `" . $tablepre . "xnx_checkin_log` (
  logid INT(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  uid INT(11) UNSIGNED NOT NULL DEFAULT 0 COMMENT '用户UID',
  checkin_date INT(11) UNSIGNED NOT NULL DEFAULT 0 COMMENT '签到日期(Ymd时间戳)',
  checkin_time INT(11) UNSIGNED NOT NULL DEFAULT 0 COMMENT '签到时间戳',
  continuous_days INT(11) UNSIGNED NOT NULL DEFAULT 0 COMMENT '连续签到天数',
  total_days INT(11) UNSIGNED NOT NULL DEFAULT 0 COMMENT '累计签到天数',
  reward_amount INT(11) UNSIGNED NOT NULL DEFAULT 0 COMMENT '本次奖励积分',
  is_top3 TINYINT(1) UNSIGNED NOT NULL DEFAULT 0 COMMENT '是否每日前三名(0否1是)',
  top3_rank TINYINT(1) UNSIGNED NOT NULL DEFAULT 0 COMMENT '前三名排名(1/2/3)',
  mood VARCHAR(20) NOT NULL DEFAULT '' COMMENT '签到心情(happy/calm/tired/sad/excited)',
  ip INT(11) UNSIGNED NOT NULL DEFAULT 0 COMMENT '签到IP',
  PRIMARY KEY (logid),
  UNIQUE KEY `uid_date` (uid, checkin_date),
  KEY `checkin_date` (checkin_date),
  KEY `uid` (uid),
  KEY `total_days` (total_days DESC),
  KEY `continuous_days` (continuous_days DESC)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='签到日志'";
try { db_exec($sql); } catch (Throwable $e) { error_log('[xnx_checkin] install log table: ' . $e->getMessage()); }

// 创建心情记录表
$moodTableSql = "CREATE TABLE IF NOT EXISTS `" . $tablepre . "xnx_checkin_mood` (
  id INT(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  uid INT(11) UNSIGNED NOT NULL DEFAULT 0 COMMENT '用户UID',
  mood VARCHAR(20) NOT NULL DEFAULT '' COMMENT '心情类型(happy/calm/tired/sad/excited)',
  checkin_date INT(11) UNSIGNED NOT NULL DEFAULT 0 COMMENT '签到日期(Ymd时间戳)',
  checkin_time INT(11) UNSIGNED NOT NULL DEFAULT 0 COMMENT '签到时间戳',
  PRIMARY KEY (id),
  UNIQUE KEY `uid_date` (uid, checkin_date),
  KEY `checkin_date` (checkin_date),
  KEY `mood` (mood)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='签到心情记录'";
try { db_exec($moodTableSql); } catch (Throwable $e) { error_log('[xnx_checkin] install mood table: ' . $e->getMessage()); }

// 设置默认配置
$kv = array(
    'reward_credits_type' => 'credits',
    'reward_base_min' => 1,
    'reward_base_max' => 10,
    'reward_continuous_3' => 5,
    'reward_continuous_7' => 10,
    'reward_continuous_15' => 20,
    'reward_continuous_30' => 50,
    'reward_weekly_full' => 30,
    'reward_monthly_full' => 100,
    'reward_top1' => 20,
    'reward_top2' => 15,
    'reward_top3' => 10,
);
if (!setting_get('xnx_checkin')) { setting_set('xnx_checkin', $kv); }

?>
