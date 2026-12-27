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
require_once APPPATH . 'libraries/tiketsync/PureSvgQr.php';
require_once APPPATH . 'libraries/tiketsync/TicketFulfillmentSeam.php';
require_once APPPATH . 'libraries/tiketsync/GateHttpFulfillmentAdapter.php';
require_once APPPATH . 'libraries/tiketsync/WebhookReceiverModule.php';
require_once APPPATH . 'libraries/tiketsync/RateLimiter.php';

#[AllowDynamicProperties]
class Orders extends MY_Controller
{
	/** @var Core_model */
	private $coreModel;

	/** @var InternalHttpClient */
	private $httpClient;

	/** @var InventoryHoldModule */
	private $holdModule;

	/** @var WebhookReceiverModule */
	private $webhookReceiver;

	public function __construct()
	{
		parent::__construct();
		$this->coreModel = new Core_model();
		$eaiModel = new Eai_model();
		$telemetry = new EaiTelemetryModule($eaiModel);
		$this->httpClient = new InternalHttpClient($telemetry);
		$gateway = new SyncPayLocalAdapter($this->httpClient);
		$this->holdModule = new InventoryHoldModule($this->coreModel, $gateway);
		$fulfillment = new GateHttpFulfillmentAdapter($this->httpClient);
		$this->webhookReceiver = new WebhookReceiverModule($this->coreModel, $fulfillment, $telemetry);
	}

	/**
	 * GET|POST /tiket-saya — Retrieve orders saved on this device cookie or by order_code + buyer_email.
	 */
	public function my_tickets(): void
	{
		$this->holdModule->reclaimAllExpired();
		$lookupError = null;
		$lastCode = '';
		$lastEmail = '';

		if (strtoupper((string) $this->input->method(true)) === 'POST')
		{
			$rl = (new RateLimiter())->hit('my_tickets_lookup', RateLimiter::clientIp($_SERVER), 15, 60);
			if ( ! $rl['allowed'])
			{
				$this->output->set_status_header(429);
				$this->output->set_header('Retry-After: ' . (int) $rl['retry_after']);
				$lookupError = 'Terlalu banyak percobaan pencarian. Coba kembali dalam ' . (int) $rl['retry_after'] . ' detik.';
				$savedOrders = $this->holdModule->getAuthorizedOrdersFromCookies($_COOKIE, 10);
				$this->load->view('buyer/my_tickets', array(
					'orders' => $savedOrders,
					'error' => $lookupError,
					'lastCode' => '',
					'lastEmail' => '',
					'csrf_name' => $this->security->get_csrf_token_name(),
					'csrf_hash' => $this->security->get_csrf_hash(),
				));
				return;
			}

			$lastCode = strtoupper(trim((string) $this->input->post('order_code', true)));
			$lastEmail = trim((string) $this->input->post('buyer_email', true));

			if ( ! $this->isValidOrderCode($lastCode) || $lastEmail === '')
			{
				$this->output->set_status_header(422);
				$lookupError = 'Masukkan kode pesanan dan alamat email yang digunakan saat memesan.';
			}
			else
			{
				$order = $this->coreModel->getOrderWithDetailsByCode($lastCode);
				$expectedEmail = ($order !== null) ? strtolower(trim((string) ($order['buyer_email'] ?? ''))) : '';
				$givenEmail = strtolower($lastEmail);

				if ($order === null || $expectedEmail === '' || ! hash_equals($expectedEmail, $givenEmail))
				{
					$this->output->set_status_header(404);
					$lookupError = 'Pesanan tidak ditemukan atau alamat email tidak cocok.';
				}
				else
				{
					$token = $this->holdModule->deriveOrderAccessToken($order);
					setcookie(
						'ts_order_' . (string) $order['order_code'],
						$token,
						array(
							'expires' => time() + (86400 * 30),
							'path' => '/',
							'secure' => is_https_request($_SERVER),
							'httponly' => true,
							'samesite' => 'Lax',
						)
					);
					redirect(base_url('order/' . rawurlencode((string) $order['order_code'])));
					return;
				}
			}
		}

		$savedOrders = $this->holdModule->getAuthorizedOrdersFromCookies($_COOKIE, 10);
		$this->load->view('buyer/my_tickets', array(
			'orders' => $savedOrders,
			'error' => $lookupError,
			'lastCode' => $lastCode,
			'lastEmail' => $lastEmail,
			'csrf_name' => $this->security->get_csrf_token_name(),
			'csrf_hash' => $this->security->get_csrf_hash(),
		));
	}

	/**
	 * GET /order/{order_code} — Minimal order/pass HTML view guarded by HttpOnly cookie or ?k= HMAC.
	 */
	public function show(string $orderCode = ''): void
	{
		if ( ! $this->isValidOrderCode($orderCode))
		{
			show_404();
			return;
		}

		$order = $this->coreModel->getOrderWithDetailsByCode($orderCode);
		if ($order === null)
		{
			show_404();
			return;
		}

		$cookieToken = $this->readCookieToken($orderCode);
		$queryToken = $this->readQueryToken();
		if ( ! $this->holdModule->authorizeOrderAccess($order, $cookieToken, $queryToken))
		{
			$this->output->set_status_header(403);
			show_error('Tautan pesanan tidak valid atau akses ditolak.', 403, 'Akses Ditolak');
			return;
		}

		// Promote only an independently verified ?k= token into the HttpOnly cookie.
		if ($queryToken !== null && $queryToken !== ''
			&& $this->holdModule->authorizeOrderAccess($order, null, $queryToken)
			&& ($cookieToken === null || ! hash_equals($cookieToken, $queryToken)))
		{
			setcookie(
				'ts_order_' . $orderCode,
				$queryToken,
				array(
					'expires' => time() + (86400 * 30),
					'path' => '/',
					'secure' => is_https_request($_SERVER),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
		}

		$nowSql = date('Y-m-d H:i:s');
		if ($order['status'] === 'HELD' && $order['hold_expires_at'] <= $nowSql)
		{
			$this->holdModule->reclaimExpiredForTier((int) $order['tier_id'], $nowSql);
			$order = $this->coreModel->getOrderWithDetailsByCode($orderCode);
		}

		$tickets = array();
		if (($order['status'] ?? '') === 'PAID')
		{
			$corrId = (string) ($order['correlation_id'] !== '' ? $order['correlation_id'] : ('corr-' . bin2hex(random_bytes(6))));
			$ticketsResp = $this->httpClient->request(
				'CORE',
				'GATE',
				'GET',
				'/gate/api/v1/orders/' . rawurlencode($orderCode) . '/tickets',
				array(),
				array('correlation_id' => $corrId)
			);
			if ((int) ($ticketsResp['status'] ?? 0) === 200 && isset($ticketsResp['json']['tickets']) && is_array($ticketsResp['json']['tickets']))
			{
				$tickets = $ticketsResp['json']['tickets'];
			}
		}

		$this->load->view('buyer/order_pass', array(
			'order' => $order,
			'tickets' => $tickets,
			'csrf_name' => $this->security->get_csrf_token_name(),
			'csrf_hash' => $this->security->get_csrf_hash(),
		));
	}

	/**
	 * GET /order/{order_code}/status — Pure read-only status poller (never dispatches outbox).
	 */
	public function status(string $orderCode = ''): void
	{
		@session_write_close();
		if ( ! $this->isValidOrderCode($orderCode))
		{
			$this->jsonResponse(404, array('error' => 'order_not_found'));
			return;
		}

		$order = $this->coreModel->getOrderByCode($orderCode);
		if ($order === null)
		{
			$this->jsonResponse(404, array('error' => 'order_not_found'));
			return;
		}

		$cookieToken = $this->readCookieToken($orderCode);
		$queryToken = $this->readQueryToken();
		if ( ! $this->holdModule->authorizeOrderAccess($order, $cookieToken, $queryToken))
		{
			$this->jsonResponse(403, array(
				'error' => 'forbidden',
				'message' => 'Akses pesanan ditolak.',
			));
			return;
		}

		$ticketStates = array();
		if (($order['status'] ?? '') === 'PAID')
		{
			$corrId = (string) ($order['correlation_id'] !== '' ? $order['correlation_id'] : ('corr-' . bin2hex(random_bytes(6))));
			$ticketsResp = $this->httpClient->request(
				'CORE',
				'GATE',
				'GET',
				'/gate/api/v1/orders/' . rawurlencode($orderCode) . '/tickets',
				array(),
				array('correlation_id' => $corrId, 'log_telemetry' => false)
			);
			if ((int) ($ticketsResp['status'] ?? 0) === 200 && isset($ticketsResp['json']['tickets']) && is_array($ticketsResp['json']['tickets']))
			{
				foreach ($ticketsResp['json']['tickets'] as $t)
				{
					// Expose only check-in state (never qr_token) on lightweight polling responses.
					$ticketStates[] = array(
						'ticket_public_id' => (string) ($t['ticket_public_id'] ?? ''),
						'status' => (string) ($t['status'] ?? 'ISSUED'),
						'checked_in_at' => isset($t['checked_in_at']) ? $t['checked_in_at'] : null,
					);
				}
			}
		}

		$this->jsonResponse(200, array(
			'order_code' => (string) $order['order_code'],
			'status' => (string) $order['status'],
			'qty' => (int) $order['qty'],
			'issued_ticket_count' => (int) $order['issued_ticket_count'],
			'total_amount_idr' => (int) $order['total_amount_idr'],
			'payment_charge_id' => $order['payment_charge_id'],
			'hold_expires_at' => (string) $order['hold_expires_at'],
			'paid_at' => $order['paid_at'],
			'correlation_id' => (string) $order['correlation_id'],
			'tickets' => $ticketStates,
		));
	}

	/**
	 * POST /order/{order_code}/reconcile — Reconciles charge status with SyncPay.
	 */
	public function reconcile(string $orderCode = ''): void
	{
		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		if ( ! $this->isValidOrderCode($orderCode))
		{
			$this->jsonResponse(404, array('error' => 'order_not_found'));
			return;
		}

		$order = $this->coreModel->getOrderByCode($orderCode);
		if ($order === null)
		{
			$this->jsonResponse(404, array('error' => 'order_not_found'));
			return;
		}

		$cookieToken = $this->readCookieToken($orderCode);
		$queryToken = $this->readQueryToken();
		if ( ! $this->holdModule->authorizeOrderAccess($order, $cookieToken, $queryToken))
		{
			$this->jsonResponse(403, array(
				'error' => 'forbidden',
				'message' => 'Akses pesanan ditolak.',
			));
			return;
		}

		$corrId = (string) ($order['correlation_id'] !== '' ? $order['correlation_id'] : ('corr-' . bin2hex(random_bytes(6))));
		$result = $this->holdModule->reconcileOrder($orderCode, $corrId, $this->getReconcileFulfillCallback());
		$freshOrder = $result['order'];

		$this->jsonResponse((int) $result['http_status'], array(
			'ok' => (bool) $result['ok'],
			'action' => (string) $result['action'],
			'order_code' => $orderCode,
			'status' => $freshOrder !== null ? (string) $freshOrder['status'] : null,
			'issued_ticket_count' => $freshOrder !== null ? (int) $freshOrder['issued_ticket_count'] : 0,
			'charge_status' => is_array($result['charge']) ? ($result['charge']['status'] ?? null) : null,
			'error' => $result['error'],
		));
	}

	/**
	 * Extension hook for Task 5 to wire WebhookReceiverModule on PAID reconciliation.
	 */
	protected function getReconcileFulfillCallback(): ?callable
	{
		return array($this->webhookReceiver, 'applyReconciledPaidCharge');
	}

	private function isValidOrderCode(string $orderCode): bool
	{
		return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $orderCode) === 1;
	}

	private function readCookieToken(string $orderCode): ?string
	{
		$cookieName = 'ts_order_' . $orderCode;
		if ( ! isset($_COOKIE[$cookieName]) || ! is_string($_COOKIE[$cookieName]))
		{
			return null;
		}
		return $_COOKIE[$cookieName];
	}

	private function readQueryToken(): ?string
	{
		if ( ! isset($_GET['k']) || ! is_string($_GET['k']))
		{
			return null;
		}
		return $_GET['k'];
	}
}
