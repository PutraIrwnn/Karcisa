<?php
/**
 * TiketSync 3-Port Real TCP Concurrency & Security Stress Suite
 *
 * Spawns three independent PHP built-in HTTP servers:
 *   - 127.0.0.1:18081 (Core & Inventory)
 *   - 127.0.0.1:18082 (SyncPay Gateway)
 *   - 127.0.0.1:18083 (Gate, Ticket & Notification Hub)
 *
 * Forces INTERNAL_TRANSPORT=curl with SERVICE_BASE_URL_* overrides so every
 * cross-service hop traverses real TCP loopback sockets against tiketsync_test.
 *
 * Usage: php tests/concurrency/stress_3port_demo.php
 */

require_once dirname(__DIR__) . '/bootstrap.php';
require_once TIKETSYNC_ROOT . '/application/libraries/tiketsync/HmacSigner.php';

if ( ! function_exists('curl_multi_init'))
{
	fwrite(STDERR, "[FAIL] ext-curl is required to run stress_3port_demo.php\n");
	exit(1);
}

$corePort = 18081;
$syncpayPort = 18082;
$gatePort = 18083;

$coreUrl = 'http://127.0.0.1:' . $corePort;
$syncpayUrl = 'http://127.0.0.1:' . $syncpayPort;
$gateUrl = 'http://127.0.0.1:' . $gatePort;

$dbHost = (string) tiketsync_config('DB_HOST', '127.0.0.1');
$dbPort = (int) tiketsync_config('DB_PORT', 3306);
$dbUser = (string) tiketsync_config('DB_USER', 'root');
$dbName = (string) (getenv('TIKETSYNC_TEST_DB_NAME') !== false ? getenv('TIKETSYNC_TEST_DB_NAME') : 'tiketsync_test');

/**
 * Determine a working MySQL password matching bootstrap.php so child servers connect cleanly.
 */
function resolve_test_db_password(string $host, string $user, int $port): string
{
	$envPass = getenv('TIKETSYNC_TEST_DB_PASS');
	$candidates = ($envPass !== false)
		? array($envPass)
		: array((string) tiketsync_config('DB_PASSWORD', ''), 'root', '');
	$candidates = array_values(array_unique($candidates));

	foreach ($candidates as $pass)
	{
		$attempt = @new mysqli($host, $user, $pass, '', $port);
		if ($attempt && ! $attempt->connect_errno)
		{
			$attempt->close();
			return $pass;
		}
	}

	throw new RuntimeException('Unable to connect to MySQL test server at ' . $host . ':' . $port);
}

/**
 * Parse raw HTTP headers into associative array + updated cookie jar.
 */
function parse_http_response(string $rawResponse, int $headerSize): array
{
	$rawHeaders = substr($rawResponse, 0, $headerSize);
	$body = substr($rawResponse, $headerSize);
	$headers = array();
	$setCookies = array();

	$lines = preg_split("/\r\n|\n|\r/", $rawHeaders);
	if (is_array($lines))
	{
		foreach ($lines as $line)
		{
			$colon = strpos($line, ':');
			if ($colon === false)
			{
				continue;
			}
			$name = trim(substr($line, 0, $colon));
			$value = trim(substr($line, $colon + 1));
			if (strcasecmp($name, 'Set-Cookie') === 0)
			{
				$setCookies[] = $value;
			}
			elseif ($name !== '')
			{
				$headers[strtolower($name)] = $value;
			}
		}
	}

	return array(
		'headers' => $headers,
		'set_cookies' => $setCookies,
		'body' => $body,
		'json' => ($body !== '' ? json_decode($body, true) : null),
	);
}

function merge_cookies(array $jar, array $setCookies): array
{
	foreach ($setCookies as $sc)
	{
		$parts = explode(';', $sc);
		$nv = trim($parts[0]);
		$eq = strpos($nv, '=');
		if ($eq === false)
		{
			continue;
		}
		$name = trim(substr($nv, 0, $eq));
		$val = trim(substr($nv, $eq + 1));

		$expired = false;
		foreach (array_slice($parts, 1) as $attr)
		{
			$attrLower = strtolower(trim($attr));
			if ($attrLower === 'max-age=0' || strpos($attrLower, 'max-age=-') === 0)
			{
				$expired = true;
			}
		}

		if ($val === '' || $expired)
		{
			unset($jar[$name]);
		}
		else
		{
			$jar[$name] = $val;
		}
	}

	return $jar;
}

function format_cookie_header(array $jar): string
{
	$pairs = array();
	foreach ($jar as $k => $v)
	{
		$pairs[] = $k . '=' . $v;
	}
	return implode('; ', $pairs);
}

function extract_csrf_token(string $html, string $fieldName = 'tiketsync_csrf'): string
{
	$quoted = preg_quote($fieldName, '/');
	if (preg_match('/name="' . $quoted . '"\s+value="([^"]+)"/', $html, $m) === 1)
	{
		return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
	}
	if (preg_match('/value="([^"]+)"\s+name="' . $quoted . '"/', $html, $m) === 1)
	{
		return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
	}
	return '';
}

function http_single(string $method, string $url, array $opts = array()): array
{
	$ch = curl_init($url);
	$headers = isset($opts['headers']) ? $opts['headers'] : array();
	if (isset($opts['cookies']) && is_array($opts['cookies']) && count($opts['cookies']) > 0)
	{
		$headers[] = 'Cookie: ' . format_cookie_header($opts['cookies']);
	}

	curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
	curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_HEADER, true);
	curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
	curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
	curl_setopt($ch, CURLOPT_TIMEOUT, isset($opts['timeout']) ? (int) $opts['timeout'] : 20);

	if (array_key_exists('body', $opts))
	{
		curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['body']);
	}

	$t0 = microtime(true);
	$raw = curl_exec($ch);
	$ms = (int) round((microtime(true) - $t0) * 1000);
	$err = ($raw === false) ? curl_error($ch) : '';
	$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	curl_close($ch);

	if ($raw === false)
	{
		return array('status' => 0, 'body' => '', 'json' => null, 'headers' => array(), 'set_cookies' => array(), 'error' => $err, 'ms' => $ms);
	}

	$parsed = parse_http_response((string) $raw, $headerSize);
	$parsed['status'] = $status;
	$parsed['error'] = '';
	$parsed['ms'] = $ms;
	return $parsed;
}

/**
 * Execute an array of request specs concurrently via curl_multi.
 *
 * @param array<int,array{method:string,url:string,headers?:array,cookies?:array,body?:string,tag?:string}> $requests
 * @return array<int,array>
 */
function http_multi(array $requests, int $timeoutSec = 30): array
{
	$mh = curl_multi_init();
	$handles = array();
	$t0 = microtime(true);

	foreach ($requests as $idx => $req)
	{
		$ch = curl_init($req['url']);
		$headers = isset($req['headers']) ? $req['headers'] : array();
		if (isset($req['cookies']) && is_array($req['cookies']) && count($req['cookies']) > 0)
		{
			$headers[] = 'Cookie: ' . format_cookie_header($req['cookies']);
		}

		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($req['method']));
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_HEADER, true);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSec);

		if (array_key_exists('body', $req))
		{
			curl_setopt($ch, CURLOPT_POSTFIELDS, $req['body']);
		}

		curl_multi_add_handle($mh, $ch);
		$handles[$idx] = $ch;
	}

	$running = null;
	do
	{
		$mrc = curl_multi_exec($mh, $running);
		if ($running > 0)
		{
			curl_multi_select($mh, 0.05);
		}
	} while ($running > 0 && $mrc === CURLM_OK);

	$wallMs = (int) round((microtime(true) - $t0) * 1000);
	$results = array();

	foreach ($handles as $idx => $ch)
	{
		$err = curl_error($ch);
		$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
		$latencyMs = (int) round(((float) curl_getinfo($ch, CURLINFO_TOTAL_TIME)) * 1000);
		$raw = curl_multi_getcontent($ch);

		if ($err !== '' || $raw === null)
		{
			$results[$idx] = array(
				'tag' => isset($requests[$idx]['tag']) ? (string) $requests[$idx]['tag'] : (string) $idx,
				'status' => $status,
				'body' => '',
				'json' => null,
				'headers' => array(),
				'set_cookies' => array(),
				'error' => $err,
				'ms' => $latencyMs,
				'wall_ms' => $wallMs,
			);
		}
		else
		{
			$parsed = parse_http_response((string) $raw, $headerSize);
			$parsed['tag'] = isset($requests[$idx]['tag']) ? (string) $requests[$idx]['tag'] : (string) $idx;
			$parsed['status'] = $status;
			$parsed['error'] = '';
			$parsed['ms'] = $latencyMs;
			$parsed['wall_ms'] = $wallMs;
			$results[$idx] = $parsed;
		}

		curl_multi_remove_handle($mh, $ch);
		curl_close($ch);
	}

	curl_multi_close($mh);
	return $results;
}

function build_child_env(array $overrides): array
{
	$base = getenv();
	if ( ! is_array($base))
	{
		$base = array();
	}
	foreach ($overrides as $k => $v)
	{
		$base[$k] = (string) $v;
	}
	return $base;
}

function wait_for_server(string $url, int $timeoutSec = 10): bool
{
	$deadline = microtime(true) + $timeoutSec;
	while (microtime(true) < $deadline)
	{
		$resp = http_single('GET', $url, array('timeout' => 2));
		if ($resp['status'] >= 200 && $resp['status'] < 400)
		{
			return true;
		}
		usleep(100000);
	}
	return false;
}

function kill_process_entry(array $entry): void
{
	$proc = $entry['proc'];
	if ( ! is_resource($proc))
	{
		return;
	}

	$status = proc_get_status($proc);
	$pid = isset($status['pid']) ? (int) $status['pid'] : 0;

	@proc_terminate($proc);
	if (PHP_OS_FAMILY === 'Windows' && $pid > 0)
	{
		@exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
	}
	usleep(100000);
	@proc_close($proc);
}

$dbPass = resolve_test_db_password($dbHost, $dbUser, $dbPort);
$db = tiketsync_test_db(true);
tiketsync_test_reset_db($db, $dbName);

$internalSecret = (string) tiketsync_config('INTERNAL_EAI_SECRET');
$webhookSecret = (string) tiketsync_config('SYNCPAY_WEBHOOK_SECRET');
$qrSecret = (string) tiketsync_config('APP_QR_SECRET');
$orderAccessSecret = (string) tiketsync_config('ORDER_ACCESS_SECRET');

$pidTag = getmypid();
$routerFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tiketsync_stress_router_' . $pidTag . '.php';
$routerCode = <<<'PHPROUTER'
<?php
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$docRoot = $_SERVER['DOCUMENT_ROOT'] ?? getcwd();
$fullPath = $docRoot . str_replace('/', DIRECTORY_SEPARATOR, (string) $uriPath);
if ($uriPath !== '/' && is_file($fullPath))
{
	return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
require $docRoot . DIRECTORY_SEPARATOR . 'index.php';
PHPROUTER;
file_put_contents($routerFile, $routerCode);

$childEnv = build_child_env(array(
	'CI_ENV' => 'production',
	'CHECKOUT_RATE_LIMIT_PER_MIN' => '0',
	'INTERNAL_TRANSPORT' => 'curl',
	'INTERNAL_BASE_URL' => '',
	'SERVICE_BASE_URL_CORE' => $coreUrl,
	'SERVICE_BASE_URL_SYNCPAY' => $syncpayUrl,
	'SERVICE_BASE_URL_GATE' => $gateUrl,
	'DB_HOST' => $dbHost,
	'DB_PORT' => (string) $dbPort,
	'DB_USER' => $dbUser,
	'DB_PASSWORD' => $dbPass,
	'DB_NAME' => $dbName,
	'APP_QR_SECRET' => $qrSecret,
	'INTERNAL_EAI_SECRET' => $internalSecret,
	'SYNCPAY_WEBHOOK_SECRET' => $webhookSecret,
	'ORDER_ACCESS_SECRET' => $orderAccessSecret,
));

$servers = array(
	'CORE' => array('host' => '127.0.0.1:' . $corePort, 'probe' => $coreUrl . '/auth/login'),
	'SYNCPAY' => array('host' => '127.0.0.1:' . $syncpayPort, 'probe' => $syncpayUrl . '/auth/login'),
	'GATE' => array('host' => '127.0.0.1:' . $gatePort, 'probe' => $gateUrl . '/auth/login'),
);

$procs = array();
$tempFiles = array($routerFile);

try
{
	echo "=== Starting 3 Independent PHP Servers (real TCP curl) ===\n";
	foreach ($servers as $name => $meta)
	{
		$logOut = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tiketsync_' . strtolower($name) . '_' . $pidTag . '.log';
		$tempFiles[] = $logOut;

		$cmd = array(PHP_BINARY, '-S', $meta['host'], '-t', TIKETSYNC_ROOT, $routerFile);
		$descriptors = array(
			0 => array('pipe', 'r'),
			1 => array('file', $logOut, 'a'),
			2 => array('file', $logOut, 'a'),
		);

		$proc = proc_open($cmd, $descriptors, $pipes, TIKETSYNC_ROOT, $childEnv, array('bypass_shell' => true));
		if ( ! is_resource($proc))
		{
			throw new RuntimeException('Failed spawning ' . $name . ' server on ' . $meta['host']);
		}
		if (isset($pipes[0]) && is_resource($pipes[0]))
		{
			fclose($pipes[0]);
		}

		$procs[$name] = array('proc' => $proc, 'log' => $logOut, 'host' => $meta['host']);
	}

	foreach ($servers as $name => $meta)
	{
		if ( ! wait_for_server($meta['probe'], 10))
		{
			$logSnippet = is_file($procs[$name]['log']) ? trim((string) file_get_contents($procs[$name]['log'])) : '';
			throw new RuntimeException($name . ' server failed health probe at ' . $meta['probe'] . "\n" . $logSnippet);
		}
		echo "[READY] {$name} at http://{$meta['host']}\n";
	}
	echo "\n";

	// -----------------------------------------------------------------
	// Scenario 1: War Tiket (20 concurrent POST /checkout for 3 seats)
	// -----------------------------------------------------------------
	echo "=== Scenario 1: War Tiket (20 concurrent checkouts for 3 seats) ===\n";
	$db->query("INSERT INTO core_ticket_tiers (event_id, name, price_idr, total_quota, held_quota, sold_quota, sort_order) VALUES (1, 'Stress War Tier', 50000, 3, 0, 0, 99)");
	$stressTierId = (int) $db->insert_id;
	ts_assert($stressTierId > 0, 'Created isolated test tier with total_quota=3 in tiketsync_test');

	$csrfFetchReqs = array();
	for ($i = 0; $i < 20; $i++)
	{
		$csrfFetchReqs[$i] = array(
			'method' => 'GET',
			'url' => $coreUrl . '/event/soundwave-campus-fest-2027',
			'tag' => 'buyer-' . ($i + 1),
		);
	}
	$csrfPages = http_multi($csrfFetchReqs, 30);

	$checkoutReqs = array();
	for ($i = 0; $i < 20; $i++)
	{
		$cookies = merge_cookies(array(), $csrfPages[$i]['set_cookies']);
		$csrfToken = extract_csrf_token($csrfPages[$i]['body']);
		if ($csrfToken === '')
		{
			throw new RuntimeException('Missing CSRF token for buyer ' . ($i + 1) . ' (HTTP ' . $csrfPages[$i]['status'] . ')');
		}
		$checkoutReqs[$i] = array(
			'method' => 'POST',
			'url' => $coreUrl . '/checkout',
			'tag' => 'buyer-' . ($i + 1),
			'cookies' => $cookies,
			'headers' => array(
				'Accept: application/json',
				'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
			),
			'body' => http_build_query(array(
				'tiketsync_csrf' => $csrfToken,
				'event_id' => 1,
				'tier_id' => $stressTierId,
				'qty' => 1,
				'buyer_name' => 'Buyer Stress ' . ($i + 1),
				'buyer_email' => 'stress' . ($i + 1) . '@example.com',
				'buyer_phone' => '08120000' . str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
				'channel' => 'QRIS',
			)),
		);
	}

	$warRes = http_multi($checkoutReqs, 45);
	$warOk = 0;
	$warConflict = 0;
	$warOther = array();
	$warWallMs = isset($warRes[0]['wall_ms']) ? (int) $warRes[0]['wall_ms'] : 0;

	foreach ($warRes as $r)
	{
		if (in_array($r['status'], array(200, 201, 302), true))
		{
			$warOk++;
		}
		elseif ($r['status'] === 409)
		{
			$warConflict++;
		}
		else
		{
			$warOther[] = $r['tag'] . ':HTTP_' . $r['status'] . ($r['error'] !== '' ? '(' . $r['error'] . ')' : '');
		}
	}

	$tierRow = $db->query('SELECT total_quota, held_quota, sold_quota FROM core_ticket_tiers WHERE id = ' . $stressTierId)->fetch_assoc();
	$heldOrderCount = (int) $db->query("SELECT COUNT(*) AS c FROM core_orders WHERE tier_id = {$stressTierId} AND status = 'HELD'")->fetch_assoc()['c'];

	ts_assert_eq(3, $warOk, 'War tiket: exact 3 checkouts succeeded');
	ts_assert_eq(17, $warConflict, 'War tiket: exact 17 checkouts rejected with 409');
	ts_assert_eq(0, count($warOther), 'War tiket: zero HTTP 500, deadlock, or curl errors (' . implode(', ', $warOther) . ')');
	ts_assert_eq(3, (int) $tierRow['held_quota'], 'War tiket: DB held_quota == 3');
	ts_assert_eq(0, (int) $tierRow['sold_quota'], 'War tiket: DB sold_quota == 0');
	ts_assert_eq(3, $heldOrderCount, 'War tiket: DB HELD order count == 3');
	echo "[METRIC] War tiket: {$warOk}/20 OK | {$warConflict} rejected 409 | held_quota={$tierRow['held_quota']} | sold_quota={$tierRow['sold_quota']} | wall={$warWallMs}ms\n\n";

	// -----------------------------------------------------------------
	// Scenario 2: Webhook Attack (5 parallel duplicate PAID + 1 tampered)
	// -----------------------------------------------------------------
	echo "=== Scenario 2: Webhook Attack (5 duplicate PAID + 1 tampered HMAC) ===\n";
	$evPage = http_single('GET', $coreUrl . '/event/soundwave-campus-fest-2027');
	$evCookies = merge_cookies(array(), $evPage['set_cookies']);
	$evCsrf = extract_csrf_token($evPage['body']);
	$orderQty = 2;

	$seedOrderResp = http_single('POST', $coreUrl . '/checkout', array(
		'cookies' => $evCookies,
		'headers' => array(
			'Accept: application/json',
			'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
		),
		'body' => http_build_query(array(
			'tiketsync_csrf' => $evCsrf,
			'event_id' => 1,
			'tier_id' => 2,
			'qty' => $orderQty,
			'buyer_name' => 'Webhook Test Buyer',
			'buyer_email' => 'webhook.stress@example.com',
			'buyer_phone' => '081234567899',
			'channel' => 'QRIS',
		)),
	));

	ts_assert($seedOrderResp['status'] === 201 && is_array($seedOrderResp['json']), 'Created fresh 2-ticket order for webhook & gate tests (HTTP ' . $seedOrderResp['status'] . ')');
	$orderCode = (string) ($seedOrderResp['json']['order_code'] ?? '');
	$chargeId = (string) ($seedOrderResp['json']['charge_id'] ?? '');
	if ($orderCode === '' || $chargeId === '')
	{
		throw new RuntimeException('Seed order response missing order_code/charge_id: ' . $seedOrderResp['body']);
	}

	$ordStmt = $db->prepare('SELECT total_amount_idr, correlation_id FROM core_orders WHERE order_code = ?');
	$ordStmt->bind_param('s', $orderCode);
	$ordStmt->execute();
	$ordRow = $ordStmt->get_result()->fetch_assoc();
	$ordStmt->close();

	$idempKey = 'pay_paid_' . $chargeId;
	$whPayload = array(
		'event_type' => 'PAYMENT_PAID',
		'idempotency_key' => $idempKey,
		'charge_id' => $chargeId,
		'external_order_code' => $orderCode,
		'correlation_id' => (string) $ordRow['correlation_id'],
		'amount_idr' => (int) $ordRow['total_amount_idr'],
		'channel' => 'QRIS',
		'status' => 'PAID',
		'paid_at' => date('Y-m-d H:i:s'),
		'occurred_at' => date('Y-m-d H:i:s'),
	);
	$whRawBody = json_encode($whPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	$whSigned = HmacSigner::signRequest('POST', '/api/webhooks/syncpay', $whRawBody, $webhookSecret, time());
	$lastHex = strtolower(substr($whSigned['signature'], -1));
	$tamperedSig = substr($whSigned['signature'], 0, -1) . ($lastHex === '0' ? '1' : '0');

	$whReqs = array();
	for ($i = 0; $i < 5; $i++)
	{
		$whReqs[] = array(
			'method' => 'POST',
			'url' => $coreUrl . '/api/webhooks/syncpay',
			'tag' => 'dup-' . ($i + 1),
			'headers' => array(
				'Accept: application/json',
				'Content-Type: application/json',
				'X-Correlation-ID: ' . (string) $ordRow['correlation_id'],
				'X-Source-Service: SYNCPAY',
				'X-Idempotency-Key: ' . $idempKey,
				'X-Service-Timestamp: ' . $whSigned['timestamp'],
				'X-Service-Signature: ' . $whSigned['signature'],
			),
			'body' => $whRawBody,
		);
	}
	$whReqs[] = array(
		'method' => 'POST',
		'url' => $coreUrl . '/api/webhooks/syncpay',
		'tag' => 'tampered',
		'headers' => array(
			'Accept: application/json',
			'Content-Type: application/json',
			'X-Correlation-ID: ' . (string) $ordRow['correlation_id'] . '-bad',
			'X-Source-Service: SYNCPAY',
			'X-Idempotency-Key: ' . $idempKey,
			'X-Service-Timestamp: ' . $whSigned['timestamp'],
			'X-Service-Signature: ' . $tamperedSig,
		),
		'body' => $whRawBody,
	);

	$whRes = http_multi($whReqs, 30);
	$whProcessed = 0;
	$whIgnored = 0;
	$whTamperedStatus = 0;
	$whDupBad = 0;
	$whWallMs = isset($whRes[0]['wall_ms']) ? (int) $whRes[0]['wall_ms'] : 0;

	foreach ($whRes as $r)
	{
		if ($r['tag'] === 'tampered')
		{
			$whTamperedStatus = $r['status'];
			continue;
		}
		if ($r['status'] !== 200)
		{
			$whDupBad++;
			continue;
		}
		$st = (string) ($r['json']['status'] ?? '');
		if ($st === 'processed')
		{
			$whProcessed++;
		}
		elseif ($st === 'duplicate_ignored')
		{
			$whIgnored++;
		}
		else
		{
			$whDupBad++;
		}
	}

	$tktStmt = $db->prepare('SELECT COUNT(*) AS c FROM gate_tickets WHERE order_code = ?');
	$tktStmt->bind_param('s', $orderCode);
	$tktStmt->execute();
	$ticketRowCount = (int) $tktStmt->get_result()->fetch_assoc()['c'];
	$tktStmt->close();

	$ordAfterStmt = $db->prepare('SELECT status, issued_ticket_count FROM core_orders WHERE order_code = ?');
	$ordAfterStmt->bind_param('s', $orderCode);
	$ordAfterStmt->execute();
	$ordAfter = $ordAfterStmt->get_result()->fetch_assoc();
	$ordAfterStmt->close();

	$whLedgerStmt = $db->prepare('SELECT COUNT(*) AS c FROM core_processed_webhooks WHERE idempotency_key = ?');
	$whLedgerStmt->bind_param('s', $idempKey);
	$whLedgerStmt->execute();
	$whLedgerCount = (int) $whLedgerStmt->get_result()->fetch_assoc()['c'];
	$whLedgerStmt->close();

	ts_assert_eq(401, $whTamperedStatus, 'Webhook attack: tampered HMAC signature rejected with 401');
	ts_assert_eq(1, $whProcessed, 'Webhook dup: exact 1 processed response');
	ts_assert_eq(4, $whIgnored, 'Webhook dup: exact 4 duplicate_ignored responses');
	ts_assert_eq(0, $whDupBad, 'Webhook dup: zero unexpected status/errors');
	ts_assert_eq($orderQty, $ticketRowCount, 'Webhook dup: gate_tickets count equals exact qty (' . $orderQty . ')');
	ts_assert_eq('PAID', (string) $ordAfter['status'], 'Webhook dup: core_orders status is PAID');
	ts_assert_eq($orderQty, (int) $ordAfter['issued_ticket_count'], 'Webhook dup: issued_ticket_count equals qty');
	ts_assert_eq(1, $whLedgerCount, 'Webhook dup: core_processed_webhooks has exact 1 row');
	echo "[METRIC] Webhook dup: {$whProcessed} processed / {$whIgnored} ignored + 1 tampered {$whTamperedStatus} | tickets={$ticketRowCount}/{$orderQty} | wall={$whWallMs}ms\n\n";

	// -----------------------------------------------------------------
	// Scenario 3: Double-Scan Gate Race (10 parallel check-ins)
	// -----------------------------------------------------------------
	echo "=== Scenario 3: Double-Scan Gate Race (10 parallel check-ins of same QR) ===\n";
	$loginPage = http_single('GET', $gateUrl . '/auth/login');
	$gateCookies = merge_cookies(array(), $loginPage['set_cookies']);
	$loginCsrf = extract_csrf_token($loginPage['body']);

	$loginResp = http_single('POST', $gateUrl . '/auth/login', array(
		'cookies' => $gateCookies,
		'headers' => array(
			'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
		),
		'body' => http_build_query(array(
			'tiketsync_csrf' => $loginCsrf,
			'username' => 'gate',
			'password' => 'GateExpo2027!',
			'next' => '/gate/scanner',
		)),
	));
	$gateCookies = merge_cookies($gateCookies, $loginResp['set_cookies']);
	ts_assert_eq(302, $loginResp['status'], 'Gate staff login succeeded with 302 redirect');

	// Visiting /gate/scanner also exercises real TCP curl from Gate :18083 -> Core :18081 (/api/internal/events)
	$scannerPage = http_single('GET', $gateUrl . '/gate/scanner', array('cookies' => $gateCookies));
	$gateCookies = merge_cookies($gateCookies, $scannerPage['set_cookies']);
	$scannerCsrf = extract_csrf_token($scannerPage['body']);
	ts_assert(
		$scannerPage['status'] === 200 && strpos($scannerPage['body'], 'Soundwave Campus Fest 2027') !== false && $scannerCsrf !== '',
		'Gate /gate/scanner loaded events from Core via real TCP curl and returned CSRF token'
	);

	// Fetch authentic TS1 token from Gate signed internal API
	$ticketsPath = '/gate/api/v1/orders/' . rawurlencode($orderCode) . '/tickets';
	$tktSig = HmacSigner::signRequest('GET', $ticketsPath, '', $internalSecret, time());
	$ticketsResp = http_single('GET', $gateUrl . $ticketsPath, array(
		'headers' => array(
			'Accept: application/json',
			'X-Correlation-ID: corr-stress-fetch-qr',
			'X-Source-Service: CORE',
			'X-Service-Timestamp: ' . $tktSig['timestamp'],
			'X-Service-Signature: ' . $tktSig['signature'],
		),
	));
	ts_assert(
		$ticketsResp['status'] === 200 && isset($ticketsResp['json']['tickets'][0]['qr_token']),
		'Fetched authentic TS1. QR token from Gate :18083 signed endpoint'
	);
	$qrToken = (string) $ticketsResp['json']['tickets'][0]['qr_token'];
	$ticketPublicId = (string) $ticketsResp['json']['tickets'][0]['ticket_public_id'];
	ts_assert(strpos($qrToken, 'TS1.') === 0, 'QR token starts with TS1.');

	$scanReqs = array();
	for ($i = 0; $i < 10; $i++)
	{
		$scanReqs[] = array(
			'method' => 'POST',
			'url' => $gateUrl . '/gate/api/v1/checkin',
			'tag' => 'scan-' . ($i + 1),
			'cookies' => $gateCookies,
			'headers' => array(
				'Accept: application/json',
				'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
				'X-Correlation-ID: corr-scan-' . ($i + 1),
			),
			'body' => http_build_query(array(
				'tiketsync_csrf' => $scannerCsrf,
				'qr_token' => $qrToken,
				'event_ref' => 'soundwave-campus-fest-2027',
			)),
		);
	}

	$scanRes = http_multi($scanReqs, 30);
	$scanValid = 0;
	$scanDup = 0;
	$scanOther = array();
	$scanWallMs = isset($scanRes[0]['wall_ms']) ? (int) $scanRes[0]['wall_ms'] : 0;

	foreach ($scanRes as $r)
	{
		$verdict = (string) ($r['json']['verdict'] ?? '');
		if ($r['status'] === 200 && $verdict === 'VALID')
		{
			$scanValid++;
		}
		elseif ($r['status'] === 409 && $verdict === 'DUPLICATE')
		{
			$scanDup++;
		}
		else
		{
			$scanOther[] = $r['tag'] . ':HTTP_' . $r['status'] . '/' . $verdict;
		}
	}

	$auditStmt = $db->prepare('SELECT verdict, COUNT(*) AS c FROM gate_scan_audits WHERE ticket_public_id = ? GROUP BY verdict');
	$auditStmt->bind_param('s', $ticketPublicId);
	$auditStmt->execute();
	$auditRes = $auditStmt->get_result();
	$auditCounts = array();
	while ($row = $auditRes->fetch_assoc())
	{
		$auditCounts[(string) $row['verdict']] = (int) $row['c'];
	}
	$auditStmt->close();

	$checkedStmt = $db->prepare('SELECT status FROM gate_tickets WHERE ticket_public_id = ?');
	$checkedStmt->bind_param('s', $ticketPublicId);
	$checkedStmt->execute();
	$checkedStatus = (string) $checkedStmt->get_result()->fetch_assoc()['status'];
	$checkedStmt->close();

	ts_assert_eq(1, $scanValid, 'Double-scan: exact 1 response returned 200 VALID');
	ts_assert_eq(9, $scanDup, 'Double-scan: exact 9 responses returned 409 DUPLICATE');
	ts_assert_eq(0, count($scanOther), 'Double-scan: zero unexpected verdicts (' . implode(', ', $scanOther) . ')');
	ts_assert_eq(1, (int) ($auditCounts['VALID'] ?? 0), 'Double-scan: gate_scan_audits recorded exact 1 VALID');
	ts_assert_eq(9, (int) ($auditCounts['DUPLICATE'] ?? 0), 'Double-scan: gate_scan_audits recorded exact 9 DUPLICATE');
	ts_assert_eq('CHECKED_IN', $checkedStatus, 'Double-scan: ticket status transitioned to CHECKED_IN');
	echo "[METRIC] Double-scan: {$scanValid}/10 VALID | {$scanDup} DUPLICATE 409 | audits 1 VALID / 9 DUPLICATE | wall={$scanWallMs}ms\n\n";

	// -----------------------------------------------------------------
	// Scenario 4: Zero TS1. Token Leakage & Real TCP curl Hop Audit
	// -----------------------------------------------------------------
	echo "=== Scenario 4: Plaintext QR Leakage & TCP Transport Audit ===\n";
	$leakChecks = array(
		'gate_tickets' => "SELECT COUNT(*) AS c FROM gate_tickets WHERE CONCAT_WS(' ', ticket_public_id, order_code, holder_name, holder_email) LIKE '%TS1.%'",
		'gate_outbox_messages' => "SELECT COUNT(*) AS c FROM gate_outbox_messages WHERE payload_json LIKE '%TS1.%' OR subject LIKE '%TS1.%'",
		'gate_scan_audits' => "SELECT COUNT(*) AS c FROM gate_scan_audits WHERE message LIKE '%TS1.%'",
		'eai_wire_logs' => "SELECT COUNT(*) AS c FROM eai_wire_logs WHERE payload_summary_json LIKE '%TS1.%' OR endpoint LIKE '%TS1.%'",
	);
	foreach ($leakChecks as $tbl => $sql)
	{
		$c = (int) $db->query($sql)->fetch_assoc()['c'];
		ts_assert_eq(0, $c, 'Zero plaintext TS1. token leakage in ' . $tbl);
	}

	$wireRes = $db->query("SELECT source_service, target_service, protocol, http_status, latency_ms, payload_summary_json FROM eai_wire_logs");
	$curlHops = 0;
	$localHops = 0;
	$latencies = array();
	$curlLatencies = array();
	$edgesSeen = array();
	$totalWireLogs = 0;
	while ($w = $wireRes->fetch_assoc())
	{
		$totalWireLogs++;
		$sum = json_decode((string) ($w['payload_summary_json'] ?? '{}'), true);
		$transport = (is_array($sum) && isset($sum['transport'])) ? (string) $sum['transport'] : '';
		if ($transport === 'curl')
		{
			$curlHops++;
			$curlLatencies[] = (int) $w['latency_ms'];
		}
		elseif ($transport === 'local_kernel')
		{
			$localHops++;
		}
		$latencies[] = (int) $w['latency_ms'];
		$edgesSeen[$w['source_service'] . '->' . $w['target_service'] . ':' . $w['protocol']] = true;
	}
	$avgLatency = (count($latencies) > 0) ? round(array_sum($latencies) / count($latencies), 1) : 0.0;
	$minLatency = (count($latencies) > 0) ? min($latencies) : 0;
	$maxLatency = (count($latencies) > 0) ? max($latencies) : 0;
	$avgCurlLatency = (count($curlLatencies) > 0) ? round(array_sum($curlLatencies) / count($curlLatencies), 1) : 0.0;
	$minCurlLatency = (count($curlLatencies) > 0) ? min($curlLatencies) : 0;
	$maxCurlLatency = (count($curlLatencies) > 0) ? max($curlLatencies) : 0;

	ts_assert($curlHops >= 5, 'Recorded real TCP curl hops across 3-port servers (got ' . $curlHops . ', expected >= 5)');
	ts_assert_eq(0, $localHops, 'Zero local_kernel fallback hops used in 3-port TCP stress test');
	ts_assert(isset($edgesSeen['CORE->SYNCPAY:REST']), 'Observed CORE->SYNCPAY:REST hop over TCP');
	ts_assert(isset($edgesSeen['CORE->GATE:REST']), 'Observed CORE->GATE:REST hop over TCP');
	ts_assert(isset($edgesSeen['SYNCPAY->CORE:WEBHOOK']), 'Observed SYNCPAY->CORE:WEBHOOK hop');
	echo "[METRIC] Real TCP curl hops: {$curlHops} (avg {$avgCurlLatency} ms, min/max {$minCurlLatency}/{$maxCurlLatency} ms) | Total eai_wire_logs: {$totalWireLogs} (avg {$avgLatency} ms, min/max {$minLatency}/{$maxLatency} ms) | local_kernel hops: {$localHops}\n";
	echo "[METRIC] Edges seen: " . implode(', ', array_keys($edgesSeen)) . "\n";
	echo "[NOTE] Windows php -S processes requests per port sequentially; DB atomicity (FOR UPDATE, UNIQUE idempotency_key, affected_rows===1) enforces invariants under multi-worker Linux php-fpm as well.\n";
}
finally
{
	foreach ($procs as $name => $entry)
	{
		kill_process_entry($entry);
	}
	foreach ($tempFiles as $tf)
	{
		if (is_file($tf))
		{
			@unlink($tf);
		}
	}
	if ($db instanceof mysqli)
	{
		$db->close();
	}
}

ts_test_summary();
