<?php
/**
 * Task 5 Unit Tests: PureSvgQr & TicketSignerModule
 * Verifies pure-PHP ISO/IEC 18004 SVG QR generation (zero ext-gd) and TS1 HMAC signing/verification.
 */

require_once dirname(__DIR__) . '/bootstrap.php';

$pureQrFile = TIKETSYNC_ROOT . '/application/libraries/tiketsync/PureSvgQr.php';
$signerFile = TIKETSYNC_ROOT . '/application/libraries/tiketsync/TicketSignerModule.php';
$gateModelFile = TIKETSYNC_ROOT . '/application/models/Gate_model.php';

foreach (array($pureQrFile, $gateModelFile, $signerFile) as $file)
{
	if ( ! is_file($file))
	{
		echo '[FAIL] Required file missing: ' . str_replace('\\', '/', $file) . "\n";
		exit(1);
	}
	require_once $file;
}

if ( ! class_exists('PureSvgQr', false))
{
	echo "[FAIL] Class PureSvgQr not found\n";
	exit(1);
}
if ( ! class_exists('TicketSignerModule', false))
{
	echo "[FAIL] Class TicketSignerModule not found\n";
	exit(1);
}

// 1. PureSvgQr produces valid XML <svg> with <rect> modules and white background without ext-gd
$qrSource = file_get_contents($pureQrFile);
ts_assert(
	preg_match('/\bimagecreate\w*\s*\(/i', (string) $qrSource) === 0
		&& stripos((string) $qrSource, 'imagepng') === false
		&& stripos((string) $qrSource, 'imagejpeg') === false,
	'PureSvgQr does not use ext-gd imagecreate*/imagepng/imagejpeg functions'
);

$sampleShort = 'TS1.test.sig';
$svgShort = PureSvgQr::render($sampleShort, 220, 4);
ts_assert(strpos($svgShort, '<svg') !== false && strpos($svgShort, '</svg>') !== false, 'PureSvgQr::render(short) returns <svg> element');
ts_assert(strpos($svgShort, '<rect') !== false, 'PureSvgQr::render(short) emits <rect> module elements');
ts_assert(stripos($svgShort, '#FFFFFF') !== false, 'PureSvgQr::render(short) includes white #FFFFFF background/quiet zone');
$xmlShort = @simplexml_load_string($svgShort);
ts_assert($xmlShort !== false && $xmlShort->getName() === 'svg', 'PureSvgQr::render(short) produces well-formed SVG XML');

// Full 101-byte TS1 token fits comfortably (Version 6-M supports up to 106 bytes)
$testSecret = 'unit-test-qr-secret-0123456789abcdef';
$signer = new TicketSignerModule(null, $testSecret);
$publicId = TicketSignerModule::generatePublicId();
ts_assert(preg_match('/^[a-f0-9]{32}$/', $publicId) === 1, 'generatePublicId() returns 32 lowercase hex chars (128-bit)');

$token = $signer->signTicket($publicId);
ts_assert_eq(101, strlen($token), 'TS1 token length is exactly 101 chars (TS1.<32>.<64>)');
ts_assert(preg_match('/^TS1\.[a-f0-9]{32}\.[a-f0-9]{64}$/', $token) === 1, 'signTicket() matches TS1.<32hex>.<64hex> format');

$svgFull = PureSvgQr::render($token, 260, 4);
$xmlFull = @simplexml_load_string($svgFull);
ts_assert($xmlFull !== false && $xmlFull->getName() === 'svg', 'PureSvgQr::render(101-byte TS1 token) produces well-formed SVG XML');
$viewBox = (string) ($xmlFull['viewBox'] ?? '');
ts_assert(preg_match('/^0 0 (\d+) \1$/', $viewBox, $vbMatch) === 1, 'SVG viewBox is square with quiet zone');
$vbSize = isset($vbMatch[1]) ? (int) $vbMatch[1] : 0;
// Version 6 = 41x41 modules + 2 * 4 quiet zone = 49
ts_assert_eq(49, $vbSize, '101-byte TS1 token selects QR Version 6 (41 + 8 quiet zone = 49)');

// Validate ISO/IEC 18004 matrix structure directly (finder patterns + timing patterns)
$matrix = PureSvgQr::encodeMatrix($token);
ts_assert_eq(41, count($matrix), 'encodeMatrix(101 bytes) returns 41x41 matrix for Version 6-M');
$finderOk = true;
$origins = array(array(0, 0), array(0, 34), array(34, 0));
foreach ($origins as $orig)
{
	list($r0, $c0) = $orig;
	for ($dr = 0; $dr < 7; $dr++)
	{
		for ($dc = 0; $dc < 7; $dc++)
		{
			$onBorder = ($dr === 0 || $dr === 6 || $dc === 0 || $dc === 6);
			$inCenter = ($dr >= 2 && $dr <= 4 && $dc >= 2 && $dc <= 4);
			$expected = ($onBorder || $inCenter) ? 1 : 0;
			if (($matrix[$r0 + $dr][$c0 + $dc] ?? -1) !== $expected)
			{
				$finderOk = false;
			}
		}
	}
}
ts_assert($finderOk, 'All three 7x7 QR finder patterns match ISO/IEC 18004 spec');

$timingOk = true;
for ($i = 8; $i < 33; $i++)
{
	$expected = ($i % 2 === 0) ? 1 : 0;
	if ($matrix[6][$i] !== $expected || $matrix[$i][6] !== $expected)
	{
		$timingOk = false;
	}
}
ts_assert($timingOk, 'Horizontal and vertical QR timing patterns alternate properly');
// Dark module invariant: (4 * version + 9, 8) = (33, 8) must be dark (1)
ts_assert_eq(1, $matrix[33][8], 'ISO/IEC 18004 dark module at (4*V+9, 8) is set');

// Alignment pattern for V6 centered at (34, 34) (Wait: (6,6), (6,34), (34,6) overlap finders; only (34,34) is placed)
$alignOk = true;
for ($dr = -2; $dr <= 2; $dr++)
{
	for ($dc = -2; $dc <= 2; $dc++)
	{
		$isDark = (max(abs($dr), abs($dc)) === 2 || ($dr === 0 && $dc === 0)) ? 1 : 0;
		if ($matrix[34 + $dr][34 + $dc] !== $isDark)
		{
			$alignOk = false;
		}
	}
}
ts_assert($alignOk, 'Version 6 alignment pattern at (34, 34) matches ISO/IEC 18004 spec');

// Version 10 (max supported) encodes 200-byte payload cleanly
$longPayload = str_repeat('A', 200);
$longMatrix = PureSvgQr::encodeMatrix($longPayload);
ts_assert_eq(57, count($longMatrix), '200-byte payload encodes as QR Version 10 (57x57)');

// Oversized payload throws InvalidArgumentException
$oversizedCaught = false;
try
{
	PureSvgQr::encodeMatrix(str_repeat('X', 250));
}
catch (InvalidArgumentException $e)
{
	$oversizedCaught = true;
}
ts_assert($oversizedCaught, 'Oversized payload (>213 bytes) throws InvalidArgumentException');

// 2. TicketSignerModule verification
$validCheck = $signer->verifyToken($token);
ts_assert($validCheck['ok'] === true, 'verifyToken() accepts authentic TS1 token');
ts_assert_eq($publicId, $validCheck['ticket_public_id'], 'verifyToken() extracts exact ticket_public_id');
ts_assert_eq('ok', $validCheck['reason'], 'verifyToken() reports ok reason for valid token');

// Tamper 1 char in HMAC signature
$lastChar = $token[strlen($token) - 1];
$tamperedToken = substr($token, 0, -1) . ($lastChar === '0' ? '1' : '0');
$tamperedCheck = $signer->verifyToken($tamperedToken);
ts_assert($tamperedCheck['ok'] === false, 'verifyToken() rejects 1-char tampered HMAC signature');
ts_assert_eq('INVALID_SIGNATURE', $tamperedCheck['reason'], 'Tampered signature yields INVALID_SIGNATURE');

// Tamper 1 char in ticket_public_id
$tamperedId = substr($publicId, 0, -1) . ($publicId[31] === 'a' ? 'b' : 'a');
$parts = explode('.', $token);
$tamperedIdToken = 'TS1.' . $tamperedId . '.' . $parts[2];
$tamperedIdCheck = $signer->verifyToken($tamperedIdToken);
ts_assert($tamperedIdCheck['ok'] === false && $tamperedIdCheck['reason'] === 'INVALID_SIGNATURE', 'Tampered ticket_public_id yields INVALID_SIGNATURE');

// Wrong secret rejects valid token
$otherSigner = new TicketSignerModule(null, 'different-secret-9876543210');
$wrongSecretCheck = $otherSigner->verifyToken($token);
ts_assert($wrongSecretCheck['ok'] === false && $wrongSecretCheck['reason'] === 'INVALID_SIGNATURE', 'Different APP_QR_SECRET rejects token with INVALID_SIGNATURE');

// Malformed strings rejected
foreach (array('', 'INVALID', 'TS2.' . $publicId . '.' . $parts[2], 'TS1.short.sig', 'TS1.' . $publicId . '.nothex') as $bad)
{
	$badCheck = $signer->verifyToken($bad);
	ts_assert($badCheck['ok'] === false && $badCheck['reason'] === 'INVALID_SIGNATURE', 'Malformed token rejected: ' . substr($bad, 0, 20));
}

ts_test_summary();
