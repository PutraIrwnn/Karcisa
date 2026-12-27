<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

if ( ! class_exists('Eai_model', false))
{
	$eaiModelPath = dirname(__DIR__, 2) . '/models/Eai_model.php';
	if (is_file($eaiModelPath))
	{
		require_once $eaiModelPath;
	}
}

/**
 * Sanitizing append-only telemetry module for eai_wire_logs and Live EAI X-Ray.
 */
class EaiTelemetryModule
{
	private const ALLOWED_SOURCES = array('CORE', 'SYNCPAY', 'GATE', 'OUTBOX', 'CLIENT');
	private const ALLOWED_PROTOCOLS = array('REST', 'WEBHOOK', 'OUTBOX', 'SCAN');
	private const ALLOWED_HMAC = array('VALID', 'INVALID', 'NA');
	private const ALLOWED_IDEMPOTENCY = array('NEW', 'DUPLICATE', 'NA');

	private const REDACTED_KEYS = array(
		'qr_token',
		'raw_token',
		'qr_payload',
		'access_token',
		'access_salt',
		'ticket_url',
		'pdf_base64',
		'pdf_filename',
		'charge_id',
		'signature',
		'x-service-signature',
		'x_service_signature',
		'secret',
		'password',
		'password_hash',
		'authorization',
		'bearer',
		'api_key',
		'k',
		'token',
		'qr',
	);

	private const EMAIL_KEYS = array(
		'buyer_email',
		'holder_email',
		'email',
		'recipient',
	);

	private const PHONE_KEYS = array(
		'buyer_phone',
		'holder_phone',
		'phone',
		'wa',
		'whatsapp',
		'to_phone',
	);

	private const NAME_KEYS = array(
		'buyer_name',
		'holder_name',
		'full_name',
	);

	/** @var Eai_model */
	private $model;

	public function __construct(?Eai_model $model = null)
	{
		$this->model = ($model !== null) ? $model : new Eai_model();
	}

	/**
	 * Recursively redact secrets, QR tokens, auth headers, and partially mask PII.
	 */
	public static function sanitizePayload(array $data): array
	{
		$clean = array();
		foreach ($data as $key => $value)
		{
			$keyStr = is_string($key) ? $key : (string) $key;
			$keyLower = strtolower($keyStr);

			if (in_array($keyLower, self::REDACTED_KEYS, true)
				|| strpos($keyLower, 'secret') !== false
				|| strpos($keyLower, 'password') !== false
				|| strpos($keyLower, 'signature') !== false
				|| strpos($keyLower, 'authorization') !== false
			)
			{
				$clean[$key] = '[REDACTED]';
				continue;
			}

			if (is_array($value))
			{
				$clean[$key] = self::sanitizePayload($value);
				continue;
			}

			if (is_string($value))
			{
				if (in_array($keyLower, self::EMAIL_KEYS, true) && strpos($value, '@') !== false)
				{
					$clean[$key] = self::maskEmail($value);
					continue;
				}
				if (in_array($keyLower, self::PHONE_KEYS, true) && $value !== '')
				{
					$clean[$key] = self::maskPhone($value);
					continue;
				}
				if (in_array($keyLower, self::NAME_KEYS, true) && $value !== '')
				{
					$clean[$key] = self::maskName($value);
					continue;
				}

				$clean[$key] = self::sanitizeString($value);
				continue;
			}

			if (is_bool($value) || is_int($value) || is_float($value) || $value === null)
			{
				$clean[$key] = $value;
				continue;
			}

			$clean[$key] = self::sanitizeString((string) $value);
		}

		return $clean;
	}

	public static function maskName(string $name): string
	{
		$trimmed = trim($name);
		if ($trimmed === '')
		{
			return '';
		}
		$first = function_exists('mb_substr') ? mb_substr($trimmed, 0, 1, 'UTF-8') : substr($trimmed, 0, 1);
		return $first . '***';
	}

	public static function sanitizeString(string $value): string
	{
		// Strip any signed TS1 QR token appearing anywhere in free-form strings.
		$redacted = (string) preg_replace('/\bTS1\.[A-Za-z0-9_-]+\.[A-Fa-f0-9]+\b/', '[REDACTED_QR]', $value);
		// Mask ?k=... or &k=... access token query params.
		$redacted = (string) preg_replace('/([?&]k=)[^&#\s]+/i', '$1[REDACTED]', $redacted);
		// Mask Bearer tokens if embedded in free-form text.
		$redacted = (string) preg_replace('/\bBearer\s+[A-Za-z0-9._\-]+/i', 'Bearer [REDACTED]', $redacted);

		if (strlen($redacted) > 500)
		{
			$redacted = substr($redacted, 0, 497) . '...';
		}

		return $redacted;
	}

	public static function sanitizeEndpoint(string $endpoint): string
	{
		$clean = self::sanitizeString($endpoint);
		if (strlen($clean) > 255)
		{
			$clean = substr($clean, 0, 255);
		}
		return $clean;
	}

	private static function maskEmail(string $email): string
	{
		$trimmed = trim($email);
		$atPos = strrpos($trimmed, '@');
		if ($atPos === false)
		{
			return '***';
		}
		$local = substr($trimmed, 0, $atPos);
		$domain = substr($trimmed, $atPos + 1);
		$prefix = (strlen($local) >= 2) ? substr($local, 0, 1) : '*';
		return $prefix . '***@' . $domain;
	}

	private static function maskPhone(string $phone): string
	{
		$digits = (string) preg_replace('/[^0-9+]/', '', $phone);
		$len = strlen($digits);
		if ($len <= 4)
		{
			return str_repeat('*', max(3, $len));
		}
		$prefixLen = ($digits[0] === '+') ? 4 : 3;
		if ($len <= $prefixLen + 2)
		{
			return substr($digits, 0, 2) . str_repeat('*', $len - 2);
		}
		return substr($digits, 0, $prefixLen) . str_repeat('*', $len - $prefixLen - 2) . substr($digits, -2);
	}

	/**
	 * Append a sanitized integration hop to eai_wire_logs and return its ID.
	 */
	public function recordHop(array $hopData): int
	{
		$correlationId = trim((string) ($hopData['correlation_id'] ?? ''));
		if ($correlationId === '')
		{
			$correlationId = 'corr-' . bin2hex(random_bytes(6));
		}
		$correlationId = substr($correlationId, 0, 64);

		$sourceService = strtoupper(trim((string) ($hopData['source_service'] ?? 'CORE')));
		if ( ! in_array($sourceService, self::ALLOWED_SOURCES, true))
		{
			$sourceService = 'CORE';
		}

		$targetService = strtoupper(trim((string) ($hopData['target_service'] ?? 'UNKNOWN')));
		if ($targetService === '')
		{
			$targetService = 'UNKNOWN';
		}
		$targetService = substr($targetService, 0, 32);

		$protocol = strtoupper(trim((string) ($hopData['protocol'] ?? 'REST')));
		if ( ! in_array($protocol, self::ALLOWED_PROTOCOLS, true))
		{
			$protocol = 'REST';
		}

		$httpMethod = strtoupper(trim((string) ($hopData['http_method'] ?? 'POST')));
		if ($httpMethod === '')
		{
			$httpMethod = 'POST';
		}
		$httpMethod = substr($httpMethod, 0, 10);

		$endpoint = self::sanitizeEndpoint((string) ($hopData['endpoint'] ?? '/'));
		$httpStatus = max(0, min(65535, (int) ($hopData['http_status'] ?? 0)));

		$hmacStatus = strtoupper(trim((string) ($hopData['hmac_status'] ?? 'NA')));
		if ( ! in_array($hmacStatus, self::ALLOWED_HMAC, true))
		{
			$hmacStatus = 'NA';
		}

		$idempotencyStatus = strtoupper(trim((string) ($hopData['idempotency_status'] ?? 'NA')));
		if ( ! in_array($idempotencyStatus, self::ALLOWED_IDEMPOTENCY, true))
		{
			$idempotencyStatus = 'NA';
		}

		$latencyMs = max(0, (int) ($hopData['latency_ms'] ?? 0));

		$summary = array();
		if (isset($hopData['payload_summary']) && is_array($hopData['payload_summary']))
		{
			$summary = self::sanitizePayload($hopData['payload_summary']);
		}
		elseif (isset($hopData['payload_summary_json']))
		{
			$raw = $hopData['payload_summary_json'];
			if (is_array($raw))
			{
				$summary = self::sanitizePayload($raw);
			}
			elseif (is_string($raw) && $raw !== '')
			{
				$decoded = json_decode($raw, true);
				$summary = is_array($decoded)
					? self::sanitizePayload($decoded)
					: array('summary' => self::sanitizeString($raw));
			}
		}

		$encoded = json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if ($encoded === false)
		{
			$encoded = '{}';
		}

		return $this->model->insertWireLog(array(
			'correlation_id' => $correlationId,
			'source_service' => $sourceService,
			'target_service' => $targetService,
			'protocol' => $protocol,
			'http_method' => $httpMethod,
			'endpoint' => $endpoint,
			'http_status' => $httpStatus,
			'hmac_status' => $hmacStatus,
			'idempotency_status' => $idempotencyStatus,
			'latency_ms' => $latencyMs,
			'payload_summary_json' => $encoded,
		));
	}

	public function getRecentStream(int $afterId = 0, int $limit = 40): array
	{
		return $this->decodeRows($this->model->getRecentLogs($afterId, $limit));
	}

	public function getOrderTrace(string $correlationId): array
	{
		return $this->decodeRows($this->model->getLogsByCorrelationId($correlationId));
	}

	private function decodeRows(array $rows): array
	{
		foreach ($rows as &$row)
		{
			$decoded = json_decode((string) ($row['payload_summary_json'] ?? '{}'), true);
			$row['payload_summary'] = is_array($decoded) ? $decoded : array();
		}
		unset($row);

		return $rows;
	}
}
