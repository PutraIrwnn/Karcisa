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

if ( ! class_exists('Gate_model', false))
{
	$modelFile = dirname(__DIR__, 2) . '/models/Gate_model.php';
	if (is_file($modelFile))
	{
		require_once $modelFile;
	}
}

if ( ! class_exists('PureSvgQr', false))
{
	require_once __DIR__ . '/PureSvgQr.php';
}

/**
 * Service 3 (Gate) ticket issuer & stateless TS1 HMAC-SHA256 signer/verifier.
 * APP_QR_SECRET is read exclusively inside Gate modules and never leaves Service 3.
 * Raw TS1.<32hex>.<64hex> tokens are never persisted to any database table.
 */
class TicketSignerModule
{
	/** @var Gate_model|null */
	private $model;

	/** @var string */
	private $qrSecret;

	/** @var bool */
	private $smtpEnabled;

	/** @var bool */
	private $waEnabled;

	public function __construct(?Gate_model $model = null, ?string $qrSecret = null, array $config = array())
	{
		$this->model = $model;
		$this->qrSecret = ($qrSecret !== null)
			? $qrSecret
			: (string) (function_exists('tiketsync_config') ? tiketsync_config('APP_QR_SECRET') : '');

		$smtpHost = (string) (function_exists('tiketsync_config') ? tiketsync_config('SMTP_HOST') : '');
		$waUrl = (string) (function_exists('tiketsync_config') ? tiketsync_config('WA_WEBHOOK_URL') : '');

		$this->smtpEnabled = array_key_exists('smtp_enabled', $config)
			? (bool) $config['smtp_enabled']
			: (trim($smtpHost) !== '');
		$this->waEnabled = array_key_exists('wa_enabled', $config)
			? (bool) $config['wa_enabled']
			: (trim($waUrl) !== '');
	}

	public static function generatePublicId(): string
	{
		return bin2hex(random_bytes(16));
	}

	/**
	 * Sign a 32-hex ticket_public_id into TS1.<32hex>.<64hex> (101 chars).
	 */
	public function signTicket(string $ticketPublicId): string
	{
		$cleanId = strtolower(trim($ticketPublicId));
		if (preg_match('/^[a-f0-9]{32}$/', $cleanId) !== 1)
		{
			throw new InvalidArgumentException('ticket_public_id must be 32 lowercase hex characters.');
		}
		if ($this->qrSecret === '')
		{
			throw new RuntimeException('APP_QR_SECRET is not configured.');
		}

		$sig = hash_hmac('sha256', 'TS1.' . $cleanId, $this->qrSecret);
		return 'TS1.' . $cleanId . '.' . $sig;
	}

	/**
	 * Constant-time TS1 HMAC verification.
	 *
	 * @return array{ok:bool,ticket_public_id:?string,reason:string}
	 */
	public function verifyToken(string $rawToken): array
	{
		$token = trim($rawToken);
		if ($this->qrSecret === '' || preg_match('/^TS1\.([a-f0-9]{32})\.([a-f0-9]{64})$/', $token, $m) !== 1)
		{
			return array(
				'ok' => false,
				'ticket_public_id' => null,
				'reason' => 'INVALID_SIGNATURE',
			);
		}

		$ticketPublicId = $m[1];
		$providedSig = $m[2];
		$expectedSig = hash_hmac('sha256', 'TS1.' . $ticketPublicId, $this->qrSecret);

		if ( ! hash_equals($expectedSig, $providedSig))
		{
			return array(
				'ok' => false,
				'ticket_public_id' => null,
				'reason' => 'INVALID_SIGNATURE',
			);
		}

		return array(
			'ok' => true,
			'ticket_public_id' => $ticketPublicId,
			'reason' => 'ok',
		);
	}

	public function renderQrSvg(string $ticketPublicId, int $size = 220, int $quietZone = 4): string
	{
		return PureSvgQr::render($this->signTicket($ticketPublicId), $size, $quietZone);
	}

	/**
	 * Idempotently issue N tickets for a paid order and write metadata-only outbox messages.
	 * IN_APP_MAILBOX is marked SENT synchronously; SMTP_EMAIL / WA_WEBHOOK are queued PENDING when configured.
	 *
	 * @return array{ok:bool,http_status:int,created:bool,idempotency_status:string,issued_count:int,tickets:array,error:?string}
	 */
	public function issueTicketsForOrder(array $orderPayload, string $corrId): array
	{
		$model = $this->requireModel();

		$orderCode = trim((string) ($orderPayload['order_code'] ?? ''));
		$qty = (int) ($orderPayload['qty'] ?? 0);
		$eventRef = trim((string) ($orderPayload['event_ref'] ?? ''));
		$eventTitle = trim((string) ($orderPayload['event_title_snapshot'] ?? ($orderPayload['event_title'] ?? $eventRef)));
		$eventDate = trim((string) ($orderPayload['event_date'] ?? ''));
		$venue = trim((string) ($orderPayload['venue'] ?? ''));
		$tierName = trim((string) ($orderPayload['tier_name_snapshot'] ?? ($orderPayload['tier_name'] ?? 'Tiket')));
		$totalAmountIdr = max(0, (int) ($orderPayload['total_amount_idr'] ?? 0));
		$paidAt = trim((string) ($orderPayload['paid_at'] ?? ''));
		$holderName = trim((string) ($orderPayload['holder_name'] ?? ($orderPayload['buyer_name'] ?? '')));
		$holderEmail = trim((string) ($orderPayload['holder_email'] ?? ($orderPayload['buyer_email'] ?? '')));
		$holderPhone = trim((string) ($orderPayload['holder_phone'] ?? ($orderPayload['buyer_phone'] ?? '')));
		$deliveryChannel = strtoupper(trim((string) ($orderPayload['delivery_channel'] ?? '')));
		$ticketUrl = trim((string) ($orderPayload['ticket_url'] ?? ''));

		if ($orderCode === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $orderCode) !== 1)
		{
			return $this->fail(422, 'invalid_order_code');
		}
		if ($qty < 1 || $qty > 20)
		{
			return $this->fail(422, 'invalid_qty');
		}
		if ($eventRef === '' || strlen($eventRef) > 64)
		{
			return $this->fail(422, 'invalid_event_ref');
		}
		if ($holderName === '' || $holderEmail === '')
		{
			return $this->fail(422, 'invalid_holder');
		}

		$correlationId = trim($corrId);
		if ($correlationId === '')
		{
			$correlationId = 'corr-' . bin2hex(random_bytes(6));
		}
		$correlationId = substr($correlationId, 0, 64);

		$nowSql = date('Y-m-d H:i:s');
		$insertedAny = false;

		try
		{
			$model->beginTransaction();

			for ($idx = 1; $idx <= $qty; $idx++)
			{
				try
				{
					$model->insertTicket(array(
						'ticket_public_id' => self::generatePublicId(),
						'order_code' => $orderCode,
						'ticket_index' => $idx,
						'event_ref' => $eventRef,
						'event_title_snapshot' => substr($eventTitle, 0, 160),
						'tier_name_snapshot' => substr($tierName, 0, 80),
						'holder_name' => substr($holderName, 0, 120),
						'holder_email' => substr($holderEmail, 0, 160),
						'holder_phone' => $holderPhone !== '' ? substr($holderPhone, 0, 32) : null,
						'correlation_id' => $correlationId,
						'status' => 'ISSUED',
					));
					$insertedAny = true;
				}
				catch (RuntimeException $e)
				{
					if ((int) $e->getCode() !== 1062)
					{
						throw $e;
					}
				}
			}

			$tickets = $model->getTicketsByOrderCode($orderCode);
			$publicIds = array();
			foreach ($tickets as $t)
			{
				$publicIds[] = (string) $t['ticket_public_id'];
			}

			// Metadata ONLY — zero TS1 tokens or SVG payloads persisted in gate_outbox_messages.
			$metadata = array(
				'order_code' => $orderCode,
				'event_ref' => $eventRef,
				'event_title' => $eventTitle,
				'event_date' => $eventDate,
				'venue' => substr($venue, 0, 160),
				'tier_name' => $tierName,
				'holder_name' => $holderName,
				'qty' => count($tickets),
				'total_amount_idr' => $totalAmountIdr,
				'paid_at' => $paidAt !== '' ? $paidAt : $nowSql,
				'ticket_public_ids' => $publicIds,
				'delivery_channel' => in_array($deliveryChannel, array('EMAIL', 'WHATSAPP'), true) ? $deliveryChannel : 'ALL',
				'issued_at' => $nowSql,
			);
			if ($ticketUrl !== '' && preg_match('#^https?://#i', $ticketUrl) === 1)
			{
				$metadata['ticket_url'] = $ticketUrl;
			}
			$payloadJson = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			if ($payloadJson === false)
			{
				$payloadJson = '{}';
			}

			$subject = 'E-Tiket ' . substr($eventTitle, 0, 120) . ' (' . $orderCode . ')';

			// 1. Always-on In-App Mailbox (marked SENT synchronously — auto-saved in web)
			$this->insertOutboxIgnoreDup($model, array(
				'order_code' => $orderCode,
				'channel' => 'IN_APP_MAILBOX',
				'correlation_id' => $correlationId,
				'recipient' => $holderEmail,
				'subject' => $subject,
				'payload_json' => $payloadJson,
				'status' => 'SENT',
				'attempts' => 1,
				'max_attempts' => 3,
				'next_retry_at' => null,
				'sent_at' => $nowSql,
			));

			$wantSmtp = ($deliveryChannel === '' || $deliveryChannel === 'EMAIL');
			$wantWa = ($deliveryChannel === '' || $deliveryChannel === 'WHATSAPP');

			// 2. Optional SMTP Email (queued PENDING when chosen & SMTP_HOST configured)
			if ($wantSmtp && $this->smtpEnabled && $holderEmail !== '')
			{
				$this->insertOutboxIgnoreDup($model, array(
					'order_code' => $orderCode,
					'channel' => 'SMTP_EMAIL',
					'correlation_id' => $correlationId,
					'recipient' => $holderEmail,
					'subject' => $subject,
					'payload_json' => $payloadJson,
					'status' => 'PENDING',
					'attempts' => 0,
					'max_attempts' => 3,
					'next_retry_at' => $nowSql,
					'sent_at' => null,
				));
			}

			// 3. Optional WhatsApp Webhook (queued PENDING when chosen & WA_WEBHOOK_URL configured & phone present)
			if ($wantWa && $this->waEnabled && $holderPhone !== '')
			{
				$this->insertOutboxIgnoreDup($model, array(
					'order_code' => $orderCode,
					'channel' => 'WA_WEBHOOK',
					'correlation_id' => $correlationId,
					'recipient' => $holderPhone,
					'subject' => $subject,
					'payload_json' => $payloadJson,
					'status' => 'PENDING',
					'attempts' => 0,
					'max_attempts' => 3,
					'next_retry_at' => $nowSql,
					'sent_at' => null,
				));
			}

			$model->commit();
		}
		catch (Throwable $e)
		{
			$model->rollback();
			return $this->fail(500, 'ticket_issuance_failed');
		}

		$issued = $this->getTicketsWithSignedTokens($orderCode);

		return array(
			'ok' => true,
			'http_status' => $insertedAny ? 201 : 200,
			'created' => $insertedAny,
			'idempotency_status' => $insertedAny ? 'NEW' : 'DUPLICATE',
			'issued_count' => count($issued),
			'tickets' => $issued,
			'error' => null,
		);
	}

	/**
	 * Fetch tickets for an order with freshly signed in-memory qr_token values.
	 */
	public function getTicketsWithSignedTokens(string $orderCode): array
	{
		$model = $this->requireModel();
		$rows = $model->getTicketsByOrderCode($orderCode);
		foreach ($rows as &$row)
		{
			$row['qr_token'] = $this->signTicket((string) $row['ticket_public_id']);
		}
		unset($row);

		return $rows;
	}

	private function insertOutboxIgnoreDup(Gate_model $model, array $data): void
	{
		try
		{
			$model->insertOutboxMessage($data);
		}
		catch (RuntimeException $e)
		{
			if ((int) $e->getCode() !== 1062)
			{
				throw $e;
			}
		}
	}

	private function requireModel(): Gate_model
	{
		if ($this->model === null)
		{
			throw new RuntimeException('Gate_model is required for persistence operations.');
		}
		return $this->model;
	}

	private function fail(int $status, string $error): array
	{
		return array(
			'ok' => false,
			'http_status' => $status,
			'created' => false,
			'idempotency_status' => 'NA',
			'issued_count' => 0,
			'tickets' => array(),
			'error' => $error,
		);
	}
}
