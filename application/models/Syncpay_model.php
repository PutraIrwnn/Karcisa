<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

if ( ! class_exists('TiketSync_Syncpay_model_base', false))
{
	if (class_exists('CI_Model', false))
	{
		#[AllowDynamicProperties]
		class TiketSync_Syncpay_model_base extends CI_Model {}
	}
	else
	{
		class TiketSync_Syncpay_model_base
		{
			public function __construct() {}
		}
	}
}

/**
 * Strict SyncPay Gateway model: ONLY accesses syncpay_* tables.
 * Works inside CodeIgniter 3 and directly in PHP CLI tests via optional mysqli injection.
 */
#[AllowDynamicProperties]
class Syncpay_model extends TiketSync_Syncpay_model_base
{
	/** @var mysqli|null */
	private $conn = null;

	public function __construct(?mysqli $mysqli = null)
	{
		parent::__construct();
		$this->conn = $mysqli;
	}

	private function getMysqli(): mysqli
	{
		if ($this->conn instanceof mysqli)
		{
			return $this->conn;
		}

		if (function_exists('get_instance'))
		{
			$ci = get_instance();
			if (is_object($ci) && isset($ci->db) && isset($ci->db->conn_id) && $ci->db->conn_id instanceof mysqli)
			{
				return $ci->db->conn_id;
			}
		}

		throw new RuntimeException('No mysqli connection available for Syncpay_model.');
	}

	public function getChargeById(string $chargeId): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = $this->chargeSelectSql('WHERE `charge_id` = ? LIMIT 1');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing charge-by-id query: ' . $mysqli->error);
		}
		$stmt->bind_param('s', $chargeId);
		$rows = $this->fetchChargeRows($stmt);
		$stmt->close();

		return count($rows) > 0 ? $rows[0] : null;
	}

	public function getChargeByExternalOrderCode(string $externalOrderCode): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = $this->chargeSelectSql('WHERE `external_order_code` = ? LIMIT 1');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing charge-by-order query: ' . $mysqli->error);
		}
		$stmt->bind_param('s', $externalOrderCode);
		$rows = $this->fetchChargeRows($stmt);
		$stmt->close();

		return count($rows) > 0 ? $rows[0] : null;
	}

	/**
	 * Insert a new charge row and return the persisted record.
	 *
	 * @throws RuntimeException with MySQL errno (e.g. 1062 on duplicate key)
	 */
	public function insertCharge(array $data): array
	{
		$mysqli = $this->getMysqli();
		$sql = 'INSERT INTO `syncpay_charges` '
			. '(`charge_id`, `external_order_code`, `correlation_id`, `amount_idr`, `channel`, '
			. '`qris_payload`, `va_number`, `callback_url`, `return_url`, `status`, `expires_at`, `paid_at`) '
			. 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing syncpay_charges insert: ' . $mysqli->error);
		}

		$chargeId = (string) $data['charge_id'];
		$externalOrderCode = (string) $data['external_order_code'];
		$correlationId = (string) $data['correlation_id'];
		$amountIdr = (int) $data['amount_idr'];
		$channel = (string) $data['channel'];
		$qrisPayload = isset($data['qris_payload']) && $data['qris_payload'] !== '' ? (string) $data['qris_payload'] : null;
		$vaNumber = isset($data['va_number']) && $data['va_number'] !== '' ? (string) $data['va_number'] : null;
		$callbackUrl = (string) $data['callback_url'];
		$returnUrl = (string) $data['return_url'];
		$status = (string) ($data['status'] ?? 'PENDING');
		$expiresAt = (string) $data['expires_at'];
		$paidAt = isset($data['paid_at']) && $data['paid_at'] !== '' ? (string) $data['paid_at'] : null;

		$stmt->bind_param(
			'sssissssssss',
			$chargeId,
			$externalOrderCode,
			$correlationId,
			$amountIdr,
			$channel,
			$qrisPayload,
			$vaNumber,
			$callbackUrl,
			$returnUrl,
			$status,
			$expiresAt,
			$paidAt
		);

		if ( ! $stmt->execute())
		{
			$errno = (int) $stmt->errno;
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed inserting syncpay_charges row: ' . $err, $errno);
		}
		$stmt->close();

		$charge = $this->getChargeById($chargeId);
		if ($charge === null)
		{
			throw new RuntimeException('Failed reloading inserted SyncPay charge.');
		}

		return $charge;
	}

	/**
	 * Switch payment channel while charge is still PENDING.
	 */
	public function updateChargeChannel(string $chargeId, string $channel, ?string $qrisPayload, ?string $vaNumber): bool
	{
		$mysqli = $this->getMysqli();
		$sql = "UPDATE `syncpay_charges` SET `channel` = ?, `qris_payload` = ?, `va_number` = ? "
			. "WHERE `charge_id` = ? AND `status` = 'PENDING'";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing channel update: ' . $mysqli->error);
		}
		$stmt->bind_param('ssss', $channel, $qrisPayload, $vaNumber, $chargeId);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing channel update: ' . $err);
		}
		$ok = ($stmt->affected_rows === 1);
		$stmt->close();

		return $ok;
	}

	/**
	 * Atomic PENDING -> (PAID|FAILED|EXPIRED) transition guarded by affected_rows === 1.
	 */
	public function transitionChargeStatus(string $chargeId, string $nextStatus, ?string $paidAt): bool
	{
		$mysqli = $this->getMysqli();
		$sql = "UPDATE `syncpay_charges` SET `status` = ?, `paid_at` = ? "
			. "WHERE `charge_id` = ? AND `status` = 'PENDING'";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing charge status transition: ' . $mysqli->error);
		}
		$stmt->bind_param('sss', $nextStatus, $paidAt, $chargeId);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing charge status transition: ' . $err);
		}
		$ok = ($stmt->affected_rows === 1);
		$stmt->close();

		return $ok;
	}

	public function listCharges(int $limit = 50): array
	{
		$mysqli = $this->getMysqli();
		$limit = max(1, min(200, $limit));
		$sql = $this->chargeSelectSql('ORDER BY `id` DESC LIMIT ?');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing charge list query: ' . $mysqli->error);
		}
		$stmt->bind_param('i', $limit);
		$rows = $this->fetchChargeRows($stmt);
		$stmt->close();

		return $rows;
	}

	public function insertWebhookDelivery(array $data): int
	{
		$mysqli = $this->getMysqli();
		$sql = 'INSERT INTO `syncpay_webhook_deliveries` '
			. '(`charge_id`, `event_type`, `idempotency_key`, `target_url`, `http_status`, '
			. '`signature_sent`, `is_tampered_test`, `attempt_number`, `response_snippet`, `latency_ms`) '
			. 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing webhook delivery insert: ' . $mysqli->error);
		}

		$chargeId = (string) $data['charge_id'];
		$eventType = (string) $data['event_type'];
		$idempotencyKey = (string) $data['idempotency_key'];
		$targetUrl = (string) $data['target_url'];
		$httpStatus = isset($data['http_status']) && $data['http_status'] !== null ? (int) $data['http_status'] : null;
		$signatureSent = (string) $data['signature_sent'];
		$isTamperedTest = ! empty($data['is_tampered_test']) ? 1 : 0;
		$attemptNumber = max(1, (int) ($data['attempt_number'] ?? 1));
		$responseSnippet = isset($data['response_snippet']) ? (string) $data['response_snippet'] : null;
		$latencyMs = max(0, (int) ($data['latency_ms'] ?? 0));

		$stmt->bind_param(
			'ssssisiisi',
			$chargeId,
			$eventType,
			$idempotencyKey,
			$targetUrl,
			$httpStatus,
			$signatureSent,
			$isTamperedTest,
			$attemptNumber,
			$responseSnippet,
			$latencyMs
		);

		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed inserting syncpay_webhook_deliveries row: ' . $err);
		}

		$insertId = (int) $stmt->insert_id;
		$stmt->close();

		return $insertId;
	}

	public function getDeliveriesByChargeId(string $chargeId, int $limit = 50): array
	{
		$mysqli = $this->getMysqli();
		$limit = max(1, min(200, $limit));
		$sql = $this->deliverySelectSql('WHERE `charge_id` = ? ORDER BY `id` DESC LIMIT ?');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing charge deliveries query: ' . $mysqli->error);
		}
		$stmt->bind_param('si', $chargeId, $limit);
		$rows = $this->fetchDeliveryRows($stmt);
		$stmt->close();

		return $rows;
	}

	public function getRecentDeliveries(int $limit = 50): array
	{
		$mysqli = $this->getMysqli();
		$limit = max(1, min(200, $limit));
		$sql = $this->deliverySelectSql('ORDER BY `id` DESC LIMIT ?');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing recent deliveries query: ' . $mysqli->error);
		}
		$stmt->bind_param('i', $limit);
		$rows = $this->fetchDeliveryRows($stmt);
		$stmt->close();

		return $rows;
	}

	public function getNextAttemptNumber(string $chargeId, string $eventType): int
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT COALESCE(MAX(`attempt_number`), 0) FROM `syncpay_webhook_deliveries` '
			. 'WHERE `charge_id` = ? AND `event_type` = ?';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing next attempt query: ' . $mysqli->error);
		}
		$stmt->bind_param('ss', $chargeId, $eventType);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing next attempt query: ' . $err);
		}
		$stmt->store_result();
		$maxAttempt = 0;
		$stmt->bind_result($maxAttempt);
		$stmt->fetch();
		$stmt->close();

		return ((int) $maxAttempt) + 1;
	}

	private function chargeSelectSql(string $suffix): string
	{
		return 'SELECT `id`, `charge_id`, `external_order_code`, `correlation_id`, `amount_idr`, `channel`, '
			. '`qris_payload`, `va_number`, `callback_url`, `return_url`, `status`, `expires_at`, `paid_at`, '
			. '`created_at`, `updated_at` '
			. 'FROM `syncpay_charges` ' . $suffix;
	}

	private function deliverySelectSql(string $suffix): string
	{
		return 'SELECT `id`, `charge_id`, `event_type`, `idempotency_key`, `target_url`, `http_status`, '
			. '`signature_sent`, `is_tampered_test`, `attempt_number`, `response_snippet`, `latency_ms`, `sent_at` '
			. 'FROM `syncpay_webhook_deliveries` ' . $suffix;
	}

	private function fetchChargeRows(mysqli_stmt $stmt): array
	{
		if ( ! $stmt->execute())
		{
			throw new RuntimeException('Failed executing syncpay_charges query: ' . $stmt->error);
		}
		$stmt->store_result();

		$id = 0;
		$chargeId = '';
		$externalOrderCode = '';
		$correlationId = '';
		$amountIdr = 0;
		$channel = '';
		$qrisPayload = null;
		$vaNumber = null;
		$callbackUrl = '';
		$returnUrl = '';
		$status = '';
		$expiresAt = '';
		$paidAt = null;
		$createdAt = '';
		$updatedAt = '';

		$stmt->bind_result(
			$id,
			$chargeId,
			$externalOrderCode,
			$correlationId,
			$amountIdr,
			$channel,
			$qrisPayload,
			$vaNumber,
			$callbackUrl,
			$returnUrl,
			$status,
			$expiresAt,
			$paidAt,
			$createdAt,
			$updatedAt
		);

		$rows = array();
		while ($stmt->fetch())
		{
			$rows[] = array(
				'id' => (int) $id,
				'charge_id' => (string) $chargeId,
				'external_order_code' => (string) $externalOrderCode,
				'correlation_id' => (string) $correlationId,
				'amount_idr' => (int) $amountIdr,
				'channel' => (string) $channel,
				'qris_payload' => $qrisPayload !== null ? (string) $qrisPayload : null,
				'va_number' => $vaNumber !== null ? (string) $vaNumber : null,
				'callback_url' => (string) $callbackUrl,
				'return_url' => (string) $returnUrl,
				'status' => (string) $status,
				'expires_at' => (string) $expiresAt,
				'paid_at' => $paidAt !== null ? (string) $paidAt : null,
				'created_at' => (string) $createdAt,
				'updated_at' => (string) $updatedAt,
			);
		}

		return $rows;
	}

	private function fetchDeliveryRows(mysqli_stmt $stmt): array
	{
		if ( ! $stmt->execute())
		{
			throw new RuntimeException('Failed executing syncpay_webhook_deliveries query: ' . $stmt->error);
		}
		$stmt->store_result();

		$id = 0;
		$chargeId = '';
		$eventType = '';
		$idempotencyKey = '';
		$targetUrl = '';
		$httpStatus = null;
		$signatureSent = '';
		$isTamperedTest = 0;
		$attemptNumber = 0;
		$responseSnippet = null;
		$latencyMs = 0;
		$sentAt = '';

		$stmt->bind_result(
			$id,
			$chargeId,
			$eventType,
			$idempotencyKey,
			$targetUrl,
			$httpStatus,
			$signatureSent,
			$isTamperedTest,
			$attemptNumber,
			$responseSnippet,
			$latencyMs,
			$sentAt
		);

		$rows = array();
		while ($stmt->fetch())
		{
			$rows[] = array(
				'id' => (int) $id,
				'charge_id' => (string) $chargeId,
				'event_type' => (string) $eventType,
				'idempotency_key' => (string) $idempotencyKey,
				'target_url' => (string) $targetUrl,
				'http_status' => $httpStatus !== null ? (int) $httpStatus : null,
				'signature_sent' => (string) $signatureSent,
				'is_tampered_test' => (int) $isTamperedTest,
				'attempt_number' => (int) $attemptNumber,
				'response_snippet' => $responseSnippet !== null ? (string) $responseSnippet : null,
				'latency_ms' => (int) $latencyMs,
				'sent_at' => (string) $sentAt,
			);
		}

		return $rows;
	}
}
