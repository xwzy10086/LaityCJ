<?php
!defined('DEBUG') AND exit('Access Denied.');

/**
 * 身份认证（加 V）核心服务：认证类型、用户申请/修改/续期、管理员审核、
 * 认证徽章展示（头像角标 + 用户名后标签）、已认证用户目录、审计日志。
 * 申请费用经 CreditsService 扣除（内部自带事务），驳回按后台设置退费，
 * 退费以 fee_status CAS 抢占防重复。证明图片存 upload/laity_verify/ 随机名，
 * 只经插件路由鉴权输出（申请人本人/管理员），不公开直链。
 */
class VerifyService {
	const APP_PENDING = 0;
	const APP_APPROVED = 1;
	const APP_REJECTED = 2;
	const APP_WITHDRAWN = 3;

	const CERT_ACTIVE = 1;
	const CERT_REVOKED = 2;
	const CERT_EXPIRED = 3;
	const CERT_CANCELLED = 4;

	private static $settingsCache = null;
	private static $typesCache = null;
	private static $displayCache = array();
	private static $wearColumnReady = array();

	public static function defaults() {
		return array(
			'enabled' => 1,
			'min_register_days' => 0,   // 申请门槛：注册天数
			'min_posts' => 0,           // 申请门槛：发帖+回帖数
			'min_credits' => 0,         // 申请门槛：积分（credits 字段）
			'fee' => 0,                 // 申请费用，0=免费
			'fee_type' => 'golds',      // 费用币种 credits/golds/rmbs
			'refund_on_reject' => 1,    // 驳回退费
			'reject_cooldown_days' => 7,
			'valid_days' => 0,          // 认证有效天数，0=永久
			'expire_notify_days' => 7,  // 到期前多少天通知续期
			'proof_required' => 1,      // 必须提交证明（图片或链接）
			'proof_max_mb' => 5,        // 单张证明图大小上限 MB
			'badge_avatar' => 1,        // 头像右下角徽章
			'badge_username' => 1,      // 用户名后认证标签
			'show_title' => 1,          // 标签显示称号（关则只显示图标）
			'directory_enabled' => 1,   // 已认证用户目录
			'discover_name' => '身份认证',
			'discover_icon' => 'ti-rosette-discount-check',
			'discover_rank' => 52,
		);
	}

	public static function settings($force = false) {
		if (self::$settingsCache !== null && !$force) return self::$settingsCache;
		$saved = function_exists('setting_get') ? setting_get('laity_verify') : null;
		$settings = self::defaults();
		if (is_array($saved)) {
			foreach ($saved as $k => $v) $settings[$k] = $v;
		}
		if (!in_array($settings['fee_type'], array('credits', 'golds', 'rmbs'), true)) {
			$settings['fee_type'] = 'golds';
		}
		foreach (array('min_register_days', 'min_posts', 'min_credits', 'fee',
			'reject_cooldown_days', 'valid_days', 'expire_notify_days') as $k) {
			$settings[$k] = max(0, intval($settings[$k]));
		}
		$settings['proof_max_mb'] = max(1, min(20, intval($settings['proof_max_mb'])));
		$settings['discover_icon'] = self::normalizeIcon(isset($settings['discover_icon']) ? $settings['discover_icon'] : '');
		self::$settingsCache = $settings;
		return $settings;
	}

	public static function saveSettings($settings) {
		$merged = array_merge(self::settings(true), $settings);
		setting_set('laity_verify', $merged);
		self::$settingsCache = $merged;
		return $merged;
	}

	/** 可选图标：均为核心 view/vendor/tabler-icons 子集内真实存在的官方图标。 */
	public static function iconOptions() {
		return array(
			'ti-rosette-discount-check' => '认证花章',
			'ti-rosette-discount-check-filled' => '认证花章（实心）',
			'ti-circle-check' => '对勾圆',
			'ti-circle-check-filled' => '对勾圆（实心）',
			'ti-shield-check' => '盾牌对勾',
			'ti-user-check' => '用户对勾',
			'ti-award' => '奖章',
			'ti-medal' => '勋章',
			'ti-crown' => '皇冠',
			'ti-star' => '星星',
			'ti-sparkles' => '闪光',
			'ti-briefcase' => '公文包',
			'ti-certificate' => '证书',
			'ti-heart' => '爱心',
			'ti-bolt' => '闪电',
			'ti-flag' => '旗帜',
		);
	}

	public static function normalizeIcon($icon) {
		$icon = strtolower(trim(strval($icon)));
		$icon = preg_replace('/^ti\s+/', '', $icon);
		if ($icon !== '' && strpos($icon, 'ti-') !== 0) $icon = 'ti-' . $icon;
		return isset(self::iconOptions()[$icon]) ? $icon : 'ti-rosette-discount-check';
	}

	/** 徽章颜色白名单（hex），后台下拉/色板选择，防任意 CSS 注入。 */
	public static function colorOptions() {
		return array(
			'#1d9bf0' => '天蓝', '#f59e0b' => '金黄', '#e03131' => '红色',
			'#2f9e44' => '绿色', '#7048e8' => '紫色', '#e64980' => '粉色',
			'#f76707' => '橙色', '#0ca678' => '青绿', '#495057' => '深灰',
			'#1971c2' => '深蓝',
		);
	}

	public static function normalizeColor($color) {
		$color = strtolower(trim(strval($color)));
		return isset(self::colorOptions()[$color]) ? $color : '#1d9bf0';
	}

	public static function table($name) {
		global $db;
		return $db->tablepre . $name;
	}

	public static function feeLabel() {
		global $conf;
		$type = self::settings()['fee_type'];
		if ($type === 'golds') return !empty($conf['golds_name']) ? $conf['golds_name'] : '金币';
		if ($type === 'rmbs') return !empty($conf['rmbs_name']) ? $conf['rmbs_name'] : 'RMB';
		return !empty($conf['credits_name']) ? $conf['credits_name'] : '积分';
	}

	public static function balance($uid) {
		$user = user_read(intval($uid));
		if (empty($user)) return 0;
		$type = self::settings()['fee_type'];
		return isset($user[$type]) ? intval($user[$type]) : 0;
	}

	// ---------- 认证类型 ----------

	public static function defaultTypes() {
		return array(
			array('name' => '个人认证', 'icon' => 'ti-rosette-discount-check', 'color' => '#1d9bf0', 'open_apply' => 1, 'sort' => 1),
			array('name' => '创作者', 'icon' => 'ti-sparkles', 'color' => '#7048e8', 'open_apply' => 1, 'sort' => 2),
			array('name' => '商家认证', 'icon' => 'ti-briefcase', 'color' => '#f76707', 'open_apply' => 1, 'sort' => 3),
			array('name' => '官方认证', 'icon' => 'ti-crown', 'color' => '#f59e0b', 'open_apply' => 0, 'sort' => 4),
		);
	}

	public static function ensureTypes() {
		try {
			$count = intval(db_count('laity_verify_types'));
			if ($count > 0) return;
			$now = time();
			foreach (self::defaultTypes() as $t) {
				db_insert('laity_verify_types', array(
					'name' => $t['name'], 'icon' => $t['icon'], 'color' => $t['color'],
					'open_apply' => $t['open_apply'], 'sort' => $t['sort'],
					'create_date' => $now, 'update_date' => $now,
				));
			}
		} catch (Throwable $e) {
			error_log('[laity_verify] ensureTypes failed: ' . $e->getMessage());
		}
	}

	public static function types($force = false) {
		if (self::$typesCache !== null && !$force) return self::$typesCache;
		self::ensureTypes();
		$list = array();
		try {
			$rows = db_sql_find_prepared(
				'SELECT * FROM ' . self::table('laity_verify_types') . ' ORDER BY sort ASC, id ASC', array());
			foreach ((array)$rows as $row) $list[intval($row['id'])] = $row;
		} catch (Throwable $e) {
			$list = array();
		}
		self::$typesCache = $list;
		return $list;
	}

	public static function typeById($typeId) {
		$types = self::types();
		return isset($types[intval($typeId)]) ? $types[intval($typeId)] : null;
	}

	public static function saveType($typeId, $name, $icon, $color, $openApply, $sort, $actorUid) {
		$name = trim(strval($name));
		if ($name === '' || mb_strlen($name) > 20) {
			return array('ok' => false, 'message' => '类型名称不能为空且不超过 20 个字');
		}
		$data = array(
			'name' => $name,
			'icon' => self::normalizeIcon($icon),
			'color' => self::normalizeColor($color),
			'open_apply' => $openApply ? 1 : 0,
			'sort' => max(0, min(999, intval($sort))),
			'update_date' => time(),
		);
		if (intval($typeId) > 0) {
			if (!self::typeById($typeId)) return array('ok' => false, 'message' => '认证类型不存在');
			db_update('laity_verify_types', array('id' => intval($typeId)), $data);
			self::types(true);
			self::$displayCache = array();
			self::log(0, $actorUid, 'admin_type_save', intval($typeId), 0, 'name=' . $name);
			return array('ok' => true, 'message' => '认证类型已保存');
		}
		$data['create_date'] = time();
		$id = db_insert('laity_verify_types', $data);
		if (!$id) return array('ok' => false, 'message' => '创建认证类型失败，请重试');
		self::types(true);
		self::log(0, $actorUid, 'admin_type_create', intval($id), 0, 'name=' . $name);
		return array('ok' => true, 'message' => '认证类型已创建');
	}

	public static function deleteType($typeId, $actorUid) {
		$typeId = intval($typeId);
		$type = self::typeById($typeId);
		if (!$type) return array('ok' => false, 'message' => '认证类型不存在');
		$inUse = intval(db_count('laity_verify_users', array('type_id' => $typeId, 'status' => self::CERT_ACTIVE)));
		$pending = intval(db_count('laity_verify_applications', array('type_id' => $typeId, 'status' => self::APP_PENDING)));
		if ($inUse > 0 || $pending > 0) {
			return array('ok' => false, 'message' => '该类型还有 ' . $inUse . ' 位已认证用户、' . $pending . ' 份待审申请，不能删除；可先关闭开放申请');
		}
		db_delete('laity_verify_types', array('id' => $typeId));
		self::types(true);
		self::log(0, $actorUid, 'admin_type_delete', $typeId, 0, 'name=' . $type['name']);
		return array('ok' => true, 'message' => '认证类型已删除');
	}

	// ---------- 认证状态 ----------

	public static function certLabel($status) {
		$map = array(0 => '未认证', 1 => '已认证', 2 => '已撤销', 3 => '已过期', 4 => '已注销');
		return isset($map[intval($status)]) ? $map[intval($status)] : '未知';
	}
	public static function appLabel($status) {
		$map = array(0 => '待审核', 1 => '已通过', 2 => '已驳回', 3 => '已撤回');
		return isset($map[intval($status)]) ? $map[intval($status)] : '未知';
	}
	public static function kindLabel($kind) {
		$map = array('apply' => '首次申请', 'modify' => '修改称号', 'renew' => '续期申请', 'grant' => '管理员发放');
		return isset($map[$kind]) ? $map[$kind] : '申请';
	}

	/** 取用户认证行；已过期懒失效并通知一次。 */
	public static function certOf($uid, $lazyExpire = true) {
		$uid = intval($uid);
		if ($uid <= 0) return null;
		try {
			$row = db_find_one('laity_verify_users', array('uid' => $uid));
		} catch (Throwable $e) {
			return null;
		}
		if (!$row) return null;
		if ($lazyExpire && intval($row['status']) === self::CERT_ACTIVE
			&& intval($row['expire_date']) > 0 && intval($row['expire_date']) < time()) {
			$claimed = db_update('laity_verify_users',
				array('uid' => $uid, 'status' => self::CERT_ACTIVE),
				array('status' => self::CERT_EXPIRED, 'update_date' => time()));
			if ($claimed) {
				$row['status'] = self::CERT_EXPIRED;
				unset(self::$displayCache[$uid]);
				self::log($uid, 0, 'cert_expired', 0, 0, 'title=' . $row['title']);
				self::notify($uid, '身份认证已过期',
					'你的身份认证「' . $row['title'] . '」已到期失效，可在身份认证页申请续期。');
			}
		}
		return $row;
	}

	public static function isVerified($uid) {
		$cert = self::certOf($uid);
		return $cert && intval($cert['status']) === self::CERT_ACTIVE;
	}

	public static function pendingApplication($uid) {
		try {
			return db_find_one('laity_verify_applications',
				array('uid' => intval($uid), 'status' => self::APP_PENDING),
				array('id' => -1));
		} catch (Throwable $e) {
			return null;
		}
	}

	public static function myApplications($uid, $limit = 20) {
		try {
			$rows = db_sql_find_prepared(
				'SELECT * FROM ' . self::table('laity_verify_applications')
				. ' WHERE uid=? ORDER BY id DESC LIMIT ' . max(1, min(50, intval($limit))),
				array(intval($uid)));
			return is_array($rows) ? $rows : array();
		} catch (Throwable $e) {
			return array();
		}
	}

	/** 申请资格检查，返回 ok/message/user。 */
	public static function eligibility($uid) {
		$s = self::settings();
		if (empty($s['enabled'])) return array('ok' => false, 'message' => '身份认证已关闭');
		$user = user_read(intval($uid));
		if (empty($user)) return array('ok' => false, 'message' => '请先登录');
		if (!empty($user['ban_type']) && intval($user['ban_type']) >= 2) {
			return array('ok' => false, 'message' => '账号状态异常，无法申请认证');
		}
		if (intval($s['min_register_days']) > 0) {
			$days = floor((time() - intval($user['create_date'])) / 86400);
			if ($days < intval($s['min_register_days'])) {
				return array('ok' => false, 'message' => '注册满 ' . intval($s['min_register_days']) . ' 天后可申请认证（已注册 ' . $days . ' 天）');
			}
		}
		if (intval($s['min_posts']) > 0) {
			$posts = intval(isset($user['threads']) ? $user['threads'] : 0)
				+ intval(isset($user['posts']) ? $user['posts'] : 0);
			if ($posts < intval($s['min_posts'])) {
				return array('ok' => false, 'message' => '发帖+回帖达到 ' . intval($s['min_posts']) . ' 后可申请认证（当前 ' . $posts . '）');
			}
		}
		if (intval($s['min_credits']) > 0 && intval(isset($user['credits']) ? $user['credits'] : 0) < intval($s['min_credits'])) {
			return array('ok' => false, 'message' => '积分达到 ' . intval($s['min_credits']) . ' 后可申请认证（当前 ' . intval($user['credits']) . '）');
		}
		return array('ok' => true, 'user' => $user);
	}

	// ---------- 证明图片 ----------

	public static function proofDir() {
		global $conf;
		$base = !empty($conf['upload_path']) ? $conf['upload_path'] : './upload/';
		return rtrim($base, '/') . '/laity_verify/';
	}

	/**
	 * 保存上传的证明图片（$_FILES['proof'] 多文件），随机文件名，
	 * 校验扩展名 + getimagesize 真实图片 + 大小。返回 ok/message/files(文件名数组)。
	 */
	public static function saveProofUploads($files) {
		$s = self::settings();
		$maxBytes = intval($s['proof_max_mb']) * 1024 * 1024;
		$allowed = array('jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
			'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp');
		$list = array();
		if (empty($files) || !isset($files['name'])) return array('ok' => true, 'files' => array());
		$names = is_array($files['name']) ? $files['name'] : array($files['name']);
		$tmps = is_array($files['tmp_name']) ? $files['tmp_name'] : array($files['tmp_name']);
		$errors = is_array($files['error']) ? $files['error'] : array($files['error']);
		$sizes = is_array($files['size']) ? $files['size'] : array($files['size']);
		$count = 0;
		foreach ($names as $i => $name) {
			if (!isset($errors[$i]) || intval($errors[$i]) === UPLOAD_ERR_NO_FILE) continue;
			if (intval($errors[$i]) !== UPLOAD_ERR_OK) {
				return array('ok' => false, 'message' => '证明图片上传失败，请重试');
			}
			$count++;
			if ($count > 3) return array('ok' => false, 'message' => '证明图片最多上传 3 张');
			$ext = strtolower(pathinfo(strval($name), PATHINFO_EXTENSION));
			if (!isset($allowed[$ext])) {
				return array('ok' => false, 'message' => '证明图片只支持 jpg/png/gif/webp 格式');
			}
			if (intval($sizes[$i]) > $maxBytes) {
				return array('ok' => false, 'message' => '单张证明图片不能超过 ' . intval($s['proof_max_mb']) . 'MB');
			}
			$info = @getimagesize($tmps[$i]);
			if (!$info || !isset($info['mime']) || $info['mime'] !== $allowed[$ext]) {
				return array('ok' => false, 'message' => '证明图片文件不合法，请上传真实图片');
			}
			$dir = self::proofDir();
			if (!is_dir($dir) && !@mkdir($dir, 0777, true)) {
				return array('ok' => false, 'message' => '服务器无法保存证明图片，请联系管理员检查 upload 目录权限');
			}
			$filename = date('Ymd') . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
			if (!@move_uploaded_file($tmps[$i], $dir . $filename)) {
				return array('ok' => false, 'message' => '证明图片保存失败，请重试');
			}
			$list[] = $filename;
		}
		return array('ok' => true, 'files' => $list);
	}

	public static function deleteProofFiles($filesJson) {
		$files = is_array($filesJson) ? $filesJson : json_decode(strval($filesJson), true);
		if (!is_array($files)) return;
		foreach ($files as $f) {
			$f = basename(strval($f));
			if ($f !== '' && is_file(self::proofDir() . $f)) @unlink(self::proofDir() . $f);
		}
	}

	/** 证明图鉴权输出：仅申请人本人或管理员。$index 为第几张。 */
	public static function outputProof($appId, $index, $viewerUid, $viewerGid) {
		$app = null;
		try {
			$app = db_find_one('laity_verify_applications', array('id' => intval($appId)));
		} catch (Throwable $e) {
			$app = null;
		}
		if (!$app) message(-1, '申请记录不存在');
		$isAdmin = intval($viewerGid) === 1 || intval($viewerGid) === 2;
		if (!$isAdmin && intval($app['uid']) !== intval($viewerUid)) {
			message(-1, '无权查看该证明材料');
		}
		$files = json_decode(strval($app['proof_files']), true);
		if (!is_array($files) || !isset($files[intval($index)])) message(-1, '证明图片不存在');
		$filename = basename(strval($files[intval($index)]));
		$path = self::proofDir() . $filename;
		if (!is_file($path)) message(-1, '证明图片文件已丢失');
		$ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
		$mimes = array('jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
			'gif' => 'image/gif', 'webp' => 'image/webp');
		header('Content-Type: ' . (isset($mimes[$ext]) ? $mimes[$ext] : 'application/octet-stream'));
		header('Content-Length: ' . filesize($path));
		header('Cache-Control: private, no-store');
		header('X-Content-Type-Options: nosniff');
		readfile($path);
		exit;
	}

	// ---------- 申请 ----------

	private static function creditsSub($uid, $amount, $reason) {
		global $db, $conf;
		if (!class_exists('CreditsService', false)) include_once APP_PATH . 'lib/CreditsService.php';
		$service = new CreditsService($db, $conf);
		return $service->sub(intval($uid), self::settings()['fee_type'], intval($amount), $reason, -1, true);
	}
	private static function creditsAdd($uid, $amount, $reason) {
		global $db, $conf;
		if (!class_exists('CreditsService', false)) include_once APP_PATH . 'lib/CreditsService.php';
		$service = new CreditsService($db, $conf);
		return $service->add(intval($uid), self::settings()['fee_type'], intval($amount), $reason, -1, true);
	}

	/**
	 * 提交申请。$kind: apply/modify/renew；$proofFiles 为已保存文件名数组。
	 * 费用先扣后落库，落库失败自动退款。
	 */
	public static function apply($uid, $kind, $typeId, $title, $intro, $proofNote, $proofLink, $proofFiles) {
		$uid = intval($uid);
		$s = self::settings();
		$elig = self::eligibility($uid);
		if (empty($elig['ok'])) return $elig;
		if (!in_array($kind, array('apply', 'modify', 'renew'), true)) $kind = 'apply';
		$cert = self::certOf($uid);
		$isActive = $cert && intval($cert['status']) === self::CERT_ACTIVE;
		if ($kind === 'apply' && $isActive) {
			return array('ok' => false, 'message' => '你已通过身份认证，如需改称号请使用「修改称号」，到期可「续期」');
		}
		if (($kind === 'modify' || $kind === 'renew') && !$cert) {
			return array('ok' => false, 'message' => '你还没有身份认证，请先提交首次申请');
		}
		if ($kind === 'modify' && !$isActive) {
			return array('ok' => false, 'message' => '当前认证未生效，不能修改称号');
		}
		if (self::pendingApplication($uid)) {
			return array('ok' => false, 'message' => '你已有一份申请待审核，请等待审核结果');
		}
		// 驳回冷却
		if (intval($s['reject_cooldown_days']) > 0) {
			$last = null;
			try {
				$last = db_find_one('laity_verify_applications',
					array('uid' => $uid, 'status' => self::APP_REJECTED), array('review_date' => -1));
			} catch (Throwable $e) { $last = null; }
			if ($last && intval($last['review_date']) > 0) {
				$until = intval($last['review_date']) + intval($s['reject_cooldown_days']) * 86400;
				if ($until > time()) {
					return array('ok' => false, 'message' => '上次申请被驳回，冷却至 '
						. date('Y-m-d H:i', $until) . ' 后可再次申请');
				}
			}
		}
		$type = self::typeById($typeId);
		if ($kind === 'renew' && $cert) {
			// 续期沿用原类型/称号/简介（表单未填时）
			if (!$type) $type = self::typeById($cert['type_id']);
			if (trim(strval($title)) === '') $title = $cert['title'];
			if (trim(strval($intro)) === '') $intro = $cert['intro'];
		}
		if (!$type) return array('ok' => false, 'message' => '请选择认证类型');
		if ($kind === 'apply' && empty($type['open_apply'])) {
			return array('ok' => false, 'message' => '「' . $type['name'] . '」暂不开放申请');
		}
		$title = trim(strval($title));
		$intro = trim(strval($intro));
		$proofNote = trim(strval($proofNote));
		$proofLink = trim(strval($proofLink));
		if ($title === '' || mb_strlen($title) > 30) {
			return array('ok' => false, 'message' => '认证称号不能为空且不超过 30 个字');
		}
		if (mb_strlen($intro) > 200) return array('ok' => false, 'message' => '认证简介不超过 200 个字');
		if (mb_strlen($proofNote) > 1000) return array('ok' => false, 'message' => '证明说明不超过 1000 个字');
		if ($proofLink !== '' && !preg_match('#^https?://#i', $proofLink)) {
			return array('ok' => false, 'message' => '证明链接须以 http:// 或 https:// 开头');
		}
		if (mb_strlen($proofLink) > 500) return array('ok' => false, 'message' => '证明链接过长');
		if (!empty($s['proof_required']) && $kind !== 'renew'
			&& empty($proofFiles) && $proofLink === '') {
			return array('ok' => false, 'message' => '请上传证明图片或填写证明链接');
		}
		$fee = intval($s['fee']);
		$feeStatus = 0;
		if ($fee > 0) {
			$balance = self::balance($uid);
			if ($balance < $fee) {
				return array('ok' => false, 'message' => self::feeLabel() . '不足，申请失败：需 '
					. $fee . ' ' . self::feeLabel() . '，当前余额 ' . $balance);
			}
			$r = self::creditsSub($uid, $fee, '身份认证申请费用');
			if (empty($r['ok'])) {
				return array('ok' => false, 'message' => '扣费失败：' . (isset($r['message']) ? $r['message'] : '请重试'));
			}
			$feeStatus = 1;
		}
		$now = time();
		$id = db_insert('laity_verify_applications', array(
			'uid' => $uid, 'type_id' => intval($type['id']), 'kind' => $kind,
			'title' => $title, 'intro' => $intro,
			'proof_note' => $proofNote, 'proof_link' => $proofLink,
			'proof_files' => xn_json_encode(is_array($proofFiles) ? array_values($proofFiles) : array()),
			'status' => self::APP_PENDING,
			'fee' => $fee, 'fee_type' => $s['fee_type'], 'fee_status' => $feeStatus,
			'reject_reason' => '', 'reviewer_uid' => 0, 'review_date' => 0,
			'create_date' => $now, 'update_date' => $now,
		));
		if (!$id) {
			if ($fee > 0 && $feeStatus === 1) {
				self::creditsAdd($uid, $fee, '身份认证申请失败退款');
			}
			return array('ok' => false, 'message' => '申请提交失败，费用已退回，请重试');
		}
		self::log($uid, $uid, 'apply_submit', intval($id), $fee,
			'kind=' . $kind . ' type=' . $type['name'] . ' title=' . $title);
		return array('ok' => true, 'message' => '申请已提交，等待管理员审核'
			. ($fee > 0 ? '（已扣除 ' . $fee . ' ' . self::feeLabel() . '）' : ''));
	}

	public static function withdrawApplication($uid) {
		$uid = intval($uid);
		$app = self::pendingApplication($uid);
		if (!$app) return array('ok' => false, 'message' => '没有待审核的申请');
		$claimed = db_update('laity_verify_applications',
			array('id' => intval($app['id']), 'status' => self::APP_PENDING),
			array('status' => self::APP_WITHDRAWN, 'update_date' => time()));
		if (!$claimed) return array('ok' => false, 'message' => '申请状态已变化，请刷新查看');
		$refundMsg = self::maybeRefund($app, '身份认证申请撤回退款', true);
		self::log($uid, $uid, 'apply_withdraw', intval($app['id']), intval($app['fee']), '');
		return array('ok' => true, 'message' => '申请已撤回' . $refundMsg);
	}

	/** 退费（CAS 防重复）。$force=true 时不受 refund_on_reject 设置影响（撤回）。 */
	private static function maybeRefund($app, $reason, $force = false) {
		$s = self::settings();
		if (intval($app['fee']) <= 0 || intval($app['fee_status']) !== 1) return '';
		if (!$force && empty($s['refund_on_reject'])) return '';
		$claimed = db_update('laity_verify_applications',
			array('id' => intval($app['id']), 'fee_status' => 1),
			array('fee_status' => 3, 'update_date' => time()));
		if (!$claimed) return '';
		$r = self::creditsAdd(intval($app['uid']), intval($app['fee']), $reason);
		if (!empty($r['ok'])) {
			db_update('laity_verify_applications', array('id' => intval($app['id'])),
				array('fee_status' => 2, 'update_date' => time()));
			self::log(intval($app['uid']), 0, 'fee_refund', intval($app['id']), intval($app['fee']), '');
			return '，已退回 ' . intval($app['fee']) . ' ' . self::feeLabel();
		}
		db_update('laity_verify_applications', array('id' => intval($app['id'])),
			array('fee_status' => 1, 'update_date' => time()));
		self::log(intval($app['uid']), 0, 'fee_refund_failed', intval($app['id']), intval($app['fee']),
			isset($r['message']) ? strval($r['message']) : '');
		return '，退费失败已记录，管理员可重试';
	}

	/** 佩戴列就绪检查：升级漏跑时运行时补列，补不上返回 false 降级为默认佩戴。
	 *  wear_badge 为旧总开关；v1.1.4 拆 wear_avatar（头像角标）/ wear_name（主页与帖子标识），
	 *  新列可空：NULL 表示继承旧 wear_badge，即旧用户两开关初始值=原佩戴状态，用户切换后写显式 0/1。 */
	public static function wearColumnReady($column = 'wear_badge') {
		if (!in_array($column, array('wear_badge', 'wear_avatar', 'wear_name'), true)) return false;
		if (isset(self::$wearColumnReady[$column])) return self::$wearColumnReady[$column];
		if (!is_array(self::$wearColumnReady)) self::$wearColumnReady = array();
		self::$wearColumnReady[$column] = false;
		$ddl = $column === 'wear_badge'
			? "ADD COLUMN `wear_badge` tinyint(1) unsigned NOT NULL DEFAULT '1'"
			: "ADD COLUMN `" . $column . "` tinyint(1) unsigned DEFAULT NULL";
		try {
			if (function_exists('db_check_column_exists')
				&& db_check_column_exists('laity_verify_users', $column)) {
				self::$wearColumnReady[$column] = true;
			} else {
				db_exec('ALTER TABLE `' . self::table('laity_verify_users') . '` ' . $ddl);
				self::$wearColumnReady[$column] = true;
			}
		} catch (Throwable $e) {
			try {
				self::$wearColumnReady[$column] = function_exists('db_check_column_exists')
					&& db_check_column_exists('laity_verify_users', $column);
			} catch (Throwable $e2) { self::$wearColumnReady[$column] = false; }
		}
		return self::$wearColumnReady[$column];
	}

	/** 旧总开关是否佩戴：无列/无记录按默认佩戴处理（新列 NULL 时的继承值）。 */
	public static function isWearing($cert) {
		return !$cert || !isset($cert['wear_badge']) || intval($cert['wear_badge']) === 1;
	}

	/** 头像角标是否佩戴：显式值优先，NULL/无列继承旧总开关。 */
	public static function isWearingAvatar($cert) {
		if ($cert && isset($cert['wear_avatar']) && $cert['wear_avatar'] !== null) {
			return intval($cert['wear_avatar']) === 1;
		}
		return self::isWearing($cert);
	}

	/** 主页与帖子标识是否佩戴：显式值优先，NULL/无列继承旧总开关。 */
	public static function isWearingName($cert) {
		if ($cert && isset($cert['wear_name']) && $cert['wear_name'] !== null) {
			return intval($cert['wear_name']) === 1;
		}
		return self::isWearing($cert);
	}

	/** 用户自主佩戴/取消：$target=avatar 只管头像角标，name 只管主页与帖子标识，互不影响。
	 *  认证本身与有效期、已认证用户列表均不受影响。 */
	public static function setWear($uid, $wear, $target = 'avatar') {
		$uid = intval($uid);
		$wear = $wear ? 1 : 0;
		$target = $target === 'name' ? 'name' : 'avatar';
		$column = $target === 'name' ? 'wear_name' : 'wear_avatar';
		$label = $target === 'name' ? '主页与帖子认证标识' : '头像认证角标';
		$cert = self::certOf($uid);
		if (!$cert || intval($cert['status']) !== self::CERT_ACTIVE) {
			return array('ok' => false, 'message' => '当前没有生效中的认证，不能调整佩戴状态');
		}
		// certOf 是 SELECT *：行里已有该列键即证明列存在，免查 INFORMATION_SCHEMA 系统表
		if (!array_key_exists($column, $cert) && !self::wearColumnReady($column)) {
			return array('ok' => false, 'message' => '佩戴状态保存失败，请联系管理员检查数据库后重试');
		}
		$current = $target === 'name' ? self::isWearingName($cert) : self::isWearingAvatar($cert);
		if ($current === ($wear === 1)
			&& array_key_exists($column, $cert) && $cert[$column] !== null) {
			return array('ok' => true, 'wear' => $wear, 'target' => $target, 'message' => $wear
				? '已佩戴' . $label : '已取消佩戴' . $label . '（认证保留，可随时重新佩戴）');
		}
		try {
			db_update('laity_verify_users', array('uid' => $uid),
				array($column => $wear, 'update_date' => time()));
		} catch (Throwable $e) {
			return array('ok' => false, 'message' => '佩戴状态保存失败，请重试');
		}
		unset(self::$displayCache[$uid]);
		self::log($uid, $uid, 'wear_' . $target . ($wear ? '_on' : '_off'), 0, 0, 'title=' . $cert['title']);
		return array('ok' => true, 'wear' => $wear, 'target' => $target, 'message' => $wear
			? '已佩戴' . $label : '已取消佩戴' . $label . '（认证保留，可随时重新佩戴）');
	}

	public static function cancelCert($uid) {
		$uid = intval($uid);
		$cert = self::certOf($uid);
		if (!$cert || intval($cert['status']) !== self::CERT_ACTIVE) {
			return array('ok' => false, 'message' => '当前没有生效中的认证');
		}
		db_update('laity_verify_users', array('uid' => $uid),
			array('status' => self::CERT_CANCELLED, 'update_date' => time()));
		unset(self::$displayCache[$uid]);
		self::log($uid, $uid, 'cert_cancel', 0, 0, 'title=' . $cert['title']);
		return array('ok' => true, 'message' => '认证已注销，徽章将不再显示');
	}

	// ---------- 徽章展示 ----------

	/** 批量预取认证展示数据（防 N+1），过期懒失效。 */
	public static function prefetchDisplay($uids) {
		$want = array();
		foreach ((array)$uids as $u) {
			$u = intval($u);
			if ($u > 0 && !isset(self::$displayCache[$u])) $want[$u] = $u;
		}
		if (empty($want)) return;
		foreach ($want as $u) self::$displayCache[$u] = null;
		try {
			$in = implode(',', array_map('intval', array_values($want)));
			$rows = db_sql_find_prepared(
				'SELECT * FROM ' . self::table('laity_verify_users')
				. ' WHERE uid IN (' . $in . ') AND status=?',
				array(self::CERT_ACTIVE));
			$now = time();
			foreach ((array)$rows as $row) {
				$uid = intval($row['uid']);
				if (intval($row['expire_date']) > 0 && intval($row['expire_date']) < $now) {
					$claimed = db_update('laity_verify_users',
						array('uid' => $uid, 'status' => self::CERT_ACTIVE),
						array('status' => self::CERT_EXPIRED, 'update_date' => $now));
					if ($claimed) {
						self::log($uid, 0, 'cert_expired', 0, 0, 'title=' . $row['title']);
						self::notify($uid, '身份认证已过期',
							'你的身份认证「' . $row['title'] . '」已到期失效，可在身份认证页申请续期。');
					}
					continue;
				}
				$type = self::typeById($row['type_id']);
				self::$displayCache[$uid] = array(
					'uid' => $uid,
					'type_id' => intval($row['type_id']),
					'type_name' => $type ? $type['name'] : '身份认证',
					'icon' => $type ? self::normalizeIcon($type['icon']) : 'ti-rosette-discount-check',
					'color' => $type ? self::normalizeColor($type['color']) : '#1d9bf0',
					'title' => strval($row['title']),
					'intro' => strval($row['intro']),
					'expire_date' => intval($row['expire_date']),
					'wear_avatar' => self::isWearingAvatar($row) ? 1 : 0,
					'wear_name' => self::isWearingName($row) ? 1 : 0,
				);
			}
		} catch (Throwable $e) {
			// 表未建等异常时静默不显示，不拖垮页面
		}
	}

	public static function displayOf($uid) {
		$uid = intval($uid);
		if ($uid <= 0) return null;
		if (!isset(self::$displayCache[$uid])) self::prefetchDisplay(array($uid));
		return self::$displayCache[$uid];
	}

	/** 用户名后认证标签：图标 +（称号）。点击进认证目录，悬停显示类型+称号。 */
	public static function displayHtml($uid, $profile = false) {
		try {
			$s = self::settings();
			if (empty($s['enabled']) || empty($s['badge_username'])) return '';
			$d = self::displayOf($uid);
			if (!$d || empty($d['wear_name'])) return '';
			$tip = $d['type_name'] . '：' . $d['title'];
			$html = '<a class="laity-verify-tag' . ($profile ? ' laity-verify-tag--profile' : '') . '" data-lv-uid="' . intval($uid) . '" href="' . esc_attr(url('laity_verify', array('tab' => 'directory'))) . '"'
				. ' title="' . esc_attr($tip) . '" aria-label="' . esc_attr($tip) . '"'
				. ' style="--lv-color:' . esc_attr($d['color']) . '">'
				. '<i class="ti ' . esc_attr($d['icon']) . '"></i>';
			if (!$profile && !empty($s['show_title'])) { // v1.1.5 个人主页只展示标识图标，不显示认证名称（称号仅悬停 title）
				$html .= '<span class="laity-verify-tag-title">' . esc_html($d['title']) . '</span>';
			}
			$html .= '</a>';
			return $html;
		} catch (Throwable $e) {
			return '';
		}
	}

	/** 紧凑展示（帖子页内）：只显示小认证图标，无类型/称号文字，悬停 title 显示称号。紧跟用户名后面（JS 防御式调整顺序）；帖子列表名字后同样展示（v1.1.5）。 */
	public static function displayIconHtml($uid) {
		try {
			$s = self::settings();
			if (empty($s['enabled']) || empty($s['badge_username'])) return '';
			$d = self::displayOf($uid);
			if (!$d || empty($d['wear_name'])) return '';
			$tip = $d['title'] !== '' ? $d['title'] : '已认证';
			return '<a class="laity-verify-icon" data-lv-uid="' . intval($uid) . '" href="' . esc_attr(url('laity_verify', array('tab' => 'directory'))) . '"'
				. ' title="' . esc_attr($tip) . '" aria-label="' . esc_attr($tip) . '"'
				. ' style="--lv-color:' . esc_attr($d['color']) . '">'
				. '<i class="ti ' . esc_attr($d['icon']) . '"></i></a>';
		} catch (Throwable $e) {
			return '';
		}
	}

	/** 头像右下角小徽章（avatar_component_badges hook 调用）。 */
	public static function avatarBadgeHtml($uid) {
		try {
			$s = self::settings();
			if (empty($s['enabled']) || empty($s['badge_avatar'])) return '';
			$d = self::displayOf($uid);
			if (!$d || empty($d['wear_avatar'])) return '';
			$tip = $d['type_name'] . '：' . $d['title'];
			return '<span class="avatar-badge avatar-badge-bottom-right laity-verify-avatar-badge" data-lv-uid="' . intval($uid) . '"'
				. ' title="' . esc_attr($tip) . '" style="--lv-color:' . esc_attr($d['color']) . '">'
				. '<i class="ti ' . esc_attr($d['icon']) . '"></i></span>';
		} catch (Throwable $e) {
			return '';
		}
	}

	// ---------- 已认证用户目录（佩戴与否不影响入列） ----------

	public static function directory($keyword, $typeId, $page, $pageSize) {
		$page = max(1, intval($page));
		$pageSize = max(1, min(60, intval($pageSize)));
		$where = array('v.status=?');
		$params = array(self::CERT_ACTIVE);
		$keyword = trim(strval($keyword));
		if ($keyword !== '') {
			$like = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $keyword) . '%';
			$where[] = '(u.username LIKE ? OR u.nickname LIKE ? OR v.title LIKE ? OR v.intro LIKE ?)';
			$params[] = $like; $params[] = $like; $params[] = $like; $params[] = $like;
		}
		if (intval($typeId) > 0) {
			$where[] = 'v.type_id=?';
			$params[] = intval($typeId);
		}
		$where[] = '(v.expire_date=0 OR v.expire_date>=?)';
		$params[] = time();
		$cond = implode(' AND ', $where);
		$from = ' FROM ' . self::table('laity_verify_users') . ' v'
			. ' LEFT JOIN ' . self::table('user') . ' u ON u.uid=v.uid WHERE ' . $cond;
		$total = 0;
		$list = array();
		try {
			$row = db_sql_find_one_prepared('SELECT COUNT(*) AS c' . $from, $params);
			$total = $row ? intval($row['c']) : 0;
			$offset = ($page - 1) * $pageSize;
			$list = db_sql_find_prepared(
				'SELECT v.*, u.username, u.nickname, u.gid, u.avatar' . $from
				. ' ORDER BY v.granted_date DESC, v.uid ASC LIMIT ' . $offset . ',' . $pageSize,
				$params);
			if (!is_array($list)) $list = array();
		} catch (Throwable $e) {
			$list = array();
		}
		foreach ($list as &$r) {
			$type = self::typeById($r['type_id']);
			$r['type_name'] = $type ? $type['name'] : '身份认证';
			$r['type_icon'] = $type ? self::normalizeIcon($type['icon']) : 'ti-rosette-discount-check';
			$r['type_color'] = $type ? self::normalizeColor($type['color']) : '#1d9bf0';
			$r['display_name'] = !empty($r['nickname']) ? $r['nickname'] : $r['username'];
		}
		unset($r);
		return array('list' => $list, 'total' => $total);
	}

	// ---------- 后台审核与管理 ----------

	private static function expireDateFrom($base) {
		$days = intval(self::settings()['valid_days']);
		if ($days <= 0) return 0;
		return max(time(), intval($base)) + $days * 86400;
	}

	/** 通过申请：写入/更新认证行。 */
	public static function approveApplication($appId, $actorUid) {
		$app = null;
		try {
			$app = db_find_one('laity_verify_applications', array('id' => intval($appId)));
		} catch (Throwable $e) { $app = null; }
		if (!$app) return array('ok' => false, 'message' => '申请记录不存在');
		if (intval($app['status']) !== self::APP_PENDING) {
			return array('ok' => false, 'message' => '该申请已处理（' . self::appLabel($app['status']) . '）');
		}
		$claimed = db_update('laity_verify_applications',
			array('id' => intval($app['id']), 'status' => self::APP_PENDING),
			array('status' => self::APP_APPROVED, 'reviewer_uid' => intval($actorUid),
				'review_date' => time(), 'update_date' => time()));
		if (!$claimed) return array('ok' => false, 'message' => '该申请刚被处理，请刷新');
		$uid = intval($app['uid']);
		$cert = self::certOf($uid, false);
		$now = time();
		if ($app['kind'] === 'renew' && $cert) {
			$expire = self::expireDateFrom($cert['expire_date']);
			db_update('laity_verify_users', array('uid' => $uid), array(
				'type_id' => intval($app['type_id']), 'title' => $app['title'],
				'intro' => $app['intro'], 'status' => self::CERT_ACTIVE,
				'expire_date' => $expire, 'expire_notified' => 0, 'update_date' => $now,
			));
		} elseif ($cert) {
			$expire = $app['kind'] === 'modify'
				? intval($cert['expire_date']) : self::expireDateFrom(0);
			$laity_upd = array(
				'type_id' => intval($app['type_id']), 'title' => $app['title'],
				'intro' => $app['intro'], 'status' => self::CERT_ACTIVE,
				'source' => $app['kind'], 'expire_date' => $expire,
				'expire_notified' => 0, 'granted_by' => intval($actorUid),
				'granted_date' => $now, 'update_date' => $now,
			);
			// 首次申请通过默认佩戴；修改称号保留用户佩戴选择
			if ($app['kind'] === 'apply') { if (self::wearColumnReady()) $laity_upd['wear_badge'] = 1; if (self::wearColumnReady('wear_avatar')) $laity_upd['wear_avatar'] = 1; if (self::wearColumnReady('wear_name')) $laity_upd['wear_name'] = 1; }
			db_update('laity_verify_users', array('uid' => $uid), $laity_upd);
		} else {
			$laity_ins = array(
				'uid' => $uid, 'type_id' => intval($app['type_id']),
				'title' => $app['title'], 'intro' => $app['intro'],
				'status' => self::CERT_ACTIVE, 'source' => $app['kind'],
				'expire_date' => self::expireDateFrom(0), 'expire_notified' => 0,
				'granted_by' => intval($actorUid), 'granted_date' => $now,
				'create_date' => $now, 'update_date' => $now,
			);
			if (self::wearColumnReady()) $laity_ins['wear_badge'] = 1; if (self::wearColumnReady('wear_avatar')) $laity_ins['wear_avatar'] = 1; if (self::wearColumnReady('wear_name')) $laity_ins['wear_name'] = 1; // 默认两处都佩戴
			db_insert('laity_verify_users', $laity_ins);
		}
		unset(self::$displayCache[$uid]);
		$type = self::typeById($app['type_id']);
		self::log($uid, $actorUid, 'apply_approve', intval($app['id']), 0,
			'kind=' . $app['kind'] . ' type=' . ($type ? $type['name'] : '') . ' title=' . $app['title']);
		self::notify($uid, '身份认证审核通过',
			'恭喜，你的' . self::kindLabel($app['kind']) . '已通过：'
			. ($type ? $type['name'] . '「' : '「') . $app['title'] . '」，认证徽章已生效。');
		return array('ok' => true, 'message' => '已通过，认证徽章已生效');
	}

	public static function rejectApplication($appId, $reason, $actorUid) {
		$app = null;
		try {
			$app = db_find_one('laity_verify_applications', array('id' => intval($appId)));
		} catch (Throwable $e) { $app = null; }
		if (!$app) return array('ok' => false, 'message' => '申请记录不存在');
		if (intval($app['status']) !== self::APP_PENDING) {
			return array('ok' => false, 'message' => '该申请已处理（' . self::appLabel($app['status']) . '）');
		}
		$reason = trim(strval($reason));
		if (mb_strlen($reason) > 500) $reason = mb_substr($reason, 0, 500);
		$claimed = db_update('laity_verify_applications',
			array('id' => intval($app['id']), 'status' => self::APP_PENDING),
			array('status' => self::APP_REJECTED, 'reject_reason' => $reason,
				'reviewer_uid' => intval($actorUid), 'review_date' => time(),
				'update_date' => time()));
		if (!$claimed) return array('ok' => false, 'message' => '该申请刚被处理，请刷新');
		$refundMsg = self::maybeRefund($app, '身份认证申请驳回退款');
		self::log(intval($app['uid']), $actorUid, 'apply_reject', intval($app['id']),
			intval($app['fee']), 'reason=' . $reason);
		self::notify(intval($app['uid']), '身份认证审核未通过',
			'你的' . self::kindLabel($app['kind']) . '未通过审核'
			. ($reason !== '' ? '，原因：' . $reason : '')
			. $refundMsg . '。冷却期后可重新申请。');
		return array('ok' => true, 'message' => '已驳回' . $refundMsg);
	}

	/** 管理员直接发放/覆盖认证。$validDays: -1 用后台默认，0 永久，>0 天数。 */
	public static function adminGrant($targetUid, $typeId, $title, $intro, $validDays, $actorUid) {
		$targetUid = intval($targetUid);
		$user = user_read($targetUid);
		if (empty($user)) return array('ok' => false, 'message' => '目标用户不存在（UID ' . $targetUid . '）');
		$type = self::typeById($typeId);
		if (!$type) return array('ok' => false, 'message' => '请选择认证类型');
		$title = trim(strval($title));
		$intro = trim(strval($intro));
		if ($title === '' || mb_strlen($title) > 30) {
			return array('ok' => false, 'message' => '认证称号不能为空且不超过 30 个字');
		}
		if (mb_strlen($intro) > 200) return array('ok' => false, 'message' => '认证简介不超过 200 个字');
		$validDays = intval($validDays);
		$expire = $validDays < 0 ? self::expireDateFrom(0)
			: ($validDays === 0 ? 0 : time() + $validDays * 86400);
		$now = time();
		$cert = self::certOf($targetUid, false);
		$laity_grant = array(
			'type_id' => intval($type['id']), 'title' => $title, 'intro' => $intro,
			'status' => self::CERT_ACTIVE, 'source' => 'grant',
			'expire_date' => $expire, 'expire_notified' => 0,
			'granted_by' => intval($actorUid), 'granted_date' => $now, 'update_date' => $now,
		);
		if (self::wearColumnReady()) $laity_grant['wear_badge'] = 1; if (self::wearColumnReady('wear_avatar')) $laity_grant['wear_avatar'] = 1; if (self::wearColumnReady('wear_name')) $laity_grant['wear_name'] = 1; // 管理员发放默认两处都佩戴
		if ($cert) {
			db_update('laity_verify_users', array('uid' => $targetUid), $laity_grant);
		} else {
			$laity_grant['uid'] = $targetUid;
			$laity_grant['create_date'] = $now;
			db_insert('laity_verify_users', $laity_grant);
		}
		unset(self::$displayCache[$targetUid]);
		self::log($targetUid, $actorUid, 'admin_grant', 0, 0,
			'type=' . $type['name'] . ' title=' . $title);
		self::notify($targetUid, '你已获得身份认证',
			'管理员已为你开通' . $type['name'] . '「' . $title . '」，认证徽章已生效。');
		return array('ok' => true, 'message' => '已为 UID ' . $targetUid . ' 发放认证「' . $title . '」');
	}

	public static function adminEditCert($targetUid, $typeId, $title, $intro, $actorUid) {
		$targetUid = intval($targetUid);
		$cert = self::certOf($targetUid, false);
		if (!$cert) return array('ok' => false, 'message' => '该用户没有认证记录');
		$type = self::typeById($typeId);
		if (!$type) return array('ok' => false, 'message' => '请选择认证类型');
		$title = trim(strval($title));
		$intro = trim(strval($intro));
		if ($title === '' || mb_strlen($title) > 30) {
			return array('ok' => false, 'message' => '认证称号不能为空且不超过 30 个字');
		}
		if (mb_strlen($intro) > 200) return array('ok' => false, 'message' => '认证简介不超过 200 个字');
		db_update('laity_verify_users', array('uid' => $targetUid), array(
			'type_id' => intval($type['id']), 'title' => $title, 'intro' => $intro,
			'update_date' => time(),
		));
		unset(self::$displayCache[$targetUid]);
		self::log($targetUid, $actorUid, 'admin_edit_cert', 0, 0,
			'type=' . $type['name'] . ' title=' . $title);
		return array('ok' => true, 'message' => '认证信息已更新');
	}

	/** 延期：$days>0 在原到期基础上加天数（永久认证改为从现在起算），$days=0 改永久。 */
	public static function adminExtend($targetUid, $days, $actorUid) {
		$targetUid = intval($targetUid);
		$cert = self::certOf($targetUid, false);
		if (!$cert) return array('ok' => false, 'message' => '该用户没有认证记录');
		$days = intval($days);
		if ($days < 0 || $days > 36500) return array('ok' => false, 'message' => '延期天数不合法');
		$expire = $days === 0 ? 0 : max(time(), intval($cert['expire_date'])) + $days * 86400;
		db_update('laity_verify_users', array('uid' => $targetUid), array(
			'status' => self::CERT_ACTIVE, 'expire_date' => $expire,
			'expire_notified' => 0, 'update_date' => time(),
		));
		unset(self::$displayCache[$targetUid]);
		self::log($targetUid, $actorUid, 'admin_extend', 0, $days,
			'expire=' . ($expire ? date('Y-m-d', $expire) : '永久'));
		self::notify($targetUid, '身份认证已延期',
			'你的身份认证「' . $cert['title'] . '」已延期，'
			. ($expire ? '到期时间 ' . date('Y-m-d', $expire) : '改为永久有效') . '。');
		return array('ok' => true, 'message' => '已延期'
			. ($expire ? '至 ' . date('Y-m-d', $expire) : '为永久有效'));
	}

	public static function adminRevoke($targetUid, $reason, $actorUid) {
		$targetUid = intval($targetUid);
		$cert = self::certOf($targetUid, false);
		if (!$cert || intval($cert['status']) !== self::CERT_ACTIVE) {
			return array('ok' => false, 'message' => '该用户当前没有生效中的认证');
		}
		$reason = trim(strval($reason));
		db_update('laity_verify_users', array('uid' => $targetUid),
			array('status' => self::CERT_REVOKED, 'update_date' => time()));
		unset(self::$displayCache[$targetUid]);
		self::log($targetUid, $actorUid, 'admin_revoke', 0, 0,
			'title=' . $cert['title'] . ($reason !== '' ? ' reason=' . $reason : ''));
		self::notify($targetUid, '身份认证已被撤销',
			'你的身份认证「' . $cert['title'] . '」已被管理员撤销'
			. ($reason !== '' ? '，原因：' . $reason : '') . '。');
		return array('ok' => true, 'message' => '认证已撤销');
	}

	public static function adminStats() {
		self::processMaintenance(100);
		$stats = array('pending' => 0, 'active' => 0, 'today_apply' => 0,
			'total_apply' => 0, 'approved' => 0, 'rejected' => 0,
			'expiring' => 0, 'fee_total' => 0, 'wear_off' => 0, 'by_type' => array());
		try {
			$stats['pending'] = intval(db_count('laity_verify_applications', array('status' => self::APP_PENDING)));
			$stats['active'] = intval(db_count('laity_verify_users', array('status' => self::CERT_ACTIVE)));
			$stats['total_apply'] = intval(db_count('laity_verify_applications'));
			$stats['approved'] = intval(db_count('laity_verify_applications', array('status' => self::APP_APPROVED)));
			$stats['rejected'] = intval(db_count('laity_verify_applications', array('status' => self::APP_REJECTED)));
			$today = strtotime(date('Y-m-d'));
			$row = db_sql_find_one_prepared(
				'SELECT COUNT(*) AS c FROM ' . self::table('laity_verify_applications')
				. ' WHERE create_date>=?', array($today));
			$stats['today_apply'] = $row ? intval($row['c']) : 0;
			$soon = time() + 30 * 86400;
			$row = db_sql_find_one_prepared(
				'SELECT COUNT(*) AS c FROM ' . self::table('laity_verify_users')
				. ' WHERE status=? AND expire_date>0 AND expire_date<=?',
				array(self::CERT_ACTIVE, $soon));
			$stats['expiring'] = $row ? intval($row['c']) : 0;
			$row = db_sql_find_one_prepared(
				'SELECT COALESCE(SUM(fee),0) AS s FROM ' . self::table('laity_verify_applications')
				. ' WHERE fee_status=1', array());
			$stats['fee_total'] = $row ? intval($row['s']) : 0;
			if (self::wearColumnReady()) {
				// 两处都未佩戴人数（新列 NULL 继承旧总开关）
				$avatarOff = self::wearColumnReady('wear_avatar')
					? '(wear_avatar=0 OR (wear_avatar IS NULL AND wear_badge=0))' : 'wear_badge=0';
				$nameOff = self::wearColumnReady('wear_name')
					? '(wear_name=0 OR (wear_name IS NULL AND wear_badge=0))' : 'wear_badge=0';
				$row = db_sql_find_one_prepared(
					'SELECT COUNT(*) AS c FROM ' . self::table('laity_verify_users')
					. ' WHERE status=? AND ' . $avatarOff . ' AND ' . $nameOff, array(self::CERT_ACTIVE));
				$stats['wear_off'] = $row ? intval($row['c']) : 0;
			}
			$rows = db_sql_find_prepared(
				'SELECT type_id, COUNT(*) AS c FROM ' . self::table('laity_verify_users')
				. ' WHERE status=? GROUP BY type_id', array(self::CERT_ACTIVE));
			foreach ((array)$rows as $r) $stats['by_type'][intval($r['type_id'])] = intval($r['c']);
		} catch (Throwable $e) {
		}
		return $stats;
	}

	public static function adminApplications($status, $keyword, $page, $pageSize) {
		$page = max(1, intval($page));
		$pageSize = max(1, min(60, intval($pageSize)));
		$where = array('1=1');
		$params = array();
		if ($status !== '' && $status !== null) {
			$where[] = 'a.status=?';
			$params[] = intval($status);
		}
		$keyword = trim(strval($keyword));
		if ($keyword !== '') {
			if (ctype_digit($keyword)) {
				$where[] = '(a.uid=? OR u.username LIKE ? OR a.title LIKE ?)';
				$params[] = intval($keyword);
				$params[] = '%' . $keyword . '%';
				$params[] = '%' . $keyword . '%';
			} else {
				$like = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $keyword) . '%';
				$where[] = '(u.username LIKE ? OR u.nickname LIKE ? OR a.title LIKE ?)';
				$params[] = $like; $params[] = $like; $params[] = $like;
			}
		}
		$from = ' FROM ' . self::table('laity_verify_applications') . ' a'
			. ' LEFT JOIN ' . self::table('user') . ' u ON u.uid=a.uid WHERE ' . implode(' AND ', $where);
		$total = 0; $list = array();
		try {
			$row = db_sql_find_one_prepared('SELECT COUNT(*) AS c' . $from, $params);
			$total = $row ? intval($row['c']) : 0;
			$offset = ($page - 1) * $pageSize;
			$list = db_sql_find_prepared(
				'SELECT a.*, u.username, u.nickname, u.gid' . $from
				. ' ORDER BY a.status ASC, a.id DESC LIMIT ' . $offset . ',' . $pageSize, $params);
			if (!is_array($list)) $list = array();
		} catch (Throwable $e) { $list = array(); }
		foreach ($list as &$r) {
			$type = self::typeById($r['type_id']);
			$r['type_name'] = $type ? $type['name'] : '（类型已删）';
			$r['display_name'] = !empty($r['nickname']) ? $r['nickname'] : $r['username'];
			$files = json_decode(strval($r['proof_files']), true);
			$r['proof_count'] = is_array($files) ? count($files) : 0;
		}
		unset($r);
		return array('list' => $list, 'total' => $total);
	}

	public static function adminCertUsers($status, $keyword, $page, $pageSize) {
		$page = max(1, intval($page));
		$pageSize = max(1, min(60, intval($pageSize)));
		$where = array('1=1');
		$params = array();
		if ($status !== '' && $status !== null) {
			$where[] = 'v.status=?';
			$params[] = intval($status);
		}
		$keyword = trim(strval($keyword));
		if ($keyword !== '') {
			if (ctype_digit($keyword)) {
				$where[] = '(v.uid=? OR u.username LIKE ? OR v.title LIKE ?)';
				$params[] = intval($keyword);
				$params[] = '%' . $keyword . '%';
				$params[] = '%' . $keyword . '%';
			} else {
				$like = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $keyword) . '%';
				$where[] = '(u.username LIKE ? OR u.nickname LIKE ? OR v.title LIKE ?)';
				$params[] = $like; $params[] = $like; $params[] = $like;
			}
		}
		$from = ' FROM ' . self::table('laity_verify_users') . ' v'
			. ' LEFT JOIN ' . self::table('user') . ' u ON u.uid=v.uid WHERE ' . implode(' AND ', $where);
		$total = 0; $list = array();
		try {
			$row = db_sql_find_one_prepared('SELECT COUNT(*) AS c' . $from, $params);
			$total = $row ? intval($row['c']) : 0;
			$offset = ($page - 1) * $pageSize;
			$list = db_sql_find_prepared(
				'SELECT v.*, u.username, u.nickname, u.gid' . $from
				. ' ORDER BY v.status ASC, v.granted_date DESC LIMIT ' . $offset . ',' . $pageSize, $params);
			if (!is_array($list)) $list = array();
		} catch (Throwable $e) { $list = array(); }
		foreach ($list as &$r) {
			$type = self::typeById($r['type_id']);
			$r['type_name'] = $type ? $type['name'] : '（类型已删）';
			$r['type_icon'] = $type ? self::normalizeIcon($type['icon']) : 'ti-rosette-discount-check';
			$r['type_color'] = $type ? self::normalizeColor($type['color']) : '#1d9bf0';
			$r['display_name'] = !empty($r['nickname']) ? $r['nickname'] : $r['username'];
		}
		unset($r);
		return array('list' => $list, 'total' => $total);
	}

	// ---------- 日志 / 通知 / 维护 ----------

	public static function log($uid, $actorUid, $action, $refId = 0, $amount = 0, $detail = '') {
		global $longip;
		try {
			db_insert('laity_verify_logs', array(
				'uid' => intval($uid), 'actor_uid' => intval($actorUid),
				'action' => substr(strval($action), 0, 64), 'ref_id' => intval($refId),
				'amount' => intval($amount), 'detail' => substr(strval($detail), 0, 1000),
				'ip' => intval(isset($longip) ? $longip : 0), 'create_date' => time(),
			));
		} catch (Throwable $e) {
			error_log('[laity_verify] log failed: ' . $e->getMessage());
		}
	}

	public static function logActionLabels() {
		return array(
			'apply_submit' => '提交申请', 'apply_withdraw' => '撤回申请',
			'apply_approve' => '审核通过', 'apply_reject' => '审核驳回',
			'fee_refund' => '费用退回', 'fee_refund_failed' => '退费失败',
			'cert_cancel' => '用户注销认证', 'cert_expired' => '认证到期失效',
			'wear_on' => '佩戴认证标识', 'wear_off' => '取消佩戴认证标识',
			'wear_avatar_on' => '佩戴头像认证角标', 'wear_avatar_off' => '取消佩戴头像认证角标',
			'wear_name_on' => '佩戴主页与帖子认证标识', 'wear_name_off' => '取消佩戴主页与帖子认证标识',
			'admin_grant' => '管理员发放认证', 'admin_edit_cert' => '管理员修改认证',
			'admin_extend' => '管理员延期', 'admin_revoke' => '管理员撤销认证',
			'admin_type_create' => '创建认证类型', 'admin_type_save' => '保存认证类型',
			'admin_type_delete' => '删除认证类型',
			'admin_save_settings' => '保存功能设置',
		);
	}

	/** 日志详情转中文可读文本（不露 key=value 原文）。 */
	public static function logDetailText($detail) {
		$detail = trim(strval($detail));
		if ($detail === '') return '—';
		$labels = array('kind' => '申请类型', 'type' => '认证类型', 'title' => '称号',
			'name' => '名称', 'reason' => '原因', 'expire' => '到期');
		$out = array();
		// 按已知 key 切分，值可含空格
		$pattern = '/\b(kind|type|title|name|reason|expire)=/';
		$parts = preg_split($pattern, $detail, -1, PREG_SPLIT_DELIM_CAPTURE);
		if (count($parts) <= 1) return $detail;
		for ($i = 1; $i + 1 < count($parts) + 1 && $i < count($parts); $i += 2) {
			$key = $parts[$i];
			$val = isset($parts[$i + 1]) ? trim($parts[$i + 1]) : '';
			if ($key === 'kind') $val = self::kindLabel($val);
			$out[] = (isset($labels[$key]) ? $labels[$key] : $key) . '：' . $val;
		}
		return $out ? implode('；', $out) : $detail;
	}

	public static function adminLogs($filters, $page, $pageSize) {
		$page = max(1, intval($page));
		$pageSize = max(1, min(100, intval($pageSize)));
		$where = array('1=1');
		$params = array();
		if (!empty($filters['uid'])) {
			$where[] = 'l.uid=?';
			$params[] = intval($filters['uid']);
		}
		if (!empty($filters['action'])) {
			$where[] = 'l.action=?';
			$params[] = strval($filters['action']);
		}
		$from = ' FROM ' . self::table('laity_verify_logs') . ' l'
			. ' LEFT JOIN ' . self::table('user') . ' u ON u.uid=l.uid'
			. ' LEFT JOIN ' . self::table('user') . ' a ON a.uid=l.actor_uid'
			. ' WHERE ' . implode(' AND ', $where);
		$total = 0; $list = array();
		try {
			$row = db_sql_find_one_prepared('SELECT COUNT(*) AS c' . $from, $params);
			$total = $row ? intval($row['c']) : 0;
			$offset = ($page - 1) * $pageSize;
			$list = db_sql_find_prepared(
				'SELECT l.*, u.username, u.nickname, a.username AS actor_name' . $from
				. ' ORDER BY l.id DESC LIMIT ' . $offset . ',' . $pageSize, $params);
			if (!is_array($list)) $list = array();
		} catch (Throwable $e) { $list = array(); }
		$labels = self::logActionLabels();
		foreach ($list as &$r) {
			$r['action_label'] = isset($labels[$r['action']]) ? $labels[$r['action']] : '其他操作';
			$r['detail_text'] = self::logDetailText($r['detail']);
			$r['display_name'] = !empty($r['nickname']) ? $r['nickname'] : $r['username'];
		}
		unset($r);
		return array('list' => $list, 'total' => $total);
	}

	public static function notify($uid, $title, $content) {
		$uid = intval($uid);
		if ($uid <= 0) return;
		try {
			if (function_exists('notify_create')) {
				notify_create($uid, 0, 'system', 0, 0, $title . '：' . $content, array(
					'message' => $content, 'icon' => 'ti-rosette-discount-check',
					'url' => url('laity_verify', array('tab' => 'mine')),
				));
			}
		} catch (Throwable $e) {
			error_log('[laity_verify] notify failed: ' . $e->getMessage());
		}
	}

	/** 维护：批量过期失效 + 到期前通知（cron / 后台统计时调用）。 */
	public static function processMaintenance($limit = 100) {
		$limit = max(1, min(500, intval($limit)));
		$now = time();
		try {
			$rows = db_sql_find_prepared(
				'SELECT * FROM ' . self::table('laity_verify_users')
				. ' WHERE status=? AND expire_date>0 AND expire_date<? LIMIT ' . $limit,
				array(self::CERT_ACTIVE, $now));
			foreach ((array)$rows as $row) {
				$claimed = db_update('laity_verify_users',
					array('uid' => intval($row['uid']), 'status' => self::CERT_ACTIVE),
					array('status' => self::CERT_EXPIRED, 'update_date' => $now));
				if ($claimed) {
					unset(self::$displayCache[intval($row['uid'])]);
					self::log(intval($row['uid']), 0, 'cert_expired', 0, 0, 'title=' . $row['title']);
					self::notify(intval($row['uid']), '身份认证已过期',
						'你的身份认证「' . $row['title'] . '」已到期失效，可在身份认证页申请续期。');
				}
			}
			$notifyDays = intval(self::settings()['expire_notify_days']);
			if ($notifyDays > 0) {
				$until = $now + $notifyDays * 86400;
				$rows = db_sql_find_prepared(
					'SELECT * FROM ' . self::table('laity_verify_users')
					. ' WHERE status=? AND expire_notified=0 AND expire_date>=? AND expire_date<=? LIMIT ' . $limit,
					array(self::CERT_ACTIVE, $now, $until));
				foreach ((array)$rows as $row) {
					$claimed = db_update('laity_verify_users',
						array('uid' => intval($row['uid']), 'expire_notified' => 0),
						array('expire_notified' => 1, 'update_date' => $now));
					if ($claimed) {
						self::notify(intval($row['uid']), '身份认证即将到期',
							'你的身份认证「' . $row['title'] . '」将于 '
							. date('Y-m-d', intval($row['expire_date']))
							. ' 到期，可在身份认证页提前申请续期。');
					}
				}
			}
		} catch (Throwable $e) {
			// 表未建时静默
		}
	}

	/** 待审数（后台通知聚合 hook 用）。 */
	public static function pendingCount() {
		try {
			return intval(db_count('laity_verify_applications', array('status' => self::APP_PENDING)));
		} catch (Throwable $e) {
			return 0;
		}
	}
}
