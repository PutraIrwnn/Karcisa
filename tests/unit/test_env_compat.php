<?php
/**
 * Task 1 Unit & Environment Compatibility Test
 * Verifies dynamic base_url/HTTPS detection, PHP 7.4/8.3 syntax on patched CI3 classes,
 * secret/config resolution precedence, and portable InnoDB schema import in MySQL.
 */

$root = dirname(__DIR__, 2);
$failures = array();
$assertions = 0;

function ts_env_assert($condition, $label)
{
	global $failures, $assertions;
	$assertions++;
	if ( ! $condition)
	{
		$failures[] = $label;
		echo "[FAIL] {$label}\n";
	}
	else
	{
		echo "[PASS] {$label}\n";
	}
}

$tiketsyncConfigFile = $root . '/application/config/tiketsync.php';
if ( ! is_file($tiketsyncConfigFile))
{
	echo "[FAIL] Missing required config file: application/config/tiketsync.php\n";
	exit(1);
}
require_once $tiketsyncConfigFile;

$sqlFile = $root . '/database/tiketsync.sql';
if ( ! is_file($sqlFile))
{
	echo "[FAIL] Missing required SQL file: database/tiketsync.sql\n";
	exit(1);
}

// 1. detect_base_url() with X-Forwarded-Proto
$url1 = detect_base_url(array(
	'HTTP_X_FORWARDED_PROTO' => 'https',
	'HTTP_HOST' => 'tiket.example.com',
	'SCRIPT_NAME' => '/index.php',
));
ts_env_assert($url1 === 'https://tiket.example.com/', 'detect_base_url honors HTTP_X_FORWARDED_PROTO=https (got ' . $url1 . ')');

// 2. detect_base_url() with Cloudflare CF-Visitor
$url2 = detect_base_url(array(
	'HTTP_CF_VISITOR' => '{"scheme":"https"}',
	'HTTP_HOST' => 'tiket.example.com',
	'SCRIPT_NAME' => '/index.php',
));
ts_env_assert($url2 === 'https://tiket.example.com/', 'detect_base_url honors HTTP_CF_VISITOR https (got ' . $url2 . ')');

// 3. detect_base_url() for Apache subfolder localhost/TiketSync/
$url3 = detect_base_url(array(
	'HTTP_HOST' => 'localhost',
	'SCRIPT_NAME' => '/TiketSync/index.php',
));
ts_env_assert($url3 === 'http://localhost/TiketSync/', 'detect_base_url handles Apache subfolder /TiketSync/ (got ' . $url3 . ')');

// 4. is_https_request()
ts_env_assert(is_https_request(array('HTTP_CF_VISITOR' => '{"scheme":"https"}')) === true, 'is_https_request returns true for CF-Visitor https');
ts_env_assert(is_https_request(array('HTTP_X_FORWARDED_PROTO' => 'https, http')) === true, 'is_https_request handles comma-separated X-Forwarded-Proto');
ts_env_assert(is_https_request(array('HTTP_FRONT_END_HTTPS' => 'on')) === true, 'is_https_request honors HTTP_FRONT_END_HTTPS');
ts_env_assert(is_https_request(array('HTTP_HOST' => 'localhost', 'HTTPS' => 'off')) === false, 'is_https_request returns false for plain HTTP');

// 4a. CI3 Common.php is_https() parity with is_https_request() (prevents dropped CSRF cookies behind CF/proxy)
$httpsProbe = '<?php '
	. "define('BASEPATH', " . var_export($root . '/system/', true) . ");"
	. "require BASEPATH . 'core/Common.php';"
	. "\$cases = array("
	. "'cf_visitor' => array('server' => array('HTTP_CF_VISITOR' => '{\"scheme\":\"https\"}'), 'want' => true),"
	. "'xfp_multi' => array('server' => array('HTTP_X_FORWARDED_PROTO' => 'https, http'), 'want' => true),"
	. "'xf_ssl' => array('server' => array('HTTP_X_FORWARDED_SSL' => 'on'), 'want' => true),"
	. "'port_443' => array('server' => array('SERVER_PORT' => '443'), 'want' => true),"
	. "'fe_https' => array('server' => array('HTTP_FRONT_END_HTTPS' => 'on'), 'want' => true),"
	. "'plain_http' => array('server' => array('HTTP_HOST' => 'localhost', 'HTTPS' => 'off'), 'want' => false),"
	. ");"
	. "\$results = array();"
	. "foreach (\$cases as \$name => \$case) {"
	. "  \$_SERVER = \$case['server'];"
	. "  \$results[\$name] = (is_https() === \$case['want']);"
	. "}"
	. "echo json_encode(\$results);";
$httpsProbeFile = sys_get_temp_dir() . '/tiketsync_https_probe_' . getmypid() . '.php';
file_put_contents($httpsProbeFile, $httpsProbe);
$httpsOut = array();
$httpsCode = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($httpsProbeFile) . ' 2>&1', $httpsOut, $httpsCode);
@unlink($httpsProbeFile);
$httpsResults = json_decode(implode('', $httpsOut), true);
ts_env_assert(
	$httpsCode === 0 && is_array($httpsResults) && ($httpsResults['cf_visitor'] ?? false) === true,
	'CI3 is_https() returns TRUE for HTTP_CF_VISITOR https'
);
ts_env_assert(
	$httpsCode === 0 && is_array($httpsResults) && ($httpsResults['xfp_multi'] ?? false) === true,
	'CI3 is_https() returns TRUE for comma-separated HTTP_X_FORWARDED_PROTO'
);
ts_env_assert(
	$httpsCode === 0 && is_array($httpsResults)
		&& ($httpsResults['xf_ssl'] ?? false) === true
		&& ($httpsResults['port_443'] ?? false) === true
		&& ($httpsResults['fe_https'] ?? false) === true
		&& ($httpsResults['plain_http'] ?? false) === true,
	'CI3 is_https() matches is_https_request() for X-Forwarded-Ssl, port 443, Front-End-Https, and plain HTTP'
);

// 4b. tiketsync_config() env / $_ENV / $_SERVER precedence and zero-local-override default
$prevHoldEnv = getenv('HOLD_TTL_MINUTES');
$prevEnvSuper = $_ENV;
$prevServerSuper = $_SERVER;

// Putenv (getenv) wins over $_ENV and $_SERVER
putenv('HOLD_TTL_MINUTES=15');
$_ENV['HOLD_TTL_MINUTES'] = '25';
$_SERVER['HOLD_TTL_MINUTES'] = '35';
ts_env_assert((string) tiketsync_config('HOLD_TTL_MINUTES', '10') === '15', 'tiketsync_config prefers getenv() override over $_ENV and $_SERVER');

// $_ENV wins over $_SERVER when getenv() is unset
putenv('HOLD_TTL_MINUTES');
ts_env_assert((string) tiketsync_config('HOLD_TTL_MINUTES', '10') === '25', 'tiketsync_config falls back to $_ENV when getenv() is unset');

// Non-HTTP_* $_SERVER (e.g. Nginx fastcgi_param) works when getenv() and $_ENV are unset
unset($_ENV['HOLD_TTL_MINUTES']);
ts_env_assert((string) tiketsync_config('HOLD_TTL_MINUTES', '10') === '35', 'tiketsync_config falls back to non-HTTP_* $_SERVER when getenv() and $_ENV are unset');

// $_SERVER['HTTP_*'] headers MUST NOT spoof config keys
$_SERVER['HTTP_APP_QR_SECRET'] = 'spoofed-header-secret';
$_SERVER['HTTP_X_SPOOF_CFG'] = 'spoofed-header-val';
ts_env_assert(tiketsync_config('HTTP_APP_QR_SECRET') === null, 'tiketsync_config ignores HTTP_* keys in $_SERVER');
ts_env_assert((string) tiketsync_config('HTTP_X_SPOOF_CFG', 'safe_default') === 'safe_default', 'tiketsync_config returns caller default for HTTP_* $_SERVER spoof attempt');

// Restore env / superglobals
$_ENV = $prevEnvSuper;
$_SERVER = $prevServerSuper;
if ($prevHoldEnv === false)
{
	putenv('HOLD_TTL_MINUTES');
}
else
{
	putenv('HOLD_TTL_MINUTES=' . $prevHoldEnv);
}
ts_env_assert((string) tiketsync_config('NONEXISTENT_KEY_XYZ', 'fallback_ok') === 'fallback_ok', 'tiketsync_config returns default when unset');

// 4c. Isolated fresh subprocess boot with ZERO tiketsync.local.php and ZERO secret env vars
$zeroCfgDir = sys_get_temp_dir() . '/tiketsync_zerocfg_' . getmypid();
@mkdir($zeroCfgDir, 0777, true);
copy($tiketsyncConfigFile, $zeroCfgDir . '/tiketsync.php');
$zeroProbeFile = $zeroCfgDir . '/probe.php';
$zeroProbeCode = <<<'PHPPROBE'
<?php
$tmpCfg = __DIR__ . '/tiketsync.php';
require_once $tmpCfg;
$root = %ROOT%;
require_once $root . '/application/libraries/tiketsync/HmacSigner.php';
require_once $root . '/application/libraries/tiketsync/TicketSignerModule.php';
require_once $root . '/application/libraries/tiketsync/InternalHttpClient.php';
require_once $root . '/application/libraries/tiketsync/LocalSignedHttpKernel.php';
require_once $root . '/application/libraries/tiketsync/InventoryHoldModule.php';
require_once $root . '/application/libraries/tiketsync/SyncPayEngine.php';
require_once $root . '/application/libraries/tiketsync/WebhookReceiverModule.php';

$defaults = tiketsync_defaults();
$secretKeys = array('APP_QR_SECRET', 'INTERNAL_EAI_SECRET', 'SYNCPAY_WEBHOOK_SECRET', 'ORDER_ACCESS_SECRET');
$resolved = array();
$emptyCallResolved = array();
foreach ($secretKeys as $k) {
	$resolved[$k] = (string) tiketsync_config($k);
	$emptyCallResolved[$k] = (string) tiketsync_config($k, '');
}

$signer = new TicketSignerModule(null);
$pid = TicketSignerModule::generatePublicId();
$token = $signer->signTicket($pid);
$verifyQr = $signer->verifyToken($token);

$kernel = new LocalSignedHttpKernel();
$kernel->registerRoute('GET', '/api/internal/ping', function () {
	return array('status' => 200, 'json' => array('pong' => true));
});
$kernel->registerRoute('POST', '/api/webhooks/syncpay', function () {
	return array('status' => 200, 'json' => array('status' => 'processed'));
});

$intSigned = HmacSigner::signRequest('GET', '/api/internal/ping', '', $resolved['INTERNAL_EAI_SECRET']);
$intResp = $kernel->dispatch('GET', '/api/internal/ping', array(
	'X-Service-Timestamp' => (string) $intSigned['timestamp'],
	'X-Service-Signature' => $intSigned['signature'],
), '');

$whBody = '{"ok":true}';
$whSigned = HmacSigner::signRequest('POST', '/api/webhooks/syncpay', $whBody, $resolved['SYNCPAY_WEBHOOK_SECRET']);
$whResp = $kernel->dispatch('POST', '/api/webhooks/syncpay', array(
	'X-Service-Timestamp' => (string) $whSigned['timestamp'],
	'X-Service-Signature' => $whSigned['signature'],
), $whBody);

$orderTok = HmacSigner::deriveOrderAccessToken('ORD-ZERO-1', '0123456789abcdef0123456789abcdef', $resolved['ORDER_ACCESS_SECRET']);
$orderTokOk = HmacSigner::verifyOrderAccessToken('ORD-ZERO-1', '0123456789abcdef0123456789abcdef', $orderTok, $resolved['ORDER_ACCESS_SECRET']);

echo json_encode(array(
	'local_overrides_count' => count(tiketsync_local_overrides()),
	'defaults' => $defaults,
	'resolved' => $resolved,
	'empty_call_resolved' => $emptyCallResolved,
	'custom_fallback' => tiketsync_config('CUSTOM_UNSET_KEY', 'fallback'),
	'qr_ok' => ($verifyQr['ok'] === true && $verifyQr['ticket_public_id'] === $pid),
	'internal_status' => (int) ($intResp['status'] ?? 0),
	'webhook_status' => (int) ($whResp['status'] ?? 0),
	'order_tok_ok' => $orderTokOk,
));
PHPPROBE;
$zeroProbeCode = str_replace('%ROOT%', var_export($root, true), $zeroProbeCode);
file_put_contents($zeroProbeFile, $zeroProbeCode);

$cleanEnv = array();
foreach (array('SystemRoot', 'SYSTEMROOT', 'COMSPEC', 'ComSpec', 'PATHEXT', 'WINDIR', 'PATH', 'Path', 'TEMP', 'TMP', 'HOME') as $keepKey)
{
	$kv = getenv($keepKey);
	if ($kv !== false)
	{
		$cleanEnv[$keepKey] = $kv;
	}
}
$zeroOut = '';
$zeroExit = 1;
$zeroProc = proc_open(
	array(PHP_BINARY, $zeroProbeFile),
	array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
	$zeroPipes,
	$zeroCfgDir,
	$cleanEnv
);
if (is_resource($zeroProc))
{
	fclose($zeroPipes[0]);
	$zeroOut = (string) stream_get_contents($zeroPipes[1]) . (string) stream_get_contents($zeroPipes[2]);
	fclose($zeroPipes[1]);
	fclose($zeroPipes[2]);
	$zeroExit = proc_close($zeroProc);
}
@unlink($zeroProbeFile);
@unlink($zeroCfgDir . '/tiketsync.php');
@rmdir($zeroCfgDir);

$zeroData = json_decode($zeroOut, true);
ts_env_assert(
	$zeroExit === 0 && is_array($zeroData) && ($zeroData['local_overrides_count'] ?? -1) === 0,
	'Isolated zero-config subprocess runs without tiketsync.local.php (out: ' . trim($zeroOut) . ')'
);
$zeroSecretsOk = is_array($zeroData)
	&& ($zeroData['resolved']['APP_QR_SECRET'] ?? '') === ($zeroData['defaults']['APP_QR_SECRET'] ?? 'x')
	&& ($zeroData['resolved']['INTERNAL_EAI_SECRET'] ?? '') === ($zeroData['defaults']['INTERNAL_EAI_SECRET'] ?? 'x')
	&& ($zeroData['resolved']['SYNCPAY_WEBHOOK_SECRET'] ?? '') === ($zeroData['defaults']['SYNCPAY_WEBHOOK_SECRET'] ?? 'x')
	&& ($zeroData['resolved']['ORDER_ACCESS_SECRET'] ?? '') === ($zeroData['defaults']['ORDER_ACCESS_SECRET'] ?? 'x')
	&& ($zeroData['empty_call_resolved']['APP_QR_SECRET'] ?? '') === ($zeroData['defaults']['APP_QR_SECRET'] ?? 'x')
	&& ($zeroData['empty_call_resolved']['INTERNAL_EAI_SECRET'] ?? '') === ($zeroData['defaults']['INTERNAL_EAI_SECRET'] ?? 'x')
	&& ($zeroData['empty_call_resolved']['SYNCPAY_WEBHOOK_SECRET'] ?? '') === ($zeroData['defaults']['SYNCPAY_WEBHOOK_SECRET'] ?? 'x')
	&& ($zeroData['empty_call_resolved']['ORDER_ACCESS_SECRET'] ?? '') === ($zeroData['defaults']['ORDER_ACCESS_SECRET'] ?? 'x')
	&& ($zeroData['custom_fallback'] ?? '') === 'fallback';
ts_env_assert(
	$zeroSecretsOk,
	'Zero-config boot resolves all 4 secrets to tiketsync_defaults() even when caller passes empty string default'
);
ts_env_assert(
	is_array($zeroData)
		&& ($zeroData['qr_ok'] ?? false) === true
		&& ($zeroData['internal_status'] ?? 0) === 200
		&& ($zeroData['webhook_status'] ?? 0) === 200
		&& ($zeroData['order_tok_ok'] ?? false) === true,
	'Zero-config boot signs and verifies QR, internal HMAC, webhook HMAC, and order access tokens cleanly'
);

// 5. All 21 patched CI3 core classes have #[AllowDynamicProperties] and pass php -l
$patchedClasses = array(
	'core/Controller.php',
	'core/Model.php',
	'core/URI.php',
	'core/Router.php',
	'core/Loader.php',
	'core/Config.php',
	'core/Input.php',
	'core/Output.php',
	'core/Security.php',
	'core/Lang.php',
	'core/Benchmark.php',
	'core/Hooks.php',
	'core/Utf8.php',
	'core/Exceptions.php',
	'core/Log.php',
	'database/DB_driver.php',
	'database/DB_query_builder.php',
	'database/DB_result.php',
	'libraries/Session/Session.php',
	'libraries/Form_validation.php',
	'libraries/Email.php',
);

$phpBin = PHP_BINARY;
$allLintOk = true;
$allAttrOk = true;
$lintErrors = array();

foreach ($patchedClasses as $rel)
{
	$full = $root . '/system/' . $rel;
	if ( ! is_file($full))
	{
		$allAttrOk = false;
		$lintErrors[] = "missing {$rel}";
		continue;
	}
	$src = file_get_contents($full);
	if ( ! preg_match('/^#\[AllowDynamicProperties\]\r?\n(?:abstract )?class\s+CI_/m', $src))
	{
		$allAttrOk = false;
		$lintErrors[] = "missing attr in {$rel}";
	}
	$out = array();
	$code = 0;
	exec(escapeshellarg($phpBin) . ' -l ' . escapeshellarg($full) . ' 2>&1', $out, $code);
	if ($code !== 0)
	{
		$allLintOk = false;
		$lintErrors[] = implode(' ', $out);
	}
}
ts_env_assert($allAttrOk, 'All 21 CI3 core classes carry single-line #[AllowDynamicProperties]' . ($lintErrors ? ' (' . implode('; ', $lintErrors) . ')' : ''));
ts_env_assert($allLintOk, 'All 21 patched CI3 core classes pass php -l with zero errors');

// Also check index.php sets Asia/Jakarta and suppresses deprecations
$indexSrc = file_get_contents($root . '/index.php');
ts_env_assert(strpos($indexSrc, "date_default_timezone_set('Asia/Jakarta')") !== false, 'index.php sets Asia/Jakarta timezone');
ts_env_assert(strpos($indexSrc, '~E_DEPRECATED') !== false && strpos($indexSrc, '~E_USER_DEPRECATED') !== false, 'index.php suppresses E_DEPRECATED and E_USER_DEPRECATED');

// 6. SQL portability and schema integrity in tiketsync_test
$sqlContent = file_get_contents($sqlFile);
ts_env_assert( ! preg_match('/^\s*(CREATE\s+DATABASE|USE\s+)/im', $sqlContent), 'tiketsync.sql omits CREATE DATABASE / USE statements');

$dbHost = (string) tiketsync_config('DB_HOST', '127.0.0.1');
$dbPort = (int) tiketsync_config('DB_PORT', 3306);
$dbUser = (string) tiketsync_config('DB_USER', 'root');
$dbName = 'tiketsync_test';
$envPass = getenv('TIKETSYNC_TEST_DB_PASS');
$passCandidates = ($envPass !== false) ? array($envPass) : array((string) tiketsync_config('DB_PASSWORD', ''), 'root', '');
$passCandidates = array_values(array_unique($passCandidates));

$mysqli = null;
$connectedPass = '';
foreach ($passCandidates as $candidate)
{
	$conn = @new mysqli($dbHost, $dbUser, $candidate, '', $dbPort);
	if ($conn && ! $conn->connect_errno)
	{
		$mysqli = $conn;
		$connectedPass = $candidate;
		break;
	}
}
ts_env_assert($mysqli !== null, 'Connected to MySQL server for schema verification');

if ($mysqli !== null)
{
	$mysqli->query("SET time_zone = '+07:00'");
	$mysqli->query("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@sql_mode, ''), 'STRICT_ALL_TABLES')");
	$mysqli->query("DROP DATABASE IF EXISTS `{$dbName}`");
	$created = $mysqli->query("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
	ts_env_assert($created === true, 'Created fresh tiketsync_test database');

	$mysqli->select_db($dbName);
	$mysqli->set_charset('utf8mb4');

	$importOk = $mysqli->multi_query($sqlContent);
	$importError = '';
	if ( ! $importOk)
	{
		$importError = $mysqli->error;
	}
	else
	{
		do
		{
			if ($res = $mysqli->store_result())
			{
				$res->free();
			}
			if ($mysqli->errno)
			{
				$importOk = false;
				$importError = $mysqli->error;
				break;
			}
		} while ($mysqli->more_results() && $mysqli->next_result());
	}
	ts_env_assert($importOk, 'tiketsync.sql imports cleanly into tiketsync_test under STRICT_ALL_TABLES' . ($importError ? ' (' . $importError . ')' : ''));

	$expectedTables = array(
		'core_organizers',
		'core_staff_users',
		'core_events',
		'core_ticket_tiers',
		'core_orders',
		'core_processed_webhooks',
		'syncpay_charges',
		'syncpay_webhook_deliveries',
		'gate_tickets',
		'gate_outbox_messages',
		'gate_scan_audits',
		'eai_wire_logs',
	);
	$tableRows = array();
	$tRes = $mysqli->query("SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{$dbName}'");
	while ($row = $tRes->fetch_assoc())
	{
		$tableRows[$row['TABLE_NAME']] = $row;
	}
	$missingTables = array_diff($expectedTables, array_keys($tableRows));
	ts_env_assert(count($missingTables) === 0, 'All 12 expected tables exist' . ($missingTables ? ' (missing: ' . implode(', ', $missingTables) . ')' : ''));

	$badEngineOrCollation = array();
	foreach ($tableRows as $name => $meta)
	{
		if ($meta['ENGINE'] !== 'InnoDB' || $meta['TABLE_COLLATION'] !== 'utf8mb4_unicode_ci')
		{
			$badEngineOrCollation[] = "{$name}({$meta['ENGINE']}/{$meta['TABLE_COLLATION']})";
		}
	}
	ts_env_assert(count($badEngineOrCollation) === 0, 'All tables use InnoDB + utf8mb4_unicode_ci' . ($badEngineOrCollation ? ' (' . implode(', ', $badEngineOrCollation) . ')' : ''));

	// Verify zero cross-prefix foreign keys
	$fkRes = $mysqli->query("SELECT TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = '{$dbName}' AND REFERENCED_TABLE_NAME IS NOT NULL");
	$crossFks = array();
	while ($fk = $fkRes->fetch_assoc())
	{
		$srcPrefix = strtok($fk['TABLE_NAME'], '_');
		$dstPrefix = strtok($fk['REFERENCED_TABLE_NAME'], '_');
		if ($srcPrefix !== $dstPrefix)
		{
			$crossFks[] = $fk['TABLE_NAME'] . '->' . $fk['REFERENCED_TABLE_NAME'];
		}
	}
	ts_env_assert(count($crossFks) === 0, 'Zero foreign keys cross service prefixes' . ($crossFks ? ' (' . implode(', ', $crossFks) . ')' : ''));

	// Verify key UNIQUE indexes
	$idxRes = $mysqli->query("SELECT TABLE_NAME, INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '{$dbName}' AND NON_UNIQUE = 0 GROUP BY TABLE_NAME, INDEX_NAME");
	$uniques = array();
	while ($idx = $idxRes->fetch_assoc())
	{
		$uniques[$idx['TABLE_NAME'] . ':' . $idx['cols']] = true;
	}
	$requiredUniques = array(
		'core_organizers:slug',
		'core_staff_users:username',
		'core_events:slug',
		'core_orders:order_code',
		'core_processed_webhooks:idempotency_key',
		'syncpay_charges:charge_id',
		'syncpay_charges:external_order_code',
		'gate_tickets:ticket_public_id',
		'gate_tickets:order_code,ticket_index',
		'gate_outbox_messages:order_code,channel',
	);
	$missingUniques = array();
	foreach ($requiredUniques as $req)
	{
		if (empty($uniques[$req]))
		{
			$missingUniques[] = $req;
		}
	}
	ts_env_assert(count($missingUniques) === 0, 'All required UNIQUE indexes exist' . ($missingUniques ? ' (missing: ' . implode(', ', $missingUniques) . ')' : ''));

	// Verify seed data (2 published events + admin/gate bcrypt staff users)
	$evRes = $mysqli->query("SELECT slug FROM core_events WHERE status = 'PUBLISHED' ORDER BY slug");
	$slugs = array();
	while ($r = $evRes->fetch_assoc())
	{
		$slugs[] = $r['slug'];
	}
	ts_env_assert(
		in_array('soundwave-campus-fest-2027', $slugs, true) && in_array('tech-integration-summit-2027', $slugs, true),
		'Seed includes both published Jan 2027 events'
	);

	$staffRes = $mysqli->query("SELECT username, password_hash, role FROM core_staff_users");
	$staff = array();
	while ($r = $staffRes->fetch_assoc())
	{
		$staff[$r['username']] = $r;
	}
	ts_env_assert(
		isset($staff['admin']) && $staff['admin']['role'] === 'ADMIN' && password_verify('AdminExpo2027!', $staff['admin']['password_hash']),
		'Seed admin staff user verifies with AdminExpo2027!'
	);
	ts_env_assert(
		isset($staff['gate']) && $staff['gate']['role'] === 'GATE' && password_verify('GateExpo2027!', $staff['gate']['password_hash']),
		'Seed gate staff user verifies with GateExpo2027!'
	);
	ts_env_assert(
		isset($staff['eo_bem']) && $staff['eo_bem']['role'] === 'ORGANIZER' && password_verify('EoBem2027!', $staff['eo_bem']['password_hash']),
		'Seed eo_bem organizer user verifies with EoBem2027!'
	);
	ts_env_assert(
		isset($staff['eo_hmti']) && $staff['eo_hmti']['role'] === 'ORGANIZER' && password_verify('EoHmti2027!', $staff['eo_hmti']['password_hash']),
		'Seed eo_hmti organizer user verifies with EoHmti2027!'
	);

	// Verify critical columns exist
	$colCheck = function ($table, $column) use ($mysqli, $dbName) {
		$q = $mysqli->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '{$dbName}' AND TABLE_NAME = '{$table}' AND COLUMN_NAME = '{$column}'");
		return ($q && $q->num_rows === 1) ? $q->fetch_assoc()['COLUMN_TYPE'] : null;
	};
	ts_env_assert($colCheck('core_orders', 'access_salt') === 'char(32)', 'core_orders.access_salt is CHAR(32)');
	ts_env_assert(strpos((string) $colCheck('core_events', 'status'), 'PENDING_REVIEW') !== false && strpos((string) $colCheck('core_events', 'status'), 'REJECTED') !== false, 'core_events.status includes PENDING_REVIEW and REJECTED');
	ts_env_assert($colCheck('core_events', 'permit_ref') === 'varchar(120)', 'core_events.permit_ref is VARCHAR(120)');
	ts_env_assert($colCheck('core_events', 'review_note') === 'varchar(500)', 'core_events.review_note is VARCHAR(500)');
	ts_env_assert(strpos((string) $colCheck('core_orders', 'status'), 'PAID_PENDING_FULFILLMENT') !== false && strpos((string) $colCheck('core_orders', 'status'), 'PAID_LATE_CONFLICT') !== false, 'core_orders.status includes PAID_PENDING_FULFILLMENT and PAID_LATE_CONFLICT');
	ts_env_assert($colCheck('syncpay_charges', 'charge_id') === 'char(32)', 'syncpay_charges.charge_id is CHAR(32)');
	ts_env_assert($colCheck('gate_tickets', 'event_ref') === 'varchar(64)', 'gate_tickets.event_ref is VARCHAR(64)');
	ts_env_assert($colCheck('gate_outbox_messages', 'payload_json') === 'longtext', 'gate_outbox_messages.payload_json is LONGTEXT');
	ts_env_assert($colCheck('eai_wire_logs', 'payload_summary_json') === 'longtext', 'eai_wire_logs.payload_summary_json is LONGTEXT');

	// Verify CI3 mysqli_driver.php executes SET SESSION ... time_zone = '+07:00' and STRICT_ALL_TABLES on connect
	$ciDbProbe = '<?php '
		. "define('ENVIRONMENT', 'testing');"
		. "define('BASEPATH', " . var_export($root . '/system/', true) . ");"
		. "define('APPPATH', " . var_export($root . '/application/', true) . ");"
		. "require BASEPATH . 'core/Common.php';"
		. "require APPPATH . 'config/database.php';"
		. "\$cfg = \$db['default'];"
		. "\$cfg['database'] = " . var_export($dbName, true) . ";"
		. "\$cfg['password'] = " . var_export($connectedPass, true) . ";"
		. "require BASEPATH . 'database/DB.php';"
		. "\$ciDb = DB(\$cfg, TRUE);"
		. "\$row = \$ciDb->query('SELECT @@session.time_zone AS tz, @@session.sql_mode AS mode')->row_array();"
		. "echo json_encode(\$row);"
		. "\$ciDb->close();";
	$probeOut = array();
	$probeCode = 0;
	$probeFile = sys_get_temp_dir() . '/tiketsync_ci_db_probe_' . getmypid() . '.php';
	file_put_contents($probeFile, $ciDbProbe);
	exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($probeFile) . ' 2>&1', $probeOut, $probeCode);
	@unlink($probeFile);
	$probeData = json_decode(implode('', $probeOut), true);
	ts_env_assert(
		$probeCode === 0 && is_array($probeData) && ($probeData['tz'] ?? '') === '+07:00' && strpos((string) ($probeData['mode'] ?? ''), 'STRICT_ALL_TABLES') !== false,
		'CI3 mysqli_driver sets session time_zone=+07:00 and STRICT_ALL_TABLES on connect (got ' . implode(' ', $probeOut) . ')'
	);

	// Verify mysqli_driver.php uses CONCAT_WS(",", NULLIF(@@sql_mode, ""), "STRICT_ALL_TABLES") and avoids leading comma
	$mysqliDriverSrc = (string) file_get_contents($root . '/system/database/drivers/mysqli/mysqli_driver.php');
	ts_env_assert(
		strpos($mysqliDriverSrc, 'CONCAT_WS(",", NULLIF(@@sql_mode, ""), "STRICT_ALL_TABLES")') !== false
			&& strpos($mysqliDriverSrc, 'CONCAT(@@sql_mode, ",", "STRICT_ALL_TABLES")') === false,
		'mysqli_driver.php uses CONCAT_WS(",", NULLIF(@@sql_mode, ""), "STRICT_ALL_TABLES") without leading comma'
	);
	$mysqli->query("SET SESSION sql_mode = ''");
	$emptyModeOk = $mysqli->query('SET SESSION sql_mode = CONCAT_WS(",", NULLIF(@@sql_mode, ""), "STRICT_ALL_TABLES"), time_zone = "+07:00"');
	$emptyModeRow = $mysqli->query('SELECT @@session.sql_mode AS mode')->fetch_assoc();
	ts_env_assert(
		$emptyModeOk === true && ($emptyModeRow['mode'] ?? '') === 'STRICT_ALL_TABLES',
		'CONCAT_WS sql_mode query works cleanly when @@sql_mode is empty'
	);
	$mysqliLintOut = array();
	$mysqliLintCode = 0;
	exec(escapeshellarg($phpBin) . ' -l ' . escapeshellarg($root . '/system/database/drivers/mysqli/mysqli_driver.php') . ' 2>&1', $mysqliLintOut, $mysqliLintCode);
	ts_env_assert($mysqliLintCode === 0, 'system/database/drivers/mysqli/mysqli_driver.php passes php -l');

	// Verify CI3 config files parse cleanly
	$cfgToLint = array('autoload.php', 'config.php', 'database.php', 'routes.php', 'tiketsync.php');
	foreach ($cfgToLint as $cf)
	{
		$out = array();
		$code = 0;
		exec(escapeshellarg($phpBin) . ' -l ' . escapeshellarg($root . '/application/config/' . $cf) . ' 2>&1', $out, $code);
		ts_env_assert($code === 0, "application/config/{$cf} passes php -l");
	}

	// Verify settlement calculator (gross, fee %, flat fee, tax %, net)
	$calc1 = tiketsync_calculate_settlement(150000, 1, 5.0, 10.0, 2500);
	ts_env_assert(
		$calc1['gross_idr'] === 150000
			&& $calc1['fee_idr'] === 10000
			&& $calc1['tax_idr'] === 15000
			&& $calc1['net_idr'] === 125000,
		'tiketsync_calculate_settlement computes fee, flat fee, tax, and net accurately'
	);
	$calcZero = tiketsync_calculate_settlement(0, 0, 5.0, 10.0, 5000);
	ts_env_assert($calcZero['fee_idr'] === 0 && $calcZero['net_idr'] === 0, 'tiketsync_calculate_settlement charges zero flat fee on zero gross');

	// Verify default-secret detector catches dev-boc-* placeholders
	$origQrSecret = getenv('APP_QR_SECRET');
	putenv('APP_QR_SECRET=dev-boc-qr-secret-change-in-vps-9f8e7d6c5b4a3210');
	$weakList = tiketsync_using_default_secrets();
	ts_env_assert(in_array('APP_QR_SECRET', $weakList, true), 'tiketsync_using_default_secrets flags dev-boc-* secret');
	putenv($origQrSecret === false ? 'APP_QR_SECRET' : ('APP_QR_SECRET=' . $origQrSecret));

	// Verify RateLimiter fixed-window blocking and clear
	require_once $root . '/application/libraries/tiketsync/RateLimiter.php';
	$rlDir = sys_get_temp_dir() . '/tiketsync_rl_test_' . getmypid();
	$rl = new RateLimiter($rlDir);
	$r1 = $rl->hit('login', '198.51.100.1', 2, 60);
	$r2 = $rl->hit('login', '198.51.100.1', 2, 60);
	$r3 = $rl->hit('login', '198.51.100.1', 2, 60);
	ts_env_assert($r1['allowed'] === true && $r2['allowed'] === true && $r3['allowed'] === false && $r3['retry_after'] >= 1, 'RateLimiter blocks attempts exceeding threshold');
	$rl->clear('login', '198.51.100.1');
	$r4 = $rl->hit('login', '198.51.100.1', 2, 60);
	ts_env_assert($r4['allowed'] === true, 'RateLimiter::clear restores access');
	foreach ((array) glob($rlDir . '/*.json') as $rf) { @unlink($rf); }
	@rmdir($rlDir);

	$mysqli->close();
}

echo "\nSummary: {$assertions} assertions, " . count($failures) . " failures.\n";
exit(count($failures) === 0 ? 0 : 1);
