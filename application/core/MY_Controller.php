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
	 * Enforces staff session authentication and role authorization.
	 * Redirects HTML requests to /auth/login or exits with 401/403 JSON on API routes.
	 */
	protected function requireStaff(array $allowedRoles): array
	{
		$staff = $this->session->userdata('tiketsync_staff');
		$isAuthenticated = is_array($staff) && ! empty($staff['id']) && ! empty($staff['role']);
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
