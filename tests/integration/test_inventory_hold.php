<?php
/**
 * Task 3 Integration Tests: Core InventoryHoldModule, Global Lock Order,
 * SyncPayLocalAdapter, & Order Access Guard (HTTP + Unit/Integration).
 */

require_once dirname(__DIR__) . '/bootstrap.php';

$coreModelFile = TIKETSYNC_ROOT . '/application/models/Core_model.php';
$seamFile = TIKETSYNC_ROOT . '/application/libraries/tiketsync/PaymentGatewaySeam.php';
$adapterFile = TIKETSYNC_ROOT . '/application/libraries/tiketsync/SyncPayLocalAdapter.php';
$moduleFile = TIKETSYNC_ROOT . '/application/libraries/tiketsync/InventoryHoldModule.php';
$hmacFile = TIKETSYNC_ROOT . '/application/libraries/tiketsync/HmacSigner.php';
$httpClientFile = TIKETSYNC_ROOT . '/application/libraries/tiketsync/InternalHttpClient.php';

foreach (array($hmacFile, $httpClientFile, $coreModelFile, $seamFile, $adapterFile, $moduleFile) as $file)
{
	if ( ! is_file($file))
	{
		echo "[FAIL] Required file missing: " . str_replace('\\', '/', $file) . "\n";
		exit(1);
	}
	require_once $file;
}

/**
 * Deterministic in-memory fake implementing PaymentGatewaySeam.
 */
class FakePaymentGatewayAdapter implements PaymentGatewaySeam
{
	/** @var array */
	public $createCalls = array();

	/** @var array */
	public $fetchCalls = array();

	/** @var callable|null */
	public $createHandler = null;

	/** @var callable|null */
	public $fetchHandler = null;

	public function createCharge(array $orderPayload, string $corrId): array
	{
		$this->createCalls[] = array('payload' => $orderPayload, 'corr_id' => $corrId);
		if ($this->createHandler !== null)
		{
			return call_user_func($this->createHandler, $orderPayload, $corrId);
		}

		$chargeId = bin2hex(random_bytes(16));
		return array(
			'ok' => true,
			'http_status' => 201,
			'charge' => array(
				'charge_id' => $chargeId,
				'external_order_code' => $orderPayload['external_order_code'],
				'status' => 'PENDING',
				'checkout_url' => 'http://127.0.0.1/syncpay/pay/' . $chargeId,
				'expires_at' => $orderPayload['expires_at'],
			),
			'error' => null,
		);
	}

	public function fetchChargeStatus(string $chargeId, string $corrId): array
	{
		$this->fetchCalls[] = array('charge_id' => $chargeId, 'corr_id' => $corrId);
		if ($this->fetchHandler !== null)
		{
			return call_user_func($this->fetchHandler, $chargeId, $corrId);
		}

		return array(
			'ok' => true,
			'http_status' => 200,
			'charge' => array(
				'charge_id' => $chargeId,
				'status' => 'PENDING',
			),
			'error' => null,
		);
	}
}

$mysqli = tiketsync_test_db(false);
tiketsync_test_reset_db($mysqli, 'tiketsync_test');

$dbName = 'tiketsync_test';
$coreModel = new Core_model($mysqli);
$fakeGateway = new FakePaymentGatewayAdapter();
$orderSecret = 'test-order-access-secret-for-task-3';
$module = new InventoryHoldModule($coreModel, $fakeGateway, 10, $orderSecret, array(
	'base_url' => 'http://localhost/TiketSync',
));

// Helper to set a dedicated tier to total_quota = 5, held = 0, sold = 0
function resetTierQuota(mysqli $db, int $tierId, int $total, int $held = 0, int $sold = 0): void
{
	$stmt = $db->prepare('UPDATE core_ticket_tiers SET total_quota = ?, held_quota = ?, sold_quota = ? WHERE id = ?');
	$stmt->bind_param('iiii', $total, $held, $sold, $tierId);
	$stmt->execute();
	$stmt->close();
}

function getTierRow(mysqli $db, int $tierId): array
{
	$res = $db->query('SELECT id, total_quota, held_quota, sold_quota FROM core_ticket_tiers WHERE id = ' . $tierId);
	return $res->fetch_assoc();
}

$testTierId = 3; // Event 1, VIP Stage
$testEventId = 1;
resetTierQuota($mysqli, $testTierId, 5, 0, 0);

$buyer = array(
	'name' => 'Budi Santoso',
	'email' => 'budi@example.test',
	'phone' => '081234567890',
	'channel' => 'QRIS',
);

// 1. Holding qty=2 on tier with total=5 leaves available=3, held=2, status='HELD', payment_charge_id saved, access_salt non-empty
$res1 = $module->createHoldOrder($testEventId, $testTierId, 2, $buyer, 'corr-hold-1');
ts_assert($res1['ok'] === true, 'Test 1: createHoldOrder(qty=2) succeeds');
ts_assert_eq(201, $res1['http_status'], 'Test 1: HTTP status is 201');
$tierAfter1 = getTierRow($mysqli, $testTierId);
$avail1 = (int) $tierAfter1['total_quota'] - (int) $tierAfter1['held_quota'] - (int) $tierAfter1['sold_quota'];
ts_assert_eq(2, (int) $tierAfter1['held_quota'], 'Test 1: held_quota is 2');
ts_assert_eq(3, $avail1, 'Test 1: available quota is 3');
ts_assert_eq('HELD', $res1['order']['status'], 'Test 1: order status is HELD');
ts_assert(! empty($res1['order']['payment_charge_id']), 'Test 1: payment_charge_id is saved');
ts_assert(strlen((string) $res1['order']['access_salt']) === 32, 'Test 1: access_salt is 32 hex chars');
ts_assert(! empty($res1['access_token']), 'Test 1: access_token returned');
ts_assert(
	count($fakeGateway->createCalls) === 1
		&& strpos((string) $fakeGateway->createCalls[0]['payload']['return_url'], '?k=') === false
		&& strpos((string) $fakeGateway->createCalls[0]['payload']['return_url'], 'k=') === false,
	'Test 1: return_url sent to gateway contains NO ?k= token'
);
ts_assert_eq(
	$res1['order']['order_code'],
	$fakeGateway->createCalls[0]['payload']['external_order_code'],
	'Test 1: external_order_code passed for idempotency'
);

// 2. Holding qty=5 or qty=0 returns 422 (enforces 1..4 limit)
$resQty5 = $module->createHoldOrder($testEventId, $testTierId, 5, $buyer, 'corr-hold-q5');
ts_assert($resQty5['ok'] === false && $resQty5['http_status'] === 422, 'Test 2: qty=5 returns 422');
$resQty0 = $module->createHoldOrder($testEventId, $testTierId, 0, $buyer, 'corr-hold-q0');
ts_assert($resQty0['ok'] === false && $resQty0['http_status'] === 422, 'Test 2: qty=0 returns 422');
$resBadEmail = $module->createHoldOrder($testEventId, $testTierId, 1, array('name' => 'A', 'email' => 'not-an-email'), 'corr-hold-email');
ts_assert($resBadEmail['ok'] === false && $resBadEmail['http_status'] === 422, 'Test 2: invalid email returns 422');

// 3. Reclaiming an expired HELD order flips it to EXPIRED and decrements held_quota cleanly; running TWICE does NOT decrement twice
$pastExpiry = date('Y-m-d H:i:s', time() - 60);
$order1Id = (int) $res1['order']['id'];
$updStmt = $mysqli->prepare('UPDATE core_orders SET hold_expires_at = ? WHERE id = ?');
$updStmt->bind_param('si', $pastExpiry, $order1Id);
$updStmt->execute();
$updStmt->close();

$nowSql = date('Y-m-d H:i:s');
$coreModel->beginTransaction();
$coreModel->getTierByIdForUpdate($testTierId);
$reclaimedFirst = $module->reclaimExpiredForTierLocked($testTierId, $nowSql);
$coreModel->commit();
ts_assert_eq(2, $reclaimedFirst, 'Test 3: first reclaim returns 2 seats');
$tierAfterRec1 = getTierRow($mysqli, $testTierId);
ts_assert_eq(0, (int) $tierAfterRec1['held_quota'], 'Test 3: held_quota drops from 2 to 0');
$order1AfterRec = $coreModel->getOrderById($order1Id);
ts_assert_eq('EXPIRED', $order1AfterRec['status'], 'Test 3: order flipped to EXPIRED');

$coreModel->beginTransaction();
$coreModel->getTierByIdForUpdate($testTierId);
$reclaimedSecond = $module->reclaimExpiredForTierLocked($testTierId, $nowSql);
$coreModel->commit();
ts_assert_eq(0, $reclaimedSecond, 'Test 3: second reclaim returns 0 seats');
$tierAfterRec2 = getTierRow($mysqli, $testTierId);
ts_assert_eq(0, (int) $tierAfterRec2['held_quota'], 'Test 3: held_quota remains 0 (no double decrement)');

// 4. Attempting to hold qty=3 when remaining=2 returns 409 and never makes held_quota negative
resetTierQuota($mysqli, $testTierId, 5, 0, 3); // sold=3, remaining=2
$resOver = $module->createHoldOrder($testEventId, $testTierId, 3, $buyer, 'corr-hold-over');
ts_assert($resOver['ok'] === false && $resOver['http_status'] === 409, 'Test 4: qty=3 when remaining=2 returns 409');
$tierAfterOver = getTierRow($mysqli, $testTierId);
ts_assert_eq(0, (int) $tierAfterOver['held_quota'], 'Test 4: held_quota stays 0 after 409');
ts_assert_eq(3, (int) $tierAfterOver['sold_quota'], 'Test 4: sold_quota stays 3 after 409');

// 5. When PaymentGatewaySeam::createCharge() returns 500 or throws, compensating TX2 marks order CANCELLED and restores held_quota
resetTierQuota($mysqli, $testTierId, 5, 0, 0);
$fakeGateway->createHandler = function () {
	return array(
		'ok' => false,
		'http_status' => 500,
		'charge' => null,
		'error' => 'syncpay_internal_error',
	);
};
$resGwFail = $module->createHoldOrder($testEventId, $testTierId, 2, $buyer, 'corr-hold-gw500');
ts_assert($resGwFail['ok'] === false && $resGwFail['http_status'] >= 500, 'Test 5: gateway 500 fails cleanly');
ts_assert_eq('CANCELLED', $resGwFail['order']['status'], 'Test 5: compensating TX2 marks order CANCELLED');
ts_assert_eq(0, (int) getTierRow($mysqli, $testTierId)['held_quota'], 'Test 5: held_quota restored to 0 on 500');

$fakeGateway->createHandler = function () {
	throw new RuntimeException('network_timeout');
};
$resGwThrow = $module->createHoldOrder($testEventId, $testTierId, 1, $buyer, 'corr-hold-gwthrow');
ts_assert($resGwThrow['ok'] === false && $resGwThrow['http_status'] >= 500, 'Test 5b: gateway exception fails cleanly');
ts_assert_eq('CANCELLED', $resGwThrow['order']['status'], 'Test 5b: compensating TX2 marks order CANCELLED on throw');
ts_assert_eq(0, (int) getTierRow($mysqli, $testTierId)['held_quota'], 'Test 5b: held_quota restored to 0 on throw');

// 5c. If order expires/reclaims during slow gateway createCharge(), TX2 returns 409 order_no_longer_held
resetTierQuota($mysqli, $testTierId, 5, 0, 0);
$fakeGateway->createHandler = function (array $orderPayload) use ($mysqli, $module, $testTierId) {
	$expTime = date('Y-m-d H:i:s', time() - 60);
	$code = (string) $orderPayload['external_order_code'];
	$s = $mysqli->prepare('UPDATE core_orders SET hold_expires_at = ? WHERE order_code = ?');
	$s->bind_param('ss', $expTime, $code);
	$s->execute();
	$s->close();

	$module->reclaimExpiredForTier($testTierId, date('Y-m-d H:i:s'));

	$chargeId = bin2hex(random_bytes(16));
	return array(
		'ok' => true,
		'http_status' => 201,
		'charge' => array(
			'charge_id' => $chargeId,
			'external_order_code' => $code,
			'status' => 'PENDING',
		),
		'error' => null,
	);
};
$resTx2Race = $module->createHoldOrder($testEventId, $testTierId, 2, $buyer, 'corr-hold-tx2-race');
ts_assert(
	$resTx2Race['ok'] === false
		&& $resTx2Race['http_status'] === 409
		&& $resTx2Race['error'] === 'order_no_longer_held',
	'Test 5c: createHoldOrder returns 409 order_no_longer_held when expired before TX2'
);
ts_assert(
	is_array($resTx2Race['order'])
		&& $resTx2Race['order']['status'] === 'EXPIRED'
		&& $resTx2Race['order']['payment_charge_id'] === null
		&& (int) getTierRow($mysqli, $testTierId)['held_quota'] === 0,
	'Test 5c: expired order keeps status EXPIRED, null payment_charge_id, and held_quota=0'
);

// Reset fake gateway to success and create a valid order for tests 6 & 7 + reconcile tests
$fakeGateway->createHandler = null;
$orderRes = $module->createHoldOrder($testEventId, $testTierId, 2, $buyer, 'corr-access-1');
ts_assert($orderRes['ok'] === true, 'Setup for Tests 6-7: created order');
$order = $orderRes['order'];
$validToken = $orderRes['access_token'];
$tamperedToken = substr($validToken, 0, -1) . (substr($validToken, -1) === 'a' ? 'b' : 'a');

// 6 & 7. Direct authorizeOrderAccess checks
ts_assert($module->authorizeOrderAccess($order, null, null) === false, 'Test 6: missing cookie and ?k= denied');
ts_assert($module->authorizeOrderAccess($order, $validToken, null) === true, 'Test 7: valid cookie token authorized');
ts_assert($module->authorizeOrderAccess($order, null, $validToken) === true, 'Test 7: valid ?k= token authorized');
ts_assert($module->authorizeOrderAccess($order, null, $tamperedToken) === false, 'Test 7: tampered ?k= denied');
ts_assert($module->authorizeOrderAccess($order, $tamperedToken, null) === false, 'Test 7: tampered cookie denied');

// 8. ReconcileOrder tests (FAILED releases held_quota; PAID invokes optional callback)
$callbackInvoked = false;
$fakeGateway->fetchHandler = function ($chargeId) {
	return array(
		'ok' => true,
		'http_status' => 200,
		'charge' => array('charge_id' => $chargeId, 'status' => 'PAID'),
		'error' => null,
	);
};
$recPaidNoCb = $module->reconcileOrder($order['order_code'], 'corr-rec-paid-nocb', null);
ts_assert($recPaidNoCb['ok'] === true && $recPaidNoCb['action'] === 'paid_fulfillment_pending', 'Test 8a: reconcileOrder PAID without callback returns paid_fulfillment_pending');

$recPaidWithCb = $module->reconcileOrder($order['order_code'], 'corr-rec-paid-cb', function ($ord, $chg, $cid) use (&$callbackInvoked) {
	$callbackInvoked = ($ord['order_code'] !== '' && ($chg['status'] ?? '') === 'PAID' && $cid === 'corr-rec-paid-cb');
	return array('ok' => true, 'http_status' => 200, 'action' => 'fulfilled_by_callback');
});
ts_assert($callbackInvoked === true && $recPaidWithCb['action'] === 'fulfilled_by_callback', 'Test 8b: reconcileOrder PAID invokes callback hook');

$fakeGateway->fetchHandler = function ($chargeId) {
	return array(
		'ok' => true,
		'http_status' => 200,
		'charge' => array('charge_id' => $chargeId, 'status' => 'FAILED'),
		'error' => null,
	);
};
$recFailed = $module->reconcileOrder($order['order_code'], 'corr-rec-fail', null);
ts_assert($recFailed['ok'] === true && $recFailed['order']['status'] === 'CANCELLED', 'Test 8c: reconcileOrder FAILED marks HELD order CANCELLED');
ts_assert_eq(0, (int) getTierRow($mysqli, $testTierId)['held_quota'], 'Test 8c: reconcileOrder FAILED releases held_quota');

// Re-create order to test HTTP Orders routes (Tests 6 & 7 over real CI3 HTTP server)
$httpOrderRes = $module->createHoldOrder($testEventId, $testTierId, 1, $buyer, 'corr-http-1');
$httpOrder = $httpOrderRes['order'];
$httpCode = $httpOrder['order_code'];
$httpToken = $httpOrderRes['access_token'];
$httpTampered = substr($httpToken, 0, -1) . (substr($httpToken, -1) === '0' ? '1' : '0');

// Determine MySQL password that worked in bootstrap
$dbPassword = '';
$envPass = getenv('TIKETSYNC_TEST_DB_PASS');
if ($envPass !== false)
{
	$dbPassword = $envPass;
}
else
{
	$cfgPass = (string) tiketsync_config('DB_PASSWORD', '');
	foreach (array_values(array_unique(array($cfgPass, 'root', ''))) as $cand)
	{
		$probe = @new mysqli((string) tiketsync_config('DB_HOST', '127.0.0.1'), (string) tiketsync_config('DB_USER', 'root'), $cand, '', (int) tiketsync_config('DB_PORT', 3306));
		if ($probe && ! $probe->connect_errno)
		{
			$dbPassword = $cand;
			$probe->close();
			break;
		}
	}
}

// Start temporary PHP built-in server targeting tiketsync_test via CI3 router
$port = 18093;
$routerScript = sys_get_temp_dir() . '/tiketsync_task3_router_' . getmypid() . '.php';
$routerCode = "<?php\n"
	. "\$uri = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);\n"
	. "\$file = " . var_export(TIKETSYNC_ROOT, true) . " . \$uri;\n"
	. "if (\$uri !== '/' && is_file(\$file)) { return false; }\n"
	. "\$_SERVER['SCRIPT_NAME'] = '/index.php';\n"
	. "require " . var_export(TIKETSYNC_ROOT . '/index.php', true) . ";\n";
file_put_contents($routerScript, $routerCode);

$baseEnv = getenv();
if ( ! is_array($baseEnv))
{
	$baseEnv = $_ENV;
}
$env = array_merge($baseEnv, array(
	'DB_NAME' => $dbName,
	'DB_PASSWORD' => $dbPassword,
	'CI_ENV' => 'testing',
	'ORDER_ACCESS_SECRET' => $orderSecret,
	'INTERNAL_TRANSPORT' => 'local',
));

$errLog = sys_get_temp_dir() . '/tiketsync_task3_srv_' . getmypid() . '.log';
$descriptors = array(
	0 => array('pipe', 'r'),
	1 => array('file', $errLog, 'w'),
	2 => array('file', $errLog, 'a'),
);
$cmd = array(PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', TIKETSYNC_ROOT, $routerScript);
$proc = proc_open($cmd, $descriptors, $pipes, TIKETSYNC_ROOT, $env);

$serverUp = false;
if (is_resource($proc))
{
	for ($i = 0; $i < 40; $i++)
	{
		$sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
		if ($sock)
		{
			fclose($sock);
			$serverUp = true;
			break;
		}
		usleep(100000);
	}
}
$srvDiag = ( ! $serverUp && is_file($errLog)) ? ' (' . trim((string) file_get_contents($errLog)) . ')' : '';
ts_assert($serverUp, 'HTTP server started for Orders route tests on port ' . $port . $srvDiag);

if ($serverUp)
{
	$httpReq = function (string $method, string $path, array $cookies = array(), string $body = '') use ($port) {
		$ch = curl_init('http://127.0.0.1:' . $port . $path);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_HEADER, true);
		curl_setopt($ch, CURLOPT_TIMEOUT, 5);
		$headers = array('Accept: application/json');
		if ($body !== '')
		{
			$headers[] = 'Content-Type: application/x-www-form-urlencoded';
			curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		}
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		if (count($cookies) > 0)
		{
			$pairs = array();
			foreach ($cookies as $ck => $cv)
			{
				$pairs[] = $ck . '=' . $cv;
			}
			curl_setopt($ch, CURLOPT_COOKIE, implode('; ', $pairs));
		}
		$raw = curl_exec($ch);
		$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$hdrSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
		curl_close($ch);
		$respHeaders = substr((string) $raw, 0, $hdrSize);
		$respBody = substr((string) $raw, $hdrSize);
		return array('status' => $status, 'headers' => $respHeaders, 'body' => $respBody, 'json' => json_decode($respBody, true));
	};

	// First GET /order/{code}?k=valid to grab CSRF cookie cleanly and verify authorized HTML view
	$pageResp = $httpReq('GET', '/order/' . rawurlencode($httpCode) . '?k=' . rawurlencode($httpToken));
	ts_assert_eq(200, $pageResp['status'], 'HTTP: GET /order/{code}?k=valid returns 200');
	$csrfToken = '';
	if (preg_match('/Set-Cookie:\s*tiketsync_csrf_cookie=([^;]+)/i', $pageResp['headers'], $m))
	{
		$csrfToken = urldecode($m[1]);
	}

	// Test 6 (HTTP): GET /order/{code}/status without cookie or ?k= returns 403
	$stNoAuth = $httpReq('GET', '/order/' . rawurlencode($httpCode) . '/status');
	ts_assert_eq(403, $stNoAuth['status'], 'HTTP Test 6: GET /order/{code}/status without auth returns 403');
	ts_assert(is_array($stNoAuth['json']), 'HTTP Test 6: status 403 response is pure JSON');

	// Test 6 (HTTP): POST /order/{code}/reconcile with valid CSRF but without cookie or ?k= returns 403 JSON forbidden
	$csrfCookies = ($csrfToken !== '') ? array('tiketsync_csrf_cookie' => $csrfToken) : array();
	$csrfBody = ($csrfToken !== '') ? 'tiketsync_csrf=' . rawurlencode($csrfToken) : '';
	$recNoAuth = $httpReq('POST', '/order/' . rawurlencode($httpCode) . '/reconcile', $csrfCookies, $csrfBody);
	ts_assert_eq(403, $recNoAuth['status'], 'HTTP Test 6: POST /order/{code}/reconcile without order auth returns 403');
	ts_assert(is_array($recNoAuth['json']) && ($recNoAuth['json']['error'] ?? '') === 'forbidden', 'HTTP Test 6: reconcile 403 returns JSON forbidden from Orders guard');

	// Test 7 (HTTP): valid cookie authorizes GET /order/{code}/status
	$stCookie = $httpReq('GET', '/order/' . rawurlencode($httpCode) . '/status', array('ts_order_' . $httpCode => $httpToken));
	ts_assert_eq(200, $stCookie['status'], 'HTTP Test 7: GET /order/{code}/status with valid cookie returns 200');
	ts_assert_eq($httpCode, $stCookie['json']['order_code'] ?? '', 'HTTP Test 7: status JSON contains order_code');

	// Test 7 (HTTP): valid ?k= authorizes GET /order/{code}/status
	$stQuery = $httpReq('GET', '/order/' . rawurlencode($httpCode) . '/status?k=' . rawurlencode($httpToken));
	ts_assert_eq(200, $stQuery['status'], 'HTTP Test 7: GET /order/{code}/status with valid ?k= returns 200');

	// Test 7 (HTTP): tampered ?k= returns 403
	$stTamper = $httpReq('GET', '/order/' . rawurlencode($httpCode) . '/status?k=' . rawurlencode($httpTampered));
	ts_assert_eq(403, $stTamper['status'], 'HTTP Test 7: GET /order/{code}/status with tampered ?k= returns 403');

	// Test 7 (HTTP): tampered ?k= on POST /reconcile returns 403
	$recTamper = $httpReq('POST', '/order/' . rawurlencode($httpCode) . '/reconcile?k=' . rawurlencode($httpTampered), $csrfCookies, $csrfBody);
	ts_assert_eq(403, $recTamper['status'], 'HTTP Test 7: POST /order/{code}/reconcile with tampered ?k= returns 403');

	// Test 7 (HTTP): valid cookie + tampered ?k= returns 200 and does NOT overwrite the valid cookie
	$validCookieJar = array('ts_order_' . $httpCode => $httpToken);
	$showWithTamperedQ = $httpReq('GET', '/order/' . rawurlencode($httpCode) . '?k=' . rawurlencode($httpTampered), $validCookieJar);
	ts_assert_eq(200, $showWithTamperedQ['status'], 'HTTP Fix 1: GET /order/{code}?k=tampered with valid cookie returns 200');
	ts_assert(
		preg_match('/^Set-Cookie:\s*' . preg_quote('ts_order_' . $httpCode, '/') . '=/im', $showWithTamperedQ['headers']) !== 1,
		'HTTP Fix 1: tampered ?k= does NOT overwrite existing valid order cookie'
	);
	$stAfterTamperedShow = $httpReq('GET', '/order/' . rawurlencode($httpCode) . '/status', $validCookieJar);
	ts_assert_eq(200, $stAfterTamperedShow['status'], 'HTTP Fix 1: subsequent /status polling still returns 200');

	// Smoke check GET / and GET /event/{slug} render cleanly
	$catResp = $httpReq('GET', '/');
	ts_assert_eq(200, $catResp['status'], 'HTTP: GET / renders 200');
	ts_assert(strpos($catResp['body'], 'Soundwave Campus Fest 2027') !== false, 'HTTP: GET / lists seeded event');

	// Fix 3 (HTTP): GET /event/{slug} skips FOR UPDATE tier locks when no expired holds exist
	$lockConn = tiketsync_test_db(true);
	$lockConn->begin_transaction();
	$lockConn->query('SELECT id FROM core_ticket_tiers WHERE event_id = 1 FOR UPDATE');

	$evCh = curl_init('http://127.0.0.1:' . $port . '/event/soundwave-campus-fest-2027');
	curl_setopt($evCh, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($evCh, CURLOPT_TIMEOUT, 2);
	$evBody = curl_exec($evCh);
	$evStatus = (int) curl_getinfo($evCh, CURLINFO_HTTP_CODE);
	$evErr = curl_error($evCh);
	curl_close($evCh);

	$lockConn->rollback();
	$lockConn->close();

	ts_assert(
		$evStatus === 200 && $evErr === '' && strpos((string) $evBody, 'Soundwave Campus Fest 2027') !== false,
		'HTTP Fix 3: GET /event/{slug} returns 200 without blocking on FOR UPDATE tier locks when no expired holds exist'
	);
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

// Strict prefix check: SyncPayLocalAdapter uses InternalHttpClient and passes idempotency key
$mockClient = new class extends InternalHttpClient {
	public $calls = array();
	public function __construct() {}
	public function request(string $sourceService, string $targetService, string $method, string $pathAndQuery, array $body = array(), array $opts = array()): array
	{
		$this->calls[] = compact('sourceService', 'targetService', 'method', 'pathAndQuery', 'body', 'opts');
		if ($method === 'POST')
		{
			return array(
				'status' => 201,
				'body' => '{"charge_id":"0123456789abcdef0123456789abcdef","status":"PENDING"}',
				'json' => array('charge_id' => '0123456789abcdef0123456789abcdef', 'status' => 'PENDING'),
				'latency_ms' => 5,
				'error' => null,
				'transport' => 'local_kernel',
			);
		}
		return array(
			'status' => 200,
			'body' => '{"charge_id":"0123456789abcdef0123456789abcdef","status":"PAID"}',
			'json' => array('charge_id' => '0123456789abcdef0123456789abcdef', 'status' => 'PAID'),
			'latency_ms' => 4,
			'error' => null,
			'transport' => 'local_kernel',
		);
	}
};
$syncPayAdapter = new SyncPayLocalAdapter($mockClient);
$adCreate = $syncPayAdapter->createCharge(array(
	'external_order_code' => 'ORD-TEST-0001',
	'amount_idr' => 75000,
	'channel' => 'QRIS',
	'callback_url' => 'http://localhost/api/webhooks/syncpay',
	'return_url' => 'http://localhost/order/ORD-TEST-0001',
), 'corr-adapter-1');
ts_assert($adCreate['ok'] === true && $mockClient->calls[0]['pathAndQuery'] === '/syncpay/api/v1/charges', 'SyncPayLocalAdapter::createCharge posts to /syncpay/api/v1/charges');
ts_assert_eq('charge_ORD-TEST-0001', $mockClient->calls[0]['opts']['idempotency_key'] ?? '', 'SyncPayLocalAdapter::createCharge sets idempotency_key');
$adFetch = $syncPayAdapter->fetchChargeStatus('0123456789abcdef0123456789abcdef', 'corr-adapter-2');
ts_assert($adFetch['ok'] === true && $mockClient->calls[1]['method'] === 'GET' && $mockClient->calls[1]['pathAndQuery'] === '/syncpay/api/v1/charges/0123456789abcdef0123456789abcdef', 'SyncPayLocalAdapter::fetchChargeStatus gets /syncpay/api/v1/charges/{id}');

$mysqli->close();
ts_test_summary();
