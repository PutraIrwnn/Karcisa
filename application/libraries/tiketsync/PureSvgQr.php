<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

/**
 * Pure-PHP ISO/IEC 18004 QR Code SVG renderer (zero ext-gd dependency).
 * Supports Byte mode, Error Correction Level M, Versions 1-10 (up to 213 bytes).
 */
class PureSvgQr
{
	/**
	 * ISO/IEC 18004 Table 9 for Error Correction Level M:
	 * version => [dataCapacityBytes, ecCodewordsPerBlock, [[blockCount, dataCodewordsPerBlock], ...], remainderBits]
	 */
	private const VERSION_SPECS = array(
		1  => array(14,  10, array(array(1, 16)), 0),
		2  => array(26,  16, array(array(1, 28)), 7),
		3  => array(42,  26, array(array(1, 44)), 7),
		4  => array(62,  18, array(array(2, 32)), 7),
		5  => array(84,  24, array(array(2, 43)), 7),
		6  => array(106, 16, array(array(4, 27)), 7),
		7  => array(122, 18, array(array(4, 31)), 0),
		8  => array(152, 22, array(array(2, 38), array(2, 39)), 0),
		9  => array(180, 22, array(array(3, 36), array(2, 37)), 0),
		10 => array(213, 26, array(array(4, 43), array(1, 44)), 0),
	);

	/** ISO/IEC 18004 Table E.1 alignment pattern center coordinates. */
	private const ALIGNMENT_COORDS = array(
		1  => array(),
		2  => array(6, 18),
		3  => array(6, 22),
		4  => array(6, 26),
		5  => array(6, 30),
		6  => array(6, 34),
		7  => array(6, 22, 38),
		8  => array(6, 24, 42),
		9  => array(6, 26, 46),
		10 => array(6, 28, 50),
	);

	/** @var int[]|null */
	private static $gfExp = null;

	/** @var int[]|null */
	private static $gfLog = null;

	/**
	 * Render a pure-SVG QR code with a white quiet zone.
	 */
	public static function render(string $text, int $size = 220, int $quietZone = 4): string
	{
		$matrix = self::encodeMatrix($text);
		$dim = count($matrix);
		$margin = max(0, $quietZone);
		$total = $dim + ($margin * 2);
		$pxSize = max(64, $size);

		$rects = array();
		for ($r = 0; $r < $dim; $r++)
		{
			$c = 0;
			while ($c < $dim)
			{
				if ($matrix[$r][$c] === 1)
				{
					$runStart = $c;
					while ($c < $dim && $matrix[$r][$c] === 1)
					{
						$c++;
					}
					$runLen = $c - $runStart;
					$x = $runStart + $margin;
					$y = $r + $margin;
					$rects[] = '<rect x="' . $x . '" y="' . $y . '" width="' . $runLen . '" height="1"/>';
				}
				else
				{
					$c++;
				}
			}
		}

		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' ' . $total . '" '
			. 'width="' . $pxSize . '" height="' . $pxSize . '" shape-rendering="crispEdges" '
			. 'role="img" aria-label="Kode QR tiket">'
			. '<rect x="0" y="0" width="' . $total . '" height="' . $total . '" fill="#FFFFFF"/>'
			. '<g fill="#000000">' . implode('', $rects) . '</g>'
			. '</svg>';
	}

	/**
	 * Encode raw bytes into a square 0/1 QR module matrix (EC level M, versions 1-10).
	 *
	 * @return array<int,array<int,int>>
	 */
	public static function encodeMatrix(string $text): array
	{
		$len = strlen($text);
		$version = self::chooseVersion($len);
		$spec = self::VERSION_SPECS[$version];
		$ecPerBlock = $spec[1];
		$blockGroups = $spec[2];
		$remainderBits = $spec[3];

		$dataCodewords = self::buildDataCodewords($text, $version, $blockGroups);
		$finalCodewords = self::buildErrorCorrectedStream($dataCodewords, $blockGroups, $ecPerBlock);

		$allBits = array();
		foreach ($finalCodewords as $cw)
		{
			for ($b = 7; $b >= 0; $b--)
			{
				$allBits[] = ($cw >> $b) & 1;
			}
		}
		for ($i = 0; $i < $remainderBits; $i++)
		{
			$allBits[] = 0;
		}

		$size = 17 + (4 * $version);
		$base = array_fill(0, $size, array_fill(0, $size, 0));
		$isFunc = array_fill(0, $size, array_fill(0, $size, false));

		self::drawFunctionPatterns($base, $isFunc, $version, $size);
		self::placeDataBits($base, $isFunc, $allBits, $size);

		$bestMask = 0;
		$bestPenalty = PHP_INT_MAX;
		$bestMatrix = $base;

		for ($mask = 0; $mask < 8; $mask++)
		{
			$candidate = self::applyMask($base, $isFunc, $mask, $size);
			self::drawFormatBits($candidate, $mask, $size);
			$score = self::calculatePenalty($candidate, $size);
			if ($score < $bestPenalty)
			{
				$bestPenalty = $score;
				$bestMask = $mask;
				$bestMatrix = $candidate;
			}
		}

		return $bestMatrix;
	}

	private static function chooseVersion(int $byteLength): int
	{
		foreach (self::VERSION_SPECS as $ver => $spec)
		{
			if ($byteLength <= $spec[0])
			{
				return $ver;
			}
		}
		throw new InvalidArgumentException('QR payload exceeds maximum Version 10-M capacity (213 bytes).');
	}

	/**
	 * @return int[]
	 */
	private static function buildDataCodewords(string $text, int $version, array $blockGroups): array
	{
		$totalDataCw = 0;
		foreach ($blockGroups as $grp)
		{
			$totalDataCw += $grp[0] * $grp[1];
		}

		$bits = array();
		// Byte mode indicator: 0100
		self::appendBits($bits, 0b0100, 4);
		// Character count indicator: 8 bits for versions 1-9, 16 bits for versions 10+
		$ccBits = ($version <= 9) ? 8 : 16;
		$len = strlen($text);
		self::appendBits($bits, $len, $ccBits);

		for ($i = 0; $i < $len; $i++)
		{
			self::appendBits($bits, ord($text[$i]), 8);
		}

		$capacityBits = $totalDataCw * 8;
		$terminatorLen = min(4, $capacityBits - count($bits));
		if ($terminatorLen > 0)
		{
			self::appendBits($bits, 0, $terminatorLen);
		}

		while ((count($bits) % 8) !== 0)
		{
			$bits[] = 0;
		}

		$codewords = array();
		$bitCount = count($bits);
		for ($i = 0; $i < $bitCount; $i += 8)
		{
			$byte = 0;
			for ($b = 0; $b < 8; $b++)
			{
				$byte = ($byte << 1) | $bits[$i + $b];
			}
			$codewords[] = $byte;
		}

		$pads = array(0xEC, 0x11);
		$padIdx = 0;
		while (count($codewords) < $totalDataCw)
		{
			$codewords[] = $pads[$padIdx % 2];
			$padIdx++;
		}

		return $codewords;
	}

	/**
	 * @param int[] $dataCodewords
	 * @return int[]
	 */
	private static function buildErrorCorrectedStream(array $dataCodewords, array $blockGroups, int $ecPerBlock): array
	{
		$dataBlocks = array();
		$ecBlocks = array();
		$generator = self::rsGeneratorPoly($ecPerBlock);
		$offset = 0;
		$maxDataLen = 0;

		foreach ($blockGroups as $grp)
		{
			$count = $grp[0];
			$len = $grp[1];
			if ($len > $maxDataLen)
			{
				$maxDataLen = $len;
			}
			for ($b = 0; $b < $count; $b++)
			{
				$block = array_slice($dataCodewords, $offset, $len);
				$offset += $len;
				$dataBlocks[] = $block;
				$ecBlocks[] = self::rsComputeRemainder($block, $generator, $ecPerBlock);
			}
		}

		$result = array();
		for ($i = 0; $i < $maxDataLen; $i++)
		{
			foreach ($dataBlocks as $block)
			{
				if ($i < count($block))
				{
					$result[] = $block[$i];
				}
			}
		}
		for ($i = 0; $i < $ecPerBlock; $i++)
		{
			foreach ($ecBlocks as $ec)
			{
				$result[] = $ec[$i];
			}
		}

		return $result;
	}

	private static function initGfTables(): void
	{
		if (self::$gfExp !== null)
		{
			return;
		}
		self::$gfExp = array_fill(0, 512, 0);
		self::$gfLog = array_fill(0, 256, 0);
		$x = 1;
		for ($i = 0; $i < 255; $i++)
		{
			self::$gfExp[$i] = $x;
			self::$gfLog[$x] = $i;
			$x <<= 1;
			if (($x & 0x100) !== 0)
			{
				$x ^= 0x11D;
			}
		}
		for ($i = 255; $i < 512; $i++)
		{
			self::$gfExp[$i] = self::$gfExp[$i - 255];
		}
	}

	private static function gfMul(int $a, int $b): int
	{
		if ($a === 0 || $b === 0)
		{
			return 0;
		}
		return self::$gfExp[self::$gfLog[$a] + self::$gfLog[$b]];
	}

	/**
	 * @return int[]
	 */
	private static function rsGeneratorPoly(int $degree): array
	{
		self::initGfTables();
		$poly = array(1);
		for ($i = 0; $i < $degree; $i++)
		{
			$root = self::$gfExp[$i];
			$next = array_fill(0, count($poly) + 1, 0);
			foreach ($poly as $j => $coef)
			{
				$next[$j] ^= $coef;
				$next[$j + 1] ^= self::gfMul($coef, $root);
			}
			$poly = $next;
		}
		return $poly;
	}

	/**
	 * @param int[] $data
	 * @param int[] $generator
	 * @return int[]
	 */
	private static function rsComputeRemainder(array $data, array $generator, int $ecLen): array
	{
		self::initGfTables();
		$rem = array_fill(0, $ecLen, 0);
		foreach ($data as $byte)
		{
			$factor = $byte ^ $rem[0];
			array_shift($rem);
			$rem[] = 0;
			if ($factor !== 0)
			{
				for ($i = 0; $i < $ecLen; $i++)
				{
					$rem[$i] ^= self::gfMul($generator[$i + 1], $factor);
				}
			}
		}
		return $rem;
	}

	private static function drawFunctionPatterns(array &$matrix, array &$isFunc, int $version, int $size): void
	{
		// Finder patterns + separators
		self::drawFinderPattern($matrix, $isFunc, 0, 0, $size);
		self::drawFinderPattern($matrix, $isFunc, 0, $size - 7, $size);
		self::drawFinderPattern($matrix, $isFunc, $size - 7, 0, $size);

		// Timing patterns
		for ($i = 8; $i < $size - 8; $i++)
		{
			$dark = (($i % 2) === 0) ? 1 : 0;
			$matrix[6][$i] = $dark;
			$isFunc[6][$i] = true;
			$matrix[$i][6] = $dark;
			$isFunc[$i][6] = true;
		}

		// Alignment patterns (skip corners overlapping finder patterns)
		$coords = self::ALIGNMENT_COORDS[$version];
		$coordCount = count($coords);
		for ($i = 0; $i < $coordCount; $i++)
		{
			for ($j = 0; $j < $coordCount; $j++)
			{
				$isTopLeft = ($i === 0 && $j === 0);
				$isTopRight = ($i === 0 && $j === $coordCount - 1);
				$isBottomLeft = ($i === $coordCount - 1 && $j === 0);
				if ($isTopLeft || $isTopRight || $isBottomLeft)
				{
					continue;
				}
				self::drawAlignmentPattern($matrix, $isFunc, $coords[$i], $coords[$j]);
			}
		}

		// Reserve format information areas
		for ($i = 0; $i <= 8; $i++)
		{
			if ($i !== 6)
			{
				$isFunc[8][$i] = true;
				$isFunc[$i][8] = true;
			}
		}
		for ($i = 0; $i < 8; $i++)
		{
			$isFunc[8][$size - 1 - $i] = true;
		}
		for ($i = 0; $i < 7; $i++)
		{
			$isFunc[$size - 1 - $i][8] = true;
		}

		// Dark module (4*V + 9, 8)
		$darkRow = (4 * $version) + 9;
		$matrix[$darkRow][8] = 1;
		$isFunc[$darkRow][8] = true;

		// Version information (Versions 7-10)
		if ($version >= 7)
		{
			$rem = $version << 12;
			for ($bit = 17; $bit >= 12; $bit--)
			{
				if ((($rem >> $bit) & 1) === 1)
				{
					$rem ^= (0x1F25 << ($bit - 12));
				}
			}
			$vBits = ($version << 12) | $rem;
			for ($i = 0; $i < 18; $i++)
			{
				$val = ($vBits >> $i) & 1;
				$r = intdiv($i, 3);
				$c = $size - 11 + ($i % 3);
				$matrix[$r][$c] = $val;
				$isFunc[$r][$c] = true;
				$matrix[$c][$r] = $val;
				$isFunc[$c][$r] = true;
			}
		}
	}

	private static function drawFinderPattern(array &$matrix, array &$isFunc, int $r0, int $c0, int $size): void
	{
		for ($dr = -1; $dr <= 7; $dr++)
		{
			for ($dc = -1; $dc <= 7; $dc++)
			{
				$r = $r0 + $dr;
				$c = $c0 + $dc;
				if ($r < 0 || $r >= $size || $c < 0 || $c >= $size)
				{
					continue;
				}
				$inPattern = ($dr >= 0 && $dr <= 6 && $dc >= 0 && $dc <= 6);
				$dark = 0;
				if ($inPattern)
				{
					$onBorder = ($dr === 0 || $dr === 6 || $dc === 0 || $dc === 6);
					$inCenter = ($dr >= 2 && $dr <= 4 && $dc >= 2 && $dc <= 4);
					$dark = ($onBorder || $inCenter) ? 1 : 0;
				}
				$matrix[$r][$c] = $dark;
				$isFunc[$r][$c] = true;
			}
		}
	}

	private static function drawAlignmentPattern(array &$matrix, array &$isFunc, int $cr, int $cc): void
	{
		for ($dr = -2; $dr <= 2; $dr++)
		{
			for ($dc = -2; $dc <= 2; $dc++)
			{
				$dist = max(abs($dr), abs($dc));
				$matrix[$cr + $dr][$cc + $dc] = ($dist === 2 || $dist === 0) ? 1 : 0;
				$isFunc[$cr + $dr][$cc + $dc] = true;
			}
		}
	}

	/**
	 * @param int[] $allBits
	 */
	private static function placeDataBits(array &$matrix, array $isFunc, array $allBits, int $size): void
	{
		$bitIdx = 0;
		$bitTotal = count($allBits);
		$upward = true;

		for ($right = $size - 1; $right >= 1; $right -= 2)
		{
			if ($right === 6)
			{
				$right = 5;
			}
			for ($step = 0; $step < $size; $step++)
			{
				$row = $upward ? ($size - 1 - $step) : $step;
				for ($dx = 0; $dx < 2; $dx++)
				{
					$col = $right - $dx;
					if ( ! $isFunc[$row][$col])
					{
						$matrix[$row][$col] = ($bitIdx < $bitTotal) ? $allBits[$bitIdx] : 0;
						$bitIdx++;
					}
				}
			}
			$upward = ! $upward;
		}
	}

	private static function applyMask(array $base, array $isFunc, int $mask, int $size): array
	{
		$out = $base;
		for ($r = 0; $r < $size; $r++)
		{
			for ($c = 0; $c < $size; $c++)
			{
				if ($isFunc[$r][$c])
				{
					continue;
				}
				if (self::maskCondition($mask, $r, $c))
				{
					$out[$r][$c] ^= 1;
				}
			}
		}
		return $out;
	}

	private static function maskCondition(int $mask, int $r, int $c): bool
	{
		switch ($mask)
		{
			case 0:
				return (($r + $c) % 2) === 0;
			case 1:
				return ($r % 2) === 0;
			case 2:
				return ($c % 3) === 0;
			case 3:
				return (($r + $c) % 3) === 0;
			case 4:
				return ((intdiv($r, 2) + intdiv($c, 3)) % 2) === 0;
			case 5:
				return ((($r * $c) % 2) + (($r * $c) % 3)) === 0;
			case 6:
				return (((($r * $c) % 2) + (($r * $c) % 3)) % 2) === 0;
			case 7:
				return (((($r + $c) % 2) + (($r * $c) % 3)) % 2) === 0;
			default:
				return false;
		}
	}

	private static function drawFormatBits(array &$matrix, int $mask, int $size): void
	{
		// Error Correction Level M = 00
		$data = (0b00 << 3) | ($mask & 0x7);
		$rem = $data << 10;
		for ($bit = 14; $bit >= 10; $bit--)
		{
			if ((($rem >> $bit) & 1) === 1)
			{
				$rem ^= (0x537 << ($bit - 10));
			}
		}
		$format = (($data << 10) | $rem) ^ 0x5412;

		// Top-left copy (MSB bit 14 -> (8,0), LSB bit 0 -> (0,8))
		$topLeftCoords = array(
			14 => array(8, 0),
			13 => array(8, 1),
			12 => array(8, 2),
			11 => array(8, 3),
			10 => array(8, 4),
			9  => array(8, 5),
			8  => array(8, 7),
			7  => array(8, 8),
			6  => array(7, 8),
			5  => array(5, 8),
			4  => array(4, 8),
			3  => array(3, 8),
			2  => array(2, 8),
			1  => array(1, 8),
			0  => array(0, 8),
		);
		foreach ($topLeftCoords as $bitIdx => $pos)
		{
			$matrix[$pos[0]][$pos[1]] = ($format >> $bitIdx) & 1;
		}

		// Split copy (bottom-left bits 14..8, top-right bits 7..0)
		for ($i = 0; $i < 7; $i++)
		{
			$matrix[$size - 1 - $i][8] = ($format >> (14 - $i)) & 1;
		}
		for ($i = 0; $i < 8; $i++)
		{
			$matrix[8][$size - 8 + $i] = ($format >> (7 - $i)) & 1;
		}
	}

	private static function calculatePenalty(array $matrix, int $size): int
	{
		$penalty = 0;

		// N1 & N3: horizontal and vertical runs + finder-like sequences
		for ($i = 0; $i < $size; $i++)
		{
			$rowRunColor = $matrix[$i][0];
			$rowRunLen = 1;
			$colRunColor = $matrix[0][$i];
			$colRunLen = 1;
			$rowStr = (string) $matrix[$i][0];
			$colStr = (string) $matrix[0][$i];

			for ($j = 1; $j < $size; $j++)
			{
				$rv = $matrix[$i][$j];
				$cv = $matrix[$j][$i];
				$rowStr .= (string) $rv;
				$colStr .= (string) $cv;

				if ($rv === $rowRunColor)
				{
					$rowRunLen++;
				}
				else
				{
					if ($rowRunLen >= 5)
					{
						$penalty += 3 + ($rowRunLen - 5);
					}
					$rowRunColor = $rv;
					$rowRunLen = 1;
				}

				if ($cv === $colRunColor)
				{
					$colRunLen++;
				}
				else
				{
					if ($colRunLen >= 5)
					{
						$penalty += 3 + ($colRunLen - 5);
					}
					$colRunColor = $cv;
					$colRunLen = 1;
				}
			}

			if ($rowRunLen >= 5)
			{
				$penalty += 3 + ($rowRunLen - 5);
			}
			if ($colRunLen >= 5)
			{
				$penalty += 3 + ($colRunLen - 5);
			}

			$penalty += self::countFinderLike($rowStr) * 40;
			$penalty += self::countFinderLike($colStr) * 40;
		}

		// N2: 2x2 same-color blocks
		for ($r = 0; $r < $size - 1; $r++)
		{
			for ($c = 0; $c < $size - 1; $c++)
			{
				$v = $matrix[$r][$c];
				if ($v === $matrix[$r][$c + 1] && $v === $matrix[$r + 1][$c] && $v === $matrix[$r + 1][$c + 1])
				{
					$penalty += 3;
				}
			}
		}

		// N4: dark module ratio deviation from 50%
		$dark = 0;
		for ($r = 0; $r < $size; $r++)
		{
			for ($c = 0; $c < $size; $c++)
			{
				$dark += $matrix[$r][$c];
			}
		}
		$total = $size * $size;
		$percent = ($dark * 100) / $total;
		$steps = (int) floor(abs($percent - 50.0) / 5.0);
		$penalty += $steps * 10;

		return $penalty;
	}

	private static function countFinderLike(string $line): int
	{
		$matches = 0;
		$len = strlen($line);
		for ($i = 0; $i <= $len - 11; $i++)
		{
			$seg = substr($line, $i, 11);
			if ($seg === '10111010000' || $seg === '00001011101')
			{
				$matches++;
			}
		}
		return $matches;
	}

	/**
	 * @param int[] $bits
	 */
	private static function appendBits(array &$bits, int $value, int $count): void
	{
		for ($i = $count - 1; $i >= 0; $i--)
		{
			$bits[] = ($value >> $i) & 1;
		}
	}
}
