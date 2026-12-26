<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'models/Syncpay_model.php';
require_once APPPATH . 'models/Eai_model.php';
require_once APPPATH . 'libraries/tiketsync/HmacSigner.php';
require_once APPPATH . 'libraries/tiketsync/EaiTelemetryModule.php';
require_once APPPATH . 'libraries/tiketsync/LocalSignedHttpKernel.php';
require_once APPPATH . 'libraries/tiketsync/InternalHttpClient.php';
require_once APPPATH . 'libraries/tiketsync/SyncPayEngine.php';

/**
 * Service 2 (SyncPay Gateway) HTTP controller.
 * - /syncpay/api/v1/* : INTERNAL_EAI_SECRET HMAC-protected REST endpoints.
 * - /syncpay/pay/*    : Buyer payment simulation page (128-bit charge_id capability URL).
 * - /syncpay/console* : ADMIN-only sandbox console for webhook resend & signature tamper tests.
 */
#[AllowDynamicProperties]
class Syncpay extends MY_Controller
{
	/** @var Syncpay_model */
	private $syncpayModel;

	/** @var EaiTelemetryModule */
	private $telemetry;

	/** @var InternalHttpClient */
	private $httpClient;

	/** @var SyncPayEngine */
	private $engine;

	/** @var string */
	private $internalSecret;

	public function __construct()
	{
		parent::__construct();
		$this->syncpayModel = new Syncpay_model();
		$eaiModel = new Eai_model();
		$this->telemetry = new EaiTelemetryModule($eaiModel);
		$this->httpClient = new InternalHttpClient($this->telemetry);
		$this->engine = new SyncPayEngine($this->syncpayModel, $this->httpClient);
		$this->internalSecret = (string) tiketsync_config('INTERNAL_EAI_SECRET');

		SyncPayEngine::registerLocalRoutes($this->httpClient->getLocalKernel(), $this->engine);
	}

	/**
	 * POST /syncpay/api/v1/charges — Create or return idempotent charge (HMAC required).
	 */
	public function api_create_charge(): void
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

		$res = $this->engine->createOrGetCharge($payload, $corrId);
		$this->output->set_header('X-Hmac-Status: VALID');
		if ( ! $res['ok'])
		{
			$this->jsonResponse((int) $res['http_status'], array('error' => (string) $res['error']));
			return;
		}

		$idempStatus = (string) ($res['idempotency_status'] ?? ($res['created'] ? 'NEW' : 'DUPLICATE'));
		$this->output->set_header('X-Idempotency-Status: ' . $idempStatus);
		$this->jsonResponse((int) $res['http_status'], $res['charge']);
	}

	/**
	 * GET /syncpay/api/v1/charges/{charge_id} — Fetch charge status (HMAC required).
	 */
	public function api_get_charge(string $chargeId = ''): void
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
		$charge = $this->engine->getCharge($chargeId);
		if ($charge === null)
		{
			$this->jsonResponse(404, array('error' => 'charge_not_found'));
			return;
		}

		$this->jsonResponse(200, $charge);
	}

	/**
	 * GET /syncpay/pay/{charge_id} — Public sandbox checkout page for buyer.
	 */
	public function pay(string $chargeId = ''): void
	{
		$charge = $this->findRawCharge($chargeId);
		if ($charge === null)
		{
			show_404();
			return;
		}

		$this->load->view('syncpay/pay', array(
			'charge' => $charge,
			'csrf_name' => $this->security->get_csrf_token_name(),
			'csrf_hash' => $this->security->get_csrf_hash(),
			'error' => null,
		));
	}

	/**
	 * GET /syncpay/pay/{charge_id}/status — Read-only safe HTTP GET status poller (zero DB writes).
	 */
	public function pay_status(string $chargeId = ''): void
	{
		@session_write_close();
		if (strtoupper((string) $this->input->method(true)) !== 'GET')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$rawCharge = $this->findRawCharge($chargeId);
		if ($rawCharge === null)
		{
			$this->jsonResponse(404, array('ok' => false, 'error' => 'charge_not_found'));
			return;
		}

		$delaySeconds = max(1, (int) tiketsync_config('SYNCPAY_AUTO_SETTLE_SECONDS', 5));
		$status = (string) $rawCharge['status'];
		$shouldProcess = false;
		$remaining = 0;

		if ($status === 'PENDING')
		{
			$nowTs = time();
			$nowSql = date('Y-m-d H:i:s', $nowTs);
			if ((string) $rawCharge['expires_at'] <= $nowSql)
			{
				$shouldProcess = true;
				$remaining = 0;
			}
			else
			{
				$createdTs = strtotime((string) ($rawCharge['created_at'] ?? ''));
				$elapsed = ($createdTs !== false) ? max(0, $nowTs - $createdTs) : $delaySeconds;
				if ($elapsed >= $delaySeconds)
				{
					$shouldProcess = true;
					$remaining = 0;
				}
				else
				{
					$remaining = max(1, $delaySeconds - $elapsed);
				}
			}
		}

		$charge = $this->engine->getCharge((string) $rawCharge['charge_id']);
		$redirectUrl = $this->resolveSafeReturnUrl(
			(string) ($rawCharge['return_url'] ?? ''),
			(string) ($rawCharge['external_order_code'] ?? '')
		);

		$this->jsonResponse(200, array(
			'ok' => true,
			'charge' => $charge,
			'should_process' => $shouldProcess,
			'remaining_verify_seconds' => $remaining,
			'redirect_url' => $redirectUrl,
		));
	}

	/**
	 * POST /syncpay/pay/{charge_id}/process — State-mutating backend auto-settlement endpoint (CSRF-protected).
	 */
	public function pay_process(string $chargeId = ''): void
	{
		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$delaySeconds = max(1, (int) tiketsync_config('SYNCPAY_AUTO_SETTLE_SECONDS', 5));
		$res = $this->engine->autoSettleIfReady($chargeId, $delaySeconds);
		if ( ! $res['ok'] || ! is_array($res['charge']))
		{
			$this->jsonResponse((int) $res['http_status'], array('ok' => false, 'error' => (string) ($res['error'] ?? 'charge_not_found')));
			return;
		}

		$charge = $res['charge'];
		$redirectUrl = $this->resolveSafeReturnUrl(
			(string) ($charge['return_url'] ?? ''),
			(string) ($charge['external_order_code'] ?? '')
		);

		$this->jsonResponse(200, array(
			'ok' => true,
			'charge' => $charge,
			'remaining_verify_seconds' => (int) ($res['remaining_verify_seconds'] ?? 0),
			'redirect_url' => $redirectUrl,
		));
	}

	/**
	 * POST /syncpay/pay/{charge_id}/confirm — Switch channel or confirm PAID/FAILED/EXPIRED.
	 */
	public function confirm(string $chargeId = ''): void
	{
		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$charge = $this->findRawCharge($chargeId);
		if ($charge === null)
		{
			if ($this->wantsJsonResponse())
			{
				$this->jsonResponse(404, array('error' => 'charge_not_found'));
				return;
			}
			show_404();
			return;
		}

		$action = strtolower(trim((string) $this->input->post('action', true)));
		$channel = strtoupper(trim((string) $this->input->post('channel', true)));
		$outcome = strtoupper(trim((string) $this->input->post('outcome', true)));

		if ($action === 'switch_channel' || ($channel !== '' && $outcome === ''))
		{
			$sw = $this->engine->switchChannel((string) $charge['charge_id'], $channel);
			if ($this->wantsJsonResponse())
			{
				$this->jsonResponse((int) $sw['http_status'], $sw);
				return;
			}
			redirect(base_url('syncpay/pay/' . rawurlencode((string) $charge['charge_id'])));
			return;
		}

		if ($outcome === '')
		{
			$outcome = 'PAID';
		}

		// Lock direct manual PAID/FAILED/EXPIRED confirmation from public callers unless ADMIN or explicitly enabled.
		$allowDirect = (string) tiketsync_config('SYNCPAY_ALLOW_DIRECT_CONFIRM', '0') === '1';
		$staff = $this->session->userdata('tiketsync_staff');
		$isAdmin = is_array($staff) && ($staff['role'] ?? '') === 'ADMIN';
		if ( ! $allowDirect && ! $isAdmin)
		{
			$this->jsonResponse(403, array(
				'ok' => false,
				'error' => 'direct_confirm_disabled',
				'message' => 'Konfirmasi manual dinonaktifkan. Pembayaran diverifikasi otomatis oleh sistem.',
			));
			return;
		}

		if ( ! in_array($outcome, SyncPayEngine::ALLOWED_OUTCOMES, true))
		{
			if ($this->wantsJsonResponse())
			{
				$this->jsonResponse(422, array('ok' => false, 'http_status' => 422, 'charge' => null, 'webhook' => null, 'error' => 'invalid_outcome'));
				return;
			}
			$this->output->set_status_header(422);
			$this->load->view('syncpay/pay', array(
				'charge' => $charge,
				'csrf_name' => $this->security->get_csrf_token_name(),
				'csrf_hash' => $this->security->get_csrf_hash(),
				'error' => 'Status pembayaran tidak valid.',
			));
			return;
		}

		if ($channel !== '' && $channel !== (string) $charge['channel'] && $charge['status'] === 'PENDING')
		{
			$this->engine->switchChannel((string) $charge['charge_id'], $channel);
		}

		$res = $this->engine->confirmCharge(
			(string) $charge['charge_id'],
			$outcome,
			(string) $charge['correlation_id']
		);

		if ($this->wantsJsonResponse())
		{
			$this->jsonResponse((int) $res['http_status'], $res);
			return;
		}

		redirect($this->resolveSafeReturnUrl((string) $charge['return_url'], (string) $charge['external_order_code']));
	}

	/**
	 * GET /syncpay/console — ADMIN-only sandbox charge & webhook delivery console.
	 */
	public function console(): void
	{
		$staff = $this->requireStaff(array('ADMIN'));

		$this->load->view('syncpay/console', array(
			'staff' => $staff,
			'charges' => $this->syncpayModel->listCharges(50),
			'deliveries' => $this->syncpayModel->getRecentDeliveries(50),
			'csrf_name' => $this->security->get_csrf_token_name(),
			'csrf_hash' => $this->security->get_csrf_hash(),
		));
	}

	/**
	 * POST /syncpay/console/resend/{charge_id} — ADMIN-only duplicate webhook resend.
	 */
	public function console_resend(string $chargeId = ''): void
	{
		$this->requireStaff(array('ADMIN'));

		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$charge = $this->findRawCharge($chargeId);
		if ($charge === null)
		{
			$this->jsonResponse(404, array('error' => 'charge_not_found'));
			return;
		}

		$status = (string) $charge['status'];
		if ( ! in_array($status, SyncPayEngine::ALLOWED_OUTCOMES, true))
		{
			$this->jsonResponse(409, array('error' => 'charge_not_finalized'));
			return;
		}

		$eventType = 'PAYMENT_' . $status;
		$attempt = $this->syncpayModel->getNextAttemptNumber((string) $charge['charge_id'], $eventType);
		$delivery = $this->engine->dispatchWebhook($charge, $eventType, false, $attempt);

		if ($this->wantsJsonResponse())
		{
			$this->jsonResponse(200, array('ok' => true, 'delivery' => $delivery));
			return;
		}

		redirect(base_url('syncpay/console'));
	}

	/**
	 * POST /syncpay/console/tamper/{charge_id} — ADMIN-only tampered HMAC webhook test.
	 */
	public function console_tamper(string $chargeId = ''): void
	{
		$this->requireStaff(array('ADMIN'));

		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$charge = $this->findRawCharge($chargeId);
		if ($charge === null)
		{
			$this->jsonResponse(404, array('error' => 'charge_not_found'));
			return;
		}

		$status = (string) $charge['status'];
		$eventType = in_array($status, SyncPayEngine::ALLOWED_OUTCOMES, true)
			? ('PAYMENT_' . $status)
			: 'PAYMENT_PAID';
		$attempt = $this->syncpayModel->getNextAttemptNumber((string) $charge['charge_id'], $eventType);
		$delivery = $this->engine->dispatchWebhook($charge, $eventType, true, $attempt);

		if ($this->wantsJsonResponse())
		{
			$this->jsonResponse(200, array('ok' => true, 'delivery' => $delivery));
			return;
		}

		redirect(base_url('syncpay/console'));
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
			'target_service' => 'SYNCPAY',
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

	private function findRawCharge(string $chargeId): ?array
	{
		$clean = strtolower(trim($chargeId));
		if (preg_match('/^[a-f0-9]{32}$/', $clean) !== 1)
		{
			return null;
		}

		return $this->syncpayModel->getChargeById($clean);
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

	private function resolveSafeReturnUrl(string $rawUrl, string $orderCode): string
	{
		$fallback = base_url('order/' . rawurlencode($orderCode));
		$trimmed = trim($rawUrl);
		if ($trimmed === '')
		{
			return $fallback;
		}

		if ($trimmed[0] === '/')
		{
			if (isset($trimmed[1]) && $trimmed[1] === '/')
			{
				return $fallback;
			}
			return base_url(ltrim($trimmed, '/'));
		}

		$parts = parse_url($trimmed);
		$baseParts = parse_url(base_url());
		if (is_array($parts) && is_array($baseParts)
			&& isset($parts['scheme'], $parts['host'], $baseParts['host'])
			&& in_array(strtolower((string) $parts['scheme']), array('http', 'https'), true)
			&& strtolower((string) $parts['host']) === strtolower((string) $baseParts['host']))
		{
			return $trimmed;
		}

		return $fallback;
	}

	private function wantsJsonResponse(): bool
	{
		$accept = (string) $this->input->get_request_header('Accept', true);
		return stripos($accept, 'application/json') !== false || $this->input->is_ajax_request();
	}
}
