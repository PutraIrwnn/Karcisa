<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'models/Core_model.php';
require_once APPPATH . 'models/Eai_model.php';
require_once APPPATH . 'libraries/tiketsync/EaiTelemetryModule.php';
require_once APPPATH . 'libraries/tiketsync/InternalHttpClient.php';
require_once APPPATH . 'libraries/tiketsync/PureSvgQr.php';

/**
 * Mission Control Admin controller (Service 1: Core).
 * Strictly isolated: reads only core_* directly and fetches Service 3 data
 * exclusively via HMAC-signed internal REST calls through InternalHttpClient.
 * Never holds or reads the QR signing secret.
 */
#[AllowDynamicProperties]
class Admin extends MY_Controller
{
	/** @var Core_model */
	private $coreModel;

	/** @var InternalHttpClient */
	private $httpClient;

	public function __construct()
	{
		parent::__construct();
		$this->coreModel = new Core_model();
		$telemetry = new EaiTelemetryModule(new Eai_model());
		$this->httpClient = new InternalHttpClient($telemetry);
	}

	/**
	 * GET /admin — Operational KPI dashboard, conflict alerts, orders, and ticket void controls.
	 */
	public function index(): void
	{
		$staff = $this->requireStaff(array('ADMIN'));

		$coreSummaryResp = $this->httpClient->request('CORE', 'CORE', 'GET', '/api/internal/summary', array(), array('log_telemetry' => false));
		$gateSummaryResp = $this->httpClient->request('CORE', 'GATE', 'GET', '/gate/api/v1/summary', array(), array('log_telemetry' => false));
		$ticketsResp = $this->httpClient->request('CORE', 'GATE', 'GET', '/gate/api/v1/tickets?limit=50', array(), array('log_telemetry' => false));

		$apiErrors = array();
		if ((int) ($coreSummaryResp['status'] ?? 0) !== 200)
		{
			$apiErrors[] = 'Ringkasan Core sementara tidak tersedia.';
		}
		if ((int) ($gateSummaryResp['status'] ?? 0) !== 200)
		{
			$apiErrors[] = 'Ringkasan Gate sementara tidak tersedia.';
		}
		if ((int) ($ticketsResp['status'] ?? 0) !== 200)
		{
			$apiErrors[] = 'Daftar tiket Gate sementara tidak tersedia.';
		}

		$coreSummary = (is_array($coreSummaryResp['json'] ?? null)) ? $coreSummaryResp['json'] : array();
		$gateSummary = (is_array($gateSummaryResp['json'] ?? null)) ? $gateSummaryResp['json'] : array();
		$tickets = (is_array($ticketsResp['json']['tickets'] ?? null)) ? $ticketsResp['json']['tickets'] : array();

		$this->load->view('admin/dashboard', array(
			'staff' => $staff,
			'coreSummary' => $coreSummary,
			'gateSummary' => $gateSummary,
			'tickets' => $tickets,
			'recentOrders' => $this->coreModel->getRecentOrders(15),
			'conflictOrders' => $this->coreModel->getOrdersByStatus('PAID_LATE_CONFLICT', 20),
			'apiErrors' => $apiErrors,
			'flashSuccess' => (string) ($this->session->flashdata('mc_success') ?? ''),
			'flashError' => (string) ($this->session->flashdata('mc_error') ?? ''),
			'csrf_name' => $this->security->get_csrf_token_name(),
			'csrf_hash' => $this->security->get_csrf_hash(),
		));
	}

	/**
	 * GET /admin/events — Event & tier CRUD console.
	 */
	public function events(): void
	{
		$staff = $this->requireStaff(array('ADMIN'));

		$this->load->view('admin/events', array(
			'staff' => $staff,
			'events' => $this->coreModel->getAllEventsWithTiers(),
			'flashSuccess' => (string) ($this->session->flashdata('mc_success') ?? ''),
			'flashError' => (string) ($this->session->flashdata('mc_error') ?? ''),
			'csrf_name' => $this->security->get_csrf_token_name(),
			'csrf_hash' => $this->security->get_csrf_hash(),
		));
	}

	/**
	 * POST /admin/events/create — Create an event (with optional initial tier).
	 */
	public function events_create(): void
	{
		$this->requireStaff(array('ADMIN'));

		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$title = trim((string) $this->input->post('title', true));
		$rawSlug = trim((string) $this->input->post('slug', true));
		$slug = ($rawSlug !== '') ? $this->slugify($rawSlug) : $this->slugify($title);
		$venue = trim((string) $this->input->post('venue', true));
		$rawDate = trim((string) $this->input->post('event_date', true));
		$description = trim((string) $this->input->post('description', true));
		$bannerTheme = strtolower(trim((string) $this->input->post('banner_theme', true)));
		$status = strtoupper(trim((string) $this->input->post('status', true)));

		if ( ! in_array($bannerTheme, array('cobalt', 'slate', 'emerald', 'amber'), true))
		{
			$bannerTheme = 'cobalt';
		}
		if ( ! in_array($status, array('DRAFT', 'PUBLISHED', 'CLOSED'), true))
		{
			$status = 'PUBLISHED';
		}

		$eventDate = $this->normalizeDatetime($rawDate);
		if (strlen($title) < 3 || strlen($title) > 160)
		{
			$this->respondCrudError(422, 'Judul acara wajib diisi antara 3 sampai 160 karakter.', 'admin/events');
			return;
		}
		if (preg_match('/^[a-z0-9][a-z0-9-]{1,62}[a-z0-9]$/', $slug) !== 1)
		{
			$this->respondCrudError(422, 'Slug acara hanya boleh berisi huruf kecil, angka, dan tanda hubung.', 'admin/events');
			return;
		}
		if ($venue === '' || strlen($venue) > 160)
		{
			$this->respondCrudError(422, 'Lokasi acara wajib diisi.', 'admin/events');
			return;
		}
		if ($eventDate === null)
		{
			$this->respondCrudError(422, 'Tanggal dan waktu acara tidak valid.', 'admin/events');
			return;
		}
		if ($description === '')
		{
			$this->respondCrudError(422, 'Deskripsi acara wajib diisi.', 'admin/events');
			return;
		}

		$tierName = trim((string) $this->input->post('tier_name', true));
		$tierPriceRaw = $this->input->post('tier_price_idr', true);
		$tierQuotaRaw = $this->input->post('tier_total_quota', true);
		$hasInitialTier = ($tierName !== '');
		$tierPrice = (int) $tierPriceRaw;
		$tierQuota = (int) $tierQuotaRaw;

		if ($hasInitialTier)
		{
			if (strlen($tierName) < 2 || strlen($tierName) > 80)
			{
				$this->respondCrudError(422, 'Nama kategori awal harus antara 2 sampai 80 karakter.', 'admin/events');
				return;
			}
			if ($tierPrice <= 0 || $tierQuota < 1)
			{
				$this->respondCrudError(422, 'Harga kategori awal minimal Rp 1 dan kuota minimal 1.', 'admin/events');
				return;
			}
		}

		$createdTier = null;
		try
		{
			$this->coreModel->beginTransaction();
			$createdEvent = $this->coreModel->createEvent(array(
				'slug' => $slug,
				'title' => $title,
				'venue' => $venue,
				'event_date' => $eventDate,
				'description' => $description,
				'banner_theme' => $bannerTheme,
				'status' => $status,
			));

			if ($hasInitialTier)
			{
				$createdTier = $this->coreModel->createTier(array(
					'event_id' => (int) $createdEvent['id'],
					'name' => $tierName,
					'price_idr' => $tierPrice,
					'total_quota' => $tierQuota,
					'sort_order' => 1,
				));
				$createdEvent['tiers'][] = $createdTier;
			}
			$this->coreModel->commit();
		}
		catch (RuntimeException $e)
		{
			$this->coreModel->rollback();
			if ((int) $e->getCode() === 1062)
			{
				$this->respondCrudError(409, 'Slug acara sudah digunakan. Pilih slug lain.', 'admin/events');
				return;
			}
			$this->respondCrudError(500, 'Gagal menyimpan acara baru.', 'admin/events');
			return;
		}

		if ($this->wantsJsonResponse())
		{
			$this->jsonResponse(201, array(
				'ok' => true,
				'event' => $createdEvent,
				'tier' => $createdTier,
			));
			return;
		}

		$this->session->set_flashdata('mc_success', 'Acara baru berhasil disimpan.');
		redirect(base_url('admin/events'), 'location', 302);
	}

	/**
	 * POST /admin/events/{id}/status — Change event status (DRAFT, PUBLISHED, CLOSED).
	 */
	public function events_status(int $eventId = 0): void
	{
		$this->requireStaff(array('ADMIN'));

		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$status = strtoupper(trim((string) $this->input->post('status', true)));
		if ($eventId <= 0 || $this->coreModel->getEventById($eventId) === null)
		{
			$this->respondCrudError(404, 'Acara tidak ditemukan.', 'admin/events');
			return;
		}
		if ( ! in_array($status, array('DRAFT', 'PUBLISHED', 'CLOSED'), true))
		{
			$this->respondCrudError(422, 'Status acara tidak valid.', 'admin/events');
			return;
		}

		$this->coreModel->updateEventStatus($eventId, $status);

		if ($this->wantsJsonResponse())
		{
			$this->jsonResponse(200, array('ok' => true, 'event_id' => $eventId, 'status' => $status));
			return;
		}

		$this->session->set_flashdata('mc_success', 'Status acara berhasil diperbarui.');
		redirect(base_url('admin/events'), 'location', 302);
	}

	/**
	 * POST /admin/tiers/create — Add a ticket tier to an existing event.
	 */
	public function tiers_create(): void
	{
		$this->requireStaff(array('ADMIN'));

		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$eventId = (int) $this->input->post('event_id', true);
		$name = trim((string) $this->input->post('name', true));
		$priceIdr = (int) $this->input->post('price_idr', true);
		$totalQuota = (int) $this->input->post('total_quota', true);
		$sortOrder = (int) $this->input->post('sort_order', true);

		if ($eventId <= 0 || $this->coreModel->getEventById($eventId) === null)
		{
			$this->respondCrudError(404, 'Acara untuk kategori tiket tidak ditemukan.', 'admin/events');
			return;
		}
		if (strlen($name) < 2 || strlen($name) > 80)
		{
			$this->respondCrudError(422, 'Nama kategori wajib antara 2 sampai 80 karakter.', 'admin/events');
			return;
		}
		if ($priceIdr <= 0)
		{
			$this->respondCrudError(422, 'Harga tiket harus lebih dari Rp 0 (minimal Rp 1).', 'admin/events');
			return;
		}
		if ($totalQuota < 1)
		{
			$this->respondCrudError(422, 'Kuota total minimal 1 tiket.', 'admin/events');
			return;
		}

		$tier = $this->coreModel->createTier(array(
			'event_id' => $eventId,
			'name' => $name,
			'price_idr' => $priceIdr,
			'total_quota' => $totalQuota,
			'sort_order' => ($sortOrder > 0) ? $sortOrder : 1,
		));

		if ($this->wantsJsonResponse())
		{
			$this->jsonResponse(201, array('ok' => true, 'tier' => $tier));
			return;
		}

		$this->session->set_flashdata('mc_success', 'Kategori tiket berhasil ditambahkan.');
		redirect(base_url('admin/events'), 'location', 302);
	}

	/**
	 * POST /admin/tickets/{ticket_public_id}/void — Revoke an ISSUED ticket via signed Gate REST call.
	 */
	public function void_ticket(string $ticketPublicId = ''): void
	{
		$staff = $this->requireStaff(array('ADMIN'));

		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$cleanId = strtolower(trim($ticketPublicId));
		if (preg_match('/^[a-f0-9]{32}$/', $cleanId) !== 1)
		{
			$this->respondCrudError(404, 'ID tiket tidak valid.', 'admin');
			return;
		}

		$resp = $this->httpClient->request(
			'CORE',
			'GATE',
			'POST',
			'/gate/api/v1/tickets/' . rawurlencode($cleanId) . '/void',
			array('staff_id' => (int) $staff['id'])
		);

		$status = (int) ($resp['status'] ?? 500);
		$json = is_array($resp['json'] ?? null) ? $resp['json'] : array('error' => 'gate_unreachable');

		if ($this->wantsJsonResponse())
		{
			$this->jsonResponse($status, $json);
			return;
		}

		if ($status === 200)
		{
			$this->session->set_flashdata('mc_success', 'Tiket berhasil dibatalkan (VOIDED).');
		}
		else
		{
			$errCode = (string) ($json['error'] ?? 'gagal');
			$this->session->set_flashdata('mc_error', 'Pembatalan tiket ditolak oleh layanan Gate (' . $errCode . ').');
		}
		redirect(base_url('admin'), 'location', 302);
	}

	/**
	 * GET /admin/mailbox — Render metadata-only outbox messages with live pure-SVG QR previews
	 * signed exclusively inside Service 3 (Gate) and returned over HMAC-authenticated REST.
	 */
	public function mailbox(): void
	{
		$staff = $this->requireStaff(array('ADMIN'));

		$resp = $this->httpClient->request('CORE', 'GATE', 'GET', '/gate/api/v1/outbox?limit=30', array(), array('log_telemetry' => false));
		$apiError = '';
		$messages = array();

		if ((int) ($resp['status'] ?? 0) === 200 && is_array($resp['json']['messages'] ?? null))
		{
			foreach ($resp['json']['messages'] as $msg)
			{
				$payload = json_decode((string) ($msg['payload_json'] ?? '{}'), true);
				$qrTokens = is_array($msg['qr_tokens'] ?? null) ? $msg['qr_tokens'] : array();
				$ticketsMeta = is_array($msg['tickets_meta'] ?? null) ? $msg['tickets_meta'] : array();

				$previews = array();
				foreach ($qrTokens as $pid => $token)
				{
					$tokenStr = (string) $token;
					if (strpos($tokenStr, 'TS1.') !== 0)
					{
						continue;
					}
					$meta = array();
					foreach ($ticketsMeta as $tm)
					{
						if ((string) ($tm['ticket_public_id'] ?? '') === (string) $pid)
						{
							$meta = $tm;
							break;
						}
					}
					$previews[] = array(
						'ticket_public_id' => (string) $pid,
						'ticket_index' => (int) ($meta['ticket_index'] ?? 0),
						'status' => (string) ($meta['status'] ?? ''),
						'holder_name' => (string) ($meta['holder_name'] ?? ($payload['holder_name'] ?? '')),
						'event_title' => (string) ($meta['event_title_snapshot'] ?? ($payload['event_title'] ?? '')),
						'tier_name' => (string) ($meta['tier_name_snapshot'] ?? ($payload['tier_name'] ?? '')),
						'svg' => PureSvgQr::render($tokenStr, 152, 4),
					);
				}

				$msg['meta'] = is_array($payload) ? $payload : array();
				$msg['qr_previews'] = $previews;
				$messages[] = $msg;
			}
		}
		else
		{
			$apiError = 'Tidak dapat memuat antrean outbox dari layanan Gate.';
		}

		$this->load->view('admin/mailbox', array(
			'staff' => $staff,
			'messages' => $messages,
			'apiError' => $apiError,
			'csrf_name' => $this->security->get_csrf_token_name(),
			'csrf_hash' => $this->security->get_csrf_hash(),
		));
	}

	private function slugify(string $text): string
	{
		$slug = strtolower(trim($text));
		$slug = (string) preg_replace('/[^a-z0-9]+/', '-', $slug);
		$slug = trim($slug, '-');
		if (strlen($slug) > 64)
		{
			$slug = rtrim(substr($slug, 0, 64), '-');
		}
		return $slug;
	}

	private function normalizeDatetime(string $raw): ?string
	{
		$clean = trim($raw);
		if ($clean === '')
		{
			return null;
		}
		$clean = str_replace('T', ' ', $clean);
		if (preg_match('/^\d{4}-\d{2}-\d{2}\s\d{2}:\d{2}$/', $clean) === 1)
		{
			$clean .= ':00';
		}
		if (preg_match('/^\d{4}-\d{2}-\d{2}\s\d{2}:\d{2}:\d{2}$/', $clean) !== 1)
		{
			return null;
		}
		$ts = strtotime($clean);
		return ($ts !== false) ? date('Y-m-d H:i:s', $ts) : null;
	}

	private function respondCrudError(int $status, string $message, string $redirectPath): void
	{
		if ($this->wantsJsonResponse())
		{
			$this->jsonResponse($status, array('ok' => false, 'error' => $message));
			return;
		}
		$this->session->set_flashdata('mc_error', $message);
		redirect(base_url($redirectPath), 'location', 302);
	}

	private function wantsJsonResponse(): bool
	{
		$accept = (string) $this->input->get_request_header('Accept', true);
		return stripos($accept, 'application/json') !== false || $this->input->is_ajax_request();
	}
}
