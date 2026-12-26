<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

/**
 * Lightweight file-backed fixed-window IP rate limiter.
 * Requires zero Redis or extra database tables; safe for Windows FlyEnv & Linux VPS php-fpm.
 */
class RateLimiter
{
	/** @var string */
	private $storageDir;

	public function __construct(?string $storageDir = null)
	{
		if ($storageDir !== null && $storageDir !== '')
		{
			$this->storageDir = rtrim($storageDir, '/\\');
		}
		else
		{
			$base = defined('APPPATH') ? (APPPATH . 'cache/ratelimit') : (sys_get_temp_dir() . '/tiketsync_rl');
			$this->storageDir = rtrim($base, '/\\');
		}

		if ( ! is_dir($this->storageDir))
		{
			@mkdir($this->storageDir, 0775, true);
		}
	}

	/**
	 * Record an attempt against ($bucket, $clientKey) and return whether it is allowed.
	 *
	 * @return array{allowed:bool,remaining:int,retry_after:int}
	 */
	public function hit(string $bucket, string $clientKey, int $maxAttempts, int $windowSeconds): array
	{
		$safeMax = max(1, $maxAttempts);
		$safeWin = max(1, $windowSeconds);
		$now = time();
		$file = $this->storageDir . DIRECTORY_SEPARATOR . sha1($bucket . '|' . $clientKey) . '.json';

		$fp = @fopen($file, 'c+');
		if ($fp === false)
		{
			// Fail open if cache dir is unwritable so legitimate users are never locked out.
			return array('allowed' => true, 'remaining' => $safeMax, 'retry_after' => 0);
		}

		$allowed = true;
		$remaining = $safeMax;
		$retryAfter = 0;

		if (@flock($fp, LOCK_EX))
		{
			rewind($fp);
			$raw = stream_get_contents($fp);
			$data = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
			$timestamps = array();
			if (is_array($data))
			{
				$cutoff = $now - $safeWin;
				foreach ($data as $ts)
				{
					$t = (int) $ts;
					if ($t > $cutoff)
					{
						$timestamps[] = $t;
					}
				}
			}

			if (count($timestamps) >= $safeMax)
			{
				$allowed = false;
				$remaining = 0;
				$oldest = min($timestamps);
				$retryAfter = max(1, ($oldest + $safeWin) - $now);
			}
			else
			{
				$timestamps[] = $now;
				$remaining = max(0, $safeMax - count($timestamps));
				ftruncate($fp, 0);
				rewind($fp);
				fwrite($fp, json_encode($timestamps));
				fflush($fp);
			}

			@flock($fp, LOCK_UN);
		}
		@fclose($fp);

		return array(
			'allowed' => $allowed,
			'remaining' => $remaining,
			'retry_after' => $retryAfter,
		);
	}

	/**
	 * Reset a bucket (e.g. after successful login).
	 */
	public function clear(string $bucket, string $clientKey): void
	{
		$file = $this->storageDir . DIRECTORY_SEPARATOR . sha1($bucket . '|' . $clientKey) . '.json';
		if (is_file($file))
		{
			@unlink($file);
		}
	}

	/**
	 * Resolve client IP safely (supports Cloudflare Tunnel CF-Connecting-IP when behind proxy).
	 */
	public static function clientIp(array $server): string
	{
		$remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
		$isLocalProxy = in_array($remote, array('127.0.0.1', '::1'), true);
		if ($isLocalProxy)
		{
			if ( ! empty($server['HTTP_CF_CONNECTING_IP']))
			{
				return trim((string) $server['HTTP_CF_CONNECTING_IP']);
			}
			if ( ! empty($server['HTTP_X_REAL_IP']))
			{
				return trim((string) $server['HTTP_X_REAL_IP']);
			}
		}
		return $remote !== '' ? $remote : 'unknown';
	}
}
