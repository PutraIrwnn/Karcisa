<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'models/Core_model.php';
require_once APPPATH . 'models/Gate_model.php';
require_once APPPATH . 'models/Eai_model.php';
require_once APPPATH . 'libraries/tiketsync/EaiTelemetryModule.php';
require_once APPPATH . 'libraries/tiketsync/InternalHttpClient.php';
require_once APPPATH . 'libraries/tiketsync/PaymentGatewaySeam.php';
require_once APPPATH . 'libraries/tiketsync/SyncPayLocalAdapter.php';
require_once APPPATH . 'libraries/tiketsync/InventoryHoldModule.php';
require_once APPPATH . 'libraries/tiketsync/TicketSignerModule.php';
require_once APPPATH . 'libraries/tiketsync/OutboxDispatcherModule.php';

/**
 * CLI-only maintenance entry points (optional crontab or manual runs).
 * Usage:
 *   php index.php cli outbox_dispatch [limit]
 *   php index.php cli reclaim_holds
 */
#[AllowDynamicProperties]
class Cli extends CI_Controller
{
	public function __construct()
	{
		parent::__construct();
		if ( ! is_cli())
		{
			show_404();
			exit;
		}
		date_default_timezone_set('Asia/Jakarta');
	}

	public function outbox_dispatch(int $limit = 10): void
	{
		$gateModel = new Gate_model();
		$telemetry = new EaiTelemetryModule(new Eai_model());
		$signer = new TicketSignerModule($gateModel);
		$dispatcher = new OutboxDispatcherModule($gateModel, $telemetry, array(), $signer);

		$res = $dispatcher->dispatchPending(max(1, min(50, $limit)));
		echo json_encode(array('ok' => true, 'task' => 'outbox_dispatch', 'result' => $res), JSON_UNESCAPED_SLASHES) . PHP_EOL;
	}

	public function reclaim_holds(): void
	{
		$coreModel = new Core_model();
		$telemetry = new EaiTelemetryModule(new Eai_model());
		$gateway = new SyncPayLocalAdapter(new InternalHttpClient($telemetry));
		$holdModule = new InventoryHoldModule($coreModel, $gateway);

		$reclaimed = $holdModule->reclaimAllExpired();
		echo json_encode(array('ok' => true, 'task' => 'reclaim_holds', 'reclaimed_seats' => $reclaimed), JSON_UNESCAPED_SLASHES) . PHP_EOL;
	}
}
