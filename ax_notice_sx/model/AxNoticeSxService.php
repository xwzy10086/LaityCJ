<?php
!defined('DEBUG') AND exit('Access Denied.');

class AxNoticeSxService {
	private static $cache = null;
	public static function defaults() {
		return array(
			'enabled'=>1,
			'exemptnew'=>0,
			'credit'=>'golds',
			'credit_number'=>1,
			'deduct_credit'=>array(),
			'free_times'=>5,
			'self_bubble_color'=>'#0d6efd',
			'other_bubble_color'=>'#f1f3f5',
			'enable_emoji'=>1,
			'enable_image'=>1,
			'image_max_mb'=>5,
			'enable_banned'=>1,
			'banned_words'=>"赌博\n博彩\n彩票投注\n刷单\n兼职刷单\n贷款\n套现\n色情\n裸聊\n约炮\n发票代开\n办证\n代考\n外挂\n私服\n加微信\n加QQ群\n私聊赚钱\n日赚\n稳赚不赔",
		);
	}
	public static function settings() {
		if (self::$cache !== null) return self::$cache;
		$s = function_exists('setting_get') ? setting_get('ax_notice_sx') : null;
		if (!is_array($s)) {
			// 兼容旧版 kv 键 ax_notice
			try { $s = function_exists('kv_get') ? kv_get('ax_notice') : null; } catch (Throwable $e) { $s = null; }
		}
		if (!is_array($s)) $s = array();
		$s = array_merge(self::defaults(), $s);
		$s['enabled'] = !isset($s['enabled']) || !empty($s['enabled']) ? 1 : 0;
		$s['exemptnew'] = !empty($s['exemptnew']) ? 1 : 0;
		$s['enable_emoji'] = !empty($s['enable_emoji']) ? 1 : 0;
		$s['enable_image'] = !empty($s['enable_image']) ? 1 : 0;
		$s['enable_banned'] = !isset($s['enable_banned']) || !empty($s['enable_banned']) ? 1 : 0;
		if (!isset($s['banned_words']) || !is_string($s['banned_words'])) $s['banned_words'] = self::defaults()['banned_words'];
		$s['banned_words'] = function_exists('mb_substr') ? mb_substr($s['banned_words'], 0, 10000, 'UTF-8') : substr($s['banned_words'], 0, 30000);
		$s['image_max_mb'] = max(1, min(20, intval($s['image_max_mb'])));
		if (!in_array($s['credit'], array('credits','golds','rmbs'), true)) $s['credit'] = 'golds';
		$s['credit_number'] = max(0, intval($s['credit_number']));
		$s['free_times'] = max(0, intval($s['free_times']));
		$gids = array();
		foreach ((array)$s['deduct_credit'] as $g) { $g = intval($g); if ($g > 0) $gids[$g] = $g; }
		$s['deduct_credit'] = array_values($gids);
		foreach (array('self_bubble_color','other_bubble_color') as $k) {
			if (!preg_match('/^#[0-9a-fA-F]{6}$/', (string)$s[$k])) $s[$k] = self::defaults()[$k];
		}
		self::$cache = $s;
		return $s;
	}
	public static function saveSettings($data) {
		$s = array_merge(self::settings(), $data);
		$r = setting_set('ax_notice_sx', $s);
		if ($r === false) return false;
		self::$cache = null;
		return self::settings();
	}
	public static function enabled() { return !empty(self::settings()['enabled']); }
	// 违禁词：一行一词或逗号分隔；命中返回该词，未命中返回空串
	public static function bannedHit($text) {
		$s = self::settings();
		if (empty($s['enable_banned'])) return '';
		$text = (string)$text;
		if ($text === '') return '';
		$words = preg_split('/[\r\n,，、;；]+/u', (string)$s['banned_words']);
		foreach ((array)$words as $w) {
			$w = trim($w);
			if ($w === '') continue;
			if (function_exists('mb_stripos') ? mb_stripos($text, $w, 0, 'UTF-8') !== false : stripos($text, $w) !== false) return $w;
		}
		return '';
	}

	public static function ensureTable() {
		global $db;
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		try {
			db_exec("CREATE TABLE IF NOT EXISTS `{$pre}notice_freetimes` ("
				."`id` int(11) unsigned NOT NULL AUTO_INCREMENT,"
				."`uid` int(11) unsigned NOT NULL DEFAULT '0',"
				."`free_times` int(11) NOT NULL DEFAULT '0',"
				."`credit` int(11) NOT NULL DEFAULT '0',"
				."`day` int(11) NOT NULL DEFAULT '0',"
				."PRIMARY KEY (`id`), UNIQUE KEY `uid` (`uid`)"
				.") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		} catch (Throwable $e) {}
		// 旧表补 day 列（按日重置，不依赖 cron 是否跑）
		try {
			$cols = db_sql_find_prepared("SHOW COLUMNS FROM `{$pre}notice_freetimes` LIKE 'day'", array());
			if (!$cols) db_exec("ALTER TABLE `{$pre}notice_freetimes` ADD COLUMN `day` int(11) NOT NULL DEFAULT '0'");
		} catch (Throwable $e) {}
	}
	public static function freeRow($uid) {
		$uid = intval($uid);
		$today = intval(date('Ymd'));
		$row = null;
		try { $row = db_find_one('notice_freetimes', array('uid'=>$uid)); } catch (Throwable $e) {}
		if (!$row) {
			self::ensureTable();
			try { db_insert('notice_freetimes', array('uid'=>$uid,'free_times'=>0,'credit'=>0,'day'=>$today)); } catch (Throwable $e) {}
			try { $row = db_find_one('notice_freetimes', array('uid'=>$uid)); } catch (Throwable $e) {}
		}
		if (!$row) return array('uid'=>$uid,'free_times'=>0,'credit'=>0,'day'=>$today);
		if (intval(isset($row['day']) ? $row['day'] : 0) !== $today) {
			try { db_update('notice_freetimes', array('uid'=>$uid), array('free_times'=>0,'day'=>$today)); } catch (Throwable $e) {}
			$row['free_times'] = 0; $row['day'] = $today;
		}
		return $row;
	}
	// 是否需要扣费：开启扣费且所在组在扣费组内，且今日免费次数用完
	public static function chargeInfo($uid, $gid) {
		$s = self::settings();
		$info = array('charge'=>false,'free_left'=>0,'used'=>0,'total_credit'=>0,'amount'=>0,'credit'=>$s['credit'],'applies'=>false,'exempt'=>false,'charge_enabled'=>!empty($s['exemptnew']));
		if (empty($s['exemptnew'])) return $info;
		// 扣费用户组不勾选 = 所有用户组都扣（包括管理员）；勾选后只扣勾选组，其余组明示不扣费
		if (!empty($s['deduct_credit']) && !in_array(intval($gid), $s['deduct_credit'], true)) {
			$info['exempt'] = true;
			return $info;
		}
		$row = self::freeRow($uid);
		$info['used'] = intval($row['free_times']);
		$info['total_credit'] = intval($row['credit']);
		$info['free_left'] = max(0, intval($s['free_times']) - $info['used']);
		$info['amount'] = intval($s['credit_number']);
		$info['charge'] = $info['free_left'] <= 0 && $info['amount'] > 0;
		$info['applies'] = true;
		return $info;
	}
	// 原子预占一次免费次数：并发发送时只有预占成功的才算免费，防双开标签页绕过扣费
	public static function reserveFree($uid, $limit) {
		global $db;
		self::freeRow($uid);
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		try {
			$n = db_exec("UPDATE `{$pre}notice_freetimes` SET free_times=free_times+1 WHERE uid=".intval($uid)." AND day=".intval(date('Ymd'))." AND free_times<".intval($limit));
			return intval($n) > 0;
		} catch (Throwable $e) { return false; }
	}
	// 发送失败退回预占的免费次数
	public static function releaseFree($uid) {
		global $db;
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		try { db_exec("UPDATE `{$pre}notice_freetimes` SET free_times=GREATEST(0,free_times-1) WHERE uid=".intval($uid)." AND day=".intval(date('Ymd'))); } catch (Throwable $e) {}
	}
	public static function consumeFree($uid) {
		global $db;
		self::freeRow($uid);
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		try { db_exec("UPDATE `{$pre}notice_freetimes` SET free_times=free_times+1, day=".intval(date('Ymd'))." WHERE uid=".intval($uid)); } catch (Throwable $e) {}
	}
	public static function addCharged($uid, $amount) {
		global $db;
		self::freeRow($uid);
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		try { db_exec("UPDATE `{$pre}notice_freetimes` SET credit=credit+".intval($amount)." WHERE uid=".intval($uid)); } catch (Throwable $e) {}
	}
	public static function creditName($type) {
		global $conf;
		$map = array('credits'=>'credits','golds'=>'golds','rmbs'=>'rmbs');
		// 优先核心后台积分名称设置（$conf 的 credits_name/golds_name/rmbs_name）
		if (isset($conf[$type.'_name']) && $conf[$type.'_name'] !== '') return strval($conf[$type.'_name']);
		$coreKeys = array('credits'=>'credits_label', 'golds'=>'golds_label', 'rmbs'=>'rmb_label');
		if (isset($coreKeys[$type])) {
			$v = lang($coreKeys[$type]);
			if ($v !== $coreKeys[$type] && $v !== '') return $v;
		}
		$key = 'ax_notice_sx_credit_'.$type;
		$v = lang($key);
		return $v === $key ? $type : $v;
	}
	// 会话历史：核心 notify 表 type=pm 双向
	public static function history($uid, $peer, $afterNid = 0, $limit = 200) {
		global $db;
		$uid = intval($uid); $peer = intval($peer); $afterNid = intval($afterNid);
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		$sql = "SELECT nid,uid,from_uid,content,message,create_date,is_read FROM `{$pre}notify`"
			." WHERE type='pm' AND ((uid=? AND from_uid=?) OR (uid=? AND from_uid=?))";
		$params = array($uid,$peer,$peer,$uid);
		if ($afterNid > 0) { $sql .= " AND nid>?"; $params[] = $afterNid; }
		$sql .= " ORDER BY nid DESC LIMIT ".max(1,min(500,intval($limit)));
		$rows = array();
		try { $rows = db_sql_find_prepared($sql, $params); } catch (Throwable $e) { $rows = array(); }
		if (!is_array($rows)) $rows = array();
		$rows = array_reverse($rows);
		$out = array();
		foreach ($rows as $r) {
			$text = isset($r['message']) && $r['message'] !== '' ? $r['message'] : (isset($r['content']) ? $r['content'] : '');
			$out[] = array(
				'nid'=>intval($r['nid']),
				'from_uid'=>intval($r['from_uid']),
				'text'=>$text,
				'create_date'=>intval($r['create_date']),
				'time_fmt'=>date('Y-m-d H:i', intval($r['create_date'])),
			);
		}
		return $out;
	}
	public static function markReadFrom($uid, $peer) {
		global $db, $conf;
		$uid = intval($uid); $peer = intval($peer);
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		try {
			$n = db_exec("UPDATE `{$pre}notify` SET is_read=1 WHERE uid={$uid} AND from_uid={$peer} AND type='pm' AND is_read=0");
			if (intval($n) > 0) {
				// 按通知表实际未读数重算写回，防计数与更新之间新到消息导致未读角标假残留
				$left = db_count('notify', array('uid'=>$uid,'is_read'=>0));
				db_exec("UPDATE `{$pre}user` SET unread_notices=".intval($left)." WHERE uid={$uid}");
				if (isset($conf['cache']['type']) && !in_array($conf['cache']['type'], array('mysql','pdo_mysql'), true)) cache_delete("user-$uid");
			}
		} catch (Throwable $e) {}
	}
	// 图片消息标记：[aximg]年月/随机名.扩展名[/aximg]，文件在 upload/ax_notice_sx/ 下
	public static function imageDir($ym = null) {
		global $conf;
		$base = !empty($conf['upload_path']) ? strval($conf['upload_path']) : './upload/';
		// 相对路径锚定站点根 APP_PATH，防后台/子目录 cwd 把文件存错位置
		if (!preg_match('#^([a-zA-Z]:[\\\\/]|/)#', $base)) {
			$root = defined('APP_PATH') ? APP_PATH : dirname(__FILE__).'/../../../';
			$base = $root.ltrim(preg_replace('#^\./#', '', $base), '/');
		}
		$dir = rtrim($base, '/').'/ax_notice_sx/';
		if ($ym !== null) $dir .= $ym.'/';
		return $dir;
	}
	public static function imageUrl($sub) {
		global $conf;
		$up = !empty($conf['upload_url']) ? strval($conf['upload_url']) : 'upload/';
		if (preg_match('#^https?://#i', $up) || strpos($up, '/') === 0) return rtrim($up, '/').'/ax_notice_sx/'.$sub;
		$bp = isset($conf['base_path']) ? rtrim(strval($conf['base_path']), '/') : '';
		return $bp.'/'.trim($up, '/').'/ax_notice_sx/'.$sub;
	}
	// 校验并保存上传图片，成功返回标记子路径（年月/文件名），失败返回 array('err'=>语言键, ...)
	public static function saveUploadedImage($file, $uid) {
		$s = self::settings();
		if (empty($s['enable_image'])) return array('err'=>'ax_notice_sx_image_disabled');
		if (!is_array($file) || intval(isset($file['error']) ? $file['error'] : 4) === UPLOAD_ERR_NO_FILE) return array('err'=>'ax_notice_sx_image_no_file');
		$err = intval($file['error']);
		$max = intval($s['image_max_mb']) * 1024 * 1024;
		if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return array('err'=>'ax_notice_sx_image_too_big', 'mb'=>intval($s['image_max_mb']));
		if ($err !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) return array('err'=>'ax_notice_sx_image_upload_fail');
		$size = intval(isset($file['size']) ? $file['size'] : 0);
		if ($size <= 0) return array('err'=>'ax_notice_sx_image_no_file');
		if ($size > $max) return array('err'=>'ax_notice_sx_image_too_big', 'mb'=>intval($s['image_max_mb']));
		$info = @getimagesize($file['tmp_name']);
		$mimes = array('image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp', 'image/gif'=>'gif', 'image/bmp'=>'bmp', 'image/avif'=>'avif');
		if (!$info || !isset($mimes[isset($info['mime']) ? $info['mime'] : ''])) return array('err'=>'ax_notice_sx_image_bad_type');
		if (intval($info[0]) < 1 || intval($info[1]) < 1 || intval($info[0]) > 12000 || intval($info[1]) > 12000) return array('err'=>'ax_notice_sx_image_bad_type');
		$ym = date('Ym');
		$dir = self::imageDir($ym);
		if (!is_dir($dir) && !@mkdir($dir, 0777, true)) return array('err'=>'ax_notice_sx_image_dir_fail');
		if (!is_writable($dir)) return array('err'=>'ax_notice_sx_image_dir_fail');
		$root = self::imageDir();
		if (!is_file($root.'.htaccess')) @file_put_contents($root.'.htaccess', "php_admin_flag engine off\n<FilesMatch \"\\.(php|phtml|phar|cgi|pl|asp|aspx|shtm|shtml|htaccess)$\">\nRequire all denied\n</FilesMatch>\n");
		$name = date('YmdHis').'_'.intval($uid).'_'.substr(md5(uniqid('', true)), 0, 12).'.'.$mimes[$info['mime']];
		if (!@move_uploaded_file($file['tmp_name'], $dir.$name)) return array('err'=>'ax_notice_sx_image_dir_fail');
		return array('sub'=>$ym.'/'.$name, 'w'=>intval($info[0]), 'h'=>intval($info[1]));
	}
	public static function deleteImage($sub) {
		if (!preg_match('#^\d{6}/[a-zA-Z0-9_]+\.(jpg|png|webp|gif|bmp|avif)$#', (string)$sub)) return;
		@unlink(self::imageDir().$sub);
	}
	public static function renderText($text, $base) {
		$h = esc_html($text);
		$h = preg_replace_callback('/\[aximg(?:=(\d{1,5})x(\d{1,5}))?\](\d{6}\/[a-zA-Z0-9_]+\.(?:jpg|png|webp|gif|bmp|avif))\[\/aximg\]/', function($m) {
			$url = esc_attr(AxNoticeSxService::imageUrl($m[3]));
			$style = '';
			$w = isset($m[1]) ? intval($m[1]) : 0;
			$hh = isset($m[2]) ? intval($m[2]) : 0;
			if ($w > 0 && $hh > 0) {
				// 预留宽高比，图片加载前后气泡高度不变，不跳动
				$dw = min(240, max(80, intval(round(320 * $w / $hh))));
				$style = ' style="width:min('.$dw.'px,62vw);aspect-ratio:'.$w.'/'.$hh.'"';
			}
			return '<a class="ax-pm-img-link" href="'.$url.'" target="_blank" rel="noopener"><img class="ax-pm-img" src="'.$url.'" alt="" loading="lazy"'.$style.'></a>';
		}, $h);
		$h = preg_replace_callback('/\[img=(\d{1,2})\]/', function($m) use ($base) {
			$id = intval($m[1]);
			if ($id < 1 || $id > 48) return $m[0];
			return '<img class="ax-pm-emoji" src="'.esc_attr($base).'/plugin/ax_notice_sx/ppimg/'.$id.'.png" alt="">';
		}, $h);
		return nl2br($h);
	}
}
