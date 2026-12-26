<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

if ( ! class_exists('TiketSync_Eai_model_base', false))
{
	if (class_exists('CI_Model', false))
	{
		#[AllowDynamicProperties]
		class TiketSync_Eai_model_base extends CI_Model {}
	}
	else
	{
		class TiketSync_Eai_model_base
		{
			public function __construct() {}
		}
	}
}

/**
 * Strict EAI observability model: ONLY accesses eai_wire_logs.
 * Works inside CodeIgniter 3 and directly in PHP CLI tests via optional mysqli injection.
 */
#[AllowDynamicProperties]
class Eai_model extends TiketSync_Eai_model_base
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

		throw new RuntimeException('No mysqli connection available for Eai_model.');
	}

	/**
	 * Append a single sanitized wire log record to eai_wire_logs.
	 */
	public function insertWireLog(array $row): int
	{
		$mysqli = $this->getMysqli();
		$sql = 'INSERT INTO `eai_wire_logs` '
			. '(`correlation_id`, `source_service`, `target_service`, `protocol`, `http_method`, '
			. '`endpoint`, `http_status`, `hmac_status`, `idempotency_status`, `latency_ms`, `payload_summary_json`) '
			. 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing eai_wire_logs insert: ' . $mysqli->error);
		}

		$correlationId = (string) ($row['correlation_id'] ?? '');
		$sourceService = (string) ($row['source_service'] ?? 'CORE');
		$targetService = (string) ($row['target_service'] ?? 'UNKNOWN');
		$protocol = (string) ($row['protocol'] ?? 'REST');
		$httpMethod = (string) ($row['http_method'] ?? 'POST');
		$endpoint = (string) ($row['endpoint'] ?? '/');
		$httpStatus = (int) ($row['http_status'] ?? 0);
		$hmacStatus = (string) ($row['hmac_status'] ?? 'NA');
		$idempotencyStatus = (string) ($row['idempotency_status'] ?? 'NA');
		$latencyMs = (int) ($row['latency_ms'] ?? 0);
		$payloadSummaryJson = (string) ($row['payload_summary_json'] ?? '{}');

		$stmt->bind_param(
			'ssssssissis',
			$correlationId,
			$sourceService,
			$targetService,
			$protocol,
			$httpMethod,
			$endpoint,
			$httpStatus,
			$hmacStatus,
			$idempotencyStatus,
			$latencyMs,
			$payloadSummaryJson
		);

		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed inserting eai_wire_logs row: ' . $err);
		}

		$insertId = (int) $stmt->insert_id;
		$stmt->close();

		return $insertId;
	}

	/**
	 * Fetch recent wire logs chronologically (id ASC).
	 * When $afterId > 0, returns only rows strictly newer than $afterId.
	 */
	public function getRecentLogs(int $afterId = 0, int $limit = 40): array
	{
		$mysqli = $this->getMysqli();
		$limit = max(1, min(200, $limit));

		if ($afterId > 0)
		{
			$sql = 'SELECT `id`, `correlation_id`, `source_service`, `target_service`, `protocol`, `http_method`, '
				. '`endpoint`, `http_status`, `hmac_status`, `idempotency_status`, `latency_ms`, '
				. '`payload_summary_json`, `created_at` '
				. 'FROM `eai_wire_logs` WHERE `id` > ? ORDER BY `id` ASC LIMIT ?';
			$stmt = $mysqli->prepare($sql);
			if ($stmt === false)
			{
				throw new RuntimeException('Failed preparing eai_wire_logs stream query: ' . $mysqli->error);
			}
			$stmt->bind_param('ii', $afterId, $limit);
			$rows = $this->fetchAllBoundRows($stmt);
			$stmt->close();
			return $rows;
		}

		$sql = 'SELECT `id`, `correlation_id`, `source_service`, `target_service`, `protocol`, `http_method`, '
			. '`endpoint`, `http_status`, `hmac_status`, `idempotency_status`, `latency_ms`, '
			. '`payload_summary_json`, `created_at` '
			. 'FROM `eai_wire_logs` ORDER BY `id` DESC LIMIT ?';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing eai_wire_logs recent query: ' . $mysqli->error);
		}
		$stmt->bind_param('i', $limit);
		$rows = $this->fetchAllBoundRows($stmt);
		$stmt->close();

		return array_reverse($rows);
	}

	/**
	 * Fetch all wire logs for a specific correlation ID ordered chronologically.
	 */
	public function getLogsByCorrelationId(string $correlationId, int $limit = 200): array
	{
		$mysqli = $this->getMysqli();
		$limit = max(1, min(500, $limit));

		$sql = 'SELECT `id`, `correlation_id`, `source_service`, `target_service`, `protocol`, `http_method`, '
			. '`endpoint`, `http_status`, `hmac_status`, `idempotency_status`, `latency_ms`, '
			. '`payload_summary_json`, `created_at` '
			. 'FROM `eai_wire_logs` WHERE `correlation_id` = ? ORDER BY `id` ASC LIMIT ?';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing eai_wire_logs trace query: ' . $mysqli->error);
		}
		$stmt->bind_param('si', $correlationId, $limit);
		$rows = $this->fetchAllBoundRows($stmt);
		$stmt->close();

		return $rows;
	}

	/**
	 * Bind-result fetch works identically with or without mysqlnd.
	 */
	private function fetchAllBoundRows(mysqli_stmt $stmt): array
	{
		if ( ! $stmt->execute())
		{
			throw new RuntimeException('Failed executing eai_wire_logs query: ' . $stmt->error);
		}

		$stmt->store_result();
		$id = 0;
		$correlationId = '';
		$sourceService = '';
		$targetService = '';
		$protocol = '';
		$httpMethod = '';
		$endpoint = '';
		$httpStatus = 0;
		$hmacStatus = '';
		$idempotencyStatus = '';
		$latencyMs = 0;
		$payloadSummaryJson = '';
		$createdAt = '';

		$stmt->bind_result(
			$id,
			$correlationId,
			$sourceService,
			$targetService,
			$protocol,
			$httpMethod,
			$endpoint,
			$httpStatus,
			$hmacStatus,
			$idempotencyStatus,
			$latencyMs,
			$payloadSummaryJson,
			$createdAt
		);

		$rows = array();
		while ($stmt->fetch())
		{
			$rows[] = array(
				'id' => (int) $id,
				'correlation_id' => (string) $correlationId,
				'source_service' => (string) $sourceService,
				'target_service' => (string) $targetService,
				'protocol' => (string) $protocol,
				'http_method' => (string) $httpMethod,
				'endpoint' => (string) $endpoint,
				'http_status' => (int) $httpStatus,
				'hmac_status' => (string) $hmacStatus,
				'idempotency_status' => (string) $idempotencyStatus,
				'latency_ms' => (int) $latencyMs,
				'payload_summary_json' => (string) $payloadSummaryJson,
				'created_at' => (string) $createdAt,
			);
		}

		return $rows;
	}
}
