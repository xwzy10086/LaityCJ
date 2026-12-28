<?php
!defined('DEBUG') AND exit('Access Denied.');

/**
 * 五子棋最强 AI：棋型评估 + 双威胁识别 + 两层攻防推演（纯函数，无 DB 依赖）。
 * 棋盘为长度 225 的一维数组，0 空 / 1 黑 / 2 白，坐标 idx = y*15+x。
 * v1.0.7 起取消简单/普通/困难三档，开局直接最强 AI：
 * 必赢必堵、活三/冲四/双三/四三双威胁识别与反制、开局占中腹，
 * 对前几名候选做「我落子 → 对手最佳反制 → 局面评估」推演后选最优。
 */
class GomokuAi {
	const SIZE = 15;

	public static function idx($x, $y) { return $y * self::SIZE + $x; }
	public static function inBoard($x, $y) { return $x >= 0 && $x < self::SIZE && $y >= 0 && $y < self::SIZE; }

	/** 检查在 (x,y) 落 color 后是否五连，返回五连坐标数组或 null。 */
	public static function winLine($board, $x, $y, $color) {
		$dirs = array(array(1, 0), array(0, 1), array(1, 1), array(1, -1));
		foreach ($dirs as $d) {
			$line = array(array($x, $y));
			for ($s = 1; $s < 5; $s++) {
				$nx = $x + $d[0] * $s; $ny = $y + $d[1] * $s;
				if (!self::inBoard($nx, $ny) || intval($board[self::idx($nx, $ny)]) !== $color) break;
				$line[] = array($nx, $ny);
			}
			for ($s = 1; $s < 5; $s++) {
				$nx = $x - $d[0] * $s; $ny = $y - $d[1] * $s;
				if (!self::inBoard($nx, $ny) || intval($board[self::idx($nx, $ny)]) !== $color) break;
				array_unshift($line, array($nx, $ny));
			}
			if (count($line) >= 5) return array_slice($line, 0, 5);
		}
		return null;
	}

	/**
	 * 单方向棋型分：取以落子点为中心的 9 格窗口（C=己子 .=空 #=对方/出界），
	 * 按棋型匹配打分，区分连五/活四/冲四/跳四/活三/跳活三/眠三/活二等。
	 */
	private static function dirScore($board, $x, $y, $dx, $dy, $color) {
		$line = '';
		for ($s = -4; $s <= 4; $s++) {
			if ($s === 0) { $line .= 'C'; continue; }
			$nx = $x + $dx * $s; $ny = $y + $dy * $s;
			if (!self::inBoard($nx, $ny)) { $line .= '#'; continue; }
			$v = intval($board[self::idx($nx, $ny)]);
			$line .= $v === $color ? 'C' : ($v === 0 ? '.' : '#');
		}
		$has = function ($patterns) use ($line) {
			foreach ($patterns as $p) if (strpos($line, $p) !== false) return true;
			return false;
		};
		if ($has(array('CCCCC'))) return 10000000;                       // 连五
		if ($has(array('.CCCC.'))) return 1000000;                      // 活四
		if ($has(array('CCCC.', '.CCCC', 'CCCC#', '#CCCC'))) return 135000; // 冲四（连四优先于跳四）
		if ($has(array('C.CCC', 'CCC.C', 'CC.CC'))) return 120000; // 跳四
		if ($has(array('.CCC.', '.C.CC.', '.CC.C.'))) return 50000;     // 活三/跳活三
		if ($has(array('CCC..', '..CCC', 'CCC#.', '.#CCC', 'C.CC.', '.CC.C', 'C.C.C'))) return 4000; // 眠三/跳三
		if ($has(array('.CC.', '.C.C.'))) return 2000;                  // 活二
		if ($has(array('CC...', '...CC', 'C.C..', '..C.C'))) return 200; // 眠二
		return $has(array('.C.')) ? 60 : 10;
	}

	/** 某点对 color 的总价值（四方向棋型分之和 + 双威胁加成）。 */
	public static function pointScore($board, $x, $y, $color) {
		$dirs = array(array(1, 0), array(0, 1), array(1, 1), array(1, -1));
		$total = 0; $fours = 0; $threes = 0;
		foreach ($dirs as $d) {
			$s = self::dirScore($board, $x, $y, $d[0], $d[1], $color);
			$total += $s;
			if ($s >= 120000) $fours++;
			elseif ($s >= 50000) $threes++;
		}
		// 双威胁：双四 / 四三 / 双三，对手一手堵不住，价值陡增
		if ($fours >= 2) $total += 900000;
		elseif ($fours >= 1 && $threes >= 1) $total += 700000;
		elseif ($threes >= 2) $total += 450000;
		// 中心偏好（开局占中腹）
		$dist = abs($x - 7) + abs($y - 7);
		$total += max(0, 14 - $dist) * 2;
		return $total;
	}

	/** 候选点：已有棋子半径 2 内的空位；空棋盘返回天元。 */
	private static function candidates($board) {
		$set = array();
		$has = false;
		for ($y = 0; $y < self::SIZE; $y++) {
			for ($x = 0; $x < self::SIZE; $x++) {
				if (intval($board[self::idx($x, $y)]) === 0) continue;
				$has = true;
				for ($dy = -2; $dy <= 2; $dy++) {
					for ($dx = -2; $dx <= 2; $dx++) {
						$nx = $x + $dx; $ny = $y + $dy;
						if (self::inBoard($nx, $ny) && intval($board[self::idx($nx, $ny)]) === 0) {
							$set[self::idx($nx, $ny)] = array($nx, $ny);
						}
					}
				}
			}
		}
		if (!$has) return array(array(7, 7));
		return array_values($set);
	}

	/** 局面评估（AI 视角）：双方最强/次强落点价值对比，防守略重。 */
	private static function evaluate($board, $aiColor) {
		$opp = 3 - $aiColor;
		$atk = array(0, 0); $def = array(0, 0);
		foreach (self::candidates($board) as $c) {
			$a = self::pointScore($board, $c[0], $c[1], $aiColor);
			if ($a > $atk[0]) { $atk[1] = $atk[0]; $atk[0] = $a; }
			elseif ($a > $atk[1]) { $atk[1] = $a; }
			$d = self::pointScore($board, $c[0], $c[1], $opp);
			if ($d > $def[0]) { $def[1] = $def[0]; $def[0] = $d; }
			elseif ($d > $def[1]) { $def[1] = $d; }
		}
		return ($atk[0] + $atk[1] * 0.25) - ($def[0] + $def[1] * 0.25) * 1.05;
	}

	/**
	 * 选择最强 AI 落子，返回 array(x,y) 或 null（棋盘已满）。
	 * $difficulty 为旧版兼容参数，已忽略，任何旧对局都按最强继续。
	 */
	public static function chooseMove($board, $aiColor, $difficulty = 3) {
		$opp = 3 - $aiColor;
		// 开局定式：空盘占天元；对方占天元走斜邻；对方不占天元抢天元
		$stones = array();
		for ($i = 0; $i < 225; $i++) if (intval($board[$i]) !== 0) $stones[] = $i;
		if (count($stones) === 0) return array(7, 7);
		if (count($stones) === 1) {
			if (intval($board[self::idx(7, 7)]) === $opp) return array(6, 6);
			if (intval($board[self::idx(7, 7)]) === 0) return array(7, 7);
		}
		$cands = self::candidates($board);
		if (empty($cands)) return null;
		$scored = array();
		foreach ($cands as $c) {
			$atk = self::pointScore($board, $c[0], $c[1], $aiColor);
			$def = self::pointScore($board, $c[0], $c[1], $opp);
			$score = $atk + $def * 1.02;
			if ($atk >= 120000) $score += $atk * 0.05; // 冲四以上是先手威胁，优先抢攻
			$scored[] = array('x' => $c[0], 'y' => $c[1], 'score' => $score, 'atk' => $atk, 'def' => $def);
		}
		usort($scored, function ($a, $b) { return $a['score'] < $b['score'] ? 1 : -1; });

		// 必赢：有五连点直接下
		foreach ($scored as $s) if ($s['atk'] >= 10000000) return array($s['x'], $s['y']);
		// 必堵：对方有五连点必须堵，多个堵点选攻防价值最高者
		$bestBlock = null;
		foreach ($scored as $s) {
			if ($s['def'] >= 10000000 && ($bestBlock === null || $s['score'] > $bestBlock['score'])) $bestBlock = $s;
		}
		if ($bestBlock !== null) return array($bestBlock['x'], $bestBlock['y']);

		// 两层推演：前 6 名逐个模拟，对手取最佳 4 个反制，局面按最差结果计，
		// 避免只顾进攻放任对方活三变活四、或走进对方双威胁。
		$limit = min(6, count($scored));
		for ($i = 0; $i < $limit; $i++) {
			$next = $board;
			$next[self::idx($scored[$i]['x'], $scored[$i]['y'])] = $aiColor;
			$responses = array();
			foreach (self::candidates($next) as $c) {
				$oa = self::pointScore($next, $c[0], $c[1], $opp);
				$od = self::pointScore($next, $c[0], $c[1], $aiColor);
				$responses[] = array('x' => $c[0], 'y' => $c[1], 'score' => $oa + $od * 1.02);
			}
			usort($responses, function ($a, $b) { return $a['score'] < $b['score'] ? 1 : -1; });
			$worst = null;
			$rlimit = min(4, count($responses));
			for ($j = 0; $j < $rlimit; $j++) {
				$after = $next;
				$after[self::idx($responses[$j]['x'], $responses[$j]['y'])] = $opp;
				$v = self::evaluate($after, $aiColor);
				if ($worst === null || $v < $worst) $worst = $v;
			}
			$scored[$i]['score'] = $scored[$i]['score'] * 0.6 + ($worst === null ? 0 : $worst) * 0.8;
		}
		$head = array_slice($scored, 0, $limit);
		usort($head, function ($a, $b) { return $a['score'] < $b['score'] ? 1 : -1; });
		return array($head[0]['x'], $head[0]['y']);
	}
}
