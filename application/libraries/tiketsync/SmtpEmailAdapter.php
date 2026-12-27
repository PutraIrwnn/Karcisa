<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

if ( ! function_exists('tiketsync_config'))
{
	$cfgFile = dirname(__DIR__, 2) . '/config/tiketsync.php';
	if (is_file($cfgFile))
	{
		require_once $cfgFile;
	}
}

if ( ! interface_exists('NotificationChannelSeam', false))
{
	require_once __DIR__ . '/NotificationChannelSeam.php';
}

if ( ! class_exists('TicketSignerModule', false))
{
	require_once __DIR__ . '/TicketSignerModule.php';
}

if ( ! class_exists('PureSvgQr', false))
{
	require_once __DIR__ . '/PureSvgQr.php';
}

if ( ! class_exists('PurePdfTicket', false))
{
	require_once __DIR__ . '/PurePdfTicket.php';
}

/**
 * Optional VPS SMTP HTML email adapter with 3s connect timeout.
 * Dynamically recomputes inline SVG QR codes in memory at send time; never stores tokens in DB.
 */
class SmtpEmailAdapter implements NotificationChannelSeam
{
	/** @var TicketSignerModule|null */
	private $signer;

	/** @var array */
	private $config;

	public function __construct(?TicketSignerModule $signer = null, array $config = array())
	{
		$this->signer = $signer;
		$this->config = $config;
	}

	public function getChannel(): string
	{
		return 'SMTP_EMAIL';
	}

	/**
	 * @return array{ok:bool,http_status:int,error:?string}
	 */
	public function send(array $outboxRow, array $context = array()): array
	{
		$host = trim((string) ($this->config['host'] ?? (function_exists('tiketsync_config') ? tiketsync_config('SMTP_HOST', '') : '')));
		if ($host === '')
		{
			return array('ok' => false, 'http_status' => 503, 'error' => 'smtp_not_configured');
		}

		$port = (int) ($this->config['port'] ?? (function_exists('tiketsync_config') ? tiketsync_config('SMTP_PORT', 587) : 587));
		$user = (string) ($this->config['user'] ?? (function_exists('tiketsync_config') ? tiketsync_config('SMTP_USER', '') : ''));
		$pass = (string) ($this->config['pass'] ?? (function_exists('tiketsync_config') ? tiketsync_config('SMTP_PASS', '') : ''));
		$crypto = strtolower(trim((string) ($this->config['crypto'] ?? (function_exists('tiketsync_config') ? tiketsync_config('SMTP_CRYPTO', 'tls') : 'tls'))));
		$fromEmail = trim((string) ($this->config['from_email'] ?? (function_exists('tiketsync_config') ? tiketsync_config('SMTP_FROM_EMAIL', 'tiket@tiketsync.local') : 'tiket@tiketsync.local')));
		$fromName = trim((string) ($this->config['from_name'] ?? (function_exists('tiketsync_config') ? tiketsync_config('SMTP_FROM_NAME', 'TiketSync') : 'TiketSync')));

		$recipient = trim((string) ($outboxRow['recipient'] ?? ''));
		if ($recipient === '' || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false)
		{
			return array('ok' => false, 'http_status' => 422, 'error' => 'invalid_recipient_email');
		}

		$subject = (string) ($outboxRow['subject'] ?? 'E-Tiket TiketSync');
		$htmlBody = $this->renderHtmlBody($outboxRow);

		$timeout = max(1, min(3, (int) ($this->config['timeout'] ?? 3)));
		$remoteHost = ($crypto === 'ssl') ? ('ssl://' . $host) : $host;
		$errNo = 0;
		$errStr = '';
		$socket = @stream_socket_client(
			$remoteHost . ':' . $port,
			$errNo,
			$errStr,
			$timeout,
			STREAM_CLIENT_CONNECT
		);

		if ( ! is_resource($socket))
		{
			return array(
				'ok' => false,
				'http_status' => 502,
				'error' => 'smtp_connect_failed: ' . $errStr,
			);
		}

		stream_set_timeout($socket, $timeout);

		try
		{
			$expect = function (array $codes) use ($socket): string {
				$resp = '';
				while (($line = fgets($socket, 1024)) !== false)
				{
					$resp .= $line;
					if (isset($line[3]) && $line[3] === ' ')
					{
						break;
					}
				}
				$code = (int) substr($resp, 0, 3);
				if ( ! in_array($code, $codes, true))
				{
					throw new RuntimeException('smtp_unexpected_' . $code);
				}
				return $resp;
			};

			$writeCmd = function (string $cmd) use ($socket): void {
				fwrite($socket, $cmd . "\r\n");
			};

			$ehloHost = 'karcisa.local';
			if (strpos($fromEmail, '@') !== false)
			{
				$domainPart = strtolower(trim(substr($fromEmail, strpos($fromEmail, '@') + 1)));
				if (preg_match('/^[a-z0-9.-]+$/', $domainPart) === 1)
				{
					$ehloHost = $domainPart;
				}
			}

			$expect(array(220));
			$writeCmd('EHLO ' . $ehloHost);
			$expect(array(250));

			if ($crypto === 'tls')
			{
				$writeCmd('STARTTLS');
				$expect(array(220));
				if ( ! @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT))
				{
					throw new RuntimeException('smtp_starttls_failed');
				}
				$writeCmd('EHLO ' . $ehloHost);
				$expect(array(250));
			}

			if ($user !== '')
			{
				$writeCmd('AUTH LOGIN');
				$expect(array(334));
				$writeCmd(base64_encode($user));
				$expect(array(334));
				$writeCmd(base64_encode($pass));
				$expect(array(235));
			}

			$writeCmd('MAIL FROM:<' . $fromEmail . '>');
			$expect(array(250));
			$writeCmd('RCPT TO:<' . $recipient . '>');
			$expect(array(250, 251));
			$writeCmd('DATA');
			$expect(array(354));

			$encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
			$encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
			$msgId = '<' . bin2hex(random_bytes(12)) . '@' . $ehloHost . '>';
			$pdfAttachment = $this->buildPdfAttachment($outboxRow);

			if ($pdfAttachment !== null)
			{
				$boundary = 'karcisa-' . bin2hex(random_bytes(12));
				$headers = array(
					'Date: ' . date('r'),
					'Message-ID: ' . $msgId,
					'From: ' . $encodedFromName . ' <' . $fromEmail . '>',
					'To: <' . $recipient . '>',
					'Subject: ' . $encodedSubject,
					'MIME-Version: 1.0',
					'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
				);
				$htmlB64 = chunk_split(base64_encode($htmlBody), 76, "\r\n");
				$pdfB64 = chunk_split(base64_encode($pdfAttachment['bytes']), 76, "\r\n");
				$safePdfName = $pdfAttachment['filename'];
				$mimeBody = '--' . $boundary . "\r\n"
					. "Content-Type: text/html; charset=UTF-8\r\n"
					. "Content-Transfer-Encoding: base64\r\n\r\n"
					. $htmlB64 . "\r\n"
					. '--' . $boundary . "\r\n"
					. 'Content-Type: application/pdf; name="' . $safePdfName . "\"\r\n"
					. "Content-Transfer-Encoding: base64\r\n"
					. 'Content-Disposition: attachment; filename="' . $safePdfName . "\"\r\n\r\n"
					. $pdfB64 . "\r\n"
					. '--' . $boundary . "--\r\n";
				fwrite($socket, implode("\r\n", $headers) . "\r\n\r\n" . $mimeBody . ".\r\n");
			}
			else
			{
				$headers = array(
					'Date: ' . date('r'),
					'Message-ID: ' . $msgId,
					'From: ' . $encodedFromName . ' <' . $fromEmail . '>',
					'To: <' . $recipient . '>',
					'Subject: ' . $encodedSubject,
					'MIME-Version: 1.0',
					'Content-Type: text/html; charset=UTF-8',
					'Content-Transfer-Encoding: base64',
				);
				$encodedBody = chunk_split(base64_encode($htmlBody), 76, "\r\n");
				if ($encodedBody !== '' && substr($encodedBody, -2) !== "\r\n")
				{
					$encodedBody .= "\r\n";
				}
				fwrite($socket, implode("\r\n", $headers) . "\r\n\r\n" . $encodedBody . ".\r\n");
			}
			$expect(array(250));

			$writeCmd('QUIT');
			fclose($socket);
			return array('ok' => true, 'http_status' => 250, 'error' => null);
		}
		catch (Throwable $e)
		{
			@fclose($socket);
			return array('ok' => false, 'http_status' => 502, 'error' => $e->getMessage());
		}
	}

	private function renderHtmlBody(array $outboxRow): string
	{
		$meta = json_decode((string) ($outboxRow['payload_json'] ?? '{}'), true);
		if ( ! is_array($meta))
		{
			$meta = array();
		}

		$orderCode = htmlspecialchars((string) ($meta['order_code'] ?? ($outboxRow['order_code'] ?? '')), ENT_QUOTES, 'UTF-8');
		$eventTitle = htmlspecialchars((string) ($meta['event_title'] ?? 'Acara TiketSync'), ENT_QUOTES, 'UTF-8');
		$tierName = htmlspecialchars((string) ($meta['tier_name'] ?? 'Tiket'), ENT_QUOTES, 'UTF-8');
		$holderName = htmlspecialchars((string) ($meta['holder_name'] ?? 'Pembeli'), ENT_QUOTES, 'UTF-8');

		$qrBlocks = '';
		$publicIds = (isset($meta['ticket_public_ids']) && is_array($meta['ticket_public_ids']))
			? $meta['ticket_public_ids']
			: array();

		foreach ($publicIds as $idx => $publicId)
		{
			$cleanId = strtolower(trim((string) $publicId));
			if (preg_match('/^[a-f0-9]{32}$/', $cleanId) !== 1)
			{
				continue;
			}
			$svg = '';
			if ($this->signer !== null)
			{
				$svg = $this->signer->renderQrSvg($cleanId, 200, 4);
			}
			$num = $idx + 1;
			$qrBlocks .= '<div style="margin:16px 0;padding:16px;border:1px solid #E5E7EB;background:#FFFFFF;border-radius:8px;text-align:center;">'
				. '<div style="font-size:12px;color:#4B5563;margin-bottom:8px;">Tiket #' . $num . ' · ' . $tierName . '</div>'
				. $svg
				. '</div>';
		}

		return '<!DOCTYPE html><html lang="id"><body style="font-family:Inter,Arial,sans-serif;background:#F8F7F4;color:#111827;padding:24px;">'
			. '<div style="max-width:520px;margin:0 auto;background:#FFFFFF;border:1px solid #E5E7EB;border-radius:12px;padding:24px;">'
			. '<h1 style="margin:0 0 8px;font-size:20px;">' . $eventTitle . '</h1>'
			. '<p style="margin:0 0 12px;color:#111827;">Terima kasih telah membeli tiket di Karcisa.</p>'
			. '<p style="margin:0 0 16px;color:#4B5563;">Halo ' . $holderName . ', pembayaran untuk pesanan <strong>' . $orderCode . '</strong> telah kami terima (LUNAS). File PDF bukti pembayaran dan kode QR resmi terlampir pada email ini.</p>'
			. $qrBlocks
			. '<p style="margin:16px 0 0;font-size:12px;color:#6B7280;">Simpan lampiran PDF sebagai cadangan offline dan tunjukkan kode QR saat check-in di gate.</p>'
			. '</div></body></html>';
	}

	/**
	 * Dynamically generate an in-memory PDF ticket & receipt attachment when signer is available.
	 *
	 * @return array{filename:string,bytes:string}|null
	 */
	private function buildPdfAttachment(array $outboxRow): ?array
	{
		if ($this->signer === null)
		{
			return null;
		}
		$meta = json_decode((string) ($outboxRow['payload_json'] ?? '{}'), true);
		if ( ! is_array($meta))
		{
			return null;
		}
		$publicIds = (isset($meta['ticket_public_ids']) && is_array($meta['ticket_public_ids']))
			? $meta['ticket_public_ids']
			: array();
		$entries = array();
		foreach ($publicIds as $idx => $publicId)
		{
			$cleanId = strtolower(trim((string) $publicId));
			if (preg_match('/^[a-f0-9]{32}$/', $cleanId) !== 1)
			{
				continue;
			}
			$entries[] = array(
				'ticket_public_id' => $cleanId,
				'ticket_index' => $idx + 1,
				'qr_token' => $this->signer->signTicket($cleanId),
			);
		}
		if (empty($entries))
		{
			return null;
		}
		$orderCode = (string) ($meta['order_code'] ?? ($outboxRow['order_code'] ?? ''));
		$meta['order_code'] = $orderCode;
		return array(
			'filename' => PurePdfTicket::safeFileName($orderCode),
			'bytes' => PurePdfTicket::renderOrderPdf($meta, $entries),
		);
	}
}
