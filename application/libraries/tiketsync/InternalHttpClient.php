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

if ( ! class_exists('HmacSigner', false))
{
	require_once __DIR__ . '/HmacSigner.php';
}

if ( ! class_exists('EaiTelemetryModule', false))
{
	require_once __DIR__ . '/EaiTelemetryModule.php';
}

if ( ! class_exists('LocalSignedHttpKernel', false))
{
	require_once __DIR__ . '/LocalSignedHttpKernel.php';
}

/**
 * Dual-transport signed inter-service HTTP client.
 * Uses real TCP curl on Linux VPS and multi-port servers, and automatically switches to
 * LocalSignedHttpKernel on single-worker Windows php-cgi.exe / php -S self-calls.
 */
class InternalHttpClient
{
	/** @var EaiTelemetryModule|null */
	private $telemetry = null;

	/** @var LocalSignedHttpKernel|null */
	private $localKernel = null;

	/** @var array */
	private $config = array();

	/** @var string */
	private $baseUrl = '';

	/** @var string */
	private $transport = 'auto';

	/** @var string */
	private $secret = '';

	/** @var int */
	private $connectTimeout = 1;

	/** @var int */
	private $timeout = 3;

	/** @var bool */
	private $logTelemetry = true;

	public function __construct(
		?EaiTelemetryModule $telemetry = null,
		?LocalSignedHttpKernel $localKernel = null,
		array $config = array()
	)
	{
		$this->telemetry = $telemetry;
		$this->localKernel = $localKernel;
		$this->config = $config;

		$this->baseUrl = isset($config['base_url'])
			? (string) $config['base_url']
			: (string) (function_exists('tiketsync_config') ? tiketsync_config('INTERNAL_BASE_URL') : '');

		$this->transport = isset($config['transport'])
			? (string) $config['transport']
			: (string) (function_exists('tiketsync_config') ? tiketsync_config('INTERNAL_TRANSPORT') : 'auto');

		$this->secret = isset($config['secret'])
			? (string) $config['secret']
			: (string) (function_exists('tiketsync_config') ? tiketsync_config('INTERNAL_EAI_SECRET') : '');

		$this->connectTimeout = isset($config['connect_timeout']) ? max(1, (int) $config['connect_timeout']) : 1;
		$this->timeout = isset($config['timeout']) ? max(1, (int) $config['timeout']) : 3;
		$this->logTelemetry = array_key_exists('log_telemetry', $config) ? (bool) $config['log_telemetry'] : true;
	}

	public function getLocalKernel(): LocalSignedHttpKernel
	{
		if ($this->localKernel === null)
		{
			$this->localKernel = new LocalSignedHttpKernel($this->telemetry);
			$routerFile = __DIR__ . '/LocalServiceRouter.php';
			if (is_file($routerFile))
			{
				require_once $routerFile;
				LocalServiceRouter::attachFallback($this->localKernel, $this->telemetry);
			}
		}
		return $this->localKernel;
	}

	/**
	 * Decide whether to use LocalSignedHttpKernel to avoid Windows single-worker loopback deadlock.
	 */
	public static function shouldUseLocalKernel(string $targetBaseUrl, array $server, string $transportMode = 'auto'): bool
	{
		$mode = strtolower(trim($transportMode));
		if ($mode === 'local')
		{
			return true;
		}
		if ($mode === 'curl')
		{
			return false;
		}

		// Always use real TCP curl on Linux / non-Windows runtimes (e.g. VPS php8.3-fpm).
		if (PHP_OS_FAMILY !== 'Windows')
		{
			return false;
		}

		$trimmedTarget = trim($targetBaseUrl);
		if ($trimmedTarget === '')
		{
			return true;
		}

		$defaultHttps = function_exists('is_https_request') ? is_https_request($server) : false;
		$targetHostPort = self::normalizeHostPort($trimmedTarget, false);

		$serverHost = '';
		if ( ! empty($server['HTTP_HOST']))
		{
			$serverHost = (string) $server['HTTP_HOST'];
		}
		elseif ( ! empty($server['SERVER_NAME']))
		{
			$serverHost = (string) $server['SERVER_NAME'];
			if (isset($server['SERVER_PORT']) && (int) $server['SERVER_PORT'] > 0)
			{
				$serverHost .= ':' . (int) $server['SERVER_PORT'];
			}
		}

		$serverHostPort = self::normalizeHostPort($serverHost, $defaultHttps);
		if ($serverHostPort === '' || $targetHostPort === '')
		{
			return false;
		}

		return $targetHostPort === $serverHostPort;
	}

	public static function normalizeHostPort(string $hostOrUrl, bool $defaultHttps = false): string
	{
		$raw = trim($hostOrUrl);
		if ($raw === '')
		{
			return '';
		}

		$hasScheme = (preg_match('#^https?://#i', $raw) === 1);
		$probe = $hasScheme ? $raw : (($defaultHttps ? 'https://' : 'http://') . $raw);
		$parts = parse_url($probe);
		if ( ! is_array($parts) || empty($parts['host']))
		{
			return '';
		}

		$scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : ($defaultHttps ? 'https' : 'http');
		$host = strtolower((string) $parts['host']);
		$port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);

		return $host . ':' . $port;
	}

	/**
	 * Send a signed inter-service request and log the hop to eai_wire_logs.
	 *
	 * @return array{status:int,body:string,json:?array,latency_ms:int,error:?string,transport:string}
	 */
	public function request(
		string $sourceService,
		string $targetService,
		string $method,
		string $pathAndQuery,
		array $body = array(),
		array $opts = array()
	): array
	{
		$start = microtime(true);
		$methodUpper = strtoupper(trim($method));
		$normalizedPath = HmacSigner::normalizePathAndQuery($pathAndQuery);

		if (array_key_exists('raw_body', $opts))
		{
			$rawBody = (string) $opts['raw_body'];
		}
		elseif (in_array($methodUpper, array('GET', 'HEAD', 'DELETE'), true) && count($body) === 0)
		{
			$rawBody = '';
		}
		else
		{
			$encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			$rawBody = ($encoded === false) ? '{}' : $encoded;
		}

		$correlationId = trim((string) ($opts['correlation_id'] ?? ''));
		if ($correlationId === '')
		{
			$correlationId = 'corr-' . bin2hex(random_bytes(6));
		}

		$secret = isset($opts['secret']) ? (string) $opts['secret'] : $this->secret;
		$timestamp = isset($opts['timestamp']) ? (int) $opts['timestamp'] : time();
		$signed = HmacSigner::signRequest($methodUpper, $normalizedPath, $rawBody, $secret, $timestamp);
		$signature = isset($opts['signature']) ? (string) $opts['signature'] : $signed['signature'];

		$server = (isset($opts['server']) && is_array($opts['server']))
			? $opts['server']
			: ((isset($this->config['server']) && is_array($this->config['server'])) ? $this->config['server'] : $_SERVER);

		$headers = array(
			'Accept' => 'application/json',
			'X-Correlation-ID' => $correlationId,
			'X-Source-Service' => strtoupper(trim($sourceService)),
			'X-Service-Timestamp' => (string) $signed['timestamp'],
			'X-Service-Signature' => $signature,
		);

		if ($rawBody !== '' || ! in_array($methodUpper, array('GET', 'HEAD'), true))
		{
			$headers['Content-Type'] = 'application/json';
		}

		$idempotencyKey = trim((string) ($opts['idempotency_key'] ?? ''));
		if ($idempotencyKey !== '')
		{
			$headers['X-Idempotency-Key'] = $idempotencyKey;
		}

		if (isset($opts['headers']) && is_array($opts['headers']))
		{
			foreach ($opts['headers'] as $hk => $hv)
			{
				$headers[(string) $hk] = (string) $hv;
			}
		}

		$transportMode = isset($opts['transport']) ? (string) $opts['transport'] : $this->transport;
		$explicitBaseUrl = isset($opts['base_url']) ? (string) $opts['base_url'] : null;
		$targetBaseUrl = $this->resolveEffectiveBaseUrl($targetService, $explicitBaseUrl, $server);
		$useLocal = self::shouldUseLocalKernel($targetBaseUrl, $server, $transportMode);

		if ($useLocal)
		{
			$transport = 'local_kernel';
			$resp = $this->getLocalKernel()->dispatch($methodUpper, $normalizedPath, $headers, $rawBody);
			$status = (int) $resp['status'];
			$respBody = (string) $resp['body'];
			$respJson = isset($resp['json']) && is_array($resp['json']) ? $resp['json'] : null;
			$error = $resp['error'];
			$latencyMs = isset($resp['latency_ms']) ? (int) $resp['latency_ms'] : (int) round((microtime(true) - $start) * 1000);
			$respHeaders = isset($resp['headers']) && is_array($resp['headers']) ? $resp['headers'] : array();
			$hmacStatus = (string) ($resp['hmac_status'] ?? 'NA');
			$idempStatus = (string) ($resp['idempotency_status'] ?? 'NA');
			$alreadyLogged = ! empty($resp['logged']);
		}
		else
		{
			$transport = 'curl';
			$forwardedHeaders = $this->applyForwardingHeaders($headers, $server, $opts, $explicitBaseUrl, $targetBaseUrl);
			$resp = $this->executeCurl($methodUpper, rtrim($targetBaseUrl, '/') . $normalizedPath, $forwardedHeaders, $rawBody, $opts);
			$status = (int) $resp['status'];
			$respBody = (string) $resp['body'];
			$respJson = $resp['json'];
			$error = $resp['error'];
			$latencyMs = (int) round((microtime(true) - $start) * 1000);
			$respHeaders = $resp['headers'];
			$hmacStatus = self::inferHmacStatus($status, $respJson, $respHeaders);
			$idempStatus = $this->inferIdempotencyStatus($status, $respJson, $respHeaders, $idempotencyKey);
			$telemetryLogged = trim((string) (HmacSigner::getHeader($respHeaders, 'X-Telemetry-Logged') ?? ''));
			$alreadyLogged = ($telemetryLogged === '1');
		}

		if ($idempStatus === 'NA')
		{
			$idempStatus = $this->inferIdempotencyStatus($status, $respJson, $respHeaders, $idempotencyKey);
		}

		$shouldLog = array_key_exists('log_telemetry', $opts) ? (bool) $opts['log_telemetry'] : $this->logTelemetry;
		if ($this->telemetry !== null && $shouldLog && ! $alreadyLogged)
		{
			$protocol = isset($opts['protocol'])
				? strtoupper((string) $opts['protocol'])
				: ((strpos($normalizedPath, '/api/webhooks/') === 0) ? 'WEBHOOK' : 'REST');

			$summary = array(
				'transport' => $transport,
			);
			if ($idempotencyKey !== '')
			{
				$summary['idempotency_key'] = $idempotencyKey;
			}
			if ($error !== null && $error !== '')
			{
				$summary['error'] = $error;
			}
			if (count($body) > 0)
			{
				$summary['request'] = $body;
			}
			if (is_array($respJson))
			{
				if (isset($respJson['status']))
				{
					$summary['response_status'] = $respJson['status'];
				}
				if (isset($respJson['error']))
				{
					$summary['response_error'] = $respJson['error'];
				}
			}

			$this->telemetry->recordHop(array(
				'correlation_id' => $correlationId,
				'source_service' => $sourceService,
				'target_service' => $targetService,
				'protocol' => $protocol,
				'http_method' => $methodUpper,
				'endpoint' => $normalizedPath,
				'http_status' => $status,
				'hmac_status' => $hmacStatus,
				'idempotency_status' => $idempStatus,
				'latency_ms' => $latencyMs,
				'payload_summary' => $summary,
			));
		}

		return array(
			'status' => $status,
			'body' => $respBody,
			'json' => $respJson,
			'latency_ms' => $latencyMs,
			'error' => $error,
			'transport' => $transport,
		);
	}

	/**
	 * Resolve effective base URL honoring SERVICE_BASE_URL_<TARGET>, INTERNAL_BASE_URL loopback
	 * rerouting (preserving subfolder mount prefixes), and explicit callback base URLs.
	 */
	public function resolveEffectiveBaseUrl(string $targetService, ?string $explicitBaseUrl = null, array $server = array()): string
	{
		$explicit = rtrim(trim((string) $explicitBaseUrl), '/');

		$serviceKey = strtoupper(trim($targetService));
		if ($serviceKey !== '' && function_exists('tiketsync_config'))
		{
			$serviceUrl = rtrim(trim((string) tiketsync_config('SERVICE_BASE_URL_' . $serviceKey, '')), '/');
			if ($serviceUrl !== '')
			{
				return $serviceUrl;
			}
		}

		$internalBase = rtrim(trim($this->baseUrl), '/');
		if ($internalBase !== '')
		{
			if ($explicit === '')
			{
				return $internalBase;
			}

			if ($this->shouldRerouteExplicitToInternal($explicit, $server))
			{
				$explicitParts = parse_url($explicit);
				$mountPath = (is_array($explicitParts) && isset($explicitParts['path']))
					? rtrim((string) $explicitParts['path'], '/')
					: '';
				if ($mountPath !== '' && $mountPath !== '/')
				{
					$basePath = rtrim((string) (parse_url($internalBase, PHP_URL_PATH) ?? ''), '/');
					if ($basePath !== $mountPath)
					{
						return $internalBase . $mountPath;
					}
				}
				return $internalBase;
			}

			return $explicit;
		}

		if ($explicit !== '')
		{
			return $explicit;
		}

		if ( ! empty($server['HTTP_HOST']) && function_exists('detect_base_url'))
		{
			return rtrim(detect_base_url($server), '/');
		}

		return '';
	}

	private function shouldRerouteExplicitToInternal(string $explicit, array $server): bool
	{
		$parts = parse_url($explicit);
		if ( ! is_array($parts) || empty($parts['host']))
		{
			return true;
		}

		if ( ! isset($parts['port']))
		{
			return true;
		}

		$serverHost = '';
		if ( ! empty($server['HTTP_HOST']))
		{
			$serverHost = (string) $server['HTTP_HOST'];
		}
		elseif ( ! empty($server['SERVER_NAME']))
		{
			$serverHost = (string) $server['SERVER_NAME'];
			if (isset($server['SERVER_PORT']) && (int) $server['SERVER_PORT'] > 0)
			{
				$serverHost .= ':' . (int) $server['SERVER_PORT'];
			}
		}

		if ($serverHost === '')
		{
			return true;
		}

		$defaultHttps = function_exists('is_https_request') ? is_https_request($server) : false;
		return self::normalizeHostPort($explicit, false) === self::normalizeHostPort($serverHost, $defaultHttps);
	}

	private function applyForwardingHeaders(
		array $headers,
		array $server,
		array $opts,
		?string $explicitBaseUrl = null,
		string $targetBaseUrl = ''
	): array
	{
		$explicit = rtrim(trim((string) $explicitBaseUrl), '/');
		$reroutedFromExplicit = ($explicit !== '' && $targetBaseUrl !== '' && rtrim($targetBaseUrl, '/') !== $explicit);
		$explicitParts = $reroutedFromExplicit ? parse_url($explicit) : false;

		$forwardedHost = isset($opts['forwarded_host'])
			? trim((string) $opts['forwarded_host'])
			: (isset($this->config['forwarded_host']) ? trim((string) $this->config['forwarded_host']) : '');

		$isHttps = function_exists('is_https_request') ? is_https_request($server) : false;

		if ($forwardedHost === '' && is_array($explicitParts) && ! empty($explicitParts['host']))
		{
			$forwardedHost = (string) $explicitParts['host'];
			if (isset($explicitParts['port']))
			{
				$forwardedHost .= ':' . (int) $explicitParts['port'];
			}
		}
		if ($forwardedHost === '' && $isHttps && ! empty($server['HTTP_HOST']))
		{
			$forwardedHost = trim((string) $server['HTTP_HOST']);
		}
		if ($forwardedHost !== '' && HmacSigner::getHeader($headers, 'Host') === null)
		{
			$headers['Host'] = $forwardedHost;
		}

		$forwardedProto = isset($opts['forwarded_proto'])
			? strtolower(trim((string) $opts['forwarded_proto']))
			: (isset($this->config['forwarded_proto']) ? strtolower(trim((string) $this->config['forwarded_proto'])) : '');

		if ($forwardedProto === '' && is_array($explicitParts) && isset($explicitParts['scheme']) && strtolower((string) $explicitParts['scheme']) === 'https')
		{
			$forwardedProto = 'https';
		}
		if ($forwardedProto === '' && $isHttps)
		{
			$forwardedProto = 'https';
		}
		if ($forwardedProto === 'https' && HmacSigner::getHeader($headers, 'X-Forwarded-Proto') === null)
		{
			$headers['X-Forwarded-Proto'] = 'https';
		}

		return $headers;
	}

	/**
	 * @return array{status:int,body:string,json:?array,headers:array,error:?string}
	 */
	private function executeCurl(string $method, string $url, array $headers, string $rawBody, array $opts): array
	{
		if ( ! function_exists('curl_init'))
		{
			return array(
				'status' => 0,
				'body' => '',
				'json' => null,
				'headers' => array(),
				'error' => 'curl_extension_missing',
			);
		}

		$connectTimeout = isset($opts['connect_timeout']) ? max(1, (int) $opts['connect_timeout']) : $this->connectTimeout;
		$timeout = isset($opts['timeout']) ? max(1, (int) $opts['timeout']) : $this->timeout;

		$headerLines = array();
		foreach ($headers as $k => $v)
		{
			$headerLines[] = $k . ': ' . $v;
		}

		$ch = curl_init($url);
		if ($ch === false)
		{
			return array(
				'status' => 0,
				'body' => '',
				'json' => null,
				'headers' => array(),
				'error' => 'curl_init_failed',
			);
		}

		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headerLines);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $connectTimeout);
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_HEADER, true);

		if ($rawBody !== '' || in_array($method, array('POST', 'PUT', 'PATCH'), true))
		{
			curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
		}

		$rawResponse = curl_exec($ch);
		if ($rawResponse === false)
		{
			$errNo = curl_errno($ch);
			$errMsg = curl_error($ch);
			curl_close($ch);
			return array(
				'status' => 0,
				'body' => '',
				'json' => null,
				'headers' => array(),
				'error' => 'curl_error_' . $errNo . ': ' . $errMsg,
			);
		}

		$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
		curl_close($ch);

		$rawHeaders = substr((string) $rawResponse, 0, $headerSize);
		$respBody = substr((string) $rawResponse, $headerSize);
		$respHeaders = $this->parseResponseHeaders($rawHeaders);
		$decoded = ($respBody !== '') ? json_decode($respBody, true) : null;

		return array(
			'status' => $status,
			'body' => $respBody,
			'json' => is_array($decoded) ? $decoded : null,
			'headers' => $respHeaders,
			'error' => null,
		);
	}

	private function parseResponseHeaders(string $rawHeaders): array
	{
		$parsed = array();
		$lines = preg_split("/\r\n|\n|\r/", $rawHeaders);
		if ( ! is_array($lines))
		{
			return $parsed;
		}
		foreach ($lines as $line)
		{
			$colonPos = strpos($line, ':');
			if ($colonPos === false)
			{
				continue;
			}
			$name = trim(substr($line, 0, $colonPos));
			$value = trim(substr($line, $colonPos + 1));
			if ($name !== '')
			{
				$parsed[$name] = $value;
			}
		}
		return $parsed;
	}

	public static function inferHmacStatus(int $status, ?array $respJson, array $respHeaders): string
	{
		$hdr = HmacSigner::getHeader($respHeaders, 'X-Hmac-Status');
		if ($hdr !== null)
		{
			$upper = strtoupper(trim($hdr));
			if (in_array($upper, array('VALID', 'INVALID', 'NA'), true))
			{
				return $upper;
			}
		}

		if ($status === 401)
		{
			if (is_array($respJson))
			{
				$err = strtolower((string) ($respJson['error'] ?? ''));
				foreach (array('secret', 'hmac', 'missing_', 'signature', 'timestamp', 'header') as $needle)
				{
					if (strpos($err, $needle) !== false)
					{
						return 'INVALID';
					}
				}
			}
			return 'NA';
		}

		if ($status === 403)
		{
			return 'NA';
		}

		if ($status >= 200 && $status < 300)
		{
			return 'VALID';
		}

		return 'NA';
	}

	private function inferIdempotencyStatus(int $status, ?array $respJson, array $respHeaders, string $idempotencyKey): string
	{
		$hdr = HmacSigner::getHeader($respHeaders, 'X-Idempotency-Status');
		if ($hdr !== null)
		{
			$upper = strtoupper(trim($hdr));
			if (in_array($upper, array('NEW', 'DUPLICATE', 'NA'), true))
			{
				return $upper;
			}
		}

		if (is_array($respJson) && isset($respJson['status']))
		{
			$respStatus = strtolower((string) $respJson['status']);
			if ($respStatus === 'duplicate_ignored' || $respStatus === 'duplicate')
			{
				return 'DUPLICATE';
			}
		}

		if ($idempotencyKey !== '' && $status >= 200 && $status < 300)
		{
			return 'NEW';
		}

		return 'NA';
	}
}
