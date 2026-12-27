<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'models/Core_model.php';
require_once APPPATH . 'models/Eai_model.php';
require_once APPPATH . 'libraries/tiketsync/HmacSigner.php';
require_once APPPATH . 'libraries/tiketsync/EaiTelemetryModule.php';
require_once APPPATH . 'libraries/tiketsync/InternalHttpClient.php';
require_once APPPATH . 'libraries/tiketsync/PaymentGatewaySeam.php';
require_once APPPATH . 'libraries/tiketsync/SyncPayLocalAdapter.php';
require_once APPPATH . 'libraries/tiketsync/InventoryHoldModule.php';
require_once APPPATH . 'libraries/tiketsync/RateLimiter.php';

#[AllowDynamicProperties]
class Catalog extends MY_Controller
{
	/** @var Core_model */
	private $coreModel;

	/** @var InventoryHoldModule */
	private $holdModule;

	public function __construct()
	{
		parent::__construct();
		$this->coreModel = new Core_model();
		$eaiModel = new Eai_model();
		$telemetry = new EaiTelemetryModule($eaiModel);
		$httpClient = new InternalHttpClient($telemetry);
		$gateway = new SyncPayLocalAdapter($httpClient);
		$this->holdModule = new InventoryHoldModule($this->coreModel, $gateway);
	}

	/**
	 * GET / — Public event catalog with inline expired-hold reclamation.
	 */
	public function index(): void
	{
		$this->holdModule->reclaimAllExpired();
		$events = $this->coreModel->getPublishedEventsWithTiers();
		$myOrders = $this->holdModule->getAuthorizedOrdersFromCookies($_COOKIE, 3);

		$this->load->view('buyer/catalog', array(
			'events' => $events,
			'myOrders' => $myOrders,
		));
	}

	/**
	 * GET /event/{slug} — Event detail and express checkout form.
	 */
	public function event(string $slug = ''): void
	{
		$cleanSlug = trim($slug);
		if ($cleanSlug === '' || preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $cleanSlug) !== 1)
		{
			show_404();
			return;
		}

		$event = $this->coreModel->getPublishedEventWithTiersBySlug($cleanSlug);
		if ($event === null)
		{
			show_404();
			return;
		}

		$eventTierIds = array();
		foreach ($event['tiers'] as $tier)
		{
			$eventTierIds[] = (int) $tier['id'];
		}

		$expiredTierIds = array_intersect(
			$this->coreModel->getTierIdsWithExpiredHolds(date('Y-m-d H:i:s')),
			$eventTierIds
		);
		if (count($expiredTierIds) > 0)
		{
			foreach ($expiredTierIds as $tierId)
			{
				$this->holdModule->reclaimExpiredForTier((int) $tierId);
			}
			$event = $this->coreModel->getPublishedEventWithTiersBySlug($cleanSlug);
		}

		$this->load->view('buyer/event_checkout', array(
			'event' => $event,
			'csrf_name' => $this->security->get_csrf_token_name(),
			'csrf_hash' => $this->security->get_csrf_hash(),
			'error' => null,
		));
	}

	/**
	 * POST /checkout — Hold inventory, create SyncPay charge, set HttpOnly order cookie, redirect.
	 */
	public function checkout(): void
	{
		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		if (PHP_SAPI !== 'cli' && ENVIRONMENT !== 'testing')
		{
			$checkoutLimit = (int) tiketsync_config('CHECKOUT_RATE_LIMIT_PER_MIN', 20);
			if ($checkoutLimit > 0)
			{
				$rl = (new RateLimiter())->hit('checkout', RateLimiter::clientIp($_SERVER), $checkoutLimit, 60);
				if ( ! $rl['allowed'])
				{
					$this->output->set_header('Retry-After: ' . (int) $rl['retry_after']);
					$this->jsonResponse(429, array(
						'ok' => false,
						'error' => 'rate_limited',
						'message' => 'Terlalu banyak permintaan pemesanan. Coba kembali dalam ' . (int) $rl['retry_after'] . ' detik.',
					));
					return;
				}
			}
		}

		$eventId = (int) $this->input->post('event_id', true);
		$tierId = (int) $this->input->post('tier_id', true);
		$qty = (int) $this->input->post('qty', true);
		$buyer = array(
			'name' => (string) $this->input->post('buyer_name', true),
			'email' => (string) $this->input->post('buyer_email', true),
			'phone' => (string) $this->input->post('buyer_phone', true),
			'delivery_channel' => (string) ($this->input->post('delivery_channel', true) ?: 'EMAIL'),
			'channel' => (string) ($this->input->post('channel', true) ?: 'QRIS'),
		);

		$corrId = 'corr-' . bin2hex(random_bytes(6));
		$result = $this->holdModule->createHoldOrder($eventId, $tierId, $qty, $buyer, $corrId);
		$wantsJson = $this->wantsJsonResponse();

		if ( ! $result['ok'])
		{
			$status = (int) $result['http_status'];
			$errorCode = (string) ($result['error'] ?? 'checkout_failed');

			if ($wantsJson)
			{
				$this->jsonResponse($status, array(
					'ok' => false,
					'error' => $errorCode,
					'message' => $this->humanErrorMessage($errorCode),
				));
				return;
			}

			$event = ($eventId > 0) ? $this->coreModel->getEventById($eventId) : null;
			$eventFull = ($event !== null && ($event['status'] ?? '') === 'PUBLISHED')
				? $this->coreModel->getPublishedEventWithTiersBySlug((string) $event['slug'])
				: null;

			$this->output->set_status_header($status);
			if ($eventFull !== null)
			{
				$this->load->view('buyer/event_checkout', array(
					'event' => $eventFull,
					'csrf_name' => $this->security->get_csrf_token_name(),
					'csrf_hash' => $this->security->get_csrf_hash(),
					'error' => $this->humanErrorMessage($errorCode),
				));
				return;
			}

			echo htmlspecialchars($this->humanErrorMessage($errorCode), ENT_QUOTES, 'UTF-8');
			return;
		}

		$order = $result['order'];
		$charge = $result['charge'];
		$orderCode = (string) $order['order_code'];
		$accessToken = (string) $result['access_token'];

		// HttpOnly; SameSite=Lax cookie authorizing /order/{code}, /status, and /reconcile (30 days)
		setcookie(
			'ts_order_' . $orderCode,
			$accessToken,
			array(
				'expires' => time() + (86400 * 30),
				'path' => '/',
				'secure' => is_https_request($_SERVER),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);

		$chargeId = (string) ($charge['charge_id'] ?? '');
		$checkoutUrl = $this->resolveSafeCheckoutUrl((string) ($charge['checkout_url'] ?? ''), $chargeId);

		if ($wantsJson)
		{
			$this->jsonResponse(201, array(
				'ok' => true,
				'order_code' => $orderCode,
				'status' => (string) $order['status'],
				'charge_id' => $chargeId,
				'checkout_url' => $checkoutUrl,
				'order_url' => base_url('order/' . rawurlencode($orderCode)),
				'hold_expires_at' => (string) $order['hold_expires_at'],
			));
			return;
		}

		redirect($checkoutUrl);
	}

	private function resolveSafeCheckoutUrl(string $rawUrl, string $chargeId): string
	{
		$fallback = base_url('syncpay/pay/' . rawurlencode($chargeId));
		$trimmed = trim($rawUrl);
		if ($trimmed === '')
		{
			return $fallback;
		}

		if ($trimmed[0] === '/')
		{
			return (strlen($trimmed) === 1 || $trimmed[1] !== '/') ? base_url(ltrim($trimmed, '/')) : $fallback;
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

	/**
	 * GET /robots.txt — Dynamic crawler instructions protecting private/staff routes.
	 */
	public function robots(): void
	{
		$lines = array(
			'User-agent: *',
			'Allow: /',
			'Allow: /event/',
			'Disallow: /admin',
			'Disallow: /gate',
			'Disallow: /auth',
			'Disallow: /panel',
			'Disallow: /order',
			'Disallow: /tiket-saya',
			'Disallow: /syncpay',
			'Disallow: /xray',
			'Disallow: /api',
			'Disallow: /checkout',
			'Disallow: /core_internal',
			'',
			'Sitemap: ' . base_url('sitemap.xml'),
			'',
		);
		$this->output
			->set_status_header(200)
			->set_content_type('text/plain', 'utf-8')
			->set_output(implode("\n", $lines));
	}

	/**
	 * GET /sitemap.xml — Dynamic XML sitemap listing public catalog & published events.
	 */
	public function sitemap(): void
	{
		$events = $this->coreModel->getPublishedEventsWithTiers();
		$xml = array(
			'<?xml version="1.0" encoding="UTF-8"?>',
			'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
			'  <url>',
			'    <loc>' . htmlspecialchars(base_url(), ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>',
			'    <changefreq>daily</changefreq>',
			'    <priority>1.0</priority>',
			'  </url>',
		);
		foreach ($events as $ev)
		{
			$slug = trim((string) ($ev['slug'] ?? ''));
			if ($slug === '')
			{
				continue;
			}
			$loc = base_url('event/' . rawurlencode($slug));
			$updatedRaw = (string) ($ev['updated_at'] ?? ($ev['created_at'] ?? ''));
			$ts = $updatedRaw !== '' ? strtotime($updatedRaw) : false;
			$xml[] = '  <url>';
			$xml[] = '    <loc>' . htmlspecialchars($loc, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>';
			if ($ts !== false && $ts > 0)
			{
				$xml[] = '    <lastmod>' . date('Y-m-d', $ts) . '</lastmod>';
			}
			$xml[] = '    <changefreq>daily</changefreq>';
			$xml[] = '    <priority>0.8</priority>';
			$xml[] = '  </url>';
		}
		$xml[] = '</urlset>';

		$this->output
			->set_status_header(200)
			->set_content_type('application/xml', 'utf-8')
			->set_output(implode("\n", $xml) . "\n");
	}

	private function wantsJsonResponse(): bool
	{
		$accept = (string) $this->input->get_request_header('Accept', true);
		return stripos($accept, 'application/json') !== false || $this->input->is_ajax_request();
	}

	private function humanErrorMessage(string $errorCode): string
	{
		switch ($errorCode)
		{
			case 'invalid_qty':
				return 'Jumlah tiket harus antara 1 sampai 4 per pesanan.';
			case 'invalid_buyer_name':
				return 'Nama lengkap pembeli wajib diisi.';
			case 'invalid_buyer_email':
				return 'Alamat email pembeli tidak valid.';
			case 'invalid_buyer_phone':
				return 'Nomor WhatsApp wajib diisi (9 sampai 15 digit) saat memilih pengiriman lewat WhatsApp.';
			case 'invalid_delivery_channel':
				return 'Pilih kanal pengiriman e-tiket antara Email atau WhatsApp.';
			case 'insufficient_quota':
				return 'Sisa kuota tidak mencukupi untuk jumlah yang dipilih. Silakan kurangi jumlah atau pilih tier lain.';
			case 'tier_not_found':
				return 'Tier tiket tidak ditemukan.';
			case 'event_not_published':
				return 'Acara ini tidak sedang dibuka untuk pemesanan.';
			case 'organizer_inactive':
				return 'Penyelenggara acara ini sedang dinonaktifkan oleh administrator.';
			case 'order_no_longer_held':
				return 'Waktu tahan kuota telah berakhir sebelum tagihan selesai dibuat. Silakan ulangi pemesanan.';
			default:
				return 'Pembuatan tagihan pembayaran gagal. Kuota Anda telah dikembalikan, silakan coba lagi.';
		}
	}
}
