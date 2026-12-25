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

/**
 * Signed-envelope in-process HTTP dispatcher for single-worker Windows php-cgi.exe / php -S.
 * Enforces the same canonical HMAC-SHA256 verification and telemetry logging as TCP curl.
 */
class LocalSignedHttpKernel
{
	/** @var array<int,array{method:string,pattern:string,regex:string,handler:callable,options:array}> */
	private $routes = array();

	/** @var callable|null */
	private $fallbackResolver = null;

	/** @var EaiTelemetryModule|null */
	private $telemetry = null;

	/** @var string */
	private $internalSecret = '';

	/** @var string */
	private $webhookSecret = '';

	/** @var int */
	private $maxSkewSec = 300;

	public function __construct(?EaiTelemetryModule $telemetry = null, array $config = array())
	{
		$this->telemetry = $telemetry;
		$this->internalSecret = isset($config['secret'])
			? (string) $config['secret']
			: (string) (function_exists('tiketsync_config') ? tiketsync_config('INTERNAL_EAI_SECRET', '') : '');
		$this->webhookSecret = isset($config['webhook_secret'])
			? (string) $config['webhook_secret']
			: (string) (function_exists('tiketsync_config') ? tiketsync_config('SYNCPAY_WEBHOOK_SECRET', '') : '');
		$this->maxSkewSec = isset($config['max_skew_sec']) ? max(1, (int) $config['max_skew_sec']) : 300;
	}

	/**
	 * Register a route handler matching exact path, {param} placeholders, or a #...# regex.
	 */
	public function registerRoute(string $method, string $pattern, callable $handler, array $options = array()): void
	{
		$methodUpper = strtoupper(trim($method));
		$regex = $this->compilePattern($pattern);

		$this->routes[] = array(
			'method' => $methodUpper,
			'pattern' => $pattern,
			'regex' => $regex,
			'handler' => $handler,
			'options' => $options,
		);
	}

	public function clearRoutes(): void
	{
		$this->routes = array();
	}

	/**
	 * Optional lazy route loader invoked once when no registered route matches.
	 */
	public function setFallbackResolver(?callable $resolver): void
	{
		$this->fallbackResolver = $resolver;
	}

	/**
	 * Dispatch a signed HTTP request envelope through matching route handlers.
	 *
	 * @return array{status:int,body:string,json:?array,headers:array,hmac_status:string,idempotency_status:string,latency_ms:int,error:?string,logged:bool}
	 */
	public function dispatch(string $method, string $pathAndQuery, array $headers, string $rawBody): array
	{
		$start = microtime(true);
		$methodUpper = strtoupper(trim($method));
		$normalizedPathAndQuery = HmacSigner::normalizePathAndQuery($pathAndQuery);

		$qPos = strpos($normalizedPathAndQuery, '?');
		$pathOnly = ($qPos !== false) ? substr($normalizedPathAndQuery, 0, $qPos) : $normalizedPathAndQuery;
		$queryString = ($qPos !== false) ? substr($normalizedPathAndQuery, $qPos + 1) : '';
		$queryParams = array();
		if ($queryString !== '')
		{
			parse_str($queryString, $queryParams);
		}

		$match = $this->matchRoute($methodUpper, $pathOnly);
		if ($match === null && $this->fallbackResolver !== null)
		{
			call_user_func($this->fallbackResolver, $methodUpper, $pathOnly, $normalizedPathAndQuery, $headers, $rawBody);
			$match = $this->matchRoute($methodUpper, $pathOnly);
		}

		if ($match === null)
		{
			$errBody = (string) json_encode(array('error' => 'route_not_found'));
			return array(
				'status' => 404,
				'body' => $errBody,
				'json' => array('error' => 'route_not_found'),
				'headers' => array('Content-Type' => 'application/json'),
				'hmac_status' => 'NA',
				'idempotency_status' => 'NA',
				'latency_ms' => (int) round((microtime(true) - $start) * 1000),
				'error' => 'route_not_found',
				'logged' => false,
			);
		}

		$route = $match['route'];
		$params = $match['params'];
		$options = $route['options'];
		$verifyHmac = array_key_exists('verify_hmac', $options) ? (bool) $options['verify_hmac'] : true;
		$hmacStatus = 'NA';

		if ($verifyHmac)
		{
			$secret = $this->resolveRouteSecret($pathOnly, $options);
			$maxSkew = isset($options['max_skew_sec']) ? max(1, (int) $options['max_skew_sec']) : $this->maxSkewSec;
			$verdict = HmacSigner::verifyRequest($methodUpper, $normalizedPathAndQuery, $rawBody, $headers, $secret, $maxSkew);

			if ( ! $verdict['ok'])
			{
				$latencyMs = (int) round((microtime(true) - $start) * 1000);
				$payload = array('error' => $verdict['reason']);
				$logged = false;

				if ($this->telemetry !== null)
				{
					$inferred = $this->inferServiceMeta($pathOnly, $headers, $options);
					$corrId = (string) (HmacSigner::getHeader($headers, 'X-Correlation-ID') ?? '');
					$decodedBody = json_decode($rawBody, true);
					$summary = array(
						'error' => $verdict['reason'],
						'body_bytes' => strlen($rawBody),
						'transport' => 'local_kernel',
					);
					if (is_array($decodedBody))
					{
						$summary['request'] = $decodedBody;
					}
					$this->telemetry->recordHop(array(
						'correlation_id' => $corrId,
						'source_service' => $inferred['source'],
						'target_service' => $inferred['target'],
						'protocol' => $inferred['protocol'],
						'http_method' => $methodUpper,
						'endpoint' => $normalizedPathAndQuery,
						'http_status' => 401,
						'hmac_status' => 'INVALID',
						'idempotency_status' => 'NA',
						'latency_ms' => $latencyMs,
						'payload_summary' => $summary,
					));
					$logged = true;
				}

				return array(
					'status' => 401,
					'body' => (string) json_encode($payload),
					'json' => $payload,
					'headers' => array('Content-Type' => 'application/json'),
					'hmac_status' => 'INVALID',
					'idempotency_status' => 'NA',
					'latency_ms' => $latencyMs,
					'error' => $verdict['reason'],
					'logged' => $logged,
				);
			}

			$hmacStatus = 'VALID';
		}

		$decodedJson = ($rawBody !== '') ? json_decode($rawBody, true) : null;
		$request = array(
			'method' => $methodUpper,
			'path' => $pathOnly,
			'pathAndQuery' => $normalizedPathAndQuery,
			'query' => $queryParams,
			'headers' => $this->normalizeHeaders($headers),
			'rawBody' => $rawBody,
			'json' => is_array($decodedJson) ? $decodedJson : null,
			'params' => $params,
		);

		try
		{
			$rawResp = call_user_func($route['handler'], $request);
		}
		catch (Throwable $e)
		{
			$errJson = array('error' => 'internal_error');
			return array(
				'status' => 500,
				'body' => (string) json_encode($errJson),
				'json' => $errJson,
				'headers' => array('Content-Type' => 'application/json'),
				'hmac_status' => $hmacStatus,
				'idempotency_status' => 'NA',
				'latency_ms' => (int) round((microtime(true) - $start) * 1000),
				'error' => 'internal_error',
				'logged' => false,
			);
		}

		return $this->normalizeResponse($rawResp, $hmacStatus, (int) round((microtime(true) - $start) * 1000));
	}

	private function compilePattern(string $pattern): string
	{
		if (strlen($pattern) >= 2 && $pattern[0] === '#')
		{
			return $pattern;
		}

		$normalized = '/' . ltrim($pattern, '/');
		$parts = preg_split('/(\{[a-zA-Z_][a-zA-Z0-9_]*\})/', $normalized, -1, PREG_SPLIT_DELIM_CAPTURE);
		$regex = '#^';
		if (is_array($parts))
		{
			foreach ($parts as $part)
			{
				if (preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_]*)\}$/', $part, $m) === 1)
				{
					$regex .= '(?P<' . $m[1] . '>[^/]+)';
				}
				else
				{
					$regex .= preg_quote($part, '#');
				}
			}
		}
		$regex .= '$#';

		return $regex;
	}

	/**
	 * @return array{route:array,params:array}|null
	 */
	private function matchRoute(string $methodUpper, string $pathOnly): ?array
	{
		foreach ($this->routes as $route)
		{
			if ($route['method'] !== '*' && $route['method'] !== $methodUpper)
			{
				continue;
			}
			$matches = array();
			if (@preg_match($route['regex'], $pathOnly, $matches) === 1)
			{
				$params = array();
				foreach ($matches as $k => $v)
				{
					if ($k === 0)
					{
						continue;
					}
					$params[$k] = is_string($v) ? rawurldecode($v) : $v;
				}
				return array(
					'route' => $route,
					'params' => $params,
				);
			}
		}

		return null;
	}

	private function resolveRouteSecret(string $pathOnly, array $options): string
	{
		if (isset($options['secret']) && $options['secret'] !== '')
		{
			return (string) $options['secret'];
		}
		if (strpos($pathOnly, '/api/webhooks/syncpay') === 0)
		{
			return $this->webhookSecret;
		}
		return $this->internalSecret;
	}

	/**
	 * @return array{source:string,target:string,protocol:string}
	 */
	private function inferServiceMeta(string $pathOnly, array $headers, array $options): array
	{
		$sourceHeader = HmacSigner::getHeader($headers, 'X-Source-Service');
		$source = isset($options['source_service'])
			? strtoupper((string) $options['source_service'])
			: ($sourceHeader !== null ? strtoupper(trim($sourceHeader)) : '');
		$target = isset($options['target_service']) ? strtoupper((string) $options['target_service']) : '';
		$protocol = isset($options['protocol']) ? strtoupper((string) $options['protocol']) : '';

		if (strpos($pathOnly, '/api/webhooks/') === 0)
		{
			return array(
				'source' => $source !== '' ? $source : 'SYNCPAY',
				'target' => $target !== '' ? $target : 'CORE',
				'protocol' => $protocol !== '' ? $protocol : 'WEBHOOK',
			);
		}
		if (strpos($pathOnly, '/syncpay/') === 0)
		{
			return array(
				'source' => $source !== '' ? $source : 'CORE',
				'target' => $target !== '' ? $target : 'SYNCPAY',
				'protocol' => $protocol !== '' ? $protocol : 'REST',
			);
		}
		if (strpos($pathOnly, '/gate/') === 0)
		{
			return array(
				'source' => $source !== '' ? $source : 'CORE',
				'target' => $target !== '' ? $target : 'GATE',
				'protocol' => $protocol !== '' ? $protocol : 'REST',
			);
		}
		if (strpos($pathOnly, '/api/internal/') === 0)
		{
			return array(
				'source' => $source !== '' ? $source : 'GATE',
				'target' => $target !== '' ? $target : 'CORE',
				'protocol' => $protocol !== '' ? $protocol : 'REST',
			);
		}

		return array(
			'source' => $source !== '' ? $source : 'CLIENT',
			'target' => $target !== '' ? $target : 'CORE',
			'protocol' => $protocol !== '' ? $protocol : 'REST',
		);
	}

	private function normalizeHeaders(array $headers): array
	{
		$normalized = array();
		foreach ($headers as $k => $v)
		{
			$normalized[(string) $k] = is_array($v) ? (string) reset($v) : (string) $v;
		}
		return $normalized;
	}

	/**
	 * @param mixed $rawResp
	 */
	private function normalizeResponse($rawResp, string $defaultHmacStatus, int $latencyMs): array
	{
		if ( ! is_array($rawResp))
		{
			$body = (string) $rawResp;
			$decoded = json_decode($body, true);
			return array(
				'status' => 200,
				'body' => $body,
				'json' => is_array($decoded) ? $decoded : null,
				'headers' => array('Content-Type' => 'application/json'),
				'hmac_status' => $defaultHmacStatus,
				'idempotency_status' => 'NA',
				'latency_ms' => $latencyMs,
				'error' => null,
				'logged' => false,
			);
		}

		$status = isset($rawResp['status']) ? (int) $rawResp['status'] : 200;
		$respHeaders = (isset($rawResp['headers']) && is_array($rawResp['headers']))
			? $rawResp['headers']
			: array('Content-Type' => 'application/json');

		if (array_key_exists('body', $rawResp))
		{
			$body = (string) $rawResp['body'];
			$json = (isset($rawResp['json']) && is_array($rawResp['json'])) ? $rawResp['json'] : null;
			if ($json === null && $body !== '')
			{
				$decoded = json_decode($body, true);
				if (is_array($decoded))
				{
					$json = $decoded;
				}
			}
		}
		elseif (isset($rawResp['json']) && is_array($rawResp['json']))
		{
			$json = $rawResp['json'];
			$body = (string) json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		}
		else
		{
			$body = '';
			$json = null;
		}

		$hmacStatus = isset($rawResp['hmac_status']) ? strtoupper((string) $rawResp['hmac_status']) : $defaultHmacStatus;
		$idempStatus = isset($rawResp['idempotency_status']) ? strtoupper((string) $rawResp['idempotency_status']) : 'NA';
		$error = array_key_exists('error', $rawResp) ? ($rawResp['error'] !== null ? (string) $rawResp['error'] : null) : null;
		$logged = ! empty($rawResp['logged']);

		return array(
			'status' => $status,
			'body' => $body,
			'json' => $json,
			'headers' => $respHeaders,
			'hmac_status' => $hmacStatus,
			'idempotency_status' => $idempStatus,
			'latency_ms' => isset($rawResp['latency_ms']) ? (int) $rawResp['latency_ms'] : $latencyMs,
			'error' => $error,
			'logged' => $logged,
		);
	}
}
