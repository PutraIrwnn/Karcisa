<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

if ( ! interface_exists('TicketFulfillmentSeam', false))
{
	require_once __DIR__ . '/TicketFulfillmentSeam.php';
}

if ( ! class_exists('InternalHttpClient', false))
{
	require_once __DIR__ . '/InternalHttpClient.php';
}

/**
 * Signed HTTP adapter communicating exclusively with POST /gate/api/v1/issue.
 */
class GateHttpFulfillmentAdapter implements TicketFulfillmentSeam
{
	/** @var InternalHttpClient */
	private $client;

	/** @var array */
	private $defaultOpts;

	public function __construct(InternalHttpClient $client, array $defaultOpts = array())
	{
		$this->client = $client;
		$this->defaultOpts = $defaultOpts;
	}

	/**
	 * @return array{ok:bool,http_status:int,issued_count:int,tickets:array,error:?string}
	 */
	public function issueTickets(array $orderPayload, string $corrId): array
	{
		$orderCode = trim((string) ($orderPayload['order_code'] ?? ''));
		if ($orderCode === '')
		{
			return array(
				'ok' => false,
				'http_status' => 422,
				'issued_count' => 0,
				'tickets' => array(),
				'error' => 'missing_order_code',
			);
		}

		$opts = array_merge($this->defaultOpts, array(
			'correlation_id' => $corrId,
			'idempotency_key' => 'issue_' . $orderCode,
		));

		$resp = $this->client->request(
			'CORE',
			'GATE',
			'POST',
			'/gate/api/v1/issue',
			$orderPayload,
			$opts
		);

		$status = (int) ($resp['status'] ?? 0);
		$json = (isset($resp['json']) && is_array($resp['json'])) ? $resp['json'] : null;

		if ($status >= 200 && $status < 300 && $json !== null)
		{
			$tickets = (isset($json['tickets']) && is_array($json['tickets'])) ? $json['tickets'] : array();
			$issuedCount = isset($json['issued_count']) ? (int) $json['issued_count'] : count($tickets);
			return array(
				'ok' => true,
				'http_status' => $status,
				'issued_count' => $issuedCount,
				'tickets' => $tickets,
				'error' => null,
			);
		}

		$error = $resp['error'] ?? null;
		if (($error === null || $error === '') && $json !== null)
		{
			$error = isset($json['error']) ? (string) $json['error'] : (isset($json['message']) ? (string) $json['message'] : null);
		}
		if ($error === null || $error === '')
		{
			$error = 'gate_unavailable';
		}

		return array(
			'ok' => false,
			'http_status' => $status > 0 ? $status : 503,
			'issued_count' => 0,
			'tickets' => array(),
			'error' => (string) $error,
		);
	}
}
