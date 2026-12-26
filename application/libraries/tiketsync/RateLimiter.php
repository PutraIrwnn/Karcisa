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

		// Probabilistic GC: remove stale buckets (>10 min old) on ~1% of hits to bound inodes
		if (mt_rand(1, 100) === 1)
		{
			$this->gc(600);
		}

		return array(
			'allowed' => $allowed,
			'remaining' => $remaining,
			'retry_after' => $retryAfter,
		);
	}

	/**
	 * Reset a bucket safely using locked ftruncate (avoids unlink-under-flock inode race).
	 */
	public function clear(string $bucket, string $clientKey): void
	{
		$file = $this->storageDir . DIRECTORY_SEPARATOR . sha1($bucket . '|' . $clientKey) . '.json';
		if ( ! is_file($file))
		{
			return;
		}
		$fp = @fopen($file, 'c+');
		if ($fp === false)
		{
			return;
		}
		if (@flock($fp, LOCK_EX))
		{
			ftruncate($fp, 0);
			rewind($fp);
			fwrite($fp, '[]');
			fflush($fp);
			@flock($fp, LOCK_UN);
		}
		@fclose($fp);
	}

	/**
	 * Delete expired bucket files older than $maxAgeSeconds.
	 */
	private function gc(int $maxAgeSeconds): void
	{
		$cutoff = time() - max(60, $maxAgeSeconds);
		$entries = @glob($this->storageDir . DIRECTORY_SEPARATOR . '*.json');
		if ( ! is_array($entries))
		{
			return;
		}
		foreach ($entries as $path)
		{
			$mtime = @filemtime($path);
			if ($mtime !== false && $mtime < $cutoff)
			{
				@unlink($path);
			}
		}
	}

	/**
	 * Resolve client IP safely. Only trusts CF-Connecting-IP / X-Real-IP when TRUST_CF_HEADERS=1
	 * and REMOTE_ADDR is a local proxy (127.0.0.1 / ::1), validated as a real IP address.
	 */
	public static function clientIp(array $server): string
	{
		$remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
		$trustProxy = function_exists('tiketsync_config') && (string) tiketsync_config('TRUST_CF_HEADERS', '0') === '1';
		$isLocalProxy = in_array($remote, array('127.0.0.1', '::1'), true);
		if ($trustProxy && $isLocalProxy)
		{
			foreach (array('HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP') as $hdr)
			{
				$candidate = trim((string) ($server[$hdr] ?? ''));
				if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP) !== false)
				{
					return $candidate;
				}
			}
		}
		return $remote !== '' ? $remote : 'unknown';
	}
}
