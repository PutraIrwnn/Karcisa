<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

if ( ! interface_exists('NotificationChannelSeam', false))
{
	require_once __DIR__ . '/NotificationChannelSeam.php';
}

/**
 * Always-on in-app mailbox notification adapter (metadata stored in DB; SVG QR rendered dynamically on view).
 */
class InAppMailboxAdapter implements NotificationChannelSeam
{
	public function getChannel(): string
	{
		return 'IN_APP_MAILBOX';
	}

	/**
	 * @return array{ok:bool,http_status:int,error:?string}
	 */
	public function send(array $outboxRow, array $context = array()): array
	{
		return array(
			'ok' => true,
			'http_status' => 200,
			'error' => null,
		);
	}
}
