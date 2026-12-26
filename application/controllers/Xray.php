<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'models/Eai_model.php';
require_once APPPATH . 'libraries/tiketsync/EaiTelemetryModule.php';
require_once APPPATH . 'libraries/tiketsync/InternalHttpClient.php';

/**
 * Public read-only Live EAI X-Ray booth monitor.
 * Aggregated strictly via signed summary reads (telemetry suppressed so polling stays silent)
 * and PII-masked append-only wire logs. Never triggers outbox dispatch.
 */
#[AllowDynamicProperties]
class Xray extends MY_Controller
{
	/** @var EaiTelemetryModule */
	private $telemetry;

	/** @var InternalHttpClient */
	private $httpClient;

	public function __construct()
	{
		parent::__construct();
		$this->telemetry = new EaiTelemetryModule(new Eai_model());
		$this->httpClient = new InternalHttpClient($this->telemetry);
	}

	/**
	 * GET /xray — Public read-only EAI architecture & live telemetry page.
	 */
	public function index(): void
	{
		$staff = $this->session->userdata('tiketsync_staff');
		$isStaff = is_array($staff) && ! empty($staff['id']) && ! empty($staff['role']);
		$kpi = $this->fetchAggregatedKpi();

		$this->load->view('xray/monitor', array(
			'staff' => $isStaff ? $staff : null,
			'isPublic' => ! $isStaff,
			'kpi' => $kpi,
			'csrf_name' => $this->security->get_csrf_token_name(),
			'csrf_hash' => $this->security->get_csrf_hash(),
		));
	}

	/**
	 * GET /api/xray/stream?after_id={id} — Public read-only PII-masked JSON event stream.
	 */
	public function stream(): void
	{
		if (strtoupper((string) $this->input->method(true)) !== 'GET')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}
		if (session_status() === PHP_SESSION_ACTIVE)
		{
			@session_write_close();
		}

		$afterId = max(0, (int) $this->input->get('after_id', true));
		$rawRows = $this->telemetry->getRecentStream($afterId, 40);
		$events = array();
		$lastId = $afterId;

		foreach ($rawRows as $row)
		{
			$id = (int) ($row['id'] ?? 0);
			if ($id > $lastId)
			{
				$lastId = $id;
			}
			$summary = is_array($row['payload_summary'] ?? null) ? $row['payload_summary'] : array();
			$events[] = array(
				'id' => $id,
				'correlation_id' => self::scrubString((string) ($row['correlation_id'] ?? '')),
				'source_service' => (string) ($row['source_service'] ?? ''),
				'target_service' => (string) ($row['target_service'] ?? ''),
				'protocol' => (string) ($row['protocol'] ?? 'REST'),
				'http_method' => (string) ($row['http_method'] ?? ''),
				'endpoint' => self::scrubString((string) ($row['endpoint'] ?? '')),
				'http_status' => (int) ($row['http_status'] ?? 0),
				'hmac_status' => (string) ($row['hmac_status'] ?? 'NA'),
				'idempotency_status' => (string) ($row['idempotency_status'] ?? 'NA'),
				'latency_ms' => (int) ($row['latency_ms'] ?? 0),
				'payload_summary' => self::scrubArray($summary),
				'created_at' => (string) ($row['created_at'] ?? ''),
			);
		}

		$this->jsonResponse(200, array(
			'after_id' => $afterId,
			'last_id' => $lastId,
			'server_time' => date('Y-m-d H:i:s'),
			'kpi' => $this->fetchAggregatedKpi(),
			'events' => $events,
		));
	}

	private function fetchAggregatedKpi(): array
	{
		$cacheFile = (defined('APPPATH') ? (APPPATH . 'cache') : sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'xray_kpi_cache.json';
		if (ENVIRONMENT !== 'testing' && is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) < 2)
		{
			$cached = json_decode((string) @file_get_contents($cacheFile), true);
			if (is_array($cached) && isset($cached['total_quota']))
			{
				return $cached;
			}
		}

		$coreResp = $this->httpClient->request('CORE', 'CORE', 'GET', '/api/internal/summary', array(), array('log_telemetry' => false));
		$gateResp = $this->httpClient->request('CORE', 'GATE', 'GET', '/gate/api/v1/summary', array(), array('log_telemetry' => false));

		$core = ((int) ($coreResp['status'] ?? 0) === 200 && is_array($coreResp['json'] ?? null)) ? $coreResp['json'] : array();
		$gate = ((int) ($gateResp['status'] ?? 0) === 200 && is_array($gateResp['json'] ?? null)) ? $gateResp['json'] : array();

		$result = array(
			'total_quota' => (int) ($core['total_quota'] ?? 0),
			'held_quota' => (int) ($core['held_quota'] ?? 0),
			'sold_quota' => (int) ($core['sold_quota'] ?? 0),
			'orders_pending_fulfillment' => (int) ($core['orders_pending_fulfillment'] ?? 0),
			'orders_late_conflict' => (int) ($core['orders_late_conflict'] ?? 0),
			'issued_tickets' => (int) ($gate['issued_tickets'] ?? 0),
			'checked_in_tickets' => (int) ($gate['checked_in_tickets'] ?? 0),
			'voided_tickets' => (int) ($gate['voided_tickets'] ?? 0),
			'outbox_sent' => (int) ($gate['outbox_sent'] ?? 0),
			'outbox_pending' => (int) ($gate['outbox_pending'] ?? 0),
			'outbox_retrying' => (int) ($gate['outbox_retrying'] ?? 0),
			'outbox_failed' => (int) ($gate['outbox_failed'] ?? 0),
			'scans_total' => (int) ($gate['scans_total'] ?? 0),
			'scans_valid' => (int) ($gate['scans_valid'] ?? 0),
			'scans_rejected' => (int) ($gate['scans_rejected'] ?? 0),
		);

		if (ENVIRONMENT !== 'testing')
		{
			@file_put_contents($cacheFile, json_encode($result), LOCK_EX);
		}
		return $result;
	}

	/**
	 * Defense-in-depth scrubbing for public display: masks names, emails, phones, and secrets.
	 */
	private static function scrubArray(array $data): array
	{
		$clean = EaiTelemetryModule::sanitizePayload($data);
		$nameKeys = array('buyer_name', 'holder_name', 'full_name', 'customer_name');
		$out = array();

		foreach ($clean as $key => $value)
		{
			$keyLower = strtolower((string) $key);
			if (is_array($value))
			{
				$out[$key] = self::scrubArray($value);
			}
			elseif (is_string($value))
			{
				if (in_array($keyLower, $nameKeys, true) && trim($value) !== '')
				{
					$out[$key] = self::maskName($value);
				}
				else
				{
					$out[$key] = self::scrubString($value);
				}
			}
			else
			{
				$out[$key] = $value;
			}
		}

		return $out;
	}

	private static function scrubString(string $value): string
	{
		$s = EaiTelemetryModule::sanitizeString($value);
		// Mask any email address embedded inside free-form text.
		$s = (string) preg_replace_callback(
			'/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/',
			function (array $m): string {
				$parts = explode('@', $m[0], 2);
				$prefix = strlen($parts[0]) >= 2 ? substr($parts[0], 0, 1) : '*';
				return $prefix . '***@' . $parts[1];
			},
			$s
		);
		// Mask Indonesian mobile numbers embedded inside free-form text.
		$s = (string) preg_replace_callback(
			'/(?:\+62|62|0)8[0-9]{6,13}/',
			function (array $m): string {
				$num = $m[0];
				return substr($num, 0, 3) . str_repeat('*', max(4, strlen($num) - 5)) . substr($num, -2);
			},
			$s
		);
		return $s;
	}

	private static function maskName(string $name): string
	{
		$parts = preg_split('/\s+/', trim($name));
		if ( ! is_array($parts) || count($parts) === 0)
		{
			return '***';
		}
		$masked = array();
		foreach ($parts as $part)
		{
			$masked[] = (strlen($part) > 1) ? (substr($part, 0, 1) . '***') : '*';
		}
		return implode(' ', $masked);
	}
}
