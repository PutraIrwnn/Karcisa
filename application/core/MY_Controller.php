<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'config/tiketsync.php';

#[AllowDynamicProperties]
class MY_Controller extends CI_Controller
{
	public function __construct()
	{
		parent::__construct();
		date_default_timezone_set('Asia/Jakarta');
		$this->enforceProductionSecrets();
	}

	/**
	 * Fail-closed guard preventing publicly known dev-boc-* secrets on non-local production hosts.
	 * Uses REMOTE_ADDR (never spoofable HTTP_HOST alone) or explicit ALLOW_DEV_SECRETS=1.
	 */
	private function enforceProductionSecrets(): void
	{
		if (PHP_SAPI === 'cli' || ! defined('ENVIRONMENT') || ENVIRONMENT !== 'production')
		{
			return;
		}
		if ((string) tiketsync_config('ALLOW_DEV_SECRETS', '0') === '1')
		{
			return;
		}
		$remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
		$trustCf = (string) tiketsync_config('TRUST_CF_HEADERS', '0') === '1';
		$hasProxyHeaders = ! empty($_SERVER['HTTP_CF_CONNECTING_IP']) || ! empty($_SERVER['HTTP_X_FORWARDED_FOR']);
		$isDirectLoopback = in_array($remoteAddr, array('127.0.0.1', '::1'), true) && ! ($trustCf || $hasProxyHeaders);
		if ($isDirectLoopback)
		{
			return;
		}
		$weakKeys = function_exists('tiketsync_using_default_secrets') ? tiketsync_using_default_secrets() : array();
		if (count($weakKeys) > 0)
		{
			http_response_code(500);
			header('Content-Type: text/plain; charset=utf-8');
			echo 'Konfigurasi produksi belum lengkap. Ganti secret default sebelum menjalankan Karcisa di domain publik: ' . implode(', ', $weakKeys);
			exit(1);
		}
	}

	/**
	 * Writes a JSON response with clean status and no-store cache headers.
	 */
	protected function jsonResponse(int $status, array $payload): void
	{
		$json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if ($json === false)
		{
			$status = 500;
			$json = '{"error":"json_encode_failed"}';
		}

		$this->output
			->set_status_header($status)
			->set_content_type('application/json', 'utf-8')
			->set_header('Cache-Control: no-store')
			->set_output($json);
	}

	/**
	 * Enforces staff session authentication, live DB active-status check (staff & organizer),
	 * and role authorization. Redirects HTML requests to /auth/login or exits with 401/403 JSON.
	 */
	protected function requireStaff(array $allowedRoles): array
	{
		$staff = $this->session->userdata('tiketsync_staff');
		$isAuthenticated = is_array($staff) && ! empty($staff['id']) && ! empty($staff['role']);

		if ($isAuthenticated && isset($this->db) && isset($this->db->conn_id) && $this->db->conn_id instanceof mysqli)
		{
			if ( ! class_exists('Core_model', false))
			{
				require_once APPPATH . 'models/Core_model.php';
			}
			$fresh = (new Core_model($this->db->conn_id))->getStaffByUsername((string) ($staff['username'] ?? ''));
			$staffActive = is_array($fresh) && (int) ($fresh['is_active'] ?? 0) === 1;
			$orgActive = true;
			if ($staffActive && ($fresh['role'] ?? '') !== 'ADMIN' && isset($fresh['organizer_id']) && $fresh['organizer_id'] !== null)
			{
				$orgActive = ((int) ($fresh['organizer_is_active'] ?? 1) === 1);
			}
			if ( ! $staffActive || ! $orgActive)
			{
				$this->session->unset_userdata('tiketsync_staff');
				$isAuthenticated = false;
				$staff = null;
			}
			else
			{
				$staff['role'] = (string) $fresh['role'];
				$staff['organizer_id'] = isset($fresh['organizer_id']) && $fresh['organizer_id'] !== null ? (int) $fresh['organizer_id'] : null;
				$staff['organizer_name'] = isset($fresh['organizer_name']) && $fresh['organizer_name'] !== null ? (string) $fresh['organizer_name'] : null;
			}
		}

		$isAuthorized = $isAuthenticated && in_array($staff['role'], $allowedRoles, true);

		if ($isAuthorized)
		{
			return $staff;
		}

		$uri = uri_string();
		$accept = (string) $this->input->get_request_header('Accept', true);
		$wantsJson = (
			stripos($accept, 'application/json') !== false
			|| $this->input->is_ajax_request()
			|| strpos($uri, 'api/') === 0
			|| strpos($uri, 'syncpay/api/') === 0
			|| strpos($uri, 'gate/api/') === 0
		);

		$status = $isAuthenticated ? 403 : 401;
		$errorCode = $isAuthenticated ? 'forbidden' : 'unauthorized';
		$message = $isAuthenticated
			? 'Akses ditolak untuk peran Anda.'
			: 'Silakan masuk terlebih dahulu.';

		if ($wantsJson)
		{
			http_response_code($status);
			header('Content-Type: application/json; charset=utf-8');
			header('Cache-Control: no-store');
			echo json_encode(
				array('error' => $errorCode, 'message' => $message),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
			exit;
		}

		if ( ! $isAuthenticated)
		{
			redirect('auth/login?next=' . rawurlencode($uri), 'location', 302);
			exit;
		}

		show_error($message, 403, 'Akses Ditolak');
		exit;
	}

	/**
	 * Returns the exact raw HTTP request body for canonical HMAC verification.
	 */
	protected function readRawBody(): string
	{
		return (string) $this->input->raw_input_stream;
	}
}
