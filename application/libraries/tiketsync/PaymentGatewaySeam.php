<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

/**
 * Seam for payment gateway charge creation and reconciliation status lookups.
 */
interface PaymentGatewaySeam
{
	/**
	 * Create (or idempotently retrieve) a payment charge for an order.
	 *
	 * @return array{ok:bool,http_status:int,charge:?array,error:?string}
	 */
	public function createCharge(array $orderPayload, string $corrId): array;

	/**
	 * Retrieve current payment charge status from the gateway for reconciliation.
	 *
	 * @return array{ok:bool,http_status:int,charge:?array,error:?string}
	 */
	public function fetchChargeStatus(string $chargeId, string $corrId): array;
}
