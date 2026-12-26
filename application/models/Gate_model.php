<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

if ( ! class_exists('TiketSync_Gate_model_base', false))
{
	if (class_exists('CI_Model', false))
	{
		#[AllowDynamicProperties]
		class TiketSync_Gate_model_base extends CI_Model {}
	}
	else
	{
		class TiketSync_Gate_model_base
		{
			public function __construct() {}
		}
	}
}

/**
 * Strict Gate, Ticket & Notification Hub model: ONLY accesses gate_* tables.
 * Works inside CodeIgniter 3 and directly in PHP CLI tests via optional mysqli injection.
 */
#[AllowDynamicProperties]
class Gate_model extends TiketSync_Gate_model_base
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

		throw new RuntimeException('No mysqli connection available for Gate_model.');
	}

	public function beginTransaction(): void
	{
		$mysqli = $this->getMysqli();
		if ( ! $mysqli->begin_transaction())
		{
			throw new RuntimeException('Failed starting Gate transaction: ' . $mysqli->error);
		}
	}

	public function commit(): void
	{
		$mysqli = $this->getMysqli();
		if ( ! $mysqli->commit())
		{
			throw new RuntimeException('Failed committing Gate transaction: ' . $mysqli->error);
		}
	}

	public function rollback(): void
	{
		$mysqli = $this->getMysqli();
		@$mysqli->rollback();
	}

	/**
	 * Insert a ticket row idempotently (caller handles errno 1062 for UNIQUE(order_code, ticket_index)).
	 *
	 * @throws RuntimeException with code 1062 on duplicate key
	 */
	public function insertTicket(array $data): int
	{
		$mysqli = $this->getMysqli();
		$sql = 'INSERT INTO `gate_tickets` '
			. '(`ticket_public_id`, `order_code`, `ticket_index`, `event_ref`, `event_title_snapshot`, '
			. '`tier_name_snapshot`, `holder_name`, `holder_email`, `holder_phone`, `correlation_id`, `status`) '
			. 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing gate_tickets insert: ' . $mysqli->error);
		}

		$ticketPublicId = (string) $data['ticket_public_id'];
		$orderCode = (string) $data['order_code'];
		$ticketIndex = (int) $data['ticket_index'];
		$eventRef = (string) $data['event_ref'];
		$eventTitle = (string) $data['event_title_snapshot'];
		$tierName = (string) $data['tier_name_snapshot'];
		$holderName = (string) $data['holder_name'];
		$holderEmail = (string) $data['holder_email'];
		$holderPhone = (isset($data['holder_phone']) && $data['holder_phone'] !== '') ? (string) $data['holder_phone'] : null;
		$correlationId = (string) $data['correlation_id'];
		$status = (string) ($data['status'] ?? 'ISSUED');

		$stmt->bind_param(
			'ssissssssss',
			$ticketPublicId,
			$orderCode,
			$ticketIndex,
			$eventRef,
			$eventTitle,
			$tierName,
			$holderName,
			$holderEmail,
			$holderPhone,
			$correlationId,
			$status
		);

		if ( ! $stmt->execute())
		{
			$errno = (int) $stmt->errno;
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed inserting gate_tickets row: ' . $err, $errno);
		}

		$insertId = (int) $stmt->insert_id;
		$stmt->close();

		return $insertId;
	}

	public function getTicketByPublicId(string $ticketPublicId): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = $this->ticketSelectSql('WHERE `ticket_public_id` = ? LIMIT 1');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing ticket lookup: ' . $mysqli->error);
		}
		$stmt->bind_param('s', $ticketPublicId);
		$rows = $this->fetchTicketRows($stmt);
		$stmt->close();

		return count($rows) > 0 ? $rows[0] : null;
	}

	public function getTicketsByOrderCode(string $orderCode): array
	{
		$mysqli = $this->getMysqli();
		$sql = $this->ticketSelectSql('WHERE `order_code` = ? ORDER BY `ticket_index` ASC');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing tickets-by-order query: ' . $mysqli->error);
		}
		$stmt->bind_param('s', $orderCode);
		$rows = $this->fetchTicketRows($stmt);
		$stmt->close();

		return $rows;
	}

	/**
	 * List recent gate_tickets (newest first), optionally filtered by order_code, event_refs, or ticket_public_id.
	 *
	 * @param array<int,string>|null $eventRefs
	 */
	public function listTickets(int $limit = 50, string $orderCode = '', ?array $eventRefs = null, string $ticketPublicId = ''): array
	{
		$mysqli = $this->getMysqli();
		$limit = max(1, min(200, $limit));
		$cleanOrder = trim($orderCode);
		$cleanTid = strtolower(trim($ticketPublicId));
		$where = array();
		$types = '';
		$params = array();

		if ($cleanOrder !== '')
		{
			$where[] = '`order_code` = ?';
			$types .= 's';
			$params[] = $cleanOrder;
		}
		if ($cleanTid !== '')
		{
			$where[] = '`ticket_public_id` = ?';
			$types .= 's';
			$params[] = $cleanTid;
		}
		if ($eventRefs !== null)
		{
			$cleanRefs = array_values(array_filter(array_map('trim', $eventRefs), function ($s) {
				return $s !== '';
			}));
			if (count($cleanRefs) === 0)
			{
				return array();
			}
			$where[] = '`event_ref` IN (' . implode(',', array_fill(0, count($cleanRefs), '?')) . ')';
			$types .= str_repeat('s', count($cleanRefs));
			foreach ($cleanRefs as $ref)
			{
				$params[] = $ref;
			}
		}

		$orderClause = ($cleanOrder !== '') ? 'ORDER BY `ticket_index` ASC' : 'ORDER BY `id` DESC';
		$whereSql = count($where) > 0 ? ('WHERE ' . implode(' AND ', $where) . ' ') : '';
		$sql = $this->ticketSelectSql($whereSql . $orderClause . ' LIMIT ?');
		$types .= 'i';
		$params[] = $limit;

		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing ticket list query: ' . $mysqli->error);
		}
		$stmt->bind_param($types, ...$params);

		$rows = $this->fetchTicketRows($stmt);
		$stmt->close();

		return $rows;
	}

	/**
	 * Atomic single-use gate check-in UPDATE (ADR 0002).
	 * Returns true strictly when affected_rows === 1.
	 */
	public function checkInTicketAtomic(string $ticketPublicId, string $eventRef, int $staffId, string $checkedInAt): bool
	{
		$mysqli = $this->getMysqli();
		$sql = "UPDATE `gate_tickets` "
			. "SET `status` = 'CHECKED_IN', `checked_in_at` = ?, `checked_in_by_staff_id` = ? "
			. "WHERE `ticket_public_id` = ? AND `event_ref` = ? AND `status` = 'ISSUED'";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing atomic check-in update: ' . $mysqli->error);
		}
		$staffVal = ($staffId > 0) ? $staffId : null;
		$stmt->bind_param('siss', $checkedInAt, $staffVal, $ticketPublicId, $eventRef);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing atomic check-in update: ' . $err);
		}
		$ok = ($stmt->affected_rows === 1);
		$stmt->close();

		return $ok;
	}

	public function voidTicketAtomic(string $ticketPublicId): bool
	{
		$mysqli = $this->getMysqli();
		$sql = "UPDATE `gate_tickets` SET `status` = 'VOIDED' WHERE `ticket_public_id` = ? AND `status` = 'ISSUED'";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing ticket void update: ' . $mysqli->error);
		}
		$stmt->bind_param('s', $ticketPublicId);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing ticket void update: ' . $err);
		}
		$ok = ($stmt->affected_rows === 1);
		$stmt->close();

		return $ok;
	}

	/**
	 * Insert an outbox row idempotently (caller handles errno 1062 for UNIQUE(order_code, channel)).
	 */
	public function insertOutboxMessage(array $data): int
	{
		$mysqli = $this->getMysqli();
		$sql = 'INSERT INTO `gate_outbox_messages` '
			. '(`order_code`, `channel`, `correlation_id`, `recipient`, `subject`, `payload_json`, '
			. '`status`, `attempts`, `max_attempts`, `next_retry_at`, `sent_at`) '
			. 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing gate_outbox_messages insert: ' . $mysqli->error);
		}

		$orderCode = (string) $data['order_code'];
		$channel = (string) $data['channel'];
		$corrId = (string) $data['correlation_id'];
		$recipient = (string) $data['recipient'];
		$subject = (string) $data['subject'];
		$payloadJson = (string) $data['payload_json'];
		$status = (string) ($data['status'] ?? 'PENDING');
		$attempts = (int) ($data['attempts'] ?? 0);
		$maxAttempts = (int) ($data['max_attempts'] ?? 3);
		$nextRetryAt = (isset($data['next_retry_at']) && $data['next_retry_at'] !== '') ? (string) $data['next_retry_at'] : null;
		$sentAt = (isset($data['sent_at']) && $data['sent_at'] !== '') ? (string) $data['sent_at'] : null;

		$stmt->bind_param(
			'sssssssiiss',
			$orderCode,
			$channel,
			$corrId,
			$recipient,
			$subject,
			$payloadJson,
			$status,
			$attempts,
			$maxAttempts,
			$nextRetryAt,
			$sentAt
		);

		if ( ! $stmt->execute())
		{
			$errno = (int) $stmt->errno;
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed inserting gate_outbox_messages row: ' . $err, $errno);
		}

		$insertId = (int) $stmt->insert_id;
		$stmt->close();

		return $insertId;
	}

	public function getOutboxMessageById(int $id): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = $this->outboxSelectSql('WHERE `id` = ? LIMIT 1');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing outbox lookup: ' . $mysqli->error);
		}
		$stmt->bind_param('i', $id);
		$rows = $this->fetchOutboxRows($stmt);
		$stmt->close();

		return count($rows) > 0 ? $rows[0] : null;
	}

	public function getOutboxMessagesByOrderCode(string $orderCode): array
	{
		$mysqli = $this->getMysqli();
		$sql = $this->outboxSelectSql('WHERE `order_code` = ? ORDER BY `id` ASC');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing outbox-by-order query: ' . $mysqli->error);
		}
		$stmt->bind_param('s', $orderCode);
		$rows = $this->fetchOutboxRows($stmt);
		$stmt->close();

		return $rows;
	}

	public function listOutboxMessages(int $limit = 50): array
	{
		$mysqli = $this->getMysqli();
		$limit = max(1, min(200, $limit));
		$sql = $this->outboxSelectSql('ORDER BY `id` DESC LIMIT ?');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing outbox list query: ' . $mysqli->error);
		}
		$stmt->bind_param('i', $limit);
		$rows = $this->fetchOutboxRows($stmt);
		$stmt->close();

		return $rows;
	}

	/**
	 * Fetch candidate outbox IDs ready to be leased.
	 *
	 * @return int[]
	 */
	public function getDueOutboxIds(string $nowSql, int $limit = 10): array
	{
		$mysqli = $this->getMysqli();
		$limit = max(1, min(100, $limit));
		$sql = "SELECT `id` FROM `gate_outbox_messages` "
			. "WHERE `status` IN ('PENDING', 'RETRYING') "
			. "AND (`next_retry_at` IS NULL OR `next_retry_at` <= ?) "
			. "AND (`locked_until` IS NULL OR `locked_until` < ?) "
			. "ORDER BY `id` ASC LIMIT ?";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing due outbox query: ' . $mysqli->error);
		}
		$stmt->bind_param('ssi', $nowSql, $nowSql, $limit);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing due outbox query: ' . $err);
		}
		$stmt->store_result();
		$id = 0;
		$stmt->bind_result($id);
		$ids = array();
		while ($stmt->fetch())
		{
			$ids[] = (int) $id;
		}
		$stmt->close();

		return $ids;
	}

	/**
	 * Atomically lease a single outbox row using locked_until + claim_token.
	 */
	public function claimOutboxMessage(int $id, string $claimToken, string $nowSql, string $lockedUntilSql): bool
	{
		$mysqli = $this->getMysqli();
		$sql = "UPDATE `gate_outbox_messages` "
			. "SET `locked_until` = ?, `claim_token` = ? "
			. "WHERE `id` = ? "
			. "AND `status` IN ('PENDING', 'RETRYING') "
			. "AND (`next_retry_at` IS NULL OR `next_retry_at` <= ?) "
			. "AND (`locked_until` IS NULL OR `locked_until` < ?)";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing outbox claim update: ' . $mysqli->error);
		}
		$stmt->bind_param('ssiss', $lockedUntilSql, $claimToken, $id, $nowSql, $nowSql);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing outbox claim update: ' . $err);
		}
		$ok = ($stmt->affected_rows === 1);
		$stmt->close();

		return $ok;
	}

	public function markOutboxSentWithToken(int $id, string $claimToken, int $attempts, string $sentAtSql): bool
	{
		$mysqli = $this->getMysqli();
		$sql = "UPDATE `gate_outbox_messages` "
			. "SET `status` = 'SENT', `attempts` = ?, `locked_until` = NULL, `claim_token` = NULL, "
			. "`next_retry_at` = NULL, `last_error` = NULL, `sent_at` = ? "
			. "WHERE `id` = ? AND `claim_token` = ?";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing outbox SENT update: ' . $mysqli->error);
		}
		$stmt->bind_param('isis', $attempts, $sentAtSql, $id, $claimToken);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing outbox SENT update: ' . $err);
		}
		$ok = ($stmt->affected_rows === 1);
		$stmt->close();

		return $ok;
	}

	public function markOutboxFailureWithToken(
		int $id,
		string $claimToken,
		string $status,
		int $attempts,
		?string $nextRetryAtSql,
		string $lastError
	): bool
	{
		$mysqli = $this->getMysqli();
		$sql = "UPDATE `gate_outbox_messages` "
			. "SET `status` = ?, `attempts` = ?, `locked_until` = NULL, `claim_token` = NULL, "
			. "`next_retry_at` = ?, `last_error` = ? "
			. "WHERE `id` = ? AND `claim_token` = ?";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing outbox failure update: ' . $mysqli->error);
		}
		$stmt->bind_param('sissis', $status, $attempts, $nextRetryAtSql, $lastError, $id, $claimToken);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing outbox failure update: ' . $err);
		}
		$ok = ($stmt->affected_rows === 1);
		$stmt->close();

		return $ok;
	}

	public function insertScanAudit(array $data): int
	{
		$mysqli = $this->getMysqli();
		$sql = 'INSERT INTO `gate_scan_audits` '
			. '(`ticket_public_id`, `event_ref_selected`, `event_ref_actual`, `verdict`, `staff_id`, `correlation_id`, `message`) '
			. 'VALUES (?, ?, ?, ?, ?, ?, ?)';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing gate_scan_audits insert: ' . $mysqli->error);
		}

		$ticketPublicId = (isset($data['ticket_public_id']) && $data['ticket_public_id'] !== '') ? (string) $data['ticket_public_id'] : null;
		$eventRefSelected = substr((string) ($data['event_ref_selected'] ?? ''), 0, 64);
		$eventRefActual = (isset($data['event_ref_actual']) && $data['event_ref_actual'] !== '') ? substr((string) $data['event_ref_actual'], 0, 64) : null;
		$verdict = (string) $data['verdict'];
		$staffId = (isset($data['staff_id']) && (int) $data['staff_id'] > 0) ? (int) $data['staff_id'] : null;
		$corrId = (isset($data['correlation_id']) && $data['correlation_id'] !== '') ? substr((string) $data['correlation_id'], 0, 64) : null;
		$message = substr((string) ($data['message'] ?? ''), 0, 255);

		$stmt->bind_param(
			'ssssiss',
			$ticketPublicId,
			$eventRefSelected,
			$eventRefActual,
			$verdict,
			$staffId,
			$corrId,
			$message
		);

		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed inserting gate_scan_audits row: ' . $err);
		}

		$insertId = (int) $stmt->insert_id;
		$stmt->close();

		return $insertId;
	}

	/**
	 * @param array<int,string>|null $eventRefs
	 */
	public function getRecentScanAudits(int $limit = 30, ?array $eventRefs = null): array
	{
		$mysqli = $this->getMysqli();
		$limit = max(1, min(200, $limit));
		$whereSql = '';
		$types = '';
		$params = array();

		if ($eventRefs !== null)
		{
			$cleanRefs = array_values(array_filter(array_map('trim', $eventRefs), function ($s) {
				return $s !== '';
			}));
			if (count($cleanRefs) === 0)
			{
				return array();
			}
			$whereSql = 'WHERE `event_ref_selected` IN (' . implode(',', array_fill(0, count($cleanRefs), '?')) . ') ';
			$types .= str_repeat('s', count($cleanRefs));
			foreach ($cleanRefs as $ref)
			{
				$params[] = $ref;
			}
		}

		$sql = 'SELECT `id`, `ticket_public_id`, `event_ref_selected`, `event_ref_actual`, `verdict`, '
			. '`staff_id`, `correlation_id`, `message`, `scanned_at` '
			. 'FROM `gate_scan_audits` ' . $whereSql . 'ORDER BY `id` DESC LIMIT ?';
		$types .= 'i';
		$params[] = $limit;
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing scan audits query: ' . $mysqli->error);
		}
		$stmt->bind_param($types, ...$params);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing scan audits query: ' . $err);
		}
		$stmt->store_result();
		$id = 0;
		$ticketPublicId = null;
		$eventRefSelected = '';
		$eventRefActual = null;
		$verdict = '';
		$staffId = null;
		$corrId = null;
		$message = '';
		$scannedAt = '';
		$stmt->bind_result($id, $ticketPublicId, $eventRefSelected, $eventRefActual, $verdict, $staffId, $corrId, $message, $scannedAt);

		$rows = array();
		while ($stmt->fetch())
		{
			$rows[] = array(
				'id' => (int) $id,
				'ticket_public_id' => $ticketPublicId !== null ? (string) $ticketPublicId : null,
				'event_ref_selected' => (string) $eventRefSelected,
				'event_ref_actual' => $eventRefActual !== null ? (string) $eventRefActual : null,
				'verdict' => (string) $verdict,
				'staff_id' => $staffId !== null ? (int) $staffId : null,
				'correlation_id' => $corrId !== null ? (string) $corrId : null,
				'message' => (string) $message,
				'scanned_at' => (string) $scannedAt,
			);
		}
		$stmt->close();

		return $rows;
	}

	/**
	 * Aggregate KPI counts exclusively from gate_* tables.
	 * Optional $eventRefs scopes ticket/scan metrics strictly to those event slugs.
	 *
	 * @param array<int,string>|null $eventRefs
	 */
	public function getSummaryMetrics(?array $eventRefs = null): array
	{
		$mysqli = $this->getMysqli();
		$metrics = array(
			'issued_tickets' => 0,
			'active_tickets' => 0,
			'checked_in_tickets' => 0,
			'voided_tickets' => 0,
			'outbox_sent' => 0,
			'outbox_pending' => 0,
			'outbox_retrying' => 0,
			'outbox_failed' => 0,
			'scans_total' => 0,
			'scans_valid' => 0,
			'scans_rejected' => 0,
		);

		$cleanRefs = null;
		if ($eventRefs !== null)
		{
			$cleanRefs = array_values(array_filter(array_map('trim', $eventRefs), function ($s) {
				return $s !== '';
			}));
			if (count($cleanRefs) === 0)
			{
				return $metrics;
			}
			$ph = implode(',', array_fill(0, count($cleanRefs), '?'));
			$types = str_repeat('s', count($cleanRefs));
			$stmt = $mysqli->prepare("SELECT `status`, COUNT(*) FROM `gate_tickets` WHERE `event_ref` IN ({$ph}) GROUP BY `status`");
			if ($stmt !== false)
			{
				$stmt->bind_param($types, ...$cleanRefs);
				if ($stmt->execute())
				{
					$stmt->store_result();
					$st = '';
					$cnt = 0;
					$stmt->bind_result($st, $cnt);
					while ($stmt->fetch())
					{
						$c = (int) $cnt;
						$metrics['issued_tickets'] += $c;
						if ($st === 'ISSUED') { $metrics['active_tickets'] = $c; }
						elseif ($st === 'CHECKED_IN') { $metrics['checked_in_tickets'] = $c; }
						elseif ($st === 'VOIDED') { $metrics['voided_tickets'] = $c; }
					}
				}
				$stmt->close();
			}
			return $metrics;
		}

		$res = $mysqli->query('SELECT `status`, COUNT(*) AS `cnt` FROM `gate_tickets` GROUP BY `status`');
		if ($res)
		{
			while ($row = $res->fetch_assoc())
			{
				$cnt = (int) $row['cnt'];
				$metrics['issued_tickets'] += $cnt;
				if ($row['status'] === 'ISSUED')
				{
					$metrics['active_tickets'] = $cnt;
				}
				elseif ($row['status'] === 'CHECKED_IN')
				{
					$metrics['checked_in_tickets'] = $cnt;
				}
				elseif ($row['status'] === 'VOIDED')
				{
					$metrics['voided_tickets'] = $cnt;
				}
			}
			$res->free();
		}

		$res = $mysqli->query('SELECT `status`, COUNT(*) AS `cnt` FROM `gate_outbox_messages` GROUP BY `status`');
		if ($res)
		{
			while ($row = $res->fetch_assoc())
			{
				$cnt = (int) $row['cnt'];
				if ($row['status'] === 'SENT')
				{
					$metrics['outbox_sent'] = $cnt;
				}
				elseif ($row['status'] === 'PENDING')
				{
					$metrics['outbox_pending'] = $cnt;
				}
				elseif ($row['status'] === 'RETRYING')
				{
					$metrics['outbox_retrying'] = $cnt;
				}
				elseif ($row['status'] === 'FAILED')
				{
					$metrics['outbox_failed'] = $cnt;
				}
			}
			$res->free();
		}

		$res = $mysqli->query('SELECT `verdict`, COUNT(*) AS `cnt` FROM `gate_scan_audits` GROUP BY `verdict`');
		if ($res)
		{
			while ($row = $res->fetch_assoc())
			{
				$cnt = (int) $row['cnt'];
				$metrics['scans_total'] += $cnt;
				if ($row['verdict'] === 'VALID')
				{
					$metrics['scans_valid'] += $cnt;
				}
				else
				{
					$metrics['scans_rejected'] += $cnt;
				}
			}
			$res->free();
		}

		return $metrics;
	}

	private function ticketSelectSql(string $suffix): string
	{
		return 'SELECT `id`, `ticket_public_id`, `order_code`, `ticket_index`, `event_ref`, '
			. '`event_title_snapshot`, `tier_name_snapshot`, `holder_name`, `holder_email`, '
			. '`holder_phone`, `correlation_id`, `status`, `checked_in_at`, `checked_in_by_staff_id`, `issued_at` '
			. 'FROM `gate_tickets` ' . $suffix;
	}

	private function outboxSelectSql(string $suffix): string
	{
		return 'SELECT `id`, `order_code`, `channel`, `correlation_id`, `recipient`, `subject`, '
			. '`payload_json`, `status`, `attempts`, `max_attempts`, `locked_until`, `claim_token`, '
			. '`next_retry_at`, `last_error`, `sent_at`, `created_at` '
			. 'FROM `gate_outbox_messages` ' . $suffix;
	}

	private function fetchTicketRows(mysqli_stmt $stmt): array
	{
		if ( ! $stmt->execute())
		{
			throw new RuntimeException('Failed executing gate_tickets query: ' . $stmt->error);
		}
		$stmt->store_result();
		$id = 0;
		$ticketPublicId = '';
		$orderCode = '';
		$ticketIndex = 0;
		$eventRef = '';
		$eventTitle = '';
		$tierName = '';
		$holderName = '';
		$holderEmail = '';
		$holderPhone = null;
		$corrId = '';
		$status = '';
		$checkedInAt = null;
		$checkedInBy = null;
		$issuedAt = '';

		$stmt->bind_result(
			$id,
			$ticketPublicId,
			$orderCode,
			$ticketIndex,
			$eventRef,
			$eventTitle,
			$tierName,
			$holderName,
			$holderEmail,
			$holderPhone,
			$corrId,
			$status,
			$checkedInAt,
			$checkedInBy,
			$issuedAt
		);

		$rows = array();
		while ($stmt->fetch())
		{
			$rows[] = array(
				'id' => (int) $id,
				'ticket_public_id' => (string) $ticketPublicId,
				'order_code' => (string) $orderCode,
				'ticket_index' => (int) $ticketIndex,
				'event_ref' => (string) $eventRef,
				'event_title_snapshot' => (string) $eventTitle,
				'tier_name_snapshot' => (string) $tierName,
				'holder_name' => (string) $holderName,
				'holder_email' => (string) $holderEmail,
				'holder_phone' => $holderPhone !== null ? (string) $holderPhone : null,
				'correlation_id' => (string) $corrId,
				'status' => (string) $status,
				'checked_in_at' => $checkedInAt !== null ? (string) $checkedInAt : null,
				'checked_in_by_staff_id' => $checkedInBy !== null ? (int) $checkedInBy : null,
				'issued_at' => (string) $issuedAt,
			);
		}

		return $rows;
	}

	private function fetchOutboxRows(mysqli_stmt $stmt): array
	{
		if ( ! $stmt->execute())
		{
			throw new RuntimeException('Failed executing gate_outbox_messages query: ' . $stmt->error);
		}
		$stmt->store_result();
		$id = 0;
		$orderCode = '';
		$channel = '';
		$corrId = '';
		$recipient = '';
		$subject = '';
		$payloadJson = '';
		$status = '';
		$attempts = 0;
		$maxAttempts = 0;
		$lockedUntil = null;
		$claimToken = null;
		$nextRetryAt = null;
		$lastError = null;
		$sentAt = null;
		$createdAt = '';

		$stmt->bind_result(
			$id,
			$orderCode,
			$channel,
			$corrId,
			$recipient,
			$subject,
			$payloadJson,
			$status,
			$attempts,
			$maxAttempts,
			$lockedUntil,
			$claimToken,
			$nextRetryAt,
			$lastError,
			$sentAt,
			$createdAt
		);

		$rows = array();
		while ($stmt->fetch())
		{
			$rows[] = array(
				'id' => (int) $id,
				'order_code' => (string) $orderCode,
				'channel' => (string) $channel,
				'correlation_id' => (string) $corrId,
				'recipient' => (string) $recipient,
				'subject' => (string) $subject,
				'payload_json' => (string) $payloadJson,
				'status' => (string) $status,
				'attempts' => (int) $attempts,
				'max_attempts' => (int) $maxAttempts,
				'locked_until' => $lockedUntil !== null ? (string) $lockedUntil : null,
				'claim_token' => $claimToken !== null ? (string) $claimToken : null,
				'next_retry_at' => $nextRetryAt !== null ? (string) $nextRetryAt : null,
				'last_error' => $lastError !== null ? (string) $lastError : null,
				'sent_at' => $sentAt !== null ? (string) $sentAt : null,
				'created_at' => (string) $createdAt,
			);
		}

		return $rows;
	}
}
