<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

if ( ! function_exists('tiketsync_local_overrides'))
{
	/**
	 * Load optional gitignored local overrides (application/config/tiketsync.local.php).
	 */
	function tiketsync_local_overrides(): array
	{
		static $overrides = null;
		if ($overrides !== null)
		{
			return $overrides;
		}

		$localFile = __DIR__ . '/tiketsync.local.php';
		if (is_file($localFile))
		{
			$loaded = include $localFile;
			$overrides = is_array($loaded) ? $loaded : array();
		}
		else
		{
			$overrides = array();
		}

		return $overrides;
	}
}

if ( ! function_exists('tiketsync_defaults'))
{
	/**
	 * Central simulation defaults so the BOC ZIP runs cleanly without manual .env edits.
	 * Override every secret on the Expo VPS via environment variables.
	 */
	function tiketsync_defaults(): array
	{
		return array(
			'DB_HOST' => '127.0.0.1',
			'DB_PORT' => '3306',
			'DB_USER' => 'root',
			'DB_PASSWORD' => '',
			'DB_NAME' => 'tiketsync',
			'APP_QR_SECRET' => 'dev-boc-qr-secret-change-in-vps-9f8e7d6c5b4a3210',
			'INTERNAL_EAI_SECRET' => 'dev-boc-internal-eai-secret-change-in-vps-1a2b3c4d',
			'SYNCPAY_WEBHOOK_SECRET' => 'dev-boc-syncpay-webhook-secret-change-in-vps-5e6f7a8b',
			'ORDER_ACCESS_SECRET' => 'dev-boc-order-access-secret-change-in-vps-2c3d4e5f',
			'INTERNAL_BASE_URL' => '',
			'INTERNAL_TRANSPORT' => 'auto',
			'HOLD_TTL_MINUTES' => '10',
			'SYNCPAY_AUTO_SETTLE_SECONDS' => '5',
			'SMTP_HOST' => '',
			'SMTP_PORT' => '587',
			'SMTP_USER' => '',
			'SMTP_PASS' => '',
			'SMTP_CRYPTO' => 'tls',
			'SMTP_FROM_EMAIL' => 'tiket@tiketsync.local',
			'SMTP_FROM_NAME' => 'TiketSync',
			'WA_WEBHOOK_URL' => '',
			'WA_WEBHOOK_BEARER_TOKEN' => '',
		);
	}
}

if ( ! function_exists('tiketsync_config'))
{
	/**
	 * Precedence: getenv($key) -> $_ENV[$key] -> non-HTTP_* $_SERVER[$key]
	 *             -> tiketsync.local.php -> tiketsync_defaults() -> caller $default.
	 *
	 * @param string $key
	 * @param mixed  $default
	 * @return mixed
	 */
	function tiketsync_config(string $key, $default = null)
	{
		$env = getenv($key);
		if ($env !== false)
		{
			return $env;
		}

		if (array_key_exists($key, $_ENV))
		{
			return $_ENV[$key];
		}

		if (strncasecmp($key, 'HTTP_', 5) !== 0 && array_key_exists($key, $_SERVER))
		{
			return $_SERVER[$key];
		}

		$local = tiketsync_local_overrides();
		if (array_key_exists($key, $local))
		{
			return $local[$key];
		}

		$defaults = tiketsync_defaults();
		if (array_key_exists($key, $defaults))
		{
			return $defaults[$key];
		}

		return $default;
	}
}

if ( ! function_exists('is_https_request'))
{
	/**
	 * Proxy-aware HTTPS detection for Cloudflare Tunnel (cloudflared) and Nginx reverse proxy.
	 */
	function is_https_request(array $server): bool
	{
		if ( ! empty($server['HTTPS']) && strtolower((string) $server['HTTPS']) !== 'off')
		{
			return true;
		}

		if (isset($server['SERVER_PORT']) && (int) $server['SERVER_PORT'] === 443)
		{
			return true;
		}

		if ( ! empty($server['HTTP_X_FORWARDED_PROTO']))
		{
			$parts = explode(',', (string) $server['HTTP_X_FORWARDED_PROTO']);
			if (strtolower(trim($parts[0])) === 'https')
			{
				return true;
			}
		}

		if ( ! empty($server['HTTP_X_FORWARDED_SSL']) && strtolower((string) $server['HTTP_X_FORWARDED_SSL']) === 'on')
		{
			return true;
		}

		if ( ! empty($server['HTTP_FRONT_END_HTTPS']) && strtolower((string) $server['HTTP_FRONT_END_HTTPS']) !== 'off')
		{
			return true;
		}

		if ( ! empty($server['HTTP_CF_VISITOR']))
		{
			$visitor = json_decode((string) $server['HTTP_CF_VISITOR'], true);
			if (is_array($visitor) && isset($visitor['scheme']) && strtolower((string) $visitor['scheme']) === 'https')
			{
				return true;
			}
		}

		return false;
	}
}

if ( ! function_exists('detect_base_url'))
{
	/**
	 * Dynamically resolves base_url for VPS HTTPS tunnels and Apache localhost subfolders.
	 */
	function detect_base_url(array $server): string
	{
		$scheme = is_https_request($server) ? 'https' : 'http';

		$rawHost = '';
		if ( ! empty($server['HTTP_HOST']))
		{
			$rawHost = trim((string) $server['HTTP_HOST']);
		}
		elseif ( ! empty($server['SERVER_NAME']))
		{
			$rawHost = trim((string) $server['SERVER_NAME']);
		}
		$host = preg_match('/^[a-zA-Z0-9.\-:\[\]]+$/', $rawHost) ? $rawHost : 'localhost';

		$scriptName = isset($server['SCRIPT_NAME']) ? (string) $server['SCRIPT_NAME'] : '/index.php';
		$scriptDir = str_replace('\\', '/', dirname($scriptName));
		$scriptDir = rtrim($scriptDir, '/');
		$path = ($scriptDir === '' || $scriptDir === '.') ? '/' : $scriptDir . '/';

		return $scheme . '://' . $host . $path;
	}
}

if (defined('BASEPATH'))
{
	$config['tiketsync'] = array();
	foreach (array_keys(tiketsync_defaults()) as $_ts_key)
	{
		$config['tiketsync'][$_ts_key] = tiketsync_config($_ts_key);
	}
	unset($_ts_key);
}
