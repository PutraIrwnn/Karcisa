<?php
/**
 * Task 2 Unit & Transport Tests
 * Covers HmacSigner, Eai_model, EaiTelemetryModule, LocalSignedHttpKernel, and InternalHttpClient.
 */

require_once dirname(__DIR__) . '/bootstrap.php';

$libDir = TIKETSYNC_ROOT . '/application/libraries/tiketsync';
$modelFile = TIKETSYNC_ROOT . '/application/models/Eai_model.php';

if (is_file($modelFile))
{
	require_once $modelFile;
}
foreach (array('HmacSigner.php', 'EaiTelemetryModule.php', 'LocalSignedHttpKernel.php', 'InternalHttpClient.php') as $lib)
{
	$path = $libDir . '/' . $lib;
	if (is_file($path))
	{
		require_once $path;
	}
}

if ( ! class_exists('HmacSigner'))
{
	echo "[FAIL] Class HmacSigner not found\n";
	exit(1);
}
if ( ! class_exists('Eai_model'))
{
	echo "[FAIL] Class Eai_model not found\n";
	exit(1);
}
if ( ! class_exists('EaiTelemetryModule'))
{
	echo "[FAIL] Class EaiTelemetryModule not found\n";
	exit(1);
}
if ( ! class_exists('LocalSignedHttpKernel'))
{
	echo "[FAIL] Class LocalSignedHttpKernel not found\n";
	exit(1);
}
if ( ! class_exists('InternalHttpClient'))
{
	echo "[FAIL] Class InternalHttpClient not found\n";
	exit(1);
}

$secret = 'unit-test-internal-eai-secret-abcdef123456';
$webhookSecret = 'unit-test-webhook-secret-987654321';
$orderAccessSecret = 'unit-test-order-access-secret-555666777';

// 1. Valid POST signature verifies true with hash_equals()
$rawBody = '{"order_code":"ORD-20261225-0001","qty":2}';
$now = time();
$sig = HmacSigner::signRequest('POST', '/syncpay/api/v1/charges', $rawBody, $secret, $now);
ts_assert(
	isset($sig['timestamp'], $sig['signature']) && is_int($sig['timestamp']) && preg_match('/^[a-f0-9]{64}$/', $sig['signature']) === 1,
	'signRequest returns integer timestamp and 64-char lowercase hex SHA-256 signature'
);
$verifyPost = HmacSigner::verifyRequest(
	'POST',
	'/syncpay/api/v1/charges',
	$rawBody,
	array(
		'X-Service-Timestamp' => (string) $sig['timestamp'],
		'X-Service-Signature' => $sig['signature'],
	),
	$secret,
	300
);
ts_assert($verifyPost['ok'] === true, 'Valid POST signature verifies ok=true');

// Also verify case-insensitive HTTP_SERVER style headers work
$verifyServerStyle = HmacSigner::verifyRequest(
	'post',
	'syncpay/api/v1/charges',
	$rawBody,
	array(
		'HTTP_X_SERVICE_TIMESTAMP' => (string) $sig['timestamp'],
		'HTTP_X_SERVICE_SIGNATURE' => $sig['signature'],
	),
	$secret,
	300
);
ts_assert($verifyServerStyle['ok'] === true, 'verifyRequest accepts case-insensitive method, missing leading slash, and HTTP_X_* headers');

// 2. Cross-endpoint GET replay blocked
$getSig = HmacSigner::signRequest('GET', '/api/internal/events', '', $secret, $now);
$replayGet = HmacSigner::verifyRequest(
	'GET',
	'/gate/api/v1/orders/ORD-1/tickets',
	'',
	array(
		'X-Service-Timestamp' => (string) $getSig['timestamp'],
		'X-Service-Signature' => $getSig['signature'],
	),
	$secret,
	300
);
ts_assert($replayGet['ok'] === false && $replayGet['reason'] === 'invalid_signature', 'Cross-endpoint GET replay is blocked with invalid_signature');

// Method mismatch replay blocked
$replayMethod = HmacSigner::verifyRequest(
	'POST',
	'/api/internal/events',
	'',
	array(
		'X-Service-Timestamp' => (string) $getSig['timestamp'],
		'X-Service-Signature' => $getSig['signature'],
	),
	$secret,
	300
);
ts_assert($replayMethod['ok'] === false && $replayMethod['reason'] === 'invalid_signature', 'Method mismatch replay (GET->POST) is blocked with invalid_signature');

// 3. Timestamp older than 300s (and >300s in future) fails with timestamp_expired
$oldTs = time() - 301;
$oldSig = HmacSigner::signRequest('POST', '/syncpay/api/v1/charges', $rawBody, $secret, $oldTs);
$verifyOld = HmacSigner::verifyRequest(
	'POST',
	'/syncpay/api/v1/charges',
	$rawBody,
	array(
		'X-Service-Timestamp' => (string) $oldSig['timestamp'],
		'X-Service-Signature' => $oldSig['signature'],
	),
	$secret,
	300
);
ts_assert($verifyOld['ok'] === false && $verifyOld['reason'] === 'timestamp_expired', 'Timestamp older than 300s fails with timestamp_expired');

$futureTs = time() + 301;
$futureSig = HmacSigner::signRequest('POST', '/syncpay/api/v1/charges', $rawBody, $secret, $futureTs);
$verifyFuture = HmacSigner::verifyRequest(
	'POST',
	'/syncpay/api/v1/charges',
	$rawBody,
	array(
		'X-Service-Timestamp' => (string) $futureSig['timestamp'],
		'X-Service-Signature' => $futureSig['signature'],
	),
	$secret,
	300
);
ts_assert($verifyFuture['ok'] === false && $verifyFuture['reason'] === 'timestamp_expired', 'Timestamp >300s in the future fails with timestamp_expired');

// 4. 1-byte modified raw body fails with invalid_signature
$tamperedBody = '{"order_code":"ORD-20261225-0001","qty":3}';
$verifyTampered = HmacSigner::verifyRequest(
	'POST',
	'/syncpay/api/v1/charges',
	$tamperedBody,
	array(
		'X-Service-Timestamp' => (string) $sig['timestamp'],
		'X-Service-Signature' => $sig['signature'],
	),
	$secret,
	300
);
ts_assert($verifyTampered['ok'] === false && $verifyTampered['reason'] === 'invalid_signature', '1-byte modified raw body fails with invalid_signature');

// 5. deriveOrderAccessToken determinism and salt sensitivity
$tokA1 = HmacSigner::deriveOrderAccessToken('ORD-20261225-0001', '11112222333344445555666677778888', $orderAccessSecret);
$tokA2 = HmacSigner::deriveOrderAccessToken('ORD-20261225-0001', '11112222333344445555666677778888', $orderAccessSecret);
$tokB = HmacSigner::deriveOrderAccessToken('ORD-20261225-0001', 'aaaabbbbccccddddeeeeffff00001111', $orderAccessSecret);
ts_assert($tokA1 === $tokA2 && strlen($tokA1) === 64, 'deriveOrderAccessToken is deterministic for identical inputs');
ts_assert($tokA1 !== $tokB, 'deriveOrderAccessToken changes when accessSalt changes');
ts_assert(
	HmacSigner::verifyOrderAccessToken('ORD-20261225-0001', '11112222333344445555666677778888', $tokA1, $orderAccessSecret) === true
	&& HmacSigner::verifyOrderAccessToken('ORD-20261225-0001', '11112222333344445555666677778888', $tokB, $orderAccessSecret) === false,
	'verifyOrderAccessToken accepts matching token and rejects wrong token'
);

// 6. EaiTelemetryModule::sanitizePayload() redaction rules
$dirty = array(
	'order_code' => 'ORD-20261225-0001',
	'qr_token' => 'TS1.abc123def456.deadbeef0123456789',
	'access_token' => 'secret-access-token-value',
	'signature' => 'sig-should-hide',
	'secret' => 'top-secret',
	'password' => 'P@ssw0rd!',
	'authorization' => 'Bearer eyJhbGciOiJIUzI1NiJ9',
	'k' => 'query-access-key',
	'buyer_email' => 'budi.santoso@example.com',
	'buyer_phone' => '081234567890',
	'nested' => array(
		'note' => 'Scanned TS1.9999aaaa.abcdef0123456789 at gate',
		'url' => 'https://tiket.example.com/order/ORD-1?k=should_mask_this&foo=bar',
	),
	'ticket_public_id' => '0123456789abcdef0123456789abcdef',
);
$clean = EaiTelemetryModule::sanitizePayload($dirty);
$cleanJson = json_encode($clean);
ts_assert(strpos($cleanJson, 'TS1.abc123def456.deadbeef0123456789') === false, 'sanitizePayload redacts qr_token containing TS1.');
ts_assert(strpos($cleanJson, 'TS1.9999aaaa.abcdef0123456789') === false, 'sanitizePayload redacts nested TS1. token inside arbitrary string');
ts_assert(strpos($cleanJson, 'secret-access-token-value') === false, 'sanitizePayload redacts access_token');
ts_assert(strpos($cleanJson, 'sig-should-hide') === false, 'sanitizePayload redacts signature');
ts_assert(strpos($cleanJson, 'top-secret') === false, 'sanitizePayload redacts secret');
ts_assert(strpos($cleanJson, 'P@ssw0rd!') === false, 'sanitizePayload redacts password');
ts_assert(strpos($cleanJson, 'eyJhbGciOiJIUzI1NiJ9') === false, 'sanitizePayload redacts authorization');
ts_assert(strpos($cleanJson, 'query-access-key') === false, 'sanitizePayload redacts k key');
ts_assert(strpos($cleanJson, 'should_mask_this') === false, 'sanitizePayload redacts k= query param inside URL');
ts_assert(strpos($cleanJson, 'budi.santoso@example.com') === false && strpos($clean['buyer_email'], '@example.com') !== false, 'sanitizePayload partially masks buyer_email preserving domain');
ts_assert(strpos($cleanJson, '081234567890') === false && strpos($clean['buyer_phone'], '*') !== false, 'sanitizePayload partially masks buyer_phone');
ts_assert($clean['ticket_public_id'] === '0123456789abcdef0123456789abcdef', 'sanitizePayload keeps safe ticket_public_id intact');

// 7. InternalHttpClient::shouldUseLocalKernel() routing logic
ts_assert(InternalHttpClient::shouldUseLocalKernel('http://127.0.0.1:18082', array('HTTP_HOST' => '127.0.0.1:18081'), 'local') === true, 'shouldUseLocalKernel returns true when mode is local');
ts_assert(InternalHttpClient::shouldUseLocalKernel('http://127.0.0.1:9074', array('HTTP_HOST' => '127.0.0.1:9074'), 'curl') === false, 'shouldUseLocalKernel returns false when mode is curl');
if (PHP_OS_FAMILY === 'Windows')
{
	ts_assert(InternalHttpClient::shouldUseLocalKernel('http://127.0.0.1:9074', array('HTTP_HOST' => '127.0.0.1:9074'), 'auto') === true, 'shouldUseLocalKernel returns true on Windows auto same host:port');
	ts_assert(InternalHttpClient::shouldUseLocalKernel('http://127.0.0.1:18082', array('HTTP_HOST' => '127.0.0.1:18081'), 'auto') === false, 'shouldUseLocalKernel returns false on Windows auto different host:port');
	ts_assert(InternalHttpClient::shouldUseLocalKernel('', array(), 'auto') === true, 'shouldUseLocalKernel returns true on Windows auto with empty targetBaseUrl');
}
else
{
	ts_assert(InternalHttpClient::shouldUseLocalKernel('http://127.0.0.1:9074', array('HTTP_HOST' => '127.0.0.1:9074'), 'auto') === false, 'shouldUseLocalKernel returns false on non-Windows auto mode');
}

// 8. Database telemetry + LocalSignedHttpKernel + InternalHttpClient integration
$db = tiketsync_test_db(true);
tiketsync_test_reset_db($db);

$eaiModel = new Eai_model($db);
$telemetry = new EaiTelemetryModule($eaiModel);

$corrId = 'corr-task2-test01';
$hopId = $telemetry->recordHop(array(
	'correlation_id' => $corrId,
	'source_service' => 'CORE',
	'target_service' => 'GATE',
	'protocol' => 'REST',
	'http_method' => 'POST',
	'endpoint' => '/gate/api/v1/issue?k=leakme',
	'http_status' => 201,
	'hmac_status' => 'VALID',
	'idempotency_status' => 'NEW',
	'latency_ms' => 14,
	'payload_summary' => array(
		'order_code' => 'ORD-20261225-0001',
		'qr_token' => 'TS1.feedbeef.0011223344556677',
		'buyer_email' => 'siti@example.com',
	),
));
ts_assert($hopId > 0, 'recordHop inserts row into eai_wire_logs');

$stream = $telemetry->getRecentStream(0, 10);
ts_assert(count($stream) === 1 && $stream[0]['id'] === $hopId, 'getRecentStream returns inserted wire log');
ts_assert(strpos($stream[0]['endpoint'], 'leakme') === false, 'recordHop sanitizes query param k in endpoint');
ts_assert(strpos($stream[0]['payload_summary_json'], 'TS1.feedbeef') === false, 'eai_wire_logs never stores plaintext TS1. token');

$afterEmpty = $telemetry->getRecentStream($hopId, 10);
ts_assert(count($afterEmpty) === 0, 'getRecentStream(afterId) returns empty when no newer logs exist');

$trace = $telemetry->getOrderTrace($corrId);
ts_assert(count($trace) === 1 && $trace[0]['correlation_id'] === $corrId, 'getOrderTrace returns trace matching correlation_id');

// 9. LocalSignedHttpKernel rejects tampered headers with 401 and logs HMAC:INVALID
$kernel = new LocalSignedHttpKernel($telemetry, array('secret' => $secret, 'webhook_secret' => $webhookSecret));
$handlerCalled = false;
$kernel->registerRoute('POST', '/syncpay/api/v1/charges', function ($req) use (&$handlerCalled) {
	$handlerCalled = true;
	return array('status' => 201, 'json' => array('ok' => true));
});
$kernel->registerRoute('GET', '/gate/api/v1/orders/{order_code}/tickets', function ($req) {
	return array('status' => 200, 'json' => array('order_code' => $req['params']['order_code']));
});
$kernel->registerRoute('GET', '#^/api/internal/regex/(\d+)$#', function ($req) {
	return array('status' => 200, 'json' => array('num' => $req['params'][1]));
});

$tamperedCorr = 'corr-tampered-01';
$badTs = time();
$badResp = $kernel->dispatch(
	'POST',
	'/syncpay/api/v1/charges',
	array(
		'X-Correlation-ID' => $tamperedCorr,
		'X-Service-Timestamp' => (string) $badTs,
		'X-Service-Signature' => str_repeat('0', 64),
	),
	'{"order_code":"ORD-BAD"}'
);
ts_assert($badResp['status'] === 401 && $handlerCalled === false, 'LocalSignedHttpKernel rejects tampered signature with 401 without calling handler');
$tamperedLogs = $telemetry->getOrderTrace($tamperedCorr);
ts_assert(
	count($tamperedLogs) === 1 && $tamperedLogs[0]['hmac_status'] === 'INVALID' && (int) $tamperedLogs[0]['http_status'] === 401,
	'LocalSignedHttpKernel logs HMAC INVALID to eai_wire_logs on 401'
);

// 10. InternalHttpClient via LocalSignedHttpKernel (valid signed dispatch + param extraction + telemetry)
$client = new InternalHttpClient($telemetry, $kernel, array(
	'base_url' => 'http://127.0.0.1:9074',
	'transport' => 'auto',
	'secret' => $secret,
	'server' => array('HTTP_HOST' => '127.0.0.1:9074'),
));
$okResp = $client->request(
	'CORE',
	'GATE',
	'GET',
	'/gate/api/v1/orders/ORD-XYZ-99/tickets',
	array(),
	array('correlation_id' => 'corr-local-get-01')
);
ts_assert(
	$okResp['status'] === 200
	&& $okResp['transport'] === 'local_kernel'
	&& is_array($okResp['json'])
	&& ($okResp['json']['order_code'] ?? '') === 'ORD-XYZ-99',
	'InternalHttpClient dispatches GET via local_kernel with {param} extraction'
);

// Verify regex route & fallback resolver
$regexResp = $client->request('CORE', 'CORE', 'GET', '/api/internal/regex/42', array(), array('correlation_id' => 'corr-regex-01'));
ts_assert($regexResp['status'] === 200 && ($regexResp['json']['num'] ?? '') === '42', 'LocalSignedHttpKernel supports regex route patterns');

$fallbackUsed = false;
$kernel->setFallbackResolver(function () use ($kernel, &$fallbackUsed) {
	$fallbackUsed = true;
	$kernel->registerRoute('GET', '/api/internal/lazy', function () {
		return array('status' => 200, 'json' => array('lazy' => true));
	});
	return true;
});
$lazyResp = $client->request('GATE', 'CORE', 'GET', '/api/internal/lazy', array(), array('correlation_id' => 'corr-lazy-01'));
ts_assert($fallbackUsed === true && $lazyResp['status'] === 200 && ($lazyResp['json']['lazy'] ?? false) === true, 'LocalSignedHttpKernel invokes fallback resolver for lazy routes');

// Webhook route defaults to SYNCPAY_WEBHOOK_SECRET
$kernel->clearRoutes();
$kernel->registerRoute('POST', '/api/webhooks/syncpay', function ($req) {
	return array('status' => 200, 'json' => array('status' => 'processed'), 'idempotency_status' => 'NEW');
}, array('secret' => $webhookSecret));
$whResp = $client->request(
	'SYNCPAY',
	'CORE',
	'POST',
	'/api/webhooks/syncpay',
	array('event' => 'PAYMENT_PAID', 'charge_id' => 'abc'),
	array(
		'secret' => $webhookSecret,
		'correlation_id' => 'corr-wh-01',
		'idempotency_key' => 'pay_paid_abc',
	)
);
ts_assert($whResp['status'] === 200 && ($whResp['json']['status'] ?? '') === 'processed', 'LocalSignedHttpKernel verifies webhook using explicit SYNCPAY_WEBHOOK_SECRET');
$whTrace = $telemetry->getOrderTrace('corr-wh-01');
ts_assert(count($whTrace) === 1 && $whTrace[0]['protocol'] === 'WEBHOOK' && $whTrace[0]['hmac_status'] === 'VALID' && $whTrace[0]['idempotency_status'] === 'NEW', 'InternalHttpClient logs webhook hop with WEBHOOK/VALID/NEW');

// 11. Real curl transport path returns clean error against closed port without hanging
$curlClient = new InternalHttpClient($telemetry, $kernel, array(
	'base_url' => 'http://127.0.0.1:19999',
	'transport' => 'curl',
	'secret' => $secret,
	'connect_timeout' => 1,
	'timeout' => 2,
));
$curlResp = $curlClient->request('CORE', 'SYNCPAY', 'GET', '/syncpay/api/v1/charges/nonexistent', array(), array('correlation_id' => 'corr-curl-err-01'));
ts_assert($curlResp['transport'] === 'curl' && $curlResp['status'] === 0 && ! empty($curlResp['error']), 'InternalHttpClient uses real curl transport and reports connection error cleanly');

// 12. verify_hmac => false on local_kernel preserves hmac_status='NA' in eai_wire_logs
$kernel->registerRoute('GET', '/api/internal/unverified', function () {
	return array('status' => 200, 'json' => array('ok' => true));
}, array('verify_hmac' => false));
$unverResp = $client->request('CORE', 'CORE', 'GET', '/api/internal/unverified', array(), array('correlation_id' => 'corr-unver-01'));
$unverTrace = $telemetry->getOrderTrace('corr-unver-01');
ts_assert(
	$unverResp['status'] === 200 && count($unverTrace) === 1 && $unverTrace[0]['hmac_status'] === 'NA',
	'verify_hmac => false route on local_kernel preserves hmac_status=NA in eai_wire_logs'
);

// 13. inferHmacStatus() only infers VALID for 2xx (or explicit header), treats auth/HMAC 401s as INVALID, and 403/302 as NA
ts_assert(
	InternalHttpClient::inferHmacStatus(401, array('error' => 'missing_secret'), array()) === 'INVALID',
	'inferHmacStatus returns INVALID for 401 {"error":"missing_secret"}'
);
ts_assert(
	InternalHttpClient::inferHmacStatus(401, array('error' => 'invalid_hmac'), array()) === 'INVALID',
	'inferHmacStatus returns INVALID for 401 {"error":"invalid_hmac"}'
);
ts_assert(
	InternalHttpClient::inferHmacStatus(401, array('error' => 'unauthorized'), array()) === 'NA'
	&& InternalHttpClient::inferHmacStatus(401, null, array()) === 'NA',
	'inferHmacStatus returns NA for non-HMAC 401 and non-JSON 401'
);
ts_assert(
	InternalHttpClient::inferHmacStatus(403, array('error' => 'forbidden'), array()) === 'NA',
	'inferHmacStatus returns NA for 403'
);
ts_assert(
	InternalHttpClient::inferHmacStatus(302, null, array()) === 'NA',
	'inferHmacStatus returns NA for 302'
);
ts_assert(
	InternalHttpClient::inferHmacStatus(200, array('ok' => true), array()) === 'VALID'
	&& InternalHttpClient::inferHmacStatus(201, array('ok' => true), array()) === 'VALID',
	'inferHmacStatus returns VALID for 2xx responses'
);
ts_assert(
	InternalHttpClient::inferHmacStatus(403, null, array('X-Hmac-Status' => 'NA')) === 'NA'
	&& InternalHttpClient::inferHmacStatus(200, null, array('X-Hmac-Status' => 'INVALID')) === 'INVALID',
	'inferHmacStatus honors explicit X-Hmac-Status header'
);

// 14. Loopback rerouting: INTERNAL_BASE_URL intercepts public callback_url while empty INTERNAL_BASE_URL preserves subfolder
$loopbackClient = new InternalHttpClient($telemetry, $kernel, array(
	'base_url' => 'http://127.0.0.1:8088',
	'transport' => 'curl',
	'secret' => $secret,
));
ts_assert_eq(
	'http://127.0.0.1:8088',
	$loopbackClient->resolveEffectiveBaseUrl('CORE', 'https://tiket.example.com', array('HTTP_HOST' => 'tiket.example.com', 'HTTP_X_FORWARDED_PROTO' => 'https')),
	'resolveEffectiveBaseUrl reroutes public HTTPS callback base through INTERNAL_BASE_URL=http://127.0.0.1:8088'
);
ts_assert_eq(
	'http://127.0.0.1:8088/TiketSync',
	$loopbackClient->resolveEffectiveBaseUrl('CORE', 'https://tiket.example.com/TiketSync', array()),
	'resolveEffectiveBaseUrl preserves subfolder mount prefix when rerouting through INTERNAL_BASE_URL'
);

$noBaseClient = new InternalHttpClient($telemetry, $kernel, array(
	'base_url' => '',
	'transport' => 'curl',
	'secret' => $secret,
));
ts_assert_eq(
	'http://localhost/TiketSync',
	$noBaseClient->resolveEffectiveBaseUrl('CORE', 'http://localhost/TiketSync', array()),
	'resolveEffectiveBaseUrl preserves http://localhost/TiketSync verbatim when INTERNAL_BASE_URL is empty'
);

$prevSvcCore = getenv('SERVICE_BASE_URL_CORE');
putenv('SERVICE_BASE_URL_CORE=http://127.0.0.1:18081');
ts_assert_eq(
	'http://127.0.0.1:18081',
	$loopbackClient->resolveEffectiveBaseUrl('CORE', 'https://tiket.example.com', array()),
	'resolveEffectiveBaseUrl gives SERVICE_BASE_URL_CORE highest precedence for 3-port stress test'
);
if ($prevSvcCore === false)
{
	putenv('SERVICE_BASE_URL_CORE');
}
else
{
	putenv('SERVICE_BASE_URL_CORE=' . $prevSvcCore);
}

// Real TCP loopback capture test: public HTTPS callback_url hits 127.0.0.1 port with Host + X-Forwarded-Proto: https
$capPortFile = sys_get_temp_dir() . '/tiketsync_wh_cap_port_' . getmypid() . '.txt';
$capReqFile = sys_get_temp_dir() . '/tiketsync_wh_cap_req_' . getmypid() . '.txt';
$capSrvFile = sys_get_temp_dir() . '/tiketsync_wh_cap_srv_' . getmypid() . '.php';
@unlink($capPortFile);
@unlink($capReqFile);
file_put_contents(
	$capSrvFile,
	"<?php\n"
	. "\$srv = @stream_socket_server('tcp://127.0.0.1:0', \$en, \$es);\n"
	. "if (!\$srv) exit(1);\n"
	. "\$name = stream_socket_get_name(\$srv, false);\n"
	. "\$parts = explode(':', \$name);\n"
	. "file_put_contents(" . var_export($capPortFile, true) . ", end(\$parts));\n"
	. "\$cli = @stream_socket_accept(\$srv, 5);\n"
	. "if (\$cli) {\n"
	. "  stream_set_timeout(\$cli, 2);\n"
	. "  \$raw = ''; \$hdrEnd = false; \$contentLen = 0;\n"
	. "  while (!feof(\$cli)) {\n"
	. "    \$chunk = fread(\$cli, 8192);\n"
	. "    if (\$chunk === '' || \$chunk === false) break;\n"
	. "    \$raw .= \$chunk;\n"
	. "    if (\$hdrEnd === false && (\$pos = strpos(\$raw, \"\\r\\n\\r\\n\")) !== false) {\n"
	. "      \$hdrEnd = \$pos + 4;\n"
	. "      if (preg_match('/^Content-Length:\\s*(\\d+)/im', substr(\$raw, 0, \$pos), \$m)) { \$contentLen = (int) \$m[1]; }\n"
	. "    }\n"
	. "    if (\$hdrEnd !== false && strlen(\$raw) >= \$hdrEnd + \$contentLen) break;\n"
	. "  }\n"
	. "  file_put_contents(" . var_export($capReqFile, true) . ", \$raw);\n"
	. "  \$respBody = '{\"status\":\"processed\"}';\n"
	. "  fwrite(\$cli, \"HTTP/1.1 200 OK\\r\\nContent-Type: application/json\\r\\nContent-Length: \" . strlen(\$respBody) . \"\\r\\nConnection: close\\r\\n\\r\\n\" . \$respBody);\n"
	. "  fclose(\$cli);\n"
	. "}\n"
	. "fclose(\$srv);\n"
);
$capProc = proc_open(
	array(PHP_BINARY, $capSrvFile),
	array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
	$capPipes
);
$capPort = 0;
$capDeadline = microtime(true) + 3.0;
while (microtime(true) < $capDeadline)
{
	if (is_file($capPortFile))
	{
		$capPort = (int) trim((string) file_get_contents($capPortFile));
		if ($capPort > 0)
		{
			break;
		}
	}
	usleep(50000);
}
if ($capPort > 0)
{
	$capClient = new InternalHttpClient($telemetry, $kernel, array(
		'base_url' => 'http://127.0.0.1:' . $capPort,
		'transport' => 'curl',
		'secret' => $webhookSecret,
		'server' => array(
			'HTTP_HOST' => 'tiket.example.com',
			'HTTP_X_FORWARDED_PROTO' => 'https',
		),
	));
	$capResp = $capClient->request(
		'SYNCPAY',
		'CORE',
		'POST',
		'/api/webhooks/syncpay',
		array('event_type' => 'PAYMENT_PAID', 'charge_id' => 'loopbacktest'),
		array(
			'base_url' => 'https://tiket.example.com',
			'protocol' => 'WEBHOOK',
			'correlation_id' => 'corr-loopback-cap-01',
			'idempotency_key' => 'pay_paid_loopbacktest',
		)
	);
	$capturedRaw = is_file($capReqFile) ? (string) file_get_contents($capReqFile) : '';
	ts_assert(
		$capResp['status'] === 200 && $capResp['transport'] === 'curl',
		'TCP loopback capture: curl request targeting https://tiket.example.com reroutes to 127.0.0.1:' . $capPort . ' and receives 200'
	);
	ts_assert(
		strpos($capturedRaw, "POST /api/webhooks/syncpay HTTP/") === 0,
		'TCP loopback capture: request hits canonical /api/webhooks/syncpay path'
	);
	ts_assert(
		preg_match('/^Host:\s*tiket\.example\.com\b/im', $capturedRaw) === 1
			&& preg_match('/^X-Forwarded-Proto:\s*https\b/im', $capturedRaw) === 1,
		'TCP loopback capture: preserves Host: tiket.example.com and X-Forwarded-Proto: https headers'
	);
}
else
{
	ts_assert(false, 'TCP loopback capture listener failed to bind');
}
if (is_resource($capProc))
{
	foreach ($capPipes as $cp) { if (is_resource($cp)) fclose($cp); }
	proc_close($capProc);
}
@unlink($capPortFile);
@unlink($capReqFile);
@unlink($capSrvFile);

$db->close();
ts_test_summary();
