<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

if ( ! function_exists('tiketsync_config'))
{
	$cfgFile = dirname(__DIR__, 2) . '/config/tiketsync.php';
	if (is_file($cfgFile))
	{
		require_once $cfgFile;
	}
}

if ( ! class_exists('Core_model', false))
{
	$modelFile = dirname(__DIR__, 2) . '/models/Core_model.php';
	if (is_file($modelFile))
	{
		require_once $modelFile;
	}
}

if ( ! class_exists('HmacSigner', false))
{
	require_once __DIR__ . '/HmacSigner.php';
}

if ( ! class_exists('EaiTelemetryModule', false))
{
	require_once __DIR__ . '/EaiTelemetryModule.php';
}

if ( ! interface_exists('TicketFulfillmentSeam', false))
{
	require_once __DIR__ . '/TicketFulfillmentSeam.php';
}

/**
 * Core webhook receiver for SyncPay payment notifications.
 * Enforces SYNCPAY_WEBHOOK_SECRET HMAC, replay window, idempotency ledger,
 * global lock order (core_ticket_tiers FOR UPDATE -> core_orders FOR UPDATE),
 * PAID_PENDING_FULFILLMENT resume, and late PAYMENT_PAID conflict handling.
 * External Gate /issue calls ALWAYS execute outside DB row locks.
 */
class WebhookReceiverModule
{
	private const ALLOWED_EVENTS = array('PAYMENT_PAID', 'PAYMENT_FAILED', 'PAYMENT_EXPIRED');

	/** @var Core_model */
	private $coreModel;

	/** @var TicketFulfillmentSeam */
	private $fulfillment;

	/** @var EaiTelemetryModule|null */
	private $telemetry;

	/** @var string */
	private $webhookSecret;

	public function __construct(
		Core_model $coreModel,
		TicketFulfillmentSeam $fulfillment,
		?EaiTelemetryModule $telemetry = null,
		?string $webhookSecret = null
	)
	{
		$this->coreModel = $coreModel;
		$this->fulfillment = $fulfillment;
		$this->telemetry = $telemetry;
		$this->webhookSecret = ($webhookSecret !== null)
			? $webhookSecret
			: (string) (function_exists('tiketsync_config') ? tiketsync_config('SYNCPAY_WEBHOOK_SECRET') : '');
	}

	/**
	 * Handle raw POST /api/webhooks/syncpay request.
	 *
	 * @return array{ok:bool,http_status:int,json:array,hmac_status:string,idempotency_status:string}
	 */
	public function handleSyncPayWebhook(string $rawBody, array $headers, string $pathAndQuery = '/api/webhooks/syncpay'): array
	{
		$start = microtime(true);
		$normalizedPath = HmacSigner::normalizePathAndQuery($pathAndQuery);
		$headerCorr = trim((string) (HmacSigner::getHeader($headers, 'X-Correlation-ID') ?? ''));

		// 1. Canonical HMAC-SHA256 verification against SYNCPAY_WEBHOOK_SECRET
		$verdict = HmacSigner::verifyRequest('POST', $normalizedPath, $rawBody, $headers, $this->webhookSecret);
		if ( ! $verdict['ok'])
		{
			$this->recordWebhookHop($headerCorr, $normalizedPath, 401, 'INVALID', 'NA', $start, array(
				'error' => $verdict['reason'],
				'body_bytes' => strlen($rawBody),
			));
			return array(
				'ok' => false,
				'http_status' => 401,
				'json' => array('error' => $verdict['reason']),
				'hmac_status' => 'INVALID',
				'idempotency_status' => 'NA',
			);
		}

		// 2. Decode JSON payload (accepts both SyncPayEngine keys and concise aliases)
		$payload = json_decode($rawBody, true);
		if ( ! is_array($payload))
		{
			$this->recordWebhookHop($headerCorr, $normalizedPath, 400, 'VALID', 'NA', $start, array(
				'error' => 'invalid_json',
			));
			return array(
				'ok' => false,
				'http_status' => 400,
				'json' => array('error' => 'invalid_json'),
				'hmac_status' => 'VALID',
				'idempotency_status' => 'NA',
			);
		}

		$eventType = strtoupper(trim((string) ($payload['event_type'] ?? ($payload['event'] ?? ''))));
		$orderCode = trim((string) ($payload['external_order_code'] ?? ($payload['order_code'] ?? '')));
		$chargeId = trim((string) ($payload['charge_id'] ?? ''));
		$amountIdr = array_key_exists('amount_idr', $payload) ? (int) $payload['amount_idr'] : null;
		$paidAt = $this->normalizePaidAt($payload['paid_at'] ?? null);
		$corrId = ($headerCorr !== '') ? $headerCorr : trim((string) ($payload['correlation_id'] ?? ''));
		if ($corrId === '')
		{
			$corrId = 'corr-' . bin2hex(random_bytes(6));
		}
		$idempKey = trim((string) (HmacSigner::getHeader($headers, 'X-Idempotency-Key') ?? ($payload['idempotency_key'] ?? '')));

		if ( ! in_array($eventType, self::ALLOWED_EVENTS, true) || $orderCode === '' || $idempKey === '')
		{
			$this->recordWebhookHop($corrId, $normalizedPath, 422, 'VALID', 'NA', $start, array(
				'error' => 'invalid_webhook_payload',
				'event_type' => $eventType,
				'order_code' => $orderCode,
			));
			return array(
				'ok' => false,
				'http_status' => 422,
				'json' => array('error' => 'invalid_webhook_payload'),
				'hmac_status' => 'VALID',
				'idempotency_status' => 'NA',
			);
		}

		// 3. Fast idempotency check
		if ($this->coreModel->getProcessedWebhookByKey($idempKey) !== null)
		{
			$json = array(
				'ok' => true,
				'status' => 'duplicate_ignored',
				'idempotency_key' => $idempKey,
				'order_code' => $orderCode,
			);
			$this->recordWebhookHop($corrId, $normalizedPath, 200, 'VALID', 'DUPLICATE', $start, array(
				'event_type' => $eventType,
				'order_code' => $orderCode,
				'idempotency_key' => $idempKey,
				'response_status' => 'duplicate_ignored',
			));
			return array(
				'ok' => true,
				'http_status' => 200,
				'json' => $json,
				'hmac_status' => 'VALID',
				'idempotency_status' => 'DUPLICATE',
			);
		}

		$order = $this->coreModel->getOrderByCode($orderCode);
		if ($order === null)
		{
			$this->recordWebhookHop($corrId, $normalizedPath, 404, 'VALID', 'NA', $start, array(
				'event_type' => $eventType,
				'order_code' => $orderCode,
				'error' => 'order_not_found',
			));
			return array(
				'ok' => false,
				'http_status' => 404,
				'json' => array('error' => 'order_not_found'),
				'hmac_status' => 'VALID',
				'idempotency_status' => 'NA',
			);
		}

		if ($amountIdr !== null && $amountIdr !== (int) $order['total_amount_idr'])
		{
			$this->recordWebhookHop($corrId, $normalizedPath, 422, 'VALID', 'NA', $start, array(
				'event_type' => $eventType,
				'order_code' => $orderCode,
				'error' => 'amount_mismatch',
			));
			return array(
				'ok' => false,
				'http_status' => 422,
				'json' => array('error' => 'amount_mismatch'),
				'hmac_status' => 'VALID',
				'idempotency_status' => 'NA',
			);
		}

		if ($chargeId !== '' && ! empty($order['payment_charge_id']) && (string) $order['payment_charge_id'] !== $chargeId)
		{
			$this->recordWebhookHop($corrId, $normalizedPath, 422, 'VALID', 'NA', $start, array(
				'event_type' => $eventType,
				'order_code' => $orderCode,
				'error' => 'charge_id_mismatch',
			));
			return array(
				'ok' => false,
				'http_status' => 422,
				'json' => array('error' => 'charge_id_mismatch'),
				'hmac_status' => 'VALID',
				'idempotency_status' => 'NA',
			);
		}

		if ($eventType === 'PAYMENT_PAID')
		{
			$result = $this->processPaidTransition($order, $chargeId, $paidAt, $idempKey, $corrId);
		}
		else
		{
			$targetStatus = ($eventType === 'PAYMENT_FAILED') ? 'CANCELLED' : 'EXPIRED';
			$result = $this->processReleaseTransition($order, $eventType, $targetStatus, $chargeId, $idempKey, $corrId);
		}

		$this->recordWebhookHop($corrId, $normalizedPath, (int) $result['http_status'], 'VALID', (string) $result['idempotency_status'], $start, array(
			'event_type' => $eventType,
			'order_code' => $orderCode,
			'charge_id' => $chargeId,
			'idempotency_key' => $idempKey,
			'response_status' => $result['json']['status'] ?? null,
			'order_status' => $result['json']['order_status'] ?? null,
		));

		return $result;
	}

	/**
	 * Reconciliation hook for Orders::reconcile() when SyncPay reports PAID.
	 * Uses the exact same state machine and idempotency key convention as webhooks.
	 */
	public function applyReconciledPaidCharge(array $order, array $charge, string $corrId): array
	{
		$chargeId = trim((string) ($charge['charge_id'] ?? ($order['payment_charge_id'] ?? '')));
		$paidAt = $this->normalizePaidAt($charge['paid_at'] ?? null);
		$idempKey = ($chargeId !== '') ? ('pay_paid_' . $chargeId) : ('reconcile_paid_' . $order['order_code']);

		$res = $this->processPaidTransition($order, $chargeId, $paidAt, $idempKey, $corrId);
		return array(
			'ok' => (bool) $res['ok'],
			'http_status' => (int) $res['http_status'],
			'action' => (string) ($res['json']['status'] ?? 'processed'),
			'error' => isset($res['json']['error']) ? (string) $res['json']['error'] : null,
		);
	}

	/**
	 * Lock order: core_ticket_tiers FOR UPDATE -> core_orders FOR UPDATE.
	 * External Gate /issue runs STRICTLY outside DB row locks.
	 */
	private function processPaidTransition(array $order, string $chargeId, string $paidAt, string $idempKey, string $corrId): array
	{
		$orderId = (int) $order['id'];
		$tierId = (int) $order['tier_id'];
		$orderCode = (string) $order['order_code'];
		$shouldIssue = false;
		$lockedOrder = null;

		try
		{
			$this->coreModel->beginTransaction();
			$tier = $this->coreModel->getTierByIdForUpdate($tierId);
			$lockedOrder = $this->coreModel->getOrderByIdForUpdate($orderId);

			if ($lockedOrder === null)
			{
				$this->coreModel->rollback();
				return array(
					'ok' => false,
					'http_status' => 404,
					'json' => array('error' => 'order_not_found'),
					'hmac_status' => 'VALID',
					'idempotency_status' => 'NA',
				);
			}

			if ($idempKey !== '' && $this->coreModel->getProcessedWebhookByKey($idempKey) !== null)
			{
				$this->coreModel->rollback();
				return array(
					'ok' => true,
					'http_status' => 200,
					'json' => array(
						'ok' => true,
						'status' => 'duplicate_ignored',
						'order_status' => (string) $lockedOrder['status'],
						'idempotency_key' => $idempKey,
						'order_code' => $orderCode,
					),
					'hmac_status' => 'VALID',
					'idempotency_status' => 'DUPLICATE',
				);
			}

			$status = (string) $lockedOrder['status'];
			$qty = (int) $lockedOrder['qty'];

			if ($status === 'PAID')
			{
				$this->insertWebhookIgnoreDup($idempKey, 'PAYMENT_PAID', $chargeId, $orderCode, $corrId, 'already_paid');
				$this->coreModel->commit();
				return array(
					'ok' => true,
					'http_status' => 200,
					'json' => array(
						'ok' => true,
						'status' => 'duplicate_ignored',
						'order_status' => 'PAID',
						'order_code' => $orderCode,
						'issued_ticket_count' => (int) $lockedOrder['issued_ticket_count'],
						'idempotency_key' => $idempKey,
					),
					'hmac_status' => 'VALID',
					'idempotency_status' => 'DUPLICATE',
				);
			}

			if ($status === 'PAID_LATE_CONFLICT')
			{
				$this->insertWebhookIgnoreDup($idempKey, 'PAYMENT_PAID', $chargeId, $orderCode, $corrId, 'paid_late_conflict');
				$this->coreModel->commit();
				return array(
					'ok' => true,
					'http_status' => 200,
					'json' => array(
						'ok' => true,
						'status' => 'paid_late_conflict',
						'order_status' => 'PAID_LATE_CONFLICT',
						'order_code' => $orderCode,
						'idempotency_key' => $idempKey,
					),
					'hmac_status' => 'VALID',
					'idempotency_status' => 'DUPLICATE',
				);
			}

			if ($status === 'HELD')
			{
				if ( ! $this->coreModel->decrementTierHeldAndIncrementSold($tierId, $qty))
				{
					throw new RuntimeException('held_quota underflow guard triggered during PAID conversion.');
				}
				$this->coreModel->markOrderPaidPendingFulfillment($orderId, $paidAt, $chargeId !== '' ? $chargeId : null);
				$shouldIssue = true;
			}
			elseif ($status === 'PAID_PENDING_FULFILLMENT')
			{
				// Resume path: quota already moved from held -> sold; do NOT double-move!
				$shouldIssue = true;
			}
			elseif ($status === 'EXPIRED' || $status === 'CANCELLED')
			{
				$this->reclaimOtherExpiredHolds($tierId);
				$freshTier = $this->coreModel->getTierByIdForUpdate($tierId);
				$available = ($freshTier !== null)
					? ((int) $freshTier['total_quota'] - (int) $freshTier['held_quota'] - (int) $freshTier['sold_quota'])
					: 0;

				if ($available >= $qty)
				{
					if ( ! $this->coreModel->incrementTierSoldQuota($tierId, $qty))
					{
						throw new RuntimeException('Failed re-allocating sold_quota for late PAYMENT_PAID.');
					}
					$this->coreModel->markOrderPaidPendingFulfillment($orderId, $paidAt, $chargeId !== '' ? $chargeId : null);
					$shouldIssue = true;
				}
				else
				{
					$this->coreModel->markOrderLateConflict($orderId, $paidAt, $chargeId !== '' ? $chargeId : null);
					$this->insertWebhookIgnoreDup($idempKey, 'PAYMENT_PAID', $chargeId, $orderCode, $corrId, 'paid_late_conflict');
					$this->coreModel->commit();
					return array(
						'ok' => true,
						'http_status' => 200,
						'json' => array(
							'ok' => true,
							'status' => 'paid_late_conflict',
							'order_status' => 'PAID_LATE_CONFLICT',
							'order_code' => $orderCode,
							'idempotency_key' => $idempKey,
						),
						'hmac_status' => 'VALID',
						'idempotency_status' => 'NEW',
					);
				}
			}

			$this->coreModel->commit();
		}
		catch (Throwable $e)
		{
			$this->coreModel->rollback();
			return array(
				'ok' => false,
				'http_status' => 500,
				'json' => array('error' => 'webhook_tx_failed'),
				'hmac_status' => 'VALID',
				'idempotency_status' => 'NA',
			);
		}

		if ( ! $shouldIssue)
		{
			return array(
				'ok' => true,
				'http_status' => 200,
				'json' => array('ok' => true, 'status' => 'unchanged', 'order_code' => $orderCode),
				'hmac_status' => 'VALID',
				'idempotency_status' => 'NA',
			);
		}

		// Step B: Call Gate /issue strictly OUTSIDE DB row locks.
		$event = $this->coreModel->getEventById((int) $lockedOrder['event_id']);
		$tierSnapshot = $this->coreModel->getTierById($tierId);
		$deliveryChannel = strtoupper(trim((string) ($lockedOrder['delivery_channel'] ?? 'EMAIL')));
		if ( ! in_array($deliveryChannel, array('EMAIL', 'WHATSAPP'), true))
		{
			$deliveryChannel = 'EMAIL';
		}
		// Derive stateless order access URL inside Core so Gate never holds ORDER_ACCESS_SECRET.
		$orderAccessSecret = function_exists('tiketsync_config') ? (string) tiketsync_config('ORDER_ACCESS_SECRET', '') : '';
		$baseAppUrl = '';
		if (function_exists('tiketsync_config'))
		{
			$baseAppUrl = rtrim(trim((string) tiketsync_config('APP_BASE_URL', '')), '/');
		}
		if ($baseAppUrl === '' && function_exists('detect_base_url') && isset($_SERVER['HTTP_HOST']))
		{
			$baseAppUrl = rtrim(detect_base_url($_SERVER), '/');
		}
		$ticketUrl = '';
		if ($baseAppUrl !== '' && $orderAccessSecret !== '' && ! empty($lockedOrder['access_salt']))
		{
			$accessToken = HmacSigner::deriveOrderAccessToken($orderCode, (string) $lockedOrder['access_salt'], $orderAccessSecret);
			$ticketUrl = $baseAppUrl . '/order/' . rawurlencode($orderCode) . '?k=' . rawurlencode($accessToken);
		}
		$issuePayload = array(
			'order_code' => $orderCode,
			'qty' => (int) $lockedOrder['qty'],
			'event_ref' => $event !== null ? (string) $event['slug'] : '',
			'event_title_snapshot' => $event !== null ? (string) $event['title'] : '',
			'event_date' => $event !== null ? (string) ($event['event_date'] ?? '') : '',
			'venue' => $event !== null ? (string) ($event['venue'] ?? '') : '',
			'tier_name_snapshot' => $tierSnapshot !== null ? (string) $tierSnapshot['name'] : 'Tiket',
			'total_amount_idr' => (int) ($lockedOrder['total_amount_idr'] ?? 0),
			'paid_at' => $paidAt !== '' ? $paidAt : (string) ($lockedOrder['paid_at'] ?? date('Y-m-d H:i:s')),
			'holder_name' => (string) $lockedOrder['buyer_name'],
			'holder_email' => (string) $lockedOrder['buyer_email'],
			'holder_phone' => (string) ($lockedOrder['buyer_phone'] ?? ''),
			'delivery_channel' => $deliveryChannel,
			'ticket_url' => $ticketUrl,
			'correlation_id' => $corrId,
		);

		try
		{
			$issueResp = $this->fulfillment->issueTickets($issuePayload, $corrId);
		}
		catch (Throwable $e)
		{
			$issueResp = array(
				'ok' => false,
				'http_status' => 503,
				'issued_count' => 0,
				'tickets' => array(),
				'error' => 'gate_exception',
			);
		}

		if ( ! is_array($issueResp) || empty($issueResp['ok']))
		{
			// Leave order in PAID_PENDING_FULFILLMENT and do NOT write core_processed_webhooks so retry resumes cleanly.
			$gwStatus = isset($issueResp['http_status']) ? (int) $issueResp['http_status'] : 503;
			$httpOut = ($gwStatus >= 500) ? $gwStatus : 503;
			return array(
				'ok' => false,
				'http_status' => $httpOut,
				'json' => array(
					'ok' => false,
					'status' => 'fulfillment_pending',
					'order_status' => 'PAID_PENDING_FULFILLMENT',
					'order_code' => $orderCode,
					'error' => (string) ($issueResp['error'] ?? 'gate_unavailable'),
				),
				'hmac_status' => 'VALID',
				'idempotency_status' => 'NEW',
			);
		}

		$issuedCount = (int) ($issueResp['issued_count'] ?? (int) $lockedOrder['qty']);

		// Step C: Finalize core_orders.status = PAID and record idempotency key (tier -> order lock order).
		$insertedKey = false;
		try
		{
			$this->coreModel->beginTransaction();
			$this->coreModel->getTierByIdForUpdate($tierId);
			$this->coreModel->getOrderByIdForUpdate($orderId);
			$this->coreModel->markOrderPaidFulfilled($orderId, $issuedCount, $paidAt);
			$insertedKey = $this->insertWebhookIgnoreDup($idempKey, 'PAYMENT_PAID', $chargeId, $orderCode, $corrId, 'paid_fulfilled');
			$this->coreModel->commit();
		}
		catch (Throwable $e)
		{
			$this->coreModel->rollback();
			return array(
				'ok' => false,
				'http_status' => 500,
				'json' => array('error' => 'failed_finalizing_paid_order'),
				'hmac_status' => 'VALID',
				'idempotency_status' => 'NA',
			);
		}

		return array(
			'ok' => true,
			'http_status' => 200,
			'json' => array(
				'ok' => true,
				'status' => $insertedKey ? 'processed' : 'duplicate_ignored',
				'order_status' => 'PAID',
				'order_code' => $orderCode,
				'issued_ticket_count' => $issuedCount,
				'idempotency_key' => $idempKey,
			),
			'hmac_status' => 'VALID',
			'idempotency_status' => $insertedKey ? 'NEW' : 'DUPLICATE',
		);
	}

	private function processReleaseTransition(
		array $order,
		string $eventType,
		string $targetStatus,
		string $chargeId,
		string $idempKey,
		string $corrId
	): array
	{
		$orderId = (int) $order['id'];
		$tierId = (int) $order['tier_id'];
		$orderCode = (string) $order['order_code'];

		try
		{
			$this->coreModel->beginTransaction();
			$this->coreModel->getTierByIdForUpdate($tierId);
			$lockedOrder = $this->coreModel->getOrderByIdForUpdate($orderId);

			if ($lockedOrder === null)
			{
				$this->coreModel->rollback();
				return array(
					'ok' => false,
					'http_status' => 404,
					'json' => array('error' => 'order_not_found'),
					'hmac_status' => 'VALID',
					'idempotency_status' => 'NA',
				);
			}

			if ($this->coreModel->getProcessedWebhookByKey($idempKey) !== null)
			{
				$this->coreModel->rollback();
				return array(
					'ok' => true,
					'http_status' => 200,
					'json' => array(
						'ok' => true,
						'status' => 'duplicate_ignored',
						'order_status' => (string) $lockedOrder['status'],
						'order_code' => $orderCode,
						'idempotency_key' => $idempKey,
					),
					'hmac_status' => 'VALID',
					'idempotency_status' => 'DUPLICATE',
				);
			}

			$currentStatus = (string) $lockedOrder['status'];
			$qty = (int) $lockedOrder['qty'];
			$resultStatus = $currentStatus;
			$processingResult = 'ignored_current_' . strtolower($currentStatus);

			if ($currentStatus === 'HELD')
			{
				if ($this->coreModel->updateOrderStatusIfCurrent($orderId, 'HELD', $targetStatus))
				{
					if ( ! $this->coreModel->decrementTierHeldQuota($tierId, $qty))
					{
						throw new RuntimeException('held_quota underflow guard triggered during webhook release.');
					}
					$resultStatus = $targetStatus;
					$processingResult = ($targetStatus === 'CANCELLED') ? 'cancelled_released' : 'expired_released';
				}
			}

			$this->insertWebhookIgnoreDup($idempKey, $eventType, $chargeId, $orderCode, $corrId, $processingResult);
			$this->coreModel->commit();
		}
		catch (Throwable $e)
		{
			$this->coreModel->rollback();
			return array(
				'ok' => false,
				'http_status' => 500,
				'json' => array('error' => 'release_tx_failed'),
				'hmac_status' => 'VALID',
				'idempotency_status' => 'NA',
			);
		}

		return array(
			'ok' => true,
			'http_status' => 200,
			'json' => array(
				'ok' => true,
				'status' => 'processed',
				'order_status' => $resultStatus,
				'processing_result' => $processingResult,
				'order_code' => $orderCode,
				'idempotency_key' => $idempKey,
			),
			'hmac_status' => 'VALID',
			'idempotency_status' => 'NEW',
		);
	}

	private function reclaimOtherExpiredHolds(int $tierId): void
	{
		$nowSql = date('Y-m-d H:i:s');
		$expiredRows = $this->coreModel->getExpiredHeldOrdersForTierForUpdate($tierId, $nowSql);
		if (count($expiredRows) === 0)
		{
			return;
		}
		$ids = array();
		$totalQty = 0;
		foreach ($expiredRows as $row)
		{
			$ids[] = (int) $row['id'];
			$totalQty += (int) $row['qty'];
		}
		if ($this->coreModel->markOrdersExpiredByIds($ids) !== count($ids))
		{
			throw new RuntimeException('Expired order count mismatch during late PAID reclaim.');
		}
		if ($totalQty > 0 && ! $this->coreModel->decrementTierHeldQuota($tierId, $totalQty))
		{
			throw new RuntimeException('held_quota underflow guard during late PAID reclaim.');
		}
	}

	/**
	 * Normalize incoming paid_at (including ISO 8601) to MySQL DATETIME (Y-m-d H:i:s).
	 *
	 * @param mixed $rawPaidAt
	 */
	private function normalizePaidAt($rawPaidAt): string
	{
		if (is_string($rawPaidAt) && trim($rawPaidAt) !== '')
		{
			$ts = strtotime(trim($rawPaidAt));
			if ($ts !== false)
			{
				return date('Y-m-d H:i:s', $ts);
			}
		}

		return date('Y-m-d H:i:s');
	}

	private function insertWebhookIgnoreDup(
		string $idempKey,
		string $eventType,
		string $chargeId,
		string $orderCode,
		string $corrId,
		string $result
	): bool
	{
		if ($idempKey === '')
		{
			return false;
		}
		return $this->coreModel->insertProcessedWebhook(array(
			'idempotency_key' => $idempKey,
			'source_service' => 'SYNCPAY',
			'event_type' => $eventType,
			'charge_id' => $chargeId !== '' ? $chargeId : null,
			'order_code' => $orderCode,
			'correlation_id' => $corrId,
			'processing_result' => $result,
		));
	}

	private function recordWebhookHop(
		string $corrId,
		string $endpoint,
		int $httpStatus,
		string $hmacStatus,
		string $idempStatus,
		float $start,
		array $summary
	): void
	{
		if ($this->telemetry === null)
		{
			return;
		}
		$this->telemetry->recordHop(array(
			'correlation_id' => $corrId,
			'source_service' => 'SYNCPAY',
			'target_service' => 'CORE',
			'protocol' => 'WEBHOOK',
			'http_method' => 'POST',
			'endpoint' => $endpoint,
			'http_status' => $httpStatus,
			'hmac_status' => $hmacStatus,
			'idempotency_status' => $idempStatus,
			'latency_ms' => (int) round((microtime(true) - $start) * 1000),
			'payload_summary' => $summary,
		));
	}
}
