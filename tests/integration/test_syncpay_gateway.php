<?php
/**
 * Task 4 Integration Tests: Service 2 (SyncPay Gateway)
 * Tests Syncpay_model, SyncPayEngine idempotency, atomic status transition,
 * HMAC webhook dispatch & tamper mode, channel switching, LocalSignedHttpKernel routes,
 * and live CI3 HTTP endpoints (/syncpay/api/v1/*, /syncpay/pay/*, /syncpay/console*).
 */

require_once dirname(__DIR__) . '/bootstrap.php';

$syncpayModelFile = TIKETSYNC_ROOT . '/application/models/Syncpay_model.php';
$eaiModelFile = TIKETSYNC_ROOT . '/application/models/Eai_model.php';
$hmacFile = TIKETSYNC_ROOT . '/application/libraries/tiketsync/HmacSigner.php';
$telemetryFile = TIKETSYNC_ROOT . '/application/libraries/tiketsync/EaiTelemetryModule.php';
$kernelFile = TIKETSYNC_ROOT . '/application/libraries/tiketsync/LocalSignedHttpKernel.php';
$httpClientFile = TIKETSYNC_ROOT . '/application/libraries/tiketsync/InternalHttpClient.php';
$engineFile = TIKETSYNC_ROOT . '/application/libraries/tiketsync/SyncPayEngine.php';
$adapterFile = TIKETSYNC_ROOT . '/application/libraries/tiketsync/SyncPayLocalAdapter.php';

foreach (array($eaiModelFile, $hmacFile, $telemetryFile, $kernelFile, $httpClientFile, $adapterFile, $syncpayModelFile, $engineFile) as $file)
{
	if ( ! is_file($file))
	{
		echo '[FAIL] Required file missing: ' . str_replace('\\', '/', $file) . "\n";
		exit(1);
	}
	require_once $file;
}

if ( ! class_exists('SyncPayEngine', false))
{
	echo "[FAIL] Class SyncPayEngine not found\n";
	exit(1);
}

$mysqli = tiketsync_test_db(false);
tiketsync_test_reset_db($mysqli, 'tiketsync_test');

$webhookSecret = 'test-syncpay-webhook-secret-task4';
$internalSecret = 'test-internal-eai-secret-task4';

$syncpayModel = new Syncpay_model($mysqli);
$eaiModel = new Eai_model($mysqli);
$telemetry = new EaiTelemetryModule($eaiModel);
$kernel = new LocalSignedHttpKernel($telemetry, array(
	'secret' => $internalSecret,
	'webhook_secret' => $webhookSecret,
));

$capturedWebhooks = array();
$kernel->registerRoute(
	'POST',
	'/api/webhooks/syncpay',
	function (array $req) use (&$capturedWebhooks) {
		$capturedWebhooks[] = $req;
		return array(
			'status' => 200,
			'json' => array(
				'status' => 'processed',
				'idempotency_key' => $req['json']['idempotency_key'] ?? null,
			),
			'hmac_status' => 'VALID',
			'idempotency_status' => 'NEW',
		);
	},
	array(
		'verify_hmac' => true,
		'secret' => $webhookSecret,
		'source_service' => 'SYNCPAY',
		'target_service' => 'CORE',
		'protocol' => 'WEBHOOK',
	)
);

$httpClient = new InternalHttpClient($telemetry, $kernel, array(
	'secret' => $internalSecret,
	'transport' => 'local',
));

$engine = new SyncPayEngine($syncpayModel, $httpClient, $webhookSecret, array(
	'hold_ttl_minutes' => 10,
));
SyncPayEngine::registerLocalRoutes($kernel, $engine);

// Assertion 1 & 2: Idempotent createOrGetCharge + 32-hex charge_id
$expiresFuture = date('Y-m-d H:i:s', time() + 600);
$createPayload = array(
	'external_order_code' => 'ORD-20270120-AAAA0001',
	'amount_idr' => 150000,
	'channel' => 'QRIS',
	'callback_url' => 'http://127.0.0.1/api/webhooks/syncpay',
	'return_url' => 'http://127.0.0.1/order/ORD-20270120-AAAA0001',
	'expires_at' => $expiresFuture,
);

$c1 = $engine->createOrGetCharge($createPayload, 'corr-sp-001');
ts_assert($c1['ok'] === true && $c1['http_status'] === 201 && $c1['created'] === true, 'First createOrGetCharge returns ok=true, 201, created=true');
$chargeId = (string) ($c1['charge']['charge_id'] ?? '');
ts_assert(preg_match('/^[a-f0-9]{32}$/', $chargeId) === 1, 'charge_id is 32 lowercase hex chars (128-bit entropy)');
ts_assert_eq('/syncpay/pay/' . $chargeId, $c1['charge']['checkout_url'] ?? '', 'checkout_url points to /syncpay/pay/{charge_id}');
ts_assert_eq('PENDING', $c1['charge']['status'] ?? '', 'Initial charge status is PENDING');
ts_assert(
	is_string($c1['charge']['qris_payload'] ?? null)
	&& strpos($c1['charge']['qris_payload'], '000201') === 0
	&& strpos($c1['charge']['qris_payload'], '6304') !== false,
	'QRIS charge generates EMVCo-style qris_payload'
);

$c2 = $engine->createOrGetCharge($createPayload, 'corr-sp-001-retry');
ts_assert($c2['ok'] === true && $c2['http_status'] === 200 && $c2['created'] === false, 'Duplicate createOrGetCharge returns ok=true, 200, created=false');
ts_assert_eq($chargeId, $c2['charge']['charge_id'] ?? '', 'Duplicate createOrGetCharge returns identical charge_id');

$resCnt = $mysqli->query("SELECT COUNT(*) AS cnt FROM syncpay_charges WHERE external_order_code = 'ORD-20270120-AAAA0001'");
$rowCnt = $resCnt ? $resCnt->fetch_assoc() : array('cnt' => -1);
ts_assert_eq(1, (int) $rowCnt['cnt'], 'syncpay_charges contains exactly 1 row for duplicate external_order_code');

// Assertion: switchChannel on PENDING charge
$sw = $engine->switchChannel($chargeId, 'VA_BCA');
ts_assert($sw['ok'] === true && $sw['charge']['channel'] === 'VA_BCA', 'switchChannel updates PENDING charge to VA_BCA');
ts_assert(is_string($sw['charge']['va_number'] ?? null) && strpos($sw['charge']['va_number'], '88010') === 0, 'VA_BCA generates numeric virtual account number');
$swBack = $engine->switchChannel($chargeId, 'QRIS');
ts_assert($swBack['ok'] === true && $swBack['charge']['channel'] === 'QRIS', 'switchChannel switches back to QRIS cleanly');
$swSame = $engine->switchChannel($chargeId, 'QRIS');
ts_assert($swSame['ok'] === true && $swSame['http_status'] === 200 && $swSame['charge']['channel'] === 'QRIS', 'switchChannel to already-active QRIS channel on PENDING charge returns 200 ok=true');

// Assertion 3: Confirm PAID flips atomically & inserts 1 delivery row with stable key
$confirmPaid = $engine->confirmCharge($chargeId, 'PAID', 'corr-sp-001');
ts_assert($confirmPaid['ok'] === true && $confirmPaid['http_status'] === 200, 'confirmCharge(PAID) succeeds with 200');
ts_assert_eq('PAID', $confirmPaid['charge']['status'] ?? '', 'Charge status transitions PENDING -> PAID');
ts_assert( ! empty($confirmPaid['charge']['paid_at']), 'PAID charge records paid_at timestamp');
ts_assert_eq(1, count($capturedWebhooks), 'confirmCharge(PAID) fires exactly 1 inline webhook');

$expectedIdempKey = 'pay_paid_' . $chargeId;
ts_assert_eq($expectedIdempKey, $capturedWebhooks[0]['json']['idempotency_key'] ?? '', 'Webhook JSON carries stable idempotency key pay_paid_<charge_id>');
ts_assert_eq($expectedIdempKey, HmacSigner::getHeader($capturedWebhooks[0]['headers'], 'X-Idempotency-Key'), 'Webhook header X-Idempotency-Key matches pay_paid_<charge_id>');

$verifyHook = HmacSigner::verifyRequest(
	'POST',
	'/api/webhooks/syncpay',
	$capturedWebhooks[0]['rawBody'],
	$capturedWebhooks[0]['headers'],
	$webhookSecret
);
ts_assert($verifyHook['ok'] === true, 'Webhook signature verifies cleanly against SYNCPAY_WEBHOOK_SECRET');

$deliveriesAfterPaid = $syncpayModel->getDeliveriesByChargeId($chargeId);
ts_assert_eq(1, count($deliveriesAfterPaid), 'Exactly 1 syncpay_webhook_deliveries row inserted on PAID');
ts_assert_eq($expectedIdempKey, $deliveriesAfterPaid[0]['idempotency_key'] ?? '', 'Delivery row stores pay_paid_<charge_id>');
ts_assert_eq(200, (int) ($deliveriesAfterPaid[0]['http_status'] ?? 0), 'Delivery row logs target HTTP 200');
ts_assert_eq(0, (int) ($deliveriesAfterPaid[0]['is_tampered_test'] ?? -1), 'Normal webhook has is_tampered_test=0');
ts_assert_eq(1, (int) ($deliveriesAfterPaid[0]['attempt_number'] ?? 0), 'Initial webhook has attempt_number=1');

// Assertion 4: Second confirmCharge('FAILED') returns 409 and sends ZERO webhooks
$confirmFail = $engine->confirmCharge($chargeId, 'FAILED', 'corr-sp-001');
ts_assert($confirmFail['ok'] === false && $confirmFail['http_status'] === 409, 'Second confirmCharge(FAILED) on PAID charge returns 409');
ts_assert_eq('charge_not_pending', $confirmFail['error'] ?? '', 'Second confirmCharge returns charge_not_pending error');
ts_assert_eq(1, count($capturedWebhooks), 'Zero additional webhooks dispatched on 409 conflict');
ts_assert_eq(1, count($syncpayModel->getDeliveriesByChargeId($chargeId)), 'Delivery row count remains 1 after 409 conflict');
ts_assert_eq('PAID', $engine->getCharge($chargeId)['status'] ?? '', 'Charge status remains PAID after conflicting FAILED attempt');

$swAfterPaid = $engine->switchChannel($chargeId, 'VA_MANDIRI');
ts_assert($swAfterPaid['ok'] === false && $swAfterPaid['http_status'] === 409, 'switchChannel on PAID charge returns 409');

// Assertion 5: dispatchWebhook(..., tamperSignature: true) flips 1 byte, logs is_tampered_test=1 and 401
$paidChargeRow = $syncpayModel->getChargeById($chargeId);
$validSig = (string) ($deliveriesAfterPaid[0]['signature_sent'] ?? '');
$tampered = $engine->dispatchWebhook($paidChargeRow, 'PAYMENT_PAID', true, 2);
ts_assert_eq(401, (int) $tampered['http_status'], 'Tampered webhook receives 401 from HMAC verifier');
ts_assert_eq(1, (int) $tampered['is_tampered_test'], 'Tampered webhook result marks is_tampered_test=1');
ts_assert_eq(2, (int) $tampered['attempt_number'], 'Tampered webhook records attempt_number=2');
ts_assert_eq(1, count($capturedWebhooks), 'Tampered webhook is rejected before reaching webhook handler');

$deliveriesAfterTamper = $syncpayModel->getDeliveriesByChargeId($chargeId);
ts_assert_eq(2, count($deliveriesAfterTamper), 'Tampered dispatch inserts a 2nd delivery row');
ts_assert_eq(1, (int) $deliveriesAfterTamper[0]['is_tampered_test'], 'DB delivery row persists is_tampered_test=1');
ts_assert_eq(401, (int) $deliveriesAfterTamper[0]['http_status'], 'DB delivery row persists http_status=401');
ts_assert(strlen($tampered['signature_sent']) === strlen($validSig) && $tampered['signature_sent'] !== $validSig, 'Tampered signature retains length and differs from valid signature');

$traceLogs = $telemetry->getOrderTrace('corr-sp-001');
$sawValidWebhookHop = false;
$sawInvalidWebhookHop = false;
foreach ($traceLogs as $hop)
{
	if ($hop['source_service'] === 'SYNCPAY' && $hop['target_service'] === 'CORE' && $hop['protocol'] === 'WEBHOOK')
	{
		if ((int) $hop['http_status'] === 200 && $hop['hmac_status'] === 'VALID')
		{
			$sawValidWebhookHop = true;
		}
		if ((int) $hop['http_status'] === 401 && $hop['hmac_status'] === 'INVALID')
		{
			$sawInvalidWebhookHop = true;
		}
	}
}
ts_assert($sawValidWebhookHop, 'eai_wire_logs records valid 200 SYNCPAY->CORE WEBHOOK hop');
ts_assert($sawInvalidWebhookHop, 'eai_wire_logs records invalid 401 SYNCPAY->CORE WEBHOOK hop for tamper test');

// Extra: expired charge refuses PAID, transitions to EXPIRED, and fires PAYMENT_EXPIRED webhook
$expiredChargeRes = $engine->createOrGetCharge(array(
	'external_order_code' => 'ORD-20270120-EXP00001',
	'amount_idr' => 50000,
	'channel' => 'EWALLET',
	'callback_url' => 'http://127.0.0.1/api/webhooks/syncpay',
	'return_url' => 'http://127.0.0.1/order/ORD-20270120-EXP00001',
	'expires_at' => date('Y-m-d H:i:s', time() - 60),
), 'corr-sp-exp');
$expChargeId = (string) ($expiredChargeRes['charge']['charge_id'] ?? '');
$expConfirm = $engine->confirmCharge($expChargeId, 'PAID', 'corr-sp-exp');
ts_assert($expConfirm['ok'] === false && $expConfirm['http_status'] === 409 && $expConfirm['error'] === 'charge_expired', 'Confirming PAID after expires_at returns 409 charge_expired');
ts_assert_eq('EXPIRED', $engine->getCharge($expChargeId)['status'] ?? '', 'Expired charge transitions to EXPIRED');
ts_assert_eq('PAYMENT_EXPIRED', $capturedWebhooks[1]['json']['event_type'] ?? '', 'Expired charge dispatches PAYMENT_EXPIRED webhook');
ts_assert_eq('pay_expired_' . $expChargeId, $capturedWebhooks[1]['json']['idempotency_key'] ?? '', 'Expired webhook uses pay_expired_<charge_id> key');

// Subfolder callback_url splits mount prefix into base_url while signing canonical /api/webhooks/syncpay
class RecordingInternalHttpClient extends InternalHttpClient
{
	/** @var array */
	public $calls = array();

	public function request(
		string $sourceService,
		string $targetService,
		string $method,
		string $pathAndQuery,
		array $body = array(),
		array $opts = array()
	): array
	{
		$this->calls[] = array(
			'source' => $sourceService,
			'target' => $targetService,
			'method' => $method,
			'path' => $pathAndQuery,
			'base_url' => (string) ($opts['base_url'] ?? ''),
			'opts' => $opts,
		);
		return parent::request($sourceService, $targetService, $method, $pathAndQuery, $body, $opts);
	}
}

$recordingClient = new RecordingInternalHttpClient($telemetry, $kernel, array(
	'secret' => $internalSecret,
	'transport' => 'local',
));
$subfolderEngine = new SyncPayEngine($syncpayModel, $recordingClient, $webhookSecret, array(
	'hold_ttl_minutes' => 10,
));

$subfolderCallbackUrl = 'http://localhost/TiketSync/api/webhooks/syncpay';
$subChargeRes = $subfolderEngine->createOrGetCharge(array(
	'external_order_code' => 'ORD-20270120-SUB00001',
	'amount_idr' => 90000,
	'channel' => 'QRIS',
	'callback_url' => $subfolderCallbackUrl,
	'return_url' => 'http://localhost/TiketSync/order/ORD-20270120-SUB00001',
	'expires_at' => $expiresFuture,
), 'corr-sp-subfolder');
ts_assert($subChargeRes['ok'] === true && $subChargeRes['http_status'] === 201, 'Subfolder callback charge created cleanly');
$subChargeId = (string) ($subChargeRes['charge']['charge_id'] ?? '');
$subHookCountBefore = count($capturedWebhooks);
$subConfirm = $subfolderEngine->confirmCharge($subChargeId, 'PAID', 'corr-sp-subfolder');
ts_assert($subConfirm['ok'] === true && (int) ($subConfirm['webhook']['http_status'] ?? 0) === 200, 'Subfolder callback_url dispatches and passes LocalSignedHttpKernel route + HMAC check (200)');
ts_assert_eq($subHookCountBefore + 1, count($capturedWebhooks), 'Subfolder webhook reaches /api/webhooks/syncpay handler');
$subCall = $recordingClient->calls[count($recordingClient->calls) - 1];
ts_assert_eq('http://localhost/TiketSync', $subCall['base_url'], 'Subfolder callback preserves http://localhost/TiketSync as target base_url for curl');
ts_assert_eq('/api/webhooks/syncpay', $subCall['path'], 'Subfolder callback dispatches canonical path /api/webhooks/syncpay');
$subReq = $capturedWebhooks[count($capturedWebhooks) - 1];
ts_assert_eq('/api/webhooks/syncpay', $subReq['path'], 'LocalSignedHttpKernel receives canonical route path /api/webhooks/syncpay');
$subVerify = HmacSigner::verifyRequest('POST', '/api/webhooks/syncpay', $subReq['rawBody'], $subReq['headers'], $webhookSecret);
ts_assert($subVerify['ok'] === true, 'Subfolder webhook signature verifies against canonical /api/webhooks/syncpay');
$subDeliveries = $syncpayModel->getDeliveriesByChargeId($subChargeId);
ts_assert_eq($subfolderCallbackUrl, $subDeliveries[0]['target_url'] ?? '', 'Delivery row preserves full subfolder target_url');

// Verify root URL with port is NOT split on trailing /syncpay segment
$rootChargeRes = $subfolderEngine->createOrGetCharge(array(
	'external_order_code' => 'ORD-20270120-ROOT0001',
	'amount_idr' => 75000,
	'channel' => 'QRIS',
	'callback_url' => 'http://127.0.0.1:18081/api/webhooks/syncpay',
	'return_url' => 'http://127.0.0.1:18081/order/ORD-20270120-ROOT0001',
	'expires_at' => $expiresFuture,
), 'corr-sp-root');
$rootChargeId = (string) ($rootChargeRes['charge']['charge_id'] ?? '');
$rootConfirm = $subfolderEngine->confirmCharge($rootChargeId, 'PAID', 'corr-sp-root');
ts_assert($rootConfirm['ok'] === true && (int) ($rootConfirm['webhook']['http_status'] ?? 0) === 200, 'Root callback_url dispatches and returns 200');
$rootCall = $recordingClient->calls[count($recordingClient->calls) - 1];
ts_assert_eq('http://127.0.0.1:18081', $rootCall['base_url'], 'Root callback preserves http://127.0.0.1:18081 base_url');
ts_assert_eq('/api/webhooks/syncpay', $rootCall['path'], 'Root callback keeps canonical path /api/webhooks/syncpay');

// VPS loopback: INTERNAL_BASE_URL intercepts public https://tiket.example.com/api/webhooks/syncpay via 127.0.0.1
$vpsPortFile = sys_get_temp_dir() . '/tiketsync_sp_vps_port_' . getmypid() . '.txt';
$vpsReqFile = sys_get_temp_dir() . '/tiketsync_sp_vps_req_' . getmypid() . '.txt';
$vpsSrvFile = sys_get_temp_dir() . '/tiketsync_sp_vps_srv_' . getmypid() . '.php';
@unlink($vpsPortFile);
@unlink($vpsReqFile);
file_put_contents(
	$vpsSrvFile,
	"<?php\n"
	. "\$srv = @stream_socket_server('tcp://127.0.0.1:0', \$en, \$es);\n"
	. "if (!\$srv) exit(1);\n"
	. "\$name = stream_socket_get_name(\$srv, false);\n"
	. "\$parts = explode(':', \$name);\n"
	. "file_put_contents(" . var_export($vpsPortFile, true) . ", end(\$parts));\n"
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
	. "  file_put_contents(" . var_export($vpsReqFile, true) . ", \$raw);\n"
	. "  \$respBody = '{\"status\":\"processed\"}';\n"
	. "  fwrite(\$cli, \"HTTP/1.1 200 OK\\r\\nContent-Type: application/json\\r\\nContent-Length: \" . strlen(\$respBody) . \"\\r\\nConnection: close\\r\\n\\r\\n\" . \$respBody);\n"
	. "  fclose(\$cli);\n"
	. "}\n"
	. "fclose(\$srv);\n"
);
$vpsProc = proc_open(
	array(PHP_BINARY, $vpsSrvFile),
	array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
	$vpsPipes
);
$vpsPort = 0;
$vpsDeadline = microtime(true) + 3.0;
while (microtime(true) < $vpsDeadline)
{
	if (is_file($vpsPortFile))
	{
		$vpsPort = (int) trim((string) file_get_contents($vpsPortFile));
		if ($vpsPort > 0)
		{
			break;
		}
	}
	usleep(50000);
}
if ($vpsPort > 0)
{
	$prevAppBaseUrl = getenv('APP_BASE_URL');
	putenv('APP_BASE_URL=https://tiket.example.com');
	$vpsClient = new InternalHttpClient($telemetry, $kernel, array(
		'base_url' => 'http://127.0.0.1:' . $vpsPort,
		'transport' => 'curl',
		'secret' => $internalSecret,
		'server' => array(),
	));
	$vpsEngine = new SyncPayEngine($syncpayModel, $vpsClient, $webhookSecret, array('hold_ttl_minutes' => 10));

	$ssrfBlocked = $vpsEngine->createOrGetCharge(array(
		'external_order_code' => 'ORD-20270120-SSRF0001',
		'amount_idr' => 60000,
		'channel' => 'QRIS',
		'callback_url' => 'https://attacker.invalid/webhook',
		'return_url' => 'https://tiket.example.com/order/ORD-20270120-SSRF0001',
		'expires_at' => $expiresFuture,
	), 'corr-sp-ssrf');
	ts_assert($ssrfBlocked['ok'] === false && (int) $ssrfBlocked['http_status'] === 422, 'SSRF guard rejects untrusted callback_url host with 422');

	$vpsChargeRes = $vpsEngine->createOrGetCharge(array(
		'external_order_code' => 'ORD-20270120-VPS00001',
		'amount_idr' => 60000,
		'channel' => 'QRIS',
		'callback_url' => 'https://tiket.example.com/api/webhooks/syncpay',
		'return_url' => 'https://tiket.example.com/order/ORD-20270120-VPS00001',
		'expires_at' => $expiresFuture,
	), 'corr-sp-vps');
	$vpsConfirm = $vpsEngine->confirmCharge((string) $vpsChargeRes['charge']['charge_id'], 'PAID', 'corr-sp-vps');
	if ($prevAppBaseUrl === false)
	{
		putenv('APP_BASE_URL');
	}
	else
	{
		putenv('APP_BASE_URL=' . $prevAppBaseUrl);
	}
	$vpsCaptured = is_file($vpsReqFile) ? (string) file_get_contents($vpsReqFile) : '';
	ts_assert(
		$vpsConfirm['ok'] === true
			&& (int) ($vpsConfirm['webhook']['http_status'] ?? 0) === 200
			&& ($vpsConfirm['webhook']['transport'] ?? '') === 'curl',
		'VPS loopback: SyncPayEngine webhook with https://tiket.example.com callback routes via curl to 127.0.0.1:' . $vpsPort . ' (200)'
	);
	ts_assert(
		strpos($vpsCaptured, "POST /api/webhooks/syncpay HTTP/") === 0
			&& preg_match('/^Host:\s*tiket\.example\.com\b/im', $vpsCaptured) === 1
			&& preg_match('/^X-Forwarded-Proto:\s*https\b/im', $vpsCaptured) === 1,
		'VPS loopback: SyncPayEngine webhook preserves /api/webhooks/syncpay, Host: tiket.example.com, and X-Forwarded-Proto: https'
	);
}
else
{
	ts_assert(false, 'VPS loopback TCP capture listener failed to bind');
}
if (is_resource($vpsProc))
{
	foreach ($vpsPipes as $vp) { if (is_resource($vp)) fclose($vp); }
	proc_close($vpsProc);
}
@unlink($vpsPortFile);
@unlink($vpsReqFile);
@unlink($vpsSrvFile);

// LocalSignedHttpKernel routes via SyncPayLocalAdapter
$adapter = new SyncPayLocalAdapter($httpClient);
$adCreate1 = $adapter->createCharge(array(
	'external_order_code' => 'ORD-20270120-KERN0001',
	'amount_idr' => 125000,
	'channel' => 'VA_MANDIRI',
	'callback_url' => 'http://127.0.0.1/api/webhooks/syncpay',
	'return_url' => 'http://127.0.0.1/order/ORD-20270120-KERN0001',
	'expires_at' => $expiresFuture,
), 'corr-sp-kern');
ts_assert($adCreate1['ok'] === true && $adCreate1['http_status'] === 201, 'SyncPayLocalAdapter creates charge via LocalSignedHttpKernel');
$kernChargeId = (string) ($adCreate1['charge']['charge_id'] ?? '');
$adFetch = $adapter->fetchChargeStatus($kernChargeId, 'corr-sp-kern');
ts_assert($adFetch['ok'] === true && $adFetch['charge']['charge_id'] === $kernChargeId, 'SyncPayLocalAdapter fetches charge status via LocalSignedHttpKernel');
$adCreate2 = $adapter->createCharge(array(
	'external_order_code' => 'ORD-20270120-KERN0001',
	'amount_idr' => 125000,
	'channel' => 'VA_MANDIRI',
	'callback_url' => 'http://127.0.0.1/api/webhooks/syncpay',
	'return_url' => 'http://127.0.0.1/order/ORD-20270120-KERN0001',
	'expires_at' => $expiresFuture,
), 'corr-sp-kern-dup');
ts_assert($adCreate2['ok'] === true && $adCreate2['http_status'] === 200 && $adCreate2['charge']['charge_id'] === $kernChargeId, 'Duplicate SyncPayLocalAdapter call returns 200 with same charge_id');

// Assertion 6: Real HTTP endpoint tests against CI3 router via php -S
$dbPass = (string) (getenv('TIKETSYNC_TEST_DB_PASS') !== false ? getenv('TIKETSYNC_TEST_DB_PASS') : '');
if ($dbPass === '')
{
	foreach (array((string) tiketsync_config('DB_PASSWORD', ''), 'root', '') as $cand)
	{
		$probe = @new mysqli((string) tiketsync_config('DB_HOST', '127.0.0.1'), (string) tiketsync_config('DB_USER', 'root'), $cand, 'tiketsync_test', (int) tiketsync_config('DB_PORT', 3306));
		if ($probe && ! $probe->connect_errno)
		{
			$dbPass = $cand;
			$probe->close();
			break;
		}
	}
}

$port = 18480 + (getmypid() % 200);
$routerScript = sys_get_temp_dir() . '/tiketsync_sp_router_' . getmypid() . '.php';
$errLog = sys_get_temp_dir() . '/tiketsync_sp_err_' . getmypid() . '.log';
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
	'INTERNAL_TRANSPORT' => 'curl',
	'CI_ENV' => 'testing',
));

$cmd = array(PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $rootDir, $routerScript);
$descriptors = array(
	0 => array('pipe', 'r'),
	1 => array('file', $errLog, 'w'),
	2 => array('file', $errLog, 'a'),
);
$proc = proc_open($cmd, $descriptors, $pipes, $rootDir, $env);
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
ts_assert($serverUp, 'HTTP test server booted for SyncPay endpoint verification' . $srvDiag);

if ($serverUp)
{
	$httpReq = function (string $method, string $path, array $headers = array(), string $rawBody = '', array $cookies = array()) use ($port): array {
		$ch = curl_init('http://127.0.0.1:' . $port . $path);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_HEADER, true);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_TIMEOUT, 5);
		$hdrLines = array();
		foreach ($headers as $hk => $hv)
		{
			$hdrLines[] = $hk . ': ' . $hv;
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
		if ($rawBody !== '' || in_array($method, array('POST', 'PUT', 'PATCH'), true))
		{
			curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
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
	};

	$apiBody = (string) json_encode(array(
		'external_order_code' => 'ORD-20270120-HTTP0001',
		'amount_idr' => 200000,
		'channel' => 'QRIS',
		'callback_url' => 'http://127.0.0.1:' . $port . '/api/webhooks/syncpay',
		'return_url' => 'http://127.0.0.1:' . $port . '/order/ORD-20270120-HTTP0001',
		'expires_at' => $expiresFuture,
	), JSON_UNESCAPED_SLASHES);

	// 6. Unsigned POST to /syncpay/api/v1/charges returns 401
	$unsignedResp = $httpReq('POST', '/syncpay/api/v1/charges', array('Content-Type' => 'application/json'), $apiBody);
	ts_assert_eq(401, $unsignedResp['status'], 'HTTP Test 6: Unsigned POST /syncpay/api/v1/charges returns 401');
	ts_assert(is_array($unsignedResp['json']), 'HTTP Test 6: Unsigned 401 response is pure JSON');

	// Expired timestamp returns 401
	$expiredSig = HmacSigner::signRequest('POST', '/syncpay/api/v1/charges', $apiBody, $internalSecret, time() - 600);
	$expiredResp = $httpReq('POST', '/syncpay/api/v1/charges', array(
		'Content-Type' => 'application/json',
		'X-Service-Timestamp' => (string) $expiredSig['timestamp'],
		'X-Service-Signature' => $expiredSig['signature'],
	), $apiBody);
	ts_assert_eq(401, $expiredResp['status'], 'HTTP: Expired HMAC timestamp POST /syncpay/api/v1/charges returns 401');

	// Signed POST creates charge (201) then duplicate returns 200 with same charge_id
	$validSig = HmacSigner::signRequest('POST', '/syncpay/api/v1/charges', $apiBody, $internalSecret);
	$signedHeaders = array(
		'Content-Type' => 'application/json',
		'X-Correlation-ID' => 'corr-sp-http-1',
		'X-Service-Timestamp' => (string) $validSig['timestamp'],
		'X-Service-Signature' => $validSig['signature'],
	);
	$signedResp1 = $httpReq('POST', '/syncpay/api/v1/charges', $signedHeaders, $apiBody);
	ts_assert_eq(201, $signedResp1['status'], 'HTTP: Signed POST /syncpay/api/v1/charges returns 201');
	$httpChargeId = (string) ($signedResp1['json']['charge_id'] ?? '');
	ts_assert(preg_match('/^[a-f0-9]{32}$/', $httpChargeId) === 1, 'HTTP: Created charge_id is 32 lowercase hex chars');

	$signedResp2 = $httpReq('POST', '/syncpay/api/v1/charges', $signedHeaders, $apiBody);
	ts_assert_eq(200, $signedResp2['status'], 'HTTP: Duplicate signed POST /syncpay/api/v1/charges returns 200');
	ts_assert_eq($httpChargeId, $signedResp2['json']['charge_id'] ?? '', 'HTTP: Duplicate POST returns same charge_id');

	// Unsigned GET /syncpay/api/v1/charges/{id} returns 401
	$getUnsigned = $httpReq('GET', '/syncpay/api/v1/charges/' . $httpChargeId);
	ts_assert_eq(401, $getUnsigned['status'], 'HTTP: Unsigned GET /syncpay/api/v1/charges/{id} returns 401');

	// Signed GET /syncpay/api/v1/charges/{id} returns 200
	$getPath = '/syncpay/api/v1/charges/' . $httpChargeId;
	$getSig = HmacSigner::signRequest('GET', $getPath, '', $internalSecret);
	$getSigned = $httpReq('GET', $getPath, array(
		'X-Correlation-ID' => 'corr-sp-http-1',
		'X-Service-Timestamp' => (string) $getSig['timestamp'],
		'X-Service-Signature' => $getSig['signature'],
	));
	ts_assert_eq(200, $getSigned['status'], 'HTTP: Signed GET /syncpay/api/v1/charges/{id} returns 200');
	ts_assert_eq('ORD-20270120-HTTP0001', $getSigned['json']['external_order_code'] ?? '', 'HTTP: GET charge returns external_order_code');

	// Public payment page renders 200
	$payPage = $httpReq('GET', '/syncpay/pay/' . $httpChargeId);
	ts_assert_eq(200, $payPage['status'], 'HTTP: GET /syncpay/pay/{id} renders 200');
	ts_assert(strpos($payPage['body'], 'ORD-20270120-HTTP0001') !== false, 'HTTP: Payment page shows external_order_code');

	$csrfToken = '';
	if (preg_match('/Set-Cookie:\s*tiketsync_csrf_cookie=([^;]+)/i', $payPage['headers'], $m))
	{
		$csrfToken = urldecode($m[1]);
	}
	$csrfCookies = ($csrfToken !== '') ? array('tiketsync_csrf_cookie' => $csrfToken) : array();
	$csrfPrefix = ($csrfToken !== '') ? 'tiketsync_csrf=' . rawurlencode($csrfToken) . '&' : '';

	// Switch channel via HTTP POST /syncpay/pay/{id}/confirm
	$switchResp = $httpReq(
		'POST',
		'/syncpay/pay/' . $httpChargeId . '/confirm',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		$csrfPrefix . 'action=switch_channel&channel=VA_BCA',
		$csrfCookies
	);
	ts_assert_eq(200, $switchResp['status'], 'HTTP: POST /syncpay/pay/{id}/confirm switches channel');
	ts_assert_eq('VA_BCA', $switchResp['json']['charge']['channel'] ?? '', 'HTTP: Charge channel updated to VA_BCA');

	// Re-clicking already-active channel returns 200 (not 409)
	$switchSameResp = $httpReq(
		'POST',
		'/syncpay/pay/' . $httpChargeId . '/confirm',
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		$csrfPrefix . 'action=switch_channel&channel=VA_BCA',
		$csrfCookies
	);
	ts_assert_eq(200, $switchSameResp['status'], 'HTTP: Re-selecting active VA_BCA channel returns 200');
	ts_assert(($switchSameResp['json']['ok'] ?? false) === true && ($switchSameResp['json']['charge']['channel'] ?? '') === 'VA_BCA', 'HTTP: Re-selecting active channel returns ok=true and keeps VA_BCA');

	// Console requires ADMIN role across GET, resend, and tamper endpoints
	$consoleHtml = $httpReq('GET', '/syncpay/console');
	ts_assert(
		in_array($consoleHtml['status'], array(302, 307), true)
			&& stripos($consoleHtml['headers'], 'auth/login') !== false,
		'HTTP: GET /syncpay/console without ADMIN session redirects to auth/login (got ' . $consoleHtml['status'] . ')'
	);
	$consoleJson = $httpReq('GET', '/syncpay/console', array('Accept' => 'application/json'));
	ts_assert_eq(401, $consoleJson['status'], 'HTTP: GET /syncpay/console JSON without ADMIN session returns 401');
	$resendUnauth = $httpReq(
		'POST',
		'/syncpay/console/resend/' . $httpChargeId,
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		rtrim($csrfPrefix, '&'),
		$csrfCookies
	);
	ts_assert_eq(401, $resendUnauth['status'], 'HTTP: POST /syncpay/console/resend/{id} without ADMIN returns 401');
	$tamperUnauth = $httpReq(
		'POST',
		'/syncpay/console/tamper/' . $httpChargeId,
		array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'),
		rtrim($csrfPrefix, '&'),
		$csrfCookies
	);
	ts_assert_eq(401, $tamperUnauth['status'], 'HTTP: POST /syncpay/console/tamper/{id} without ADMIN returns 401');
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
