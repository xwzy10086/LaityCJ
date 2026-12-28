<?php
!defined('DEBUG') AND exit('Access Denied.');

/**
 * 赞助（项目收支）核心服务：真实人民币，不走论坛金币/积分。
 * 首页项目收支卡（总支出/已收到捐助/余额 + 捐助跑马灯）+ 查看详情页 + 赞助我们弹窗
 * （微信收款码扫码 + 用户登记待确认，后台确认后计入；收款码后台上传图片）。
 * 金额一律存分（整数 cents）防浮点，展示 ¥ 两位小数千分位。
 * 余额 = 已收到捐助（已付款且未隐藏）- 总支出（未隐藏），自动算。
 * 前台只在首页展示入口，详情页仅从首页卡进入，不放发现页/导航/个人中心。
 */
class SponsorService {
	const DON_PENDING = 0;
	const DON_PAID = 1;
	const DON_REJECTED = 2;

	private static $settingsCache = null;

	public static function defaults() {
		return array(
			'enabled' => 1,
			'title' => '',
			'wechat_qr' => '',        // 旧版链接形式，仅兼容读取，后台不再提供链接输入
			'wechat_qr_file' => '',   // 上传的微信收款码图片文件名（upload/laity_sponsor/）
			'pay_note' => '',
			'allow_register' => 1,
			'proof_mode' => 'optional',   // optional 选填 / required 必填（赞赏支付截图）
			'message_max' => 60,
			'home_enabled' => 1,
			'home_position' => 'top',      // top 最新 tab 上方 / bottom 帖子列表下方
			'marquee_enabled' => 1,
			'marquee_speed' => 'normal',   // slow / normal / fast
			'detail_limit' => 50,
		);
	}

	public static function settings($force = false) {
		if (self::$settingsCache !== null && !$force) return self::$settingsCache;
		$saved = function_exists('setting_get') ? setting_get('laity_sponsor') : null;
		$s = self::defaults();
		if (is_array($saved)) foreach (self::defaults() as $k => $v) {
			if (array_key_exists($k, $saved)) $s[$k] = $saved[$k];
		}
		if (!in_array($s['home_position'], array('top', 'bottom'), true)) $s['home_position'] = 'top';
		if (!in_array($s['marquee_speed'], array('slow', 'normal', 'fast'), true)) $s['marquee_speed'] = 'normal';
		if (!in_array($s['proof_mode'], array('optional', 'required'), true)) $s['proof_mode'] = 'optional';
		$s['message_max'] = max(0, min(200, intval($s['message_max'])));
		$s['detail_limit'] = max(5, min(500, intval($s['detail_limit'])));
		foreach (array('enabled', 'allow_register', 'home_enabled', 'marquee_enabled') as $k) {
			$s[$k] = !empty($s[$k]) ? 1 : 0;
		}
		foreach (array('title', 'wechat_qr', 'wechat_qr_file', 'pay_note') as $k) {
			$s[$k] = is_string($s[$k]) ? trim($s[$k]) : '';
		}
		self::$settingsCache = $s;
		return $s;
	}

	public static function saveSettings($settings) {
		$merged = array_merge(self::settings(true), $settings);
		// 只保留新版键，旧金币版设置键自然淘汰
		$clean = array();
		foreach (self::defaults() as $k => $v) $clean[$k] = $merged[$k];
		$r = setting_set('laity_sponsor', $clean);
		if ($r === false) return false;
		self::$settingsCache = null;
		return self::settings(true);
	}

	public static function table($name) {
		global $db;
		return $db->tablepre . $name;
	}

	public static function cardTitle() {
		$t = self::settings()['title'];
		return $t !== '' ? $t : lang('laity_sponsor_project_title');
	}

	// ---------- 金额（分） ----------

	/** 分 -> ¥1,234.56 / ¥-4,121.00（与参考图一致，负号在 ¥ 后） */
	public static function fmt($cents) {
		return '¥' . number_format(intval($cents) / 100, 2);
	}

	/** 分 -> 输入框回填的元字符串 1234.56 */
	public static function yuanInput($cents) {
		return number_format(intval($cents) / 100, 2, '.', '');
	}

	/** 元字符串 -> 分；不合法返回 null。允许 18 / 18.5 / 18.50 / 1,348.00 */
	public static function parseYuan($str) {
		$str = trim(str_replace(array(',', '¥', '￥', ' '), '', strval($str)));
		if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $str)) return null;
		$parts = explode('.', $str);
		$cents = intval($parts[0]) * 100;
		if (isset($parts[1])) $cents += intval(str_pad($parts[1], 2, '0'));
		return $cents;
	}

	public static function validUrl($url) {
		$url = trim(strval($url));
		if ($url === '') return true;
		if (!preg_match('#^https?://#i', $url)) return false;
		if (preg_match('/[\s<>"\']/', $url)) return false;
		return filter_var($url, FILTER_VALIDATE_URL) !== false;
	}

	public static function cleanText($str, $maxLen) {
		$str = trim(preg_replace('/\s+/u', ' ', strip_tags(strval($str))));
		if (function_exists('mb_substr')) $str = mb_substr($str, 0, $maxLen, 'UTF-8');
		return $str;
	}

	public static function textLen($str) {
		return function_exists('mb_strlen') ? mb_strlen(strval($str), 'UTF-8') : strlen(strval($str));
	}

	/** 系统敏感词表检查，命中返回 true */
	public static function hasSensitive($str) {
		if (trim(strval($str)) === '') return false;
		try {
			if (!class_exists('SensitiveWordFilter', false)) {
				$file = APP_PATH . 'lib/security/SensitiveWordFilter.php';
				if (is_file($file)) include_once $file;
			}
			if (class_exists('SensitiveWordFilter', false)
				&& method_exists('SensitiveWordFilter', 'content_check')) {
				$r = SensitiveWordFilter::content_check($str, SensitiveWordFilter::TYPE_SENSITIVE);
				return is_array($r) && isset($r['pass']) && !$r['pass'];
			}
		} catch (Throwable $e) { /* 敏感词服务异常不阻塞登记，后台仍要人工确认 */ }
		return false;
	}

	// ---------- 汇总 ----------

	/** 三个总数（分）：总支出 / 已收到捐助 / 余额。表未建时降级为 0。 */
	public static function totals() {
		$expense = 0; $donation = 0;
		try {
			$row = db_sql_find_one_prepared(
				'SELECT COALESCE(SUM(amount_cents),0) AS s FROM '
				. self::table('laity_sponsor_expenses') . ' WHERE hidden=0', array());
			if ($row) $expense = intval($row['s']);
		} catch (Throwable $e) { }
		try {
			$row = db_sql_find_one_prepared(
				'SELECT COALESCE(SUM(amount_cents),0) AS s FROM '
				. self::table('laity_sponsor_donations')
				. ' WHERE hidden=0 AND status=' . self::DON_PAID, array());
			if ($row) $donation = intval($row['s']);
		} catch (Throwable $e) { }
		return array(
			'expense' => $expense,
			'donation' => $donation,
			'balance' => $donation - $expense,
		);
	}

	public static function pendingCount() {
		try {
			return intval(db_count('laity_sponsor_donations', array('status' => self::DON_PENDING)));
		} catch (Throwable $e) {
			return 0;
		}
	}

	/** 跑马灯/详情用：已付款捐助（未隐藏），最新在前 */
	public static function paidDonations($limit) {
		$limit = max(1, min(500, intval($limit)));
		try {
			$rows = db_sql_find_prepared(
				'SELECT * FROM ' . self::table('laity_sponsor_donations')
				. ' WHERE hidden=0 AND status=' . self::DON_PAID
				. ' ORDER BY paid_date DESC, id DESC LIMIT ' . $limit, array());
			return is_array($rows) ? $rows : array();
		} catch (Throwable $e) {
			return array();
		}
	}

	/** 详情页支出明细（未隐藏）：日期倒序，排序值小的在前作次序 */
	public static function visibleExpenses($limit) {
		$limit = max(1, min(500, intval($limit)));
		try {
			$rows = db_sql_find_prepared(
				'SELECT * FROM ' . self::table('laity_sponsor_expenses')
				. ' WHERE hidden=0 ORDER BY spend_date DESC, sort ASC, id DESC LIMIT ' . $limit,
				array());
			return is_array($rows) ? $rows : array();
		} catch (Throwable $e) {
			return array();
		}
	}

	/** 支出分类：默认四类 + 已用过的分类（后台下拉） */
	public static function categories() {
		$cats = array(
			lang('laity_sponsor_cat_ai'),
			lang('laity_sponsor_cat_domain'),
			lang('laity_sponsor_cat_server'),
			lang('laity_sponsor_cat_other'),
		);
		try {
			$rows = db_sql_find_prepared(
				'SELECT DISTINCT category FROM ' . self::table('laity_sponsor_expenses')
				. ' WHERE category<>\'\' ORDER BY category ASC', array());
			if (is_array($rows)) foreach ($rows as $r) {
				if (!in_array($r['category'], $cats, true)) $cats[] = $r['category'];
			}
		} catch (Throwable $e) { }
		return $cats;
	}

	public static function methodLabel($method) {
		// 只支持微信；历史记录里的其他方式统一按线下/手动展示
		return lang($method === 'wechat' ? 'laity_sponsor_wechat' : 'laity_sponsor_pay_manual');
	}

	// ---------- 首页卡片 ----------

	public static function homeCardHtml($position) {
		$s = self::settings();
		if (empty($s['enabled']) || empty($s['home_enabled'])) return '';
		if ($s['home_position'] !== $position) return '';
		$t = self::totals();
		$balanceClass = $t['balance'] < 0 ? ' ls-neg' : '';
		$html = '<section class="ls-home-card" data-laity-sponsor-card>'
			. '<div class="ls-home-head">'
			. '<span class="ls-home-title"><i class="ti ti-pig-money"></i>'
			. esc_html(self::cardTitle()) . '</span>'
			. '<span class="ls-home-actions">'
			. '<button type="button" class="ls-home-sponsor" data-laity-sponsor-open>'
			. '<i class="ti ti-gift"></i>' . lang('laity_sponsor_sponsor_us') . '</button>'
			. '<a class="ls-home-detail" href="'
			. esc_attr(url('laity_sponsor', array('op' => 'detail'))) . '">'
			. lang('laity_sponsor_view_detail') . ' <i class="ti ti-chevron-right"></i></a>'
			. '</span></div>'
			. '<div class="ls-home-rows">'
			. '<div class="ls-home-row"><span>' . lang('laity_sponsor_total_expense')
			. '</span><strong>' . self::fmt($t['expense']) . '</strong></div>'
			. '<div class="ls-home-row"><span>' . lang('laity_sponsor_total_donation')
			. '</span><strong>' . self::fmt($t['donation']) . '</strong></div>'
			. '<div class="ls-home-row"><span>' . lang('laity_sponsor_balance')
			. '</span><strong class="ls-balance' . $balanceClass . '">'
			. self::fmt($t['balance']) . '</strong></div>'
			. '</div>';
		if (!empty($s['marquee_enabled'])) {
			$items = self::paidDonations(20);
			if ($items) {
				// 速度用 px/秒，JS 按一份实际宽度算时长；只输出一份，JS 判断需要滚动才复制衔接
				$speed = array('slow' => 26, 'normal' => 42, 'fast' => 72);
				$px = isset($speed[$s['marquee_speed']]) ? $speed[$s['marquee_speed']] : 42;
				$one = '';
				foreach ($items as $d) {
					$one .= '<span class="ls-marquee-item"><i class="ti ti-heart-filled"></i>'
						. '<strong>' . esc_html($d['nickname']) . '</strong>'
						. '<span class="ls-marquee-rest">' . esc_html(lang('laity_sponsor_marquee_item', array(
							'amount' => self::fmt($d['amount_cents']),
						))) . '</span></span>';
				}
				$html .= '<div class="ls-marquee" data-ls-marquee data-ls-marquee-speed="' . $px . '">'
					. '<div class="ls-marquee-track"><span class="ls-marquee-group">' . $one
					. '</span></div></div>';
			}
		}
		return $html . '</section>';
	}


	/**
	 * 通知文案按站点默认语言生成，不跟随操作者当前界面语言：
	 * 登记人/管理员切了英文界面时，收通知的人不该收到英文或半截文案。
	 * 直接读插件对应语言包文件，读不到回退当前 lang()。
	 */
	private static function notifyText($key, $params = array()) {
		global $conf;
		static $pack = null;
		if ($pack === null) {
			$pack = array();
			$code = isset($conf['lang']) ? str_replace('-', '_', strtolower(strval($conf['lang']))) : 'zh_cn';
			if (!in_array($code, array('zh_cn', 'zh_tw', 'en_us'), true)) $code = 'zh_cn';
			$file = APP_PATH . 'plugin/laity_sponsor/hook/lang_' . $code . '_bbs.php';
			if (is_file($file)) {
				$lang = array();
				try { include $file; } catch (Throwable $e) { $lang = array(); }
				if (is_array($lang)) $pack = $lang;
			}
		}
		if (!isset($pack[$key])) return lang($key, $params);
		$text = $pack[$key];
		foreach ($params as $k => $v) $text = str_replace('{' . $k . '}', strval($v), $text);
		return $text;
	}

	/** 付款方式名同样按站点默认语言（通知专用） */
	private static function notifyMethodLabel($method) {
		return self::notifyText($method === 'wechat'
			? 'laity_sponsor_wechat' : 'laity_sponsor_pay_manual');
	}

	// ---------- 赞赏支付截图（仅管理员可见，鉴权输出不裸直链） ----------

	public static function proofDir() {
		return self::qrDir() . 'proof/';
	}

	/** proof_file 列就绪检查：迁移漏掉时运行时补列，补不上返回 false 降级 */
	public static function proofColumnReady() {
		static $ready = null;
		if ($ready !== null) return $ready;
		$ready = false;
		try {
			if (function_exists('db_check_column_exists')
				&& db_check_column_exists('laity_sponsor_donations', 'proof_file')) {
				$ready = true;
			} else {
				db_exec('ALTER TABLE `' . self::table('laity_sponsor_donations')
					. "` ADD COLUMN `proof_file` varchar(128) NOT NULL DEFAULT ''");
				$ready = true;
			}
		} catch (Throwable $e) {
			// 并发补列撞已存在等情况再确认一次
			try {
				$ready = function_exists('db_check_column_exists')
					&& db_check_column_exists('laity_sponsor_donations', 'proof_file');
			} catch (Throwable $e2) { $ready = false; }
		}
		return $ready;
	}

	/** 校验上传图片（扩展名+getimagesize+5MB），通过返回扩展名，失败返回 null 并写 $errKey */
	private static function validateImageUpload($files, &$errKey, $prefix) {
		$errKey = '';
		if (intval($files['size']) > 5 * 1024 * 1024) {
			$errKey = 'laity_sponsor_err_' . $prefix . '_size';
			return null;
		}
		$allowed = array('jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
			'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp');
		$ext = strtolower(pathinfo(strval($files['name']), PATHINFO_EXTENSION));
		if (!isset($allowed[$ext])) {
			$errKey = 'laity_sponsor_err_' . $prefix . '_type';
			return null;
		}
		$info = @getimagesize($files['tmp_name']);
		if (!$info || !isset($info['mime']) || $info['mime'] !== $allowed[$ext]) {
			$errKey = 'laity_sponsor_err_' . $prefix . '_invalid';
			return null;
		}
		return $ext;
	}

	private static function hasUpload($files) {
		return !empty($files) && isset($files['error'])
			&& intval($files['error']) !== UPLOAD_ERR_NO_FILE
			&& !empty($files['name']);
	}

	/** 保存支付截图到 upload/laity_sponsor/proof/ 随机名，成功返回文件名 */
	private static function saveProofImage($files) {
		$ext = self::validateImageUpload($files, $errKey, 'proof');
		if ($ext === null) return array('ok' => false, 'message' => lang($errKey));
		$dir = self::proofDir();
		if (!is_dir($dir) && !@mkdir($dir, 0777, true)) {
			return array('ok' => false, 'message' => lang('laity_sponsor_err_proof_save'));
		}
		$filename = 'proof_' . date('YmdHis') . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
		if (!@move_uploaded_file($files['tmp_name'], $dir . $filename)) {
			return array('ok' => false, 'message' => lang('laity_sponsor_err_proof_save'));
		}
		return array('ok' => true, 'file' => $filename);
	}

	/** 防御式删除截图文件（文件名只取 basename，防路径穿越） */
	public static function deleteProofFile($filename) {
		$file = basename(strval($filename));
		if ($file === '') return;
		$path = self::proofDir() . $file;
		if (is_file($path)) @unlink($path);
	}

	/**
	 * 管理员鉴权输出支付截图：调用方（后台路由）已校验 gid=1。
	 * 文件存随机名且不给前台直链，只能经此接口看。
	 */
	public static function outputProofImage($donationId) {
		$donation = null;
		try {
			$donation = db_find_one('laity_sponsor_donations', array('id' => intval($donationId)));
		} catch (Throwable $e) { }
		$file = $donation && isset($donation['proof_file'])
			? basename(strval($donation['proof_file'])) : '';
		$path = $file !== '' ? self::proofDir() . $file : '';
		if ($file === '' || !is_file($path)) {
			http_response_code(404);
			exit;
		}
		$info = @getimagesize($path);
		$mime = $info && isset($info['mime']) ? $info['mime'] : 'application/octet-stream';
		header('Content-Type: ' . $mime);
		header('Content-Length: ' . filesize($path));
		header('Content-Disposition: inline; filename="proof"');
		header('Cache-Control: private, max-age=300');
		header('X-Content-Type-Options: nosniff');
		readfile($path);
		exit;
	}

	// ---------- 用户登记 ----------

	/**
	 * 扫码付款后登记：待确认，后台确认才计入。
	 * idem_key 唯一防重复提交；重复提交返回已登记提示（不报错、不重复落库）。
	 */
	public static function registerDonation($uid, $gid, $nickname, $amountYuan, $message, $method, $idemKey, $proofFiles = null) {
		$s = self::settings();
		if (empty($s['enabled'])) return self::err(lang('laity_sponsor_err_disabled'));
		if (empty($s['allow_register'])) return self::err(lang('laity_sponsor_err_register_disabled'));
		$uid = intval($uid);
		if ($uid > 0 && intval($gid) === 7) {
			// 禁止用户组（gid=7）不允许登记
			$user = user_read($uid);
			if ($user && intval($user['gid']) === 7) {
				return self::err(lang('laity_sponsor_err_banned'));
			}
		}
		// 昵称默认空白：留空时兜底用用户名，游客留空显示匿名，不报错卡住
		$nickname = self::cleanText($nickname, 30);
		if ($nickname === '' && $uid > 0) {
			$user = user_read($uid);
			if ($user) $nickname = self::cleanText(
				!empty($user['nickname']) ? $user['nickname'] : $user['username'], 30);
		}
		if ($nickname === '') $nickname = lang('laity_sponsor_anonymous');
		$cents = self::parseYuan($amountYuan);
		if ($cents === null || $cents <= 0 || $cents > 100000000) {
			return self::err(lang('laity_sponsor_err_amount'));
		}
		$method = 'wechat'; // 只支持微信登记
		$message = self::cleanText($message, 300);
		if (self::textLen($message) > intval($s['message_max'])) {
			return self::err(lang('laity_sponsor_err_message_long',
				array('max' => intval($s['message_max']))));
		}
		if (self::hasSensitive($nickname) || self::hasSensitive($message)) {
			return self::err(lang('laity_sponsor_err_sensitive'));
		}
		// 支付截图：后台下拉选填/必填；先校验不落盘，重复提交不产生孤儿文件
		$hasProof = self::hasUpload($proofFiles);
		if ($hasProof && intval($proofFiles['error']) !== UPLOAD_ERR_OK) {
			return self::err(lang('laity_sponsor_err_proof_save'));
		}
		if (!$hasProof && $s['proof_mode'] === 'required') {
			return self::err(lang('laity_sponsor_err_proof_required'));
		}
		if ($hasProof) {
			$proofExt = self::validateImageUpload($proofFiles, $proofErrKey, 'proof');
			if ($proofExt === null) return self::err(lang($proofErrKey));
		}
		$idemKey = preg_replace('/[^A-Za-z0-9_\-]/', '', strval($idemKey));
		if ($idemKey === '' || strlen($idemKey) > 64) {
			$idemKey = 'reg' . $uid . '_' . time() . '_' . mt_rand(100000, 999999);
		}
		try {
			$exist = db_find_one('laity_sponsor_donations', array('idem_key' => $idemKey));
		} catch (Throwable $e) {
			$exist = null;
		}
		if ($exist) return array('ok' => true, 'message' => lang('laity_sponsor_register_dup'));
		$proofFile = '';
		if ($hasProof) {
			if (!self::proofColumnReady()) {
				return self::err(lang('laity_sponsor_err_proof_save'));
			}
			$proofSaved = self::saveProofImage($proofFiles);
			if (empty($proofSaved['ok'])) return $proofSaved;
			$proofFile = $proofSaved['file'];
		}
		$now = time();
		try {
			$laity_row = array(
				'order_no' => 'SP' . date('YmdHis', $now) . mt_rand(1000, 9999),
				'idem_key' => $idemKey,
				'uid' => $uid,
				'nickname' => $nickname,
				'amount_cents' => $cents,
				'message' => $message,
				'pay_method' => $method,
				'status' => self::DON_PENDING,
				'hidden' => 0,
				'source' => 'user',
				'paid_date' => 0,
				'create_date' => $now,
				'update_date' => $now,
			);
			if ($proofFile !== '') $laity_row['proof_file'] = $proofFile;
			$id = db_create('laity_sponsor_donations', $laity_row);
		} catch (Throwable $e) {
			self::deleteProofFile($proofFile);
			// 并发重复提交撞唯一键：按已登记处理
			try {
				$exist = db_find_one('laity_sponsor_donations', array('idem_key' => $idemKey));
			} catch (Throwable $e2) { $exist = null; }
			if ($exist) return array('ok' => true, 'message' => lang('laity_sponsor_register_dup'));
			return self::err(lang('laity_sponsor_load_failed'));
		}
		if (!$id) {
			self::deleteProofFile($proofFile);
			return self::err(lang('laity_sponsor_load_failed'));
		}
		self::log($uid, $uid, 'register', intval($id), $cents,
			$nickname . ' 登记赞助 ' . self::fmt($cents) . '（' . self::methodLabel($method) . '）'
			. ($proofFile !== '' ? '，附支付截图' : '') . '，待确认');
		// 系统通知站长（uid=1）有待确认登记
		if ($uid !== 1 && function_exists('notify_create')) {
			try {
				$text = self::notifyText('laity_sponsor_notify_register', array(
					'name' => $nickname,
					'amount' => self::fmt($cents),
					'method' => self::notifyMethodLabel($method),
					'message_part' => $message !== ''
						? self::notifyText('laity_sponsor_notify_message_part',
							array('message' => $message)) : '',
					'proof_part' => $proofFile !== ''
						? self::notifyText('laity_sponsor_notify_proof_part') : '',
				));
				notify_create(1, 0, 'system', 0, 0, $text);
			} catch (Throwable $e) { }
		}
		return array('ok' => true, 'message' => lang('laity_sponsor_register_success'));
	}

	private static function err($message) {
		return array('ok' => false, 'message' => $message);
	}

	// ---------- 后台：支出 ----------

	public static function adminExpenses($category, $keyword, $page, $pageSize) {
		$where = array(); $params = array();
		if ($category !== '') { $where[] = 'category=?'; $params[] = $category; }
		if ($keyword !== '') {
			$where[] = '(name LIKE ? OR note LIKE ?)';
			$params[] = '%' . $keyword . '%'; $params[] = '%' . $keyword . '%';
		}
		$sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
		$total = 0; $list = array();
		try {
			$row = db_sql_find_one_prepared(
				'SELECT COUNT(*) AS c FROM ' . self::table('laity_sponsor_expenses') . $sqlWhere,
				$params);
			if ($row) $total = intval($row['c']);
			$offset = (max(1, intval($page)) - 1) * intval($pageSize);
			$list = db_sql_find_prepared(
				'SELECT * FROM ' . self::table('laity_sponsor_expenses') . $sqlWhere
				. ' ORDER BY spend_date DESC, sort ASC, id DESC LIMIT '
				. intval($pageSize) . ' OFFSET ' . $offset, $params);
			if (!is_array($list)) $list = array();
		} catch (Throwable $e) { }
		return array('list' => $list, 'total' => $total);
	}

	public static function saveExpense($id, $data, $actorUid) {
		$category = self::cleanText(isset($data['new_category']) ? $data['new_category'] : '', 20);
		if ($category === '') $category = self::cleanText(isset($data['category']) ? $data['category'] : '', 20);
		if ($category === '') return self::err(lang('laity_sponsor_err_category'));
		$name = self::cleanText(isset($data['name']) ? $data['name'] : '', 60);
		if ($name === '') return self::err(lang('laity_sponsor_err_name'));
		$cents = self::parseYuan(isset($data['amount']) ? $data['amount'] : '');
		if ($cents === null || $cents <= 0 || $cents > 1000000000) {
			return self::err(lang('laity_sponsor_err_amount'));
		}
		$dateStr = trim(strval(isset($data['spend_date']) ? $data['spend_date'] : ''));
		$spendDate = $dateStr === '' ? strtotime(date('Y-m-d')) : strtotime($dateStr);
		if (!$spendDate) return self::err(lang('laity_sponsor_err_date'));
		$row = array(
			'category' => $category,
			'name' => $name,
			'amount_cents' => $cents,
			'note' => self::cleanText(isset($data['note']) ? $data['note'] : '', 120),
			'spend_date' => $spendDate,
			'sort' => intval(isset($data['sort']) ? $data['sort'] : 0),
			'update_date' => time(),
		);
		$id = intval($id);
		try {
			if ($id > 0) {
				$exist = db_find_one('laity_sponsor_expenses', array('id' => $id));
				if (!$exist) return self::err(lang('laity_sponsor_err_not_found'));
				db_update('laity_sponsor_expenses', array('id' => $id), $row);
			} else {
				$row['hidden'] = 0;
				$row['create_date'] = time();
				$id = intval(db_create('laity_sponsor_expenses', $row));
				if (!$id) return self::err(lang('laity_sponsor_load_failed'));
			}
		} catch (Throwable $e) {
			return self::err(lang('laity_sponsor_load_failed'));
		}
		self::log(0, $actorUid, 'expense_save', $id, $cents,
			'支出「' . $category . ' / ' . $name . '」' . self::fmt($cents)
			. '（' . date('Y-m-d', $spendDate) . '）');
		return array('ok' => true, 'message' => lang(
			isset($data['is_new']) && $data['is_new']
				? 'laity_sponsor_expense_created' : 'laity_sponsor_expense_saved'));
	}

	public static function deleteExpense($id, $actorUid) {
		$id = intval($id);
		try {
			$exist = db_find_one('laity_sponsor_expenses', array('id' => $id));
			if (!$exist) return self::err(lang('laity_sponsor_err_not_found'));
			db_delete('laity_sponsor_expenses', array('id' => $id));
		} catch (Throwable $e) {
			return self::err(lang('laity_sponsor_load_failed'));
		}
		self::log(0, $actorUid, 'expense_delete', $id, intval($exist['amount_cents']),
			'删除支出「' . $exist['category'] . ' / ' . $exist['name'] . '」'
			. self::fmt($exist['amount_cents']));
		return array('ok' => true, 'message' => lang('laity_sponsor_expense_deleted'));
	}

	// ---------- 后台：捐助 ----------

	public static function adminDonations($status, $keyword, $page, $pageSize) {
		$where = array(); $params = array();
		if ($status !== '') { $where[] = 'status=?'; $params[] = intval($status); }
		if ($keyword !== '') {
			$where[] = '(nickname LIKE ? OR message LIKE ? OR order_no LIKE ?)';
			$params[] = '%' . $keyword . '%'; $params[] = '%' . $keyword . '%';
			$params[] = '%' . $keyword . '%';
		}
		$sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
		$total = 0; $list = array();
		try {
			$row = db_sql_find_one_prepared(
				'SELECT COUNT(*) AS c FROM ' . self::table('laity_sponsor_donations') . $sqlWhere,
				$params);
			if ($row) $total = intval($row['c']);
			$offset = (max(1, intval($page)) - 1) * intval($pageSize);
			$list = db_sql_find_prepared(
				'SELECT * FROM ' . self::table('laity_sponsor_donations') . $sqlWhere
				. ' ORDER BY status ASC, create_date DESC, id DESC LIMIT '
				. intval($pageSize) . ' OFFSET ' . $offset, $params);
			if (!is_array($list)) $list = array();
		} catch (Throwable $e) { }
		return array('list' => $list, 'total' => $total);
	}

	public static function saveDonation($id, $data, $actorUid) {
		$nickname = self::cleanText(isset($data['nickname']) ? $data['nickname'] : '', 30);
		if ($nickname === '') return self::err(lang('laity_sponsor_err_nickname'));
		$cents = self::parseYuan(isset($data['amount']) ? $data['amount'] : '');
		if ($cents === null || $cents <= 0 || $cents > 100000000) {
			return self::err(lang('laity_sponsor_err_amount'));
		}
		$method = isset($data['pay_method']) ? $data['pay_method'] : 'wechat';
		if (!in_array($method, array('wechat', 'manual'), true)) $method = 'wechat';
		$status = intval(isset($data['status']) ? $data['status'] : self::DON_PAID);
		if (!in_array($status, array(self::DON_PENDING, self::DON_PAID, self::DON_REJECTED), true)) {
			$status = self::DON_PAID;
		}
		$dateStr = trim(strval(isset($data['paid_date']) ? $data['paid_date'] : ''));
		$paidDate = $dateStr === '' ? strtotime(date('Y-m-d')) : strtotime($dateStr);
		if (!$paidDate) return self::err(lang('laity_sponsor_err_date'));
		$row = array(
			'nickname' => $nickname,
			'amount_cents' => $cents,
			'message' => self::cleanText(isset($data['message']) ? $data['message'] : '', 300),
			'pay_method' => $method,
			'status' => $status,
			'paid_date' => $status === self::DON_PAID ? $paidDate : 0,
			'update_date' => time(),
		);
		$id = intval($id);
		try {
			if ($id > 0) {
				$exist = db_find_one('laity_sponsor_donations', array('id' => $id));
				if (!$exist) return self::err(lang('laity_sponsor_err_not_found'));
				// 后台编辑改成已驳回同样清理支付截图
				if ($status === self::DON_REJECTED && isset($exist['proof_file'])
					&& $exist['proof_file'] !== '' && self::proofColumnReady()) {
					$row['proof_file'] = '';
				}
				db_update('laity_sponsor_donations', array('id' => $id), $row);
				if ($status === self::DON_REJECTED && isset($exist['proof_file'])) {
					self::deleteProofFile($exist['proof_file']);
				}
			} else {
				$now = time();
				$row['order_no'] = 'SP' . date('YmdHis', $now) . mt_rand(1000, 9999);
				$row['idem_key'] = 'manual_' . $now . '_' . mt_rand(100000, 999999);
				$row['uid'] = 0;
				$row['hidden'] = 0;
				$row['source'] = 'manual';
				$row['create_date'] = $now;
				$id = intval(db_create('laity_sponsor_donations', $row));
				if (!$id) return self::err(lang('laity_sponsor_load_failed'));
			}
		} catch (Throwable $e) {
			return self::err(lang('laity_sponsor_load_failed'));
		}
		self::log(0, $actorUid, 'donation_save', $id, $cents,
			'捐助记录「' . $nickname . '」' . self::fmt($cents) . '（' . self::methodLabel($method) . '）');
		return array('ok' => true, 'message' => lang(
			isset($data['is_new']) && $data['is_new']
				? 'laity_sponsor_donation_created' : 'laity_sponsor_donation_saved'));
	}

	public static function deleteDonation($id, $actorUid) {
		$id = intval($id);
		try {
			$exist = db_find_one('laity_sponsor_donations', array('id' => $id));
			if (!$exist) return self::err(lang('laity_sponsor_err_not_found'));
			db_delete('laity_sponsor_donations', array('id' => $id));
		} catch (Throwable $e) {
			return self::err(lang('laity_sponsor_load_failed'));
		}
		if (isset($exist['proof_file'])) self::deleteProofFile($exist['proof_file']);
		self::log(0, $actorUid, 'donation_delete', $id, intval($exist['amount_cents']),
			'删除捐助记录「' . $exist['nickname'] . '」' . self::fmt($exist['amount_cents']));
		return array('ok' => true, 'message' => lang('laity_sponsor_donation_deleted'));
	}

	/** 确认已付款：CAS 待确认 -> 已付款，防重复确认；确认后系统通知登记用户 */
	public static function confirmDonation($id, $actorUid) {
		$id = intval($id);
		try {
			$exist = db_find_one('laity_sponsor_donations', array('id' => $id));
			if (!$exist) return self::err(lang('laity_sponsor_err_not_found'));
			if (intval($exist['status']) !== self::DON_PENDING) {
				return self::err(lang('laity_sponsor_donation_not_pending'));
			}
			$r = db_update('laity_sponsor_donations',
				array('id' => $id, 'status' => self::DON_PENDING),
				array('status' => self::DON_PAID, 'paid_date' => time(), 'update_date' => time()));
			if (!$r) return self::err(lang('laity_sponsor_donation_not_pending'));
		} catch (Throwable $e) {
			return self::err(lang('laity_sponsor_load_failed'));
		}
		self::log(intval($exist['uid']), $actorUid, 'confirm', $id,
			intval($exist['amount_cents']),
			'确认「' . $exist['nickname'] . '」赞助 ' . self::fmt($exist['amount_cents']) . ' 到账');
		if (intval($exist['uid']) > 0 && function_exists('notify_create')) {
			try {
				notify_create(intval($exist['uid']), 0, 'system', 0, 0,
					self::notifyText('laity_sponsor_notify_confirmed',
						array('amount' => self::fmt($exist['amount_cents']))));
			} catch (Throwable $e) { }
		}
		return array('ok' => true, 'message' => lang('laity_sponsor_donation_confirmed'));
	}

	public static function rejectDonation($id, $actorUid) {
		$id = intval($id);
		try {
			$exist = db_find_one('laity_sponsor_donations', array('id' => $id));
			if (!$exist) return self::err(lang('laity_sponsor_err_not_found'));
			if (intval($exist['status']) !== self::DON_PENDING) {
				return self::err(lang('laity_sponsor_donation_not_pending'));
			}
			$rejectRow = array('status' => self::DON_REJECTED, 'update_date' => time());
			if (isset($exist['proof_file']) && $exist['proof_file'] !== ''
				&& self::proofColumnReady()) {
				$rejectRow['proof_file'] = '';
			}
			$r = db_update('laity_sponsor_donations',
				array('id' => $id, 'status' => self::DON_PENDING), $rejectRow);
			if (!$r) return self::err(lang('laity_sponsor_donation_not_pending'));
		} catch (Throwable $e) {
			return self::err(lang('laity_sponsor_load_failed'));
		}
		// 驳回后清理支付截图文件（防御式，失败不阻塞）
		if (isset($exist['proof_file'])) self::deleteProofFile($exist['proof_file']);
		self::log(intval($exist['uid']), $actorUid, 'reject', $id,
			intval($exist['amount_cents']),
			'驳回「' . $exist['nickname'] . '」赞助登记 ' . self::fmt($exist['amount_cents']));
		if (intval($exist['uid']) > 0 && function_exists('notify_create')) {
			try {
				notify_create(intval($exist['uid']), 0, 'system', 0, 0,
					self::notifyText('laity_sponsor_notify_rejected',
						array('amount' => self::fmt($exist['amount_cents']))));
			} catch (Throwable $e) { }
		}
		return array('ok' => true, 'message' => lang('laity_sponsor_donation_rejected'));
	}

	/** 隐藏/显示切换（expenses / donations 共用 hidden 字段） */
	public static function toggleHidden($kind, $id, $actorUid) {
		$table = $kind === 'expenses' ? 'laity_sponsor_expenses' : 'laity_sponsor_donations';
		$id = intval($id);
		try {
			$exist = db_find_one($table, array('id' => $id));
			if (!$exist) return self::err(lang('laity_sponsor_err_not_found'));
			$new = empty($exist['hidden']) ? 1 : 0;
			db_update($table, array('id' => $id),
				array('hidden' => $new, 'update_date' => time()));
		} catch (Throwable $e) {
			return self::err(lang('laity_sponsor_load_failed'));
		}
		$name = isset($exist['name']) ? $exist['name'] : $exist['nickname'];
		self::log(0, $actorUid, 'toggle', $id, intval($exist['amount_cents']),
			($new ? '隐藏' : '显示') . ($kind === 'expenses' ? '支出' : '捐助记录')
			. '「' . $name . '」');
		return array('ok' => true, 'message' => lang('laity_sponsor_toggled'));
	}


	// ---------- 微信收款码（上传图片） ----------

	/** 上传目录物理路径：upload/laity_sponsor/（相对 upload_path 以站点根为基准，后台 cwd 在 admin/ 下也不能错位） */
	public static function qrDir() {
		global $conf;
		$base = !empty($conf['upload_path']) ? $conf['upload_path'] : './upload/';
		if (!preg_match('#^([a-zA-Z]:[\\\\/]|/)#', $base)) {
			$base = APP_PATH . ltrim(preg_replace('#^\./#', '', $base), '/');
		}
		return rtrim($base, '/') . '/laity_sponsor/';
	}

	/** 收款码图片 URL：优先上传图，旧版链接兼容读取；都没有返回空串 */
	public static function qrImageUrl() {
		global $conf;
		$s = self::settings();
		$file = basename(strval($s['wechat_qr_file']));
		if ($file !== '') {
			$uploadUrl = !empty($conf['upload_url']) ? $conf['upload_url'] : 'upload/';
			if (preg_match('#^https?://#i', $uploadUrl) || strpos($uploadUrl, '/') === 0) {
				return rtrim($uploadUrl, '/') . '/laity_sponsor/' . $file;
			}
			$basePath = isset($conf['base_path']) ? $conf['base_path'] : '';
			return $basePath . '/' . trim($uploadUrl, '/') . '/laity_sponsor/' . $file;
		}
		if ($s['wechat_qr'] !== '' && self::validUrl($s['wechat_qr'])) return $s['wechat_qr'];
		return '';
	}

	/** 上传微信收款码图片：扩展名 + getimagesize 真实图片 + 5MB 上限，随机名存 upload/laity_sponsor/ */
	public static function uploadWechatQr($files, $actorUid) {
		if (empty($files) || !isset($files['error'])
			|| intval($files['error']) === UPLOAD_ERR_NO_FILE) {
			return self::err(lang('laity_sponsor_err_qr_no_file'));
		}
		if (intval($files['error']) !== UPLOAD_ERR_OK) {
			return self::err(lang('laity_sponsor_err_qr_save'));
		}
		if (intval($files['size']) > 5 * 1024 * 1024) {
			return self::err(lang('laity_sponsor_err_qr_size'));
		}
		$allowed = array('jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
			'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp');
		$ext = strtolower(pathinfo(strval($files['name']), PATHINFO_EXTENSION));
		if (!isset($allowed[$ext])) return self::err(lang('laity_sponsor_err_qr_type'));
		$info = @getimagesize($files['tmp_name']);
		if (!$info || !isset($info['mime']) || $info['mime'] !== $allowed[$ext]) {
			return self::err(lang('laity_sponsor_err_qr_invalid'));
		}
		$dir = self::qrDir();
		if (!is_dir($dir) && !@mkdir($dir, 0777, true)) {
			return self::err(lang('laity_sponsor_err_qr_save'));
		}
		$filename = 'wechat_' . date('YmdHis') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
		if (!@move_uploaded_file($files['tmp_name'], $dir . $filename)) {
			return self::err(lang('laity_sponsor_err_qr_save'));
		}
		$old = basename(strval(self::settings()['wechat_qr_file']));
		$saved = self::saveSettings(array('wechat_qr_file' => $filename, 'wechat_qr' => ''));
		if ($saved === false) {
			@unlink($dir . $filename);
			return self::err(lang('laity_sponsor_err_qr_save'));
		}
		if ($old !== '' && $old !== $filename && is_file($dir . $old)) @unlink($dir . $old);
		self::log(0, $actorUid, 'qr_upload', 0, 0, '管理员上传微信收款码图片');
		return array('ok' => true, 'message' => lang('laity_sponsor_qr_uploaded'),
			'qr_url' => self::qrImageUrl());
	}

	/** 删除收款码：上传图删文件，旧版链接一并清掉 */
	public static function deleteWechatQr($actorUid) {
		$old = basename(strval(self::settings()['wechat_qr_file']));
		$saved = self::saveSettings(array('wechat_qr_file' => '', 'wechat_qr' => ''));
		if ($saved === false) return self::err(lang('laity_sponsor_load_failed'));
		if ($old !== '' && is_file(self::qrDir() . $old)) @unlink(self::qrDir() . $old);
		self::log(0, $actorUid, 'qr_delete', 0, 0, '管理员删除微信收款码');
		return array('ok' => true, 'message' => lang('laity_sponsor_qr_deleted'), 'qr_url' => '');
	}

	// ---------- 后台统计 / 日志 ----------

	public static function adminStats() {
		$t = self::totals();
		$stats = array(
			'expense' => $t['expense'],
			'donation' => $t['donation'],
			'balance' => $t['balance'],
			'pending' => self::pendingCount(),
			'expense_count' => 0,
			'donation_count' => 0,
		);
		try {
			$stats['expense_count'] = intval(db_count('laity_sponsor_expenses'));
		} catch (Throwable $e) { }
		try {
			$stats['donation_count'] = intval(db_count('laity_sponsor_donations',
				array('status' => self::DON_PAID)));
		} catch (Throwable $e) { }
		return $stats;
	}

	public static function log($uid, $actorUid, $action, $refId, $amountCents, $detail) {
		try {
			db_create('laity_sponsor_logs', array(
				'uid' => intval($uid),
				'actor_uid' => intval($actorUid),
				'action' => strval($action),
				'ref_id' => intval($refId),
				'amount' => intval($amountCents),
				'detail' => self::cleanText($detail, 300),
				'ip' => isset($GLOBALS['longip']) ? intval($GLOBALS['longip']) : 0,
				'create_date' => time(),
			));
		} catch (Throwable $e) { /* 日志失败不阻塞主流程 */ }
	}

	public static function logLabel($action) {
		$map = array(
			'register' => 'laity_sponsor_log_register',
			'confirm' => 'laity_sponsor_log_confirm',
			'reject' => 'laity_sponsor_log_reject',
			'expense_save' => 'laity_sponsor_log_expense_save',
			'expense_delete' => 'laity_sponsor_log_expense_delete',
			'donation_save' => 'laity_sponsor_log_donation_save',
			'donation_delete' => 'laity_sponsor_log_donation_delete',
			'settings' => 'laity_sponsor_log_settings',
			'qr_upload' => 'laity_sponsor_log_qr',
			'qr_delete' => 'laity_sponsor_log_qr',
			'toggle' => 'laity_sponsor_log_toggle',
			// 旧金币版日志动作保留可读标签
			'sponsor' => 'laity_sponsor_log_register',
			'manual_save' => 'laity_sponsor_log_donation_save',
			'manual_delete' => 'laity_sponsor_log_donation_delete',
		);
		return lang(isset($map[$action]) ? $map[$action] : 'laity_sponsor_log_toggle');
	}

	public static function adminLogs($page, $pageSize) {
		$total = 0; $list = array();
		try {
			$total = intval(db_count('laity_sponsor_logs'));
			$offset = (max(1, intval($page)) - 1) * intval($pageSize);
			$rows = db_sql_find_prepared(
				'SELECT l.*, u.username AS actor_name, u.nickname AS actor_nick'
				. ' FROM ' . self::table('laity_sponsor_logs') . ' l'
				. ' LEFT JOIN ' . self::table('user') . ' u ON u.uid=l.actor_uid'
				. ' ORDER BY l.id DESC LIMIT ' . intval($pageSize) . ' OFFSET ' . $offset,
				array());
			if (is_array($rows)) $list = $rows;
		} catch (Throwable $e) { }
		return array('list' => $list, 'total' => $total);
	}
}
