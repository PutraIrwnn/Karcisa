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

if ( ! class_exists('PurePdfTicket', false))
{
	require_once __DIR__ . '/PurePdfTicket.php';
}

/**
 * Optional WhatsApp webhook adapter.
 * Builds an in-memory vector PDF e-ticket + payment receipt (zero disk I/O) at send time
 * and delivers it with a thank-you caption to the local bot-wa-v2 bridge.
 */
class WhatsAppWebhookAdapter implements NotificationChannelSeam
{
	/** @var TicketSignerModule|null */
	private $signer;

	/** @var array */
	private $config;

	/**
	 * Accepts either ($signer, $config) or legacy ($config) for backwards compatibility.
	 *
	 * @param TicketSignerModule|array|null $signerOrConfig
	 */
	public function __construct($signerOrConfig = null, array $config = array())
	{
		if (is_array($signerOrConfig))
		{
			$this->signer = null;
			$this->config = $signerOrConfig;
		}
		else
		{
			$this->signer = ($signerOrConfig instanceof TicketSignerModule) ? $signerOrConfig : null;
			$this->config = $config;
		}
	}

	public function getChannel(): string
	{
		return 'WA_WEBHOOK';
	}

	public static function normalizePhone(string $raw): string
	{
		$digits = (string) preg_replace('/\D+/', '', $raw);
		if ($digits === '')
		{
			return '';
		}
		if (strpos($digits, '0') === 0)
		{
			return '62' . substr($digits, 1);
		}
		if (strpos($digits, '8') === 0)
		{
			return '62' . $digits;
		}
		return $digits;
	}

	/**
	 * @return array{ok:bool,http_status:int,error:?string}
	 */
	public function send(array $outboxRow, array $context = array()): array
	{
		$url = trim((string) ($this->config['url'] ?? (function_exists('tiketsync_config') ? tiketsync_config('WA_WEBHOOK_URL', '') : '')));
		if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false)
		{
			return array('ok' => false, 'http_status' => 503, 'error' => 'wa_webhook_not_configured');
		}
		if ( ! function_exists('curl_init'))
		{
			return array('ok' => false, 'http_status' => 503, 'error' => 'curl_extension_missing');
		}

		$bearer = trim((string) ($this->config['bearer_token'] ?? (function_exists('tiketsync_config') ? tiketsync_config('WA_WEBHOOK_BEARER_TOKEN', '') : '')));

		$meta = json_decode((string) ($outboxRow['payload_json'] ?? '{}'), true);
		if ( ! is_array($meta))
		{
			$meta = array();
		}

		$orderCode = (string) ($outboxRow['order_code'] ?? ($meta['order_code'] ?? ''));
		$meta['order_code'] = $orderCode;
		$baseUrl = isset($context['base_url'])
			? rtrim((string) $context['base_url'], '/')
			: (function_exists('detect_base_url') && isset($_SERVER['HTTP_HOST']) ? rtrim(detect_base_url($_SERVER), '/') : '');

		$ticketUrl = '';
		if (isset($meta['ticket_url']) && is_string($meta['ticket_url']) && preg_match('#^https?://#i', $meta['ticket_url']) === 1)
		{
			$ticketUrl = $meta['ticket_url'];
		}
		elseif (isset($context['access_token']) && is_string($context['access_token']) && $context['access_token'] !== '' && $baseUrl !== '')
		{
			$ticketUrl = $baseUrl . '/order/' . rawurlencode($orderCode) . '?k=' . rawurlencode($context['access_token']);
		}

		$normalizedTo = self::normalizePhone((string) ($outboxRow['recipient'] ?? ''));
		if ($normalizedTo === '')
		{
			return array('ok' => false, 'http_status' => 422, 'error' => 'invalid_recipient_phone');
		}

		$pdfBase64 = '';
		$pdfFilename = '';
		if ($this->signer !== null && isset($meta['ticket_public_ids']) && is_array($meta['ticket_public_ids']))
		{
			$ticketEntries = array();
			foreach ($meta['ticket_public_ids'] as $idx => $publicId)
			{
				$cleanId = strtolower(trim((string) $publicId));
				if (preg_match('/^[a-f0-9]{32}$/', $cleanId) !== 1)
				{
					continue;
				}
				$ticketEntries[] = array(
					'ticket_public_id' => $cleanId,
					'ticket_index' => $idx + 1,
					'qr_token' => $this->signer->signTicket($cleanId),
				);
			}
			if ( ! empty($ticketEntries))
			{
				$pdfBytes = PurePdfTicket::renderOrderPdf($meta, $ticketEntries);
				$pdfBase64 = base64_encode($pdfBytes);
				$pdfFilename = PurePdfTicket::safeFileName($orderCode);
				unset($pdfBytes);
			}
		}

		$caption = PurePdfTicket::formatReceiptCaption($meta, $ticketUrl);
		$payload = array(
			'to' => $normalizedTo,
			'message' => $caption,
			'order_code' => $orderCode,
			'ticket_url' => $ticketUrl !== '' ? $ticketUrl : ($baseUrl !== '' ? $baseUrl . '/tiket-saya' : ''),
			'correlation_id' => (string) ($outboxRow['correlation_id'] ?? ''),
		);
		if ($pdfBase64 !== '')
		{
			$payload['pdf_base64'] = $pdfBase64;
			$payload['pdf_filename'] = $pdfFilename;
		}
		$rawBody = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

		$defaultTimeout = $pdfBase64 !== '' ? 10 : 3;
		$timeout = max(1, min(15, (int) ($this->config['timeout'] ?? $defaultTimeout)));

		$headers = array(
			'Content-Type: application/json',
			'Accept: application/json',
			'Expect:',
		);
		if ($bearer !== '')
		{
			$headers[] = 'Authorization: Bearer ' . $bearer;
		}

		$ch = curl_init($url);
		if ($ch === false)
		{
			return array('ok' => false, 'http_status' => 502, 'error' => 'curl_init_failed');
		}
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(5, $timeout));
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

		$resp = curl_exec($ch);
		if ($resp === false)
		{
			$err = curl_error($ch);
			curl_close($ch);
			return array('ok' => false, 'http_status' => 502, 'error' => 'wa_curl_error: ' . $err);
		}
		$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);

		if ($status >= 200 && $status < 300)
		{
			return array('ok' => true, 'http_status' => $status, 'error' => null);
		}

		return array('ok' => false, 'http_status' => $status > 0 ? $status : 502, 'error' => 'wa_http_' . $status);
	}
}
