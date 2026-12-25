<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

if ( ! interface_exists('PaymentGatewaySeam', false))
{
	require_once __DIR__ . '/PaymentGatewaySeam.php';
}

if ( ! class_exists('InternalHttpClient', false))
{
	require_once __DIR__ . '/InternalHttpClient.php';
}

/**
 * Signed HTTP adapter communicating exclusively with /syncpay/api/v1/*.
 */
class SyncPayLocalAdapter implements PaymentGatewaySeam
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
	 * @return array{ok:bool,http_status:int,charge:?array,error:?string}
	 */
	public function createCharge(array $orderPayload, string $corrId): array
	{
		$orderCode = trim((string) ($orderPayload['external_order_code'] ?? ''));
		if ($orderCode === '')
		{
			return array(
				'ok' => false,
				'http_status' => 422,
				'charge' => null,
				'error' => 'missing_external_order_code',
			);
		}

		$opts = array_merge($this->defaultOpts, array(
			'correlation_id' => $corrId,
			'idempotency_key' => 'charge_' . $orderCode,
		));

		$resp = $this->client->request(
			'CORE',
			'SYNCPAY',
			'POST',
			'/syncpay/api/v1/charges',
			$orderPayload,
			$opts
		);

		return $this->mapResponse($resp);
	}

	/**
	 * @return array{ok:bool,http_status:int,charge:?array,error:?string}
	 */
	public function fetchChargeStatus(string $chargeId, string $corrId): array
	{
		$trimmed = trim($chargeId);
		if ($trimmed === '')
		{
			return array(
				'ok' => false,
				'http_status' => 422,
				'charge' => null,
				'error' => 'missing_charge_id',
			);
		}

		$opts = array_merge($this->defaultOpts, array(
			'correlation_id' => $corrId,
		));

		$resp = $this->client->request(
			'CORE',
			'SYNCPAY',
			'GET',
			'/syncpay/api/v1/charges/' . rawurlencode($trimmed),
			array(),
			$opts
		);

		return $this->mapResponse($resp);
	}

	/**
	 * @return array{ok:bool,http_status:int,charge:?array,error:?string}
	 */
	private function mapResponse(array $resp): array
	{
		$status = (int) ($resp['status'] ?? 0);
		$json = (isset($resp['json']) && is_array($resp['json'])) ? $resp['json'] : null;

		if ($status >= 200 && $status < 300 && $json !== null)
		{
			return array(
				'ok' => true,
				'http_status' => $status,
				'charge' => $json,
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
			$error = 'gateway_error';
		}

		return array(
			'ok' => false,
			'http_status' => $status > 0 ? $status : 502,
			'charge' => $json,
			'error' => (string) $error,
		);
	}
}
