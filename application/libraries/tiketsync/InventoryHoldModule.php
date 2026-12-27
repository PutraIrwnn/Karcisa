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
	$coreModelPath = dirname(__DIR__, 2) . '/models/Core_model.php';
	if (is_file($coreModelPath))
	{
		require_once $coreModelPath;
	}
}

if ( ! interface_exists('PaymentGatewaySeam', false))
{
	require_once __DIR__ . '/PaymentGatewaySeam.php';
}

if ( ! class_exists('HmacSigner', false))
{
	require_once __DIR__ . '/HmacSigner.php';
}

/**
 * Pessimistic InnoDB quota-hold manager for Service 1 (Core & Inventory).
 *
 * Global lock ordering invariant for every core_* write transaction:
 *   1. core_ticket_tiers FOR UPDATE
 *   2. core_orders FOR UPDATE
 * External payment gateway calls always execute OUTSIDE DB row locks.
 */
class InventoryHoldModule
{
	private const MAX_QTY_PER_ORDER = 4;
	private const ALLOWED_CHANNELS = array('QRIS', 'VA_BCA', 'VA_MANDIRI', 'EWALLET');

	/** @var Core_model */
	private $model;

	/** @var PaymentGatewaySeam */
	private $gateway;

	/** @var int */
	private $holdTtlMinutes;

	/** @var string */
	private $orderAccessSecret;

	/** @var string */
	private $baseUrl;

	public function __construct(
		Core_model $model,
		PaymentGatewaySeam $gateway,
		?int $holdTtlMinutes = null,
		?string $orderAccessSecret = null,
		array $options = array()
	)
	{
		$this->model = $model;
		$this->gateway = $gateway;

		$ttl = ($holdTtlMinutes !== null)
			? $holdTtlMinutes
			: (int) (function_exists('tiketsync_config') ? tiketsync_config('HOLD_TTL_MINUTES') : 10);
		$this->holdTtlMinutes = max(1, $ttl);

		$this->orderAccessSecret = ($orderAccessSecret !== null)
			? $orderAccessSecret
			: (string) (function_exists('tiketsync_config') ? tiketsync_config('ORDER_ACCESS_SECRET') : '');

		if (isset($options['base_url']) && trim((string) $options['base_url']) !== '')
		{
			$this->baseUrl = rtrim(trim((string) $options['base_url']), '/');
		}
		elseif (function_exists('detect_base_url') && isset($_SERVER['HTTP_HOST']))
		{
			$this->baseUrl = rtrim(detect_base_url($_SERVER), '/');
		}
		else
		{
			$this->baseUrl = 'http://localhost';
		}
	}

	/**
	 * Reserve quota (TX1), create payment charge outside DB lock, then persist charge_id or compensate (TX2).
	 *
	 * @return array{ok:bool,http_status:int,order:?array,charge:?array,access_token:?string,error:?string}
	 */
	public function createHoldOrder(int $eventId, int $tierId, int $qty, array $buyer, string $corrId): array
	{
		if ($eventId <= 0 || $tierId <= 0)
		{
			return $this->fail(422, 'invalid_event_or_tier');
		}

		if ($qty < 1 || $qty > self::MAX_QTY_PER_ORDER)
		{
			return $this->fail(422, 'invalid_qty');
		}

		$buyerName = trim((string) ($buyer['name'] ?? ''));
		$buyerEmail = trim((string) ($buyer['email'] ?? ''));
		$buyerPhone = trim((string) ($buyer['phone'] ?? ''));
		$deliveryChannel = strtoupper(trim((string) ($buyer['delivery_channel'] ?? 'EMAIL')));
		$channel = strtoupper(trim((string) ($buyer['channel'] ?? 'QRIS')));
		if ( ! in_array($channel, self::ALLOWED_CHANNELS, true))
		{
			$channel = 'QRIS';
		}

		if ( ! in_array($deliveryChannel, array('EMAIL', 'WHATSAPP'), true))
		{
			return $this->fail(422, 'invalid_delivery_channel');
		}
		if ($buyerName === '' || strlen($buyerName) > 120)
		{
			return $this->fail(422, 'invalid_buyer_name');
		}
		if ($buyerEmail === '' || strlen($buyerEmail) > 160 || filter_var($buyerEmail, FILTER_VALIDATE_EMAIL) === false)
		{
			return $this->fail(422, 'invalid_buyer_email');
		}
		if (strlen($buyerPhone) > 32)
		{
			return $this->fail(422, 'invalid_buyer_phone');
		}
		$phoneDigits = preg_replace('/\D+/', '', $buyerPhone);
		if ($deliveryChannel === 'WHATSAPP' && (strlen((string) $phoneDigits) < 9 || strlen((string) $phoneDigits) > 15))
		{
			return $this->fail(422, 'invalid_buyer_phone');
		}

		$correlationId = trim($corrId);
		if ($correlationId === '')
		{
			$correlationId = 'corr-' . bin2hex(random_bytes(6));
		}
		$correlationId = substr($correlationId, 0, 64);

		$nowTs = time();
		$nowSql = date('Y-m-d H:i:s', $nowTs);
		$holdExpiresAt = date('Y-m-d H:i:s', $nowTs + ($this->holdTtlMinutes * 60));

		// TX1: lock core_ticket_tiers -> reclaim expired core_orders -> check quota -> hold -> insert order
		$order = null;
		try
		{
			$this->model->beginTransaction();

			$tier = $this->model->getTierByIdAndEventForUpdate($tierId, $eventId);
			if ($tier === null)
			{
				$this->model->rollback();
				return $this->fail(404, 'tier_not_found');
			}

			$event = $this->model->getEventById($eventId);
			if ($event === null || ($event['status'] ?? '') !== 'PUBLISHED')
			{
				$this->model->rollback();
				return $this->fail(409, 'event_not_published');
			}
			if ($event['organizer_id'] !== null && (int) ($event['organizer_is_active'] ?? 1) !== 1)
			{
				$this->model->rollback();
				return $this->fail(409, 'organizer_inactive');
			}

			$this->reclaimExpiredForTierLocked($tierId, $nowSql);

			// Re-read tier under the held row lock to compute exact available seats.
			$tier = $this->model->getTierByIdAndEventForUpdate($tierId, $eventId);
			$available = (int) $tier['total_quota'] - (int) $tier['held_quota'] - (int) $tier['sold_quota'];
			if ($available < $qty)
			{
				$this->model->rollback();
				return $this->fail(409, 'insufficient_quota');
			}

			if ( ! $this->model->incrementTierHeldQuota($tierId, $qty))
			{
				$this->model->rollback();
				return $this->fail(500, 'failed_updating_held_quota');
			}

			$unitPriceIdr = (int) $tier['price_idr'];
			$totalAmountIdr = $unitPriceIdr * $qty;
			$accessSalt = bin2hex(random_bytes(16));

			$inserted = false;
			for ($attempt = 0; $attempt < 3; $attempt++)
			{
				$orderCode = 'ORD-' . date('Ymd', $nowTs) . '-' . strtoupper(bin2hex(random_bytes(4)));
				try
				{
					$order = $this->model->insertOrder(array(
						'order_code' => $orderCode,
						'access_salt' => $accessSalt,
						'correlation_id' => $correlationId,
						'event_id' => $eventId,
						'tier_id' => $tierId,
						'qty' => $qty,
						'unit_price_idr' => $unitPriceIdr,
						'total_amount_idr' => $totalAmountIdr,
						'buyer_name' => $buyerName,
						'buyer_email' => $buyerEmail,
						'buyer_phone' => $buyerPhone !== '' ? $buyerPhone : null,
						'delivery_channel' => $deliveryChannel,
						'payment_charge_id' => null,
						'issued_ticket_count' => 0,
						'status' => 'HELD',
						'hold_expires_at' => $holdExpiresAt,
						'paid_at' => null,
					));
					$inserted = true;
					break;
				}
				catch (RuntimeException $dupEx)
				{
					if ((int) $dupEx->getCode() !== 1062)
					{
						throw $dupEx;
					}
				}
			}

			if ( ! $inserted || $order === null)
			{
				$this->model->rollback();
				return $this->fail(500, 'failed_generating_order_code');
			}

			$this->model->commit();
		}
		catch (Throwable $e)
		{
			$this->model->rollback();
			return $this->fail(500, 'hold_transaction_failed');
		}

		// External call strictly OUTSIDE TX1 DB row locks.
		// return_url intentionally omits ?k= token.
		$orderPayload = array(
			'external_order_code' => (string) $order['order_code'],
			'amount_idr' => (int) $order['total_amount_idr'],
			'channel' => $channel,
			'buyer_name' => $buyerName,
			'buyer_email' => $buyerEmail,
			'callback_url' => $this->baseUrl . '/api/webhooks/syncpay',
			'return_url' => $this->baseUrl . '/order/' . rawurlencode((string) $order['order_code']),
			'expires_at' => $holdExpiresAt,
		);

		$chargeOk = false;
		$charge = null;
		$chargeError = 'gateway_unavailable';
		$chargeHttpStatus = 502;

		try
		{
			$gwResp = $this->gateway->createCharge($orderPayload, $correlationId);
			if (is_array($gwResp)
				&& ! empty($gwResp['ok'])
				&& isset($gwResp['charge'])
				&& is_array($gwResp['charge'])
				&& ! empty($gwResp['charge']['charge_id']))
			{
				$chargeOk = true;
				$charge = $gwResp['charge'];
			}
			else
			{
				$gwErr = isset($gwResp['error']) ? (string) $gwResp['error'] : 'gateway_charge_failed';
				$chargeError = ($gwErr !== '') ? $gwErr : 'gateway_charge_failed';
				$gwCode = isset($gwResp['http_status']) ? (int) $gwResp['http_status'] : 0;
				$chargeHttpStatus = ($gwCode >= 500) ? $gwCode : 502;
			}
		}
		catch (Throwable $e)
		{
			$chargeOk = false;
			$chargeError = $e->getMessage() !== '' ? $e->getMessage() : 'gateway_exception';
			$chargeHttpStatus = 502;
		}

		// TX2: persist payment_charge_id on success, or compensate (CANCELLED + restore held_quota) on failure.
		if ($chargeOk)
		{
			$stillHeld = false;
			$lockedOrder = null;
			try
			{
				$this->model->beginTransaction();
				$this->model->getTierByIdForUpdate($tierId);
				$lockedOrder = $this->model->getOrderByIdForUpdate((int) $order['id']);
				if ($lockedOrder !== null && $lockedOrder['status'] === 'HELD')
				{
					if ( ! $this->model->setOrderPaymentChargeId((int) $lockedOrder['id'], (string) $charge['charge_id']))
					{
						throw new RuntimeException('Failed updating payment_charge_id for HELD order.');
					}
					$stillHeld = true;
				}
				$this->model->commit();
			}
			catch (Throwable $e)
			{
				$this->model->rollback();
				return $this->fail(500, 'failed_saving_charge_id', $order);
			}

			if ( ! $stillHeld)
			{
				$latestOrder = ($lockedOrder !== null) ? $lockedOrder : $this->model->getOrderById((int) $order['id']);
				return $this->fail(409, 'order_no_longer_held', $latestOrder);
			}

			$updatedOrder = $this->model->getOrderById((int) $order['id']);
			$accessToken = $this->deriveOrderAccessToken($updatedOrder);

			return array(
				'ok' => true,
				'http_status' => 201,
				'order' => $updatedOrder,
				'charge' => $charge,
				'access_token' => $accessToken,
				'error' => null,
			);
		}

		$cancelledOrder = $this->releaseHoldOrderTx((int) $order['id'], $tierId, 'CANCELLED');
		return $this->fail($chargeHttpStatus, $chargeError, $cancelledOrder);
	}

	/**
	 * Reclaim expired HELD orders for a tier whose core_ticket_tiers row is ALREADY locked FOR UPDATE.
	 * Returns total seat quantity reclaimed.
	 */
	public function reclaimExpiredForTierLocked(int $tierId, string $nowSql): int
	{
		$expiredRows = $this->model->getExpiredHeldOrdersForTierForUpdate($tierId, $nowSql);
		if (count($expiredRows) === 0)
		{
			return 0;
		}

		$orderIds = array();
		$totalQty = 0;
		foreach ($expiredRows as $row)
		{
			$orderIds[] = (int) $row['id'];
			$totalQty += (int) $row['qty'];
		}

		$affected = $this->model->markOrdersExpiredByIds($orderIds);
		if ($affected !== count($orderIds))
		{
			throw new RuntimeException('Expired order count mismatch during reclaim.');
		}

		if ($totalQty > 0 && ! $this->model->decrementTierHeldQuota($tierId, $totalQty))
		{
			throw new RuntimeException('Guarded held_quota decrement failed during reclaim.');
		}

		return $totalQty;
	}

	/**
	 * Transaction wrapper for inline/CLI reclaim honoring global lock order.
	 */
	public function reclaimExpiredForTier(int $tierId, ?string $nowSql = null): int
	{
		$now = ($nowSql !== null) ? $nowSql : date('Y-m-d H:i:s');
		try
		{
			$this->model->beginTransaction();
			$tier = $this->model->getTierByIdForUpdate($tierId);
			if ($tier === null)
			{
				$this->model->rollback();
				return 0;
			}
			$reclaimed = $this->reclaimExpiredForTierLocked($tierId, $now);
			$this->model->commit();
			return $reclaimed;
		}
		catch (Throwable $e)
		{
			$this->model->rollback();
			throw $e;
		}
	}

	/**
	 * Inline sweep across all tiers that currently have expired HELD orders.
	 */
	public function reclaimAllExpired(?string $nowSql = null): int
	{
		$now = ($nowSql !== null) ? $nowSql : date('Y-m-d H:i:s');
		$tierIds = $this->model->getTierIdsWithExpiredHolds($now);
		$total = 0;
		foreach ($tierIds as $tierId)
		{
			$total += $this->reclaimExpiredForTier($tierId, $now);
		}
		return $total;
	}

	public function deriveOrderAccessToken(array $order): string
	{
		$orderCode = (string) ($order['order_code'] ?? '');
		$accessSalt = (string) ($order['access_salt'] ?? '');
		if ($orderCode === '' || $accessSalt === '' || $this->orderAccessSecret === '')
		{
			return '';
		}

		return HmacSigner::deriveOrderAccessToken($orderCode, $accessSalt, $this->orderAccessSecret);
	}

	/**
	 * Constant-time authorization check accepting either HttpOnly cookie token or ?k= HMAC token.
	 */
	public function authorizeOrderAccess(array $order, ?string $cookieToken, ?string $queryToken): bool
	{
		$orderCode = (string) ($order['order_code'] ?? '');
		$accessSalt = (string) ($order['access_salt'] ?? '');
		if ($orderCode === '' || $accessSalt === '' || $this->orderAccessSecret === '')
		{
			return false;
		}

		if ($cookieToken !== null && $cookieToken !== ''
			&& HmacSigner::verifyOrderAccessToken($orderCode, $accessSalt, $cookieToken, $this->orderAccessSecret))
		{
			return true;
		}

		if ($queryToken !== null && $queryToken !== ''
			&& HmacSigner::verifyOrderAccessToken($orderCode, $accessSalt, $queryToken, $this->orderAccessSecret))
		{
			return true;
		}

		return false;
	}

	/**
	 * Collect valid orders authorized by HttpOnly ts_order_* cookies, newest first.
	 *
	 * @param array<string,mixed> $cookies
	 * @return array<int,array<string,mixed>>
	 */
	public function getAuthorizedOrdersFromCookies(array $cookies, int $limit = 10): array
	{
		$candidates = array();
		foreach ($cookies as $name => $token)
		{
			if ( ! is_string($name) || ! is_string($token) || strpos($name, 'ts_order_') !== 0)
			{
				continue;
			}
			$code = substr($name, 9);
			if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $code) !== 1 || $token === '')
			{
				continue;
			}
			$candidates[$code] = $token;
		}

		if (count($candidates) === 0)
		{
			return array();
		}

		$found = array();
		foreach ($candidates as $code => $token)
		{
			$order = $this->model->getOrderWithDetailsByCode((string) $code);
			if ($order !== null && $this->authorizeOrderAccess($order, $token, null))
			{
				$found[] = $order;
			}
		}

		usort($found, function (array $a, array $b): int {
			return (int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0);
		});

		return ($limit > 0 && count($found) > $limit) ? array_slice($found, 0, $limit) : $found;
	}

	/**
	 * Reconcile an order against PaymentGatewaySeam (outside DB lock).
	 * Task 5 wires $onPaidFulfill to WebhookReceiverModule for PAID fulfillment/resume.
	 *
	 * @return array{ok:bool,http_status:int,order:?array,charge:?array,error:?string,action:string}
	 */
	public function reconcileOrder(string $orderCode, string $corrId, ?callable $onPaidFulfill = null): array
	{
		$order = $this->model->getOrderByCode($orderCode);
		if ($order === null)
		{
			return array(
				'ok' => false,
				'http_status' => 404,
				'order' => null,
				'charge' => null,
				'error' => 'order_not_found',
				'action' => 'none',
			);
		}

		if ($order['status'] === 'PAID')
		{
			return array(
				'ok' => true,
				'http_status' => 200,
				'order' => $order,
				'charge' => null,
				'error' => null,
				'action' => 'already_paid',
			);
		}

		$chargeId = trim((string) ($order['payment_charge_id'] ?? ''));
		if ($chargeId === '')
		{
			$nowSql = date('Y-m-d H:i:s');
			if ($order['status'] === 'HELD' && $order['hold_expires_at'] <= $nowSql)
			{
				$this->reclaimExpiredForTier((int) $order['tier_id'], $nowSql);
				$order = $this->model->getOrderByCode($orderCode);
			}
			return array(
				'ok' => false,
				'http_status' => 409,
				'order' => $order,
				'charge' => null,
				'error' => 'missing_charge_id',
				'action' => 'none',
			);
		}

		// External call strictly outside DB locks.
		try
		{
			$gwResp = $this->gateway->fetchChargeStatus($chargeId, $corrId);
		}
		catch (Throwable $e)
		{
			return array(
				'ok' => false,
				'http_status' => 502,
				'order' => $order,
				'charge' => null,
				'error' => $e->getMessage() !== '' ? $e->getMessage() : 'gateway_exception',
				'action' => 'none',
			);
		}

		if ( ! is_array($gwResp) || empty($gwResp['ok']) || ! isset($gwResp['charge']) || ! is_array($gwResp['charge']))
		{
			return array(
				'ok' => false,
				'http_status' => 502,
				'order' => $order,
				'charge' => null,
				'error' => isset($gwResp['error']) ? (string) $gwResp['error'] : 'gateway_unavailable',
				'action' => 'none',
			);
		}

		$charge = $gwResp['charge'];
		$chargeStatus = strtoupper(trim((string) ($charge['status'] ?? '')));

		if ($chargeStatus === 'PAID' || $chargeStatus === 'PAYMENT_PAID')
		{
			if ($onPaidFulfill !== null)
			{
				$fulfillResp = call_user_func($onPaidFulfill, $order, $charge, $corrId);
				$freshOrder = $this->model->getOrderByCode($orderCode);
				if (is_array($fulfillResp))
				{
					return array(
						'ok' => array_key_exists('ok', $fulfillResp) ? (bool) $fulfillResp['ok'] : true,
						'http_status' => isset($fulfillResp['http_status']) ? (int) $fulfillResp['http_status'] : 200,
						'order' => $freshOrder,
						'charge' => $charge,
						'error' => isset($fulfillResp['error']) ? $fulfillResp['error'] : null,
						'action' => isset($fulfillResp['action']) ? (string) $fulfillResp['action'] : 'fulfilled',
					);
				}

				return array(
					'ok' => true,
					'http_status' => 200,
					'order' => $freshOrder,
					'charge' => $charge,
					'error' => null,
					'action' => 'fulfilled',
				);
			}

			return array(
				'ok' => true,
				'http_status' => 202,
				'order' => $order,
				'charge' => $charge,
				'error' => null,
				'action' => 'paid_fulfillment_pending',
			);
		}

		if ($chargeStatus === 'FAILED' || $chargeStatus === 'PAYMENT_FAILED')
		{
			$updated = $this->releaseHoldOrderTx((int) $order['id'], (int) $order['tier_id'], 'CANCELLED');
			$changed = ($order['status'] === 'HELD' && $updated !== null && $updated['status'] === 'CANCELLED');
			return array(
				'ok' => true,
				'http_status' => 200,
				'order' => $updated,
				'charge' => $charge,
				'error' => null,
				'action' => $changed ? 'cancelled_released' : 'unchanged',
			);
		}

		if ($chargeStatus === 'EXPIRED' || $chargeStatus === 'PAYMENT_EXPIRED')
		{
			$updated = $this->releaseHoldOrderTx((int) $order['id'], (int) $order['tier_id'], 'EXPIRED');
			$changed = ($order['status'] === 'HELD' && $updated !== null && $updated['status'] === 'EXPIRED');
			return array(
				'ok' => true,
				'http_status' => 200,
				'order' => $updated,
				'charge' => $charge,
				'error' => null,
				'action' => $changed ? 'expired_released' : 'unchanged',
			);
		}

		$nowSql = date('Y-m-d H:i:s');
		if ($order['status'] === 'HELD' && $order['hold_expires_at'] <= $nowSql)
		{
			$this->reclaimExpiredForTier((int) $order['tier_id'], $nowSql);
			$order = $this->model->getOrderByCode($orderCode);
		}

		return array(
			'ok' => true,
			'http_status' => 200,
			'order' => $order,
			'charge' => $charge,
			'error' => null,
			'action' => 'pending',
		);
	}

	/**
	 * Release a HELD order to CANCELLED or EXPIRED honoring global lock order (tier -> order).
	 */
	private function releaseHoldOrderTx(int $orderId, int $tierId, string $targetStatus): ?array
	{
		try
		{
			$this->model->beginTransaction();
			$this->model->getTierByIdForUpdate($tierId);
			$lockedOrder = $this->model->getOrderByIdForUpdate($orderId);

			if ($lockedOrder !== null && $lockedOrder['status'] === 'HELD')
			{
				if ($this->model->updateOrderStatusIfCurrent($orderId, 'HELD', $targetStatus))
				{
					if ( ! $this->model->decrementTierHeldQuota($tierId, (int) $lockedOrder['qty']))
					{
						throw new RuntimeException('held_quota underflow guard triggered during release.');
					}
				}
			}

			$this->model->commit();
		}
		catch (Throwable $e)
		{
			$this->model->rollback();
			throw $e;
		}

		return $this->model->getOrderById($orderId);
	}

	/**
	 * @return array{ok:bool,http_status:int,order:?array,charge:?array,access_token:?string,error:?string}
	 */
	private function fail(int $httpStatus, string $error, ?array $order = null): array
	{
		return array(
			'ok' => false,
			'http_status' => $httpStatus,
			'order' => $order,
			'charge' => null,
			'access_token' => null,
			'error' => $error,
		);
	}
}
