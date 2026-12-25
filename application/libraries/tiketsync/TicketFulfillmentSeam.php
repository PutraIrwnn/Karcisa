<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

/**
 * Seam decoupling Core WebhookReceiverModule from Gate ticket issuance transport.
 */
interface TicketFulfillmentSeam
{
	/**
	 * Idempotently issue tickets for a paid order.
	 *
	 * @return array{ok:bool,http_status:int,issued_count:int,tickets:array,error:?string}
	 */
	public function issueTickets(array $orderPayload, string $corrId): array;
}
