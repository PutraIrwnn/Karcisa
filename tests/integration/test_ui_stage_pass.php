<?php
/**
 * Task 6 Integration Tests: Stage Pass Design System & Buyer / SyncPay UI
 * Verifies zero-CDN offline rendering, accessibility landmarks & labels,
 * zero emoji/em-dash/exclamation copy hygiene, pure-SVG QRIS & perforated E-Ticket cards,
 * safe return_url validation, CSS token contracts, and zero PHP warnings/notices.
 */

require_once dirname(__DIR__) . '/bootstrap.php';

$mysqli = tiketsync_test_db(false);
tiketsync_test_reset_db($mysqli, 'tiketsync_test');

// Resolve working MySQL password (matching bootstrap.php convention)
$dbPass = (string) (getenv('TIKETSYNC_TEST_DB_PASS') !== false ? getenv('TIKETSYNC_TEST_DB_PASS') : '');
if ($dbPass === '')
{
	foreach (array_values(array_unique(array((string) tiketsync_config('DB_PASSWORD', ''), 'root', ''))) as $cand)
	{
		$probe = @new mysqli(
			(string) tiketsync_config('DB_HOST', '127.0.0.1'),
			(string) tiketsync_config('DB_USER', 'root'),
			$cand,
			'tiketsync_test',
			(int) tiketsync_config('DB_PORT', 3306)
		);
		if ($probe && ! $probe->connect_errno)
		{
			$dbPass = $cand;
			$probe->close();
			break;
		}
	}
}

$internalSecret = 'test-internal-eai-secret-task6';
$webhookSecret = 'test-syncpay-webhook-secret-task6';
$orderAccessSecret = 'test-order-access-secret-task6';
$qrSecret = 'test-gate-qr-secret-task6-exclusive';

$port = 18820 + (getmypid() % 160);
$baseUrl = 'http://127.0.0.1:' . $port;
$routerScript = sys_get_temp_dir() . '/tiketsync_t6_router_' . getmypid() . '.php';
$errLog = sys_get_temp_dir() . '/tiketsync_t6_err_' . getmypid() . '.log';
$rootDir = TIKETSYNC_ROOT;

file_put_contents(
	$routerScript,
	"<?php\n"
	. "\$path = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);\n"
	. "\$file = " . var_export($rootDir, true) . " . \$path;\n"
	. "if (\$path !== '/' && is_file(\$file)) { return false; }\n"
	. "\$_SERVER['SCRIPT_NAME'] = '/index.php';\n"
	. "\$_SERVER['PHP_SELF'] = '/index.php' . \$path;\n"
	. "require " . var_export($rootDir . '/index.php', true) . ";\n"
);

$baseEnv = getenv();
if ( ! is_array($baseEnv))
{
	$baseEnv = $_ENV;
}
$env = array_merge($baseEnv, array(
	'DB_NAME' => 'tiketsync_test',
	'DB_PASSWORD' => $dbPass,
	'INTERNAL_EAI_SECRET' => $internalSecret,
	'SYNCPAY_WEBHOOK_SECRET' => $webhookSecret,
	'ORDER_ACCESS_SECRET' => $orderAccessSecret,
	'APP_QR_SECRET' => $qrSecret,
	'INTERNAL_TRANSPORT' => 'local',
	'CI_ENV' => 'testing',
));

$proc = proc_open(
	array(PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $rootDir, $routerScript),
	array(0 => array('pipe', 'r'), 1 => array('file', $errLog, 'w'), 2 => array('file', $errLog, 'a')),
	$pipes,
	$rootDir,
	$env
);

$serverUp = false;
if (is_resource($proc))
{
	$deadline = microtime(true) + 5.0;
	while (microtime(true) < $deadline)
	{
		$sock = @fsockopen('127.0.0.1', $port, $eNo, $eStr, 0.2);
		if (is_resource($sock))
		{
			fclose($sock);
			$serverUp = true;
			break;
		}
		usleep(100000);
	}
}

$srvDiag = ( ! $serverUp && is_file($errLog)) ? ' (' . trim((string) file_get_contents($errLog)) . ')' : '';
ts_assert($serverUp, 'HTTP server started for Stage Pass UI tests' . $srvDiag);

function t6_http(string $method, string $url, array $headers = array(), string $body = '', array $cookies = array()): array
{
	$ch = curl_init($url);
	curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_HEADER, true);
	curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
	curl_setopt($ch, CURLOPT_TIMEOUT, 8);
	$hdrLines = array();
	foreach ($headers as $k => $v)
	{
		$hdrLines[] = $k . ': ' . $v;
	}
	if (count($hdrLines) > 0)
	{
		curl_setopt($ch, CURLOPT_HTTPHEADER, $hdrLines);
	}
	if (count($cookies) > 0)
	{
		$pairs = array();
		foreach ($cookies as $ck => $cv)
		{
			$pairs[] = $ck . '=' . $cv;
		}
		curl_setopt($ch, CURLOPT_COOKIE, implode('; ', $pairs));
	}
	if ($body !== '' || in_array($method, array('POST', 'PUT', 'PATCH'), true))
	{
		curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
	}
	$raw = curl_exec($ch);
	$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$hdrSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	curl_close($ch);
	$respHeaders = substr((string) $raw, 0, $hdrSize);
	$respBody = substr((string) $raw, $hdrSize);
	return array(
		'status' => $status,
		'headers' => $respHeaders,
		'body' => $respBody,
		'json' => json_decode($respBody, true),
	);
}

function t6_extract_cookies(string $headers): array
{
	$cookies = array();
	if (preg_match_all('/^Set-Cookie:\s*([^=;]+)=([^;\r\n]+)/im', $headers, $matches, PREG_SET_ORDER))
	{
		foreach ($matches as $m)
		{
			$cookies[trim($m[1])] = urldecode(trim($m[2]));
		}
	}
	return $cookies;
}

function t6_extract_csrf(string $html): string
{
	if (preg_match('/name="tiketsync_csrf"\s+value="([^"]+)"/i', $html, $m))
	{
		return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
	}
	return '';
}

function t6_visible_text(string $html): string
{
	$clean = preg_replace('/<!--.*?-->/s', ' ', $html);
	$clean = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', (string) $clean);
	$clean = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', (string) $clean);
	$clean = strip_tags((string) $clean);
	return html_entity_decode($clean, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function t6_assert_offline_and_clean(string $html, string $label, string $baseUrl): void
{
	// Zero external CDN script/link tags
	$externalRefs = array();
	if (preg_match_all('/<(?:script|link)\b[^>]+(?:src|href)=["\']([^"\']+)["\']/i', $html, $matches))
	{
		foreach ($matches[1] as $ref)
		{
			$trimmed = trim($ref);
			if (preg_match('#^(?:https?:)?//#i', $trimmed) === 1 && strpos($trimmed, $baseUrl) !== 0)
			{
				$externalRefs[] = $trimmed;
			}
		}
	}
	ts_assert_eq(0, count($externalRefs), $label . ': zero external CDN script/link URLs');

	// Valid HTML5 document shell + landmarks
	ts_assert(stripos($html, '<!DOCTYPE html>') !== false, $label . ': has HTML5 doctype');
	ts_assert(preg_match('/<html\b[^>]*lang="id"/i', $html) === 1, $label . ': has <html lang="id">');
	ts_assert(preg_match('/<header\b/i', $html) === 1 && preg_match('/<main\b/i', $html) === 1 && preg_match('/<footer\b/i', $html) === 1, $label . ': has header/main/footer landmarks');
	ts_assert_eq(1, preg_match_all('/<h1\b/i', $html), $label . ': has exactly one <h1>');

	// Loads Stage Pass CSS tokens and app stylesheet locally
	ts_assert(strpos($html, '/assets/css/tokens.css') !== false, $label . ': loads assets/css/tokens.css');
	ts_assert(strpos($html, '/assets/css/app.css') !== false, $label . ': loads assets/css/app.css');

	// Zero decorative emoji UI icons
	$hasEmoji = (preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $html) === 1);
	ts_assert( ! $hasEmoji, $label . ': zero decorative emoji characters');

	// Zero em dashes and zero exclamation marks in visible text
	$visible = t6_visible_text($html);
	ts_assert(strpos($visible, "\xE2\x80\x94") === false, $label . ': zero em dash characters in visible copy');
	ts_assert(strpos($visible, '!') === false, $label . ': zero exclamation marks in visible copy');

	// Non-QR inline SVG icons use stroke-width="1.5"
	$badSvgs = 0;
	if (preg_match_all('/<svg\b([^>]*)>/i', $html, $svgMatches))
	{
		foreach ($svgMatches[1] as $attrs)
		{
			if (strpos($attrs, 'crispEdges') !== false)
			{
				continue; // PureSvgQr barcode
			}
			if (strpos($attrs, 'stroke-width="1.5"') === false)
			{
				$badSvgs++;
			}
		}
	}
	ts_assert_eq(0, $badSvgs, $label . ': all UI inline <svg> icons use stroke-width="1.5"');

	// Zero PHP errors/notices/warnings/deprecations
	$phpLeak = (preg_match('/\b(?:Fatal error|Parse error|Warning|Notice|Deprecated)\s*:/i', $html) === 1)
		|| (strpos($html, 'A PHP Error was encountered') !== false)
		|| (strpos($html, 'Severity:') !== false);
	ts_assert( ! $phpLeak, $label . ': zero PHP Warning/Deprecated/Notice strings');
}

// Static asset checks (tokens.css, app.css, JS files)
$assetFiles = array(
	'assets/css/tokens.css',
	'assets/css/app.css',
	'assets/js/icons.js',
	'assets/js/checkout.js',
	'assets/js/order-pass.js',
);
foreach ($assetFiles as $rel)
{
	ts_assert(is_file($rootDir . '/' . $rel), 'Asset exists: ' . $rel);
}

$tokensCss = is_file($rootDir . '/assets/css/tokens.css') ? (string) file_get_contents($rootDir . '/assets/css/tokens.css') : '';
$appCss = is_file($rootDir . '/assets/css/app.css') ? (string) file_get_contents($rootDir . '/assets/css/app.css') : '';
ts_assert(strpos($tokensCss, '#F8F7F4') !== false && strpos($tokensCss, '#2563EB') !== false, 'tokens.css defines Stage Pass light palette');
ts_assert(strpos($tokensCss, '[data-surface="mission-control"]') !== false && strpos($tokensCss, '#0B0F19') !== false && strpos($tokensCss, '#06B6D4') !== false && strpos($tokensCss, '#8B5CF6') !== false, 'tokens.css defines Mission Control dark palette');
ts_assert(strpos($appCss, 'prefers-reduced-motion') !== false, 'app.css respects prefers-reduced-motion');
ts_assert(strpos($appCss, ':focus-visible') !== false, 'app.css defines visible keyboard focus indicator');
ts_assert(strpos($appCss, 'cursor: pointer') !== false, 'app.css defines cursor: pointer base affordance');
ts_assert(strpos($appCss, '44px') !== false, 'app.css enforces >=44px tap targets');
ts_assert(preg_match('/(?:@import\s+url\(|url\()\s*["\']?https?:/i', $tokensCss . "\n" . $appCss) !== 1, 'CSS files contain zero external http(s) URLs');

// Fix round 1 regressions: mobile header overflow & unclipped stepper focus ring
$headerInnerBlock = preg_match('/\.header-inner\s*\{([^}]*)\}/s', $appCss, $hm) === 1 ? $hm[1] : '';
ts_assert(strpos($headerInnerBlock, 'flex-wrap: wrap') !== false, 'app.css .header-inner wraps cleanly on narrow viewports');
$brandSubBlock = preg_match('/\.brand-subtitle\s*\{([^}]*)\}/s', $appCss, $bsm) === 1 ? $bsm[1] : '';
ts_assert(strpos($brandSubBlock, 'display: none') !== false, 'app.css .brand-subtitle hides below 640px to prevent 375px overflow');
ts_assert(preg_match('/@media\s*\(min-width:\s*640px\)\s*\{.*?\.brand-subtitle\s*\{[^}]*display:\s*inline/s', $appCss) === 1, 'app.css restores .brand-subtitle at >=640px');
$qtyStepperBlock = preg_match('/\.qty-stepper\s*\{([^}]*)\}/s', $appCss, $qsm) === 1 ? $qsm[1] : '';
ts_assert($qtyStepperBlock !== '' && strpos($qtyStepperBlock, 'overflow: hidden') === false, 'app.css .qty-stepper does not clip focus rings with overflow: hidden');
ts_assert(preg_match('/\.qty-btn:focus-visible[^{]*\{[^}]*z-index:\s*1/s', $appCss) === 1, 'app.css raises .qty-btn/.qty-input z-index on :focus-visible');

if ($serverUp)
{
	// 1. GET / — Catalog
	$catResp = t6_http('GET', $baseUrl . '/');
	ts_assert_eq(200, $catResp['status'], 'Catalog: GET / returns 200');
	$catHtml = $catResp['body'];
	t6_assert_offline_and_clean($catHtml, 'Catalog', $baseUrl);
	ts_assert(strpos($catHtml, 'Soundwave Campus Fest 2027') !== false, 'Catalog: renders Soundwave Campus Fest 2027');
	ts_assert(strpos($catHtml, 'Tech Integration Summit 2027') !== false, 'Catalog: renders Tech Integration Summit 2027');
	ts_assert(strpos($catHtml, 'Rp 75.000') !== false && strpos($catHtml, 'Rp 50.000') !== false, 'Catalog: renders IDR prices');
	ts_assert(strpos($catHtml, '120') !== false && strpos($catHtml, '100') !== false, 'Catalog: renders remaining quota');
	ts_assert(strpos($catHtml, '/event/soundwave-campus-fest-2027') !== false, 'Catalog: links to /event/soundwave-campus-fest-2027');
	ts_assert(strpos($catHtml, '/event/tech-integration-summit-2027') !== false, 'Catalog: links to /event/tech-integration-summit-2027');
	ts_assert(strpos($catHtml, '<svg') !== false, 'Catalog: uses inline SVG icons');

	// Verify static assets are served with 200
	foreach ($assetFiles as $rel)
	{
		$ar = t6_http('GET', $baseUrl . '/' . $rel);
		ts_assert_eq(200, $ar['status'], 'Static asset served 200: ' . $rel);
	}

	// 2. GET /event/soundwave-campus-fest-2027 — Event & Express Checkout
	$evResp = t6_http('GET', $baseUrl . '/event/soundwave-campus-fest-2027');
	ts_assert_eq(200, $evResp['status'], 'Checkout: GET /event/soundwave-campus-fest-2027 returns 200');
	$evHtml = $evResp['body'];
	t6_assert_offline_and_clean($evHtml, 'Checkout', $baseUrl);
	ts_assert(strpos($evHtml, 'name="tiketsync_csrf"') !== false, 'Checkout: includes CSRF hidden field');
	ts_assert(strpos($evHtml, 'name="qty"') !== false && strpos($evHtml, 'max="4"') !== false, 'Checkout: includes qty input max 4');
	ts_assert(strpos($evHtml, 'data-qty-step="-1"') !== false && strpos($evHtml, 'data-qty-step="1"') !== false, 'Checkout: includes qty stepper buttons');
	ts_assert(strpos($evHtml, 'Maks. 4 tiket per pesanan') !== false, 'Checkout: shows limit beside qty control');
	ts_assert(strpos($evHtml, 'Isi data contoh') !== false, 'Checkout: includes client sample-fill button');
	ts_assert(strpos($evHtml, 'Pesan dan tahan kuota') !== false, 'Checkout: includes primary submit CTA');
	ts_assert(strpos($evHtml, 'for="qty"') !== false && strpos($evHtml, 'for="buyer_name"') !== false && strpos($evHtml, 'for="buyer_email"') !== false && strpos($evHtml, 'for="buyer_phone"') !== false, 'Checkout: all form inputs have visible <label for>');
	ts_assert(strpos($evHtml, '/assets/js/checkout.js') !== false, 'Checkout: loads checkout.js');

	// Verify Catalog::humanErrorMessage handles order_no_longer_held
	$catalogSrc = (string) file_get_contents($rootDir . '/application/controllers/Catalog.php');
	ts_assert(strpos($catalogSrc, "case 'order_no_longer_held':") !== false, 'Catalog::humanErrorMessage handles order_no_longer_held');

	// Submit real POST /checkout (qty=2) to test full SyncPay + Order Pass UI flow
	$jar = t6_extract_cookies($evResp['headers']);
	$csrf = t6_extract_csrf($evHtml);
	$postCheckout = http_build_query(array(
		'tiketsync_csrf' => $csrf,
		'event_id' => 1,
		'tier_id' => 1,
		'qty' => 2,
		'buyer_name' => 'Alya Pratama',
		'buyer_email' => 'alya@kampus.example',
		'buyer_phone' => '081234567890',
		'channel' => 'QRIS',
	));
	$coResp = t6_http(
		'POST',
		$baseUrl . '/checkout',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		$postCheckout,
		$jar
	);
	ts_assert_eq(201, $coResp['status'], 'Checkout POST: creates HELD order with 201 JSON');
	$orderCode = (string) ($coResp['json']['order_code'] ?? '');
	$chargeId = (string) ($coResp['json']['charge_id'] ?? '');
	$jar = array_merge($jar, t6_extract_cookies($coResp['headers']));
	ts_assert($orderCode !== '' && $chargeId !== '', 'Checkout POST: returned order_code and charge_id');

	// 3. GET /order/{order_code} while HELD — verify polling markup & live status
	$heldResp = t6_http('GET', $baseUrl . '/order/' . rawurlencode($orderCode), array(), '', $jar);
	ts_assert_eq(200, $heldResp['status'], 'Order Pass (HELD): returns 200');
	$heldHtml = $heldResp['body'];
	t6_assert_offline_and_clean($heldHtml, 'Order Pass (HELD)', $baseUrl);
	ts_assert(strpos($heldHtml, 'data-order-code="' . $orderCode . '"') !== false, 'Order Pass (HELD): sets data-order-code');
	ts_assert(strpos($heldHtml, 'data-order-status="HELD"') !== false, 'Order Pass (HELD): sets data-order-status="HELD"');
	ts_assert(strpos($heldHtml, 'data-status-url=') !== false, 'Order Pass (HELD): sets data-status-url');
	ts_assert(strpos($heldHtml, 'Sinkronkan status') !== false, 'Order Pass (HELD): includes Sinkronkan status button');
	ts_assert(strpos($heldHtml, '/assets/js/order-pass.js') !== false, 'Order Pass (HELD): loads order-pass.js');

	// 4. GET /syncpay/pay/{charge_id} — QRIS SVG, countdown, channel tabs, automatic backend verification
	$payResp = t6_http('GET', $baseUrl . '/syncpay/pay/' . rawurlencode($chargeId), array(), '', $jar);
	ts_assert_eq(200, $payResp['status'], 'SyncPay: GET /syncpay/pay/{charge_id} returns 200');
	$payHtml = $payResp['body'];
	t6_assert_offline_and_clean($payHtml, 'SyncPay', $baseUrl);
	ts_assert(strpos($payHtml, $orderCode) !== false, 'SyncPay: shows external_order_code');
	ts_assert(strpos($payHtml, 'Rp 150.000') !== false, 'SyncPay: shows formatted IDR total');
	ts_assert(strpos($payHtml, 'data-expires-at=') !== false, 'SyncPay: renders hold countdown attribute');
	ts_assert(strpos($payHtml, 'QRIS (Dipilih)') !== false, 'SyncPay: marks active QRIS channel');
	ts_assert(strpos($payHtml, 'VA BCA') !== false && strpos($payHtml, 'VA Mandiri') !== false && strpos($payHtml, 'E-Wallet') !== false, 'SyncPay: renders all channel tabs');
	ts_assert(strpos($payHtml, 'action="switch_channel"') !== false || strpos($payHtml, 'value="switch_channel"') !== false, 'SyncPay: preserves switch_channel action');
	ts_assert(strpos($payHtml, 'Konfirmasi bayar') === false && strpos($payHtml, 'value="PAID"') === false && strpos($payHtml, 'value="FAILED"') === false && strpos($payHtml, 'value="EXPIRED"') === false, 'SyncPay: omits manual PAID/FAILED/EXPIRED buyer buttons');
	ts_assert(strpos($payHtml, 'data-pay-poll-url=') !== false && strpos($payHtml, 'pay-auto-box') !== false, 'SyncPay: renders auto-settlement poll card');
	ts_assert(strpos($payHtml, 'qr-frame') !== false && strpos($payHtml, 'crispEdges') !== false, 'SyncPay: renders pure-SVG QRIS inside white quiet-zone wrapper');

	// Poll /syncpay/pay/{charge_id}/status immediately -> PENDING before auto-settle delay
	$pollPendingResp = t6_http('GET', $baseUrl . '/syncpay/pay/' . rawurlencode($chargeId) . '/status', array('Accept' => 'application/json'));
	ts_assert_eq(200, $pollPendingResp['status'], 'SyncPay: status poll returns 200');
	ts_assert_eq('PENDING', (string) ($pollPendingResp['json']['charge']['status'] ?? ''), 'SyncPay: initial poll stays PENDING during verify window');
	ts_assert((int) ($pollPendingResp['json']['remaining_verify_seconds'] ?? 0) >= 1, 'SyncPay: initial poll reports remaining verification seconds');

	// Switch to VA_BCA and verify UI updates cleanly
	$payJar = array_merge($jar, t6_extract_cookies($payResp['headers']));
	$payCsrf = t6_extract_csrf($payHtml);
	$swResp = t6_http(
		'POST',
		$baseUrl . '/syncpay/pay/' . rawurlencode($chargeId) . '/confirm',
		array('Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => $payCsrf,
			'action' => 'switch_channel',
			'channel' => 'VA_BCA',
		)),
		$payJar
	);
	ts_assert(in_array($swResp['status'], array(302, 303, 307), true), 'SyncPay: switch_channel redirects back to pay page');
	$payVaResp = t6_http('GET', $baseUrl . '/syncpay/pay/' . rawurlencode($chargeId), array(), '', $payJar);
	ts_assert(strpos($payVaResp['body'], 'VA BCA (Dipilih)') !== false && strpos($payVaResp['body'], '88010') !== false, 'SyncPay: VA_BCA tab active and displays VA number');

	// Verify public direct outcome=PAID confirmation is locked (403 direct_confirm_disabled)
	$directConfirmBlocked = t6_http(
		'POST',
		$baseUrl . '/syncpay/pay/' . rawurlencode($chargeId) . '/confirm',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => t6_extract_csrf($payVaResp['body']),
			'channel' => 'VA_BCA',
			'outcome' => 'PAID',
		)),
		$payJar
	);
	ts_assert_eq(403, $directConfirmBlocked['status'], 'SyncPay: direct public outcome=PAID confirm is blocked with 403');
	ts_assert_eq('direct_confirm_disabled', (string) ($directConfirmBlocked['json']['error'] ?? ''), 'SyncPay: returns direct_confirm_disabled error');

	// Backdate charge created_at by 10s: GET /status must stay READ-ONLY (PENDING, should_process=true), then POST /process settles!
	$backdateStmt = $mysqli->prepare('UPDATE syncpay_charges SET created_at = DATE_SUB(NOW(), INTERVAL 10 SECOND) WHERE charge_id = ?');
	$backdateStmt->bind_param('s', $chargeId);
	$backdateStmt->execute();
	$backdateStmt->close();

	$readOnlyPoll = t6_http('GET', $baseUrl . '/syncpay/pay/' . rawurlencode($chargeId) . '/status', array('Accept' => 'application/json'));
	ts_assert_eq(200, $readOnlyPoll['status'], 'SyncPay: GET /status after verify window returns 200');
	ts_assert_eq('PENDING', (string) ($readOnlyPoll['json']['charge']['status'] ?? ''), 'SyncPay: safe GET /status does not mutate PENDING charge');
	ts_assert(($readOnlyPoll['json']['should_process'] ?? false) === true, 'SyncPay: safe GET /status signals should_process=true');

	$autoSettledResp = t6_http(
		'POST',
		$baseUrl . '/syncpay/pay/' . rawurlencode($chargeId) . '/process',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => t6_extract_csrf($payVaResp['body']))),
		$payJar
	);
	ts_assert_eq(200, $autoSettledResp['status'], 'SyncPay: POST /process returns 200');
	ts_assert_eq('PAID', (string) ($autoSettledResp['json']['charge']['status'] ?? ''), 'SyncPay: system auto-settles PENDING -> PAID via POST /process');
	ts_assert(strpos((string) ($autoSettledResp['json']['redirect_url'] ?? ''), '/order/' . $orderCode) !== false, 'SyncPay: POST /process returns order pass redirect_url');

	// Verify SyncPay finalized view rejects unsafe external return_url
	$stmtEvil = $mysqli->prepare('UPDATE syncpay_charges SET return_url = ? WHERE charge_id = ?');
	$evilUrl = 'https://evil.example/steal';
	$stmtEvil->bind_param('ss', $evilUrl, $chargeId);
	$stmtEvil->execute();
	$stmtEvil->close();
	$finalPayResp = t6_http('GET', $baseUrl . '/syncpay/pay/' . rawurlencode($chargeId), array(), '', $payJar);
	t6_assert_offline_and_clean($finalPayResp['body'], 'SyncPay (PAID)', $baseUrl);
	ts_assert(strpos($finalPayResp['body'], 'evil.example') === false, 'SyncPay (PAID): rejects unsafe external return_url');
	ts_assert(strpos($finalPayResp['body'], '/order/' . $orderCode) !== false, 'SyncPay (PAID): falls back to safe order URL');

	// 5. GET /order/{order_code} when PAID — 2 perforated ticket cards with white SVG QR wrappers
	$passResp = t6_http('GET', $baseUrl . '/order/' . rawurlencode($orderCode), array(), '', $jar);
	ts_assert_eq(200, $passResp['status'], 'Order Pass (PAID): returns 200');
	$passHtml = $passResp['body'];
	t6_assert_offline_and_clean($passHtml, 'Order Pass (PAID)', $baseUrl);
	ts_assert(strpos($passHtml, 'data-order-status="PAID"') !== false, 'Order Pass (PAID): sets data-order-status="PAID"');
	ts_assert_eq(2, preg_match_all('/class="ticket-card\b/i', $passHtml), 'Order Pass (PAID): renders 1 perforated ticket card per ticket (2 cards)');
	ts_assert_eq(2, preg_match_all('/crispEdges/i', $passHtml), 'Order Pass (PAID): renders 2 pure-SVG QR codes');
	ts_assert(strpos($passHtml, 'ticket-tear') !== false && strpos($passHtml, 'qr-frame') !== false, 'Order Pass (PAID): includes perforated tear-line and white QR quiet-zone wrapper');
	ts_assert(strpos($passHtml, '/order/' . $orderCode . '/reconcile') !== false, 'Order Pass (PAID): preserves reconcile POST form');
	ts_assert(strpos($passHtml, 'Tiket #1') !== false && strpos($passHtml, 'Tiket #2') !== false, 'Order Pass (PAID): labels tickets #1 and #2');

	// 6. Returning buyer: GET / shows shortcut banner & GET /tiket-saya lists order via cookie
	$homeWithCookie = t6_http('GET', $baseUrl . '/', array(), '', $jar);
	ts_assert_eq(200, $homeWithCookie['status'], 'Catalog with cookie: returns 200');
	ts_assert(strpos($homeWithCookie['body'], 'Buka E-Ticket QR') !== false && strpos($homeWithCookie['body'], $orderCode) !== false, 'Catalog with cookie: renders active E-Ticket shortcut banner');
	ts_assert(strpos($homeWithCookie['body'], '/tiket-saya') !== false, 'Catalog navbar: links to /tiket-saya');

	$myTicketsCookie = t6_http('GET', $baseUrl . '/tiket-saya', array(), '', $jar);
	ts_assert_eq(200, $myTicketsCookie['status'], 'My Tickets (cookie): GET /tiket-saya returns 200');
	t6_assert_offline_and_clean($myTicketsCookie['body'], 'My Tickets', $baseUrl);
	ts_assert(strpos($myTicketsCookie['body'], $orderCode) !== false && strpos($myTicketsCookie['body'], 'Buka E-Ticket QR') !== false, 'My Tickets (cookie): lists saved order with E-Ticket link');

	// Device switch / cleared cookies fallback: POST /tiket-saya lookup by order_code + buyer_email
	$lookupBlank = t6_http('GET', $baseUrl . '/tiket-saya');
	$lookupJar = t6_extract_cookies($lookupBlank['headers']);
	$lookupCsrf = t6_extract_csrf($lookupBlank['body']);
	$lookupWrong = t6_http(
		'POST',
		$baseUrl . '/tiket-saya',
		array('Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => $lookupCsrf,
			'order_code' => $orderCode,
			'buyer_email' => 'wrong@kampus.example',
		)),
		$lookupJar
	);
	ts_assert_eq(404, $lookupWrong['status'], 'My Tickets lookup: rejects mismatched email with 404');

	$lookupOk = t6_http(
		'POST',
		$baseUrl . '/tiket-saya',
		array('Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => t6_extract_csrf($lookupWrong['body']),
			'order_code' => $orderCode,
			'buyer_email' => 'alya@kampus.example',
		)),
		array_merge($lookupJar, t6_extract_cookies($lookupWrong['headers']))
	);
	ts_assert(in_array($lookupOk['status'], array(302, 303, 307), true), 'My Tickets lookup: valid order_code + email redirects to /order/{code}');
	$restoredJar = t6_extract_cookies($lookupOk['headers']);
	ts_assert( ! empty($restoredJar['ts_order_' . $orderCode]), 'My Tickets lookup: restores HttpOnly order access cookie');
}

if (is_resource($proc))
{
	$statusInfo = proc_get_status($proc);
	if (PHP_OS_FAMILY === 'Windows' && ! empty($statusInfo['pid']))
	{
		@exec('taskkill /F /T /PID ' . (int) $statusInfo['pid'] . ' >NUL 2>&1');
	}
	else
	{
		proc_terminate($proc);
	}
	foreach ($pipes as $pipe)
	{
		if (is_resource($pipe))
		{
			fclose($pipe);
		}
	}
	proc_close($proc);
}
@unlink($errLog);
@unlink($routerScript);

$mysqli->close();
ts_test_summary();
