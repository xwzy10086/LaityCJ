<?php
// 位置显示：IP 属地解析（省/国家级），结果落缓存表，页面渲染不被外部接口拖死
if(!class_exists('LocationDisplayService', false)) {
class LocationDisplayService {

	// 每请求最多新查几个 IP、总耗时预算（秒），超了本次先不显示，下次访问继续补
	const MAX_LOOKUP_PER_REQUEST = 5;
	const LOOKUP_BUDGET_SECONDS = 2.5;
	const CACHE_OK_DAYS = 30;
	const CACHE_MISS_DAYS = 1;

	public static function settings() {
		$s = function_exists('setting_get') ? setting_get('locationdisplay') : NULL;
		if(!is_array($s)) {
			// 兼容旧版设置键
			$legacy = function_exists('setting_get') ? setting_get('local_thread_databases_type') : NULL;
			$source = (is_array($legacy) && isset($legacy['databases_type'])) ? $legacy['databases_type'] : 'network';
			$s = array('source' => $source);
		}
		$defaults = array(
			'enable' => 1,
			'source' => 'network',
			'show_thread' => 1,
			'show_post' => 1,
			'show_profile' => 1,
			'show_my' => 1,
		);
		foreach($defaults as $k => $v) {
			if(!isset($s[$k])) $s[$k] = $v;
		}
		if(!in_array($s['source'], array('network', 'localdb'), true)) $s['source'] = 'network';
		return $s;
	}

	public static function datFile() {
		return APP_PATH.'plugin/LocationDisplay/ip/qqwry.dat';
	}

	public static function datExists() {
		return is_file(self::datFile()) && filesize(self::datFile()) > 1024;
	}

	// $longip: 核心 userip/login_ip 的整数形式。返回省/国家名，查不到返回 ''
	public static function resolve($longip) {
		try {
			$longip = intval($longip);
			if($longip === 0) return '';
			$ip = long2ip($longip);
			if($ip === false) return '';
			// 内网/保留地址不查外部接口，也不展示
			if(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return '';

			static $memo = array();
			if(isset($memo[$longip])) return $memo[$longip];

			$now = time();
			$row = NULL;
			try { $row = db_find_one('locationdisplay_cache', array('ip' => $longip)); } catch(Throwable $e) {}
			if(!empty($row)) {
				$age = $now - intval($row['update_date']);
				// 旧版导入的缓存可能是城市/运营商长串，读出时统一收敛到省/国家级
				$loc = self::formatLocation((string)$row['location']);
				$fresh = $loc !== '' ? $age < self::CACHE_OK_DAYS * 86400 : $age < self::CACHE_MISS_DAYS * 86400;
				if($fresh) return $memo[$longip] = $loc;
			}

			static $lookups = 0;
			static $deadline = 0;
			if($deadline === 0) $deadline = microtime(true) + self::LOOKUP_BUDGET_SECONDS;
			$remain = $deadline - microtime(true);
			if($lookups >= self::MAX_LOOKUP_PER_REQUEST || $remain < 0.2) {
				// 本次预算用完：有旧缓存先用旧的，没有就不显示（不写缓存，下次再查）
				return $memo[$longip] = !empty($row) ? $loc : '';
			}
			$lookups++;

			// 单次超时不超过剩余预算，总耗时封顶在预算内，不被最后一次查询冲过
			$loc = self::lookup($ip, min(1.5, $remain));
			try {
				$data = array('ip' => $longip, 'location' => $loc, 'update_date' => $now);
				if(!empty($row)) db_update('locationdisplay_cache', array('ip' => $longip), $data);
				else db_insert('locationdisplay_cache', $data);
			} catch(Throwable $e) {}
			return $memo[$longip] = $loc;
		} catch(Throwable $e) {
			return '';
		}
	}

	private static function lookup($ip, $timeout = 1.5) {
		$s = self::settings();
		if($s['source'] === 'localdb' && self::datExists() && class_exists('QQWry', false)) {
			try {
				$q = new QQWry(self::datFile());
				$detail = $q->getDetail($ip);
				if(!empty($detail['dataA'])) return self::formatLocation($detail['dataA']);
			} catch(Throwable $e) {}
			// 本地库查不到再走网络兜底
		}
		return self::lookupNetwork($ip, $timeout);
	}

	private static function lookupNetwork($ip, $timeout = 1.5) {
		$timeout_ms = max(100, intval($timeout * 1000));
		$url = 'http://ip-api.com/json/'.urlencode($ip).'?lang=zh-CN&fields=status,country,countryCode,regionName';
		$body = '';
		try {
			if(function_exists('curl_init')) {
				$ch = curl_init($url);
				curl_setopt_array($ch, array(
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_CONNECTTIMEOUT_MS => min(800, $timeout_ms),
					CURLOPT_TIMEOUT_MS => $timeout_ms,
					CURLOPT_USERAGENT => 'LocationDisplay/1.2.1',
				));
				$body = curl_exec($ch);
				curl_close($ch);
			} else {
				$ctx = stream_context_create(array('http' => array('timeout' => $timeout, 'ignore_errors' => true)));
				$body = @file_get_contents($url, false, $ctx);
			}
		} catch(Throwable $e) { $body = ''; }
		if(!is_string($body) || $body === '') return '';
		$data = json_decode($body, true);
		if(!is_array($data) || !isset($data['status']) || $data['status'] !== 'success') return '';
		if(isset($data['countryCode']) && $data['countryCode'] === 'CN') {
			return self::formatLocation(isset($data['regionName']) ? $data['regionName'] : '');
		}
		return self::formatLocation(isset($data['country']) ? $data['country'] : '');
	}

	// 只保留省/直辖市/港澳台/国家粒度，绝不带城市与运营商
	public static function formatLocation($location) {
		$location = trim(strip_tags((string)$location));
		if($location === '') return '';
		// 本地库/旧版缓存里的垃圾值不展示（IANA 保留段、纯真网络占位等）
		$junk = array('未知','未知属地','CZ88.NET','纯真网络','IANA','保留地址','局域网','本地局域网','内网');
		if(in_array($location, $junk, true) || stripos($location, 'CZ88') !== false) return '';
		// 港澳台带城市后缀也收敛（台湾省台北市/香港九龙/中国台湾台北）
		$probe = $location;
		if(strpos($probe, '中国') === 0) $probe = substr($probe, strlen('中国'));
		$special = array('香港' => '香港', '澳门' => '澳门', '澳門' => '澳门', '台湾' => '台湾', '台灣' => '台湾');
		foreach($special as $k => $v) {
			if(strpos($probe, $k) === 0) return $v;
		}
		$regions = array('北京','上海','天津','重庆','河北','山西','辽宁','吉林','黑龙江','江苏','浙江','安徽','福建','江西','山东','河南','湖北','湖南','广东','海南','四川','贵州','云南','陕西','甘肃','青海','内蒙古','广西','西藏','宁夏','新疆');
		foreach($regions as $r) {
			if(strpos($location, $r) !== false) return $r;
		}
		// 国外带州/市后缀的长串按国家名前缀收敛（美国加利福尼亚州 -> 美国）；
		// 长名在前，防印度/印度尼西亚这类前缀误截
		$countries = array('阿拉伯联合酋长国','圣文森特和格林纳丁斯','波斯尼亚和黑塞哥维那','特立尼达和多巴哥','圣基茨和尼维斯','密克罗尼西亚联邦','刚果民主共和国','多米尼加共和国','印度尼西亚','哈萨克斯坦','沙特阿拉伯','孟加拉国','巴基斯坦','斯里兰卡','马来西亚','菲律宾','新加坡','澳大利亚','新西兰','南非','埃及','以色列','土耳其','乌克兰','白俄罗斯','保加利亚','罗马尼亚','匈牙利','捷克','斯洛伐克','克罗地亚','塞尔维亚','希腊','葡萄牙','西班牙','意大利','荷兰','比利时','瑞士','奥地利','瑞典','挪威','丹麦','芬兰','爱尔兰','波兰','俄罗斯','英国','法国','德国','美国','加拿大','墨西哥','巴西','阿根廷','智利','秘鲁','哥伦比亚','委内瑞拉','日本','韩国','朝鲜','蒙古','印度','泰国','越南','缅甸','柬埔寨','老挝','尼泊尔','伊朗','伊拉克','叙利亚','黎巴嫩','约旦','科威特','卡塔尔','巴林','阿曼','也门','阿富汗','乌兹别克斯坦','土库曼斯坦','吉尔吉斯斯坦','塔吉克斯坦','格鲁吉亚','亚美尼亚','阿塞拜疆','立陶宛','拉脱维亚','爱沙尼亚','冰岛','卢森堡','马耳他','塞浦路斯','阿尔巴尼亚','北马其顿','黑山','斯洛文尼亚','摩尔多瓦','几内亚比绍','赤道几内亚','几内亚','尼日利亚','尼日尔','南苏丹','苏丹','埃塞俄比亚','肯尼亚','坦桑尼亚','乌干达','加纳','喀麦隆','安哥拉','赞比亚','津巴布韦','莫桑比克','马达加斯加','阿尔及利亚','摩洛哥','突尼斯','利比亚','中国');
		foreach($countries as $c) {
			if(strpos($location, $c) === 0) return $c;
		}
		// 仍带省/市/州/县/区或运营商标记的，说明是城市级长串，宁可不显示也不泄漏城市
		if(preg_match('/省|市|州|县|区|电信|联通|移动|铁通|宽带|机房|数据中心/u', $location)) return '';
		// 其余按国家名原样返回；超过最长国家名的异常长串不显示，防胶囊撑爆行宽
		$len = function_exists('mb_strlen') ? mb_strlen($location, 'UTF-8') : strlen($location);
		if($len > 16) return '';
		return $location;
	}

	// 前台小字 HTML（已转义）；$longip 无结果返回 ''
	public static function html($longip, $surface) {
		$s = self::settings();
		if(empty($s['enable']) || empty($s['show_'.$surface])) return '';
		$loc = self::resolve($longip);
		if($loc === '') return '';
		$label = function_exists('lang') ? lang('locationdisplay_label') : 'IP属地';
		// 胶囊防挤：不收缩、不换行，图标文字同行；所在行允许整体换行，
		// 宽度不够时胶囊整颗掉到下一行，不挤压时间/版块名等相邻元素
		static $style_done = false;
		$style = '';
		if(!$style_done) {
			$style_done = true;
			$style = '<style>'
				.'.locationdisplay-loc{flex:none!important;flex-shrink:0!important;white-space:nowrap!important;word-break:keep-all}'
				.'.locationdisplay-loc>*{flex:none!important;flex-shrink:0!important;white-space:nowrap!important;word-break:keep-all}'
				// 帖子标题区/楼层底部操作行：整行可换行，左右两组不收缩，
				// 组内每个操作项（时间/版块/点赞/回复/编辑/最佳/删除/置顶）不压缩不竖排，
				// 宽度不够时整组或整项掉到下一行
				.'div:has(>.locationdisplay-loc-thread),div:has(>div>.locationdisplay-loc-thread),'
				.'div:has(>.locationdisplay-loc-post),div:has(>div>.locationdisplay-loc-post)'
				.'{flex-wrap:wrap!important;row-gap:.3rem}'
				.'div:has(>div>.locationdisplay-loc-thread)>div,div:has(>div>.locationdisplay-loc-post)>div'
				.'{flex-shrink:0!important;flex-wrap:wrap!important;row-gap:.3rem;column-gap:.3rem!important;max-width:100%!important;min-width:0!important}'
				.'div:has(>div>.locationdisplay-loc-thread){font-size:.82rem}'
				.'.locationdisplay-loc-thread{margin-left:0!important}'
				.'div:has(>div>.locationdisplay-loc-thread)>div>.date{margin-left:.35rem!important}'
				.'div:has(>div>.locationdisplay-loc-thread)>div>.btn-sm{padding:.1rem .2rem!important}'
				.'div:has(>div>.locationdisplay-loc-thread)>div>*:not(.username),'
				.'div:has(>div>.locationdisplay-loc-post)>div>*'
				.'{flex:none!important;flex-shrink:0!important;white-space:nowrap!important;word-break:keep-all;max-width:100%!important}'
				.'</style>';
		}
		$out = $style.'<span class="locationdisplay-loc locationdisplay-loc-'.esc_attr($surface).'" title="'.esc_attr($label.'：'.$loc).'" style="display:inline-flex;flex:none;flex-shrink:0;align-items:center;gap:2px;white-space:nowrap;word-break:keep-all;margin-left:.25rem;padding:0 5px 0 4px;height:18px;box-sizing:border-box;border:1px solid var(--bs-border-color,#dee2e6);border-radius:999px;background:var(--bs-tertiary-bg,#f8f9fa);color:var(--bs-secondary-color,#6c757d);font-size:11px;font-weight:500;line-height:1;vertical-align:middle">'
			.'<i class="ti ti-map-pin" aria-hidden="true" style="flex:none;flex-shrink:0;color:var(--bs-primary,#2563eb);font-size:11px;line-height:1"></i>'
			.'<span style="flex:none;flex-shrink:0;white-space:nowrap;word-break:keep-all">'.esc_html($loc).'</span></span>';
		if($surface === 'profile') {
			// 主页名字行顺序：名字 → 认证/靓号等勋章徽章 → IP 属地最后。
			// hooks_rank 已降到最低排在其他插件之后；这里再兜底把已有胶囊节点
			// 移到名字行末尾一次（只移动不复制，只限主页这一处）。
			$out .= '<script>(function(){var s=document.currentScript;if(!s||!s.parentNode)return;'
				.'var row=s.parentNode;function move(){var cap=row.querySelector(".locationdisplay-loc-profile");'
				.'if(cap&&!cap.dataset.ldMoved){cap.dataset.ldMoved="1";row.appendChild(cap);}}'
				.'if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",move,{once:true});else move();})();</script>';
		}
		return $out;
	}

	public static function clearCache() {
		try {
			global $db;
			$pre = isset($db->tablepre) ? $db->tablepre : 'bbs_';
			db_exec("DELETE FROM `{$pre}locationdisplay_cache`");
			return true;
		} catch(Throwable $e) { return false; }
	}

	public static function cacheCount() {
		try { return intval(db_count('locationdisplay_cache')); } catch(Throwable $e) { return 0; }
	}
}
}
