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
		$sql = 'SELECT e.`id`, e.`slug`, e.`title`, e.`venue`, e.`event_date`, e.`description`, e.`banner_theme`, e.`status`, '
			. 'e.`organizer_id`, o.`name` AS `organizer_name`, o.`slug` AS `organizer_slug`, COALESCE(o.`is_active`, 1) AS `organizer_is_active`, '
			. 'e.`permit_ref`, e.`review_note`, e.`reviewed_by`, e.`reviewed_at`, e.`created_at`, e.`updated_at` '
			. 'FROM `core_events` e '
			. 'LEFT JOIN `core_organizers` o ON o.`id` = e.`organizer_id` '
			. "WHERE e.`status` = 'PUBLISHED' AND (e.`organizer_id` IS NULL OR o.`is_active` = 1) "
			. 'ORDER BY e.`event_date` ASC, e.`id` ASC';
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
		$sql = 'SELECT e.`id`, e.`slug`, e.`title`, e.`venue`, e.`event_date`, e.`description`, e.`banner_theme`, e.`status`, '
			. 'e.`organizer_id`, o.`name` AS `organizer_name`, o.`slug` AS `organizer_slug`, COALESCE(o.`is_active`, 1) AS `organizer_is_active`, '
			. 'e.`permit_ref`, e.`review_note`, e.`reviewed_by`, e.`reviewed_at`, e.`created_at`, e.`updated_at` '
			. 'FROM `core_events` e '
			. 'LEFT JOIN `core_organizers` o ON o.`id` = e.`organizer_id` '
			. "WHERE e.`slug` = ? AND e.`status` = 'PUBLISHED' AND (e.`organizer_id` IS NULL OR o.`is_active` = 1) LIMIT 1";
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
		$sql = 'SELECT e.`id`, e.`slug`, e.`title`, e.`venue`, e.`event_date`, e.`description`, e.`banner_theme`, e.`status`, '
			. 'e.`organizer_id`, o.`name` AS `organizer_name`, o.`slug` AS `organizer_slug`, COALESCE(o.`is_active`, 1) AS `organizer_is_active`, '
			. 'e.`permit_ref`, e.`review_note`, e.`reviewed_by`, e.`reviewed_at`, e.`created_at`, e.`updated_at` '
			. 'FROM `core_events` e '
			. 'LEFT JOIN `core_organizers` o ON o.`id` = e.`organizer_id` '
			. 'WHERE e.`id` = ? LIMIT 1';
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
			. '`unit_price_idr`, `total_amount_idr`, `buyer_name`, `buyer_email`, `buyer_phone`, `delivery_channel`, '
			. '`payment_charge_id`, `issued_ticket_count`, `status`, `hold_expires_at`, `paid_at`) '
			. 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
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
		$deliveryChannel = strtoupper(trim((string) ($data['delivery_channel'] ?? 'EMAIL')));
		if ( ! in_array($deliveryChannel, array('EMAIL', 'WHATSAPP'), true))
		{
			$deliveryChannel = 'EMAIL';
		}
		$paymentChargeId = isset($data['payment_charge_id']) && $data['payment_charge_id'] !== '' ? (string) $data['payment_charge_id'] : null;
		$issuedTicketCount = (int) ($data['issued_ticket_count'] ?? 0);
		$status = (string) ($data['status'] ?? 'HELD');
		$holdExpiresAt = (string) $data['hold_expires_at'];
		$paidAt = isset($data['paid_at']) && $data['paid_at'] !== '' ? (string) $data['paid_at'] : null;

		$stmt->bind_param(
			'sssiiiiisssssisss',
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
			$deliveryChannel,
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
			. 'o.`unit_price_idr`, o.`total_amount_idr`, o.`buyer_name`, o.`buyer_email`, o.`buyer_phone`, o.`delivery_channel`, '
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
		$deliveryChannel = 'EMAIL';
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
			$deliveryChannel,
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
				'delivery_channel' => (string) ($deliveryChannel ?: 'EMAIL'),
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
	 * Optional $organizerId scopes results strictly to a single organizer.
	 */
	public function getAllEventsWithTiers(?int $organizerId = null): array
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT e.`id`, e.`slug`, e.`title`, e.`venue`, e.`event_date`, e.`description`, e.`banner_theme`, e.`status`, '
			. 'e.`organizer_id`, o.`name` AS `organizer_name`, o.`slug` AS `organizer_slug`, COALESCE(o.`is_active`, 1) AS `organizer_is_active`, '
			. 'e.`permit_ref`, e.`review_note`, e.`reviewed_by`, e.`reviewed_at`, e.`created_at`, e.`updated_at` '
			. 'FROM `core_events` e '
			. 'LEFT JOIN `core_organizers` o ON o.`id` = e.`organizer_id` ';
		if ($organizerId !== null && $organizerId > 0)
		{
			$sql .= 'WHERE e.`organizer_id` = ? ';
		}
		$sql .= 'ORDER BY e.`event_date` ASC, e.`id` ASC';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing all events query: ' . $mysqli->error);
		}
		if ($organizerId !== null && $organizerId > 0)
		{
			$stmt->bind_param('i', $organizerId);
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
	 * Optional $organizerId scopes metrics strictly to one organizer.
	 */
	public function getSummaryMetrics(?int $organizerId = null): array
	{
		$mysqli = $this->getMysqli();
		$scoped = ($organizerId !== null && $organizerId > 0);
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

		$sqlEv = $scoped
			? 'SELECT `status`, COUNT(*) AS `cnt` FROM `core_events` WHERE `organizer_id` = ? GROUP BY `status`'
			: 'SELECT `status`, COUNT(*) AS `cnt` FROM `core_events` GROUP BY `status`';
		$stmt = $mysqli->prepare($sqlEv);
		if ($stmt !== false)
		{
			if ($scoped)
			{
				$stmt->bind_param('i', $organizerId);
			}
			if ( ! $stmt->execute())
			{
				$err = $stmt->error;
				$stmt->close();
				throw new RuntimeException('Failed executing events summary query: ' . $err);
			}
			$stmt->store_result();
			$st = '';
			$cnt = 0;
			$stmt->bind_result($st, $cnt);
			while ($stmt->fetch())
			{
				$c = (int) $cnt;
				$summary['events_total'] += $c;
				if ($st === 'PUBLISHED')
				{
					$summary['events_published'] = $c;
				}
			}
			$stmt->close();
		}

		$sqlTier = $scoped
			? 'SELECT COALESCE(SUM(t.`total_quota`),0), COALESCE(SUM(t.`held_quota`),0), COALESCE(SUM(t.`sold_quota`),0) '
				. 'FROM `core_ticket_tiers` t INNER JOIN `core_events` e ON e.`id` = t.`event_id` WHERE e.`organizer_id` = ?'
			: 'SELECT COALESCE(SUM(`total_quota`),0), COALESCE(SUM(`held_quota`),0), COALESCE(SUM(`sold_quota`),0) FROM `core_ticket_tiers`';
		$stmt = $mysqli->prepare($sqlTier);
		if ($stmt !== false)
		{
			if ($scoped)
			{
				$stmt->bind_param('i', $organizerId);
			}
			if ( ! $stmt->execute())
			{
				$err = $stmt->error;
				$stmt->close();
				throw new RuntimeException('Failed executing tiers summary query: ' . $err);
			}
			$stmt->store_result();
			$tq = 0;
			$hq = 0;
			$sq = 0;
			$stmt->bind_result($tq, $hq, $sq);
			if ($stmt->fetch())
			{
				$summary['total_quota'] = (int) $tq;
				$summary['held_quota'] = (int) $hq;
				$summary['sold_quota'] = (int) $sq;
			}
			$stmt->close();
		}

		$sqlOrd = $scoped
			? 'SELECT o.`status`, COUNT(*), COALESCE(SUM(o.`total_amount_idr`),0) '
				. 'FROM `core_orders` o INNER JOIN `core_events` e ON e.`id` = o.`event_id` WHERE e.`organizer_id` = ? GROUP BY o.`status`'
			: 'SELECT `status`, COUNT(*), COALESCE(SUM(`total_amount_idr`),0) FROM `core_orders` GROUP BY `status`';
		$stmt = $mysqli->prepare($sqlOrd);
		if ($stmt !== false)
		{
			if ($scoped)
			{
				$stmt->bind_param('i', $organizerId);
			}
			if ( ! $stmt->execute())
			{
				$err = $stmt->error;
				$stmt->close();
				throw new RuntimeException('Failed executing orders summary query: ' . $err);
			}
			$stmt->store_result();
			$st = '';
			$cnt = 0;
			$amt = 0;
			$stmt->bind_result($st, $cnt, $amt);
			while ($stmt->fetch())
			{
				$c = (int) $cnt;
				$summary['orders_total'] += $c;
				switch ($st)
				{
					case 'HELD':
						$summary['orders_held'] = $c;
						break;
					case 'PAID':
						$summary['orders_paid'] = $c;
						$summary['gross_revenue_idr'] += (int) $amt;
						break;
					case 'PAID_PENDING_FULFILLMENT':
						$summary['orders_pending_fulfillment'] = $c;
						$summary['gross_revenue_idr'] += (int) $amt;
						break;
					case 'PAID_LATE_CONFLICT':
						$summary['orders_late_conflict'] = $c;
						break;
					case 'EXPIRED':
						$summary['orders_expired'] = $c;
						break;
					case 'CANCELLED':
						$summary['orders_cancelled'] = $c;
						break;
				}
			}
			$stmt->close();
		}

		return $summary;
	}

	/**
	 * Per-event ticket sales and gross revenue strictly from core_* tables.
	 * Counts PAID and PAID_PENDING_FULFILLMENT orders (matching getSummaryMetrics()).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function getRevenueByEvent(?int $organizerId = null): array
	{
		$mysqli = $this->getMysqli();
		$scoped = ($organizerId !== null && $organizerId > 0);
		$rowsById = array();

		$sqlEvents = 'SELECT e.`id`, e.`slug`, e.`title`, e.`status`, e.`organizer_id`, o.`name` AS `organizer_name`, '
			. 'COALESCE(SUM(t.`total_quota`), 0) AS `total_quota`, '
			. 'COALESCE(SUM(t.`held_quota`), 0) AS `held_quota`, '
			. 'COALESCE(SUM(t.`sold_quota`), 0) AS `sold_quota` '
			. 'FROM `core_events` e '
			. 'LEFT JOIN `core_organizers` o ON o.`id` = e.`organizer_id` '
			. 'LEFT JOIN `core_ticket_tiers` t ON t.`event_id` = e.`id` ';
		if ($scoped)
		{
			$sqlEvents .= 'WHERE e.`organizer_id` = ? ';
		}
		$sqlEvents .= 'GROUP BY e.`id`, e.`slug`, e.`title`, e.`status`, e.`organizer_id`, o.`name` '
			. 'ORDER BY e.`event_date` ASC, e.`id` ASC';
		$stmtEv = $mysqli->prepare($sqlEvents);
		if ($stmtEv !== false)
		{
			if ($scoped)
			{
				$stmtEv->bind_param('i', $organizerId);
			}
			if ( ! $stmtEv->execute())
			{
				$err = $stmtEv->error;
				$stmtEv->close();
				throw new RuntimeException('Failed executing revenue events query: ' . $err);
			}
			$stmtEv->store_result();
			$evId = 0;
			$slug = '';
			$title = '';
			$status = '';
			$orgId = null;
			$orgName = null;
			$tq = 0;
			$hq = 0;
			$sq = 0;
			$stmtEv->bind_result($evId, $slug, $title, $status, $orgId, $orgName, $tq, $hq, $sq);
			while ($stmtEv->fetch())
			{
				$id = (int) $evId;
				$rowsById[$id] = array(
					'event_id' => $id,
					'slug' => (string) $slug,
					'title' => (string) $title,
					'status' => (string) $status,
					'organizer_id' => $orgId !== null ? (int) $orgId : null,
					'organizer_name' => $orgName !== null ? (string) $orgName : null,
					'total_quota' => (int) $tq,
					'held_quota' => (int) $hq,
					'sold_quota' => (int) $sq,
					'paid_orders' => 0,
					'gross_revenue_idr' => 0,
				);
			}
			$stmtEv->close();
		}

		$sqlOrders = "SELECT ord.`event_id`, COUNT(*), COALESCE(SUM(ord.`total_amount_idr`), 0) "
			. "FROM `core_orders` ord "
			. "INNER JOIN `core_events` e ON e.`id` = ord.`event_id` "
			. "WHERE ord.`status` IN ('PAID', 'PAID_PENDING_FULFILLMENT') ";
		if ($scoped)
		{
			$sqlOrders .= 'AND e.`organizer_id` = ? ';
		}
		$sqlOrders .= 'GROUP BY ord.`event_id`';
		$stmtOrd = $mysqli->prepare($sqlOrders);
		if ($stmtOrd !== false)
		{
			if ($scoped)
			{
				$stmtOrd->bind_param('i', $organizerId);
			}
			if ( ! $stmtOrd->execute())
			{
				$err = $stmtOrd->error;
				$stmtOrd->close();
				throw new RuntimeException('Failed executing revenue orders query: ' . $err);
			}
			$stmtOrd->store_result();
			$oEvId = 0;
			$paidCnt = 0;
			$grossAmt = 0;
			$stmtOrd->bind_result($oEvId, $paidCnt, $grossAmt);
			while ($stmtOrd->fetch())
			{
				$evId = (int) $oEvId;
				if (isset($rowsById[$evId]))
				{
					$rowsById[$evId]['paid_orders'] = (int) $paidCnt;
					$rowsById[$evId]['gross_revenue_idr'] = (int) $grossAmt;
				}
			}
			$stmtOrd->close();
		}

		return array_values($rowsById);
	}

	/**
	 * Fetch a staff user account strictly from core_staff_users by username.
	 */
	public function getStaffByUsername(string $username): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT s.`id`, s.`username`, s.`full_name`, s.`password_hash`, s.`role`, '
			. 's.`organizer_id`, o.`name` AS `organizer_name`, o.`is_active` AS `organizer_is_active`, s.`is_active`, s.`created_at` '
			. 'FROM `core_staff_users` s '
			. 'LEFT JOIN `core_organizers` o ON o.`id` = s.`organizer_id` '
			. 'WHERE s.`username` = ? LIMIT 1';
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
		$organizerId = null;
		$organizerName = null;
		$organizerIsActive = null;
		$isActive = 0;
		$createdAt = '';
		$stmt->bind_result($id, $uname, $fullName, $passwordHash, $role, $organizerId, $organizerName, $organizerIsActive, $isActive, $createdAt);

		$row = null;
		if ($stmt->fetch())
		{
			$row = array(
				'id' => (int) $id,
				'username' => (string) $uname,
				'full_name' => (string) $fullName,
				'password_hash' => (string) $passwordHash,
				'role' => (string) $role,
				'organizer_id' => $organizerId !== null ? (int) $organizerId : null,
				'organizer_name' => $organizerName !== null ? (string) $organizerName : null,
				'organizer_is_active' => $organizerIsActive !== null ? (int) $organizerIsActive : 1,
				'is_active' => (int) $isActive,
				'created_at' => (string) $createdAt,
			);
		}
		$stmt->close();

		return $row;
	}

	/**
	 * Fetch all organizers with event and staff counts.
	 */
	public function getAllOrganizersWithStats(): array
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT o.`id`, o.`slug`, o.`name`, o.`contact_email`, o.`phone`, o.`description`, o.`is_active`, o.`created_at`, '
			. '(SELECT COUNT(*) FROM `core_events` e WHERE e.`organizer_id` = o.`id`) AS `event_count`, '
			. '(SELECT COUNT(*) FROM `core_staff_users` s WHERE s.`organizer_id` = o.`id`) AS `staff_count` '
			. 'FROM `core_organizers` o ORDER BY o.`name` ASC, o.`id` ASC';
		$res = $mysqli->query($sql);
		if ( ! $res)
		{
			throw new RuntimeException('Failed loading organizers: ' . $mysqli->error);
		}
		$rows = array();
		while ($row = $res->fetch_assoc())
		{
			$rows[] = array(
				'id' => (int) $row['id'],
				'slug' => (string) $row['slug'],
				'name' => (string) $row['name'],
				'contact_email' => $row['contact_email'] !== null ? (string) $row['contact_email'] : '',
				'phone' => $row['phone'] !== null ? (string) $row['phone'] : '',
				'description' => $row['description'] !== null ? (string) $row['description'] : '',
				'is_active' => (int) $row['is_active'],
				'created_at' => (string) $row['created_at'],
				'event_count' => (int) $row['event_count'],
				'staff_count' => (int) $row['staff_count'],
			);
		}
		$res->free();
		return $rows;
	}

	public function getOrganizerById(int $organizerId): ?array
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT `id`, `slug`, `name`, `contact_email`, `phone`, `description`, `is_active`, `created_at` '
			. 'FROM `core_organizers` WHERE `id` = ? LIMIT 1';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing organizer lookup: ' . $mysqli->error);
		}
		$stmt->bind_param('i', $organizerId);
		if ( ! $stmt->execute())
		{
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed executing organizer lookup: ' . $err);
		}
		$stmt->store_result();
		$id = 0;
		$slug = '';
		$name = '';
		$email = null;
		$phone = null;
		$desc = null;
		$active = 0;
		$createdAt = '';
		$stmt->bind_result($id, $slug, $name, $email, $phone, $desc, $active, $createdAt);
		$row = null;
		if ($stmt->fetch())
		{
			$row = array(
				'id' => (int) $id,
				'slug' => (string) $slug,
				'name' => (string) $name,
				'contact_email' => $email !== null ? (string) $email : '',
				'phone' => $phone !== null ? (string) $phone : '',
				'description' => $desc !== null ? (string) $desc : '',
				'is_active' => (int) $active,
				'created_at' => (string) $createdAt,
			);
		}
		$stmt->close();
		return $row;
	}

	/**
	 * @throws RuntimeException with code 1062 on duplicate slug
	 */
	public function createOrganizer(array $data): array
	{
		$mysqli = $this->getMysqli();
		$sql = 'INSERT INTO `core_organizers` (`slug`, `name`, `contact_email`, `phone`, `description`, `is_active`) '
			. 'VALUES (?, ?, ?, ?, ?, ?)';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing core_organizers insert: ' . $mysqli->error);
		}
		$slug = (string) $data['slug'];
		$name = (string) $data['name'];
		$email = (isset($data['contact_email']) && $data['contact_email'] !== '') ? (string) $data['contact_email'] : null;
		$phone = (isset($data['phone']) && $data['phone'] !== '') ? (string) $data['phone'] : null;
		$desc = (isset($data['description']) && $data['description'] !== '') ? (string) $data['description'] : null;
		$isActive = isset($data['is_active']) ? ((int) $data['is_active'] ? 1 : 0) : 1;
		$stmt->bind_param('sssssi', $slug, $name, $email, $phone, $desc, $isActive);
		if ( ! $stmt->execute())
		{
			$errno = (int) $stmt->errno;
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed inserting core_organizers row: ' . $err, $errno);
		}
		$newId = (int) $stmt->insert_id;
		$stmt->close();
		$org = $this->getOrganizerById($newId);
		if ($org === null)
		{
			throw new RuntimeException('Failed reloading inserted organizer.');
		}
		return $org;
	}

	public function updateOrganizerStatus(int $organizerId, int $isActive): bool
	{
		$mysqli = $this->getMysqli();
		$flag = $isActive ? 1 : 0;
		$stmt = $mysqli->prepare('UPDATE `core_organizers` SET `is_active` = ? WHERE `id` = ?');
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing organizer status update: ' . $mysqli->error);
		}
		$stmt->bind_param('ii', $flag, $organizerId);
		$ok = $stmt->execute();
		$stmt->close();
		return $ok;
	}

	/**
	 * Fetch all staff accounts (excluding password hashes) joined with organizer name.
	 */
	public function getAllStaffUsers(): array
	{
		$mysqli = $this->getMysqli();
		$sql = 'SELECT s.`id`, s.`username`, s.`full_name`, s.`role`, s.`organizer_id`, '
			. 'o.`name` AS `organizer_name`, s.`is_active`, s.`created_at` '
			. 'FROM `core_staff_users` s '
			. 'LEFT JOIN `core_organizers` o ON o.`id` = s.`organizer_id` '
			. 'ORDER BY s.`role` ASC, s.`username` ASC';
		$res = $mysqli->query($sql);
		if ( ! $res)
		{
			throw new RuntimeException('Failed loading staff list: ' . $mysqli->error);
		}
		$rows = array();
		while ($row = $res->fetch_assoc())
		{
			$rows[] = array(
				'id' => (int) $row['id'],
				'username' => (string) $row['username'],
				'full_name' => (string) $row['full_name'],
				'role' => (string) $row['role'],
				'organizer_id' => $row['organizer_id'] !== null ? (int) $row['organizer_id'] : null,
				'organizer_name' => $row['organizer_name'] !== null ? (string) $row['organizer_name'] : null,
				'is_active' => (int) $row['is_active'],
				'created_at' => (string) $row['created_at'],
			);
		}
		$res->free();
		return $rows;
	}

	/**
	 * Create a staff account (ADMIN, ORGANIZER, or GATE).
	 *
	 * @throws RuntimeException with code 1062 on duplicate username
	 */
	public function createStaffUser(array $data): array
	{
		$mysqli = $this->getMysqli();
		$sql = 'INSERT INTO `core_staff_users` (`username`, `full_name`, `password_hash`, `role`, `organizer_id`, `is_active`) '
			. 'VALUES (?, ?, ?, ?, ?, ?)';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing staff insert: ' . $mysqli->error);
		}
		$username = (string) $data['username'];
		$fullName = (string) $data['full_name'];
		$passwordHash = (string) $data['password_hash'];
		$role = (string) $data['role'];
		$organizerId = (isset($data['organizer_id']) && (int) $data['organizer_id'] > 0) ? (int) $data['organizer_id'] : null;
		$isActive = isset($data['is_active']) ? ((int) $data['is_active'] ? 1 : 0) : 1;
		$stmt->bind_param('ssssii', $username, $fullName, $passwordHash, $role, $organizerId, $isActive);
		if ( ! $stmt->execute())
		{
			$errno = (int) $stmt->errno;
			$err = $stmt->error;
			$stmt->close();
			throw new RuntimeException('Failed inserting staff user: ' . $err, $errno);
		}
		$stmt->close();
		$created = $this->getStaffByUsername($username);
		if ($created === null)
		{
			throw new RuntimeException('Failed reloading created staff user.');
		}
		unset($created['password_hash']);
		return $created;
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
			. '(`slug`, `title`, `venue`, `event_date`, `description`, `banner_theme`, `status`, `organizer_id`, `permit_ref`) '
			. 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)';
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
		$organizerId = (isset($data['organizer_id']) && (int) $data['organizer_id'] > 0) ? (int) $data['organizer_id'] : null;
		$permitRef = (isset($data['permit_ref']) && trim((string) $data['permit_ref']) !== '') ? substr(trim((string) $data['permit_ref']), 0, 120) : null;

		$stmt->bind_param('sssssssis', $slug, $title, $venue, $eventDate, $description, $bannerTheme, $status, $organizerId, $permitRef);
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
	 * Update event publication / review status and optional curation audit fields.
	 */
	public function updateEventStatus(int $eventId, string $status, ?array $reviewMeta = null): bool
	{
		if ( ! in_array($status, array('PENDING_REVIEW', 'DRAFT', 'PUBLISHED', 'REJECTED', 'CLOSED'), true))
		{
			return false;
		}
		$mysqli = $this->getMysqli();
		if (is_array($reviewMeta))
		{
			$sql = 'UPDATE `core_events` SET `status` = ?, `review_note` = ?, `reviewed_by` = ?, `reviewed_at` = ? WHERE `id` = ?';
			$stmt = $mysqli->prepare($sql);
			if ($stmt === false)
			{
				throw new RuntimeException('Failed preparing event review update: ' . $mysqli->error);
			}
			$note = (isset($reviewMeta['review_note']) && trim((string) $reviewMeta['review_note']) !== '')
				? substr(trim((string) $reviewMeta['review_note']), 0, 500)
				: null;
			$reviewedBy = (isset($reviewMeta['reviewed_by']) && (int) $reviewMeta['reviewed_by'] > 0) ? (int) $reviewMeta['reviewed_by'] : null;
			$reviewedAt = isset($reviewMeta['reviewed_at']) ? (string) $reviewMeta['reviewed_at'] : date('Y-m-d H:i:s');
			$stmt->bind_param('ssisi', $status, $note, $reviewedBy, $reviewedAt, $eventId);
		}
		else
		{
			$sql = 'UPDATE `core_events` SET `status` = ? WHERE `id` = ?';
			$stmt = $mysqli->prepare($sql);
			if ($stmt === false)
			{
				throw new RuntimeException('Failed preparing event status update: ' . $mysqli->error);
			}
			$stmt->bind_param('si', $status, $eventId);
		}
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
	 * Optional $organizerId scopes orders strictly to one organizer.
	 */
	public function getRecentOrders(int $limit = 20, ?int $organizerId = null): array
	{
		$limit = max(1, min(100, $limit));
		$scoped = ($organizerId !== null && $organizerId > 0);
		$mysqli = $this->getMysqli();
		$sql = 'SELECT o.`id`, o.`order_code`, o.`correlation_id`, o.`qty`, o.`total_amount_idr`, '
			. 'o.`buyer_name`, o.`buyer_email`, o.`status`, o.`hold_expires_at`, o.`paid_at`, o.`created_at`, '
			. 'e.`title` AS `event_title`, e.`slug` AS `event_slug`, t.`name` AS `tier_name` '
			. 'FROM `core_orders` o '
			. 'INNER JOIN `core_events` e ON e.`id` = o.`event_id` '
			. 'INNER JOIN `core_ticket_tiers` t ON t.`id` = o.`tier_id` ';
		if ($scoped)
		{
			$sql .= 'WHERE e.`organizer_id` = ? ';
		}
		$sql .= 'ORDER BY o.`id` DESC LIMIT ?';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing recent orders query: ' . $mysqli->error);
		}
		if ($scoped)
		{
			$stmt->bind_param('ii', $organizerId, $limit);
		}
		else
		{
			$stmt->bind_param('i', $limit);
		}
		$rows = $this->fetchOrderSummaryRows($stmt);
		$stmt->close();
		return $rows;
	}

	/**
	 * Fetch orders by exact status (e.g. PAID_LATE_CONFLICT) strictly from core_* tables.
	 * Optional $organizerId scopes orders strictly to one organizer.
	 */
	public function getOrdersByStatus(string $status, int $limit = 20, ?int $organizerId = null): array
	{
		$limit = max(1, min(100, $limit));
		$scoped = ($organizerId !== null && $organizerId > 0);
		$mysqli = $this->getMysqli();
		$sql = 'SELECT o.`id`, o.`order_code`, o.`correlation_id`, o.`qty`, o.`total_amount_idr`, '
			. 'o.`buyer_name`, o.`buyer_email`, o.`status`, o.`hold_expires_at`, o.`paid_at`, o.`created_at`, '
			. 'e.`title` AS `event_title`, e.`slug` AS `event_slug`, t.`name` AS `tier_name` '
			. 'FROM `core_orders` o '
			. 'INNER JOIN `core_events` e ON e.`id` = o.`event_id` '
			. 'INNER JOIN `core_ticket_tiers` t ON t.`id` = o.`tier_id` '
			. 'WHERE o.`status` = ? ';
		if ($scoped)
		{
			$sql .= 'AND e.`organizer_id` = ? ';
		}
		$sql .= 'ORDER BY o.`id` DESC LIMIT ?';
		$stmt = $mysqli->prepare($sql);
		if ($stmt === false)
		{
			throw new RuntimeException('Failed preparing orders-by-status query: ' . $mysqli->error);
		}
		if ($scoped)
		{
			$stmt->bind_param('sii', $status, $organizerId, $limit);
		}
		else
		{
			$stmt->bind_param('si', $status, $limit);
		}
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
			. '`unit_price_idr`, `total_amount_idr`, `buyer_name`, `buyer_email`, `buyer_phone`, `delivery_channel`, '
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
		$organizerId = null;
		$organizerName = null;
		$organizerSlug = null;
		$organizerIsActive = 1;
		$permitRef = null;
		$reviewNote = null;
		$reviewedBy = null;
		$reviewedAt = null;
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
			$organizerId,
			$organizerName,
			$organizerSlug,
			$organizerIsActive,
			$permitRef,
			$reviewNote,
			$reviewedBy,
			$reviewedAt,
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
				'organizer_id' => $organizerId !== null ? (int) $organizerId : null,
				'organizer_name' => $organizerName !== null ? (string) $organizerName : null,
				'organizer_slug' => $organizerSlug !== null ? (string) $organizerSlug : null,
				'organizer_is_active' => (int) $organizerIsActive,
				'permit_ref' => $permitRef !== null ? (string) $permitRef : '',
				'review_note' => $reviewNote !== null ? (string) $reviewNote : '',
				'reviewed_by' => $reviewedBy !== null ? (int) $reviewedBy : null,
				'reviewed_at' => $reviewedAt !== null ? (string) $reviewedAt : null,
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
		$deliveryChannel = 'EMAIL';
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
			$deliveryChannel,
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
				'delivery_channel' => (string) ($deliveryChannel ?: 'EMAIL'),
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
