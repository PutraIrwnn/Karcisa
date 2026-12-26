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
			'APP_BASE_URL' => '',
			'INTERNAL_TRANSPORT' => 'auto',
			'ALLOW_DEV_SECRETS' => '0',
			'TRUST_CF_HEADERS' => '0',
			'HOLD_TTL_MINUTES' => '10',
			'SYNCPAY_AUTO_SETTLE_SECONDS' => '5',
			'SYNCPAY_ALLOW_DIRECT_CONFIRM' => '0',
			'CHECKOUT_RATE_LIMIT_PER_MIN' => '20',
			'PLATFORM_FEE_PERCENT' => '5',
			'TAX_PERCENT' => '10',
			'PAYMENT_FLAT_FEE_IDR' => '0',
			'SMTP_HOST' => '',
			'SMTP_PORT' => '587',
			'SMTP_USER' => '',
			'SMTP_PASS' => '',
			'SMTP_CRYPTO' => 'tls',
			'SMTP_FROM_EMAIL' => 'tiket@karcisa.local',
			'SMTP_FROM_NAME' => 'Karcisa',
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

if ( ! function_exists('tiketsync_calculate_settlement'))
{
	/**
	 * Compute gross revenue, admin/gateway fee deduction, tax deduction, and net organizer payout.
	 *
	 * @return array{gross_idr:int,fee_percent:float,tax_percent:float,flat_fee_idr:int,fee_idr:int,tax_idr:int,total_deduction_idr:int,net_idr:int}
	 */
	function tiketsync_calculate_settlement(
		int $grossIdr,
		int $paidOrdersCount,
		float $feePercent,
		float $taxPercent,
		int $flatFeeIdr = 0
	): array
	{
		$safeGross = max(0, $grossIdr);
		$safeOrders = max(0, $paidOrdersCount);
		$safeFeePct = max(0.0, min(50.0, $feePercent));
		$safeTaxPct = max(0.0, min(50.0, $taxPercent));
		$safeFlat = max(0, $flatFeeIdr);

		$pctFee = (int) round($safeGross * ($safeFeePct / 100.0));
		$flatTotal = ($safeGross > 0 && $safeOrders > 0) ? ($safeOrders * $safeFlat) : 0;
		$feeIdr = $pctFee + $flatTotal;
		$taxIdr = (int) round($safeGross * ($safeTaxPct / 100.0));
		$totalDeduction = $feeIdr + $taxIdr;
		$netIdr = max(0, $safeGross - $totalDeduction);

		return array(
			'gross_idr' => $safeGross,
			'fee_percent' => $safeFeePct,
			'tax_percent' => $safeTaxPct,
			'flat_fee_idr' => $safeFlat,
			'fee_idr' => $feeIdr,
			'tax_idr' => $taxIdr,
			'total_deduction_idr' => $totalDeduction,
			'net_idr' => $netIdr,
		);
	}
}

if ( ! function_exists('tiketsync_using_default_secrets'))
{
	/**
	 * Returns list of secret config keys still holding public repository dev-boc-* defaults.
	 *
	 * @return array<int,string>
	 */
	function tiketsync_using_default_secrets(): array
	{
		$keys = array('APP_QR_SECRET', 'INTERNAL_EAI_SECRET', 'SYNCPAY_WEBHOOK_SECRET', 'ORDER_ACCESS_SECRET');
		$bad = array();
		foreach ($keys as $key)
		{
			$val = (string) tiketsync_config($key, '');
			if ($val === '' || strpos($val, 'dev-boc-') === 0)
			{
				$bad[] = $key;
			}
		}
		return $bad;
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
		if (function_exists('tiketsync_config'))
		{
			$configured = trim((string) tiketsync_config('APP_BASE_URL', ''));
			if ($configured !== '' && preg_match('#^https?://[a-zA-Z0-9.\-:\[\]]+(/.*)?$#', $configured) === 1)
			{
				return rtrim($configured, '/') . '/';
			}
		}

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
