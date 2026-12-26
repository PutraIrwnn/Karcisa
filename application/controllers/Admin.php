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
	 * Accessible by ADMIN (platform-wide) and ORGANIZER (strictly scoped to their organizer_id).
	 */
	public function index(): void
	{
		$staff = $this->requireStaff(array('ADMIN', 'ORGANIZER'));
		$scopeOrgId = $this->resolveOrganizerScope($staff);
		if ($staff['role'] === 'ORGANIZER' && $scopeOrgId === null)
		{
			show_error('Akun penyelenggara belum terhubung ke profil penyelenggara.', 403, 'Akses Ditolak');
			return;
		}

		$allowedSlugs = array();
		$eventRefsQuery = '';
		if ($scopeOrgId !== null)
		{
			foreach ($this->coreModel->getAllEventsWithTiers($scopeOrgId) as $ev)
			{
				$allowedSlugs[] = (string) $ev['slug'];
			}
			$eventRefsQuery = implode(',', $allowedSlugs);
		}

		$apiErrors = array();
		if ($scopeOrgId === null)
		{
			$gateSummaryResp = $this->httpClient->request('CORE', 'GATE', 'GET', '/gate/api/v1/summary', array(), array('log_telemetry' => false));
			$ticketsResp = $this->httpClient->request('CORE', 'GATE', 'GET', '/gate/api/v1/tickets?limit=50', array(), array('log_telemetry' => false));
			$coreSummaryResp = $this->httpClient->request('CORE', 'CORE', 'GET', '/api/internal/summary', array(), array('log_telemetry' => false));
			if ((int) ($coreSummaryResp['status'] ?? 0) !== 200)
			{
				$apiErrors[] = 'Ringkasan Core sementara tidak tersedia.';
			}
			$coreSummary = (is_array($coreSummaryResp['json'] ?? null)) ? $coreSummaryResp['json'] : array();
		}
		else
		{
			$coreSummary = $this->coreModel->getSummaryMetrics($scopeOrgId);
			if (count($allowedSlugs) > 0)
			{
				$encodedRefs = rawurlencode($eventRefsQuery);
				$gateSummaryResp = $this->httpClient->request('CORE', 'GATE', 'GET', '/gate/api/v1/summary?event_refs=' . $encodedRefs, array(), array('log_telemetry' => false));
				$ticketsResp = $this->httpClient->request('CORE', 'GATE', 'GET', '/gate/api/v1/tickets?limit=50&event_refs=' . $encodedRefs, array(), array('log_telemetry' => false));
			}
			else
			{
				$gateSummaryResp = array('status' => 200, 'json' => array('issued_tickets' => 0, 'checked_in_tickets' => 0, 'voided_tickets' => 0, 'outbox_failed' => 0));
				$ticketsResp = array('status' => 200, 'json' => array('tickets' => array()));
			}
		}

		if ((int) ($gateSummaryResp['status'] ?? 0) !== 200)
		{
			$apiErrors[] = 'Ringkasan Gate sementara tidak tersedia.';
		}
		if ((int) ($ticketsResp['status'] ?? 0) !== 200)
		{
			$apiErrors[] = 'Daftar tiket Gate sementara tidak tersedia.';
		}

		$gateSummary = (is_array($gateSummaryResp['json'] ?? null)) ? $gateSummaryResp['json'] : array();
		$tickets = (is_array($ticketsResp['json']['tickets'] ?? null)) ? $ticketsResp['json']['tickets'] : array();
		if ($scopeOrgId !== null)
		{
			$gateSummary['outbox_failed'] = 0;
		}

		$feePercent = (float) tiketsync_config('PLATFORM_FEE_PERCENT', 5);
		$taxPercent = (float) tiketsync_config('TAX_PERCENT', 10);
		$flatFeeIdr = (int) tiketsync_config('PAYMENT_FLAT_FEE_IDR', 0);

		$rawEventRevenues = $this->coreModel->getRevenueByEvent($scopeOrgId);
		$eventRevenues = array();
		$totalPaidOrders = 0;
		$totalGrossIdr = 0;
		foreach ($rawEventRevenues as $evRev)
		{
			$calc = tiketsync_calculate_settlement(
				(int) $evRev['gross_revenue_idr'],
				(int) $evRev['paid_orders'],
				$feePercent,
				$taxPercent,
				$flatFeeIdr
			);
			$totalPaidOrders += (int) $evRev['paid_orders'];
			$totalGrossIdr += (int) $evRev['gross_revenue_idr'];
			$eventRevenues[] = array_merge($evRev, array('settlement' => $calc));
		}

		$financeTotals = tiketsync_calculate_settlement(
			$totalGrossIdr,
			$totalPaidOrders,
			$feePercent,
			$taxPercent,
			$flatFeeIdr
		);

		$this->load->view('admin/dashboard', array(
			'staff' => $staff,
			'coreSummary' => $coreSummary,
			'gateSummary' => $gateSummary,
			'tickets' => $tickets,
			'eventRevenues' => $eventRevenues,
			'financeTotals' => $financeTotals,
			'financeRates' => array(
				'fee_percent' => $feePercent,
				'tax_percent' => $taxPercent,
				'flat_fee_idr' => $flatFeeIdr,
			),
			'recentOrders' => $this->coreModel->getRecentOrders(15, $scopeOrgId),
			'conflictOrders' => $this->coreModel->getOrdersByStatus('PAID_LATE_CONFLICT', 20, $scopeOrgId),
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
		$staff = $this->requireStaff(array('ADMIN', 'ORGANIZER'));
		$scopeOrgId = $this->resolveOrganizerScope($staff);
		if ($staff['role'] === 'ORGANIZER' && $scopeOrgId === null)
		{
			show_error('Akun penyelenggara belum terhubung ke profil penyelenggara.', 403, 'Akses Ditolak');
			return;
		}

		$this->load->view('admin/events', array(
			'staff' => $staff,
			'events' => $this->coreModel->getAllEventsWithTiers($scopeOrgId),
			'organizers' => ($scopeOrgId === null) ? $this->coreModel->getAllOrganizersWithStats() : array(),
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
		$staff = $this->requireStaff(array('ADMIN', 'ORGANIZER'));
		$scopeOrgId = $this->resolveOrganizerScope($staff);
		if ($staff['role'] === 'ORGANIZER' && $scopeOrgId === null)
		{
			$this->respondCrudError(403, 'Akun penyelenggara belum terhubung ke profil penyelenggara.', 'admin/events');
			return;
		}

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
		$permitRef = trim((string) $this->input->post('permit_ref', true));
		if (strlen($permitRef) > 120)
		{
			$permitRef = substr($permitRef, 0, 120);
		}

		$organizerId = null;
		if ($scopeOrgId !== null)
		{
			$organizerId = $scopeOrgId;
			$status = 'PENDING_REVIEW';
			if (strlen($permitRef) < 3)
			{
				$this->respondCrudError(422, 'Nomor surat izin atau referensi proposal wajib diisi minimal 3 karakter.', 'admin/events');
				return;
			}
		}
		else
		{
			$postedOrg = (int) $this->input->post('organizer_id', true);
			if ($postedOrg > 0)
			{
				if ($this->coreModel->getOrganizerById($postedOrg) === null)
				{
					$this->respondCrudError(422, 'Penyelenggara yang dipilih tidak ditemukan.', 'admin/events');
					return;
				}
				$organizerId = $postedOrg;
			}
		}

		if ( ! in_array($bannerTheme, array('cobalt', 'slate', 'emerald', 'amber'), true))
		{
			$bannerTheme = 'cobalt';
		}
		if ($status === '')
		{
			$status = 'PUBLISHED';
		}
		elseif ( ! in_array($status, array('PENDING_REVIEW', 'DRAFT', 'PUBLISHED', 'REJECTED', 'CLOSED'), true))
		{
			$this->respondCrudError(422, 'Status acara tidak valid.', 'admin/events');
			return;
		}

		$textLen = function (string $s): int {
			return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
		};

		$eventDate = $this->normalizeDatetime($rawDate);
		if ($textLen($title) < 3 || $textLen($title) > 160)
		{
			$this->respondCrudError(422, 'Judul acara wajib diisi antara 3 sampai 160 karakter.', 'admin/events');
			return;
		}
		if (preg_match('/^[a-z0-9][a-z0-9-]{1,62}[a-z0-9]$/', $slug) !== 1)
		{
			$this->respondCrudError(422, 'Slug acara hanya boleh berisi huruf kecil, angka, dan tanda hubung.', 'admin/events');
			return;
		}
		if ($venue === '' || $textLen($venue) > 160)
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
			if ($textLen($tierName) < 2 || $textLen($tierName) > 80)
			{
				$this->respondCrudError(422, 'Nama kategori awal harus antara 2 sampai 80 karakter.', 'admin/events');
				return;
			}
			if ($tierPrice <= 0 || $tierPrice > 100000000 || $tierQuota < 1 || $tierQuota > 100000)
			{
				$this->respondCrudError(422, 'Harga kategori awal Rp 1 sampai Rp 100.000.000 dan kuota 1 sampai 100.000.', 'admin/events');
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
				'organizer_id' => $organizerId,
				'permit_ref' => $permitRef,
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

		$this->session->set_flashdata(
			'mc_success',
			($scopeOrgId !== null)
				? 'Pengajuan acara berhasil dikirim dan menunggu persetujuan administrator.'
				: 'Acara baru berhasil disimpan.'
		);
		redirect(base_url('admin/events'), 'location', 302);
	}

	/**
	 * POST /admin/events/{id}/status — Change event status with ADMIN-only approval/rejection.
	 */
	public function events_status(int $eventId = 0): void
	{
		$staff = $this->requireStaff(array('ADMIN', 'ORGANIZER'));
		$scopeOrgId = $this->resolveOrganizerScope($staff);

		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$status = strtoupper(trim((string) $this->input->post('status', true)));
		$reviewNote = trim((string) $this->input->post('review_note', true));
		$event = ($eventId > 0) ? $this->coreModel->getEventById($eventId) : null;
		if ($event === null)
		{
			$this->respondCrudError(404, 'Acara tidak ditemukan.', 'admin/events');
			return;
		}
		if ($staff['role'] === 'ORGANIZER')
		{
			if ($scopeOrgId === null || (int) ($event['organizer_id'] ?? 0) !== $scopeOrgId)
			{
				$this->respondCrudError(403, 'Anda tidak memiliki izin mengubah acara penyelenggara lain.', 'admin/events');
				return;
			}
			if (in_array($status, array('PUBLISHED', 'REJECTED'), true))
			{
				$this->respondCrudError(403, 'Hanya administrator platform yang dapat menyetujui atau menolak penayangan acara.', 'admin/events');
				return;
			}
			$currentStatus = (string) ($event['status'] ?? '');
			$allowedOrgTransitions = array(
				'DRAFT' => array('PENDING_REVIEW', 'DRAFT'),
				'REJECTED' => array('PENDING_REVIEW', 'DRAFT'),
				'PENDING_REVIEW' => array('DRAFT', 'PENDING_REVIEW'),
			);
			if ( ! isset($allowedOrgTransitions[$currentStatus]) || ! in_array($status, $allowedOrgTransitions[$currentStatus], true))
			{
				$this->respondCrudError(403, 'Acara yang sudah tayang atau ditutup hanya dapat diubah oleh administrator platform.', 'admin/events');
				return;
			}
		}
		if ( ! in_array($status, array('PENDING_REVIEW', 'DRAFT', 'PUBLISHED', 'REJECTED', 'CLOSED'), true))
		{
			$this->respondCrudError(422, 'Status acara tidak valid.', 'admin/events');
			return;
		}
		if ($status === 'REJECTED' && strlen($reviewNote) < 5)
		{
			$this->respondCrudError(422, 'Alasan penolakan wajib diisi minimal 5 karakter agar penyelenggara tahu bagian yang perlu diperbaiki.', 'admin/events');
			return;
		}

		$reviewMeta = ($staff['role'] === 'ADMIN' && in_array($status, array('PUBLISHED', 'REJECTED'), true))
			? array(
				'review_note' => $reviewNote,
				'reviewed_by' => (int) $staff['id'],
				'reviewed_at' => date('Y-m-d H:i:s'),
			)
			: null;
		$this->coreModel->updateEventStatus($eventId, $status, $reviewMeta);

		if ($this->wantsJsonResponse())
		{
			$this->jsonResponse(200, array(
				'ok' => true,
				'event_id' => $eventId,
				'status' => $status,
				'review_note' => $reviewMeta !== null ? $reviewNote : (string) ($event['review_note'] ?? ''),
			));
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
		$staff = $this->requireStaff(array('ADMIN', 'ORGANIZER'));
		$scopeOrgId = $this->resolveOrganizerScope($staff);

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

		$event = ($eventId > 0) ? $this->coreModel->getEventById($eventId) : null;
		if ($event === null)
		{
			$this->respondCrudError(404, 'Acara untuk kategori tiket tidak ditemukan.', 'admin/events');
			return;
		}
		if ($staff['role'] === 'ORGANIZER')
		{
			if ($scopeOrgId === null || (int) ($event['organizer_id'] ?? 0) !== $scopeOrgId)
			{
				$this->respondCrudError(403, 'Anda tidak memiliki izin menambah kategori pada acara penyelenggara lain.', 'admin/events');
				return;
			}
			if ( ! in_array((string) ($event['status'] ?? ''), array('DRAFT', 'PENDING_REVIEW'), true))
			{
				$this->respondCrudError(403, 'Kategori tiket hanya dapat ditambahkan saat acara berstatus DRAFT atau PENDING_REVIEW.', 'admin/events');
				return;
			}
		}
		$nameLen = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
		if ($nameLen < 2 || $nameLen > 80)
		{
			$this->respondCrudError(422, 'Nama kategori wajib antara 2 sampai 80 karakter.', 'admin/events');
			return;
		}
		if ($priceIdr <= 0 || $priceIdr > 100000000)
		{
			$this->respondCrudError(422, 'Harga tiket harus antara Rp 1 sampai Rp 100.000.000.', 'admin/events');
			return;
		}
		if ($totalQuota < 1 || $totalQuota > 100000)
		{
			$this->respondCrudError(422, 'Kuota total harus antara 1 sampai 100.000 tiket.', 'admin/events');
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
		$staff = $this->requireStaff(array('ADMIN', 'ORGANIZER'));
		$scopeOrgId = $this->resolveOrganizerScope($staff);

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

		if ($staff['role'] === 'ORGANIZER')
		{
			if ($scopeOrgId === null)
			{
				$this->respondCrudError(403, 'Akun penyelenggara belum terhubung.', 'admin');
				return;
			}
			$allowedSlugs = array();
			foreach ($this->coreModel->getAllEventsWithTiers($scopeOrgId) as $ev)
			{
				$allowedSlugs[] = (string) $ev['slug'];
			}
			$ticketsResp = $this->httpClient->request(
				'CORE',
				'GATE',
				'GET',
				'/gate/api/v1/tickets?ticket_public_id=' . rawurlencode($cleanId) . '&limit=1',
				array(),
				array('log_telemetry' => false)
			);
			$ticketEventRef = null;
			if ((int) ($ticketsResp['status'] ?? 0) === 200 && is_array($ticketsResp['json']['tickets'] ?? null))
			{
				foreach ($ticketsResp['json']['tickets'] as $tk)
				{
					if (strtolower((string) ($tk['ticket_public_id'] ?? '')) === $cleanId)
					{
						$ticketEventRef = (string) ($tk['event_ref'] ?? '');
						break;
					}
				}
			}
			if ($ticketEventRef === null || ! in_array($ticketEventRef, $allowedSlugs, true))
			{
				$this->respondCrudError(403, 'Anda tidak memiliki izin membatalkan tiket acara penyelenggara lain.', 'admin');
				return;
			}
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

	/**
	 * GET /admin/organizers — Platform ADMIN-only organizer & staff management.
	 */
	public function organizers(): void
	{
		$staff = $this->requireStaff(array('ADMIN'));

		$this->load->view('admin/organizers', array(
			'staff' => $staff,
			'organizers' => $this->coreModel->getAllOrganizersWithStats(),
			'staffUsers' => $this->coreModel->getAllStaffUsers(),
			'flashSuccess' => (string) ($this->session->flashdata('mc_success') ?? ''),
			'flashError' => (string) ($this->session->flashdata('mc_error') ?? ''),
			'csrf_name' => $this->security->get_csrf_token_name(),
			'csrf_hash' => $this->security->get_csrf_hash(),
		));
	}

	/**
	 * POST /admin/organizers/create — Create an organizer profile (ADMIN only).
	 */
	public function organizers_create(): void
	{
		$this->requireStaff(array('ADMIN'));

		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$name = trim((string) $this->input->post('name', true));
		$rawSlug = trim((string) $this->input->post('slug', true));
		$slug = ($rawSlug !== '') ? $this->slugify($rawSlug) : $this->slugify($name);
		$email = trim((string) $this->input->post('contact_email', true));
		$phone = trim((string) $this->input->post('phone', true));
		$desc = trim((string) $this->input->post('description', true));

		if (strlen($name) < 2 || strlen($name) > 120)
		{
			$this->respondCrudError(422, 'Nama penyelenggara wajib diisi antara 2 sampai 120 karakter.', 'admin/organizers');
			return;
		}
		if (preg_match('/^[a-z0-9][a-z0-9-]{1,62}[a-z0-9]$/', $slug) !== 1)
		{
			$this->respondCrudError(422, 'Slug penyelenggara hanya boleh berisi huruf kecil, angka, dan tanda hubung.', 'admin/organizers');
			return;
		}
		if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false)
		{
			$this->respondCrudError(422, 'Format email kontak penyelenggara tidak valid.', 'admin/organizers');
			return;
		}

		try
		{
			$org = $this->coreModel->createOrganizer(array(
				'slug' => $slug,
				'name' => $name,
				'contact_email' => $email,
				'phone' => $phone,
				'description' => $desc,
				'is_active' => 1,
			));
		}
		catch (RuntimeException $e)
		{
			if ((int) $e->getCode() === 1062)
			{
				$this->respondCrudError(409, 'Slug penyelenggara sudah digunakan.', 'admin/organizers');
				return;
			}
			$this->respondCrudError(500, 'Gagal menyimpan penyelenggara baru.', 'admin/organizers');
			return;
		}

		if ($this->wantsJsonResponse())
		{
			$this->jsonResponse(201, array('ok' => true, 'organizer' => $org));
			return;
		}

		$this->session->set_flashdata('mc_success', 'Penyelenggara baru berhasil ditambahkan.');
		redirect(base_url('admin/organizers'), 'location', 302);
	}

	/**
	 * POST /admin/organizers/{id}/status — Toggle organizer active status (ADMIN only).
	 */
	public function organizers_status(int $organizerId = 0): void
	{
		$this->requireStaff(array('ADMIN'));

		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		if ($organizerId <= 0 || $this->coreModel->getOrganizerById($organizerId) === null)
		{
			$this->respondCrudError(404, 'Penyelenggara tidak ditemukan.', 'admin/organizers');
			return;
		}

		$isActive = ((int) $this->input->post('is_active', true)) ? 1 : 0;
		$this->coreModel->updateOrganizerStatus($organizerId, $isActive);

		if ($this->wantsJsonResponse())
		{
			$this->jsonResponse(200, array('ok' => true, 'organizer_id' => $organizerId, 'is_active' => $isActive));
			return;
		}

		$this->session->set_flashdata('mc_success', 'Status penyelenggara berhasil diperbarui.');
		redirect(base_url('admin/organizers'), 'location', 302);
	}

	/**
	 * POST /admin/staff/create — Create an ORGANIZER, GATE, or ADMIN account (ADMIN only).
	 */
	public function staff_create(): void
	{
		$this->requireStaff(array('ADMIN'));

		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$username = strtolower(trim((string) $this->input->post('username', true)));
		$fullName = trim((string) $this->input->post('full_name', true));
		$password = (string) $this->input->post('password', false);
		$role = strtoupper(trim((string) $this->input->post('role', true)));
		$organizerId = (int) $this->input->post('organizer_id', true);

		if (preg_match('/^[a-z0-9_.-]{3,32}$/', $username) !== 1)
		{
			$this->respondCrudError(422, 'Nama pengguna hanya boleh huruf kecil, angka, titik, atau garis bawah (3 sampai 32 karakter).', 'admin/organizers');
			return;
		}
		if (strlen($fullName) < 2 || strlen($fullName) > 120)
		{
			$this->respondCrudError(422, 'Nama lengkap wajib diisi antara 2 sampai 120 karakter.', 'admin/organizers');
			return;
		}
		if (strlen($password) < 8)
		{
			$this->respondCrudError(422, 'Kata sandi minimal 8 karakter.', 'admin/organizers');
			return;
		}
		if (strlen($password) > 72)
		{
			$this->respondCrudError(422, 'Kata sandi maksimal 72 byte.', 'admin/organizers');
			return;
		}
		if ( ! in_array($role, array('ADMIN', 'ORGANIZER', 'GATE'), true))
		{
			$this->respondCrudError(422, 'Peran akun tidak valid.', 'admin/organizers');
			return;
		}
		if ($role === 'ORGANIZER' && $organizerId <= 0)
		{
			$this->respondCrudError(422, 'Akun dengan peran ORGANIZER wajib dihubungkan ke penyelenggara.', 'admin/organizers');
			return;
		}
		if ($role === 'ADMIN')
		{
			$organizerId = 0;
		}
		if ($organizerId > 0 && $this->coreModel->getOrganizerById($organizerId) === null)
		{
			$this->respondCrudError(422, 'Penyelenggara yang dipilih tidak ditemukan.', 'admin/organizers');
			return;
		}

		try
		{
			$created = $this->coreModel->createStaffUser(array(
				'username' => $username,
				'full_name' => $fullName,
				'password_hash' => password_hash($password, PASSWORD_BCRYPT, array('cost' => 10)),
				'role' => $role,
				'organizer_id' => $organizerId > 0 ? $organizerId : null,
				'is_active' => 1,
			));
		}
		catch (RuntimeException $e)
		{
			if ((int) $e->getCode() === 1062)
			{
				$this->respondCrudError(409, 'Nama pengguna sudah terdaftar.', 'admin/organizers');
				return;
			}
			$this->respondCrudError(500, 'Gagal menyimpan akun pengelola baru.', 'admin/organizers');
			return;
		}

		if ($this->wantsJsonResponse())
		{
			$this->jsonResponse(201, array('ok' => true, 'staff' => $created));
			return;
		}

		$this->session->set_flashdata('mc_success', 'Akun pengelola baru berhasil ditambahkan.');
		redirect(base_url('admin/organizers'), 'location', 302);
	}

	private function resolveOrganizerScope(array $staff): ?int
	{
		if (($staff['role'] ?? '') === 'ORGANIZER')
		{
			$orgId = (int) ($staff['organizer_id'] ?? 0);
			return ($orgId > 0) ? $orgId : null;
		}
		return null;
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
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})\s(\d{2}):(\d{2}):(\d{2})$/', $clean, $m) !== 1)
		{
			return null;
		}
		$year = (int) $m[1];
		$month = (int) $m[2];
		$day = (int) $m[3];
		$hour = (int) $m[4];
		$minute = (int) $m[5];
		$second = (int) $m[6];
		if ( ! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59)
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
