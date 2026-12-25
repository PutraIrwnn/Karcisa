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

if ( ! class_exists('TicketSignerModule', false))
{
	require_once __DIR__ . '/TicketSignerModule.php';
}

if ( ! class_exists('EaiTelemetryModule', false))
{
	require_once __DIR__ . '/EaiTelemetryModule.php';
}

/**
 * Atomic single-use Gate QR check-in & void module (ADR 0002).
 * Never persists raw TS1 tokens in gate_scan_audits or eai_wire_logs.
 */
class GateCheckInModule
{
	/** @var Gate_model */
	private $model;

	/** @var TicketSignerModule */
	private $signer;

	/** @var EaiTelemetryModule|null */
	private $telemetry;

	public function __construct(
		Gate_model $model,
		TicketSignerModule $signer,
		?EaiTelemetryModule $telemetry = null
	)
	{
		$this->model = $model;
		$this->signer = $signer;
		$this->telemetry = $telemetry;
	}

	/**
	 * Verify QR signature, enforce event_ref scoping, perform atomic single-use UPDATE,
	 * record gate_scan_audits row, and emit SCAN telemetry hop.
	 *
	 * @return array{ok:bool,http_status:int,verdict:string,message:string,ticket:?array}
	 */
	public function checkIn(string $rawToken, string $selectedEventRef, int $staffId, string $corrId = ''): array
	{
		$start = microtime(true);
		$eventRefSelected = trim($selectedEventRef);
		$correlationId = trim($corrId);
		if ($correlationId === '')
		{
			$correlationId = 'corr-scan-' . bin2hex(random_bytes(5));
		}

		// 1. Constant-time TS1 HMAC verification
		$verify = $this->signer->verifyToken($rawToken);
		if ( ! $verify['ok'])
		{
			$msg = 'Tanda tangan QR tidak valid atau format rusak.';
			return $this->finalizeScan(
				false,
				401,
				'INVALID_SIGNATURE',
				$msg,
				null,
				$eventRefSelected,
				null,
				$staffId,
				$correlationId,
				'INVALID',
				$start,
				null
			);
		}

		$ticketPublicId = (string) $verify['ticket_public_id'];

		// 2. Ticket lookup
		$ticket = $this->model->getTicketByPublicId($ticketPublicId);
		if ($ticket === null)
		{
			$msg = 'Tiket tidak ditemukan pada registri gate.';
			return $this->finalizeScan(
				false,
				404,
				'NOT_FOUND',
				$msg,
				$ticketPublicId,
				$eventRefSelected,
				null,
				$staffId,
				$correlationId,
				'VALID',
				$start,
				null
			);
		}

		$actualEventRef = (string) $ticket['event_ref'];
		if ($ticket['correlation_id'] !== '' && $corrId === '')
		{
			$correlationId = (string) $ticket['correlation_id'];
		}

		// 3. Reject VOIDED tickets
		if ($ticket['status'] === 'VOIDED')
		{
			$msg = 'Tiket telah dibatalkan (VOIDED) dan tidak dapat digunakan.';
			return $this->finalizeScan(
				false,
				409,
				'VOIDED',
				$msg,
				$ticketPublicId,
				$eventRefSelected,
				$actualEventRef,
				$staffId,
				$correlationId,
				'VALID',
				$start,
				$this->publicTicketView($ticket)
			);
		}

		// 4. Reject WRONG_EVENT scans
		if ($eventRefSelected === '' || $actualEventRef !== $eventRefSelected)
		{
			$msg = 'Tiket ini terdaftar untuk acara "' . $ticket['event_title_snapshot'] . '", sedangkan pemindai sedang memilih acara "' . $eventRefSelected . '".';
			return $this->finalizeScan(
				false,
				409,
				'WRONG_EVENT',
				$msg,
				$ticketPublicId,
				$eventRefSelected,
				$actualEventRef,
				$staffId,
				$correlationId,
				'VALID',
				$start,
				$this->publicTicketView($ticket)
			);
		}

		// 5. Atomic single-use transition (ADR 0002)
		$nowSql = date('Y-m-d H:i:s');
		$checkedIn = $this->model->checkInTicketAtomic($ticketPublicId, $eventRefSelected, $staffId, $nowSql);
		$fresh = $this->model->getTicketByPublicId($ticketPublicId);

		if ($checkedIn)
		{
			$msg = 'Tiket valid. Silakan masuk.';
			return $this->finalizeScan(
				true,
				200,
				'VALID',
				$msg,
				$ticketPublicId,
				$eventRefSelected,
				$actualEventRef,
				$staffId,
				$correlationId,
				'VALID',
				$start,
				$fresh !== null ? $this->publicTicketView($fresh) : null
			);
		}

		// Re-fetch determines whether race lost to DUPLICATE check-in or VOIDED
		if ($fresh !== null && $fresh['status'] === 'VOIDED')
		{
			$msg = 'Tiket telah dibatalkan (VOIDED) dan tidak dapat digunakan.';
			return $this->finalizeScan(
				false,
				409,
				'VOIDED',
				$msg,
				$ticketPublicId,
				$eventRefSelected,
				$actualEventRef,
				$staffId,
				$correlationId,
				'VALID',
				$start,
				$this->publicTicketView($fresh)
			);
		}

		$firstAt = ($fresh !== null && ! empty($fresh['checked_in_at'])) ? (string) $fresh['checked_in_at'] : '-';
		$msg = 'Tiket sudah digunakan sebelumnya pada ' . $firstAt . '.';
		return $this->finalizeScan(
			false,
			409,
			'DUPLICATE',
			$msg,
			$ticketPublicId,
			$eventRefSelected,
			$actualEventRef,
			$staffId,
			$correlationId,
			'VALID',
			$start,
			$fresh !== null ? $this->publicTicketView($fresh) : null
		);
	}

	/**
	 * Void an ISSUED ticket (used by Admin refund/revocation workflow).
	 *
	 * @return array{ok:bool,http_status:int,ticket:?array,error:?string}
	 */
	public function voidTicket(string $ticketPublicId, int $staffId, string $corrId = ''): array
	{
		$cleanId = strtolower(trim($ticketPublicId));
		if (preg_match('/^[a-f0-9]{32}$/', $cleanId) !== 1)
		{
			return array('ok' => false, 'http_status' => 404, 'ticket' => null, 'error' => 'ticket_not_found');
		}

		$existing = $this->model->getTicketByPublicId($cleanId);
		if ($existing === null)
		{
			return array('ok' => false, 'http_status' => 404, 'ticket' => null, 'error' => 'ticket_not_found');
		}

		if ($existing['status'] !== 'ISSUED')
		{
			return array(
				'ok' => false,
				'http_status' => 409,
				'ticket' => $this->publicTicketView($existing),
				'error' => ($existing['status'] === 'VOIDED') ? 'already_voided' : 'already_checked_in',
			);
		}

		$updated = $this->model->voidTicketAtomic($cleanId);
		$fresh = $this->model->getTicketByPublicId($cleanId);
		if ( ! $updated)
		{
			return array(
				'ok' => false,
				'http_status' => 409,
				'ticket' => $fresh !== null ? $this->publicTicketView($fresh) : null,
				'error' => 'ticket_not_issuable_for_void',
			);
		}

		$logged = false;
		if ($this->telemetry !== null)
		{
			$this->telemetry->recordHop(array(
				'correlation_id' => $corrId !== '' ? $corrId : (string) $existing['correlation_id'],
				'source_service' => 'CORE',
				'target_service' => 'GATE',
				'protocol' => 'REST',
				'http_method' => 'POST',
				'endpoint' => '/gate/api/v1/tickets/' . $cleanId . '/void',
				'http_status' => 200,
				'hmac_status' => 'VALID',
				'idempotency_status' => 'NA',
				'latency_ms' => 0,
				'payload_summary' => array(
					'ticket_public_id' => $cleanId,
					'status' => 'VOIDED',
					'staff_id' => $staffId,
				),
			));
			$logged = true;
		}

		return array(
			'ok' => true,
			'http_status' => 200,
			'ticket' => $fresh !== null ? $this->publicTicketView($fresh) : null,
			'error' => null,
			'logged' => $logged,
		);
	}

	private function finalizeScan(
		bool $ok,
		int $httpStatus,
		string $verdict,
		string $message,
		?string $ticketPublicId,
		string $eventRefSelected,
		?string $eventRefActual,
		int $staffId,
		string $correlationId,
		string $hmacStatus,
		float $start,
		?array $ticketView
	): array
	{
		$safeMessage = EaiTelemetryModule::sanitizeString($message);
		$this->model->insertScanAudit(array(
			'ticket_public_id' => $ticketPublicId,
			'event_ref_selected' => $eventRefSelected,
			'event_ref_actual' => $eventRefActual,
			'verdict' => $verdict,
			'staff_id' => $staffId,
			'correlation_id' => $correlationId,
			'message' => $safeMessage,
		));

		$latencyMs = (int) round((microtime(true) - $start) * 1000);
		if ($this->telemetry !== null)
		{
			$this->telemetry->recordHop(array(
				'correlation_id' => $correlationId,
				'source_service' => 'GATE',
				'target_service' => 'GATE',
				'protocol' => 'SCAN',
				'http_method' => 'POST',
				'endpoint' => '/gate/api/v1/checkin',
				'http_status' => $httpStatus,
				'hmac_status' => $hmacStatus,
				'idempotency_status' => ($verdict === 'DUPLICATE') ? 'DUPLICATE' : 'NA',
				'latency_ms' => $latencyMs,
				'payload_summary' => array(
					'verdict' => $verdict,
					'ticket_public_id' => $ticketPublicId,
					'event_ref_selected' => $eventRefSelected,
					'event_ref_actual' => $eventRefActual,
					'staff_id' => $staffId,
				),
			));
		}

		return array(
			'ok' => $ok,
			'http_status' => $httpStatus,
			'verdict' => $verdict,
			'message' => $safeMessage,
			'ticket' => $ticketView,
		);
	}

	private function publicTicketView(array $row): array
	{
		return array(
			'ticket_public_id' => (string) $row['ticket_public_id'],
			'order_code' => (string) $row['order_code'],
			'ticket_index' => (int) $row['ticket_index'],
			'event_ref' => (string) $row['event_ref'],
			'event_title_snapshot' => (string) $row['event_title_snapshot'],
			'tier_name_snapshot' => (string) $row['tier_name_snapshot'],
			'holder_name' => (string) $row['holder_name'],
			'status' => (string) $row['status'],
			'checked_in_at' => $row['checked_in_at'],
			'issued_at' => (string) $row['issued_at'],
		);
	}
}
