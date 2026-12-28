<?php
!defined('DEBUG') AND exit('Access Denied.');

// wiki_music 音乐播放器服务：设置、短代码解析、网易云/酷我解析。
// 网易云按用户提供的 163 文件逻辑：先查 fee，非 VIP 走官方外链，
// VIP 依次尝试 byfuns、injahow Meting，最后回退官方外链。
// 酷我按用户提供的 kuwo 文件逻辑：DES 签名取播放地址、官方信息与歌词采集。
// 全部收进服务类经插件路由调用，不放可直达的 php 文件；ID 只接受纯数字，
// 外部返回的播放地址校验公网后才下发。直链不由服务端抓取。
class WikiMusicService {

	public static function defaults() {
		return array(
			'enabled' => 1,
			'src_song' => 1,
			'src_playlist' => 1,
			'src_kuwo' => 1,
			'src_mp3' => 1,
			'lyric' => 1,
			'autoplay' => 0,
			'groups' => array(), // 空 = 全部用户组可插入；管理员始终可以
		);
	}

	public static function settings() {
		$s = null;
		try { $s = function_exists('setting_get') ? setting_get('wiki_music') : null; } catch (Throwable $e) {}
		if (!is_array($s)) $s = array();
		$s = array_merge(self::defaults(), $s);
		foreach (array('enabled', 'src_song', 'src_playlist', 'src_kuwo', 'src_mp3', 'lyric', 'autoplay') as $k) {
			$s[$k] = !empty($s[$k]) ? 1 : 0;
		}
		$groups = array();
		if (isset($s['groups']) && is_array($s['groups'])) {
			foreach ($s['groups'] as $g) {
				$g = intval($g);
				if ($g > 0 && !in_array($g, $groups, true)) $groups[] = $g;
			}
		}
		$s['groups'] = $groups;
		unset($s['api_template']); // v1.4.1 起删除自定义 API，旧设置不再生效
		return $s;
	}

	public static function saveSettings($in) {
		$s = self::defaults();
		foreach (array('enabled', 'src_song', 'src_playlist', 'src_kuwo', 'src_mp3', 'lyric', 'autoplay') as $k) {
			$s[$k] = !empty($in[$k]) ? 1 : 0;
		}
		$groups = array();
		if (isset($in['groups']) && is_array($in['groups'])) {
			foreach ($in['groups'] as $g) {
				$g = intval($g);
				if ($g > 0 && !in_array($g, $groups, true)) $groups[] = $g;
			}
		}
		$s['groups'] = $groups;
		try {
			$r = setting_set('wiki_music', $s);
			if ($r === false) return false;
		} catch (Throwable $e) { return false; }
		return self::settings();
	}

	public static function types() {
		return array('song', 'playlist', 'kuwo', 'mp3');
	}

	public static function sourceEnabled($s, $type) {
		return !empty($s['enabled']) && !empty($s['src_' . $type]);
	}

	// 某用户组是否可插入音乐：未勾选任何组 = 全部可插入，管理员始终可以
	public static function groupAllowed($s, $gid) {
		$gid = intval($gid);
		if ($gid === 1) return true;
		if (empty($s['groups'])) return $gid > 0;
		return in_array($gid, $s['groups'], true);
	}

	// 从格式化正文中提取短代码（最多 3 个播放器），并把短代码从正文移除。
	// 短代码内也可以是分享链接/分享文案，统一经 normalizeInput 识别为规范值；
	// 识别出的实际来源未开启时不生成播放器。
	public static function extract($html, $s) {
		$items = array();
		if (!is_string($html) || $html === '' || strpos($html, '[') === false) {
			return array('html' => $html, 'items' => $items);
		}
		$pattern = '/\[(song|playlist|kuwo|mp3)\](.*?)\[\/\1\]/is';
		$html = preg_replace_callback($pattern, function ($m) use (&$items, $s) {
			$type = strtolower($m[1]);
			$value = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES, 'UTF-8'));
			$n = WikiMusicService::normalizeInput($type, $value);
			if (count($items) < 3 && !empty($n['ok']) && WikiMusicService::sourceEnabled($s, $n['type'])) {
				$items[] = array('type' => $n['type'], 'value' => $n['value']);
			}
			return '';
		}, $html);
		return array('html' => $html, 'items' => $items);
	}


	// 帖子列表标题音乐图标：请求内缓存，批量预取防 N+1。
	private static $musicThreadCache = array();
	private static $musicThreadLoaded = array();

	// 一次查询判断一批帖子主帖是否含可播放音乐（口径与帖内播放器一致：
	// 总开关、来源开关、作者用户组、短代码可识别）。
	public static function preloadMusicThreads($tids) {
		$need = array();
		foreach ((array)$tids as $tid) {
			$tid = intval($tid);
			if ($tid > 0 && empty(self::$musicThreadLoaded[$tid])) $need[$tid] = $tid;
		}
		if (!$need) return;
		foreach ($need as $tid) self::$musicThreadLoaded[$tid] = true;
		$s = self::settings();
		if (empty($s['enabled'])) return;
		global $db;
		$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
		$ids = array_values($need);
		$ph = implode(',', array_fill(0, count($ids), '?'));
		$likes = array();
		$params = $ids;
		// 短代码标签类型与实际来源可不一致（如 [song]酷我链接[/song] 按酷我判定），
		// 预筛必须覆盖全部标签类型，来源开关由 extract 按识别出的实际来源过滤，
		// 否则只关 song 开 kuwo 时帖内有播放器、标题却没音乐图标，口径不一致。
		foreach (self::types() as $type) {
			$likes[] = 'p.`message` LIKE ?';
			$params[] = '%[' . $type . ']%';
		}
		if (!$likes) return;
		try {
			$rows = db_sql_find_prepared(
				"SELECT p.`tid`, p.`message`, u.`gid` FROM `{$pre}post` p"
				. " LEFT JOIN `{$pre}user` u ON u.`uid`=p.`uid`"
				. " WHERE p.`isfirst`=1 AND p.`tid` IN ({$ph}) AND (" . implode(' OR ', $likes) . ")",
				$params);
		} catch (Throwable $e) { return; }
		foreach ((array)$rows as $r) {
			if (!isset($r['tid'], $r['message']) || !is_string($r['message'])) continue;
			if (!self::groupAllowed($s, isset($r['gid']) ? intval($r['gid']) : 0)) continue;
			$ex = self::extract($r['message'], $s);
			if (!empty($ex['items'])) self::$musicThreadCache[intval($r['tid'])] = true;
		}
	}

	public static function threadHasMusic($tid) {
		$tid = intval($tid);
		if (empty(self::$musicThreadLoaded[$tid])) self::preloadMusicThreads(array($tid));
		return !empty(self::$musicThreadCache[$tid]);
	}

	// 已确认含音乐的 tid 清单（置顶区无标题 hook，交给前端兜底插入）。
	public static function musicThreadIds() {
		return array_keys(self::$musicThreadCache);
	}

	public static function titleIconHtml() {
		$label = function_exists('lang') ? lang('wiki_music_has_music') : '含音乐';
		return '<i class="ti ti-music wiki-music-title-icon" title="' . esc_attr($label)
			. '" aria-label="' . esc_attr($label) . '" style="color:var(--bs-primary,#0d6efd);'
			. 'font-size:.95em;margin-left:.3rem;vertical-align:-.12em;flex-shrink:0"></i>';
	}

	// 统一识别入口（前端弹窗 JS 同口径镜像实现）：
	// 返回 array('ok'=>bool,'type'=>实际来源,'value'=>规范值,'error'=>语言键)
	// 纯数字 ID 最高优先级直接通过，绝不进入直链校验；粘贴分享链接/整段
	// 分享文案时自动提取，并按链接实际来源归类（与所选类型不一致时以链接为准）。
	public static function normalizeInput($type, $raw) {
		$type = in_array($type, self::types(), true) ? $type : 'song';
		$text = self::cleanInput($raw);
		if ($text === '') return self::normFail($type, 'wiki_music_empty_value');
		if (strlen($text) > 4000) return self::normFail($type, 'wiki_music_err_too_long');

		// 1) 纯 ID / 多 ID：数字与分隔符（逗号/中文逗号/顿号/分号/竖线/空格/换行）
		$ids = self::parseIdList($text);
		if ($ids !== null) {
			// MUSIC_ 前缀是酷我 ID，强制归酷我（与所选类型无关）
			if (preg_match('/MUSIC_/i', $text)) {
				if (count($ids) > 1) return self::normFail('kuwo', 'wiki_music_err_multiple_single');
				return self::normOk('kuwo', $ids[0]);
			}
			if ($type === 'mp3') return self::normFail($type, 'wiki_music_err_need_direct');
			if ($type === 'song') {
				if (count($ids) > 20) return self::normFail($type, 'wiki_music_err_too_many');
				return self::normOk('song', implode(',', $ids));
			}
			if (count($ids) > 1) return self::normFail($type, 'wiki_music_err_multiple_single');
			return self::normOk($type, $ids[0]);
		}

		// 2) 网易云短链（163cn.tv）：前端无法展开，规范化保存，服务端解析时展开判定
		if (preg_match('#(?:https?://)?163cn\.tv/([A-Za-z0-9]{4,32})#i', $text, $m)) {
			$t = ($type === 'playlist') ? 'playlist' : 'song';
			return self::normOk($t, 'https://163cn.tv/' . $m[1]);
		}

		// 3) 网易云歌单链接
		$pid = self::matchNetease($text, 'playlist');
		if ($pid !== '') return self::normOk('playlist', $pid);

		// 4) 网易云歌曲链接（可多条）
		$sids = self::matchNeteaseSongs($text);
		if (!empty($sids)) {
			if (count($sids) > 20) return self::normFail('song', 'wiki_music_err_too_many');
			return self::normOk('song', implode(',', $sids));
		}

		// 5) 酷我链接 / MUSIC_ 前缀 / rid= / musicId=
		$kid = self::matchKuwo($text);
		if ($kid !== '') return self::normOk('kuwo', $kid);

		// 6) 音乐直链：整段就是链接（可含中文/空格文件名），或分享文案中带音频后缀的链接
		$url = self::extractDirectUrl($text, $type === 'mp3');
		if ($url !== '') {
			$valid = self::validDirectUrl($url);
			if ($valid !== '') return self::normOk('mp3', $valid);
			return self::normFail('mp3', self::directUrlError($url));
		}
		if ($type === 'mp3') {
			if (preg_match('#^https?://#i', $text)) return self::normFail('mp3', self::directUrlError($text));
			return self::normFail('mp3', 'wiki_music_err_need_direct');
		}

		// 专辑/歌手/节目等网易云链接不是歌曲/歌单，不能落入 id= 兜底误判
		if (preg_match('#(?:music\.163\.com|y\.music\.163\.com)[^\s]*?/(?:album|artist|program|mv|djradio|radio)(?:/|\?|\#)#i', $text)) {
			return self::normFail($type, 'wiki_music_err_no_' . $type . '_id');
		}
		// 7) 兜底：文案里散落的 id=数字（无域名特征时按所选类型）
		if (preg_match_all('/(?:^|[?&#\s])id=(\d{1,20})/i', $text, $mm) && !empty($mm[1])) {
			$found = array();
			foreach ($mm[1] as $id) if (!in_array($id, $found, true)) $found[] = $id;
			if ($type === 'song') return self::normOk('song', implode(',', array_slice($found, 0, 20)));
			if (count($found) > 1) return self::normFail($type, 'wiki_music_err_multiple_single');
			return self::normOk($type, $found[0]);
		}

		return self::normFail($type, 'wiki_music_err_no_' . $type . '_id');
	}

	private static function normOk($type, $value) {
		return array('ok' => true, 'type' => $type, 'value' => $value, 'error' => '');
	}
	private static function normFail($type, $error) {
		return array('ok' => false, 'type' => $type, 'value' => '', 'error' => $error);
	}

	// 清洗输入：实体解码、全角数字/标点转半角、去零宽字符与包裹引号
	private static function cleanInput($raw) {
		$text = html_entity_decode((string)$raw, ENT_QUOTES, 'UTF-8');
		$text = str_replace(array("\xE2\x80\x8B", "\xE2\x80\x8C", "\xE2\x80\x8D", "\xEF\xBB\xBF"), '', $text);
		$fw = array('０'=>'0','１'=>'1','２'=>'2','３'=>'3','４'=>'4','５'=>'5','６'=>'6','７'=>'7','８'=>'8','９'=>'9',
			'：'=>':','／'=>'/','？'=>'?','＝'=>'=','＆'=>'&','＃'=>'#','．'=>'.','－'=>'-','＿'=>'_','％'=>'%');
		$text = strtr($text, $fw);
		$text = trim($text);
		$text = preg_replace('/^[\s"\'“”‘’《》「」【】<>]+|[\s"\'“”‘’《》「」【】<>]+$/u', '', $text);
		return trim($text);
	}

	// 整段都是 ID 列表才返回数组，否则 null。分隔符：, ， 、 ; ； | 空格 换行
	private static function parseIdList($text) {
		if (!preg_match('/^(?:MUSIC_)?\d{1,20}(?:[\s,，、;；|]+(?:MUSIC_)?\d{1,20})*[\s,，、;；|]*$/i', $text)) return null;
		preg_match_all('/\d{1,20}/', $text, $mm);
		$ids = array();
		foreach ($mm[0] as $id) if (!in_array($id, $ids, true)) $ids[] = $id;
		return $ids;
	}

	private static function matchNetease($text, $kind) {
		$host = '(?:music\.163\.com|y\.music\.163\.com)';
		if (preg_match('#' . $host . '(?:/m)?(?:/\#)?/' . $kind . '(?:/(\d{1,20})|[/?\#][^\s]*?[?&\#]id=(\d{1,20}))#i', $text, $m)) {
			return !empty($m[1]) ? $m[1] : $m[2];
		}
		if (preg_match('#' . $host . '[^\s]*?[\#/]' . $kind . '\?id=(\d{1,20})#i', $text, $m)) return $m[1];
		return '';
	}

	private static function matchNeteaseSongs($text) {
		$found = array();
		$host = '(?:music\.163\.com|y\.music\.163\.com)';
		if (preg_match_all('#' . $host . '(?:/m)?(?:/\#)?/song(?:/(\d{1,20})|[/?\#][^\s]*?[?&\#]id=(\d{1,20}))#i', $text, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
			foreach ($mm as $m) {
				$id = !empty($m[1][0]) ? $m[1][0] : (isset($m[2][0]) ? $m[2][0] : '');
				if ($id !== '') $found[] = array($m[0][1], $id);
			}
		}
		if (preg_match_all('#' . $host . '[^\s]*?[\#/]song\?id=(\d{1,20})#i', $text, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
			foreach ($mm as $m) $found[] = array($m[0][1], $m[1][0]);
		}
		usort($found, function ($a, $b) { return $a[0] - $b[0]; });
		$ids = array();
		foreach ($found as $f) if (!in_array($f[1], $ids, true)) $ids[] = $f[1];
		return $ids;
	}

	private static function matchKuwo($text) {
		if (preg_match('#kuwo\.cn[^\s]*?/play_detail/(\d{1,20})#i', $text, $m)) return $m[1];
		if (preg_match('#kuwo\.cn[^\s]*?[?&\#](?:musicId|rid|sourceId)=(?:MUSIC_)?(\d{1,20})#i', $text, $m)) return $m[1];
		if (preg_match('/\bMUSIC_(\d{1,20})\b/i', $text, $m)) return $m[1];
		if (preg_match('/(?:^|[?&#\s])(?:musicId|rid)=(?:MUSIC_)?(\d{1,20})/i', $text, $m)) return $m[1];
		return '';
	}

	// 提取直链：所选直链时整段按链接处理（允许中文/空格文件名）；
	// 其他类型只认文案中带音频后缀的链接，避免把普通网页误判为直链。
	private static function extractDirectUrl($text, $forceDirect) {
		if (preg_match('#^https?://#i', $text)) {
			$url = trim($text);
			// 整段链接后跟分享文案（空格+中文说明且链接已完整）时截取链接部分；
			// 文件名含空格/中文时整段保留，由 validDirectUrl 编码。
			if (preg_match('#^(https?://\S+\.(?:mp3|mp4|m4a|aac|ogg|oga|wav|flac)(?:\?\S*)?)\s+\S#i', $url, $m)) $url = $m[1];
			if ($forceDirect || preg_match('/\.(mp3|mp4|m4a|aac|ogg|oga|wav|flac)(?:[?#]|$)/i', $url)
				|| preg_match('/[?&][^=\s]+=[^&\s]*\.(mp3|mp4|m4a|aac|ogg|oga|wav|flac)(?:&|$)/i', $url)) {
				return rtrim($url, "。；：！？）】》\"'");
			}
			return '';
		}
		if (preg_match('#https?://[^\s<>"\']+\.(?:mp3|mp4|m4a|aac|ogg|oga|wav|flac)(?:\?[^\s<>"\']*)?#i', $text, $m)) {
			return rtrim($m[0], "。；：！？）】》\"'");
		}
		return '';
	}

	private static function directUrlError($url) {
		$host = strtolower(trim((string)parse_url(trim((string)$url), PHP_URL_HOST), '[]'));
		if ($host === 'localhost' || substr($host, -6) === '.local' || substr($host, -9) === '.internal'
			|| substr($host, -8) === '.invalid'
			|| (filter_var($host, FILTER_VALIDATE_IP)
				&& !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))) {
			return 'wiki_music_err_private_direct';
		}
		return 'wiki_music_err_bad_direct';
	}

	public static function validValue($type, $value) {
		$n = self::normalizeInput($type, $value);
		return !empty($n['ok']);
	}

	public static function parseIds($value, $max) {
		$ids = self::parseIdList(self::cleanInput($value));
		if ($ids === null) {
			$n = self::normalizeInput('song', $value);
			if (empty($n['ok']) || $n['type'] !== 'song') return array();
			$ids = explode(',', $n['value']);
		}
		return array_slice($ids, 0, $max);
	}

	// 音乐直链校验与规范化：仅 http/https、拒绝本机/内网字面地址与危险协议；
	// 路径含中文/空格时逐段编码，查询参数原样保留（空格/中文编码）。
	// 后缀可在路径或查询参数中；无后缀直链也接受（用户已明确选直链时）。
	public static function validDirectUrl($url) {
		$url = trim((string)$url);
		if ($url === '' || strlen($url) > 2000) return '';
		if (!preg_match('#^https?://#i', $url)) return '';
		$parts = parse_url($url);
		if (!$parts || empty($parts['host'])) return '';
		if (isset($parts['user']) || isset($parts['pass'])) return '';
		$host = strtolower(trim($parts['host'], '[]'));
		if ($host === 'localhost' || substr($host, -6) === '.local' || substr($host, -9) === '.internal'
			|| substr($host, -8) === '.invalid') return '';
		if (filter_var($host, FILTER_VALIDATE_IP)) {
			if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return '';
		} elseif (preg_match('/^[0-9.]+$/', $host) || preg_match('/^0x[0-9a-f.]+$/i', $host)
			|| preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))+$/i', $host)) {
			// 127.1 / 0177.0.0.1 / 0x7f.0.0.1 等非规范 IP 浏览器会规范化为本机地址，拒绝
			return '';
		} elseif (strpos($host, '.') === false || !preg_match('/^[a-z0-9\-\.]+$/', $host)) {
			return '';
		}
		$path = isset($parts['path']) ? $parts['path'] : '/';
		$segs = explode('/', $path);
		foreach ($segs as $i => $seg) {
			if ($seg === '') continue;
			$segs[$i] = rawurlencode(rawurldecode($seg));
		}
		$out = strtolower($parts['scheme']) . '://' . $host;
		if (!empty($parts['port'])) $out .= ':' . intval($parts['port']);
		$out .= implode('/', $segs);
		if (isset($parts['query']) && $parts['query'] !== '') {
			$q = preg_replace_callback('/[^\x21-\x7E]/', function ($m) { return rawurlencode($m[0]); }, $parts['query']);
			$out .= '?' . str_replace(' ', '%20', $q);
		}
		return $out;
	}

	// 解析为播放器曲目列表；失败返回空数组。结果缓存，失败短缓存防打爆外部接口。
	// 入参先经 normalizeInput 归类，实际来源未开启时不解析。
	public static function resolve($type, $value, $s) {
		$n = self::normalizeInput($type, $value);
		if (empty($n['ok'])) return array();
		$type = $n['type'];
		$value = $n['value'];
		// 网易云短链展开后再判定实际来源（歌曲/歌单）
		if (preg_match('#^https://163cn\.tv/[A-Za-z0-9]{4,32}$#', $value)) {
			$expanded = self::expand163ShortLink($value);
			if ($expanded === '') return array();
			$n2 = self::normalizeInput($type, $expanded);
			if (empty($n2['ok']) || ($n2['type'] !== 'song' && $n2['type'] !== 'playlist')) return array();
			$type = $n2['type'];
			$value = $n2['value'];
		}
		if (!self::sourceEnabled($s, $type)) return array();
		if ($type === 'mp3') {
			return array(array(
				'name' => '', 'artist' => 'MP3',
				'url' => $value, 'cover' => '', 'lrc' => '',
			));
		}
		$cache_key = 'wiki_music143_' . $type . '_' . md5($value . '|' . (!empty($s['lyric']) ? '1' : '0'));
		try {
			$cached = function_exists('cache_get') ? cache_get($cache_key) : null;
			if (is_array($cached) && isset($cached['tracks'])) return $cached['tracks'];
		} catch (Throwable $e) {}
		$tracks = array();
		try {
			if ($type === 'song') $tracks = self::resolveNeteaseSongs(self::parseIds($value, 20), !empty($s['lyric']));
			elseif ($type === 'playlist') $tracks = self::resolveNeteasePlaylist(trim($value));
			elseif ($type === 'kuwo') $tracks = self::resolveKuwo(trim($value), !empty($s['lyric']));
		} catch (Throwable $e) { $tracks = array(); }
		// 降级结果（详情接口瞬时失败：歌名变 ID xxx / 无封面）只短缓存，防故障被缓存 6 小时
		$degraded = false;
		foreach ($tracks as $t) {
			if (preg_match('/^ID \d+$/', isset($t['name']) ? $t['name'] : '') || empty($t['cover'])) { $degraded = true; break; }
		}
		try {
			if (function_exists('cache_set')) cache_set($cache_key, array('tracks' => $tracks), ($tracks && !$degraded) ? 21600 : 300);
		} catch (Throwable $e) {}
		return $tracks;
	}



	/* ---- 网易云 VIP 解析链（用户 163 文件逻辑） ---- */

	// 公网 URL 校验：返回 '' 合法，否则 'bad'/'private'。域名解析结果含
	// 内网/保留地址即拒绝，防外部接口返回地址把播放器指向内网。
	private static function publicUrlError($url) {
		$url = trim((string)$url);
		if ($url === '' || strlen($url) > 2000) return 'bad';
		if (!preg_match('#^https?://#i', $url)) return 'bad';
		$parts = parse_url($url);
		if (!$parts || empty($parts['host'])) return 'bad';
		if (isset($parts['user']) || isset($parts['pass'])) return 'bad';
		$host = strtolower(trim($parts['host'], '[]'));
		if ($host === 'localhost' || substr($host, -6) === '.local' || substr($host, -9) === '.internal'
			|| substr($host, -8) === '.invalid' || substr($host, -5) === '.home'
			|| substr($host, -4) === '.lan') return 'private';
		if (filter_var($host, FILTER_VALIDATE_IP)) {
			return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
				? '' : 'private';
		}
		if (strpos($host, '.') === false || !preg_match('/^[a-z0-9\-\.]+$/', $host)) return 'bad';
		$ips = array();
		$v4 = @gethostbynamel($host);
		if (is_array($v4)) $ips = array_merge($ips, $v4);
		if (function_exists('dns_get_record')) {
			$aaaa = @dns_get_record($host, DNS_AAAA);
			if (is_array($aaaa)) foreach ($aaaa as $r) if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
		}
		foreach ($ips as $ip) {
			if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
				return 'private';
			}
		}
		return '';
	}

	// 抓取写死的第三方解析接口：不跟随跳转（Location 本身可能就是播放地址），
	// TLS 校验开启，超时 5 秒与体积封顶。返回 array('body'=>,'location'=>)
	private static function fetchExternal($url) {
		$out = array('body' => '', 'location' => '');
		if (self::publicUrlError($url) !== '') return $out;
		$headers = array('Accept: application/json, text/plain, */*',
			'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36');
		if (function_exists('curl_init')) {
			$ch = curl_init($url);
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
			curl_setopt($ch, CURLOPT_TIMEOUT, 5);
			curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
			curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
			curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
			curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
			curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
			curl_setopt($ch, CURLOPT_HEADER, true);
			$resp = curl_exec($ch);
			$hsize = intval(curl_getinfo($ch, CURLINFO_HEADER_SIZE));
			curl_close($ch);
			if ($resp === false) return $out;
			$head = substr($resp, 0, $hsize);
			$out['body'] = substr($resp, $hsize);
			if (preg_match('/^Location:\s*(\S+)/mi', $head, $m)) $out['location'] = trim($m[1]);
		} else {
			$ctx = stream_context_create(array(
				'http' => array('timeout' => 5, 'follow_location' => 0, 'ignore_errors' => true,
					'header' => implode("\r\n", $headers)),
				'ssl' => array('verify_peer' => true, 'verify_peer_name' => true),
			));
			$body = @file_get_contents($url, false, $ctx);
			if ($body !== false) $out['body'] = $body;
			if (!empty($http_response_header) && is_array($http_response_header)) {
				foreach ($http_response_header as $h) {
					if (preg_match('/^Location:\s*(\S+)/i', $h, $m)) { $out['location'] = trim($m[1]); break; }
				}
			}
		}
		if (strlen($out['body']) > 262144) $out['body'] = substr($out['body'], 0, 262144);
		return $out;
	}

	// 外部接口返回的播放地址：只接受公网 http/https 直链
	private static function externalPlayUrl($candidate) {
		$candidate = trim((string)$candidate);
		if (strpos($candidate, 'http') !== 0) return '';
		if (self::publicUrlError($candidate) !== '') return '';
		// 网易云 CDN 支持 https，避免 https 站点下 http 音频被浏览器拦截
		if (preg_match('#^http://[^/]*\.music\.126\.net/#i', $candidate)) {
			$candidate = 'https://' . substr($candidate, 7);
		}
		return self::validDirectUrl($candidate);
	}

	// 网易云播放地址（163 文件逻辑）：fee==1 为 VIP 歌曲。
	// 非 VIP 直接官方外链；VIP 先 byfuns（返回纯文本 URL 或跳转），
	// 再 injahow Meting（JSON 的 url 字段），都失败回退官方外链（试听）。
	private static function neteasePlayUrl($id, $fee) {
		$id = preg_replace('/\D+/', '', (string)$id);
		$official = self::neteaseOuterUrl($id);
		if (intval($fee) !== 1) return $official;
		$r = self::fetchExternal('https://www.byfuns.top/api/1/?id=' . $id);
		$url = self::externalPlayUrl($r['location'] !== '' ? $r['location'] : $r['body']);
		if ($url !== '') return $url;
		$r = self::fetchExternal('https://api.injahow.cn/meting/?type=url&id=' . $id);
		$url = self::externalPlayUrl($r['location']);
		if ($url !== '') return $url;
		$data = json_decode($r['body'], true);
		if (is_array($data) && !empty($data['url'])) {
			$url = self::externalPlayUrl($data['url']);
			if ($url !== '') return $url;
		}
		return $official;
	}

	// 展开 163cn.tv 短链：只请求写死域名、不跟随跳转，只接受跳回网易云的 Location
	private static function expand163ShortLink($url) {
		if (!preg_match('#^https://163cn\.tv/[A-Za-z0-9]{4,32}$#', $url)) return '';
		$location = '';
		if (function_exists('curl_init')) {
			$ch = curl_init($url);
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
			curl_setopt($ch, CURLOPT_NOBODY, true);
			curl_setopt($ch, CURLOPT_TIMEOUT, 4);
			curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
			curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
			curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
			curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
			curl_setopt($ch, CURLOPT_HEADER, true);
			$resp = curl_exec($ch);
			curl_close($ch);
			if (is_string($resp) && preg_match('/^Location:\s*(\S+)/mi', $resp, $m)) $location = trim($m[1]);
		} else {
			$ctx = stream_context_create(array(
				'http' => array('timeout' => 4, 'follow_location' => 0, 'ignore_errors' => true, 'method' => 'HEAD'),
				'ssl' => array('verify_peer' => true, 'verify_peer_name' => true),
			));
			@file_get_contents($url, false, $ctx);
			if (!empty($http_response_header) && is_array($http_response_header)) {
				foreach ($http_response_header as $h) {
					if (preg_match('/^Location:\s*(\S+)/i', $h, $m)) { $location = trim($m[1]); break; }
				}
			}
		}
		if ($location === '') return '';
		$host = strtolower((string)parse_url($location, PHP_URL_HOST));
		if ($host !== 'music.163.com' && $host !== 'y.music.163.com') return '';
		return $location;
	}

	private static function neteaseOuterUrl($id) {
		return 'https://music.163.com/song/media/outer/url?id=' . $id . '.mp3';
	}

	private static function resolveNeteaseSongs($ids, $withLyric) {
		if (empty($ids)) return array();
		$url = 'https://music.163.com/api/song/detail/?id=' . $ids[0] . '&ids=%5B' . implode('%2C', $ids) . '%5D';
		$data = self::fetchJson($url, array('Referer: https://music.163.com/'));
		$songs = (isset($data['songs']) && is_array($data['songs'])) ? $data['songs'] : array();
		$byId = array();
		foreach ($songs as $song) {
			if (isset($song['id'])) $byId[(string)$song['id']] = $song;
		}
		$tracks = array();
		foreach ($ids as $id) {
			$song = isset($byId[$id]) ? $byId[$id] : null;
			$artists = array();
			if ($song && !empty($song['artists']) && is_array($song['artists'])) {
				foreach ($song['artists'] as $a) if (!empty($a['name'])) $artists[] = $a['name'];
			}
			$cover = '';
			if ($song && !empty($song['album']['picUrl'])) $cover = self::httpsUrl($song['album']['picUrl']);
			$lrc = '';
			if ($withLyric) $lrc = self::neteaseLyric($id);
			$tracks[] = array(
				'name' => ($song && !empty($song['name'])) ? (string)$song['name'] : ('ID ' . $id),
				'artist' => $artists ? implode(' / ', $artists) : '',
				'url' => self::neteasePlayUrl($id, ($song && isset($song['fee'])) ? $song['fee'] : 0),
				'cover' => $cover,
				'lrc' => $lrc,
			);
		}
		return $tracks;
	}

	// 歌单懒加载单曲歌词入口（路由 music-lyric 调用，带缓存）
	public static function neteaseLyricById($id) {
		$id = preg_replace('/\D+/', '', (string)$id);
		if ($id === '') return '';
		$cache_key = 'wiki_music143_lrc_' . $id;
		try {
			$cached = function_exists('cache_get') ? cache_get($cache_key) : null;
			if (is_string($cached)) return $cached;
		} catch (Throwable $e) {}
		$lrc = self::neteaseLyric($id);
		try {
			if (function_exists('cache_set')) cache_set($cache_key, $lrc, $lrc !== '' ? 21600 : 300);
		} catch (Throwable $e) {}
		return $lrc;
	}

	private static function neteaseLyric($id) {
		$data = self::fetchJson('https://music.163.com/api/song/lyric?id=' . $id . '&lv=1&kv=1&tv=-1',
			array('Referer: https://music.163.com/', 'Cookie: appver=1.5.0.75771;'));
		$lrc = isset($data['lrc']['lyric']) ? (string)$data['lrc']['lyric'] : '';
		if (strlen($lrc) > 60000) {
			// 按行截断，不切碎 UTF-8 字符（切碎会让 JSON 编码整包失败）
			$cut = strrpos(substr($lrc, 0, 60000), "\n");
			$lrc = $cut !== false ? substr($lrc, 0, $cut) : '';
		}
		return $lrc;
	}

	private static function resolveNeteasePlaylist($id) {
		$data = self::fetchJson('https://music.163.com/api/playlist/detail?id=' . $id,
			array('Referer: https://music.163.com/'), 4194304);
		$list = array();
		if (isset($data['result']['tracks']) && is_array($data['result']['tracks'])) $list = $data['result']['tracks'];
		elseif (isset($data['playlist']['tracks']) && is_array($data['playlist']['tracks'])) $list = $data['playlist']['tracks'];
		$tracks = array();
		$deadline = time() + 12;
		foreach ($list as $song) {
			if (empty($song['id'])) continue;
			$artists = array();
			$raw = !empty($song['artists']) ? $song['artists'] : (isset($song['ar']) ? $song['ar'] : array());
			if (is_array($raw)) foreach ($raw as $a) if (!empty($a['name'])) $artists[] = $a['name'];
			$cover = '';
			if (!empty($song['album']['picUrl'])) $cover = self::httpsUrl($song['album']['picUrl']);
			elseif (!empty($song['al']['picUrl'])) $cover = self::httpsUrl($song['al']['picUrl']);
			$tracks[] = array(
				// 带 id 供前端切歌时懒加载该曲歌词（歌单不预抓上百首歌词）
				'id' => (string)$song['id'],
				'name' => !empty($song['name']) ? (string)$song['name'] : ('ID ' . $song['id']),
				'artist' => implode(' / ', $artists),
				// 总时长预算：超时后 VIP 曲目先用官方外链，防逐首串行解析把请求拖到网关超时
				'url' => time() > $deadline ? self::neteaseOuterUrl((string)$song['id']) : self::neteasePlayUrl((string)$song['id'], isset($song['fee']) ? $song['fee'] : 0),
				'cover' => $cover,
				'lrc' => '',
			);
			if (count($tracks) >= 100) break;
		}
		return $tracks;
	}

	private static function kuwoHeaders() {
		// kuwo 文件同款请求头
		return array(
			'User-Agent: Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/110.0.0.0 Safari/537.36 Edg/110.0.1587.50',
			'csrf: 96Y8RG5X3X64',
			'Referer: https://www.kuwo.cn',
		);
	}

	private static function resolveKuwo($rid, $withLyric) {
		$rid = preg_replace('/\D+/', '', (string)$rid);
		if ($rid === '') return array();
		$info = self::fetchJson('https://wapi.kuwo.cn/api/www/share/itemInfo?source=15&sourceId=' . urlencode($rid),
			self::kuwoHeaders());
		$name = isset($info['data']['songName']) ? (string)$info['data']['songName'] : '';
		$artist = isset($info['data']['artistName']) ? (string)$info['data']['artistName'] : '';
		$pic = isset($info['data']['pic']) ? self::httpsUrl($info['data']['pic']) : '';
		$url = self::kuwoPlayUrl($rid);
		if ($url === '') return array();
		$lrc = $withLyric ? self::kuwoLyric($rid) : '';
		return array(array(
			'name' => $name !== '' ? $name : ('ID ' . $rid),
			'artist' => $artist,
			'url' => $url,
			'cover' => $pic,
			'lrc' => $lrc,
		));
	}

	private static function kuwoLyric($rid) {
		$data = self::fetchJson('https://www.kuwo.cn/newh5/singles/songinfoandlrc?musicId=' . urlencode($rid),
			self::kuwoHeaders());
		$lrc = '';
		if (isset($data['data']['lrclist']) && is_array($data['data']['lrclist'])) {
			foreach ($data['data']['lrclist'] as $row) {
				if (!isset($row['time'], $row['lineLyric'])) continue;
				// kuwo 文件同款时间格式 [mm:ss.xx]；百分秒四舍五入不截断，
				// 截断会让每行系统性早到最多 10ms（浮点误差时更明显）
				$cs = intval(round(floatval($row['time']) * 100));
				if ($cs < 0) $cs = 0;
				$min = intval(floor($cs / 6000));
				$sec2 = intval(floor(($cs % 6000) / 100));
				$ms = sprintf('%02d', $cs % 100);
				$lrc .= sprintf("[%02d:%02d.%s]%s\n", $min, $sec2, $ms, (string)$row['lineLyric']);
				if (strlen($lrc) > 60000) break;
			}
		}
		return $lrc;
	}

	// 酷我播放地址：原包的请求签名算法，收进类内，不再污染全局变量
	private static function kuwoPlayUrl($rid) {
		$will = 'user=0&android_id=0&prod=kwplayer_ar_8.5.5.0&corp=kuwo&newver=3&vipver=8.5.5.0'
			. '&source=kwplayer_ar_8.5.5.0_apk_keluze.apk&p2p=1&notrace=0&type=convert_url2&br=320kmp3'
			. '&format=mp3&sig=0&rid=' . $rid . '&priority=bitrate&loginUid=0&network=WIFI&loginSid=0&mode=download';
		$req = 'https://mobi.kuwo.cn/mobi.s?f=kuwo&q=' . urlencode(self::kuwoBase64Encrypt($will));
		$body = self::fetchText($req, self::kuwoHeaders());
		if ($body === '' || !preg_match('/url=(.*?)\s/', $body, $m)) return '';
		$url = trim($m[1]);
		$url = preg_replace('/\?.*$/', '', $url);
		$url = str_replace('http:', 'https:', $url);
		$url = str_replace('.sycdn', '-sycdn', $url);
		$host = strtolower((string)parse_url($url, PHP_URL_HOST));
		if ($host === '' || !preg_match('/(^|\.)kuwo\.cn$/', $host)) return '';
		return $url;
	}

	private static function httpsUrl($url) {
		$url = trim((string)$url);
		if (strpos($url, 'http://') === 0) $url = 'https://' . substr($url, 7);
		if (!preg_match('#^https://#i', $url)) return '';
		return $url;
	}

	// 固定官方接口抓取：TLS 校验开启、不跟随跳转、超时与体积封顶
	private static function fetchText($url, $headers = array(), $limit = 1048576) {
		if (!preg_match('#^https://#i', $url)) return '';
		$hasUa = false;
		foreach ($headers as $h) if (stripos($h, 'User-Agent:') === 0) $hasUa = true;
		if (!$hasUa) $headers[] = 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';
		$body = '';
		if (function_exists('curl_init')) {
			$ch = curl_init($url);
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
			curl_setopt($ch, CURLOPT_TIMEOUT, 4);
			curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
			curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
			curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
			curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
			curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
			$body = curl_exec($ch);
			$code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
			curl_close($ch);
			if ($body === false || $code < 200 || $code >= 300) return '';
		} else {
			$ctx = stream_context_create(array(
				'http' => array('timeout' => 4, 'follow_location' => 0, 'header' => implode("\r\n", $headers)),
				'ssl' => array('verify_peer' => true, 'verify_peer_name' => true),
			));
			$body = @file_get_contents($url, false, $ctx);
			if ($body === false) return '';
		}
		return strlen($body) > $limit ? substr($body, 0, $limit) : $body;
	}

	private static function fetchJson($url, $headers = array(), $limit = 1048576) {
		$body = self::fetchText($url, $headers, $limit);
		if ($body === '') return array();
		$data = json_decode($body, true);
		return is_array($data) ? $data : array();
	}

	/* ---- 酷我请求签名（DES 变体，原包算法） ---- */
	private static $kwE = array(31,0,1,2,3,4,-1,-1,3,4,5,6,7,8,-1,-1,7,8,9,10,11,12,-1,-1,11,12,13,14,15,16,-1,-1,15,16,17,18,19,20,-1,-1,19,20,21,22,23,24,-1,-1,23,24,25,26,27,28,-1,-1,27,28,29,30,31,30,-1,-1);
	private static $kwIP = array(57,49,41,33,25,17,9,1,59,51,43,35,27,19,11,3,61,53,45,37,29,21,13,5,63,55,47,39,31,23,15,7,56,48,40,32,24,16,8,0,58,50,42,34,26,18,10,2,60,52,44,36,28,20,12,4,62,54,46,38,30,22,14,6);
	private static $kwIP1 = array(39,7,47,15,55,23,63,31,38,6,46,14,54,22,62,30,37,5,45,13,53,21,61,29,36,4,44,12,52,20,60,28,35,3,43,11,51,19,59,27,34,2,42,10,50,18,58,26,33,1,41,9,49,17,57,25,32,0,40,8,48,16,56,24);
	private static $kwLs = array(1,1,2,2,2,2,2,2,1,2,2,2,2,2,2,1);
	private static $kwLsMask = array(0, 0x100001, 0x300003);
	private static $kwP = array(15,6,19,20,28,11,27,16,0,14,22,25,4,17,30,9,1,7,23,13,31,26,2,8,18,12,29,5,21,10,3,24);
	private static $kwPC1 = array(56,48,40,32,24,16,8,0,57,49,41,33,25,17,9,1,58,50,42,34,26,18,10,2,59,51,43,35,62,54,46,38,30,22,14,6,61,53,45,37,29,21,13,5,60,52,44,36,28,20,12,4,27,19,11,3);
	private static $kwPC2 = array(13,16,10,23,0,4,-1,-1,2,27,14,5,20,9,-1,-1,22,18,11,3,25,7,-1,-1,15,6,26,19,12,1,-1,-1,40,51,30,36,46,54,-1,-1,29,39,50,44,32,47,-1,-1,43,48,38,55,33,52,-1,-1,45,41,49,35,28,31,-1,-1);
	private static $kwSBox = array(
		array(14,4,3,15,2,13,5,3,13,14,6,9,11,2,0,5,4,1,10,12,15,6,9,10,1,8,12,7,8,11,7,0,0,15,10,5,14,4,9,10,7,8,12,3,13,1,3,6,15,12,6,11,2,9,5,0,4,2,11,14,1,7,8,13),
		array(15,0,9,5,6,10,12,9,8,7,2,12,3,13,5,2,1,14,7,8,11,4,0,3,14,11,13,6,4,1,10,15,3,13,12,11,15,3,6,0,4,10,1,7,8,4,11,14,13,8,0,6,2,15,9,5,7,1,10,12,14,2,5,9),
		array(10,13,1,11,6,8,11,5,9,4,12,2,15,3,2,14,0,6,13,1,3,15,4,10,14,9,7,12,5,0,8,7,13,1,2,4,3,6,12,11,0,13,5,14,6,8,15,2,7,10,8,15,4,9,11,5,9,0,14,3,10,7,1,12),
		array(7,10,1,15,0,12,11,5,14,9,8,3,9,7,4,8,13,6,2,1,6,11,12,2,3,0,5,14,10,13,15,4,13,3,4,9,6,10,1,12,11,0,2,5,0,13,14,2,8,15,7,4,15,1,10,7,5,6,12,11,3,8,9,14),
		array(2,4,8,15,7,10,13,6,4,1,3,12,11,7,14,0,12,2,5,9,10,13,0,3,1,11,15,5,6,8,9,14,14,11,5,6,4,1,3,10,2,12,15,0,13,2,8,5,11,8,0,15,7,14,9,4,12,7,10,9,1,13,6,3),
		array(12,9,0,7,9,2,14,1,10,15,3,4,6,12,5,11,1,14,13,0,2,8,7,13,15,5,4,10,8,3,11,6,10,4,6,11,7,9,0,6,4,2,13,1,9,15,3,8,15,3,1,14,12,5,11,0,2,12,14,7,5,10,8,13),
		array(4,1,3,10,15,12,5,0,2,11,9,6,8,7,6,9,11,4,12,15,0,3,10,5,14,13,7,8,13,14,1,2,13,6,14,9,4,1,2,14,11,13,5,0,1,10,8,3,0,11,3,5,9,4,15,2,7,8,12,15,10,7,6,12),
		array(13,7,10,0,6,9,5,15,8,4,3,10,11,14,12,5,2,11,9,6,15,12,0,3,4,1,14,13,1,2,7,8,1,2,12,15,10,4,0,3,13,14,6,9,7,8,9,6,15,1,5,12,3,10,14,5,8,7,11,0,4,13,2,11),
	);

	private static function kwMask($i) {
		// 2^i，i 到 63（PHP 64 位整数，最高位为符号位与原算法一致）
		return $i >= 63 ? PHP_INT_MIN : (1 << $i);
	}

	private static function kwBitTransform($arr, $n, $l) {
		$l2 = 0;
		for ($i = 0; $i < $n; $i++) {
			if ($arr[$i] < 0 || ($l & self::kwMask($arr[$i])) == 0) continue;
			$l2 |= self::kwMask($i);
		}
		return $l2;
	}

	private static function kwDes64($longs, $l) {
		$out = self::kwBitTransform(self::$kwIP, 64, $l);
		$pSource = array(0xFFFFFFFF & $out, (-4294967296 & $out) >> 32);
		for ($i = 0; $i < 16; $i++) {
			$R = self::kwBitTransform(self::$kwE, 64, $pSource[1]);
			$R ^= $longs[$i];
			$pR = array();
			for ($j = 0; $j < 8; $j++) $pR[$j] = 255 & ($R >> ($j * 8));
			$SOut = 0;
			for ($sbi = 7; $sbi >= 0; $sbi--) {
				$SOut <<= 4;
				$SOut |= self::$kwSBox[$sbi][$pR[$sbi]];
			}
			$R = self::kwBitTransform(self::$kwP, 32, $SOut);
			$L = $pSource[0];
			$pSource[0] = $pSource[1];
			$pSource[1] = $L ^ $R;
		}
		$pSource = array_reverse($pSource);
		$out = (-4294967296 & ($pSource[1] << 32)) | (0xFFFFFFFF & $pSource[0]);
		return self::kwBitTransform(self::$kwIP1, 64, $out);
	}

	private static function kwSubKeys($l, &$longs) {
		$l2 = self::kwBitTransform(self::$kwPC1, 56, $l);
		for ($i = 0; $i < 16; $i++) {
			$shift = self::$kwLs[$i];
			$l2 = (($l2 & self::$kwLsMask[$shift]) << (28 - $shift))
				| (($l2 & ~self::$kwLsMask[$shift]) >> $shift);
			$longs[$i] = self::kwBitTransform(self::$kwPC2, 64, $l2);
		}
	}

	private static function kuwoBase64Encrypt($msg) {
		$key = 'ylzsxkwm';
		$l = 0;
		for ($i = 0; $i < 8; $i++) $l |= ord($key[$i]) << ($i * 8);
		$j = intval(floor(strlen($msg) / 8));
		$longs = array_fill(0, 16, 0);
		self::kwSubKeys($l, $longs);
		$in = array_fill(0, max($j, 0), 0);
		for ($m = 0; $m < $j; $m++) {
			for ($n = 0; $n < 8; $n++) $in[$m] |= ord($msg[$n + $m * 8]) << ($n * 8);
		}
		$out = array_fill(0, intval(floor((1 + 8 * ($j + 1)) / 8)), 0);
		for ($i = 0; $i < $j; $i++) $out[$i] = self::kwDes64($longs, $in[$i]);
		$tail = substr($msg, $j * 8);
		$l2 = 0;
		for ($i = 0; $i < strlen($msg) % 8; $i++) $l2 |= ord($tail[$i]) << ($i * 8);
		$out[$j] = self::kwDes64($longs, $l2);
		$bytes = '';
		foreach ($out as $v) {
			for ($i = 0; $i < 8; $i++) $bytes .= chr(255 & ($v >> ($i * 8)));
		}
		return str_replace(array("\r\n", "\n"), '', base64_encode($bytes));
	}
}
