<?php
/**
 * Task 7 Integration Tests: Mission Control Staff Auth, Gate Scanner, Live EAI X-Ray,
 * Admin CRUD, Mailbox & SyncPay Console.
 * Verifies all 7 brief assertions plus offline vendor bundle, zero-PII/TS1 leakage,
 * safe ?next= redirects, strict Admin EAI isolation, and UI hygiene.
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

$internalSecret = 'test-internal-eai-secret-task7';
$webhookSecret = 'test-syncpay-webhook-secret-task7';
$orderAccessSecret = 'test-order-access-secret-task7';
$qrSecret = 'test-gate-qr-secret-task7-exclusive';

$port = 19010 + (getmypid() % 160);
$baseUrl = 'http://127.0.0.1:' . $port;
$routerScript = sys_get_temp_dir() . '/tiketsync_t7_router_' . getmypid() . '.php';
$errLog = sys_get_temp_dir() . '/tiketsync_t7_err_' . getmypid() . '.log';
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
	'SYNCPAY_ALLOW_DIRECT_CONFIRM' => '1',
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
ts_assert($serverUp, 'HTTP server started for Mission Control tests' . $srvDiag);

function t7_http(string $method, string $url, array $headers = array(), string $body = '', array $cookies = array()): array
{
	$ch = curl_init($url);
	curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_HEADER, true);
	curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
	curl_setopt($ch, CURLOPT_TIMEOUT, 10);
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
		'location' => t7_extract_header($respHeaders, 'Location'),
	);
}

function t7_extract_header(string $headers, string $name): string
{
	if (preg_match('/^' . preg_quote($name, '/') . ':\s*(.+)$/im', $headers, $m))
	{
		return trim($m[1]);
	}
	return '';
}

function t7_extract_cookies(string $headers): array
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

function t7_extract_csrf(string $html): string
{
	if (preg_match('/name="tiketsync_csrf"\s+value="([^"]+)"/i', $html, $m))
	{
		return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
	}
	return '';
}

function t7_visible_text(string $html): string
{
	$clean = preg_replace('/<!--.*?-->/s', ' ', $html);
	$clean = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', (string) $clean);
	$clean = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', (string) $clean);
	$clean = strip_tags((string) $clean);
	return html_entity_decode($clean, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function t7_assert_mission_control_clean(string $html, string $label, string $baseUrl): void
{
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
	ts_assert_eq(0, count($externalRefs), $label . ': zero external CDN URLs');

	ts_assert(stripos($html, '<!DOCTYPE html>') !== false, $label . ': has HTML5 doctype');
	ts_assert(preg_match('/<html\b[^>]*data-surface="mission-control"/i', $html) === 1, $label . ': uses data-surface="mission-control"');
	ts_assert(preg_match('/<html\b[^>]*lang="id"/i', $html) === 1, $label . ': has <html lang="id">');
	ts_assert(preg_match('/<header\b/i', $html) === 1 && preg_match('/<main\b/i', $html) === 1 && preg_match('/<footer\b/i', $html) === 1, $label . ': has header/main/footer landmarks');
	ts_assert_eq(1, preg_match_all('/<h1\b/i', $html), $label . ': has exactly one <h1>');

	$hasEmoji = (preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $html) === 1);
	ts_assert( ! $hasEmoji, $label . ': zero emoji icons');

	$visible = t7_visible_text($html);
	ts_assert(strpos($visible, "\xE2\x80\x94") === false, $label . ': zero em dash characters');
	ts_assert(strpos($visible, '!') === false, $label . ': zero exclamation marks');

	// Explicitly excluded demo-hack buttons
	ts_assert(stripos($visible, 'reset stok') === false && stripos($visible, 'reset stock') === false, $label . ': zero reset-stock button');
	ts_assert(stripos($visible, 'fast-expire') === false && stripos($visible, '10 detik') === false, $label . ': zero fast-expire button');

	// Zero PHP errors/warnings/notices
	$phpLeak = (preg_match('/\b(?:Fatal error|Parse error|Warning|Notice|Deprecated)\s*:/i', $html) === 1)
		|| (strpos($html, 'A PHP Error was encountered') !== false)
		|| (strpos($html, 'Severity:') !== false);
	ts_assert( ! $phpLeak, $label . ': zero PHP warnings/notices/deprecations');

	// Non-QR, non-diagram inline SVG icons use stroke-width="1.5"
	$badSvgs = 0;
	if (preg_match_all('/<svg\b([^>]*)>/i', $html, $svgMatches))
	{
		foreach ($svgMatches[1] as $attrs)
		{
			if (strpos($attrs, 'crispEdges') !== false || strpos($attrs, 'eai-pipe-svg') !== false)
			{
				continue;
			}
			if (strpos($attrs, 'stroke-width="1.5"') === false)
			{
				$badSvgs++;
			}
		}
	}
	ts_assert_eq(0, $badSvgs, $label . ': UI inline <svg> icons use stroke-width="1.5"');
}

function t7_signed_get(string $baseUrl, string $pathAndQuery, string $secret, string $source = 'CORE'): array
{
	require_once TIKETSYNC_ROOT . '/application/libraries/tiketsync/HmacSigner.php';
	$norm = HmacSigner::normalizePathAndQuery($pathAndQuery);
	$signed = HmacSigner::signRequest('GET', $norm, '', $secret, time());
	return t7_http('GET', $baseUrl . $norm, array(
		'Accept' => 'application/json',
		'X-Source-Service' => $source,
		'X-Service-Timestamp' => (string) $signed['timestamp'],
		'X-Service-Signature' => (string) $signed['signature'],
		'X-Correlation-ID' => 'corr-t7-' . bin2hex(random_bytes(4)),
	));
}

function t7_login(string $baseUrl, string $username, string $password, string $next = ''): array
{
	$loginUrl = $baseUrl . '/auth/login' . ($next !== '' ? ('?next=' . rawurlencode($next)) : '');
	$getResp = t7_http('GET', $loginUrl);
	$jar = t7_extract_cookies($getResp['headers']);
	$csrf = t7_extract_csrf($getResp['body']);
	$postData = array(
		'tiketsync_csrf' => $csrf,
		'username' => $username,
		'password' => $password,
	);
	if ($next !== '')
	{
		$postData['next'] = $next;
	}
	$postResp = t7_http(
		'POST',
		$baseUrl . '/auth/login',
		array('Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query($postData),
		$jar
	);
	$jar = array_merge($jar, t7_extract_cookies($postResp['headers']));
	return array(
		'resp' => $postResp,
		'jar' => $jar,
		'login_html' => $getResp['body'],
	);
}

// Static checks: offline vendor bundle + strict EAI secret boundary in Admin/Xray
$vendorFile = $rootDir . '/assets/js/vendor/html5-qrcode.min.js';
ts_assert(is_file($vendorFile) && filesize($vendorFile) > 50000, 'Offline vendor html5-qrcode.min.js bundled (>50KB)');

$scannerJs = $rootDir . '/assets/js/scanner.js';
$xrayJs = $rootDir . '/assets/js/xray.js';
ts_assert(is_file($scannerJs), 'assets/js/scanner.js exists');
ts_assert(is_file($xrayJs), 'assets/js/xray.js exists');

$adminSrc = is_file($rootDir . '/application/controllers/Admin.php') ? (string) file_get_contents($rootDir . '/application/controllers/Admin.php') : '';
$xraySrc = is_file($rootDir . '/application/controllers/Xray.php') ? (string) file_get_contents($rootDir . '/application/controllers/Xray.php') : '';
ts_assert($adminSrc !== '' && strpos($adminSrc, 'Gate_model') === false && strpos($adminSrc, 'Syncpay_model') === false, 'Admin.php respects strict EAI isolation (no Gate_model/Syncpay_model)');
ts_assert($adminSrc !== '' && strpos($adminSrc, 'APP_QR_SECRET') === false, 'Admin.php never reads APP_QR_SECRET');
ts_assert($xraySrc !== '' && strpos($xraySrc, 'APP_QR_SECRET') === false && strpos($xraySrc, 'dispatchPending') === false, 'Xray.php never reads APP_QR_SECRET or dispatches outbox');

if ($serverUp)
{
	// -----------------------------------------------------------------
	// Assertion 1: Unauthenticated GET /admin, /syncpay/console, /gate/scanner -> 302 /auth/login
	// -----------------------------------------------------------------
	foreach (array('/admin', '/syncpay/console', '/gate/scanner') as $protected)
	{
		$r = t7_http('GET', $baseUrl . $protected);
		ts_assert_eq(302, $r['status'], "Auth guard: unauthenticated GET {$protected} returns 302");
		ts_assert(strpos($r['location'], '/auth/login') !== false, "Auth guard: {$protected} redirects to /auth/login (got {$r['location']})");
	}

	// Verify login page is clean Mission Control offline HTML
	$loginPage = t7_http('GET', $baseUrl . '/auth/login');
	ts_assert_eq(200, $loginPage['status'], 'GET /auth/login returns 200');
	t7_assert_mission_control_clean($loginPage['body'], 'Login page', $baseUrl);

	// Invalid login fails cleanly (no session promoted)
	$badLogin = t7_login($baseUrl, 'admin', 'WrongPassword999');
	ts_assert(in_array($badLogin['resp']['status'], array(200, 401), true), 'Invalid admin password fails cleanly without redirect');
	$afterBad = t7_http('GET', $baseUrl . '/admin', array(), '', $badLogin['jar']);
	ts_assert_eq(302, $afterBad['status'], 'Invalid login does not grant access to /admin');

	// Safe ?next= open-redirect rejection (//evil.example, http://evil.example, CRLF)
	foreach (array('//evil.example/x', 'http://evil.example/x', "/admin\r\nSet-Cookie: a=b") as $evilNext)
	{
		$lr = t7_login($baseUrl, 'admin', 'AdminExpo2027!', $evilNext);
		ts_assert(strpos($lr['resp']['location'], 'evil.example') === false && strpos($lr['resp']['location'], "\r") === false, 'Auth rejects unsafe ?next=' . json_encode($evilNext));
		ts_assert(strpos($lr['resp']['location'], '/admin') !== false, 'Auth falls back to /admin on unsafe ?next=');
	}

	// -----------------------------------------------------------------
	// Assertion 3: ADMIN login succeeds with bcrypt password_verify()
	// -----------------------------------------------------------------
	$adminLogin = t7_login($baseUrl, 'admin', 'AdminExpo2027!');
	ts_assert_eq(302, $adminLogin['resp']['status'], 'ADMIN login redirects on success (302)');
	ts_assert(strpos($adminLogin['resp']['location'], '/admin') !== false, 'ADMIN redirects to /admin');
	$adminJar = $adminLogin['jar'];

	$dashResp = t7_http('GET', $baseUrl . '/admin', array(), '', $adminJar);
	ts_assert_eq(200, $dashResp['status'], 'ADMIN can access GET /admin');
	t7_assert_mission_control_clean($dashResp['body'], 'Admin Dashboard', $baseUrl);
	ts_assert(strpos($dashResp['body'], 'id="finance-simulator"') !== false && strpos($dashResp['body'], 'sim_fee_percent') !== false && strpos($dashResp['body'], 'sim_tax_percent') !== false, 'Admin Dashboard: renders interactive revenue, fee & tax simulator');
	ts_assert(strpos($dashResp['body'], 'Soundwave Campus Fest 2027') !== false && strpos($dashResp['body'], 'Bersih diterima') !== false, 'Admin Dashboard: renders per-event revenue breakdown table');

	$syncConsoleResp = t7_http('GET', $baseUrl . '/syncpay/console', array(), '', $adminJar);
	ts_assert_eq(200, $syncConsoleResp['status'], 'ADMIN can access GET /syncpay/console');
	t7_assert_mission_control_clean($syncConsoleResp['body'], 'SyncPay Console', $baseUrl);

	// -----------------------------------------------------------------
	// Seed a real paid order through buyer checkout + SyncPay confirm
	// -----------------------------------------------------------------
	$evPage = t7_http('GET', $baseUrl . '/event/soundwave-campus-fest-2027');
	$buyerJar = t7_extract_cookies($evPage['headers']);
	$coResp = t7_http(
		'POST',
		$baseUrl . '/checkout',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => t7_extract_csrf($evPage['body']),
			'event_id' => 1,
			'tier_id' => 1,
			'qty' => 2,
			'buyer_name' => 'Raka Rahasia',
			'buyer_email' => 'raka.pribadi@example.org',
			'buyer_phone' => '081298765432',
			'channel' => 'QRIS',
		)),
		$buyerJar
	);
	ts_assert_eq(201, $coResp['status'], 'Seed checkout creates HELD order');
	$orderCode = (string) ($coResp['json']['order_code'] ?? '');
	$chargeId = (string) ($coResp['json']['charge_id'] ?? '');
	ts_assert($orderCode !== '' && $chargeId !== '', 'Seed order_code and charge_id returned');

	$payPage = t7_http('GET', $baseUrl . '/syncpay/pay/' . rawurlencode($chargeId), array(), '', $buyerJar);
	$payJar = array_merge($buyerJar, t7_extract_cookies($payPage['headers']));
	$confirmResp = t7_http(
		'POST',
		$baseUrl . '/syncpay/pay/' . rawurlencode($chargeId) . '/confirm',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => t7_extract_csrf($payPage['body']),
			'channel' => 'QRIS',
			'outcome' => 'PAID',
		)),
		$payJar
	);
	ts_assert_eq(200, $confirmResp['status'], 'Seed payment confirms PAID');

	// Verify signed Gate internal read endpoints (/tickets and /outbox)
	$unauthTickets = t7_http('GET', $baseUrl . '/gate/api/v1/tickets');
	ts_assert_eq(401, $unauthTickets['status'], 'GET /gate/api/v1/tickets rejects unsigned call with 401');
	$unauthOutbox = t7_http('GET', $baseUrl . '/gate/api/v1/outbox');
	ts_assert_eq(401, $unauthOutbox['status'], 'GET /gate/api/v1/outbox rejects unsigned call with 401');

	$ticketsApi = t7_signed_get($baseUrl, '/gate/api/v1/tickets?order_code=' . rawurlencode($orderCode), $internalSecret);
	ts_assert_eq(200, $ticketsApi['status'], 'Signed GET /gate/api/v1/tickets returns 200');
	$issuedTickets = $ticketsApi['json']['tickets'] ?? array();
	ts_assert_eq(2, count($issuedTickets), 'Signed GET /gate/api/v1/tickets returns 2 tickets');
	ts_assert(strpos((string) $ticketsApi['body'], 'TS1.') === false, 'GET /gate/api/v1/tickets omits raw TS1 token');

	$outboxApi = t7_signed_get($baseUrl, '/gate/api/v1/outbox?limit=10', $internalSecret);
	ts_assert_eq(200, $outboxApi['status'], 'Signed GET /gate/api/v1/outbox returns 200');
	$outboxMsg = $outboxApi['json']['messages'][0] ?? array();
	ts_assert(isset($outboxMsg['qr_tokens']) && count($outboxMsg['qr_tokens']) === 2, 'GET /gate/api/v1/outbox returns freshly signed qr_tokens map');
	ts_assert(strpos((string) ($outboxMsg['payload_json'] ?? ''), 'TS1.') === false, 'outbox payload_json stays metadata-only (zero TS1)');

	$ticket1Id = (string) ($issuedTickets[0]['ticket_public_id'] ?? '');
	$ticket2Id = (string) ($issuedTickets[1]['ticket_public_id'] ?? '');
	$ticket1Token = (string) ($outboxMsg['qr_tokens'][$ticket1Id] ?? '');
	$ticket2Token = (string) ($outboxMsg['qr_tokens'][$ticket2Id] ?? '');
	ts_assert(strpos($ticket1Token, 'TS1.') === 0 && strpos($ticket2Token, 'TS1.') === 0, 'Freshly signed TS1 tokens retrieved via Gate outbox API');

	// Verify SyncPay Console shows the charge and webhook history with resend/tamper forms
	$syncConsoleAfter = t7_http('GET', $baseUrl . '/syncpay/console', array(), '', $adminJar);
	ts_assert(strpos($syncConsoleAfter['body'], $chargeId) !== false, 'SyncPay Console lists seeded charge');
	ts_assert(strpos($syncConsoleAfter['body'], '/syncpay/console/resend/' . $chargeId) !== false, 'SyncPay Console keeps resend POST route');
	ts_assert(strpos($syncConsoleAfter['body'], '/syncpay/console/tamper/' . $chargeId) !== false, 'SyncPay Console keeps tamper POST route');

	// Insert a PENDING outbox row to prove GET /xray never triggers dispatch
	$mysqli->query(
		"INSERT INTO gate_outbox_messages (order_code, channel, correlation_id, recipient, subject, payload_json, status, attempts, max_attempts, next_retry_at) "
		. "VALUES ('" . $mysqli->real_escape_string($orderCode) . "', 'SMTP_EMAIL', 'corr-pending-xray', 'raka.pribadi@example.org', 'Pending test', '{}', 'PENDING', 0, 3, '2020-01-01 00:00:00')"
	);

	// -----------------------------------------------------------------
	// Assertion 4: Public /xray and /api/xray/stream mask all PII, zero TS1/?k=, no outbox dispatch
	// -----------------------------------------------------------------
	$xrayHtmlResp = t7_http('GET', $baseUrl . '/xray');
	ts_assert_eq(200, $xrayHtmlResp['status'], 'Public GET /xray returns 200 without staff login');
	t7_assert_mission_control_clean($xrayHtmlResp['body'], 'X-Ray Monitor', $baseUrl);
	ts_assert(strpos($xrayHtmlResp['body'], 'raka.pribadi@example.org') === false, 'X-Ray HTML exposes zero raw buyer email');
	ts_assert(strpos($xrayHtmlResp['body'], '081298765432') === false, 'X-Ray HTML exposes zero raw buyer phone');
	ts_assert(strpos($xrayHtmlResp['body'], 'TS1.') === false && strpos($xrayHtmlResp['body'], '?k=') === false, 'X-Ray HTML exposes zero TS1 or ?k= tokens');
	ts_assert(strpos($xrayHtmlResp['body'], 'eai-pipe-svg') !== false, 'X-Ray HTML renders 3-service SVG pipe diagram');
	ts_assert(strpos($xrayHtmlResp['body'], '/assets/js/xray.js') !== false, 'X-Ray HTML loads xray.js');

	$xrayCountBefore = (int) $mysqli->query('SELECT COUNT(*) AS c FROM eai_wire_logs')->fetch_assoc()['c'];
	$xrayStreamResp = t7_http('GET', $baseUrl . '/api/xray/stream?after_id=0', array('Accept' => 'application/json'));
	ts_assert_eq(200, $xrayStreamResp['status'], 'Public GET /api/xray/stream?after_id=0 returns 200');
	$streamBody = (string) $xrayStreamResp['body'];
	$streamJson = $xrayStreamResp['json'];
	ts_assert(is_array($streamJson) && isset($streamJson['kpi'], $streamJson['events']), 'X-Ray stream returns structured KPI + events JSON');
	ts_assert(strpos($streamBody, 'raka.pribadi@example.org') === false, 'X-Ray stream masks raw email');
	ts_assert(strpos($streamBody, '081298765432') === false, 'X-Ray stream masks raw phone');
	ts_assert(strpos($streamBody, 'Raka Rahasia') === false, 'X-Ray stream masks raw buyer name');
	ts_assert(strpos($streamBody, 'TS1.') === false && strpos($streamBody, '?k=') === false, 'X-Ray stream exposes zero TS1 or ?k= tokens');
	ts_assert_eq(2, (int) ($streamJson['kpi']['sold_quota'] ?? -1), 'X-Ray KPI reports sold_quota=2 via signed internal summary API');

	$xrayCountAfter = (int) $mysqli->query('SELECT COUNT(*) AS c FROM eai_wire_logs')->fetch_assoc()['c'];
	ts_assert_eq($xrayCountBefore, $xrayCountAfter, 'X-Ray polling does not flood eai_wire_logs with GET /summary noise');

	$pendingRow = $mysqli->query("SELECT status FROM gate_outbox_messages WHERE channel = 'SMTP_EMAIL' LIMIT 1")->fetch_assoc();
	ts_assert_eq('PENDING', (string) ($pendingRow['status'] ?? ''), 'X-Ray never triggers outbox dispatch');

	// -----------------------------------------------------------------
	// Assertion 5: GET /admin/mailbox renders dynamic SVG QR from metadata-only payload_json
	// -----------------------------------------------------------------
	$mailboxResp = t7_http('GET', $baseUrl . '/admin/mailbox', array(), '', $adminJar);
	ts_assert_eq(200, $mailboxResp['status'], 'ADMIN can access GET /admin/mailbox');
	t7_assert_mission_control_clean($mailboxResp['body'], 'Admin Mailbox', $baseUrl);
	ts_assert(strpos($mailboxResp['body'], $orderCode) !== false, 'Mailbox lists seeded order');
	ts_assert(substr_count($mailboxResp['body'], 'crispEdges') >= 2, 'Mailbox renders dynamic pure-SVG QR codes for tickets');
	ts_assert(strpos($mailboxResp['body'], '/gate/outbox/dispatch') !== false, 'Mailbox includes manual Kirim ulang outbox form');

	// -----------------------------------------------------------------
	// Assertion 6: Admin CRUD creates Event + Tier cleanly; appears on GET / & Gate Scanner
	// -----------------------------------------------------------------
	$eventsPage = t7_http('GET', $baseUrl . '/admin/events', array(), '', $adminJar);
	ts_assert_eq(200, $eventsPage['status'], 'ADMIN can access GET /admin/events');
	t7_assert_mission_control_clean($eventsPage['body'], 'Admin Events', $baseUrl);
	ts_assert(
		preg_match('/name="price_idr"[^>]*min="1"[^>]*step="1"/', $eventsPage['body']) === 1
			&& preg_match('/name="tier_price_idr"[^>]*min="1"[^>]*step="1"/', $eventsPage['body']) === 1,
		'Admin Events inputs enforce min="1" and step="1" on price_idr and tier_price_idr'
	);
	$adminCsrf = t7_extract_csrf($eventsPage['body']);

	$newSlug = 'expo-malam-it-2027';
	$createEvZeroTier = t7_http(
		'POST',
		$baseUrl . '/admin/events/create',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => $adminCsrf,
			'title' => 'Expo Gratis Ditolak',
			'slug' => 'expo-gratis-ditolak',
			'venue' => 'Hall Z',
			'event_date' => '2027-01-29T19:00',
			'description' => 'Harus ditolak karena harga kategori 0 IDR.',
			'banner_theme' => 'cobalt',
			'status' => 'PUBLISHED',
			'tier_name' => 'Gratis',
			'tier_price_idr' => 0,
			'tier_total_quota' => 20,
		)),
		$adminJar
	);
	ts_assert_eq(422, $createEvZeroTier['status'], 'Admin rejects creating Event with 0 IDR initial tier (422)');
	ts_assert(($createEvZeroTier['json']['ok'] ?? true) === false, 'Zero-price initial tier returns ok=false');
	$zeroEvRow = $mysqli->query("SELECT id FROM core_events WHERE slug = 'expo-gratis-ditolak'")->fetch_assoc();
	ts_assert($zeroEvRow === null, 'Rejected zero-price initial tier does not create event');

	$createEv = t7_http(
		'POST',
		$baseUrl . '/admin/events/create',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => $adminCsrf,
			'title' => 'Expo Malam IT 2027',
			'slug' => $newSlug,
			'venue' => 'Hall C Kampus',
			'event_date' => '2027-01-29T19:00',
			'description' => 'Pameran proyek akhir integrasi aplikasi enterprise.',
			'banner_theme' => 'cobalt',
			'status' => 'PUBLISHED',
		)),
		$adminJar
	);
	ts_assert_eq(201, $createEv['status'], 'Admin creates new Event (201 JSON)');
	$newEventId = (int) ($createEv['json']['event']['id'] ?? 0);
	ts_assert($newEventId > 0, 'New event ID returned');

	$createZeroTier = t7_http(
		'POST',
		$baseUrl . '/admin/tiers/create',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => $adminCsrf,
			'event_id' => $newEventId,
			'name' => 'Gratis Ditolak',
			'price_idr' => 0,
			'total_quota' => 25,
			'sort_order' => 1,
		)),
		$adminJar
	);
	ts_assert_eq(422, $createZeroTier['status'], 'Admin rejects creating 0 IDR Tier (422)');
	ts_assert(($createZeroTier['json']['ok'] ?? true) === false, 'Zero-price Tier returns ok=false');

	$createOddPriceTier = t7_http(
		'POST',
		$baseUrl . '/admin/tiers/create',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => $adminCsrf,
			'event_id' => $newEventId,
			'name' => 'Early Bird 15500',
			'price_idr' => 15500,
			'total_quota' => 20,
			'sort_order' => 2,
		)),
		$adminJar
	);
	ts_assert_eq(201, $createOddPriceTier['status'], 'Admin accepts non-thousand positive Tier price 15500 IDR (201 JSON)');
	ts_assert_eq(15500, (int) ($createOddPriceTier['json']['tier']['price_idr'] ?? 0), 'Created 15500 IDR tier stores exact price_idr=15500');

	$createTier = t7_http(
		'POST',
		$baseUrl . '/admin/tiers/create',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => $adminCsrf,
			'event_id' => $newEventId,
			'name' => 'Reguler Expo',
			'price_idr' => 35000,
			'total_quota' => 40,
			'sort_order' => 1,
		)),
		$adminJar
	);
	ts_assert_eq(201, $createTier['status'], 'Admin creates new Tier (201 JSON)');

	$publicCatalog = t7_http('GET', $baseUrl . '/');
	ts_assert(strpos($publicCatalog['body'], 'Expo Malam IT 2027') !== false && strpos($publicCatalog['body'], 'Rp 35.000') !== false, 'New Event + Tier appear on public catalog GET /');

	// -----------------------------------------------------------------
	// Assertion 2: GATE role can access /gate/scanner & POST /gate/api/v1/checkin, gets 403 on /admin & /syncpay/console
	// -----------------------------------------------------------------
	$gateLogin = t7_login($baseUrl, 'gate', 'GateExpo2027!');
	ts_assert_eq(302, $gateLogin['resp']['status'], 'GATE login redirects on success');
	ts_assert(strpos($gateLogin['resp']['location'], '/gate/scanner') !== false, 'GATE redirects to /gate/scanner');
	$gateJar = $gateLogin['jar'];

	$gateAdmin = t7_http('GET', $baseUrl . '/admin', array(), '', $gateJar);
	ts_assert_eq(403, $gateAdmin['status'], 'GATE role gets 403 on /admin');
	$gateSyncpay = t7_http('GET', $baseUrl . '/syncpay/console', array(), '', $gateJar);
	ts_assert_eq(403, $gateSyncpay['status'], 'GATE role gets 403 on /syncpay/console');

	$scannerResp = t7_http('GET', $baseUrl . '/gate/scanner', array(), '', $gateJar);
	ts_assert_eq(200, $scannerResp['status'], 'GATE can access GET /gate/scanner');
	t7_assert_mission_control_clean($scannerResp['body'], 'Gate Scanner', $baseUrl);
	ts_assert(strpos($scannerResp['body'], 'assets/js/vendor/html5-qrcode.min.js') !== false, 'Scanner loads offline html5-qrcode.min.js');
	ts_assert(strpos($scannerResp['body'], 'assets/js/scanner.js') !== false, 'Scanner loads scanner.js');
	ts_assert(strpos($scannerResp['body'], $newSlug) !== false, 'New Event appears in Gate Scanner dropdown');
	ts_assert(strpos($scannerResp['body'], '/gate/api/v1/checkin') !== false, 'Scanner preserves /gate/api/v1/checkin form action');
	ts_assert(strpos($scannerResp['body'], 'data-csrf-name="tiketsync_csrf"') !== false, 'Scanner form exposes data-csrf-name');
	$qrReaderInner = preg_match('/<div\s+id="qr-reader"[^>]*>(.*?)<\/div>\s*<p\s+id="camera-status"/s', $scannerResp['body'], $qrm) === 1 ? $qrm[1] : '';
	ts_assert($qrReaderInner !== '' && strpos($qrReaderInner, 'id="camera-status"') === false, 'Scanner places #camera-status outside #qr-reader so Html5Qrcode.clearElement() preserves it');

	$gateCsrf = t7_extract_csrf($scannerResp['body']);
	$checkinNoCsrf = t7_http(
		'POST',
		$baseUrl . '/gate/api/v1/checkin',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'qr_token' => $ticket1Token,
			'event_ref' => 'soundwave-campus-fest-2027',
		)),
		$gateJar
	);
	ts_assert_eq(403, $checkinNoCsrf['status'], 'POST /gate/api/v1/checkin rejects missing CSRF with 403');

	$checkin1 = t7_http(
		'POST',
		$baseUrl . '/gate/api/v1/checkin',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => $gateCsrf,
			'qr_token' => $ticket1Token,
			'event_ref' => 'soundwave-campus-fest-2027',
		)),
		$gateJar
	);
	ts_assert_eq(200, $checkin1['status'], 'GATE check-in for ticket 1 returns 200');
	ts_assert_eq('VALID', (string) ($checkin1['json']['verdict'] ?? ''), 'GATE check-in verdict is VALID');

	// -----------------------------------------------------------------
	// Assertion 7: Admin "Void tiket" calls POST /gate/api/v1/tickets/{id}/void; Gate scan returns VOIDED
	// -----------------------------------------------------------------
	$dashWithTickets = t7_http('GET', $baseUrl . '/admin', array(), '', $adminJar);
	ts_assert(strpos($dashWithTickets['body'], '/admin/tickets/' . $ticket2Id . '/void') !== false, 'Admin dashboard shows Void tiket action for active ticket');
	$voidResp = t7_http(
		'POST',
		$baseUrl . '/admin/tickets/' . rawurlencode($ticket2Id) . '/void',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => $adminCsrf)),
		$adminJar
	);
	ts_assert_eq(200, $voidResp['status'], 'Admin void tiket returns 200');
	ts_assert_eq('VOIDED', (string) ($voidResp['json']['ticket']['status'] ?? ''), 'Voided ticket status is VOIDED');

	$checkinVoided = t7_http(
		'POST',
		$baseUrl . '/gate/api/v1/checkin',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => $gateCsrf,
			'qr_token' => $ticket2Token,
			'event_ref' => 'soundwave-campus-fest-2027',
		)),
		$gateJar
	);
	ts_assert_eq(409, $checkinVoided['status'], 'Scanning voided ticket returns 409');
	ts_assert_eq('VOIDED', (string) ($checkinVoided['json']['verdict'] ?? ''), 'Scanning voided ticket verdict is VOIDED');

	// GET /auth/logout must be rejected (405) without clearing session; POST /auth/logout with CSRF logs out
	$getLogoutResp = t7_http('GET', $baseUrl . '/auth/logout', array(), '', $adminJar);
	ts_assert_eq(405, $getLogoutResp['status'], 'GET /auth/logout is rejected with 405 method_not_allowed');
	$stillLoggedIn = t7_http('GET', $baseUrl . '/admin', array(), '', $adminJar);
	ts_assert_eq(200, $stillLoggedIn['status'], 'Rejected GET /auth/logout preserves active ADMIN session');

	// ADMIN-only organizer management page + UI hygiene
	$orgPage = t7_http('GET', $baseUrl . '/admin/organizers', array(), '', $adminJar);
	ts_assert_eq(200, $orgPage['status'], 'ADMIN can open /admin/organizers');
	t7_assert_mission_control_clean($orgPage['body'], 'Admin Organizers', $baseUrl);
	ts_assert(strpos($orgPage['body'], 'BEM Fakultas') !== false && strpos($orgPage['body'], 'HMTI Kampus') !== false, 'Admin Organizers lists seeded organizers');

	// ORGANIZER RBAC & strict data isolation (eo_bem owns BEM Fakultas, must NOT manage HMTI Kampus)
	$eoLoginGet = t7_http('GET', $baseUrl . '/auth/login', array(), '', array());
	$eoJar = t7_extract_cookies($eoLoginGet['headers']);
	$eoCsrf = t7_extract_csrf($eoLoginGet['body']);
	$eoLoginPost = t7_http(
		'POST',
		$baseUrl . '/auth/login',
		array('Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => $eoCsrf, 'username' => 'eo_bem', 'password' => 'EoBem2027!')),
		$eoJar
	);
	$eoJar = array_merge($eoJar, t7_extract_cookies($eoLoginPost['headers']));
	ts_assert_eq(302, $eoLoginPost['status'], 'ORGANIZER eo_bem login redirects with 302');

	$eoDash = t7_http('GET', $baseUrl . '/admin', array(), '', $eoJar);
	ts_assert_eq(200, $eoDash['status'], 'ORGANIZER eo_bem can open /admin dashboard');
	t7_assert_mission_control_clean($eoDash['body'], 'Organizer Dashboard', $baseUrl);
	ts_assert(strpos($eoDash['body'], 'Soundwave Campus Fest 2027') !== false, 'ORGANIZER eo_bem sees own event on dashboard');
	ts_assert(strpos($eoDash['body'], 'Tech Integration Summit 2027') === false, 'ORGANIZER eo_bem does NOT see HMTI event on dashboard');

	$eoEvents = t7_http('GET', $baseUrl . '/admin/events', array(), '', $eoJar);
	ts_assert_eq(200, $eoEvents['status'], 'ORGANIZER eo_bem can open /admin/events');
	t7_assert_mission_control_clean($eoEvents['body'], 'Organizer Events', $baseUrl);
	ts_assert(strpos($eoEvents['body'], 'Soundwave Campus Fest 2027') !== false, 'ORGANIZER eo_bem sees BEM event in /admin/events');
	ts_assert(strpos($eoEvents['body'], 'Tech Integration Summit 2027') === false, 'ORGANIZER eo_bem does NOT see HMTI event in /admin/events');

	// Forbidden platform-only routes for ORGANIZER
	ts_assert_eq(403, t7_http('GET', $baseUrl . '/admin/organizers', array(), '', $eoJar)['status'], 'ORGANIZER is blocked (403) from /admin/organizers');
	ts_assert_eq(403, t7_http('GET', $baseUrl . '/admin/mailbox', array(), '', $eoJar)['status'], 'ORGANIZER is blocked (403) from /admin/mailbox');
	ts_assert_eq(403, t7_http('GET', $baseUrl . '/syncpay/console', array(), '', $eoJar)['status'], 'ORGANIZER is blocked (403) from /syncpay/console');

	// Cross-organizer event status & tier creation blocked (HMTI event id=2)
	$eoDashCsrf = t7_extract_csrf($eoEvents['body']);
	$crossStatus = t7_http(
		'POST',
		$baseUrl . '/admin/events/2/status',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => $eoDashCsrf, 'status' => 'CLOSED')),
		$eoJar
	);
	ts_assert_eq(403, $crossStatus['status'], 'ORGANIZER eo_bem is blocked (403) from modifying HMTI event status');
	$crossTier = t7_http(
		'POST',
		$baseUrl . '/admin/tiers/create',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => $eoDashCsrf, 'event_id' => 2, 'name' => 'Hack Tier', 'price_idr' => 10000, 'total_quota' => 5)),
		$eoJar
	);
	ts_assert_eq(403, $crossTier['status'], 'ORGANIZER eo_bem is blocked (403) from adding tier to HMTI event');

	// ORGANIZER scanner is scoped strictly to own events
	$eoScanner = t7_http('GET', $baseUrl . '/gate/scanner', array(), '', $eoJar);
	ts_assert_eq(200, $eoScanner['status'], 'ORGANIZER eo_bem can open /gate/scanner');
	ts_assert(strpos($eoScanner['body'], 'soundwave-campus-fest-2027') !== false, 'ORGANIZER scanner includes own BEM event');
	ts_assert(strpos($eoScanner['body'], 'tech-integration-summit-2027') === false, 'ORGANIZER scanner excludes HMTI event');
	$eoScanCsrf = t7_extract_csrf($eoScanner['body']);
	$crossScan = t7_http(
		'POST',
		$baseUrl . '/gate/api/v1/checkin',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => $eoScanCsrf, 'qr_token' => $ticket2Token, 'event_ref' => 'tech-integration-summit-2027')),
		$eoJar
	);
	ts_assert_eq(403, $crossScan['status'], 'ORGANIZER eo_bem is blocked (403) from scanning HMTI event');

	// Anti-fake-event curation workflow: permit_ref required, forced PENDING_REVIEW, ADMIN-only approve/reject
	$noPermitEv = t7_http(
		'POST',
		$baseUrl . '/admin/events/create',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => $eoDashCsrf,
			'title' => 'Konser Bodong Tanpa Izin',
			'venue' => 'Lapangan Timur',
			'event_date' => '2027-02-20T19:00',
			'description' => 'Acara uji tanpa nomor surat izin.',
			'banner_theme' => 'cobalt',
			'status' => 'PUBLISHED',
		)),
		$eoJar
	);
	ts_assert_eq(422, $noPermitEv['status'], 'ORGANIZER event creation without permit_ref returns 422');

	$pendingEv = t7_http(
		'POST',
		$baseUrl . '/admin/events/create',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array(
			'tiketsync_csrf' => $eoDashCsrf,
			'title' => 'Festival Musik Kurasi 2027',
			'slug' => 'festival-musik-kurasi-2027',
			'venue' => 'Lapangan Tengah Kampus',
			'event_date' => '2027-02-22T18:30',
			'description' => 'Festival resmi yang diajukan untuk ditinjau admin.',
			'banner_theme' => 'amber',
			'status' => 'PUBLISHED',
			'permit_ref' => 'SK-BEM/099/II/2027',
			'tier_name' => 'Presale',
			'tier_price_idr' => 60000,
			'tier_total_quota' => 50,
		)),
		$eoJar
	);
	ts_assert_eq(201, $pendingEv['status'], 'ORGANIZER event submission with permit_ref returns 201');
	ts_assert_eq('PENDING_REVIEW', (string) ($pendingEv['json']['event']['status'] ?? ''), 'ORGANIZER submission is forced to PENDING_REVIEW even if POST requests PUBLISHED');
	$pendingEvId = (int) ($pendingEv['json']['event']['id'] ?? 0);
	ts_assert($pendingEvId > 0, 'Pending review event ID returned');

	$publicWhilePending = t7_http('GET', $baseUrl . '/', array(), '', array());
	ts_assert(strpos($publicWhilePending['body'], 'Festival Musik Kurasi 2027') === false, 'PENDING_REVIEW event is NOT visible on public catalog');

	$selfApprove = t7_http(
		'POST',
		$baseUrl . '/admin/events/' . $pendingEvId . '/status',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => $eoDashCsrf, 'status' => 'PUBLISHED')),
		$eoJar
	);
	ts_assert_eq(403, $selfApprove['status'], 'ORGANIZER cannot self-approve own event to PUBLISHED (403)');

	// Refresh admin CSRF and test REJECTED (requires review_note) -> PUBLISHED
	$adminEvFresh = t7_http('GET', $baseUrl . '/admin/events', array(), '', $adminJar);
	$adminEvCsrf = t7_extract_csrf($adminEvFresh['body']);
	$rejectNoNote = t7_http(
		'POST',
		$baseUrl . '/admin/events/' . $pendingEvId . '/status',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => $adminEvCsrf, 'status' => 'REJECTED', 'review_note' => '')),
		$adminJar
	);
	ts_assert_eq(422, $rejectNoNote['status'], 'ADMIN rejecting event without review_note returns 422');

	$rejectOk = t7_http(
		'POST',
		$baseUrl . '/admin/events/' . $pendingEvId . '/status',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => $adminEvCsrf, 'status' => 'REJECTED', 'review_note' => 'Lampiran izin belum terbaca jelas.')),
		$adminJar
	);
	ts_assert_eq(200, $rejectOk['status'], 'ADMIN rejecting event with review_note returns 200');
	$eoEventsAfterReject = t7_http('GET', $baseUrl . '/admin/events', array(), '', $eoJar);
	ts_assert(strpos($eoEventsAfterReject['body'], 'Lampiran izin belum terbaca jelas.') !== false, 'ORGANIZER sees ADMIN rejection note in /admin/events');

	$approveOk = t7_http(
		'POST',
		$baseUrl . '/admin/events/' . $pendingEvId . '/status',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => $adminEvCsrf, 'status' => 'PUBLISHED', 'review_note' => 'Surat izin sudah diverifikasi.')),
		$adminJar
	);
	ts_assert_eq(200, $approveOk['status'], 'ADMIN approving event to PUBLISHED returns 200');
	$publicAfterApprove = t7_http('GET', $baseUrl . '/', array(), '', array());
	ts_assert(strpos($publicAfterApprove['body'], 'Festival Musik Kurasi 2027') !== false, 'Approved event now appears on public catalog');

	// Organizer kill-switch: disabling HMTI blocks eo_hmti login AND hides HMTI events from public catalog
	$adminOrgPage = t7_http('GET', $baseUrl . '/admin/organizers', array(), '', $adminJar);
	$adminOrgCsrf = t7_extract_csrf($adminOrgPage['body']);
	$disableHmti = t7_http(
		'POST',
		$baseUrl . '/admin/organizers/2/status',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => $adminOrgCsrf, 'is_active' => 0)),
		$adminJar
	);
	ts_assert_eq(200, $disableHmti['status'], 'ADMIN disables HMTI Kampus organizer (200)');

	$hmtiLoginGet = t7_http('GET', $baseUrl . '/auth/login', array(), '', array());
	$hmtiJar = t7_extract_cookies($hmtiLoginGet['headers']);
	$hmtiCsrf = t7_extract_csrf($hmtiLoginGet['body']);
	$hmtiBlocked = t7_http(
		'POST',
		$baseUrl . '/auth/login',
		array('Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => $hmtiCsrf, 'username' => 'eo_hmti', 'password' => 'EoHmti2027!')),
		$hmtiJar
	);
	ts_assert_eq(403, $hmtiBlocked['status'], 'Deactivated organizer eo_hmti login is blocked with 403');
	$publicWhileDisabled = t7_http('GET', $baseUrl . '/', array(), '', array());
	ts_assert(strpos($publicWhileDisabled['body'], 'Tech Integration Summit 2027') === false, 'Deactivated organizer events are hidden from public catalog');

	$enableHmti = t7_http(
		'POST',
		$baseUrl . '/admin/organizers/2/status',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => $adminOrgCsrf, 'is_active' => 1)),
		$adminJar
	);
	ts_assert_eq(200, $enableHmti['status'], 'ADMIN reactivates HMTI Kampus organizer (200)');
	$publicAfterReenable = t7_http('GET', $baseUrl . '/', array(), '', array());
	ts_assert(strpos($publicAfterReenable['body'], 'Tech Integration Summit 2027') !== false, 'Reactivated organizer events reappear on public catalog');

	$logoutResp = t7_http(
		'POST',
		$baseUrl . '/auth/logout',
		array('Content-Type' => 'application/x-www-form-urlencoded'),
		http_build_query(array('tiketsync_csrf' => $adminCsrf)),
		$adminJar
	);
	ts_assert_eq(302, $logoutResp['status'], 'POST /auth/logout redirects to /auth/login');
	$afterLogout = t7_http('GET', $baseUrl . '/admin', array(), '', array_merge($adminJar, t7_extract_cookies($logoutResp['headers'])));
	ts_assert_eq(302, $afterLogout['status'], 'After logout, GET /admin redirects to /auth/login');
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
