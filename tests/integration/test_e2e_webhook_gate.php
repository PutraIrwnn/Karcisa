<?php
/**
 * Task 5 Integration Tests: E2E Webhook -> Gate Ticket Issuance -> Outbox Leasing -> Atomic Check-In
 * Also verifies resume from PAID_PENDING_FULFILLMENT, late PAYMENT_PAID conflict handling,
 * PAYMENT_FAILED release, zero plaintext QR token leakage, and live HTTP endpoints.
 */

require_once dirname(__DIR__) . '/bootstrap.php';

$requiredFiles = array(
	TIKETSYNC_ROOT . '/application/models/Core_model.php',
	TIKETSYNC_ROOT . '/application/models/Syncpay_model.php',
	TIKETSYNC_ROOT . '/application/models/Gate_model.php',
	TIKETSYNC_ROOT . '/application/models/Eai_model.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/HmacSigner.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/EaiTelemetryModule.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/LocalSignedHttpKernel.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/InternalHttpClient.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/PaymentGatewaySeam.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/SyncPayLocalAdapter.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/InventoryHoldModule.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/SyncPayEngine.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/PureSvgQr.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/TicketSignerModule.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/NotificationChannelSeam.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/InAppMailboxAdapter.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/PurePdfTicket.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/SmtpEmailAdapter.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/WhatsAppWebhookAdapter.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/OutboxDispatcherModule.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/GateCheckInModule.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/TicketFulfillmentSeam.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/GateHttpFulfillmentAdapter.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/WebhookReceiverModule.php',
	TIKETSYNC_ROOT . '/application/libraries/tiketsync/LocalServiceRouter.php',
);

foreach ($requiredFiles as $file)
{
	if ( ! is_file($file))
	{
		echo '[FAIL] Required file missing: ' . str_replace('\\', '/', $file) . "\n";
		exit(1);
	}
	require_once $file;
}

if ( ! class_exists('GateCheckInModule', false) || ! class_exists('WebhookReceiverModule', false))
{
	echo "[FAIL] Task 5 classes not loaded\n";
	exit(1);
}

$mysqli = tiketsync_test_db(false);
tiketsync_test_reset_db($mysqli, 'tiketsync_test');

$internalSecret = 'test-internal-eai-secret-task5';
$webhookSecret = 'test-syncpay-webhook-secret-task5';
$orderAccessSecret = 'test-order-access-secret-task5';
$qrSecret = 'test-gate-qr-secret-task5-exclusive';

$coreModel = new Core_model($mysqli);
$syncpayModel = new Syncpay_model($mysqli);
$gateModel = new Gate_model($mysqli);
$eaiModel = new Eai_model($mysqli);
$telemetry = new EaiTelemetryModule($eaiModel);

$kernel = new LocalSignedHttpKernel($telemetry, array(
	'secret' => $internalSecret,
	'webhook_secret' => $webhookSecret,
));
$httpClient = new InternalHttpClient($telemetry, $kernel, array(
	'secret' => $internalSecret,
	'transport' => 'local',
));

$syncpayEngine = new SyncPayEngine($syncpayModel, $httpClient, $webhookSecret, array('hold_ttl_minutes' => 10));
$ticketSigner = new TicketSignerModule($gateModel, $qrSecret, array(
	'smtp_enabled' => false,
	'wa_enabled' => false,
));
$checkInModule = new GateCheckInModule($gateModel, $ticketSigner, $telemetry);
$gateAdapter = new GateHttpFulfillmentAdapter($httpClient);
$webhookReceiver = new WebhookReceiverModule($coreModel, $gateAdapter, $telemetry, $webhookSecret);

LocalServiceRouter::registerAll($kernel, array(
	'core_model' => $coreModel,
	'syncpay_engine' => $syncpayEngine,
	'ticket_signer' => $ticketSigner,
	'checkin_module' => $checkInModule,
	'webhook_receiver' => $webhookReceiver,
	'telemetry' => $telemetry,
	'internal_secret' => $internalSecret,
	'webhook_secret' => $webhookSecret,
));

$paymentAdapter = new SyncPayLocalAdapter($httpClient);
$holdModule = new InventoryHoldModule($coreModel, $paymentAdapter, 10, $orderAccessSecret, array(
	'base_url' => 'http://127.0.0.1',
));

// Helper to verify zero plaintext TS1.<id>.<hmac> leakage in ALL DB tables
$assertZeroPlaintextTokens = function (array $tokens, string $label) use ($mysqli): void {
	$checks = array(
		'gate_tickets' => 'SELECT * FROM gate_tickets',
		'gate_outbox_messages' => 'SELECT * FROM gate_outbox_messages',
		'gate_scan_audits' => 'SELECT * FROM gate_scan_audits',
		'eai_wire_logs' => 'SELECT * FROM eai_wire_logs',
	);
	$leaks = array();
	foreach ($checks as $table => $sql)
	{
		$res = $mysqli->query($sql);
		if ($res)
		{
			while ($row = $res->fetch_assoc())
			{
				foreach ($row as $col => $val)
				{
					if ( ! is_string($val))
					{
						continue;
					}
					foreach ($tokens as $tok)
					{
						if ($tok !== '' && strpos($val, $tok) !== false)
						{
							$leaks[] = $table . '.' . $col;
						}
					}
					if (preg_match('/TS1\.[a-f0-9]{32}\.[a-f0-9]{64}/i', $val) === 1)
					{
						$leaks[] = $table . '.' . $col . '(regex)';
					}
				}
			}
			$res->free();
		}
	}
	ts_assert_eq(0, count($leaks), $label . (count($leaks) ? ' [LEAKED: ' . implode(', ', array_unique($leaks)) . ']' : ''));
};

// =====================================================================
// 1. Happy Path: hold(qty=2) -> confirmCharge(PAID) -> webhook -> Gate /issue
// =====================================================================
$tierBefore = $coreModel->getTierById(1);
$corrId = 'corr-e2e-happy-001';
$holdRes = $holdModule->createHoldOrder(1, 1, 2, array(
	'name' => 'Rina Maharani',
	'email' => 'rina@campus.ac.id',
	'phone' => '081234567890',
	'channel' => 'QRIS',
), $corrId);
ts_assert($holdRes['ok'] === true, 'Happy path: createHoldOrder(qty=2) succeeds');
$orderCode = (string) $holdRes['order']['order_code'];
$chargeId = (string) $holdRes['charge']['charge_id'];

$confirmRes = $syncpayEngine->confirmCharge($chargeId, 'PAID', $corrId);
ts_assert($confirmRes['ok'] === true, 'Happy path: confirmCharge(PAID) succeeds');
ts_assert_eq(200, (int) ($confirmRes['webhook']['http_status'] ?? 0), 'Happy path: SyncPay webhook returns HTTP 200');

$orderAfter = $coreModel->getOrderByCode($orderCode);
ts_assert_eq('PAID', $orderAfter['status'] ?? '', 'Happy path: core_orders.status is PAID');
ts_assert_eq(2, (int) ($orderAfter['issued_ticket_count'] ?? 0), 'Happy path: issued_ticket_count is 2');

$tierAfter = $coreModel->getTierById(1);
ts_assert_eq((int) $tierBefore['held_quota'], (int) $tierAfter['held_quota'], 'Happy path: held_quota returned to baseline');
ts_assert_eq((int) $tierBefore['sold_quota'] + 2, (int) $tierAfter['sold_quota'], 'Happy path: sold_quota incremented by 2');

$issuedTickets = $gateModel->getTicketsByOrderCode($orderCode);
ts_assert_eq(2, count($issuedTickets), 'Happy path: 2 gate_tickets rows issued');

$outboxRows = $gateModel->getOutboxMessagesByOrderCode($orderCode);
ts_assert_eq(1, count($outboxRows), 'Happy path: IN_APP_MAILBOX row created');
ts_assert_eq('IN_APP_MAILBOX', $outboxRows[0]['channel'] ?? '', 'Happy path: outbox channel is IN_APP_MAILBOX');
ts_assert_eq('SENT', $outboxRows[0]['status'] ?? '', 'Happy path: IN_APP_MAILBOX marked SENT synchronously');

// Fetch signed tokens via internal Gate route (same path Orders::show uses)
$ticketsApiResp = $httpClient->request(
	'CORE',
	'GATE',
	'GET',
	'/gate/api/v1/orders/' . rawurlencode($orderCode) . '/tickets',
	array(),
	array('correlation_id' => $corrId)
);
ts_assert_eq(200, (int) $ticketsApiResp['status'], 'Internal GET /gate/api/v1/orders/{code}/tickets returns 200');
$signedList = $ticketsApiResp['json']['tickets'] ?? array();
ts_assert_eq(2, count($signedList), 'Signed tickets endpoint returns 2 tickets');
$token1 = (string) ($signedList[0]['qr_token'] ?? '');
$token2 = (string) ($signedList[1]['qr_token'] ?? '');
ts_assert(preg_match('/^TS1\.[a-f0-9]{32}\.[a-f0-9]{64}$/', $token1) === 1, 'Ticket #1 signed qr_token is valid TS1 format');
ts_assert(preg_match('/^TS1\.[a-f0-9]{32}\.[a-f0-9]{64}$/', $token2) === 1, 'Ticket #2 signed qr_token is valid TS1 format');

// Telemetry links all hops under one correlation_id
$trace = $telemetry->getOrderTrace($corrId);
$sawCoreToSyncpay = false;
$sawSyncpayToCoreWebhook = false;
$sawCoreToGateIssue = false;
foreach ($trace as $hop)
{
	if ($hop['source_service'] === 'CORE' && $hop['target_service'] === 'SYNCPAY' && $hop['protocol'] === 'REST')
	{
		$sawCoreToSyncpay = true;
	}
	if ($hop['source_service'] === 'SYNCPAY' && $hop['target_service'] === 'CORE' && $hop['protocol'] === 'WEBHOOK' && (int) $hop['http_status'] === 200)
	{
		$sawSyncpayToCoreWebhook = true;
	}
	if ($hop['source_service'] === 'CORE' && $hop['target_service'] === 'GATE' && strpos($hop['endpoint'], '/gate/api/v1/issue') === 0 && (int) $hop['http_status'] === 201)
	{
		$sawCoreToGateIssue = true;
	}
}
ts_assert($sawCoreToSyncpay && $sawSyncpayToCoreWebhook && $sawCoreToGateIssue, 'eai_wire_logs links CORE->SYNCPAY, SYNCPAY->CORE webhook, and CORE->GATE issue under one correlation_id');

// =====================================================================
// 2. Duplicate webhook resend returns 200 duplicate_ignored & keeps ticket count at 2
// =====================================================================
$paidChargeRow = $syncpayModel->getChargeById($chargeId);
$dupDelivery = $syncpayEngine->dispatchWebhook($paidChargeRow, 'PAYMENT_PAID', false, 2);
ts_assert_eq(200, (int) $dupDelivery['http_status'], 'Duplicate webhook returns HTTP 200');
ts_assert_eq('duplicate_ignored', $dupDelivery['response_json']['status'] ?? '', 'Duplicate webhook returns status=duplicate_ignored');
ts_assert_eq(2, count($gateModel->getTicketsByOrderCode($orderCode)), 'Duplicate webhook keeps ticket count at 2');

// =====================================================================
// 3. Forged webhook signature returns 401 and does NOT mutate core_orders
// =====================================================================
$forgedHold = $holdModule->createHoldOrder(1, 1, 1, array(
	'name' => 'Budi Santoso',
	'email' => 'budi@campus.ac.id',
	'channel' => 'QRIS',
), 'corr-e2e-forged-001');
$forgedOrderCode = (string) $forgedHold['order']['order_code'];
$forgedChargeId = (string) $forgedHold['charge']['charge_id'];
$forgedCharge = $syncpayModel->getChargeById($forgedChargeId);
$tamperDelivery = $syncpayEngine->dispatchWebhook($forgedCharge, 'PAYMENT_PAID', true, 1);
ts_assert_eq(401, (int) $tamperDelivery['http_status'], 'Forged webhook signature returns HTTP 401');
ts_assert_eq('HELD', $coreModel->getOrderByCode($forgedOrderCode)['status'] ?? '', 'Forged webhook does NOT mutate core_orders');
ts_assert_eq(0, count($gateModel->getTicketsByOrderCode($forgedOrderCode)), 'Forged webhook issues 0 tickets');

// =====================================================================
// 4. Resume path: Gate /issue 503 -> PAID_PENDING_FULFILLMENT -> resend webhook -> PAID
// =====================================================================
class FailingFulfillmentSeam implements TicketFulfillmentSeam
{
	public function issueTickets(array $orderPayload, string $corrId): array
	{
		return array(
			'ok' => false,
			'http_status' => 503,
			'issued_count' => 0,
			'tickets' => array(),
			'error' => 'gate_temporarily_unavailable',
		);
	}
}

$tierPreResume = $coreModel->getTierById(2);
$resumeHold = $holdModule->createHoldOrder(1, 2, 2, array(
	'name' => 'Dina Kusuma',
	'email' => 'dina@campus.ac.id',
	'phone' => '081299988877',
	'channel' => 'QRIS',
), 'corr-e2e-resume-001');
$resumeOrderCode = (string) $resumeHold['order']['order_code'];
$resumeChargeId = (string) $resumeHold['charge']['charge_id'];
$resumeIdempKey = 'pay_paid_' . $resumeChargeId;
$resumePayload = (string) json_encode(array(
	'event_type' => 'PAYMENT_PAID',
	'idempotency_key' => $resumeIdempKey,
	'charge_id' => $resumeChargeId,
	'external_order_code' => $resumeOrderCode,
	'correlation_id' => 'corr-e2e-resume-001',
	'amount_idr' => (int) $resumeHold['order']['total_amount_idr'],
	'channel' => 'QRIS',
	'paid_at' => date('Y-m-d H:i:s'),
), JSON_UNESCAPED_SLASHES);
$resumeSig = HmacSigner::signRequest('POST', '/api/webhooks/syncpay', $resumePayload, $webhookSecret);
$resumeHeaders = array(
	'X-Service-Timestamp' => (string) $resumeSig['timestamp'],
	'X-Service-Signature' => $resumeSig['signature'],
	'X-Idempotency-Key' => $resumeIdempKey,
	'X-Correlation-ID' => 'corr-e2e-resume-001',
);

$failingReceiver = new WebhookReceiverModule($coreModel, new FailingFulfillmentSeam(), $telemetry, $webhookSecret);
$failResp = $failingReceiver->handleSyncPayWebhook($resumePayload, $resumeHeaders);
ts_assert_eq(503, (int) $failResp['http_status'], 'Resume step 1: failing Gate returns 503');
$resumeMidOrder = $coreModel->getOrderByCode($resumeOrderCode);
ts_assert_eq('PAID_PENDING_FULFILLMENT', $resumeMidOrder['status'] ?? '', 'Resume step 1: order enters PAID_PENDING_FULFILLMENT');
$tierMidResume = $coreModel->getTierById(2);
ts_assert_eq((int) $tierPreResume['sold_quota'] + 2, (int) $tierMidResume['sold_quota'], 'Resume step 1: sold_quota incremented once');
ts_assert_eq(null, $coreModel->getProcessedWebhookByKey($resumeIdempKey), 'Resume step 1: core_processed_webhooks stays empty for retry');

// Retry with real Gate adapter
$resumeOkResp = $webhookReceiver->handleSyncPayWebhook($resumePayload, $resumeHeaders);
ts_assert_eq(200, (int) $resumeOkResp['http_status'], 'Resume step 2: resend with healthy Gate returns 200');
$resumeFinalOrder = $coreModel->getOrderByCode($resumeOrderCode);
ts_assert_eq('PAID', $resumeFinalOrder['status'] ?? '', 'Resume step 2: order completes to PAID');
ts_assert_eq(2, (int) $resumeFinalOrder['issued_ticket_count'], 'Resume step 2: issued_ticket_count is 2');
$tierPostResume = $coreModel->getTierById(2);
ts_assert_eq((int) $tierPreResume['sold_quota'] + 2, (int) $tierPostResume['sold_quota'], 'Resume step 2: sold_quota NOT double-incremented');
ts_assert_eq(2, count($gateModel->getTicketsByOrderCode($resumeOrderCode)), 'Resume step 2: exactly 2 tickets issued');
ts_assert($coreModel->getProcessedWebhookByKey($resumeIdempKey) !== null, 'Resume step 2: core_processed_webhooks recorded after fulfillment');

// =====================================================================
// 5. Late PAYMENT_PAID on EXPIRED/CANCELLED order (0 stock vs available stock)
// =====================================================================
// Set tier 6 to total_quota = 1
$mysqli->query('UPDATE core_ticket_tiers SET total_quota = 1, held_quota = 0, sold_quota = 0 WHERE id = 6');
$lateHold = $holdModule->createHoldOrder(2, 6, 1, array(
	'name' => 'Late Buyer',
	'email' => 'late@campus.ac.id',
	'channel' => 'QRIS',
), 'corr-e2e-late-001');
$lateOrderCode = (string) $lateHold['order']['order_code'];
$lateChargeId = (string) $lateHold['charge']['charge_id'];
// Expire the hold
$mysqli->query("UPDATE core_orders SET hold_expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE order_code = '" . $mysqli->real_escape_string($lateOrderCode) . "'");
$holdModule->reclaimExpiredForTier(6);
ts_assert_eq('EXPIRED', $coreModel->getOrderByCode($lateOrderCode)['status'] ?? '', 'Late test: order expired');
// Another buyer takes the last seat
$winnerHold = $holdModule->createHoldOrder(2, 6, 1, array(
	'name' => 'Winner Buyer',
	'email' => 'winner@campus.ac.id',
	'channel' => 'QRIS',
), 'corr-e2e-late-winner');
ts_assert($winnerHold['ok'] === true, 'Late test: winner acquires the only remaining seat');

$lateKey = 'pay_paid_' . $lateChargeId;
$lateBody = (string) json_encode(array(
	'event_type' => 'PAYMENT_PAID',
	'idempotency_key' => $lateKey,
	'charge_id' => $lateChargeId,
	'external_order_code' => $lateOrderCode,
	'correlation_id' => 'corr-e2e-late-001',
	'amount_idr' => (int) $lateHold['order']['total_amount_idr'],
	'channel' => 'QRIS',
	'paid_at' => date('Y-m-d H:i:s'),
), JSON_UNESCAPED_SLASHES);
$lateSig = HmacSigner::signRequest('POST', '/api/webhooks/syncpay', $lateBody, $webhookSecret);
$lateResp = $webhookReceiver->handleSyncPayWebhook($lateBody, array(
	'X-Service-Timestamp' => (string) $lateSig['timestamp'],
	'X-Service-Signature' => $lateSig['signature'],
	'X-Idempotency-Key' => $lateKey,
	'X-Correlation-ID' => 'corr-e2e-late-001',
));
ts_assert_eq(200, (int) $lateResp['http_status'], 'Late PAYMENT_PAID with 0 stock returns 200 (no retry storm)');
ts_assert_eq('PAID_LATE_CONFLICT', $coreModel->getOrderByCode($lateOrderCode)['status'] ?? '', 'Late PAYMENT_PAID with 0 stock sets PAID_LATE_CONFLICT');
$tier6Now = $coreModel->getTierById(6);
ts_assert((int) $tier6Now['held_quota'] + (int) $tier6Now['sold_quota'] <= (int) $tier6Now['total_quota'], 'Late conflict never overbooks tier');
ts_assert_eq(0, count($gateModel->getTicketsByOrderCode($lateOrderCode)), 'Late conflict issues 0 tickets');

// Late PAYMENT_PAID when stock IS available re-allocates and issues tickets
$mysqli->query('UPDATE core_ticket_tiers SET total_quota = 5, held_quota = 0, sold_quota = 0 WHERE id = 5');
$lateOkHold = $holdModule->createHoldOrder(2, 5, 1, array(
	'name' => 'Lucky Late Buyer',
	'email' => 'luckylate@campus.ac.id',
	'channel' => 'QRIS',
), 'corr-e2e-late-ok');
$lateOkCode = (string) $lateOkHold['order']['order_code'];
$lateOkChargeId = (string) $lateOkHold['charge']['charge_id'];
$mysqli->query("UPDATE core_orders SET hold_expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE order_code = '" . $mysqli->real_escape_string($lateOkCode) . "'");
$holdModule->reclaimExpiredForTier(5);
$lateOkKey = 'pay_paid_' . $lateOkChargeId;
$lateOkBody = (string) json_encode(array(
	'event_type' => 'PAYMENT_PAID',
	'idempotency_key' => $lateOkKey,
	'charge_id' => $lateOkChargeId,
	'external_order_code' => $lateOkCode,
	'correlation_id' => 'corr-e2e-late-ok',
	'amount_idr' => (int) $lateOkHold['order']['total_amount_idr'],
	'channel' => 'QRIS',
	'paid_at' => date('Y-m-d H:i:s'),
), JSON_UNESCAPED_SLASHES);
$lateOkSig = HmacSigner::signRequest('POST', '/api/webhooks/syncpay', $lateOkBody, $webhookSecret);
$lateOkResp = $webhookReceiver->handleSyncPayWebhook($lateOkBody, array(
	'X-Service-Timestamp' => (string) $lateOkSig['timestamp'],
	'X-Service-Signature' => $lateOkSig['signature'],
	'X-Idempotency-Key' => $lateOkKey,
	'X-Correlation-ID' => 'corr-e2e-late-ok',
));
ts_assert_eq(200, (int) $lateOkResp['http_status'], 'Late PAYMENT_PAID with sufficient stock returns 200');
ts_assert_eq('PAID', $coreModel->getOrderByCode($lateOkCode)['status'] ?? '', 'Late PAYMENT_PAID with stock available fulfills to PAID');
ts_assert_eq(1, (int) ($coreModel->getTierById(5)['sold_quota'] ?? 0), 'Late PAYMENT_PAID re-allocates sold_quota=1');
ts_assert_eq(1, count($gateModel->getTicketsByOrderCode($lateOkCode)), 'Late PAYMENT_PAID with stock issues 1 ticket');

// =====================================================================
// 6. PAYMENT_FAILED flips HELD -> CANCELLED and restores held_quota
// =====================================================================
$tier3Before = $coreModel->getTierById(3);
$failHold = $holdModule->createHoldOrder(1, 3, 2, array(
	'name' => 'Failed Buyer',
	'email' => 'fail@campus.ac.id',
	'channel' => 'VA_BCA',
), 'corr-e2e-failed-001');
$failCode = (string) $failHold['order']['order_code'];
$failChargeId = (string) $failHold['charge']['charge_id'];
$failConfirm = $syncpayEngine->confirmCharge($failChargeId, 'FAILED', 'corr-e2e-failed-001');
ts_assert($failConfirm['ok'] === true && (int) ($failConfirm['webhook']['http_status'] ?? 0) === 200, 'PAYMENT_FAILED webhook returns 200');
ts_assert_eq('CANCELLED', $coreModel->getOrderByCode($failCode)['status'] ?? '', 'PAYMENT_FAILED flips HELD -> CANCELLED');
ts_assert_eq((int) $tier3Before['held_quota'], (int) ($coreModel->getTierById(3)['held_quota'] ?? -1), 'PAYMENT_FAILED restores held_quota');

// =====================================================================
// 7. Atomic Gate Check-In verdicts (VALID, DUPLICATE, WRONG_EVENT, INVALID_SIGNATURE, NOT_FOUND, VOIDED)
// =====================================================================
$scan1 = $checkInModule->checkIn($token1, 'soundwave-campus-fest-2027', 2, 'corr-scan-001');
ts_assert($scan1['ok'] === true && $scan1['verdict'] === 'VALID', 'Check-in ticket #1 succeeds with VALID');
$firstCheckedInAt = (string) ($scan1['ticket']['checked_in_at'] ?? '');
ts_assert($firstCheckedInAt !== '', 'VALID check-in records checked_in_at');
ts_assert_eq('ISSUED', $gateModel->getTicketByPublicId($signedList[1]['ticket_public_id'])['status'] ?? '', 'Check-in ticket #1 leaves ticket #2 ISSUED');

// Repeat scan of ticket #1 -> DUPLICATE with first checked_in_at
$scan1Dup = $checkInModule->checkIn($token1, 'soundwave-campus-fest-2027', 2, 'corr-scan-002');
ts_assert($scan1Dup['ok'] === false && $scan1Dup['verdict'] === 'DUPLICATE', 'Repeat scan of ticket #1 returns DUPLICATE');
ts_assert_eq($firstCheckedInAt, (string) ($scan1Dup['ticket']['checked_in_at'] ?? ''), 'DUPLICATE includes original checked_in_at');

// Wrong event scan of ticket #2
$scanWrongEvent = $checkInModule->checkIn($token2, 'tech-integration-summit-2027', 2, 'corr-scan-003');
ts_assert($scanWrongEvent['ok'] === false && $scanWrongEvent['verdict'] === 'WRONG_EVENT', 'Wrong event scan returns WRONG_EVENT');
ts_assert_eq('ISSUED', $gateModel->getTicketByPublicId($signedList[1]['ticket_public_id'])['status'] ?? '', 'WRONG_EVENT leaves ticket #2 ISSUED');

// Void ticket #2 then scan -> VOIDED
$voidRes = $checkInModule->voidTicket($signedList[1]['ticket_public_id'], 1, 'corr-void-001');
ts_assert($voidRes['ok'] === true && $voidRes['ticket']['status'] === 'VOIDED', 'voidTicket() transitions ISSUED ticket to VOIDED');
$scanVoided = $checkInModule->checkIn($token2, 'soundwave-campus-fest-2027', 2, 'corr-scan-004');
ts_assert($scanVoided['ok'] === false && $scanVoided['verdict'] === 'VOIDED', 'Scanning voided ticket returns VOIDED');

// Tampered signature scan -> INVALID_SIGNATURE
$tamperedTok = substr($token1, 0, -1) . ($token1[strlen($token1) - 1] === '0' ? '1' : '0');
$scanInvalid = $checkInModule->checkIn($tamperedTok, 'soundwave-campus-fest-2027', 2, 'corr-scan-005');
ts_assert($scanInvalid['ok'] === false && $scanInvalid['verdict'] === 'INVALID_SIGNATURE', 'Tampered token scan returns INVALID_SIGNATURE');

// Authentic signature for non-existent ticket -> NOT_FOUND
$ghostId = TicketSignerModule::generatePublicId();
$ghostToken = $ticketSigner->signTicket($ghostId);
$scanNotFound = $checkInModule->checkIn($ghostToken, 'soundwave-campus-fest-2027', 2, 'corr-scan-006');
ts_assert($scanNotFound['ok'] === false && $scanNotFound['verdict'] === 'NOT_FOUND', 'Validly signed unknown ticket returns NOT_FOUND');

// =====================================================================
// 8. Zero plaintext QR token assertion across ALL tables
// =====================================================================
$assertZeroPlaintextTokens(array($token1, $token2, $tamperedTok, $ghostToken), 'Zero plaintext TS1 tokens exist in gate_tickets, gate_outbox_messages, gate_scan_audits, or eai_wire_logs');

// =====================================================================
// 9. Outbox atomic leasing & exponential backoff test
// =====================================================================
class CountingAdapter implements NotificationChannelSeam
{
	/** @var int */
	public $calls = 0;
	/** @var bool */
	public $shouldFail = false;

	public function getChannel(): string
	{
		return 'WA_WEBHOOK';
	}

	public function send(array $outboxRow, array $context = array()): array
	{
		$this->calls++;
		if ($this->shouldFail)
		{
			return array('ok' => false, 'http_status' => 502, 'error' => 'upstream_timeout');
		}
		return array('ok' => true, 'http_status' => 200, 'error' => null);
	}
}

$countingAdapter = new CountingAdapter();
$dispatcher = new OutboxDispatcherModule($gateModel, $telemetry, array(
	'WA_WEBHOOK' => $countingAdapter,
));

$waOrderCode = 'ORD-20270120-LEASE001';
$gateModel->insertOutboxMessage(array(
	'order_code' => $waOrderCode,
	'channel' => 'WA_WEBHOOK',
	'correlation_id' => 'corr-outbox-lease',
	'recipient' => '081200001111',
	'subject' => 'Tiket Anda Terbit',
	'payload_json' => json_encode(array('order_code' => $waOrderCode, 'qty' => 1)),
	'status' => 'PENDING',
	'attempts' => 0,
	'max_attempts' => 3,
	'next_retry_at' => date('Y-m-d H:i:s', time() - 5),
	'sent_at' => null,
));

$leaseRows = $gateModel->getOutboxMessagesByOrderCode($waOrderCode);
$leaseId = (int) $leaseRows[0]['id'];
$claimToken = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
$claimed = $gateModel->claimOutboxMessage($leaseId, $claimToken, date('Y-m-d H:i:s'), date('Y-m-d H:i:s', time() + 30));
ts_assert($claimed === true, 'Outbox atomic lease succeeds for first worker');

// Second concurrent dispatchPending(1) skips the leased row (zero duplicate send!)
$skipResult = $dispatcher->dispatchPending(1);
ts_assert_eq(0, (int) $skipResult['processed'], 'Concurrent dispatchPending(1) skips currently leased row');
ts_assert_eq(0, $countingAdapter->calls, 'Zero duplicate sends while row is leased');

// Release lease by backdating locked_until so backoff test can run
$mysqli->query("UPDATE gate_outbox_messages SET locked_until = DATE_SUB(NOW(), INTERVAL 10 SECOND), claim_token = NULL WHERE id = {$leaseId}");

// Fail attempt 1 -> RETRYING (+10s)
$countingAdapter->shouldFail = true;
$r1 = $dispatcher->dispatchPending(1);
ts_assert_eq(1, (int) $r1['failed'], 'Outbox attempt 1 failure recorded');
$row1 = $gateModel->getOutboxMessageById($leaseId);
ts_assert_eq('RETRYING', $row1['status'] ?? '', 'Attempt 1 sets status=RETRYING');
ts_assert_eq(1, (int) ($row1['attempts'] ?? 0), 'Attempt 1 increments attempts=1');
ts_assert(strtotime((string) $row1['next_retry_at']) >= time() + 5, 'Attempt 1 schedules ~10s retry backoff');

// Force due, fail attempt 2 -> RETRYING (+30s)
$mysqli->query("UPDATE gate_outbox_messages SET next_retry_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE id = {$leaseId}");
$dispatcher->dispatchPending(1);
$row2 = $gateModel->getOutboxMessageById($leaseId);
ts_assert_eq('RETRYING', $row2['status'] ?? '', 'Attempt 2 sets status=RETRYING');
ts_assert_eq(2, (int) ($row2['attempts'] ?? 0), 'Attempt 2 increments attempts=2');
ts_assert(strtotime((string) $row2['next_retry_at']) >= time() + 20, 'Attempt 2 schedules ~30s retry backoff');

// Force due, fail attempt 3 -> FAILED (max_attempts=3)
$mysqli->query("UPDATE gate_outbox_messages SET next_retry_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE id = {$leaseId}");
$dispatcher->dispatchPending(1);
$row3 = $gateModel->getOutboxMessageById($leaseId);
ts_assert_eq('FAILED', $row3['status'] ?? '', 'Attempt 3 reaches max_attempts and sets status=FAILED');
ts_assert_eq(3, (int) ($row3['attempts'] ?? 0), 'Attempt 3 increments attempts=3');

// =====================================================================
// 9b. ISO 8601 paid_at normalization under STRICT_ALL_TABLES
// =====================================================================
$isoHold = $holdModule->createHoldOrder(1, 1, 1, array(
	'name' => 'ISO PaidAt Buyer',
	'email' => 'isopaid@campus.ac.id',
	'channel' => 'QRIS',
), 'corr-e2e-iso-paidat');
$isoOrderCode = (string) $isoHold['order']['order_code'];
$isoChargeId = (string) $isoHold['charge']['charge_id'];
$isoIdempKey = 'pay_paid_' . $isoChargeId;
$isoBody = (string) json_encode(array(
	'event_type' => 'PAYMENT_PAID',
	'idempotency_key' => $isoIdempKey,
	'charge_id' => $isoChargeId,
	'external_order_code' => $isoOrderCode,
	'correlation_id' => 'corr-e2e-iso-paidat',
	'amount_idr' => (int) $isoHold['order']['total_amount_idr'],
	'channel' => 'QRIS',
	'paid_at' => '2026-12-25T15:10:05+07:00',
), JSON_UNESCAPED_SLASHES);
$isoSig = HmacSigner::signRequest('POST', '/api/webhooks/syncpay', $isoBody, $webhookSecret);
$isoResp = $webhookReceiver->handleSyncPayWebhook($isoBody, array(
	'X-Service-Timestamp' => (string) $isoSig['timestamp'],
	'X-Service-Signature' => $isoSig['signature'],
	'X-Idempotency-Key' => $isoIdempKey,
	'X-Correlation-ID' => 'corr-e2e-iso-paidat',
));
ts_assert_eq(200, (int) $isoResp['http_status'], 'ISO 8601 paid_at webhook succeeds with 200 under STRICT_ALL_TABLES');
$isoOrder = $coreModel->getOrderByCode($isoOrderCode);
ts_assert_eq('PAID', $isoOrder['status'] ?? '', 'ISO 8601 paid_at order transitions to PAID');
ts_assert_eq('2026-12-25 15:10:05', $isoOrder['paid_at'] ?? '', 'ISO 8601 paid_at normalizes to MySQL DATETIME 2026-12-25 15:10:05');

// Reconcile hook also normalizes ISO 8601 paid_at
$isoRecHold = $holdModule->createHoldOrder(1, 1, 1, array(
	'name' => 'ISO Reconcile Buyer',
	'email' => 'isorec@campus.ac.id',
	'channel' => 'QRIS',
), 'corr-e2e-iso-rec');
$isoRecOrder = $coreModel->getOrderByCode((string) $isoRecHold['order']['order_code']);
$isoRecRes = $webhookReceiver->applyReconciledPaidCharge($isoRecOrder, array(
	'charge_id' => (string) $isoRecHold['charge']['charge_id'],
	'paid_at' => '2026-12-25T16:20:30+07:00',
), 'corr-e2e-iso-rec');
ts_assert($isoRecRes['ok'] === true && $isoRecRes['http_status'] === 200, 'applyReconciledPaidCharge normalizes ISO 8601 paid_at under STRICT_ALL_TABLES');
ts_assert_eq('2026-12-25 16:20:30', $coreModel->getOrderByCode((string) $isoRecOrder['order_code'])['paid_at'] ?? '', 'Reconciled ISO 8601 paid_at stores 2026-12-25 16:20:30');

// Mandatory delivery_channel validation, phone normalization, and selective outbox queuing
$waMissingPhone = $holdModule->createHoldOrder(1, 1, 1, array(
	'name' => 'WA Tanpa Nomor',
	'email' => 'wanophone@campus.ac.id',
	'phone' => '',
	'delivery_channel' => 'WHATSAPP',
	'channel' => 'QRIS',
), 'corr-del-wa-fail');
ts_assert($waMissingPhone['ok'] === false && (int) $waMissingPhone['http_status'] === 422 && $waMissingPhone['error'] === 'invalid_buyer_phone', 'WHATSAPP delivery without phone is rejected with 422 invalid_buyer_phone');

$waValidOrder = $holdModule->createHoldOrder(1, 1, 1, array(
	'name' => 'WA Buyer Valid',
	'email' => 'wavalid@campus.ac.id',
	'phone' => '0812-3456-7890',
	'delivery_channel' => 'WHATSAPP',
	'channel' => 'QRIS',
), 'corr-del-wa-ok');
ts_assert($waValidOrder['ok'] === true && ($waValidOrder['order']['delivery_channel'] ?? '') === 'WHATSAPP', 'WHATSAPP delivery order persists delivery_channel=WHATSAPP');
ts_assert_eq('6281234567890', WhatsAppWebhookAdapter::normalizePhone('0812-3456-7890'), 'WhatsAppWebhookAdapter normalizes 0812-3456-7890 to 6281234567890');
ts_assert_eq('6281234567890', WhatsAppWebhookAdapter::normalizePhone('+62 812 3456 7890'), 'WhatsAppWebhookAdapter normalizes +62 812 3456 7890 to 6281234567890');

$selectiveSigner = new TicketSignerModule($gateModel, $qrSecret, array('smtp_enabled' => true, 'wa_enabled' => true));
$selectiveSigner->issueTicketsForOrder(array(
	'order_code' => 'ORD-SEL-EMAIL-01',
	'qty' => 1,
	'event_ref' => 'soundwave-campus-fest-2027',
	'event_title_snapshot' => 'Soundwave',
	'tier_name_snapshot' => 'Regular',
	'holder_name' => 'Email Only',
	'holder_email' => 'emailonly@campus.ac.id',
	'holder_phone' => '081299990000',
	'delivery_channel' => 'EMAIL',
), 'corr-sel-email');
$emailChRows = array();
$resSelEm = $mysqli->query("SELECT channel FROM gate_outbox_messages WHERE order_code = 'ORD-SEL-EMAIL-01' ORDER BY channel ASC");
while ($r = $resSelEm->fetch_assoc()) { $emailChRows[] = $r['channel']; }
$resSelEm->free();
ts_assert_eq(array('IN_APP_MAILBOX', 'SMTP_EMAIL'), $emailChRows, 'delivery_channel=EMAIL queues IN_APP_MAILBOX + SMTP_EMAIL only');

$selectiveSigner->issueTicketsForOrder(array(
	'order_code' => 'ORD-SEL-WA-01',
	'qty' => 1,
	'event_ref' => 'soundwave-campus-fest-2027',
	'event_title_snapshot' => 'Soundwave',
	'tier_name_snapshot' => 'Regular',
	'holder_name' => 'WA Only',
	'holder_email' => 'waonly@campus.ac.id',
	'holder_phone' => '081299990001',
	'delivery_channel' => 'WHATSAPP',
), 'corr-sel-wa');
$waChRows = array();
$resSelWa = $mysqli->query("SELECT channel FROM gate_outbox_messages WHERE order_code = 'ORD-SEL-WA-01' ORDER BY channel ASC");
while ($r = $resSelWa->fetch_assoc()) { $waChRows[] = $r['channel']; }
$resSelWa->free();
ts_assert_eq(array('IN_APP_MAILBOX', 'WA_WEBHOOK'), $waChRows, 'delivery_channel=WHATSAPP queues IN_APP_MAILBOX + WA_WEBHOOK only');

// =====================================================================
// 10. Real CI3 HTTP smoke test for /api/webhooks/syncpay, /api/internal/*, /gate/api/v1/*, /gate/scanner
// =====================================================================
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

$port = 18680 + (getmypid() % 200);
$routerScript = sys_get_temp_dir() . '/tiketsync_t5_router_' . getmypid() . '.php';
$errLog = sys_get_temp_dir() . '/tiketsync_t5_err_' . getmypid() . '.log';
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
	'INTERNAL_TRANSPORT' => 'auto',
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
ts_assert($serverUp, 'HTTP test server booted for Task 5 endpoints');

if ($serverUp)
{
	$httpReq = function (string $method, string $path, array $headers = array(), string $rawBody = '') use ($port): array {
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
		if ($rawBody !== '' || in_array($method, array('POST', 'PUT', 'PATCH'), true))
		{
			curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
		}
		$raw = curl_exec($ch);
		$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$hdrSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
		curl_close($ch);
		$respBody = substr((string) $raw, $hdrSize);
		return array(
			'status' => $status,
			'headers' => substr((string) $raw, 0, $hdrSize),
			'body' => $respBody,
			'json' => json_decode($respBody, true),
		);
	};

	// Unsigned internal routes return 401
	ts_assert_eq(401, $httpReq('GET', '/api/internal/events')['status'], 'HTTP: Unsigned GET /api/internal/events returns 401');
	ts_assert_eq(401, $httpReq('GET', '/api/internal/summary')['status'], 'HTTP: Unsigned GET /api/internal/summary returns 401');
	ts_assert_eq(401, $httpReq('GET', '/gate/api/v1/summary')['status'], 'HTTP: Unsigned GET /gate/api/v1/summary returns 401');
	ts_assert_eq(401, $httpReq('POST', '/api/webhooks/syncpay', array('Content-Type' => 'application/json'), '{}')['status'], 'HTTP: Unsigned POST /api/webhooks/syncpay returns 401');

	// Signed GET /api/internal/events and /gate/api/v1/summary return 200 JSON
	$evSig = HmacSigner::signRequest('GET', '/api/internal/events', '', $internalSecret);
	$evResp = $httpReq('GET', '/api/internal/events', array(
		'X-Service-Timestamp' => (string) $evSig['timestamp'],
		'X-Service-Signature' => $evSig['signature'],
	));
	ts_assert_eq(200, $evResp['status'], 'HTTP: Signed GET /api/internal/events returns 200');
	ts_assert(is_array($evResp['json']['events'] ?? null) && count($evResp['json']['events']) >= 2, 'HTTP: /api/internal/events returns seeded events');

	$sumSig = HmacSigner::signRequest('GET', '/gate/api/v1/summary', '', $internalSecret);
	$sumResp = $httpReq('GET', '/gate/api/v1/summary', array(
		'X-Service-Timestamp' => (string) $sumSig['timestamp'],
		'X-Service-Signature' => $sumSig['signature'],
	));
	ts_assert_eq(200, $sumResp['status'], 'HTTP: Signed GET /gate/api/v1/summary returns 200');
	ts_assert((int) ($sumResp['json']['issued_tickets'] ?? 0) >= 5, 'HTTP: /gate/api/v1/summary reports issued ticket counts');

	// Role-guarded endpoints redirect/401 without session
	$scannerResp = $httpReq('GET', '/gate/scanner');
	ts_assert(in_array($scannerResp['status'], array(302, 307), true), 'HTTP: GET /gate/scanner requires staff login');

	// Missing CSRF on browser-authenticated POST /gate/api/v1/checkin returns 403
	$checkInNoCsrf = $httpReq('POST', '/gate/api/v1/checkin', array('Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'), 'qr_token=test');
	ts_assert_eq(403, $checkInNoCsrf['status'], 'HTTP: POST /gate/api/v1/checkin rejects missing CSRF with 403');

	// Fetch a CSRF token from public catalog page so POST /gate/api/v1/checkin and /gate/outbox/dispatch test auth guard (401, not CSRF 403)
	$catPage = $httpReq('GET', '/');
	$csrfToken = '';
	if (preg_match('/Set-Cookie:\s*tiketsync_csrf_cookie=([^;]+)/i', $catPage['headers'], $cm))
	{
		$csrfToken = urldecode($cm[1]);
	}
	$dispatchHeaders = array(
		'Accept' => 'application/json',
		'Content-Type' => 'application/x-www-form-urlencoded',
	);
	if ($csrfToken !== '')
	{
		$dispatchHeaders['Cookie'] = 'tiketsync_csrf_cookie=' . $csrfToken;
	}
	$dispatchBody = ($csrfToken !== '') ? ('tiketsync_csrf=' . rawurlencode($csrfToken)) : '';
	$checkInUnauth = $httpReq('POST', '/gate/api/v1/checkin', $dispatchHeaders, $dispatchBody);
	ts_assert_eq(401, $checkInUnauth['status'], 'HTTP: POST /gate/api/v1/checkin requires GATE/ADMIN session');
	$dispatchUnauth = $httpReq('POST', '/gate/outbox/dispatch', $dispatchHeaders, $dispatchBody);
	ts_assert_eq(401, $dispatchUnauth['status'], 'HTTP: POST /gate/outbox/dispatch requires ADMIN session');

	// Signed /gate/api/v1/orders/{code}/tickets returns SVG-ready QR tokens
	$tPath = '/gate/api/v1/orders/' . rawurlencode($orderCode) . '/tickets';
	$tSig = HmacSigner::signRequest('GET', $tPath, '', $internalSecret);
	$tResp = $httpReq('GET', $tPath, array(
		'X-Service-Timestamp' => (string) $tSig['timestamp'],
		'X-Service-Signature' => $tSig['signature'],
	));
	ts_assert_eq(200, $tResp['status'], 'HTTP: Signed GET /gate/api/v1/orders/{code}/tickets returns 200');
	ts_assert_eq(2, count($tResp['json']['tickets'] ?? array()), 'HTTP: Returned 2 signed tickets over HTTP');

	// GET /order/{code}?k=... renders inline SVG QR pass when PAID
	$happyOrderRow = $coreModel->getOrderByCode($orderCode);
	$accessK = HmacSigner::deriveOrderAccessToken($orderCode, $happyOrderRow['access_salt'], $orderAccessSecret);
	$passResp = $httpReq('GET', '/order/' . rawurlencode($orderCode) . '?k=' . rawurlencode($accessK));
	ts_assert_eq(200, $passResp['status'], 'HTTP: GET /order/{code}?k=... renders 200 for PAID order');
	ts_assert(strpos($passResp['body'], '<svg') !== false && strpos($passResp['body'], '<rect') !== false, 'HTTP: PAID order pass renders inline pure-SVG QR');

	// =====================================================================
	// 11. Fix round 1: Exact 1 eai_wire_logs hop on curl webhook, voidTicket, & 401 HMAC failures
	// =====================================================================
	$curlClient = new InternalHttpClient($telemetry, null, array(
		'base_url' => 'http://127.0.0.1:' . $port,
		'transport' => 'curl',
		'secret' => $internalSecret,
	));

	// 11a. Curl webhook (valid 200) logs exact 1 WEBHOOK hop
	$curlWhHold = $holdModule->createHoldOrder(1, 1, 1, array(
		'name' => 'Curl Telemetry Buyer',
		'email' => 'curltel@campus.ac.id',
		'channel' => 'QRIS',
	), 'corr-curl-wh-setup');
	$curlWhOrderCode = (string) $curlWhHold['order']['order_code'];
	$curlWhChargeId = (string) $curlWhHold['charge']['charge_id'];
	$curlWhCorr = 'corr-curl-wh-dedup-001';
	$curlWhIdemp = 'pay_paid_' . $curlWhChargeId;
	$curlWhPayload = array(
		'event_type' => 'PAYMENT_PAID',
		'idempotency_key' => $curlWhIdemp,
		'charge_id' => $curlWhChargeId,
		'external_order_code' => $curlWhOrderCode,
		'correlation_id' => $curlWhCorr,
		'amount_idr' => (int) $curlWhHold['order']['total_amount_idr'],
		'channel' => 'QRIS',
		'paid_at' => date('Y-m-d H:i:s'),
	);
	$curlWhResp = $curlClient->request('SYNCPAY', 'CORE', 'POST', '/api/webhooks/syncpay', $curlWhPayload, array(
		'secret' => $webhookSecret,
		'protocol' => 'WEBHOOK',
		'correlation_id' => $curlWhCorr,
		'idempotency_key' => $curlWhIdemp,
	));
	ts_assert_eq(200, (int) $curlWhResp['status'], 'Curl dedup: POST /api/webhooks/syncpay returns 200');
	$curlWhTrace = array_values(array_filter($telemetry->getOrderTrace($curlWhCorr), function (array $h): bool {
		return $h['protocol'] === 'WEBHOOK' && $h['endpoint'] === '/api/webhooks/syncpay';
	}));
	ts_assert_eq(1, count($curlWhTrace), 'Curl dedup: valid TCP curl webhook logs exact 1 WEBHOOK hop');

	// 11b. Curl voidTicket (200) logs exact 1 REST hop
	$curlWhTickets = $gateModel->getTicketsByOrderCode($curlWhOrderCode);
	$curlVoidTicketId = (string) ($curlWhTickets[0]['ticket_public_id'] ?? '');
	$curlVoidCorr = 'corr-curl-void-dedup-001';
	$curlVoidResp = $curlClient->request(
		'CORE',
		'GATE',
		'POST',
		'/gate/api/v1/tickets/' . $curlVoidTicketId . '/void',
		array('staff_id' => 1),
		array('correlation_id' => $curlVoidCorr)
	);
	ts_assert_eq(200, (int) $curlVoidResp['status'], 'Curl dedup: POST /gate/api/v1/tickets/{id}/void returns 200');
	$curlVoidTrace = $telemetry->getOrderTrace($curlVoidCorr);
	ts_assert_eq(1, count($curlVoidTrace), 'Curl dedup: TCP curl voidTicket logs exact 1 REST hop');

	// 11c. local_kernel voidTicket (200) logs exact 1 REST hop
	$localVoidHold = $holdModule->createHoldOrder(1, 1, 1, array(
		'name' => 'Local Void Buyer',
		'email' => 'localvoid@campus.ac.id',
		'channel' => 'QRIS',
	), 'corr-local-void-setup');
	$syncpayEngine->confirmCharge((string) $localVoidHold['charge']['charge_id'], 'PAID', 'corr-local-void-setup');
	$localVoidTickets = $gateModel->getTicketsByOrderCode((string) $localVoidHold['order']['order_code']);
	$localVoidCorr = 'corr-local-void-dedup-001';
	$localVoidResp = $httpClient->request(
		'CORE',
		'GATE',
		'POST',
		'/gate/api/v1/tickets/' . (string) $localVoidTickets[0]['ticket_public_id'] . '/void',
		array('staff_id' => 1),
		array('correlation_id' => $localVoidCorr)
	);
	ts_assert_eq(200, (int) $localVoidResp['status'], 'Local dedup: voidTicket via local_kernel returns 200');
	ts_assert_eq(1, count($telemetry->getOrderTrace($localVoidCorr)), 'Local dedup: local_kernel voidTicket logs exact 1 REST hop');

	// 11d. Curl 401 HMAC failures log exact 1 INVALID hop each
	$badSig = str_repeat('0', 64);
	$failChecks = array(
		array('label' => 'webhook', 'src' => 'SYNCPAY', 'tgt' => 'CORE', 'method' => 'POST', 'path' => '/api/webhooks/syncpay', 'body' => array('event_type' => 'PAYMENT_PAID'), 'corr' => 'corr-curl-401-wh', 'secret' => $webhookSecret, 'proto' => 'WEBHOOK'),
		array('label' => 'gate summary', 'src' => 'CORE', 'tgt' => 'GATE', 'method' => 'GET', 'path' => '/gate/api/v1/summary', 'body' => array(), 'corr' => 'corr-curl-401-gate', 'secret' => $internalSecret, 'proto' => 'REST'),
		array('label' => 'core summary', 'src' => 'GATE', 'tgt' => 'CORE', 'method' => 'GET', 'path' => '/api/internal/summary', 'body' => array(), 'corr' => 'corr-curl-401-core', 'secret' => $internalSecret, 'proto' => 'REST'),
	);
	foreach ($failChecks as $fc)
	{
		$r401 = $curlClient->request($fc['src'], $fc['tgt'], $fc['method'], $fc['path'], $fc['body'], array(
			'secret' => $fc['secret'],
			'signature' => $badSig,
			'correlation_id' => $fc['corr'],
			'protocol' => $fc['proto'],
		));
		ts_assert_eq(401, (int) $r401['status'], 'Curl 401 dedup (' . $fc['label'] . '): returns 401');
		$t401 = $telemetry->getOrderTrace($fc['corr']);
		ts_assert_eq(1, count($t401), 'Curl 401 dedup (' . $fc['label'] . '): logs exact 1 hop');
		ts_assert_eq('INVALID', $t401[0]['hmac_status'] ?? '', 'Curl 401 dedup (' . $fc['label'] . '): logs hmac_status=INVALID');
	}
}

// =====================================================================
// 12. Fix round 1: SmtpEmailAdapter uses base64 CTE & <=998-byte RFC 5321 lines
// =====================================================================
$smtpPort = 18880 + (getmypid() % 100);
$smtpCaptureFile = sys_get_temp_dir() . '/tiketsync_smtp_cap_' . getmypid() . '.eml';
$smtpServerScript = sys_get_temp_dir() . '/tiketsync_smtp_srv_' . getmypid() . '.php';
file_put_contents(
	$smtpServerScript,
	"<?php\n"
	. "\$srv = @stream_socket_server('tcp://127.0.0.1:{$smtpPort}', \$en, \$es);\n"
	. "if (!\$srv) { exit(1); }\n"
	. "for (\$connTry = 0; \$connTry < 2; \$connTry++) {\n"
	. "  \$cli = @stream_socket_accept(\$srv, 5);\n"
	. "  if (!\$cli) break;\n"
	. "  fwrite(\$cli, \"220 mock.local ESMTP\\r\\n\");\n"
	. "  \$inData = false; \$raw = ''; \$sawData = false;\n"
	. "  while (!feof(\$cli)) {\n"
	. "    \$line = fgets(\$cli, 65536);\n"
	. "    if (\$line === false) break;\n"
	. "    if (\$inData) {\n"
	. "      if (\$line === \".\\r\\n\" || \$line === \".\\n\") { \$inData = false; \$sawData = true; fwrite(\$cli, \"250 OK\\r\\n\"); continue; }\n"
	. "      \$raw .= \$line; continue;\n"
	. "    }\n"
	. "    \$cmd = strtoupper(trim(\$line));\n"
	. "    if (strpos(\$cmd, 'EHLO') === 0) fwrite(\$cli, \"250 mock.local\\r\\n\");\n"
	. "    elseif (strpos(\$cmd, 'MAIL FROM') === 0 || strpos(\$cmd, 'RCPT TO') === 0) fwrite(\$cli, \"250 OK\\r\\n\");\n"
	. "    elseif (\$cmd === 'DATA') { \$inData = true; fwrite(\$cli, \"354 End data with .\\r\\n\"); }\n"
	. "    elseif (\$cmd === 'QUIT') { fwrite(\$cli, \"221 Bye\\r\\n\"); break; }\n"
	. "    else fwrite(\$cli, \"250 OK\\r\\n\");\n"
	. "  }\n"
	. "  fclose(\$cli);\n"
	. "  if (\$sawData) { file_put_contents(" . var_export($smtpCaptureFile, true) . ", \$raw); break; }\n"
	. "}\n"
	. "fclose(\$srv);\n"
);
$smtpProc = proc_open(
	array(PHP_BINARY, $smtpServerScript),
	array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
	$smtpPipes
);
usleep(200000);

$smtpAdapter = new SmtpEmailAdapter($ticketSigner, array(
	'host' => '127.0.0.1',
	'port' => $smtpPort,
	'crypto' => 'none',
	'from_email' => 'tiket@tiketsync.local',
	'from_name' => 'TiketSync',
	'timeout' => 3,
));
$samplePublicId = TicketSignerModule::generatePublicId();
$smtpRes = $smtpAdapter->send(array(
	'order_code' => 'ORD-SMTP-BASE64-01',
	'recipient' => 'rina@campus.ac.id',
	'subject' => 'E-Tiket Soundwave 2027',
	'payload_json' => json_encode(array(
		'order_code' => 'ORD-SMTP-BASE64-01',
		'event_title' => 'Soundwave Campus Fest 2027',
		'tier_name' => 'Regular',
		'holder_name' => 'Rina Maharani',
		'ticket_public_ids' => array($samplePublicId),
	)),
));
if (is_resource($smtpProc))
{
	foreach ($smtpPipes as $sp) { if (is_resource($sp)) fclose($sp); }
	proc_close($smtpProc);
}
ts_assert($smtpRes['ok'] === true && (int) $smtpRes['http_status'] === 250, 'SMTP mock: SmtpEmailAdapter::send() succeeds with 250');
$rawMime = is_file($smtpCaptureFile) ? (string) file_get_contents($smtpCaptureFile) : '';
ts_assert(stripos($rawMime, 'Content-Transfer-Encoding: base64') !== false, 'SMTP mock: MIME header sets Content-Transfer-Encoding: base64');
ts_assert(stripos($rawMime, 'multipart/mixed') !== false, 'SMTP mock: MIME uses multipart/mixed for HTML + PDF attachment');
ts_assert(stripos($rawMime, 'application/pdf') !== false, 'SMTP mock: MIME includes application/pdf attachment');
$mimeParts = explode("\r\n\r\n", $rawMime, 2);
$mimeBody = isset($mimeParts[1]) ? $mimeParts[1] : '';
$maxLineLen = 0;
foreach (explode("\r\n", $mimeBody) as $bodyLine)
{
	$len = strlen($bodyLine);
	if ($len > $maxLineLen)
	{
		$maxLineLen = $len;
	}
}
ts_assert($mimeBody !== '' && $maxLineLen <= 998, 'SMTP mock: every multipart MIME body line <= 998 RFC 5321 limit (max=' . $maxLineLen . ')');
$boundaryMatch = array();
preg_match('/boundary="([^"]+)"/i', $rawMime, $boundaryMatch);
$boundaryStr = isset($boundaryMatch[1]) ? $boundaryMatch[1] : '';
$sections = $boundaryStr !== '' ? explode('--' . $boundaryStr, $mimeBody) : array();
$decodedHtml = '';
$decodedPdf = '';
foreach ($sections as $sec)
{
	$secSplit = explode("\r\n\r\n", ltrim($sec, "\r\n"), 2);
	if (count($secSplit) < 2) { continue; }
	$secHdr = $secSplit[0];
	$secBody = preg_replace('/\s+/', '', $secSplit[1]);
	if (stripos($secHdr, 'text/html') !== false)
	{
		$decodedHtml = (string) base64_decode($secBody, true);
	}
	elseif (stripos($secHdr, 'application/pdf') !== false)
	{
		$decodedPdf = (string) base64_decode($secBody, true);
	}
}
ts_assert($decodedHtml !== '' && strpos($decodedHtml, '<svg') !== false && strpos($decodedHtml, '<rect') !== false, 'SMTP mock: base64-decoded HTML preserves inline pure-SVG QR');
ts_assert(strpos($decodedHtml, 'Terima kasih') !== false, 'SMTP mock: HTML body starts with thank-you message');
ts_assert(substr($decodedPdf, 0, 5) === '%PDF-' && strpos($decodedPdf, '%%EOF') !== false, 'SMTP mock: attached PDF decodes cleanly (%PDF- ... %%EOF)');

// PurePdfTicket + thank-you caption + EAI telemetry redaction checks
$pdfSampleId1 = TicketSignerModule::generatePublicId();
$pdfSampleId2 = TicketSignerModule::generatePublicId();
$pdfMeta = array(
	'order_code' => 'ORD-PDF-TEST-01',
	'event_title' => 'Soundwave Campus Fest 2027',
	'event_date' => '2027-01-20 18:30:00',
	'venue' => 'Aula Utama Kampus',
	'tier_name' => 'Festival',
	'holder_name' => 'Budi Santoso',
	'qty' => 2,
	'total_amount_idr' => 150000,
	'paid_at' => '2026-12-27 16:45:00',
);
$pdfBin = PurePdfTicket::renderOrderPdf($pdfMeta, array(
	array('ticket_public_id' => $pdfSampleId1, 'ticket_index' => 1, 'qr_token' => $ticketSigner->signTicket($pdfSampleId1)),
	array('ticket_public_id' => $pdfSampleId2, 'ticket_index' => 2, 'qr_token' => $ticketSigner->signTicket($pdfSampleId2)),
));
ts_assert(substr($pdfBin, 0, 8) === '%PDF-1.4' && strpos($pdfBin, '/Count 2') !== false && strpos($pdfBin, 'Rp 150.000') !== false && strpos($pdfBin, '%%EOF') !== false, 'PurePdfTicket: valid 2-page vector PDF with receipt total');
$caption = PurePdfTicket::formatReceiptCaption($pdfMeta, 'https://karcisa.ptradev.my.id/order/ORD-PDF-TEST-01?k=abc');
ts_assert(strpos($caption, 'Terima kasih') === 0 && strpos($caption, 'ORD-PDF-TEST-01') !== false && strpos($caption, 'Rp 150.000') !== false, 'PurePdfTicket: caption starts with Terima kasih and includes receipt details');

// Verify WA webhook adapter sends PDF base64 + filename + thank-you caption
$waPort = 18980 + (getmypid() % 100);
$waCaptureFile = sys_get_temp_dir() . '/ts_wa_capture_' . getmypid() . '.json';
@unlink($waCaptureFile);
$waServerScript = sys_get_temp_dir() . '/ts_wa_server_' . getmypid() . '.php';
file_put_contents($waServerScript, "<?php\n"
	. "\$sock = stream_socket_server('tcp://127.0.0.1:" . $waPort . "', \$en, \$es);\n"
	. "if (!\$sock) exit(1);\n"
	. "\$c = @stream_socket_accept(\$sock, 5);\n"
	. "if (\$c) {\n"
	. "  \$raw = ''; \$cl = 0;\n"
	. "  while ((\$h = fgets(\$c)) !== false) {\n"
	. "    if (trim(\$h) === '') break;\n"
	. "    if (stripos(\$h, 'Content-Length:') === 0) \$cl = (int) trim(substr(\$h, 15));\n"
	. "  }\n"
	. "  while (strlen(\$raw) < \$cl) { \$chunk = fread(\$c, \$cl - strlen(\$raw)); if (\$chunk === false || \$chunk === '') break; \$raw .= \$chunk; }\n"
	. "  file_put_contents(" . var_export($waCaptureFile, true) . ", \$raw);\n"
	. "  \$resp = '{\"ok\":true,\"mode\":\"pdf_document\"}';\n"
	. "  fwrite(\$c, \"HTTP/1.1 200 OK\\r\\nContent-Type: application/json\\r\\nContent-Length: \" . strlen(\$resp) . \"\\r\\nConnection: close\\r\\n\\r\\n\" . \$resp);\n"
	. "  fclose(\$c);\n"
	. "}\n"
	. "fclose(\$sock);\n");
$waPipes = array();
$waProc = proc_open(
	array(PHP_BINARY, $waServerScript),
	array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
	$waPipes
);
usleep(200000);
$waAdapterPdf = new WhatsAppWebhookAdapter($ticketSigner, array(
	'url' => 'http://127.0.0.1:' . $waPort . '/send',
	'bearer_token' => 'test-wa-token',
	'timeout' => 5,
));
$waPdfRes = $waAdapterPdf->send(array(
	'order_code' => 'ORD-WA-PDF-01',
	'recipient' => '081234567890',
	'correlation_id' => 'corr-wa-pdf-01',
	'payload_json' => json_encode(array_merge($pdfMeta, array(
		'order_code' => 'ORD-WA-PDF-01',
		'ticket_public_ids' => array($pdfSampleId1),
	))),
));
if (is_resource($waProc))
{
	foreach ($waPipes as $wp) { if (is_resource($wp)) fclose($wp); }
	proc_close($waProc);
}
$waSent = is_file($waCaptureFile) ? json_decode((string) file_get_contents($waCaptureFile), true) : array();
ts_assert($waPdfRes['ok'] === true, 'WA mock: WhatsAppWebhookAdapter::send() succeeds with PDF');
ts_assert(is_array($waSent) && ($waSent['to'] ?? '') === '6281234567890', 'WA mock: recipient normalized to 6281234567890');
ts_assert(is_array($waSent) && strpos((string) ($waSent['message'] ?? ''), 'Terima kasih') === 0, 'WA mock: caption starts with Terima kasih');
ts_assert(is_array($waSent) && ($waSent['pdf_filename'] ?? '') === 'Karcisa-ORD-WA-PDF-01.pdf', 'WA mock: pdf_filename set cleanly');
$waDecodedPdf = is_array($waSent) ? base64_decode((string) ($waSent['pdf_base64'] ?? ''), true) : false;
ts_assert(is_string($waDecodedPdf) && substr($waDecodedPdf, 0, 5) === '%PDF-' && strpos($waDecodedPdf, '%%EOF') !== false, 'WA mock: pdf_base64 decodes to valid PDF document');
@unlink($waCaptureFile);
@unlink($waServerScript);

$sanitizedTel = EaiTelemetryModule::sanitizePayload(array(
	'order_code' => 'ORD-WA-PDF-01',
	'pdf_base64' => 'JVBERi0xLjQ=',
	'pdf_filename' => 'Karcisa-ORD-WA-PDF-01.pdf',
));
ts_assert(($sanitizedTel['pdf_base64'] ?? '') === '[REDACTED]' && ($sanitizedTel['pdf_filename'] ?? '') === '[REDACTED]', 'EaiTelemetryModule redacts pdf_base64 and pdf_filename');

@unlink($smtpCaptureFile);
@unlink($smtpServerScript);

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
