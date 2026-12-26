<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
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
 * Shared lazy route registrar for Windows single-worker LocalSignedHttpKernel.
 * Wires Core internal endpoints, SyncPay REST endpoints, and Gate REST endpoints.
 */
class LocalServiceRouter
{
	/**
	 * Attach a lazy fallback resolver to an InternalHttpClient-created kernel.
	 * Isolated unit tests constructing new LocalSignedHttpKernel() directly stay unaffected.
	 */
	public static function attachFallback(LocalSignedHttpKernel $kernel, ?EaiTelemetryModule $telemetry = null): void
	{
		$registered = array(
			'core' => false,
			'syncpay' => false,
			'gate' => false,
		);

		$kernel->setFallbackResolver(function (string $method, string $pathOnly) use ($kernel, $telemetry, &$registered): void {
			if ( ! $registered['core'] && (strpos($pathOnly, '/api/webhooks/syncpay') === 0 || strpos($pathOnly, '/api/internal/') === 0))
			{
				$registered['core'] = true;
				self::registerCoreRoutes($kernel, null, null, $telemetry);
			}
			elseif ( ! $registered['syncpay'] && strpos($pathOnly, '/syncpay/api/v1/') === 0)
			{
				$registered['syncpay'] = true;
				self::registerSyncPayRoutes($kernel, null, $telemetry);
			}
			elseif ( ! $registered['gate'] && strpos($pathOnly, '/gate/api/v1/') === 0)
			{
				$registered['gate'] = true;
				self::registerGateRoutes($kernel, null, null, $telemetry);
			}
		});
	}

	/**
	 * Eagerly register all 3 logical services on a kernel (used by integration tests).
	 */
	public static function registerAll(LocalSignedHttpKernel $kernel, array $deps = array()): void
	{
		$telemetry = isset($deps['telemetry']) ? $deps['telemetry'] : null;
		$coreModel = isset($deps['core_model']) ? $deps['core_model'] : null;
		$webhookReceiver = isset($deps['webhook_receiver']) ? $deps['webhook_receiver'] : null;
		$syncpayEngine = isset($deps['syncpay_engine']) ? $deps['syncpay_engine'] : null;
		$ticketSigner = isset($deps['ticket_signer']) ? $deps['ticket_signer'] : null;
		$checkInModule = isset($deps['checkin_module']) ? $deps['checkin_module'] : null;
		$gateModel = isset($deps['gate_model']) ? $deps['gate_model'] : null;

		self::registerCoreRoutes($kernel, $coreModel, $webhookReceiver, $telemetry);
		self::registerSyncPayRoutes($kernel, $syncpayEngine, $telemetry);
		self::registerGateRoutes($kernel, $ticketSigner, $checkInModule, $telemetry, $gateModel);
	}

	public static function registerCoreRoutes(
		LocalSignedHttpKernel $kernel,
		?Core_model $coreModel = null,
		?WebhookReceiverModule $webhookReceiver = null,
		?EaiTelemetryModule $telemetry = null
	): void
	{
		require_once dirname(__DIR__, 2) . '/models/Core_model.php';
		require_once __DIR__ . '/InternalHttpClient.php';
		require_once __DIR__ . '/GateHttpFulfillmentAdapter.php';
		require_once __DIR__ . '/WebhookReceiverModule.php';

		$resolvedCore = ($coreModel !== null) ? $coreModel : new Core_model();
		$resolvedTelemetry = self::resolveTelemetry($telemetry);
		$resolvedReceiver = $webhookReceiver;
		if ($resolvedReceiver === null)
		{
			$client = new InternalHttpClient($resolvedTelemetry, $kernel);
			$adapter = new GateHttpFulfillmentAdapter($client);
			$resolvedReceiver = new WebhookReceiverModule($resolvedCore, $adapter, $resolvedTelemetry);
		}

		// verify_hmac => false because WebhookReceiverModule verifies SYNCPAY_WEBHOOK_SECRET and logs telemetry itself.
		$kernel->registerRoute(
			'POST',
			'/api/webhooks/syncpay',
			function (array $req) use ($resolvedReceiver): array {
				$res = $resolvedReceiver->handleSyncPayWebhook(
					(string) $req['rawBody'],
					$req['headers'],
					(string) $req['pathAndQuery']
				);
				return array(
					'status' => (int) $res['http_status'],
					'json' => $res['json'],
					'hmac_status' => (string) $res['hmac_status'],
					'idempotency_status' => (string) $res['idempotency_status'],
					'logged' => true,
				);
			},
			array(
				'verify_hmac' => false,
				'source_service' => 'SYNCPAY',
				'target_service' => 'CORE',
				'protocol' => 'WEBHOOK',
			)
		);

		$kernel->registerRoute(
			'GET',
			'/api/internal/events',
			function (array $req) use ($resolvedCore): array {
				$orgRaw = isset($req['query']['organizer_id']) ? (int) $req['query']['organizer_id'] : 0;
				$orgId = ($orgRaw > 0) ? $orgRaw : null;
				return array(
					'status' => 200,
					'json' => array('events' => $resolvedCore->getAllEventsWithTiers($orgId)),
					'hmac_status' => 'VALID',
				);
			},
			array(
				'verify_hmac' => true,
				'source_service' => 'GATE',
				'target_service' => 'CORE',
				'protocol' => 'REST',
			)
		);

		$kernel->registerRoute(
			'GET',
			'/api/internal/summary',
			function () use ($resolvedCore): array {
				return array(
					'status' => 200,
					'json' => $resolvedCore->getSummaryMetrics(),
					'hmac_status' => 'VALID',
				);
			},
			array(
				'verify_hmac' => true,
				'source_service' => 'GATE',
				'target_service' => 'CORE',
				'protocol' => 'REST',
			)
		);
	}

	public static function registerSyncPayRoutes(
		LocalSignedHttpKernel $kernel,
		?SyncPayEngine $engine = null,
		?EaiTelemetryModule $telemetry = null
	): void
	{
		require_once dirname(__DIR__, 2) . '/models/Syncpay_model.php';
		require_once __DIR__ . '/InternalHttpClient.php';
		require_once __DIR__ . '/SyncPayEngine.php';

		$resolvedTelemetry = self::resolveTelemetry($telemetry);
		$resolvedEngine = ($engine !== null)
			? $engine
			: new SyncPayEngine(new Syncpay_model(), new InternalHttpClient($resolvedTelemetry, $kernel));

		SyncPayEngine::registerLocalRoutes($kernel, $resolvedEngine);
	}

	public static function registerGateRoutes(
		LocalSignedHttpKernel $kernel,
		?TicketSignerModule $signer = null,
		?GateCheckInModule $checkIn = null,
		?EaiTelemetryModule $telemetry = null,
		?Gate_model $gateModel = null
	): void
	{
		require_once dirname(__DIR__, 2) . '/models/Gate_model.php';
		require_once __DIR__ . '/TicketSignerModule.php';
		require_once __DIR__ . '/GateCheckInModule.php';

		$resolvedModel = ($gateModel !== null) ? $gateModel : new Gate_model();
		$resolvedTelemetry = self::resolveTelemetry($telemetry);
		$resolvedSigner = ($signer !== null) ? $signer : new TicketSignerModule($resolvedModel);
		$resolvedCheckIn = ($checkIn !== null) ? $checkIn : new GateCheckInModule($resolvedModel, $resolvedSigner, $resolvedTelemetry);

		$kernel->registerRoute(
			'POST',
			'/gate/api/v1/issue',
			function (array $req) use ($resolvedSigner): array {
				$payload = is_array($req['json']) ? $req['json'] : null;
				if ($payload === null)
				{
					return array('status' => 400, 'json' => array('error' => 'invalid_json'), 'hmac_status' => 'VALID');
				}
				$corrId = trim((string) (HmacSigner::getHeader($req['headers'], 'X-Correlation-ID') ?? ($payload['correlation_id'] ?? '')));
				$res = $resolvedSigner->issueTicketsForOrder($payload, $corrId);
				if ( ! $res['ok'])
				{
					return array(
						'status' => (int) $res['http_status'],
						'json' => array('error' => (string) $res['error']),
						'hmac_status' => 'VALID',
					);
				}
				return array(
					'status' => (int) $res['http_status'],
					'json' => array(
						'ok' => true,
						'order_code' => (string) $payload['order_code'],
						'issued_count' => (int) $res['issued_count'],
						'tickets' => $res['tickets'],
					),
					'hmac_status' => 'VALID',
					'idempotency_status' => (string) $res['idempotency_status'],
				);
			},
			array(
				'verify_hmac' => true,
				'source_service' => 'CORE',
				'target_service' => 'GATE',
				'protocol' => 'REST',
			)
		);

		$kernel->registerRoute(
			'GET',
			'/gate/api/v1/orders/{order_code}/tickets',
			function (array $req) use ($resolvedSigner): array {
				$orderCode = (string) ($req['params']['order_code'] ?? '');
				if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $orderCode) !== 1)
				{
					return array('status' => 404, 'json' => array('error' => 'order_not_found'), 'hmac_status' => 'VALID');
				}
				$tickets = $resolvedSigner->getTicketsWithSignedTokens($orderCode);
				return array(
					'status' => 200,
					'json' => array('order_code' => $orderCode, 'tickets' => $tickets),
					'hmac_status' => 'VALID',
				);
			},
			array(
				'verify_hmac' => true,
				'source_service' => 'CORE',
				'target_service' => 'GATE',
				'protocol' => 'REST',
			)
		);

		$kernel->registerRoute(
			'GET',
			'/gate/api/v1/tickets',
			function (array $req) use ($resolvedModel): array {
				$limitRaw = isset($req['query']['limit']) ? (int) $req['query']['limit'] : 50;
				$limit = ($limitRaw > 0) ? min(200, $limitRaw) : 50;
				$orderCode = isset($req['query']['order_code']) ? trim((string) $req['query']['order_code']) : '';
				$ticketPublicId = isset($req['query']['ticket_public_id']) ? strtolower(trim((string) $req['query']['ticket_public_id'])) : '';
				$rawRefs = isset($req['query']['event_refs']) ? trim((string) $req['query']['event_refs']) : '';
				$eventRefs = null;
				if ($rawRefs !== '')
				{
					$eventRefs = array();
					foreach (explode(',', $rawRefs) as $slugPart)
					{
						$s = trim($slugPart);
						if ($s !== '' && preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $s) === 1)
						{
							$eventRefs[] = $s;
						}
					}
				}
				if ($orderCode !== '' && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $orderCode) !== 1)
				{
					return array('status' => 200, 'json' => array('tickets' => array()), 'hmac_status' => 'VALID');
				}
				if ($ticketPublicId !== '' && preg_match('/^[a-f0-9]{32}$/', $ticketPublicId) !== 1)
				{
					return array('status' => 200, 'json' => array('tickets' => array()), 'hmac_status' => 'VALID');
				}
				return array(
					'status' => 200,
					'json' => array('tickets' => $resolvedModel->listTickets($limit, $orderCode, $eventRefs, $ticketPublicId)),
					'hmac_status' => 'VALID',
				);
			},
			array(
				'verify_hmac' => true,
				'source_service' => 'CORE',
				'target_service' => 'GATE',
				'protocol' => 'REST',
			)
		);

		$kernel->registerRoute(
			'GET',
			'/gate/api/v1/outbox',
			function (array $req) use ($resolvedModel, $resolvedSigner): array {
				$limitRaw = isset($req['query']['limit']) ? (int) $req['query']['limit'] : 30;
				$limit = ($limitRaw > 0) ? min(100, $limitRaw) : 30;
				$messages = $resolvedModel->listOutboxMessages($limit);
				$enriched = array();
				foreach ($messages as $msg)
				{
					$payload = json_decode((string) ($msg['payload_json'] ?? '{}'), true);
					$publicIds = (is_array($payload) && isset($payload['ticket_public_ids']) && is_array($payload['ticket_public_ids']))
						? $payload['ticket_public_ids']
						: array();
					$orderTickets = $resolvedModel->getTicketsByOrderCode((string) $msg['order_code']);
					$metaMap = array();
					foreach ($orderTickets as $ot)
					{
						$pid = (string) $ot['ticket_public_id'];
						$metaMap[$pid] = array(
							'ticket_public_id' => $pid,
							'ticket_index' => (int) $ot['ticket_index'],
							'status' => (string) $ot['status'],
							'holder_name' => (string) $ot['holder_name'],
							'event_title_snapshot' => (string) $ot['event_title_snapshot'],
							'tier_name_snapshot' => (string) $ot['tier_name_snapshot'],
						);
					}
					if (count($publicIds) === 0)
					{
						$publicIds = array_keys($metaMap);
					}
					$qrTokens = array();
					$ticketsMeta = array();
					foreach ($publicIds as $rawPid)
					{
						$pid = strtolower(trim((string) $rawPid));
						if (preg_match('/^[a-f0-9]{32}$/', $pid) === 1)
						{
							$qrTokens[$pid] = $resolvedSigner->signTicket($pid);
							if (isset($metaMap[$pid]))
							{
								$ticketsMeta[] = $metaMap[$pid];
							}
						}
					}
					unset($msg['claim_token']);
					$msg['qr_tokens'] = $qrTokens;
					$msg['tickets_meta'] = $ticketsMeta;
					$enriched[] = $msg;
				}
				return array(
					'status' => 200,
					'json' => array('messages' => $enriched),
					'hmac_status' => 'VALID',
				);
			},
			array(
				'verify_hmac' => true,
				'source_service' => 'CORE',
				'target_service' => 'GATE',
				'protocol' => 'REST',
			)
		);

		$kernel->registerRoute(
			'GET',
			'/gate/api/v1/summary',
			function (array $req) use ($resolvedModel): array {
				$rawRefs = isset($req['query']['event_refs']) ? trim((string) $req['query']['event_refs']) : '';
				$eventRefs = null;
				if ($rawRefs !== '')
				{
					$eventRefs = array();
					foreach (explode(',', $rawRefs) as $slugPart)
					{
						$s = trim($slugPart);
						if ($s !== '' && preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $s) === 1)
						{
							$eventRefs[] = $s;
						}
					}
				}
				return array(
					'status' => 200,
					'json' => $resolvedModel->getSummaryMetrics($eventRefs),
					'hmac_status' => 'VALID',
				);
			},
			array(
				'verify_hmac' => true,
				'source_service' => 'CORE',
				'target_service' => 'GATE',
				'protocol' => 'REST',
			)
		);

		$kernel->registerRoute(
			'POST',
			'/gate/api/v1/tickets/{ticket_public_id}/void',
			function (array $req) use ($resolvedCheckIn): array {
				$publicId = (string) ($req['params']['ticket_public_id'] ?? '');
				$payload = is_array($req['json']) ? $req['json'] : array();
				$staffId = isset($payload['staff_id']) ? (int) $payload['staff_id'] : 0;
				$corrId = trim((string) (HmacSigner::getHeader($req['headers'], 'X-Correlation-ID') ?? ''));
				$res = $resolvedCheckIn->voidTicket($publicId, $staffId, $corrId);
				if ( ! $res['ok'])
				{
					return array(
						'status' => (int) $res['http_status'],
						'json' => array('error' => (string) $res['error'], 'ticket' => $res['ticket']),
						'hmac_status' => 'VALID',
					);
				}
				return array(
					'status' => 200,
					'json' => array('ok' => true, 'ticket' => $res['ticket']),
					'hmac_status' => 'VALID',
					'logged' => ! empty($res['logged']),
				);
			},
			array(
				'verify_hmac' => true,
				'source_service' => 'CORE',
				'target_service' => 'GATE',
				'protocol' => 'REST',
			)
		);
	}

	private static function resolveTelemetry(?EaiTelemetryModule $telemetry): ?EaiTelemetryModule
	{
		if ($telemetry !== null)
		{
			return $telemetry;
		}
		if ( ! class_exists('Eai_model', false))
		{
			$eaiModelPath = dirname(__DIR__, 2) . '/models/Eai_model.php';
			if (is_file($eaiModelPath))
			{
				require_once $eaiModelPath;
			}
		}
		return class_exists('Eai_model', false) ? new EaiTelemetryModule(new Eai_model()) : null;
	}
}
