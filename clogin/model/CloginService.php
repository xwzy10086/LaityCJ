<?php
// 彩虹聚合登录：QQ / 微信 / 微博 / 支付宝快捷登录
// APPKEY 只在服务端与聚合接口通信时使用，绝不输出到前台页面。

class CloginService {

	public static function types() {
		return array('qq', 'wx', 'sina', 'alipay');
	}

	public static function defaults() {
		return array(
			'enabled' => 1,
			'apiurl' => 'https://u.cccyun.cc/',
			'appid' => '',
			'appkey' => '',
			'autoreg' => 0,
			'opentype' => array(),
		);
	}

	public static function settings() {
		$s = null;
		try { $s = setting_get('clogin'); } catch (Throwable $e) {}
		if (!is_array($s)) {
			// 兼容旧版 kv 存储（旧插件把配置存在 kv 的 clogin 键）
			try { $old = kv_get('clogin'); } catch (Throwable $e) { $old = null; }
			if (is_array($old)) $s = $old;
		}
		if (!is_array($s)) $s = array();
		$s = array_merge(self::defaults(), $s);
		$s['enabled'] = !empty($s['enabled']) ? 1 : 0;
		$s['autoreg'] = !empty($s['autoreg']) ? 1 : 0;
		$s['apiurl'] = trim((string)$s['apiurl']);
		$s['appid'] = trim((string)$s['appid']);
		$s['appkey'] = trim((string)$s['appkey']);
		if (is_string($s['opentype'])) $s['opentype'] = $s['opentype'] === '' ? array() : explode(',', $s['opentype']);
		$types = array();
		foreach ((array)$s['opentype'] as $t) {
			$t = trim((string)$t);
			if (in_array($t, self::types(), true) && !in_array($t, $types, true)) $types[] = $t;
		}
		$s['opentype'] = $types;
		return $s;
	}

	public static function saveSettings($in) {
		$cur = self::settings();
		$apiurl = trim((string)(isset($in['apiurl']) ? $in['apiurl'] : ''));
		if ($apiurl !== '' && !preg_match('#^https?://[^\s]+$#i', $apiurl)) return false;
		if ($apiurl !== '' && substr($apiurl, -1) !== '/') $apiurl .= '/';
		$appkey = trim((string)(isset($in['appkey']) ? $in['appkey'] : ''));
		if ($appkey === '') $appkey = $cur['appkey']; // 留空不修改已保存密钥
		$types = array();
		foreach ((array)(isset($in['opentype']) ? $in['opentype'] : array()) as $t) {
			$t = trim((string)$t);
			if (in_array($t, self::types(), true) && !in_array($t, $types, true)) $types[] = $t;
		}
		$s = array(
			'enabled' => !empty($in['enabled']) ? 1 : 0,
			'apiurl' => $apiurl,
			'appid' => trim((string)(isset($in['appid']) ? $in['appid'] : '')),
			'appkey' => $appkey,
			'autoreg' => !empty($in['autoreg']) ? 1 : 0,
			'opentype' => $types,
		);
		try {
			$r = setting_set('clogin', $s);
			if ($r === false) return false;
		} catch (Throwable $e) { return false; }
		return self::settings();
	}

	public static function configured($s = null) {
		if ($s === null) $s = self::settings();
		return !empty($s['enabled']) && $s['apiurl'] !== '' && $s['appid'] !== '' && $s['appkey'] !== '' && !empty($s['opentype']);
	}

	public static function ensureTable() {
		global $db;
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		try {
			db_exec("CREATE TABLE IF NOT EXISTS `{$pre}user_clogin_connect` (
				`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
				`uid` int(11) unsigned NOT NULL DEFAULT '0',
				`type` varchar(20) NOT NULL DEFAULT '',
				`openid` varchar(190) NOT NULL DEFAULT '',
				PRIMARY KEY (`id`),
				UNIQUE KEY `type_openid` (`type`,`openid`),
				UNIQUE KEY `uid_type` (`uid`,`type`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		} catch (Throwable $e) {}
		// 旧表先去重再补唯一索引：重复 (type,openid)/(uid,type) 只保留最早一行，否则索引建不成可重复绑定
		try { db_exec("DELETE t1 FROM `{$pre}user_clogin_connect` t1 INNER JOIN `{$pre}user_clogin_connect` t2 ON t1.`type`=t2.`type` AND t1.`openid`=t2.`openid` AND t1.`id`>t2.`id`"); } catch (Throwable $e) {}
		try { db_exec("DELETE t1 FROM `{$pre}user_clogin_connect` t1 INNER JOIN `{$pre}user_clogin_connect` t2 ON t1.`uid`=t2.`uid` AND t1.`type`=t2.`type` AND t1.`id`>t2.`id`"); } catch (Throwable $e) {}
		// 旧表升级：openid 加长 + 补唯一索引
		try { db_exec("ALTER TABLE `{$pre}user_clogin_connect` MODIFY `openid` varchar(190) NOT NULL DEFAULT ''"); } catch (Throwable $e) {}
		try { db_exec("ALTER TABLE `{$pre}user_clogin_connect` ADD UNIQUE KEY `type_openid` (`type`,`openid`)"); } catch (Throwable $e) {}
		try { db_exec("ALTER TABLE `{$pre}user_clogin_connect` ADD UNIQUE KEY `uid_type` (`uid`,`type`)"); } catch (Throwable $e) {}
	}

	public static function boundUid($type, $openid) {
		try {
			$r = db_find_one('user_clogin_connect', array('type' => $type, 'openid' => $openid));
		} catch (Throwable $e) { return 0; }
		if (!$r) return 0;
		$user = user_read(intval($r['uid']));
		if (empty($user)) {
			try { db_delete('user_clogin_connect', array('id' => $r['id'])); } catch (Throwable $e) {}
			return 0;
		}
		return intval($r['uid']);
	}

	public static function isBound($uid, $type) {
		if (empty($uid)) return false;
		try {
			$r = db_find_one('user_clogin_connect', array('uid' => intval($uid), 'type' => $type));
		} catch (Throwable $e) { return false; }
		return !empty($r);
	}

	public static function boundCount($uid) {
		try { return intval(db_count('user_clogin_connect', array('uid' => intval($uid)))); } catch (Throwable $e) { return 0; }
	}

	public static function bind($uid, $type, $openid) {
		// 无唯一索引的旧表也不能重复绑定：自己已绑该类型或该 openid 已绑他人都拒绝
		$exist = self::boundUid($type, $openid);
		if ($exist) return $exist === intval($uid);
		if (self::isBound($uid, $type)) return false;
		try {
			$r = db_insert('user_clogin_connect', array('uid' => intval($uid), 'type' => $type, 'openid' => $openid));
			return !empty($r);
		} catch (Throwable $e) { return false; }
	}

	public static function unbind($uid, $type) {
		try { db_delete('user_clogin_connect', array('uid' => intval($uid), 'type' => $type)); } catch (Throwable $e) {}
	}

	// ---- 聚合接口（服务端请求，密钥不进前台）----

	private static function apiGet($params) {
		$s = self::settings();
		$url = rtrim($s['apiurl'], '/') . '/connect.php?' . http_build_query($params);
		$body = false;
		if (function_exists('curl_init')) {
			$ch = curl_init();
			curl_setopt($ch, CURLOPT_URL, $url);
			curl_setopt($ch, CURLOPT_TIMEOUT, 10);
			$body = '';
			curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use (&$body) {
				$body .= $chunk;
				return strlen($body) > 1048576 ? 0 : strlen($chunk);
			});
			curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
			curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
			curl_setopt($ch, CURLOPT_USERAGENT, 'XiunoX-Clogin/1.1.2');
			curl_exec($ch);
			curl_close($ch);
		}
		if ($body === false || $body === '' || strlen($body) > 1048576) return null;
		$arr = json_decode($body, true);
		return is_array($arr) ? $arr : null;
	}

	public static function loginUrl($type, $callback) {
		$s = self::settings();
		$state = bin2hex(random_bytes(16));
		$_SESSION['clogin_state'] = $state;
		$_SESSION['clogin_type'] = $type;
		$arr = self::apiGet(array(
			'act' => 'login',
			'appid' => $s['appid'],
			'appkey' => $s['appkey'],
			'type' => $type,
			'redirect_uri' => $callback,
			'state' => $state,
		));
		if (is_array($arr) && isset($arr['code']) && intval($arr['code']) === 0 && !empty($arr['url'])
			&& preg_match('#^https?://#i', (string)$arr['url'])) {
			return (string)$arr['url'];
		}
		return '';
	}

	public static function callback($code) {
		$s = self::settings();
		$arr = self::apiGet(array(
			'act' => 'callback',
			'appid' => $s['appid'],
			'appkey' => $s['appkey'],
			'code' => $code,
		));
		if (!is_array($arr) || !isset($arr['code']) || intval($arr['code']) !== 0) return null;
		$type = isset($arr['type']) ? trim((string)$arr['type']) : '';
		$openid = isset($arr['social_uid']) ? trim((string)$arr['social_uid']) : '';
		if (!in_array($type, self::types(), true) || $openid === '' || strlen($openid) > 190) return null;
		return array(
			'type' => $type,
			'openid' => $openid,
			'nickname' => isset($arr['nickname']) ? trim((string)$arr['nickname']) : '',
			'faceimg' => isset($arr['faceimg']) ? trim((string)$arr['faceimg']) : '',
		);
	}

	// ---- 自动注册 / 登录 ----

	public static function createUser($type, $openid, $nickname, $faceimg) {
		global $conf, $time, $longip;
		// 按核心 is_username 字符集清洗（词字符+中日韩），截断保证加后缀后仍 <=16 字
		$base = preg_replace('/[^\w\x{4E00}-\x{9FA5}\x{1100}-\x{11FF}\x{3130}-\x{318F}\x{AC00}-\x{D7AF}]+/u', '', (string)$nickname);
		if ($base === '' || $base === null) $base = $type . '_user';
		// 保留词防冒充：命中核心保留词库或常见官方称呼时改用兜底名
		$reserved = false;
		if (class_exists('SensitiveWordFilter')) {
			try {
				$rc = SensitiveWordFilter::content_check($base, SensitiveWordFilter::TYPE_RESERVED);
				$reserved = empty($rc['pass']);
			} catch (Throwable $e) {}
		}
		if (!$reserved && preg_match('/管理员|官方|站长|客服|系统|admin|administrator|official|system/i', $base)) $reserved = true;
		if ($reserved) $base = $type . '_user';
		$base16 = function_exists('mb_substr') ? mb_substr($base, 0, 16, 'UTF-8') : substr($base, 0, 16);
		$base9 = function_exists('mb_substr') ? mb_substr($base, 0, 9, 'UTF-8') : substr($base, 0, 9);
		$username = '';
		for ($i = 0; $i < 20; $i++) {
			$candidate = $i === 0 ? $base16 : $base9 . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
			$err = '';
			if (function_exists('is_username') && !is_username($candidate, $err)) continue;
			if (user_read_by_username($candidate)) continue;
			// nickname 同样唯一，候选名被他人用作昵称时换名
			try { if (db_find_one('user', array('nickname' => $candidate))) continue; } catch (Throwable $e) {}
			$username = $candidate; break;
		}
		if ($username === '') return 0;
		$email = '';
		for ($i = 0; $i < 10; $i++) {
			$candidate = 'clogin_' . bin2hex(random_bytes(6)) . '@clogin.local';
			if (!user_read_by_email($candidate)) { $email = $candidate; break; }
		}
		if ($email === '') return 0;
		$user = array(
			'username' => $username,
			'nickname' => $username,
			'email' => $email,
			'password' => '',
			'salt' => '',
			'gid' => 101,
			'create_ip' => $longip,
			'create_date' => $time,
			'logins' => 0,
			'login_date' => 0,
			'login_ip' => 0,
		);
		if (function_exists('db_check_column_exists') && db_check_column_exists('user', 'password_hash')) {
			$user['password_hash'] = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
		} else {
			$user['salt'] = (string)random_int(100000, 999999);
			$user['password'] = md5(md5(bin2hex(random_bytes(24))) . $user['salt']);
		}
		try { $uid = user_create($user); } catch (Throwable $e) { return 0; }
		if (empty($uid)) return 0;
		if (!self::bind($uid, $type, $openid)) {
			// 并发回调已绑到另一账号时登录那个账号，并删掉刚建的孤儿账号
			$bound = self::boundUid($type, $openid);
			try { if (function_exists('user_delete')) user_delete(intval($uid)); } catch (Throwable $e) {}
			return $bound ? intval($bound) : 0;
		}
		self::saveAvatar($uid, $faceimg);
		return intval($uid);
	}

	private static function saveAvatar($uid, $faceimg) {
		global $conf, $time;
		if ($faceimg === '' || !preg_match('#^https?://#i', $faceimg)) return;
		$host = parse_url($faceimg, PHP_URL_HOST);
		if (!$host) return;
		// 防 SSRF：IP 字面量与 A/AAAA 解析结果任一为内网/本机都不抓（IPv6 字面量也要判）
		$hostCheck = trim($host, '[]');
		if (filter_var($hostCheck, FILTER_VALIDATE_IP)) {
			if (!filter_var($hostCheck, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return;
		} else {
			$ips = array();
			$a = gethostbynamel($host);
			if (is_array($a)) $ips = array_merge($ips, $a);
			if (function_exists('dns_get_record')) {
				try {
					foreach ((array)@dns_get_record($host, DNS_AAAA) as $rec) {
						if (!empty($rec['ipv6'])) $ips[] = $rec['ipv6'];
					}
				} catch (Throwable $e) {}
			}
			foreach ($ips as $ip) {
				if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return;
			}
		}
		$data = false;
		if (function_exists('curl_init')) {
			$ch = curl_init();
			curl_setopt($ch, CURLOPT_URL, $faceimg);
			curl_setopt($ch, CURLOPT_TIMEOUT, 8);
			$data = '';
			curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use (&$data) {
				$data .= $chunk;
				return strlen($data) > 2097152 ? 0 : strlen($chunk);
			});
			curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
			curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
			curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
			curl_exec($ch);
			curl_close($ch);
		}
		if ($data === false || $data === '' || strlen($data) > 2097152) return;
		$info = @getimagesizefromstring($data);
		if (!$info || intval($info[0]) < 1 || intval($info[1]) < 1 || intval($info[0]) > 4096 || intval($info[1]) > 4096) return;
		$exts = array(IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp');
		if (!isset($exts[$info[2]])) return;
		$dir = substr(sprintf('%09d', $uid), 0, 3);
		$upload = isset($conf['upload_path']) ? $conf['upload_path'] : './upload/';
		if ($upload !== '' && $upload[0] !== '/' && strpos($upload, '://') === false) $upload = APP_PATH . ltrim($upload, './');
		$path = rtrim($upload, '/') . '/avatar/' . $dir . '/';
		try {
			if (!is_dir($path)) mkdir($path, 0755, true);
			if (file_put_contents($path . $uid . '.' . $exts[$info[2]], $data) !== false) {
				user_update($uid, array('avatar' => $time));
			}
		} catch (Throwable $e) {}
	}

	// 返回 '' 表示登录成功，否则返回语言键
	public static function loginUser($uid) {
		global $time, $longip, $ip;
		$user = user_read(intval($uid));
		if (empty($user)) return 'clogin_login_fail';
		try {
			if (!isset($ip)) $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
			include_once APP_PATH . 'model/banned_ip.func.php';
			if (function_exists('banned_ip_check') && banned_ip_check($ip)) return 'clogin_user_banned';
		} catch (Throwable $e) {}
		try {
			if (!class_exists('UserBanService', false) && is_file(APP_PATH . 'lib/UserBanService.php')) {
				include_once APP_PATH . 'lib/UserBanService.php';
			}
			if (class_exists('UserBanService') && !in_array(intval($user['gid']), UserBanService::ADMIN_GIDS, true)) {
				$check = UserBanService::checkBanByScene(intval($uid), 'login');
				if (isset($check['allowed']) && !$check['allowed']) return 'clogin_user_banned';
			}
		} catch (Throwable $e) {}
		user_update(intval($uid), array('login_ip' => $longip, 'login_date' => $time, 'logins+' => 1));
		$GLOBALS['uid'] = intval($uid);
		if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
		$_SESSION['uid'] = intval($uid);
		user_token_set(intval($uid));
		return '';
	}
}
