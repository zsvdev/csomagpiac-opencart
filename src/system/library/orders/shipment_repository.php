<?php
/**
 * A rendelések Csomagpiac adatainak tárolása (oc_csomagpiac_shipment).
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Orders;

use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;

class ShipmentRepository {
	private const JSON_FIELDS = ['point', 'packages', 'package_size', 'large_items'];

	public function __construct(private Csomagpiac $csp) {}

	public static function table(): string {
		return DB_PREFIX . 'csomagpiac_shipment';
	}

	public function find(int $order_id): ?Shipment {
		$query = $this->csp->db()->query("SELECT * FROM `" . self::table() . "` WHERE `order_id` = '" . (int)$order_id . "'");

		return $query->num_rows ? new Shipment($query->row) : null;
	}

	/**
	 * A rendelés sora; ha még nincs, a rendelés szállítási módjából egy üres sor (nem mentve).
	 */
	public function forOrder(int $order_id, string $method = ''): Shipment {
		return $this->find($order_id) ?? Shipment::blank($order_id, $method);
	}

	public function save(Shipment $shipment): void {
		$db = $this->csp->db();
		$set = [];

		foreach ($shipment->data as $field => $value) {
			if (in_array($field, ['date_added', 'date_modified'], true)) {
				continue;
			}

			if (in_array($field, self::JSON_FIELDS, true) && is_array($value)) {
				$value = json_encode($value, JSON_UNESCAPED_UNICODE);
			}

			if ($value === null) {
				$set[] = "`" . $field . "` = NULL";
			} else {
				$set[] = "`" . $field . "` = '" . $db->escape((string)(is_bool($value) ? (int)$value : $value)) . "'";
			}
		}

		$set[] = "`date_modified` = NOW()";

		$db->query("INSERT INTO `" . self::table() . "` SET " . implode(', ', $set) . ", `date_added` = NOW() ON DUPLICATE KEY UPDATE " . implode(', ', $set));
	}

	public function delete(int $order_id): void {
		$this->csp->db()->query("DELETE FROM `" . self::table() . "` WHERE `order_id` = '" . (int)$order_id . "'");
	}

	/**
	 * A szinkronizálandó (még le nem zárt) küldemények, az elmúlt $days napból.
	 *
	 * @param array<int, int> $excluded_order_statuses
	 * @return array<int, int> rendelésazonosítók
	 */
	public function pendingOrderIds(int $days, array $excluded_order_statuses): array {
		$sql = "SELECT s.`order_id` FROM `" . self::table() . "` s INNER JOIN `" . DB_PREFIX . "order` o ON (o.`order_id` = s.`order_id`) WHERE s.`identifier` <> '' AND s.`status` NOT IN (" . implode(',', ShipmentStatus::FINAL) . ") AND o.`order_status_id` > '0' AND o.`date_added` > DATE_SUB(NOW(), INTERVAL " . (int)$days . " DAY)";

		if ($excluded_order_statuses) {
			$sql .= " AND o.`order_status_id` NOT IN (" . implode(',', array_map('intval', $excluded_order_statuses)) . ")";
		}

		return array_map(static fn(array $row) => (int)$row['order_id'], $this->csp->db()->query($sql)->rows);
	}
}
