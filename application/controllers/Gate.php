<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'models/Gate_model.php';
require_once APPPATH . 'models/Eai_model.php';
require_once APPPATH . 'libraries/tiketsync/HmacSigner.php';
require_once APPPATH . 'libraries/tiketsync/EaiTelemetryModule.php';
require_once APPPATH . 'libraries/tiketsync/InternalHttpClient.php';
require_once APPPATH . 'libraries/tiketsync/PureSvgQr.php';
require_once APPPATH . 'libraries/tiketsync/TicketSignerModule.php';
require_once APPPATH . 'libraries/tiketsync/GateCheckInModule.php';
require_once APPPATH . 'libraries/tiketsync/OutboxDispatcherModule.php';

/**
 * Service 3 (Gate, Ticket & Notification Hub) HTTP controller.
 * - /gate/api/v1/{issue,orders,summary,void} : INTERNAL_EAI_SECRET HMAC-protected REST endpoints.
 * - /gate/scanner & /gate/api/v1/checkin     : GATE / ADMIN staff session required.
 * - /gate/outbox/dispatch                    : ADMIN staff session required.
 */
#[AllowDynamicProperties]
class Gate extends MY_Controller
{
	/** @var Gate_model */
	private $gateModel;

	/** @var EaiTelemetryModule */
	private $telemetry;

	/** @var InternalHttpClient */
	private $httpClient;

	/** @var TicketSignerModule */
	private $signer;

	/** @var GateCheckInModule */
	private $checkInModule;

	/** @var OutboxDispatcherModule */
	private $outboxDispatcher;

	/** @var string */
	private $internalSecret;

	public function __construct()
	{
		parent::__construct();
		$this->gateModel = new Gate_model();
		$eaiModel = new Eai_model();
		$this->telemetry = new EaiTelemetryModule($eaiModel);
		$this->httpClient = new InternalHttpClient($this->telemetry);
		$this->signer = new TicketSignerModule($this->gateModel);
		$this->checkInModule = new GateCheckInModule($this->gateModel, $this->signer, $this->telemetry);
		$this->outboxDispatcher = new OutboxDispatcherModule($this->gateModel, $this->telemetry, array(), $this->signer);
		$this->internalSecret = (string) tiketsync_config('INTERNAL_EAI_SECRET');
	}

	/**
	 * POST /gate/api/v1/issue — Idempotently issue tickets for a paid order (HMAC required).
	 */
	public function api_issue(): void
	{
		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$rawBody = $this->readRawBody();
		$pathAndQuery = $this->currentPathAndQuery();
		$headers = $this->collectRequestHeaders();
		$corrId = trim((string) (HmacSigner::getHeader($headers, 'X-Correlation-ID') ?? ''));

		if ( ! $this->verifyInternalHmac('POST', $pathAndQuery, $rawBody, $headers, $corrId))
		{
			return;
		}

		$payload = json_decode($rawBody, true);
		if ( ! is_array($payload))
		{
			$this->jsonResponse(400, array('error' => 'invalid_json'));
			return;
		}

		if ($corrId === '' && isset($payload['correlation_id']))
		{
			$corrId = trim((string) $payload['correlation_id']);
		}

		$res = $this->signer->issueTicketsForOrder($payload, $corrId);
		$this->output->set_header('X-Hmac-Status: VALID');
		if ( ! $res['ok'])
		{
			$this->jsonResponse((int) $res['http_status'], array('error' => (string) $res['error']));
			return;
		}

		$this->output->set_header('X-Idempotency-Status: ' . (string) $res['idempotency_status']);
		$this->jsonResponse((int) $res['http_status'], array(
			'ok' => true,
			'order_code' => (string) $payload['order_code'],
			'issued_count' => (int) $res['issued_count'],
			'tickets' => $res['tickets'],
		));
	}

	/**
	 * GET /gate/api/v1/orders/{order_code}/tickets — Fetch tickets with freshly signed TS1 tokens (HMAC required).
	 */
	public function api_order_tickets(string $orderCode = ''): void
	{
		if (strtoupper((string) $this->input->method(true)) !== 'GET')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$pathAndQuery = $this->currentPathAndQuery();
		$headers = $this->collectRequestHeaders();
		$corrId = trim((string) (HmacSigner::getHeader($headers, 'X-Correlation-ID') ?? ''));

		if ( ! $this->verifyInternalHmac('GET', $pathAndQuery, '', $headers, $corrId))
		{
			return;
		}

		$this->output->set_header('X-Hmac-Status: VALID');
		if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $orderCode) !== 1)
		{
			$this->jsonResponse(404, array('error' => 'order_not_found'));
			return;
		}

		$tickets = $this->signer->getTicketsWithSignedTokens($orderCode);
		$this->jsonResponse(200, array(
			'order_code' => $orderCode,
			'tickets' => $tickets,
		));
	}

	/**
	 * GET /gate/api/v1/tickets — List recent tickets without signed QR tokens (HMAC required).
	 */
	public function api_tickets(): void
	{
		if (strtoupper((string) $this->input->method(true)) !== 'GET')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$pathAndQuery = $this->currentPathAndQuery();
		$headers = $this->collectRequestHeaders();
		$corrId = trim((string) (HmacSigner::getHeader($headers, 'X-Correlation-ID') ?? ''));

		if ( ! $this->verifyInternalHmac('GET', $pathAndQuery, '', $headers, $corrId))
		{
			return;
		}

		$limitRaw = (int) $this->input->get('limit', true);
		$limit = ($limitRaw > 0) ? min(200, $limitRaw) : 50;
		$orderCode = trim((string) $this->input->get('order_code', true));
		$ticketPublicId = strtolower(trim((string) $this->input->get('ticket_public_id', true)));
		$rawRefs = trim((string) $this->input->get('event_refs', true));
		$eventRefs = null;
		if ($rawRefs !== '')
		{
			$eventRefs = array();
			foreach (explode(',', $rawRefs) as $slugPart)
			{
				$s = trim($slugPart);
				if ($s !== '' && preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $s) === 1)
				{
					$eventRefs[] = $s;
				}
			}
		}

		if ($orderCode !== '' && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $orderCode) !== 1)
		{
			$this->output->set_header('X-Hmac-Status: VALID');
			$this->jsonResponse(200, array('tickets' => array()));
			return;
		}
		if ($ticketPublicId !== '' && preg_match('/^[a-f0-9]{32}$/', $ticketPublicId) !== 1)
		{
			$this->output->set_header('X-Hmac-Status: VALID');
			$this->jsonResponse(200, array('tickets' => array()));
			return;
		}

		$this->output->set_header('X-Hmac-Status: VALID');
		$this->jsonResponse(200, array(
			'tickets' => $this->gateModel->listTickets($limit, $orderCode, $eventRefs, $ticketPublicId),
		));
	}

	/**
	 * GET /gate/api/v1/outbox — Return recent outbox metadata plus freshly signed QR tokens in memory (HMAC required).
	 */
	public function api_outbox(): void
	{
		if (strtoupper((string) $this->input->method(true)) !== 'GET')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$pathAndQuery = $this->currentPathAndQuery();
		$headers = $this->collectRequestHeaders();
		$corrId = trim((string) (HmacSigner::getHeader($headers, 'X-Correlation-ID') ?? ''));

		if ( ! $this->verifyInternalHmac('GET', $pathAndQuery, '', $headers, $corrId))
		{
			return;
		}

		$limitRaw = (int) $this->input->get('limit', true);
		$limit = ($limitRaw > 0) ? min(100, $limitRaw) : 30;
		$messages = $this->gateModel->listOutboxMessages($limit);

		$enriched = array();
		foreach ($messages as $msg)
		{
			$payload = json_decode((string) ($msg['payload_json'] ?? '{}'), true);
			$publicIds = (is_array($payload) && isset($payload['ticket_public_ids']) && is_array($payload['ticket_public_ids']))
				? $payload['ticket_public_ids']
				: array();

			$orderTickets = $this->gateModel->getTicketsByOrderCode((string) $msg['order_code']);
			$ticketIndexMap = array();
			foreach ($orderTickets as $ot)
			{
				$pid = (string) $ot['ticket_public_id'];
				$ticketIndexMap[$pid] = array(
					'ticket_public_id' => $pid,
					'ticket_index' => (int) $ot['ticket_index'],
					'status' => (string) $ot['status'],
					'holder_name' => (string) $ot['holder_name'],
					'event_title_snapshot' => (string) $ot['event_title_snapshot'],
					'tier_name_snapshot' => (string) $ot['tier_name_snapshot'],
				);
			}

			if (count($publicIds) === 0)
			{
				$publicIds = array_keys($ticketIndexMap);
			}

			$qrTokens = array();
			$ticketsMeta = array();
			foreach ($publicIds as $rawPid)
			{
				$pid = strtolower(trim((string) $rawPid));
				if (preg_match('/^[a-f0-9]{32}$/', $pid) === 1)
				{
					$qrTokens[$pid] = $this->signer->signTicket($pid);
					if (isset($ticketIndexMap[$pid]))
					{
						$ticketsMeta[] = $ticketIndexMap[$pid];
					}
				}
			}

			unset($msg['claim_token']);
			$msg['qr_tokens'] = $qrTokens;
			$msg['tickets_meta'] = $ticketsMeta;
			$enriched[] = $msg;
		}

		$this->output->set_header('X-Hmac-Status: VALID');
		$this->jsonResponse(200, array('messages' => $enriched));
	}

	/**
	 * GET /gate/api/v1/summary — Gate aggregate KPI summary (HMAC required).
	 */
	public function api_summary(): void
	{
		if (strtoupper((string) $this->input->method(true)) !== 'GET')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$pathAndQuery = $this->currentPathAndQuery();
		$headers = $this->collectRequestHeaders();
		$corrId = trim((string) (HmacSigner::getHeader($headers, 'X-Correlation-ID') ?? ''));

		if ( ! $this->verifyInternalHmac('GET', $pathAndQuery, '', $headers, $corrId))
		{
			return;
		}

		$rawRefs = trim((string) $this->input->get('event_refs', true));
		$eventRefs = null;
		if ($rawRefs !== '')
		{
			$eventRefs = array();
			foreach (explode(',', $rawRefs) as $slugPart)
			{
				$s = trim($slugPart);
				if ($s !== '' && preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $s) === 1)
				{
					$eventRefs[] = $s;
				}
			}
		}

		$this->output->set_header('X-Hmac-Status: VALID');
		$this->jsonResponse(200, $this->gateModel->getSummaryMetrics($eventRefs));
	}

	/**
	 * POST /gate/api/v1/tickets/{ticket_public_id}/void — Void an ISSUED ticket (HMAC required).
	 */
	public function api_void_ticket(string $ticketPublicId = ''): void
	{
		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$rawBody = $this->readRawBody();
		$pathAndQuery = $this->currentPathAndQuery();
		$headers = $this->collectRequestHeaders();
		$corrId = trim((string) (HmacSigner::getHeader($headers, 'X-Correlation-ID') ?? ''));

		if ( ! $this->verifyInternalHmac('POST', $pathAndQuery, $rawBody, $headers, $corrId))
		{
			return;
		}

		$payload = ($rawBody !== '') ? json_decode($rawBody, true) : array();
		$staffId = (is_array($payload) && isset($payload['staff_id'])) ? (int) $payload['staff_id'] : 0;

		$res = $this->checkInModule->voidTicket($ticketPublicId, $staffId, $corrId);
		$this->output->set_header('X-Hmac-Status: VALID');
		if ( ! $res['ok'])
		{
			$this->jsonResponse((int) $res['http_status'], array(
				'error' => (string) $res['error'],
				'ticket' => $res['ticket'],
			));
			return;
		}

		if ( ! empty($res['logged']))
		{
			$this->output->set_header('X-Telemetry-Logged: 1');
		}
		$this->jsonResponse(200, array(
			'ok' => true,
			'ticket' => $res['ticket'],
		));
	}

	/**
	 * GET /gate/scanner — Staff QR scanner page (GATE / ORGANIZER / ADMIN).
	 * Fetches event list strictly via signed internal GET /api/internal/events.
	 */
	public function scanner(): void
	{
		$staff = $this->requireStaff(array('GATE', 'ORGANIZER', 'ADMIN'));
		$isScoped = ($staff['role'] !== 'ADMIN' && ! empty($staff['organizer_id']));
		if ($staff['role'] === 'ORGANIZER' && empty($staff['organizer_id']))
		{
			show_error('Akun penyelenggara belum terhubung ke profil penyelenggara.', 403, 'Akses Ditolak');
			return;
		}
		$orgId = $isScoped ? (int) $staff['organizer_id'] : null;
		$eventsPath = ($orgId !== null) ? ('/api/internal/events?organizer_id=' . $orgId) : '/api/internal/events';

		$events = array();
		$allowedSlugs = null;
		$resp = $this->httpClient->request('GATE', 'CORE', 'GET', $eventsPath, array(), array('log_telemetry' => false));
		if ((int) ($resp['status'] ?? 0) === 200 && isset($resp['json']['events']) && is_array($resp['json']['events']))
		{
			$events = $resp['json']['events'];
			if ($isScoped)
			{
				$allowedSlugs = array();
				foreach ($events as $ev)
				{
					$allowedSlugs[] = (string) ($ev['slug'] ?? '');
				}
			}
		}
		elseif ($isScoped)
		{
			$allowedSlugs = array();
		}

		$this->load->view('gate/scanner', array(
			'staff' => $staff,
			'events' => $events,
			'audits' => $this->gateModel->getRecentScanAudits(20, $allowedSlugs),
			'csrf_name' => $this->security->get_csrf_token_name(),
			'csrf_hash' => $this->security->get_csrf_hash(),
		));
	}

	/**
	 * POST /gate/api/v1/checkin — Atomic single-use QR check-in (GATE / ORGANIZER / ADMIN session required).
	 */
	public function api_checkin(): void
	{
		$staff = $this->requireStaff(array('GATE', 'ORGANIZER', 'ADMIN'));

		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		if ($staff['role'] === 'ORGANIZER' && empty($staff['organizer_id']))
		{
			$this->jsonResponse(403, array('ok' => false, 'verdict' => 'WRONG_EVENT', 'error' => 'organizer_unassigned'));
			return;
		}

		$rawBody = $this->readRawBody();
		$payload = ($rawBody !== '') ? json_decode($rawBody, true) : null;
		if ( ! is_array($payload))
		{
			$rawToken = (string) $this->input->post('qr_token', false);
			$eventRef = (string) $this->input->post('event_ref', true);
		}
		else
		{
			$rawToken = (string) ($payload['qr_token'] ?? ($payload['token'] ?? ''));
			$eventRef = (string) ($payload['event_ref'] ?? '');
		}

		if ($staff['role'] !== 'ADMIN' && ! empty($staff['organizer_id']))
		{
			$orgId = (int) $staff['organizer_id'];
			$resp = $this->httpClient->request('GATE', 'CORE', 'GET', '/api/internal/events?organizer_id=' . $orgId, array(), array('log_telemetry' => false));
			$allowedSlugs = array();
			if ((int) ($resp['status'] ?? 0) === 200 && isset($resp['json']['events']) && is_array($resp['json']['events']))
			{
				foreach ($resp['json']['events'] as $ev)
				{
					$allowedSlugs[] = (string) ($ev['slug'] ?? '');
				}
			}
			if ( ! in_array(trim($eventRef), $allowedSlugs, true))
			{
				$this->jsonResponse(403, array(
					'ok' => false,
					'verdict' => 'WRONG_EVENT',
					'error' => 'forbidden_event',
					'message' => 'Akun ini tidak memiliki izin memindai tiket untuk acara tersebut.',
				));
				return;
			}
		}

		$corrId = trim((string) ($this->input->get_request_header('X-Correlation-ID', true) ?: ''));
		$res = $this->checkInModule->checkIn($rawToken, $eventRef, (int) $staff['id'], $corrId);
		$this->jsonResponse((int) $res['http_status'], $res);
	}

	/**
	 * POST /gate/outbox/dispatch — Manual leased outbox dispatch trigger (ADMIN only).
	 */
	public function outbox_dispatch(): void
	{
		$this->requireStaff(array('ADMIN'));

		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$limitRaw = (int) $this->input->post('limit', true);
		$limit = ($limitRaw > 0) ? min(50, $limitRaw) : 5;
		$result = $this->outboxDispatcher->dispatchPending($limit, array(
			'base_url' => base_url(),
		));

		$accept = (string) $this->input->get_request_header('Accept', true);
		if (stripos($accept, 'application/json') !== false || $this->input->is_ajax_request())
		{
			$this->jsonResponse(200, array('ok' => true, 'result' => $result));
			return;
		}

		redirect(base_url('admin/mailbox'));
	}

	private function verifyInternalHmac(string $method, string $pathAndQuery, string $rawBody, array $headers, string $corrId): bool
	{
		$verdict = HmacSigner::verifyRequest($method, $pathAndQuery, $rawBody, $headers, $this->internalSecret);
		if ($verdict['ok'])
		{
			return true;
		}

		$sourceHeader = HmacSigner::getHeader($headers, 'X-Source-Service');
		$source = ($sourceHeader !== null && trim($sourceHeader) !== '') ? strtoupper(trim($sourceHeader)) : 'CORE';
		$this->telemetry->recordHop(array(
			'correlation_id' => $corrId,
			'source_service' => $source,
			'target_service' => 'GATE',
			'protocol' => 'REST',
			'http_method' => $method,
			'endpoint' => $pathAndQuery,
			'http_status' => 401,
			'hmac_status' => 'INVALID',
			'idempotency_status' => 'NA',
			'latency_ms' => 0,
			'payload_summary' => array(
				'error' => $verdict['reason'],
				'body_bytes' => strlen($rawBody),
			),
		));

		$this->output->set_header('X-Hmac-Status: INVALID');
		$this->output->set_header('X-Telemetry-Logged: 1');
		$this->jsonResponse(401, array('error' => $verdict['reason']));
		return false;
	}

	private function collectRequestHeaders(): array
	{
		$headers = array();
		if (function_exists('getallheaders'))
		{
			$raw = getallheaders();
			if (is_array($raw))
			{
				foreach ($raw as $k => $v)
				{
					$headers[(string) $k] = (string) $v;
				}
			}
		}

		foreach ($_SERVER as $k => $v)
		{
			if (strpos((string) $k, 'HTTP_') === 0 && is_string($v))
			{
				$headers[(string) $k] = $v;
			}
		}

		return $headers;
	}

	private function currentPathAndQuery(): string
	{
		$path = '/' . ltrim((string) uri_string(), '/');
		$rawUri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
		$qs = ($rawUri !== '') ? (string) (parse_url($rawUri, PHP_URL_QUERY) ?? '') : '';
		if ($qs === '' && isset($_SERVER['QUERY_STRING']))
		{
			$qs = (string) $_SERVER['QUERY_STRING'];
		}
		return HmacSigner::normalizePathAndQuery($qs !== '' ? ($path . '?' . $qs) : $path);
	}
}
