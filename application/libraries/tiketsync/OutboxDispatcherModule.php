<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

if ( ! class_exists('Gate_model', false))
{
	$modelFile = dirname(__DIR__, 2) . '/models/Gate_model.php';
	if (is_file($modelFile))
	{
		require_once $modelFile;
	}
}

if ( ! class_exists('EaiTelemetryModule', false))
{
	require_once __DIR__ . '/EaiTelemetryModule.php';
}

if ( ! interface_exists('NotificationChannelSeam', false))
{
	require_once __DIR__ . '/NotificationChannelSeam.php';
}

if ( ! class_exists('InAppMailboxAdapter', false))
{
	require_once __DIR__ . '/InAppMailboxAdapter.php';
}

if ( ! class_exists('SmtpEmailAdapter', false))
{
	require_once __DIR__ . '/SmtpEmailAdapter.php';
}

if ( ! class_exists('WhatsAppWebhookAdapter', false))
{
	require_once __DIR__ . '/WhatsAppWebhookAdapter.php';
}

/**
 * Atomic row-leased transactional outbox dispatcher for Gate notifications.
 * Uses locked_until + claim_token to prevent duplicate sends across concurrent workers.
 * Retry backoff: 10s -> 30s -> 120s -> FAILED (max 3 attempts).
 */
class OutboxDispatcherModule
{
	private const BACKOFF_SECONDS = array(
		1 => 10,
		2 => 30,
		3 => 120,
	);

	/** @var Gate_model */
	private $model;

	/** @var EaiTelemetryModule|null */
	private $telemetry;

	/** @var array<string,NotificationChannelSeam> */
	private $adapters;

	/** @var int */
	private $leaseSeconds;

	/**
	 * @param array<string,NotificationChannelSeam> $adapters
	 */
	public function __construct(
		Gate_model $model,
		?EaiTelemetryModule $telemetry = null,
		array $adapters = array(),
		?TicketSignerModule $signer = null,
		int $leaseSeconds = 30
	)
	{
		$this->model = $model;
		$this->telemetry = $telemetry;
		$this->leaseSeconds = max(5, $leaseSeconds);

		$this->adapters = array(
			'IN_APP_MAILBOX' => new InAppMailboxAdapter(),
			'SMTP_EMAIL' => new SmtpEmailAdapter($signer),
			'WA_WEBHOOK' => new WhatsAppWebhookAdapter($signer),
		);
		foreach ($adapters as $channel => $adapter)
		{
			if ($adapter instanceof NotificationChannelSeam)
			{
				$this->adapters[strtoupper((string) $channel)] = $adapter;
			}
		}
	}

	/**
	 * Atomically lease and dispatch up to $limit due outbox rows (1 row at a time).
	 *
	 * @return array{processed:int,sent:int,failed:int,skipped:int,items:array}
	 */
	public function dispatchPending(int $limit = 1, array $context = array()): array
	{
		$targetLimit = max(1, min(50, $limit));
		$summary = array(
			'processed' => 0,
			'sent' => 0,
			'failed' => 0,
			'skipped' => 0,
			'items' => array(),
		);

		$attemptedIds = array();
		for ($i = 0; $i < $targetLimit; $i++)
		{
			$nowTs = time();
			$nowSql = date('Y-m-d H:i:s', $nowTs);
			$candidates = $this->model->getDueOutboxIds($nowSql, 10);

			$claimedRow = null;
			$claimToken = '';
			foreach ($candidates as $candidateId)
			{
				if (isset($attemptedIds[$candidateId]))
				{
					continue;
				}
				$attemptedIds[$candidateId] = true;

				$token = bin2hex(random_bytes(16));
				$lockedUntil = date('Y-m-d H:i:s', $nowTs + $this->leaseSeconds);
				if ($this->model->claimOutboxMessage($candidateId, $token, $nowSql, $lockedUntil))
				{
					$row = $this->model->getOutboxMessageById($candidateId);
					if ($row !== null && $row['claim_token'] === $token)
					{
						$claimedRow = $row;
						$claimToken = $token;
						break;
					}
				}
				$summary['skipped']++;
			}

			if ($claimedRow === null)
			{
				break;
			}

			$summary['processed']++;
			$id = (int) $claimedRow['id'];
			$channel = strtoupper((string) $claimedRow['channel']);
			$corrId = (string) ($claimedRow['correlation_id'] ?? '');
			$start = microtime(true);

			$adapter = isset($this->adapters[$channel]) ? $this->adapters[$channel] : null;
			if ($adapter === null)
			{
				$res = array('ok' => false, 'http_status' => 500, 'error' => 'unknown_channel_' . $channel);
			}
			else
			{
				try
				{
					$res = $adapter->send($claimedRow, $context);
				}
				catch (Throwable $e)
				{
					$res = array('ok' => false, 'http_status' => 502, 'error' => $e->getMessage());
				}
			}

			$latencyMs = (int) round((microtime(true) - $start) * 1000);
			$newAttempts = (int) $claimedRow['attempts'] + 1;
			$maxAttempts = max(1, (int) $claimedRow['max_attempts']);
			$ok = ! empty($res['ok']);
			$httpStatus = (int) ($res['http_status'] ?? ($ok ? 200 : 502));
			$rawError = (string) ($res['error'] ?? '');

			if ($ok)
			{
				$sentAt = date('Y-m-d H:i:s');
				$updated = $this->model->markOutboxSentWithToken($id, $claimToken, $newAttempts, $sentAt);
				$finalStatus = 'SENT';
				if ($updated)
				{
					$summary['sent']++;
				}
			}
			else
			{
				$cleanError = EaiTelemetryModule::sanitizeString($rawError !== '' ? $rawError : 'delivery_failed');
				if ($newAttempts >= $maxAttempts)
				{
					$finalStatus = 'FAILED';
					$nextRetryAt = null;
				}
				else
				{
					$finalStatus = 'RETRYING';
					$delay = isset(self::BACKOFF_SECONDS[$newAttempts]) ? self::BACKOFF_SECONDS[$newAttempts] : 120;
					$nextRetryAt = date('Y-m-d H:i:s', time() + $delay);
				}
				$updated = $this->model->markOutboxFailureWithToken($id, $claimToken, $finalStatus, $newAttempts, $nextRetryAt, $cleanError);
				if ($updated)
				{
					$summary['failed']++;
				}
			}

			if ($this->telemetry !== null)
			{
				$this->telemetry->recordHop(array(
					'correlation_id' => $corrId,
					'source_service' => 'OUTBOX',
					'target_service' => $channel,
					'protocol' => 'OUTBOX',
					'http_method' => 'POST',
					'endpoint' => '/outbox/' . strtolower($channel),
					'http_status' => $httpStatus,
					'hmac_status' => 'NA',
					'idempotency_status' => ($newAttempts === 1) ? 'NEW' : 'DUPLICATE',
					'latency_ms' => $latencyMs,
					'payload_summary' => array(
						'order_code' => (string) $claimedRow['order_code'],
						'channel' => $channel,
						'status' => $finalStatus,
						'attempts' => $newAttempts,
						'error' => $ok ? null : EaiTelemetryModule::sanitizeString($rawError),
					),
				));
			}

			$summary['items'][] = array(
				'id' => $id,
				'order_code' => (string) $claimedRow['order_code'],
				'channel' => $channel,
				'status' => $finalStatus,
				'attempts' => $newAttempts,
				'http_status' => $httpStatus,
			);
		}

		return $summary;
	}
}
