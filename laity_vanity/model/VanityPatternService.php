<?php
!defined('DEBUG') AND exit('Access Denied.');

/**
 * 靓号规律识别与稀有度判定。
 * 稀有度：1 普通 / 2 稀有 / 3 史诗 / 4 传说 / 5 至尊
 */
class VanityPatternService {
	const MIN_DIGITS = 1;
	const MAX_DIGITS = 12;
	const RARITY_COMMON = 1;
	const RARITY_RARE = 2;
	const RARITY_EPIC = 3;
	const RARITY_LEGEND = 4;
	const RARITY_SUPREME = 5;

	public static function rarityDefaults() {
		// 仅靓号徽章本身为香槟金（稀有度以金色深浅区分，见 vanity.css）；
		// color/icon 字段保留兼容旧设置，不再决定徽章外观，页面配色为系统默认。
		return array(
			1 => array('name' => '普通', 'color' => '#6c757d', 'icon' => 'ti-badge'),
			2 => array('name' => '稀有', 'color' => '#0d6efd', 'icon' => 'ti-badge'),
			3 => array('name' => '史诗', 'color' => '#6f42c1', 'icon' => 'ti-badge'),
			4 => array('name' => '传说', 'color' => '#fd7e14', 'icon' => 'ti-badge'),
			5 => array('name' => '至尊', 'color' => '#dc3545', 'icon' => 'ti-badge'),
		);
	}

	public static function isValidNumber($number) {
		return is_string($number) && preg_match('/^[0-9]{1,12}$/', $number);
	}

	/**
	 * @return array{rarity:int,pattern:string,label:string,score:int}
	 */
	public static function analyze($number, $settings = array()) {
		$number = trim(strval($number));
		if (!self::isValidNumber($number)) {
			return array('rarity' => 1, 'pattern' => 'invalid', 'label' => '普通号', 'score' => 0);
		}
		$len = strlen($number);
		$specialEnabled = !isset($settings['pattern_special']) || !empty($settings['pattern_special']);
		$birthdayEnabled = !isset($settings['pattern_birthday']) || !empty($settings['pattern_birthday']);

		// 1-2 位短号：本身极稀缺，单独判定，避免落入三同号/顺子等三位以上规律误判。
		if ($len === 1) {
			return self::result($number === '4' ? 4 : 5, 'short', '一位短号');
		}
		if ($len === 2) {
			if ($number[0] === $number[1]) {
				return self::result($number === '44' ? 4 : 5, 'leopard', '双同号');
			}
			$diff = (intval($number[1]) - intval($number[0]) + 10) % 10;
			if ($diff === 1) return self::result(4, 'sequence', '两位顺子号');
			if ($diff === 9) return self::result(4, 'sequence', '两位倒顺号');
			if (preg_match('/^[689][689]$/', $number)) return self::result(4, 'lucky', '吉利号');
			return self::result(4, 'short', '两位短号');
		}

		$special = array(
			'520' => array(3, '520我爱你'), '521' => array(3, '521我愿意'),
			'1314' => array(4, '1314一生一世'), '5201314' => array(5, '5201314'),
			'1314520' => array(5, '1314520'), '10000' => array(4, '万号'),
			'100000' => array(5, '十万号'), '1000000' => array(5, '百万号'),
			'888' => array(4, '发发发'), '666' => array(4, '六六六'),
			'999' => array(4, '长长久久'), '168' => array(3, '一路发'),
			'518' => array(3, '我要发'), '188' => array(3, '要发发'),
			'258' => array(2, '步步高'), '123' => array(3, '顺子号'),
			'321' => array(3, '倒顺号'), '10086' => array(3, '经典号'),
			'10010' => array(3, '经典号'),
		);
		if ($specialEnabled && isset($special[$number])) {
			return self::result($special[$number][0], 'special', $special[$number][1]);
		}
		if ($specialEnabled && preg_match('/^(520|1314|888|666)+$/', $number) && $len >= 6) {
			return self::result(5, 'special_repeat', '特殊组合号');
		}

		// 豹子 / 全同号
		if (preg_match('/^([0-9])\1+$/', $number)) {
			$rarity = $len >= 6 ? 5 : ($len >= 5 ? 5 : ($len >= 4 ? 4 : 3));
			// 888/666 已在特殊表；444 等降一级
			if ($number[0] === '4') $rarity = max(2, $rarity - 1);
			return self::result($rarity, 'leopard', $len >= 4 ? '豹子号' : '三同号');
		}
		// 尾部豹子，如 1888 / 123666
		if (preg_match('/([0-9])\1{3,}$/', $number)) {
			return self::result($len <= 5 ? 4 : 3, 'tail_leopard', '尾豹子号');
		}
		if (preg_match('/([0-9])\1{2}$/', $number)) {
			return self::result(3, 'tail_triple', '尾三同号');
		}
		// 顺子 / 倒顺（允许 890、901 这类循环顺子）
		if (self::isSequence($number, 1) || self::isSequence($number, -1)) {
			$rarity = $len >= 6 ? 5 : ($len >= 5 ? 4 : ($len >= 4 ? 3 : 2));
			return self::result($rarity, 'sequence', self::isSequence($number, 1) ? '顺子号' : '倒顺号');
		}
		// ABABAB / ABAB
		if ($len >= 4 && $len % 2 === 0) {
			$pair = substr($number, 0, 2);
			if ($pair[0] !== $pair[1] && str_repeat($pair, $len / 2) === $number) {
				return self::result($len >= 6 ? 4 : 3, 'abab', 'ABAB号');
			}
		}
		// AABB / AAABBB 等整齐分段
		if ($len >= 4 && $len % 2 === 0) {
			$half = $len / 2;
			$a = substr($number, 0, $half);
			$b = substr($number, $half);
			if (preg_match('/^([0-9])\1+$/', $a) && preg_match('/^([0-9])\1+$/', $b) && $a[0] !== $b[0]) {
				return self::result($len >= 6 ? 4 : 3, 'aabb', 'AABB号');
			}
		}
		// 回文
		if ($len >= 4 && $number === strrev($number)) {
			return self::result($len >= 6 ? 4 : 3, 'palindrome', '回文号');
		}
		// AAB / ABB 尾部或整体
		if (preg_match('/^([0-9])\1([0-9])$/', $number) || preg_match('/^([0-9])([0-9])\2$/', $number)) {
			return self::result(2, 'aab', 'AAB/ABB号');
		}
		// 生日号 MMDD / YYYYMMDD（年份 1950-2099）
		if ($birthdayEnabled && self::isBirthday($number)) {
			return self::result($len === 8 ? 3 : 2, 'birthday', '生日号');
		}
		// 尾号 888/666/520/1314 已处理；尾部吉利组合
		if ($specialEnabled && preg_match('/(888|666|999|520|1314)$/', $number)) {
			return self::result(3, 'tail_special', '尾部吉利号');
		}
		// 含大量 8/6
		$lucky = substr_count($number, '8') + substr_count($number, '6');
		if ($len >= 4 && $lucky >= $len - 1) {
			return self::result(2, 'lucky', '吉利号');
		}
		// 短号本身稀缺
		if ($len === 3) return self::result(3, 'short', '三位短号');
		if ($len === 4) return self::result(2, 'short', '四位短号');
		return self::result(1, 'normal', '普通号');
	}

	private static function result($rarity, $pattern, $label) {
		$rarity = max(1, min(5, intval($rarity)));
		return array('rarity' => $rarity, 'pattern' => $pattern, 'label' => $label, 'score' => $rarity * 100);
	}

	private static function isSequence($number, $step) {
		$len = strlen($number);
		if ($len < 3) return false;
		for ($i = 1; $i < $len; $i++) {
			$diff = (intval($number[$i]) - intval($number[$i - 1]) + 10) % 10;
			$want = $step > 0 ? 1 : 9;
			if ($diff !== $want) return false;
		}
		return true;
	}

	private static function isBirthday($number) {
		if (strlen($number) === 4) {
			$m = intval(substr($number, 0, 2));
			$d = intval(substr($number, 2, 2));
			return checkdate($m, $d, 2000); // 闰年基准，0231/0431 等不存在日期不算生日号
		}
		if (strlen($number) === 8) {
			$y = intval(substr($number, 0, 4));
			$m = intval(substr($number, 4, 2));
			$d = intval(substr($number, 6, 2));
			return $y >= 1950 && $y <= 2099 && checkdate($m, $d, $y);
		}
		return false;
	}

	public static function suggestedPrice($number, $rarity = 0) {
		if ($rarity <= 0) {
			$a = self::analyze($number);
			$rarity = $a['rarity'];
		}
		$base = array(1 => 100, 2 => 500, 3 => 2000, 4 => 10000, 5 => 50000);
		$price = isset($base[$rarity]) ? $base[$rarity] : 100;
		$len = strlen(strval($number));
		if ($len === 1) $price = intval($price * 10);
		elseif ($len === 2) $price = intval($price * 5);
		elseif ($len === 3) $price = intval($price * 3);
		elseif ($len === 4) $price = intval($price * 2);
		elseif ($len >= 8) $price = intval($price * 0.6);
		return max(1, $price);
	}

	public static function patternOptions() {
		return array(
			'special' => '特殊号', 'special_repeat' => '特殊组合号', 'leopard' => '豹子号',
			'tail_leopard' => '尾豹子号', 'tail_triple' => '尾三同号', 'sequence' => '顺子/倒顺号',
			'abab' => 'ABAB号', 'aabb' => 'AABB号', 'palindrome' => '回文号', 'aab' => 'AAB/ABB号',
			'birthday' => '生日号', 'tail_special' => '尾部吉利号', 'lucky' => '吉利号',
			'short' => '短号', 'normal' => '普通号',
		);
	}
}
