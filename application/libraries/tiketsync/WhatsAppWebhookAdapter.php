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

/**
 * Optional generic WhatsApp webhook adapter (3s timeout).
 * Sends {to, message, order_code, ticket_url, correlation_id} without raw QR tokens.
 */
class WhatsAppWebhookAdapter implements NotificationChannelSeam
{
	/** @var array */
	private $config;

	public function __construct(array $config = array())
	{
		$this->config = $config;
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
		$timeout = max(1, min(3, (int) ($this->config['timeout'] ?? 3)));

		$meta = json_decode((string) ($outboxRow['payload_json'] ?? '{}'), true);
		if ( ! is_array($meta))
		{
			$meta = array();
		}

		$orderCode = (string) ($outboxRow['order_code'] ?? ($meta['order_code'] ?? ''));
		$eventTitle = (string) ($meta['event_title'] ?? 'Acara Karcisa');
		$qty = (int) ($meta['qty'] ?? 1);
		$baseUrl = isset($context['base_url'])
			? rtrim((string) $context['base_url'], '/')
			: (function_exists('detect_base_url') && isset($_SERVER['HTTP_HOST']) ? rtrim(detect_base_url($_SERVER), '/') : 'http://localhost');

		$ticketUrl = $baseUrl . '/tiket-saya';
		if (isset($meta['ticket_url']) && is_string($meta['ticket_url']) && preg_match('#^https?://#i', $meta['ticket_url']) === 1)
		{
			$ticketUrl = $meta['ticket_url'];
		}
		elseif (isset($context['access_token']) && is_string($context['access_token']) && $context['access_token'] !== '')
		{
			$ticketUrl = $baseUrl . '/order/' . rawurlencode($orderCode) . '?k=' . rawurlencode($context['access_token']);
		}

		$normalizedTo = self::normalizePhone((string) ($outboxRow['recipient'] ?? ''));
		if ($normalizedTo === '')
		{
			return array('ok' => false, 'http_status' => 422, 'error' => 'invalid_recipient_phone');
		}

		$payload = array(
			'to' => $normalizedTo,
			'message' => 'Karcisa: ' . $qty . ' tiket untuk ' . $eventTitle . ' (' . $orderCode . ') telah terbit. Buka e-tiket Anda melalui tautan berikut atau halaman Tiket saya: ' . $ticketUrl,
			'order_code' => $orderCode,
			'ticket_url' => $ticketUrl,
			'correlation_id' => (string) ($outboxRow['correlation_id'] ?? ''),
		);
		$rawBody = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

		$headers = array(
			'Content-Type: application/json',
			'Accept: application/json',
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
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeout);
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
