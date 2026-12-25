<?php
if (PHP_SAPI !== 'cli' && ! defined('BASEPATH'))
{
	exit('No direct script access allowed');
}

if ( ! class_exists('TiketSync_Core_model_base', false))
{
	if (class_exists('CI_Model', false))
	{
		#[AllowDynamicProperties]
		class TiketSync_Core_model_base extends CI_Model {}
	}
	else
	{
		class TiketSync_Core_model_base
		{
			public function __construct() {}
		}
	}
}

/**
 * Strict Core & Inventory model: ONLY accesses core_* tables.
 * Works inside CodeIgniter 3 and directly in PHP CLI tests via optional mysqli injection.
 */
#[AllowDynamicProperties]
class Core_model extends TiketSync_Core_model_base
{
	/** @var mysqli|null */
	private $conn = null;

	public function __construct(?mysqli $mysqli = null)
	{
		parent::__construct();
		$this->conn = $mysqli;
	}

	private function getMysqli(): mysqli
	{
		if ($this->conn instanceof mysqli)
		{
			return $this->conn;
		}

		if (function_exists('get_instance'))
		{
			$ci = get_instance();
			if (is_object($ci) && isset($ci->db) && isset($ci->db->conn_id) && $ci->db->conn_id instanceof mysqli)
			{
				return $ci->db->conn_id;
			}
		}

		throw new RuntimeException('No mysqli connection available for Core_model.');
	}

	public function beginTransaction(): void
	{
		$mysqli = $this->getMysqli();
		if ( ! $mysqli->begin_transaction())
		{
			throw new RuntimeException('Failed starting transaction: ' . $mysqli->error);
		}
	}

	public function commit(): void
	{
		$mysqli = $this->getMysqli();
		if ( ! $mysqli->commit())
		{
			throw new RuntimeException('Failed committing transaction: ' . $mysqli->error);
		}
	}

	public function rollback(): void
	{
		$mysqli = $this->getMysqli();
		@$mysqli->rollback();
	}

	/**
	 * Fetch all PUBLISHED events with nested tiers and computed available_quota.
	 */
	public function getPublishedEventsWithTiers(): array
	{
		$mysqli = $this->getMysqli();
		$sql = "SELECT `id`, `slug`, `title`, `venue`, `event_date`, `description`, `banner_theme`, `status`, `created_at`, `updated_at` "
			. "FROM `core_events` WHERE `status` = 'PUBLISHED' ORDER BY `event_date` ASC, `id` ASC";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing published events query: ' . $mysqli->error);
		}
		$events = $this->fetchEventRows($stmt);
		$stmt->close();

		if (count($events) === 0)
		{
			return array();
		}

		$eventIds = array();
		foreach ($events as $ev)
		{
			$eventIds[] = (int) $ev['id'];
		}

		$tiersByEvent = $this->getTiersByEventIds($eventIds);
		foreach ($events as &$ev)
		{
			$evId = (int) $ev['id'];
			$ev['tiers'] = isset($tiersByEvent[$evId]) ? $tiersByEvent[$evId] : array();
		}
		unset($ev);

		return $events;
	}

	public function getPublishedEventWithTiersBySlug(string $slug): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = "SELECT `id`, `slug`, `title`, `venue`, `event_date`, `description`, `banner_theme`, `status`, `created_at`, `updated_at` "
			. "FROM `core_events` WHERE `slug` = ? AND `status` = 'PUBLISHED' LIMIT 1";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing event-by-slug query: ' . $mysqli->error);
		}
		$stmt->bind_param('s', $slug);
		$rows = $this->fetchEventRows($stmt);
		$stmt->close();

		if (count($rows) === 0)
		{
			return null;
		}

		$event = $rows[0];
		$tiersByEvent = $this->getTiersByEventIds(array((int) $event['id']));
		$event['tiers'] = isset($tiersByEvent[(int) $event['id']]) ? $tiersByEvent[(int) $event['id']] : array();

		return $event;
	}

	public function getEventById(int $eventId): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT `id`, `slug`, `title`, `venue`, `event_date`, `description`, `banner_theme`, `status`, `created_at`, `updated_at` '
			. 'FROM `core_events` WHERE `id` = ? LIMIT 1';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing event-by-id query: ' . $mysqli->error);
		}
		$stmt->bind_param('i', $eventId);
		$rows = $this->fetchEventRows($stmt);
		$stmt->close();

		return count($rows) > 0 ? $rows[0] : null;
	}

	/**
	 * Lock a ticket tier row FOR UPDATE (must be acquired BEFORE core_orders FOR UPDATE).
	 */
	public function getTierByIdAndEventForUpdate(int $tierId, int $eventId): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT `id`, `event_id`, `name`, `price_idr`, `total_quota`, `held_quota`, `sold_quota`, `sort_order` '
			. 'FROM `core_ticket_tiers` WHERE `id` = ? AND `event_id` = ? LIMIT 1 FOR UPDATE';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing locked tier query: ' . $mysqli->error);
		}
		$stmt->bind_param('ii', $tierId, $eventId);
		$rows = $this->fetchTierRows($stmt);
		$stmt->close();

		return count($rows) > 0 ? $rows[0] : null;
	}

	/**
	 * Lock a ticket tier row FOR UPDATE by tier ID (must be acquired BEFORE core_orders FOR UPDATE).
	 */
	public function getTierByIdForUpdate(int $tierId): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT `id`, `event_id`, `name`, `price_idr`, `total_quota`, `held_quota`, `sold_quota`, `sort_order` '
			. 'FROM `core_ticket_tiers` WHERE `id` = ? LIMIT 1 FOR UPDATE';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing locked tier-by-id query: ' . $mysqli->error);
		}
		$stmt->bind_param('i', $tierId);
		$rows = $this->fetchTierRows($stmt);
		$stmt->close();

		return count($rows) > 0 ? $rows[0] : null;
	}

	public function getTierById(int $tierId): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT `id`, `event_id`, `name`, `price_idr`, `total_quota`, `held_quota`, `sold_quota`, `sort_order` '
			. 'FROM `core_ticket_tiers` WHERE `id` = ? LIMIT 1';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing tier-by-id query: ' . $mysqli->error);
		}
		$stmt->bind_param('i', $tierId);
		$rows = $this->fetchTierRows($stmt);
		$stmt->close();

		return count($rows) > 0 ? $rows[0] : null;
	}

	/**
	 * Return distinct tier IDs that currently have expired HELD orders.
	 *
	 * @return int[]
	 */
	public function getTierIdsWithExpiredHolds(string $nowSql): array
	{
		$mysqli = $this->getMysqli();
		$sql = "SELECT DISTINCT `tier_id` FROM `core_orders` WHERE `status` = 'HELD' AND `hold_expires_at` <= ? ORDER BY `tier_id` ASC";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing expired hold tiers query: ' . $mysqli->error);
		}
		$stmt->bind_param('s', $nowSql);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing expired hold tiers query: ' . $err);
		}

		$stmt->store_result();
		$tierId = 0;
		$stmt->bind_result($tierId);
		$ids = array();
		while ($stmt->fetch())
		{
			$ids[] = (int) $tierId;
		}
		$stmt->close();

		return $ids;
	}

	/**
	 * Lock expired HELD orders for a tier FOR UPDATE (call only AFTER locking core_ticket_tiers).
	 *
	 * @return array<int,array{id:int,qty:int}>
	 */
	public function getExpiredHeldOrdersForTierForUpdate(int $tierId, string $nowSql): array
	{
		$mysqli = $this->getMysqli();
		$sql = "SELECT `id`, `qty` FROM `core_orders` "
			. "WHERE `tier_id` = ? AND `status` = 'HELD' AND `hold_expires_at` <= ? "
			. "ORDER BY `id` ASC FOR UPDATE";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing expired orders query: ' . $mysqli->error);
		}
		$stmt->bind_param('is', $tierId, $nowSql);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing expired orders query: ' . $err);
		}

		$stmt->store_result();
		$id = 0;
		$qty = 0;
		$stmt->bind_result($id, $qty);
		$rows = array();
		while ($stmt->fetch())
		{
			$rows[] = array('id' => (int) $id, 'qty' => (int) $qty);
		}
		$stmt->close();

		return $rows;
	}

	/**
	 * Bulk-expire locked HELD orders by ID. Returns affected row count.
	 *
	 * @param int[] $orderIds
	 */
	public function markOrdersExpiredByIds(array $orderIds): int
	{
		$ids = array_values(array_unique(array_map('intval', $orderIds)));
		if (count($ids) === 0)
		{
			return 0;
		}

		$mysqli = $this->getMysqli();
		$placeholders = implode(',', array_fill(0, count($ids), '?'));
		$sql = "UPDATE `core_orders` SET `status` = 'EXPIRED' WHERE `id` IN ({$placeholders}) AND `status` = 'HELD'";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing bulk expire update: ' . $mysqli->error);
		}

		$types = str_repeat('i', count($ids));
		$stmt->bind_param($types, ...$ids);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing bulk expire update: ' . $err);
		}

		$affected = (int) $stmt->affected_rows;
		$stmt->close();

		return $affected;
	}

	public function incrementTierHeldQuota(int $tierId, int $qty): bool
	{
		if ($qty <= 0)
		{
			return false;
		}

		$mysqli = $this->getMysqli();
		$sql = 'UPDATE `core_ticket_tiers` SET `held_quota` = `held_quota` + ? WHERE `id` = ?';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing held_quota increment: ' . $mysqli->error);
		}
		$stmt->bind_param('ii', $qty, $tierId);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing held_quota increment: ' . $err);
		}
		$ok = ($stmt->affected_rows === 1);
		$stmt->close();

		return $ok;
	}

	/**
	 * Guarded held_quota decrement preventing unsigned underflow.
	 */
	public function decrementTierHeldQuota(int $tierId, int $qty): bool
	{
		if ($qty <= 0)
		{
			return false;
		}

		$mysqli = $this->getMysqli();
		$sql = 'UPDATE `core_ticket_tiers` SET `held_quota` = `held_quota` - ? WHERE `id` = ? AND `held_quota` >= ?';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing held_quota decrement: ' . $mysqli->error);
		}
		$stmt->bind_param('iii', $qty, $tierId, $qty);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing held_quota decrement: ' . $err);
		}
		$ok = ($stmt->affected_rows === 1);
		$stmt->close();

		return $ok;
	}

	/**
	 * Insert a HELD order row and return the persisted record.
	 *
	 * @throws RuntimeException with code 1062 on duplicate order_code
	 */
	public function insertOrder(array $data): array
	{
		$mysqli = $this->getMysqli();
		$sql = 'INSERT INTO `core_orders` '
			. '(`order_code`, `access_salt`, `correlation_id`, `event_id`, `tier_id`, `qty`, '
			. '`unit_price_idr`, `total_amount_idr`, `buyer_name`, `buyer_email`, `buyer_phone`, '
			. '`payment_charge_id`, `issued_ticket_count`, `status`, `hold_expires_at`, `paid_at`) '
			. 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing core_orders insert: ' . $mysqli->error);
		}

		$orderCode = (string) $data['order_code'];
		$accessSalt = (string) $data['access_salt'];
		$correlationId = (string) $data['correlation_id'];
		$eventId = (int) $data['event_id'];
		$tierId = (int) $data['tier_id'];
		$qty = (int) $data['qty'];
		$unitPriceIdr = (int) $data['unit_price_idr'];
		$totalAmountIdr = (int) $data['total_amount_idr'];
		$buyerName = (string) $data['buyer_name'];
		$buyerEmail = (string) $data['buyer_email'];
		$buyerPhone = isset($data['buyer_phone']) && $data['buyer_phone'] !== '' ? (string) $data['buyer_phone'] : null;
		$paymentChargeId = isset($data['payment_charge_id']) && $data['payment_charge_id'] !== '' ? (string) $data['payment_charge_id'] : null;
		$issuedTicketCount = (int) ($data['issued_ticket_count'] ?? 0);
		$status = (string) ($data['status'] ?? 'HELD');
		$holdExpiresAt = (string) $data['hold_expires_at'];
		$paidAt = isset($data['paid_at']) && $data['paid_at'] !== '' ? (string) $data['paid_at'] : null;

		$stmt->bind_param(
			'sssiiiiissssisss',
			$orderCode,
			$accessSalt,
			$correlationId,
			$eventId,
			$tierId,
			$qty,
			$unitPriceIdr,
			$totalAmountIdr,
			$buyerName,
			$buyerEmail,
			$buyerPhone,
			$paymentChargeId,
			$issuedTicketCount,
			$status,
			$holdExpiresAt,
			$paidAt
		);

		if ( ! $stmt->execute())
		{
			$errno = (int) $stmt->errno;
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed inserting core_orders row: ' . $err, $errno);
		}

		$insertId = (int) $stmt->insert_id;
		$stmt->close();

		$order = $this->getOrderById($insertId);
		if ($order === null)
		{
			throw new RuntimeException('Failed reloading inserted order.');
		}

		return $order;
	}

	public function getOrderById(int $orderId): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = $this->orderSelectSql('WHERE `id` = ? LIMIT 1');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing order-by-id query: ' . $mysqli->error);
		}
		$stmt->bind_param('i', $orderId);
		$rows = $this->fetchOrderRows($stmt);
		$stmt->close();

		return count($rows) > 0 ? $rows[0] : null;
	}

	public function getOrderByIdForUpdate(int $orderId): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = $this->orderSelectSql('WHERE `id` = ? LIMIT 1 FOR UPDATE');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing locked order-by-id query: ' . $mysqli->error);
		}
		$stmt->bind_param('i', $orderId);
		$rows = $this->fetchOrderRows($stmt);
		$stmt->close();

		return count($rows) > 0 ? $rows[0] : null;
	}

	public function getOrderByCode(string $orderCode): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = $this->orderSelectSql('WHERE `order_code` = ? LIMIT 1');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing order-by-code query: ' . $mysqli->error);
		}
		$stmt->bind_param('s', $orderCode);
		$rows = $this->fetchOrderRows($stmt);
		$stmt->close();

		return count($rows) > 0 ? $rows[0] : null;
	}

	public function getOrderByCodeForUpdate(string $orderCode): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = $this->orderSelectSql('WHERE `order_code` = ? LIMIT 1 FOR UPDATE');
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing locked order-by-code query: ' . $mysqli->error);
		}
		$stmt->bind_param('s', $orderCode);
		$rows = $this->fetchOrderRows($stmt);
		$stmt->close();

		return count($rows) > 0 ? $rows[0] : null;
	}

	/**
	 * Fetch order with event and tier display labels (same core_* prefix only).
	 */
	public function getOrderWithDetailsByCode(string $orderCode): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT o.`id`, o.`order_code`, o.`access_salt`, o.`correlation_id`, o.`event_id`, o.`tier_id`, o.`qty`, '
			. 'o.`unit_price_idr`, o.`total_amount_idr`, o.`buyer_name`, o.`buyer_email`, o.`buyer_phone`, '
			. 'o.`payment_charge_id`, o.`issued_ticket_count`, o.`status`, o.`hold_expires_at`, o.`paid_at`, '
			. 'o.`created_at`, o.`updated_at`, '
			. 'e.`slug` AS `event_slug`, e.`title` AS `event_title`, e.`venue` AS `event_venue`, e.`event_date` AS `event_date`, '
			. 't.`name` AS `tier_name` '
			. 'FROM `core_orders` o '
			. 'INNER JOIN `core_events` e ON e.`id` = o.`event_id` '
			. 'INNER JOIN `core_ticket_tiers` t ON t.`id` = o.`tier_id` '
			. 'WHERE o.`order_code` = ? LIMIT 1';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing order-detail query: ' . $mysqli->error);
		}
		$stmt->bind_param('s', $orderCode);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing order-detail query: ' . $err);
		}

		$stmt->store_result();
		$id = 0;
		$code = '';
		$accessSalt = '';
		$corrId = '';
		$eventId = 0;
		$tierId = 0;
		$qty = 0;
		$unitPrice = 0;
		$totalAmount = 0;
		$buyerName = '';
		$buyerEmail = '';
		$buyerPhone = null;
		$chargeId = null;
		$issuedCount = 0;
		$status = '';
		$holdExpiresAt = '';
		$paidAt = null;
		$createdAt = '';
		$updatedAt = '';
		$eventSlug = '';
		$eventTitle = '';
		$eventVenue = '';
		$eventDate = '';
		$tierName = '';

		$stmt->bind_result(
			$id,
			$code,
			$accessSalt,
			$corrId,
			$eventId,
			$tierId,
			$qty,
			$unitPrice,
			$totalAmount,
			$buyerName,
			$buyerEmail,
			$buyerPhone,
			$chargeId,
			$issuedCount,
			$status,
			$holdExpiresAt,
			$paidAt,
			$createdAt,
			$updatedAt,
			$eventSlug,
			$eventTitle,
			$eventVenue,
			$eventDate,
			$tierName
		);

		$row = null;
		if ($stmt->fetch())
		{
			$row = array(
				'id' => (int) $id,
				'order_code' => (string) $code,
				'access_salt' => (string) $accessSalt,
				'correlation_id' => (string) $corrId,
				'event_id' => (int) $eventId,
				'tier_id' => (int) $tierId,
				'qty' => (int) $qty,
				'unit_price_idr' => (int) $unitPrice,
				'total_amount_idr' => (int) $totalAmount,
				'buyer_name' => (string) $buyerName,
				'buyer_email' => (string) $buyerEmail,
				'buyer_phone' => $buyerPhone !== null ? (string) $buyerPhone : null,
				'payment_charge_id' => $chargeId !== null ? (string) $chargeId : null,
				'issued_ticket_count' => (int) $issuedCount,
				'status' => (string) $status,
				'hold_expires_at' => (string) $holdExpiresAt,
				'paid_at' => $paidAt !== null ? (string) $paidAt : null,
				'created_at' => (string) $createdAt,
				'updated_at' => (string) $updatedAt,
				'event_slug' => (string) $eventSlug,
				'event_title' => (string) $eventTitle,
				'event_venue' => (string) $eventVenue,
				'event_date' => (string) $eventDate,
				'tier_name' => (string) $tierName,
			);
		}
		$stmt->close();

		return $row;
	}

	public function setOrderPaymentChargeId(int $orderId, string $chargeId): bool
	{
		$mysqli = $this->getMysqli();
		$sql = "UPDATE `core_orders` SET `payment_charge_id` = ? WHERE `id` = ? AND `status` = 'HELD'";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing payment_charge_id update: ' . $mysqli->error);
		}
		$stmt->bind_param('si', $chargeId, $orderId);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing payment_charge_id update: ' . $err);
		}
		$ok = ($stmt->affected_rows === 1);
		$stmt->close();

		return $ok;
	}

	public function updateOrderStatusIfCurrent(int $orderId, string $currentStatus, string $nextStatus): bool
	{
		$mysqli = $this->getMysqli();
		$sql = 'UPDATE `core_orders` SET `status` = ? WHERE `id` = ? AND `status` = ?';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing order status update: ' . $mysqli->error);
		}
		$stmt->bind_param('sis', $nextStatus, $orderId, $currentStatus);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing order status update: ' . $err);
		}
		$ok = ($stmt->affected_rows === 1);
		$stmt->close();

		return $ok;
	}

	/**
	 * Fetch all events (including DRAFT/CLOSED) with nested tiers for internal service consumers.
	 */
	public function getAllEventsWithTiers(): array
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT `id`, `slug`, `title`, `venue`, `event_date`, `description`, `banner_theme`, `status`, `created_at`, `updated_at` '
			. 'FROM `core_events` ORDER BY `event_date` ASC, `id` ASC';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing all events query: ' . $mysqli->error);
		}
		$events = $this->fetchEventRows($stmt);
		$stmt->close();

		if (count($events) === 0)
		{
			return array();
		}

		$eventIds = array();
		foreach ($events as $ev)
		{
			$eventIds[] = (int) $ev['id'];
		}
		$tiersByEvent = $this->getTiersByEventIds($eventIds);
		foreach ($events as &$ev)
		{
			$evId = (int) $ev['id'];
			$ev['tiers'] = isset($tiersByEvent[$evId]) ? $tiersByEvent[$evId] : array();
		}
		unset($ev);

		return $events;
	}

	/**
	 * Atomically move seats from held_quota -> sold_quota guarded by held_quota >= ?.
	 */
	public function decrementTierHeldAndIncrementSold(int $tierId, int $qty): bool
	{
		if ($qty <= 0)
		{
			return false;
		}
		$mysqli = $this->getMysqli();
		$sql = 'UPDATE `core_ticket_tiers` '
			. 'SET `held_quota` = `held_quota` - ?, `sold_quota` = `sold_quota` + ? '
			. 'WHERE `id` = ? AND `held_quota` >= ?';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing held->sold transfer: ' . $mysqli->error);
		}
		$stmt->bind_param('iiii', $qty, $qty, $tierId, $qty);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing held->sold transfer: ' . $err);
		}
		$ok = ($stmt->affected_rows === 1);
		$stmt->close();

		return $ok;
	}

	public function incrementTierSoldQuota(int $tierId, int $qty): bool
	{
		if ($qty <= 0)
		{
			return false;
		}
		$mysqli = $this->getMysqli();
		$sql = 'UPDATE `core_ticket_tiers` SET `sold_quota` = `sold_quota` + ? WHERE `id` = ?';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing sold_quota increment: ' . $mysqli->error);
		}
		$stmt->bind_param('ii', $qty, $tierId);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing sold_quota increment: ' . $err);
		}
		$ok = ($stmt->affected_rows === 1);
		$stmt->close();

		return $ok;
	}

	public function markOrderPaidPendingFulfillment(int $orderId, string $paidAt, ?string $chargeId = null): bool
	{
		$mysqli = $this->getMysqli();
		$sql = "UPDATE `core_orders` "
			. "SET `status` = 'PAID_PENDING_FULFILLMENT', "
			. "`paid_at` = COALESCE(`paid_at`, ?), "
			. "`payment_charge_id` = COALESCE(NULLIF(`payment_charge_id`, ''), ?) "
			. "WHERE `id` = ?";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing PAID_PENDING_FULFILLMENT update: ' . $mysqli->error);
		}
		$chargeVal = ($chargeId !== null && $chargeId !== '') ? $chargeId : null;
		$stmt->bind_param('ssi', $paidAt, $chargeVal, $orderId);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing PAID_PENDING_FULFILLMENT update: ' . $err);
		}
		$ok = ($stmt->affected_rows >= 0);
		$stmt->close();

		return $ok;
	}

	public function markOrderLateConflict(int $orderId, string $paidAt, ?string $chargeId = null): bool
	{
		$mysqli = $this->getMysqli();
		$sql = "UPDATE `core_orders` "
			. "SET `status` = 'PAID_LATE_CONFLICT', "
			. "`paid_at` = COALESCE(`paid_at`, ?), "
			. "`payment_charge_id` = COALESCE(NULLIF(`payment_charge_id`, ''), ?) "
			. "WHERE `id` = ?";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing PAID_LATE_CONFLICT update: ' . $mysqli->error);
		}
		$chargeVal = ($chargeId !== null && $chargeId !== '') ? $chargeId : null;
		$stmt->bind_param('ssi', $paidAt, $chargeVal, $orderId);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing PAID_LATE_CONFLICT update: ' . $err);
		}
		$ok = ($stmt->affected_rows >= 0);
		$stmt->close();

		return $ok;
	}

	public function markOrderPaidFulfilled(int $orderId, int $issuedCount, string $paidAt): bool
	{
		$mysqli = $this->getMysqli();
		$sql = "UPDATE `core_orders` "
			. "SET `status` = 'PAID', `issued_ticket_count` = ?, `paid_at` = COALESCE(`paid_at`, ?) "
			. "WHERE `id` = ?";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing PAID update: ' . $mysqli->error);
		}
		$stmt->bind_param('isi', $issuedCount, $paidAt, $orderId);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing PAID update: ' . $err);
		}
		$ok = ($stmt->affected_rows >= 0);
		$stmt->close();

		return $ok;
	}

	public function getProcessedWebhookByKey(string $idempotencyKey): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT `id`, `idempotency_key`, `source_service`, `event_type`, `charge_id`, '
			. '`order_code`, `correlation_id`, `processing_result`, `received_at` '
			. 'FROM `core_processed_webhooks` WHERE `idempotency_key` = ? LIMIT 1';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing processed webhook lookup: ' . $mysqli->error);
		}
		$stmt->bind_param('s', $idempotencyKey);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing processed webhook lookup: ' . $err);
		}
		$stmt->store_result();
		$id = 0;
		$key = '';
		$source = '';
		$eventType = '';
		$chargeId = null;
		$orderCode = null;
		$corrId = null;
		$result = '';
		$receivedAt = '';
		$stmt->bind_result($id, $key, $source, $eventType, $chargeId, $orderCode, $corrId, $result, $receivedAt);

		$row = null;
		if ($stmt->fetch())
		{
			$row = array(
				'id' => (int) $id,
				'idempotency_key' => (string) $key,
				'source_service' => (string) $source,
				'event_type' => (string) $eventType,
				'charge_id' => $chargeId !== null ? (string) $chargeId : null,
				'order_code' => $orderCode !== null ? (string) $orderCode : null,
				'correlation_id' => $corrId !== null ? (string) $corrId : null,
				'processing_result' => (string) $result,
				'received_at' => (string) $receivedAt,
			);
		}
		$stmt->close();

		return $row;
	}

	/**
	 * Insert processed webhook idempotency record. Returns false on duplicate errno 1062.
	 */
	public function insertProcessedWebhook(array $data): bool
	{
		$mysqli = $this->getMysqli();
		$sql = 'INSERT INTO `core_processed_webhooks` '
			. '(`idempotency_key`, `source_service`, `event_type`, `charge_id`, `order_code`, `correlation_id`, `processing_result`) '
			. 'VALUES (?, ?, ?, ?, ?, ?, ?)';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing core_processed_webhooks insert: ' . $mysqli->error);
		}

		$idempKey = substr((string) $data['idempotency_key'], 0, 128);
		$source = substr((string) ($data['source_service'] ?? 'SYNCPAY'), 0, 32);
		$eventType = substr((string) $data['event_type'], 0, 48);
		$chargeId = (isset($data['charge_id']) && $data['charge_id'] !== '') ? substr((string) $data['charge_id'], 0, 64) : null;
		$orderCode = (isset($data['order_code']) && $data['order_code'] !== '') ? substr((string) $data['order_code'], 0, 64) : null;
		$corrId = (isset($data['correlation_id']) && $data['correlation_id'] !== '') ? substr((string) $data['correlation_id'], 0, 64) : null;
		$result = substr((string) ($data['processing_result'] ?? 'processed'), 0, 48);

		$stmt->bind_param('sssssss', $idempKey, $source, $eventType, $chargeId, $orderCode, $corrId, $result);
		if ( ! $stmt->execute())
		{
			$errno = (int) $stmt->errno;
			$err = $stmt->error;
			$stmt->close();
			if ($errno === 1062)
			{
				return false;
			}
			throw new RuntimeException('Failed inserting core_processed_webhooks row: ' . $err, $errno);
		}
		$stmt->close();

		return true;
	}

	/**
	 * Aggregate KPI summary strictly from core_* tables.
	 */
	public function getSummaryMetrics(): array
	{
		$mysqli = $this->getMysqli();
		$summary = array(
			'events_total' => 0,
			'events_published' => 0,
			'total_quota' => 0,
			'held_quota' => 0,
			'sold_quota' => 0,
			'orders_total' => 0,
			'orders_held' => 0,
			'orders_paid' => 0,
			'orders_pending_fulfillment' => 0,
			'orders_late_conflict' => 0,
			'orders_expired' => 0,
			'orders_cancelled' => 0,
			'gross_revenue_idr' => 0,
		);

		$res = $mysqli->query('SELECT `status`, COUNT(*) AS `cnt` FROM `core_events` GROUP BY `status`');
		if ($res)
		{
			while ($row = $res->fetch_assoc())
			{
				$cnt = (int) $row['cnt'];
				$summary['events_total'] += $cnt;
				if ($row['status'] === 'PUBLISHED')
				{
					$summary['events_published'] = $cnt;
				}
			}
			$res->free();
		}

		$res = $mysqli->query('SELECT COALESCE(SUM(`total_quota`),0) AS `tq`, COALESCE(SUM(`held_quota`),0) AS `hq`, COALESCE(SUM(`sold_quota`),0) AS `sq` FROM `core_ticket_tiers`');
		if ($res)
		{
			if ($row = $res->fetch_assoc())
			{
				$summary['total_quota'] = (int) $row['tq'];
				$summary['held_quota'] = (int) $row['hq'];
				$summary['sold_quota'] = (int) $row['sq'];
			}
			$res->free();
		}

		$res = $mysqli->query('SELECT `status`, COUNT(*) AS `cnt`, COALESCE(SUM(`total_amount_idr`),0) AS `amt` FROM `core_orders` GROUP BY `status`');
		if ($res)
		{
			while ($row = $res->fetch_assoc())
			{
				$cnt = (int) $row['cnt'];
				$summary['orders_total'] += $cnt;
				switch ($row['status'])
				{
					case 'HELD':
						$summary['orders_held'] = $cnt;
						break;
					case 'PAID':
						$summary['orders_paid'] = $cnt;
						$summary['gross_revenue_idr'] += (int) $row['amt'];
						break;
					case 'PAID_PENDING_FULFILLMENT':
						$summary['orders_pending_fulfillment'] = $cnt;
						$summary['gross_revenue_idr'] += (int) $row['amt'];
						break;
					case 'PAID_LATE_CONFLICT':
						$summary['orders_late_conflict'] = $cnt;
						break;
					case 'EXPIRED':
						$summary['orders_expired'] = $cnt;
						break;
					case 'CANCELLED':
						$summary['orders_cancelled'] = $cnt;
						break;
				}
			}
			$res->free();
		}

		return $summary;
	}

	/**
	 * Fetch a staff user account strictly from core_staff_users by username.
	 */
	public function getStaffByUsername(string $username): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT `id`, `username`, `full_name`, `password_hash`, `role`, `is_active`, `created_at` '
			. 'FROM `core_staff_users` WHERE `username` = ? LIMIT 1';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing staff lookup query: ' . $mysqli->error);
		}
		$stmt->bind_param('s', $username);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing staff lookup query: ' . $err);
		}
		$stmt->store_result();
		$id = 0;
		$uname = '';
		$fullName = '';
		$passwordHash = '';
		$role = '';
		$isActive = 0;
		$createdAt = '';
		$stmt->bind_result($id, $uname, $fullName, $passwordHash, $role, $isActive, $createdAt);

		$row = null;
		if ($stmt->fetch())
		{
			$row = array(
				'id' => (int) $id,
				'username' => (string) $uname,
				'full_name' => (string) $fullName,
				'password_hash' => (string) $passwordHash,
				'role' => (string) $role,
				'is_active' => (int) $isActive,
				'created_at' => (string) $createdAt,
			);
		}
		$stmt->close();

		return $row;
	}

	/**
	 * Create a new event row in core_events.
	 *
	 * @throws RuntimeException with code 1062 on duplicate slug
	 */
	public function createEvent(array $data): array
	{
		$mysqli = $this->getMysqli();
		$sql = 'INSERT INTO `core_events` '
			. '(`slug`, `title`, `venue`, `event_date`, `description`, `banner_theme`, `status`) '
			. 'VALUES (?, ?, ?, ?, ?, ?, ?)';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing core_events insert: ' . $mysqli->error);
		}

		$slug = (string) $data['slug'];
		$title = (string) $data['title'];
		$venue = (string) $data['venue'];
		$eventDate = (string) $data['event_date'];
		$description = (string) $data['description'];
		$bannerTheme = (string) ($data['banner_theme'] ?? 'cobalt');
		$status = (string) ($data['status'] ?? 'PUBLISHED');

		$stmt->bind_param('sssssss', $slug, $title, $venue, $eventDate, $description, $bannerTheme, $status);
		if ( ! $stmt->execute())
		{
			$errno = (int) $stmt->errno;
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed inserting core_events row: ' . $err, $errno);
		}
		$insertId = (int) $stmt->insert_id;
		$stmt->close();

		$event = $this->getEventById($insertId);
		if ($event === null)
		{
			throw new RuntimeException('Failed reloading inserted event.');
		}
		$event['tiers'] = array();
		return $event;
	}

	/**
	 * Update event publication status (DRAFT, PUBLISHED, CLOSED).
	 */
	public function updateEventStatus(int $eventId, string $status): bool
	{
		if ( ! in_array($status, array('DRAFT', 'PUBLISHED', 'CLOSED'), true))
		{
			return false;
		}
		$mysqli = $this->getMysqli();
		$sql = 'UPDATE `core_events` SET `status` = ? WHERE `id` = ?';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing event status update: ' . $mysqli->error);
		}
		$stmt->bind_param('si', $status, $eventId);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing event status update: ' . $err);
		}
		$ok = ($stmt->affected_rows >= 0);
		$stmt->close();

		return $ok;
	}

	/**
	 * Create a new ticket tier for an existing event in core_ticket_tiers.
	 */
	public function createTier(array $data): array
	{
		$mysqli = $this->getMysqli();
		$sql = 'INSERT INTO `core_ticket_tiers` '
			. '(`event_id`, `name`, `price_idr`, `total_quota`, `held_quota`, `sold_quota`, `sort_order`) '
			. 'VALUES (?, ?, ?, ?, 0, 0, ?)';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing core_ticket_tiers insert: ' . $mysqli->error);
		}

		$eventId = (int) $data['event_id'];
		$name = (string) $data['name'];
		$priceIdr = max(0, (int) $data['price_idr']);
		$totalQuota = max(1, (int) $data['total_quota']);
		$sortOrder = max(0, min(255, (int) ($data['sort_order'] ?? 1)));

		$stmt->bind_param('isiii', $eventId, $name, $priceIdr, $totalQuota, $sortOrder);
		if ( ! $stmt->execute())
		{
			$errno = (int) $stmt->errno;
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed inserting core_ticket_tiers row: ' . $err, $errno);
		}
		$insertId = (int) $stmt->insert_id;
		$stmt->close();

		$tier = $this->getTierById($insertId);
		if ($tier === null)
		{
			throw new RuntimeException('Failed reloading inserted tier.');
		}
		return $tier;
	}

	/**
	 * Fetch recent orders joined strictly with core_events and core_ticket_tiers.
	 */
	public function getRecentOrders(int $limit = 20): array
	{
		$limit = max(1, min(100, $limit));
		$mysqli = $this->getMysqli();
		$sql = 'SELECT o.`id`, o.`order_code`, o.`correlation_id`, o.`qty`, o.`total_amount_idr`, '
			. 'o.`buyer_name`, o.`buyer_email`, o.`status`, o.`hold_expires_at`, o.`paid_at`, o.`created_at`, '
			. 'e.`title` AS `event_title`, e.`slug` AS `event_slug`, t.`name` AS `tier_name` '
			. 'FROM `core_orders` o '
			. 'INNER JOIN `core_events` e ON e.`id` = o.`event_id` '
			. 'INNER JOIN `core_ticket_tiers` t ON t.`id` = o.`tier_id` '
			. 'ORDER BY o.`id` DESC LIMIT ?';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing recent orders query: ' . $mysqli->error);
		}
		$stmt->bind_param('i', $limit);
		$rows = $this->fetchOrderSummaryRows($stmt);
		$stmt->close();
		return $rows;
	}

	/**
	 * Fetch orders by exact status (e.g. PAID_LATE_CONFLICT) strictly from core_* tables.
	 */
	public function getOrdersByStatus(string $status, int $limit = 20): array
	{
		$limit = max(1, min(100, $limit));
		$mysqli = $this->getMysqli();
		$sql = 'SELECT o.`id`, o.`order_code`, o.`correlation_id`, o.`qty`, o.`total_amount_idr`, '
			. 'o.`buyer_name`, o.`buyer_email`, o.`status`, o.`hold_expires_at`, o.`paid_at`, o.`created_at`, '
			. 'e.`title` AS `event_title`, e.`slug` AS `event_slug`, t.`name` AS `tier_name` '
			. 'FROM `core_orders` o '
			. 'INNER JOIN `core_events` e ON e.`id` = o.`event_id` '
			. 'INNER JOIN `core_ticket_tiers` t ON t.`id` = o.`tier_id` '
			. 'WHERE o.`status` = ? ORDER BY o.`id` DESC LIMIT ?';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing orders-by-status query: ' . $mysqli->error);
		}
		$stmt->bind_param('si', $status, $limit);
		$rows = $this->fetchOrderSummaryRows($stmt);
		$stmt->close();
		return $rows;
	}

	private function fetchOrderSummaryRows(mysqli_stmt $stmt): array
	{
		if ( ! $stmt->execute())
		{
			throw new RuntimeException('Failed executing order summary query: ' . $stmt->error);
		}
		$stmt->store_result();
		$id = 0;
		$orderCode = '';
		$corrId = '';
		$qty = 0;
		$totalAmount = 0;
		$buyerName = '';
		$buyerEmail = '';
		$status = '';
		$holdExpiresAt = '';
		$paidAt = null;
		$createdAt = '';
		$eventTitle = '';
		$eventSlug = '';
		$tierName = '';

		$stmt->bind_result(
			$id,
			$orderCode,
			$corrId,
			$qty,
			$totalAmount,
			$buyerName,
			$buyerEmail,
			$status,
			$holdExpiresAt,
			$paidAt,
			$createdAt,
			$eventTitle,
			$eventSlug,
			$tierName
		);

		$rows = array();
		while ($stmt->fetch())
		{
			$rows[] = array(
				'id' => (int) $id,
				'order_code' => (string) $orderCode,
				'correlation_id' => (string) $corrId,
				'qty' => (int) $qty,
				'total_amount_idr' => (int) $totalAmount,
				'buyer_name' => (string) $buyerName,
				'buyer_email' => (string) $buyerEmail,
				'status' => (string) $status,
				'hold_expires_at' => (string) $holdExpiresAt,
				'paid_at' => $paidAt !== null ? (string) $paidAt : null,
				'created_at' => (string) $createdAt,
				'event_title' => (string) $eventTitle,
				'event_slug' => (string) $eventSlug,
				'tier_name' => (string) $tierName,
			);
		}
		return $rows;
	}

	/**
	 * @param int[] $eventIds
	 * @return array<int,array<int,array>>
	 */
	private function getTiersByEventIds(array $eventIds): array
	{
		$ids = array_values(array_unique(array_map('intval', $eventIds)));
		if (count($ids) === 0)
		{
			return array();
		}

		$mysqli = $this->getMysqli();
		$placeholders = implode(',', array_fill(0, count($ids), '?'));
		$sql = 'SELECT `id`, `event_id`, `name`, `price_idr`, `total_quota`, `held_quota`, `sold_quota`, `sort_order` '
			. "FROM `core_ticket_tiers` WHERE `event_id` IN ({$placeholders}) ORDER BY `sort_order` ASC, `id` ASC";
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing tiers-by-events query: ' . $mysqli->error);
		}
		$types = str_repeat('i', count($ids));
		$stmt->bind_param($types, ...$ids);
		$rows = $this->fetchTierRows($stmt);
		$stmt->close();

		$grouped = array();
		foreach ($rows as $row)
		{
			$evId = (int) $row['event_id'];
			if ( ! isset($grouped[$evId]))
			{
				$grouped[$evId] = array();
			}
			$grouped[$evId][] = $row;
		}

		return $grouped;
	}

	private function orderSelectSql(string $suffix): string
	{
		return 'SELECT `id`, `order_code`, `access_salt`, `correlation_id`, `event_id`, `tier_id`, `qty`, '
			. '`unit_price_idr`, `total_amount_idr`, `buyer_name`, `buyer_email`, `buyer_phone`, '
			. '`payment_charge_id`, `issued_ticket_count`, `status`, `hold_expires_at`, `paid_at`, '
			. '`created_at`, `updated_at` '
			. 'FROM `core_orders` ' . $suffix;
	}

	private function fetchEventRows(mysqli_stmt $stmt): array
	{
		if ( ! $stmt->execute())
		{
			throw new RuntimeException('Failed executing core_events query: ' . $stmt->error);
		}
		$stmt->store_result();
		$id = 0;
		$slug = '';
		$title = '';
		$venue = '';
		$eventDate = '';
		$description = '';
		$bannerTheme = '';
		$status = '';
		$createdAt = '';
		$updatedAt = '';

		$stmt->bind_result(
			$id,
			$slug,
			$title,
			$venue,
			$eventDate,
			$description,
			$bannerTheme,
			$status,
			$createdAt,
			$updatedAt
		);

		$rows = array();
		while ($stmt->fetch())
		{
			$rows[] = array(
				'id' => (int) $id,
				'slug' => (string) $slug,
				'title' => (string) $title,
				'venue' => (string) $venue,
				'event_date' => (string) $eventDate,
				'description' => (string) $description,
				'banner_theme' => (string) $bannerTheme,
				'status' => (string) $status,
				'created_at' => (string) $createdAt,
				'updated_at' => (string) $updatedAt,
			);
		}

		return $rows;
	}

	private function fetchTierRows(mysqli_stmt $stmt): array
	{
		if ( ! $stmt->execute())
		{
			throw new RuntimeException('Failed executing core_ticket_tiers query: ' . $stmt->error);
		}
		$stmt->store_result();
		$id = 0;
		$eventId = 0;
		$name = '';
		$priceIdr = 0;
		$totalQuota = 0;
		$heldQuota = 0;
		$soldQuota = 0;
		$sortOrder = 0;

		$stmt->bind_result(
			$id,
			$eventId,
			$name,
			$priceIdr,
			$totalQuota,
			$heldQuota,
			$soldQuota,
			$sortOrder
		);

		$rows = array();
		while ($stmt->fetch())
		{
			$available = (int) $totalQuota - (int) $heldQuota - (int) $soldQuota;
			$rows[] = array(
				'id' => (int) $id,
				'event_id' => (int) $eventId,
				'name' => (string) $name,
				'price_idr' => (int) $priceIdr,
				'total_quota' => (int) $totalQuota,
				'held_quota' => (int) $heldQuota,
				'sold_quota' => (int) $soldQuota,
				'available_quota' => $available > 0 ? $available : 0,
				'sort_order' => (int) $sortOrder,
			);
		}

		return $rows;
	}

	private function fetchOrderRows(mysqli_stmt $stmt): array
	{
		if ( ! $stmt->execute())
		{
			throw new RuntimeException('Failed executing core_orders query: ' . $stmt->error);
		}
		$stmt->store_result();
		$id = 0;
		$orderCode = '';
		$accessSalt = '';
		$corrId = '';
		$eventId = 0;
		$tierId = 0;
		$qty = 0;
		$unitPrice = 0;
		$totalAmount = 0;
		$buyerName = '';
		$buyerEmail = '';
		$buyerPhone = null;
		$chargeId = null;
		$issuedCount = 0;
		$status = '';
		$holdExpiresAt = '';
		$paidAt = null;
		$createdAt = '';
		$updatedAt = '';

		$stmt->bind_result(
			$id,
			$orderCode,
			$accessSalt,
			$corrId,
			$eventId,
			$tierId,
			$qty,
			$unitPrice,
			$totalAmount,
			$buyerName,
			$buyerEmail,
			$buyerPhone,
			$chargeId,
			$issuedCount,
			$status,
			$holdExpiresAt,
			$paidAt,
			$createdAt,
			$updatedAt
		);

		$rows = array();
		while ($stmt->fetch())
		{
			$rows[] = array(
				'id' => (int) $id,
				'order_code' => (string) $orderCode,
				'access_salt' => (string) $accessSalt,
				'correlation_id' => (string) $corrId,
				'event_id' => (int) $eventId,
				'tier_id' => (int) $tierId,
				'qty' => (int) $qty,
				'unit_price_idr' => (int) $unitPrice,
				'total_amount_idr' => (int) $totalAmount,
				'buyer_name' => (string) $buyerName,
				'buyer_email' => (string) $buyerEmail,
				'buyer_phone' => $buyerPhone !== null ? (string) $buyerPhone : null,
				'payment_charge_id' => $chargeId !== null ? (string) $chargeId : null,
				'issued_ticket_count' => (int) $issuedCount,
				'status' => (string) $status,
				'hold_expires_at' => (string) $holdExpiresAt,
				'paid_at' => $paidAt !== null ? (string) $paidAt : null,
				'created_at' => (string) $createdAt,
				'updated_at' => (string) $updatedAt,
			);
		}

		return $rows;
	}
}
