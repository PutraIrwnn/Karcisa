<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'models/Core_model.php';
require_once APPPATH . 'models/Eai_model.php';
require_once APPPATH . 'libraries/tiketsync/HmacSigner.php';
require_once APPPATH . 'libraries/tiketsync/EaiTelemetryModule.php';
require_once APPPATH . 'libraries/tiketsync/InternalHttpClient.php';
require_once APPPATH . 'libraries/tiketsync/TicketFulfillmentSeam.php';
require_once APPPATH . 'libraries/tiketsync/GateHttpFulfillmentAdapter.php';
require_once APPPATH . 'libraries/tiketsync/WebhookReceiverModule.php';

/**
 * Service 1 (Core) internal HTTP controller.
 * - POST /api/webhooks/syncpay : SYNCPAY_WEBHOOK_SECRET HMAC-verified payment webhook receiver.
 * - GET /api/internal/events   : INTERNAL_EAI_SECRET HMAC-protected event list.
 * - GET /api/internal/summary  : INTERNAL_EAI_SECRET HMAC-protected Core KPI summary.
 */
#[AllowDynamicProperties]
class Core_internal extends MY_Controller
{
	/** @var Core_model */
	private $coreModel;

	/** @var EaiTelemetryModule */
	private $telemetry;

	/** @var WebhookReceiverModule */
	private $webhookReceiver;

	/** @var string */
	private $internalSecret;

	public function __construct()
	{
		parent::__construct();
		$this->coreModel = new Core_model();
		$eaiModel = new Eai_model();
		$this->telemetry = new EaiTelemetryModule($eaiModel);
		$httpClient = new InternalHttpClient($this->telemetry);
		$fulfillment = new GateHttpFulfillmentAdapter($httpClient);
		$this->webhookReceiver = new WebhookReceiverModule($this->coreModel, $fulfillment, $this->telemetry);
		$this->internalSecret = (string) tiketsync_config('INTERNAL_EAI_SECRET');
	}

	/**
	 * POST /api/webhooks/syncpay
	 */
	public function webhook_syncpay(): void
	{
		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$rawBody = $this->readRawBody();
		$headers = $this->collectRequestHeaders();
		$pathAndQuery = $this->currentPathAndQuery();

		$res = $this->webhookReceiver->handleSyncPayWebhook($rawBody, $headers, $pathAndQuery);
		$this->output->set_header('X-Hmac-Status: ' . (string) $res['hmac_status']);
		$this->output->set_header('X-Idempotency-Status: ' . (string) $res['idempotency_status']);
		$this->output->set_header('X-Telemetry-Logged: 1');
		$this->jsonResponse((int) $res['http_status'], $res['json']);
	}

	/**
	 * GET /api/internal/events
	 */
	public function events(): void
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

		$orgRaw = (int) $this->input->get('organizer_id', true);
		$orgId = ($orgRaw > 0) ? $orgRaw : null;

		$this->output->set_header('X-Hmac-Status: VALID');
		$this->jsonResponse(200, array(
			'events' => $this->coreModel->getAllEventsWithTiers($orgId),
		));
	}

	/**
	 * GET /api/internal/summary
	 */
	public function summary(): void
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
		$this->jsonResponse(200, $this->coreModel->getSummaryMetrics());
	}

	private function verifyInternalHmac(string $method, string $pathAndQuery, string $rawBody, array $headers, string $corrId): bool
	{
		$verdict = HmacSigner::verifyRequest($method, $pathAndQuery, $rawBody, $headers, $this->internalSecret);
		if ($verdict['ok'])
		{
			return true;
		}

		$sourceHeader = HmacSigner::getHeader($headers, 'X-Source-Service');
		$source = ($sourceHeader !== null && trim($sourceHeader) !== '') ? strtoupper(trim($sourceHeader)) : 'GATE';
		$this->telemetry->recordHop(array(
			'correlation_id' => $corrId,
			'source_service' => $source,
			'target_service' => 'CORE',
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
