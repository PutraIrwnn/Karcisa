<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

/**
 * Canonical request HMAC-SHA256 signing, verification, and stateless order access tokens.
 * Canonical format: timestamp + "\n" + UPPER(method) + "\n" + normalizedPathAndQuery + "\n" + sha256(rawBody)
 */
class HmacSigner
{
	public static function normalizePathAndQuery(string $pathAndQuery): string
	{
		$trimmed = trim($pathAndQuery);
		if ($trimmed === '')
		{
			return '/';
		}

		if (preg_match('#^https?://#i', $trimmed))
		{
			$parts = parse_url($trimmed);
			$path = isset($parts['path']) ? (string) $parts['path'] : '/';
			$query = isset($parts['query']) ? (string) $parts['query'] : '';
		}
		else
		{
			$hashPos = strpos($trimmed, '#');
			if ($hashPos !== false)
			{
				$trimmed = substr($trimmed, 0, $hashPos);
			}
			$qPos = strpos($trimmed, '?');
			if ($qPos !== false)
			{
				$path = substr($trimmed, 0, $qPos);
				$query = substr($trimmed, $qPos + 1);
			}
			else
			{
				$path = $trimmed;
				$query = '';
			}
		}

		$path = '/' . ltrim($path, '/');
		if ($query === '')
		{
			return $path;
		}

		return $path . '?' . $query;
	}

	public static function canonicalString(int $ts, string $method, string $pathAndQuery, string $rawBody): string
	{
		return $ts
			. "\n" . strtoupper(trim($method))
			. "\n" . self::normalizePathAndQuery($pathAndQuery)
			. "\n" . hash('sha256', $rawBody);
	}

	/**
	 * @return array{timestamp:int,signature:string}
	 */
	public static function signRequest(string $method, string $pathAndQuery, string $rawBody, string $secret, ?int $ts = null): array
	{
		$timestamp = ($ts !== null) ? $ts : time();
		$canonical = self::canonicalString($timestamp, $method, $pathAndQuery, $rawBody);
		$signature = hash_hmac('sha256', $canonical, $secret);

		return array(
			'timestamp' => $timestamp,
			'signature' => $signature,
		);
	}

	/**
	 * Verify canonical HMAC-SHA256 request signature with constant-time hash_equals() and replay window.
	 *
	 * @return array{ok:bool,reason:string}
	 */
	public static function verifyRequest(
		string $method,
		string $pathAndQuery,
		string $rawBody,
		array $headers,
		string $secret,
		int $maxSkewSec = 300,
		?int $now = null
	): array
	{
		if ($secret === '')
		{
			return array('ok' => false, 'reason' => 'missing_secret');
		}

		$tsHeader = self::getHeader($headers, 'X-Service-Timestamp');
		$sigHeader = self::getHeader($headers, 'X-Service-Signature');

		if ($tsHeader === null || $sigHeader === null || trim($tsHeader) === '' || trim($sigHeader) === '')
		{
			return array('ok' => false, 'reason' => 'missing_headers');
		}

		$tsTrimmed = trim($tsHeader);
		if (preg_match('/^\d+$/', $tsTrimmed) !== 1)
		{
			return array('ok' => false, 'reason' => 'invalid_timestamp');
		}

		$ts = (int) $tsTrimmed;
		$current = ($now !== null) ? $now : time();
		if (abs($current - $ts) > $maxSkewSec)
		{
			return array('ok' => false, 'reason' => 'timestamp_expired');
		}

		$expected = hash_hmac('sha256', self::canonicalString($ts, $method, $pathAndQuery, $rawBody), $secret);
		$provided = trim($sigHeader);

		if ( ! hash_equals($expected, $provided))
		{
			return array('ok' => false, 'reason' => 'invalid_signature');
		}

		return array('ok' => true, 'reason' => 'ok');
	}

	/**
	 * Case-insensitive header lookup supporting both HTTP headers and PHP $_SERVER HTTP_* keys.
	 */
	public static function getHeader(array $headers, string $name): ?string
	{
		$targetLower = strtolower($name);
		$serverKey = 'http_' . str_replace('-', '_', $targetLower);

		foreach ($headers as $key => $value)
		{
			$kLower = strtolower((string) $key);
			if ($kLower === $targetLower || $kLower === $serverKey)
			{
				return is_array($value) ? (string) reset($value) : (string) $value;
			}
		}

		return null;
	}

	/**
	 * Stateless order access token for cross-device ?k= links (never stored raw in DB).
	 */
	public static function deriveOrderAccessToken(string $orderCode, string $accessSalt, string $secret): string
	{
		return hash_hmac('sha256', 'order_access:' . $orderCode . ':' . $accessSalt, $secret);
	}

	public static function verifyOrderAccessToken(string $orderCode, string $accessSalt, string $provided, string $secret): bool
	{
		if ($orderCode === '' || $accessSalt === '' || $provided === '' || $secret === '')
		{
			return false;
		}

		$expected = self::deriveOrderAccessToken($orderCode, $accessSalt, $secret);
		return hash_equals($expected, $provided);
	}
}
