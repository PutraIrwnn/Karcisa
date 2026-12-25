<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

/**
 * Seam for outbox notification delivery channels (IN_APP_MAILBOX, SMTP_EMAIL, WA_WEBHOOK).
 */
interface NotificationChannelSeam
{
	public function getChannel(): string;

	/**
	 * @return array{ok:bool,http_status:int,error:?string}
	 */
	public function send(array $outboxRow, array $context = array()): array;
}
