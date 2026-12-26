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

if ( ! class_exists('Syncpay_model', false))
{
	$modelFile = dirname(__DIR__, 2) . '/models/Syncpay_model.php';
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

if ( ! class_exists('InternalHttpClient', false))
{
	require_once __DIR__ . '/InternalHttpClient.php';
}

if ( ! class_exists('LocalSignedHttpKernel', false))
{
	require_once __DIR__ . '/LocalSignedHttpKernel.php';
}

/**
 * Service 2 (SyncPay Gateway) charge engine and signed webhook dispatcher.
 * Strictly isolated to syncpay_* tables; communicates with Core exclusively via signed webhooks.
 */
class SyncPayEngine
{
	public const ALLOWED_CHANNELS = array('QRIS', 'VA_BCA', 'VA_MANDIRI', 'EWALLET');
	public const ALLOWED_OUTCOMES = array('PAID', 'FAILED', 'EXPIRED');
	public const ALLOWED_EVENTS = array('PAYMENT_PAID', 'PAYMENT_FAILED', 'PAYMENT_EXPIRED');

	/** @var Syncpay_model */
	private $model;

	/** @var InternalHttpClient */
	private $httpClient;

	/** @var string */
	private $webhookSecret;

	/** @var int */
	private $holdTtlMinutes;

	public function __construct(
		Syncpay_model $model,
		InternalHttpClient $httpClient,
		?string $webhookSecret = null,
		array $config = array()
	)
	{
		$this->model = $model;
		$this->httpClient = $httpClient;
		$this->webhookSecret = ($webhookSecret !== null)
			? $webhookSecret
			: (string) (function_exists('tiketsync_config') ? tiketsync_config('SYNCPAY_WEBHOOK_SECRET') : '');

		$ttlRaw = isset($config['hold_ttl_minutes'])
			? (int) $config['hold_ttl_minutes']
			: (int) (function_exists('tiketsync_config') ? tiketsync_config('HOLD_TTL_MINUTES') : 10);
		$this->holdTtlMinutes = max(1, min(120, $ttlRaw));
	}

	/**
	 * Register SyncPay internal REST routes on LocalSignedHttpKernel for Windows single-worker loopback.
	 */
	public static function registerLocalRoutes(LocalSignedHttpKernel $kernel, ?SyncPayEngine $engine = null): void
	{
		$resolved = ($engine !== null)
			? $engine
			: new self(new Syncpay_model(), new InternalHttpClient(null, $kernel));

		$kernel->registerRoute(
			'POST',
			'/syncpay/api/v1/charges',
			function (array $req) use ($resolved): array {
				$payload = is_array($req['json']) ? $req['json'] : null;
				if ($payload === null)
				{
					return array(
						'status' => 400,
						'json' => array('error' => 'invalid_json'),
						'hmac_status' => 'VALID',
						'idempotency_status' => 'NA',
					);
				}

				$corrId = trim((string) (HmacSigner::getHeader($req['headers'], 'X-Correlation-ID') ?? ($payload['correlation_id'] ?? '')));
				$res = $resolved->createOrGetCharge($payload, $corrId);
				if ( ! $res['ok'])
				{
					return array(
						'status' => (int) $res['http_status'],
						'json' => array('error' => (string) $res['error']),
						'hmac_status' => 'VALID',
						'idempotency_status' => 'NA',
					);
				}

				return array(
					'status' => (int) $res['http_status'],
					'json' => $res['charge'],
					'hmac_status' => 'VALID',
					'idempotency_status' => (string) ($res['idempotency_status'] ?? ($res['created'] ? 'NEW' : 'DUPLICATE')),
				);
			},
			array(
				'verify_hmac' => true,
				'source_service' => 'CORE',
				'target_service' => 'SYNCPAY',
				'protocol' => 'REST',
			)
		);

		$kernel->registerRoute(
			'GET',
			'/syncpay/api/v1/charges/{charge_id}',
			function (array $req) use ($resolved): array {
				$chargeId = (string) ($req['params']['charge_id'] ?? '');
				$charge = $resolved->getCharge($chargeId);
				if ($charge === null)
				{
					return array(
						'status' => 404,
						'json' => array('error' => 'charge_not_found'),
						'hmac_status' => 'VALID',
						'idempotency_status' => 'NA',
					);
				}

				return array(
					'status' => 200,
					'json' => $charge,
					'hmac_status' => 'VALID',
					'idempotency_status' => 'NA',
				);
			},
			array(
				'verify_hmac' => true,
				'source_service' => 'CORE',
				'target_service' => 'SYNCPAY',
				'protocol' => 'REST',
			)
		);
	}

	/**
	 * Idempotent charge creation keyed on external_order_code.
	 * Generates a 32-char lowercase hex (128-bit) charge_id.
	 */
	public function createOrGetCharge(array $payload, string $corrId): array
	{
		$externalOrderCode = trim((string) ($payload['external_order_code'] ?? ''));
		if ($externalOrderCode === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $externalOrderCode) !== 1)
		{
			return $this->fail(422, 'invalid_external_order_code');
		}

		$amountIdr = isset($payload['amount_idr']) ? (int) $payload['amount_idr'] : 0;
		if ($amountIdr <= 0)
		{
			return $this->fail(422, 'invalid_amount_idr');
		}

		$channel = strtoupper(trim((string) ($payload['channel'] ?? 'QRIS')));
		if ($channel === '')
		{
			$channel = 'QRIS';
		}
		if ( ! in_array($channel, self::ALLOWED_CHANNELS, true))
		{
			return $this->fail(422, 'invalid_channel');
		}

		$callbackUrl = trim((string) ($payload['callback_url'] ?? ''));
		if ( ! $this->isValidEndpointUrl($callbackUrl))
		{
			return $this->fail(422, 'invalid_callback_url');
		}

		$returnUrl = trim((string) ($payload['return_url'] ?? ''));
		if ( ! $this->isValidEndpointUrl($returnUrl))
		{
			return $this->fail(422, 'invalid_return_url');
		}

		$correlationId = trim($corrId);
		if ($correlationId === '')
		{
			$correlationId = 'corr-' . bin2hex(random_bytes(6));
		}
		$correlationId = substr($correlationId, 0, 64);

		$expiresAt = $this->resolveExpiresAt($payload['expires_at'] ?? null);

		$existing = $this->model->getChargeByExternalOrderCode($externalOrderCode);
		if ($existing !== null)
		{
			return array(
				'ok' => true,
				'http_status' => 200,
				'created' => false,
				'idempotency_status' => 'DUPLICATE',
				'charge' => $this->formatChargeResponse($existing),
				'error' => null,
			);
		}

		$chargeId = bin2hex(random_bytes(16));
		$artifacts = $this->buildChannelArtifacts($channel, $chargeId, $externalOrderCode, $amountIdr);

		try
		{
			$inserted = $this->model->insertCharge(array(
				'charge_id' => $chargeId,
				'external_order_code' => $externalOrderCode,
				'correlation_id' => $correlationId,
				'amount_idr' => $amountIdr,
				'channel' => $channel,
				'qris_payload' => $artifacts['qris_payload'],
				'va_number' => $artifacts['va_number'],
				'callback_url' => $callbackUrl,
				'return_url' => $returnUrl,
				'status' => 'PENDING',
				'expires_at' => $expiresAt,
				'paid_at' => null,
			));
		}
		catch (RuntimeException $e)
		{
			// Handle concurrent duplicate external_order_code race idempotently.
			if ((int) $e->getCode() === 1062)
			{
				$raced = $this->model->getChargeByExternalOrderCode($externalOrderCode);
				if ($raced !== null)
				{
					return array(
						'ok' => true,
						'http_status' => 200,
						'created' => false,
						'idempotency_status' => 'DUPLICATE',
						'charge' => $this->formatChargeResponse($raced),
						'error' => null,
					);
				}
			}
			return $this->fail(500, 'charge_insert_failed');
		}

		return array(
			'ok' => true,
			'http_status' => 201,
			'created' => true,
			'idempotency_status' => 'NEW',
			'charge' => $this->formatChargeResponse($inserted),
			'error' => null,
		);
	}

	public function getCharge(string $chargeId): ?array
	{
		$clean = strtolower(trim($chargeId));
		if (preg_match('/^[a-f0-9]{32}$/', $clean) !== 1)
		{
			return null;
		}

		$row = $this->model->getChargeById($clean);
		return ($row !== null) ? $this->formatChargeResponse($row) : null;
	}

	/**
	 * Allow buyer to switch channel (QRIS, VA_BCA, VA_MANDIRI, EWALLET) while PENDING.
	 */
	public function switchChannel(string $chargeId, string $channel): array
	{
		$cleanId = strtolower(trim($chargeId));
		$targetChannel = strtoupper(trim($channel));
		if ( ! in_array($targetChannel, self::ALLOWED_CHANNELS, true))
		{
			return array('ok' => false, 'http_status' => 422, 'charge' => null, 'error' => 'invalid_channel');
		}

		if (preg_match('/^[a-f0-9]{32}$/', $cleanId) !== 1)
		{
			return array('ok' => false, 'http_status' => 404, 'charge' => null, 'error' => 'charge_not_found');
		}

		$charge = $this->model->getChargeById($cleanId);
		if ($charge === null)
		{
			return array('ok' => false, 'http_status' => 404, 'charge' => null, 'error' => 'charge_not_found');
		}

		if ($charge['status'] !== 'PENDING')
		{
			return array(
				'ok' => false,
				'http_status' => 409,
				'charge' => $this->formatChargeResponse($charge),
				'error' => 'charge_not_pending',
			);
		}

		if ((string) $charge['channel'] === $targetChannel)
		{
			return array(
				'ok' => true,
				'http_status' => 200,
				'charge' => $this->formatChargeResponse($charge),
				'error' => null,
			);
		}

		$artifacts = $this->buildChannelArtifacts(
			$targetChannel,
			$cleanId,
			(string) $charge['external_order_code'],
			(int) $charge['amount_idr']
		);

		$updated = $this->model->updateChargeChannel(
			$cleanId,
			$targetChannel,
			$artifacts['qris_payload'],
			$artifacts['va_number']
		);

		$fresh = $this->model->getChargeById($cleanId);
		if ( ! $updated)
		{
			if ($fresh !== null && $fresh['status'] === 'PENDING' && (string) $fresh['channel'] === $targetChannel)
			{
				return array(
					'ok' => true,
					'http_status' => 200,
					'charge' => $this->formatChargeResponse($fresh),
					'error' => null,
				);
			}

			return array(
				'ok' => false,
				'http_status' => 409,
				'charge' => $fresh !== null ? $this->formatChargeResponse($fresh) : null,
				'error' => 'charge_not_pending',
			);
		}

		return array(
			'ok' => true,
			'http_status' => 200,
			'charge' => $this->formatChargeResponse($fresh),
			'error' => null,
		);
	}

	/**
	 * Atomically transition PENDING -> (PAID|FAILED|EXPIRED) and fire exactly 1 inline webhook.
	 * Dispatches ZERO webhooks when charge is no longer PENDING (returns 409 charge_not_pending).
	 */
	public function confirmCharge(string $chargeId, string $outcome, string $corrId = ''): array
	{
		$cleanId = strtolower(trim($chargeId));
		$targetStatus = strtoupper(trim($outcome));
		if ( ! in_array($targetStatus, self::ALLOWED_OUTCOMES, true))
		{
			return array('ok' => false, 'http_status' => 422, 'charge' => null, 'webhook' => null, 'error' => 'invalid_outcome');
		}

		if (preg_match('/^[a-f0-9]{32}$/', $cleanId) !== 1)
		{
			return array('ok' => false, 'http_status' => 404, 'charge' => null, 'webhook' => null, 'error' => 'charge_not_found');
		}

		$charge = $this->model->getChargeById($cleanId);
		if ($charge === null)
		{
			return array('ok' => false, 'http_status' => 404, 'charge' => null, 'webhook' => null, 'error' => 'charge_not_found');
		}

		if ($charge['status'] !== 'PENDING')
		{
			return array(
				'ok' => false,
				'http_status' => 409,
				'charge' => $this->formatChargeResponse($charge),
				'webhook' => null,
				'error' => 'charge_not_pending',
			);
		}

		$nowSql = date('Y-m-d H:i:s');
		$expiredRejection = ($targetStatus === 'PAID' && (string) $charge['expires_at'] <= $nowSql);
		$effectiveStatus = $expiredRejection ? 'EXPIRED' : $targetStatus;
		$paidAt = ($effectiveStatus === 'PAID') ? $nowSql : null;

		$transitioned = $this->model->transitionChargeStatus($cleanId, $effectiveStatus, $paidAt);
		$fresh = $this->model->getChargeById($cleanId);
		if ( ! $transitioned || $fresh === null)
		{
			return array(
				'ok' => false,
				'http_status' => 409,
				'charge' => $fresh !== null ? $this->formatChargeResponse($fresh) : null,
				'webhook' => null,
				'error' => 'charge_not_pending',
			);
		}

		if ($corrId !== '' && trim((string) $fresh['correlation_id']) === '')
		{
			$fresh['correlation_id'] = substr(trim($corrId), 0, 64);
		}

		$eventType = 'PAYMENT_' . $effectiveStatus;
		$webhook = $this->dispatchWebhook($fresh, $eventType, false, 1);

		if ($expiredRejection)
		{
			return array(
				'ok' => false,
				'http_status' => 409,
				'charge' => $this->formatChargeResponse($fresh),
				'webhook' => $webhook,
				'error' => 'charge_expired',
			);
		}

		return array(
			'ok' => true,
			'http_status' => 200,
			'charge' => $this->formatChargeResponse($fresh),
			'webhook' => $webhook,
			'error' => null,
		);
	}

	/**
	 * Backend auto-settlement evaluator called by Syncpay::pay_status().
	 * Expires charges past expires_at, or settles PENDING charges to PAID once elapsed >= $delaySeconds.
	 */
	public function autoSettleIfReady(string $chargeId, int $delaySeconds = 5): array
	{
		$cleanId = strtolower(trim($chargeId));
		if (preg_match('/^[a-f0-9]{32}$/', $cleanId) !== 1)
		{
			return array(
				'ok' => false,
				'http_status' => 404,
				'charge' => null,
				'remaining_verify_seconds' => 0,
				'error' => 'charge_not_found',
			);
		}

		$charge = $this->model->getChargeById($cleanId);
		if ($charge === null)
		{
			return array(
				'ok' => false,
				'http_status' => 404,
				'charge' => null,
				'remaining_verify_seconds' => 0,
				'error' => 'charge_not_found',
			);
		}

		if ($charge['status'] !== 'PENDING')
		{
			return array(
				'ok' => true,
				'http_status' => 200,
				'charge' => $this->formatChargeResponse($charge),
				'remaining_verify_seconds' => 0,
				'error' => null,
			);
		}

		$nowTs = time();
		$nowSql = date('Y-m-d H:i:s', $nowTs);
		if ((string) $charge['expires_at'] <= $nowSql)
		{
			$res = $this->confirmCharge($cleanId, 'EXPIRED', (string) $charge['correlation_id']);
			$fresh = $this->model->getChargeById($cleanId);
			return array(
				'ok' => true,
				'http_status' => 200,
				'charge' => $fresh !== null ? $this->formatChargeResponse($fresh) : ($res['charge'] ?? $this->formatChargeResponse($charge)),
				'remaining_verify_seconds' => 0,
				'error' => null,
			);
		}

		$effectiveDelay = max(1, $delaySeconds);
		$createdTs = strtotime((string) ($charge['created_at'] ?? ''));
		$elapsed = ($createdTs !== false) ? max(0, $nowTs - $createdTs) : $effectiveDelay;

		if ($elapsed >= $effectiveDelay)
		{
			$res = $this->confirmCharge($cleanId, 'PAID', (string) $charge['correlation_id']);
			$fresh = $this->model->getChargeById($cleanId);
			return array(
				'ok' => true,
				'http_status' => 200,
				'charge' => $fresh !== null ? $this->formatChargeResponse($fresh) : ($res['charge'] ?? $this->formatChargeResponse($charge)),
				'remaining_verify_seconds' => 0,
				'error' => null,
			);
		}

		return array(
			'ok' => true,
			'http_status' => 200,
			'charge' => $this->formatChargeResponse($charge),
			'remaining_verify_seconds' => max(1, $effectiveDelay - $elapsed),
			'error' => null,
		);
	}

	/**
	 * Sign and dispatch a SyncPay -> Core webhook, persisting delivery telemetry in syncpay_webhook_deliveries.
	 */
	public function dispatchWebhook(array $charge, string $eventType, bool $tamperSignature = false, int $attempt = 1): array
	{
		$normalizedEvent = strtoupper(trim($eventType));
		if ( ! in_array($normalizedEvent, self::ALLOWED_EVENTS, true))
		{
			throw new InvalidArgumentException('Unsupported webhook event type: ' . $eventType);
		}

		$outcome = substr($normalizedEvent, strlen('PAYMENT_'));
		$chargeId = (string) $charge['charge_id'];
		$idempotencyKey = 'pay_' . strtolower($outcome) . '_' . $chargeId;
		$targetUrl = (string) $charge['callback_url'];
		$attemptNum = max(1, $attempt);

		$payload = array(
			'event_type' => $normalizedEvent,
			'idempotency_key' => $idempotencyKey,
			'charge_id' => $chargeId,
			'external_order_code' => (string) $charge['external_order_code'],
			'correlation_id' => (string) $charge['correlation_id'],
			'amount_idr' => (int) $charge['amount_idr'],
			'channel' => (string) $charge['channel'],
			'status' => $outcome,
			'paid_at' => $charge['paid_at'],
			'occurred_at' => date('Y-m-d H:i:s'),
		);

		$encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		$rawBody = ($encoded === false) ? '{}' : $encoded;

		list($callbackBaseUrl, $callbackPath) = $this->splitCallbackUrl($targetUrl);

		$timestamp = time();
		$signed = HmacSigner::signRequest('POST', $callbackPath, $rawBody, $this->webhookSecret, $timestamp);
		$signatureSent = $signed['signature'];
		if ($tamperSignature)
		{
			$signatureSent = $this->flipOneHexChar($signatureSent);
		}

		$opts = array(
			'secret' => $this->webhookSecret,
			'protocol' => 'WEBHOOK',
			'correlation_id' => (string) $charge['correlation_id'],
			'idempotency_key' => $idempotencyKey,
			'timestamp' => $signed['timestamp'],
			'raw_body' => $rawBody,
			'headers' => array(
				'X-Service-Signature' => $signatureSent,
				'X-Event-Type' => $normalizedEvent,
				'X-Attempt-Number' => (string) $attemptNum,
			),
		);
		if ($callbackBaseUrl !== '')
		{
			$opts['base_url'] = $callbackBaseUrl;
		}

		$resp = $this->httpClient->request(
			'SYNCPAY',
			'CORE',
			'POST',
			$callbackPath,
			$payload,
			$opts
		);

		$httpStatus = (int) ($resp['status'] ?? 0);
		$respBody = (string) ($resp['body'] ?? '');
		$respErr = $resp['error'] ?? null;
		$latencyMs = max(0, (int) ($resp['latency_ms'] ?? 0));

		$snippetSource = ($respBody !== '') ? $respBody : (string) ($respErr ?? '');
		$responseSnippet = EaiTelemetryModule::sanitizeString($snippetSource);

		$deliveryId = $this->model->insertWebhookDelivery(array(
			'charge_id' => $chargeId,
			'event_type' => $normalizedEvent,
			'idempotency_key' => $idempotencyKey,
			'target_url' => substr($targetUrl, 0, 255),
			'http_status' => $httpStatus > 0 ? $httpStatus : null,
			'signature_sent' => $signatureSent,
			'is_tampered_test' => $tamperSignature ? 1 : 0,
			'attempt_number' => $attemptNum,
			'response_snippet' => $responseSnippet !== '' ? $responseSnippet : null,
			'latency_ms' => $latencyMs,
		));

		return array(
			'delivery_id' => $deliveryId,
			'charge_id' => $chargeId,
			'event_type' => $normalizedEvent,
			'idempotency_key' => $idempotencyKey,
			'target_url' => $targetUrl,
			'http_status' => $httpStatus,
			'signature_sent' => $signatureSent,
			'is_tampered_test' => $tamperSignature ? 1 : 0,
			'attempt_number' => $attemptNum,
			'response_body' => $respBody,
			'response_json' => isset($resp['json']) && is_array($resp['json']) ? $resp['json'] : null,
			'latency_ms' => $latencyMs,
			'error' => $respErr,
			'transport' => (string) ($resp['transport'] ?? ''),
		);
	}

	private function formatChargeResponse(array $row): array
	{
		$chargeId = (string) $row['charge_id'];
		return array(
			'charge_id' => $chargeId,
			'external_order_code' => (string) $row['external_order_code'],
			'correlation_id' => (string) $row['correlation_id'],
			'amount_idr' => (int) $row['amount_idr'],
			'channel' => (string) $row['channel'],
			'qris_payload' => $row['qris_payload'],
			'va_number' => $row['va_number'],
			'status' => (string) $row['status'],
			'expires_at' => (string) $row['expires_at'],
			'paid_at' => $row['paid_at'],
			'checkout_url' => '/syncpay/pay/' . $chargeId,
		);
	}

	/**
	 * @return array{qris_payload:?string,va_number:?string}
	 */
	private function buildChannelArtifacts(string $channel, string $chargeId, string $orderCode, int $amountIdr): array
	{
		$hashDigits = preg_replace('/[^0-9]/', '', hash('sha256', $chargeId));
		$suffix = substr(str_pad($hashDigits, 16, '0'), 0, 11);

		if ($channel === 'VA_BCA')
		{
			return array('qris_payload' => null, 'va_number' => '88010' . $suffix);
		}
		if ($channel === 'VA_MANDIRI')
		{
			return array('qris_payload' => null, 'va_number' => '89020' . $suffix);
		}
		if ($channel === 'EWALLET')
		{
			return array(
				'qris_payload' => $this->buildQrisPayload($chargeId, $orderCode, $amountIdr),
				'va_number' => '0812' . substr($suffix, 0, 8),
			);
		}

		return array(
			'qris_payload' => $this->buildQrisPayload($chargeId, $orderCode, $amountIdr),
			'va_number' => null,
		);
	}

	/**
	 * Build an illustrative offline EMVCo-style dynamic QRIS string with valid CRC-16/CCITT-FALSE.
	 */
	private function buildQrisPayload(string $chargeId, string $orderCode, int $amountIdr): string
	{
		$merchantInfo = $this->tlv('00', 'ID.TIKETSYNC.SANDBOX')
			. $this->tlv('01', strtoupper(substr($chargeId, 0, 16)));
		$additional = $this->tlv('01', substr($orderCode, 0, 25));

		$body = $this->tlv('00', '01')
			. $this->tlv('01', '12')
			. $this->tlv('26', $merchantInfo)
			. $this->tlv('52', '7922')
			. $this->tlv('53', '360')
			. $this->tlv('54', (string) $amountIdr)
			. $this->tlv('58', 'ID')
			. $this->tlv('59', 'TiketSync')
			. $this->tlv('60', 'JAKARTA')
			. $this->tlv('62', $additional)
			. '6304';

		return $body . $this->crc16CcittFalse($body);
	}

	private function tlv(string $tag, string $value): string
	{
		return $tag . str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT) . $value;
	}

	private function crc16CcittFalse(string $input): string
	{
		$crc = 0xFFFF;
		$len = strlen($input);
		for ($i = 0; $i < $len; $i++)
		{
			$crc ^= (ord($input[$i]) << 8);
			for ($bit = 0; $bit < 8; $bit++)
			{
				if (($crc & 0x8000) !== 0)
				{
					$crc = (($crc << 1) ^ 0x1021) & 0xFFFF;
				}
				else
				{
					$crc = ($crc << 1) & 0xFFFF;
				}
			}
		}

		return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
	}

	/**
	 * @return array{0:string,1:string} [baseUrl, normalizedPathAndQuery]
	 */
	private function splitCallbackUrl(string $callbackUrl): array
	{
		$trimmed = trim($callbackUrl);
		if (preg_match('#^(https?)://([^/]+)(/.*)?$#i', $trimmed, $m) === 1)
		{
			$base = strtolower($m[1]) . '://' . $m[2];
			$rawPath = isset($m[3]) && $m[3] !== '' ? $m[3] : '/';
			$normalized = HmacSigner::normalizePathAndQuery($rawPath);

			// Separate any subfolder mount prefix (e.g. /TiketSync) from the canonical service route
			// so curl hits the full URL while LocalSignedHttpKernel and CI3 uri_string() HMAC match.
			if (preg_match('#^/(?:api|syncpay/api|gate/api)(?:/|\?|$)#', $normalized) !== 1
				&& preg_match('#^(.+?)(/(?:api|syncpay/api|gate/api)(?:/|\?|$).*)$#', $normalized, $pm) === 1)
			{
				$base .= rtrim($pm[1], '/');
				$normalized = $pm[2];
			}

			return array($base, $normalized);
		}

		return array('', HmacSigner::normalizePathAndQuery($trimmed));
	}

	private function flipOneHexChar(string $hex): string
	{
		if ($hex === '')
		{
			return '0';
		}
		$last = strtolower($hex[strlen($hex) - 1]);
		$replacement = ($last === '0') ? '1' : '0';
		return substr($hex, 0, -1) . $replacement;
	}

	private function isValidEndpointUrl(string $url): bool
	{
		if ($url === '' || strlen($url) > 255)
		{
			return false;
		}
		if ($url[0] === '/')
		{
			return strlen($url) === 1 || $url[1] !== '/';
		}
		if (preg_match('#^https?://#i', $url) !== 1 || filter_var($url, FILTER_VALIDATE_URL) === false)
		{
			return false;
		}
		// Prevent SSRF / signed-webhook exfiltration: allow only loopback, configured base origins, or current request host
		$targetHost = strtolower((string) parse_url($url, PHP_URL_HOST));
		if ($targetHost === '')
		{
			return false;
		}
		$allowed = array('127.0.0.1', 'localhost', '::1');
		foreach (array('INTERNAL_BASE_URL', 'APP_BASE_URL') as $cfgKey)
		{
			$cfgVal = function_exists('tiketsync_config') ? trim((string) tiketsync_config($cfgKey, '')) : '';
			if ($cfgVal !== '')
			{
				$h = strtolower((string) parse_url($cfgVal, PHP_URL_HOST));
				if ($h !== '')
				{
					$allowed[] = $h;
				}
			}
		}
		if ( ! empty($_SERVER['HTTP_HOST']))
		{
			$reqHost = strtolower(trim((string) preg_replace('/:\d+$/', '', (string) $_SERVER['HTTP_HOST'])));
			if ($reqHost !== '')
			{
				$allowed[] = trim($reqHost, '[]');
			}
		}
		return in_array(trim($targetHost, '[]'), $allowed, true);
	}

	/**
	 * @param mixed $rawExpiresAt
	 */
	private function resolveExpiresAt($rawExpiresAt): string
	{
		if (is_string($rawExpiresAt) && trim($rawExpiresAt) !== '')
		{
			$ts = strtotime(trim($rawExpiresAt));
			if ($ts !== false)
			{
				return date('Y-m-d H:i:s', $ts);
			}
		}

		return date('Y-m-d H:i:s', time() + ($this->holdTtlMinutes * 60));
	}

	private function fail(int $status, string $error): array
	{
		return array(
			'ok' => false,
			'http_status' => $status,
			'created' => false,
			'idempotency_status' => 'NA',
			'charge' => null,
			'error' => $error,
		);
	}
}
