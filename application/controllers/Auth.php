<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'models/Core_model.php';
require_once APPPATH . 'libraries/tiketsync/RateLimiter.php';

/**
 * Staff authentication controller (Service 1: Core).
 * Verifies bcrypt hashes from core_staff_users, regenerates session IDs,
 * and validates ?next= redirect targets strictly against safe local paths.
 */
#[AllowDynamicProperties]
class Auth extends MY_Controller
{
	/** @var Core_model */
	private $coreModel;

	public function __construct()
	{
		parent::__construct();
		$this->coreModel = new Core_model();
	}

	/**
	 * GET|POST /auth/login
	 */
	public function login(): void
	{
		$method = strtoupper((string) $this->input->method(true));
		$existing = $this->session->userdata('tiketsync_staff');
		$rawNext = ($method === 'POST')
			? (string) $this->input->post('next', false)
			: (string) $this->input->get('next', false);

		if (is_array($existing) && ! empty($existing['id']) && ! empty($existing['role']) && $method === 'GET')
		{
			redirect(base_url(ltrim($this->resolveRoleRedirect((string) $existing['role'], $rawNext), '/')), 'location', 302);
			return;
		}

		if ($method === 'POST')
		{
			$clientIp = RateLimiter::clientIp($_SERVER);
			$limiter = new RateLimiter();
			$limit = $limiter->hit('auth_login', $clientIp, 10, 60);
			if ( ! $limit['allowed'])
			{
				$this->output->set_status_header(429);
				$this->output->set_header('Retry-After: ' . (int) $limit['retry_after']);
				$this->load->view('admin/login', array(
					'staff' => null,
					'isPublic' => true,
					'error' => 'Terlalu banyak percobaan masuk. Coba kembali dalam ' . (int) $limit['retry_after'] . ' detik.',
					'username' => trim((string) $this->input->post('username', true)),
					'next' => $this->sanitizeNext($rawNext),
					'csrf_name' => $this->security->get_csrf_token_name(),
					'csrf_hash' => $this->security->get_csrf_hash(),
				));
				return;
			}

			$username = trim((string) $this->input->post('username', true));
			$password = (string) $this->input->post('password', false);

			$user = ($username !== '') ? $this->coreModel->getStaffByUsername($username) : null;
			// Fixed cost=10 dummy hash for constant-time check on unknown/inactive usernames.
			$dummyHash = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
			$hashToCheck = (is_array($user) && is_string($user['password_hash'] ?? null)) ? (string) $user['password_hash'] : $dummyHash;
			$pwMatches = password_verify($password, $hashToCheck);
			$isValid = is_array($user)
				&& (int) ($user['is_active'] ?? 0) === 1
				&& $pwMatches;

			if ($isValid)
			{
				$orgSuspended = ($user['role'] !== 'ADMIN')
					&& isset($user['organizer_id']) && $user['organizer_id'] !== null
					&& (int) ($user['organizer_is_active'] ?? 1) !== 1;
				if ($orgSuspended)
				{
					$this->output->set_status_header(403);
					$this->load->view('admin/login', array(
						'staff' => null,
						'isPublic' => true,
						'error' => 'Akun penyelenggara sedang dinonaktifkan oleh administrator.',
						'username' => $username,
						'next' => $this->sanitizeNext($rawNext),
						'csrf_name' => $this->security->get_csrf_token_name(),
						'csrf_hash' => $this->security->get_csrf_hash(),
					));
					return;
				}

				$limiter->clear('auth_login', $clientIp);
				$this->session->sess_regenerate(TRUE);
				$this->session->set_userdata('tiketsync_staff', array(
					'id' => (int) $user['id'],
					'username' => (string) $user['username'],
					'full_name' => (string) $user['full_name'],
					'role' => (string) $user['role'],
					'organizer_id' => isset($user['organizer_id']) && $user['organizer_id'] !== null ? (int) $user['organizer_id'] : null,
					'organizer_name' => isset($user['organizer_name']) && $user['organizer_name'] !== null ? (string) $user['organizer_name'] : null,
				));

				$targetPath = $this->resolveRoleRedirect((string) $user['role'], $rawNext);
				redirect(base_url(ltrim($targetPath, '/')), 'location', 302);
				return;
			}

			$this->output->set_status_header(401);
			$this->load->view('admin/login', array(
				'staff' => null,
				'isPublic' => true,
				'error' => 'Nama pengguna atau kata sandi tidak sesuai.',
				'username' => $username,
				'next' => $this->sanitizeNext($rawNext),
				'csrf_name' => $this->security->get_csrf_token_name(),
				'csrf_hash' => $this->security->get_csrf_hash(),
			));
			return;
		}

		$this->load->view('admin/login', array(
			'staff' => null,
			'isPublic' => true,
			'error' => '',
			'username' => '',
			'next' => $this->sanitizeNext($rawNext),
			'csrf_name' => $this->security->get_csrf_token_name(),
			'csrf_hash' => $this->security->get_csrf_hash(),
		));
	}

	/**
	 * POST /auth/logout
	 */
	public function logout(): void
	{
		if (strtoupper((string) $this->input->method(true)) !== 'POST')
		{
			$this->jsonResponse(405, array('error' => 'method_not_allowed'));
			return;
		}

		$this->session->unset_userdata('tiketsync_staff');
		$this->session->sess_regenerate(TRUE);
		redirect(base_url('auth/login'), 'location', 302);
	}

	/**
	 * Strictly allow safe same-app paths; reject protocol-relative //, schemes, CRLF, and traversal.
	 */
	private function sanitizeNext(string $rawNext): string
	{
		if ($rawNext === '')
		{
			return '';
		}

		if (preg_match('/[\r\n\0\\\\]/', $rawNext) === 1)
		{
			return '';
		}

		$trimmed = trim($rawNext);
		if ($trimmed === '' || strpos($trimmed, '//') !== false || strpos($trimmed, ':') !== false || strpos($trimmed, '..') !== false)
		{
			return '';
		}

		// MY_Controller passes uri_string() without a leading slash.
		$candidate = ($trimmed[0] === '/') ? $trimmed : ('/' . $trimmed);
		if (preg_match('/^\/[a-zA-Z0-9_\/-]+$/', $candidate) !== 1)
		{
			return '';
		}

		return $candidate;
	}

	private function resolveRoleRedirect(string $role, string $rawNext): string
	{
		$safeNext = $this->sanitizeNext($rawNext);
		$default = ($role === 'GATE') ? '/gate/scanner' : '/admin';

		if ($safeNext === '')
		{
			return $default;
		}

		if ($role === 'GATE')
		{
			$allowedPrefixes = array('/gate/scanner', '/xray');
		}
		elseif ($role === 'ORGANIZER')
		{
			$allowedPrefixes = array('/admin', '/gate/scanner');
		}
		else
		{
			$allowedPrefixes = array('/admin', '/syncpay/console', '/gate/scanner', '/xray');
		}

		foreach ($allowedPrefixes as $prefix)
		{
			if ($safeNext === $prefix || strpos($safeNext, $prefix . '/') === 0)
			{
				return $safeNext;
			}
		}

		return $default;
	}
}
