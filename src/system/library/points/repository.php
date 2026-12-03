<?php
/**
 * A csomagpontok helyi táblája (oc_csomagpiac_point): a pénztári térkép innen kapja a pontokat.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Points;

use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;

class Repository {
	public function __construct(private Csomagpiac $csp) {}

	public static function table(): string {
		return DB_PREFIX . 'csomagpiac_point';
	}

	/**
	 * Egy pont azonosító alapján, opcionálisan típusra szűrve.
	 *
	 * @param array<int, int> $types
	 */
	public function find(string $loc_ident, array $types = []): ?array {
		if ($loc_ident === '') {
			return null;
		}

		$db = $this->csp->db();
		$sql = "SELECT * FROM `" . self::table() . "` WHERE `loc_ident` = '" . $db->escape($loc_ident) . "'";

		if ($types) {
			$sql .= " AND `type_id` IN (" . implode(',', array_map('intval', $types)) . ")";
		}

		$query = $db->query($sql . " LIMIT 1");

		return $query->num_rows ? self::hydrate($query->row) : null;
	}

	/**
	 * Tömör pontlista a térképhez: [id, lat, lng, typeId, name, zip, city, address, openHours].
	 *
	 * @param array<int, int> $types
	 * @return array<int, array<int, mixed>>
	 */
	public function compactForTypes(array $types, ?string $country = null): array {
		if (!$types) {
			return [];
		}

		$db = $this->csp->db();
		$where = "`type_id` IN (" . implode(',', array_map('intval', $types)) . ")";

		if ($country !== null) {
			$where .= " AND `country` = '" . $db->escape(strtoupper($country)) . "'";
		}

		$rows = $db->query("SELECT `loc_ident`, `lat`, `lng`, `type_id`, `name`, `zip`, `city`, `address`, `open_hours` FROM `" . self::table() . "` WHERE " . $where . " ORDER BY `city`, `name`")->rows;

		return array_map(static fn(array $row) => [
			(string)$row['loc_ident'],
			$row['lat'] === null ? null : round((float)$row['lat'], 6),
			$row['lng'] === null ? null : round((float)$row['lng'], 6),
			(int)$row['type_id'],
			(string)$row['name'],
			(string)$row['zip'],
			(string)$row['city'],
			(string)$row['address'],
			$row['open_hours'] === null || $row['open_hours'] === '' ? null : (string)$row['open_hours'],
		], $rows);
	}

	/**
	 * A tárolt típusnevek (pl. Packeta partner pontoké), típusonként az első nem üres.
	 *
	 * @param array<int, int> $types
	 * @return array<int, string>
	 */
	public function typeNames(array $types): array {
		if (!$types) {
			return [];
		}

		$names = [];
		$rows = $this->csp->db()->query("SELECT `type_id`, MAX(`type_name`) AS `type_name` FROM `" . self::table() . "` WHERE `type_id` IN (" . implode(',', array_map('intval', $types)) . ") GROUP BY `type_id`")->rows;

		foreach ($rows as $row) {
			if ((string)$row['type_name'] !== '') {
				$names[(int)$row['type_id']] = (string)$row['type_name'];
			}
		}

		return $names;
	}

	/**
	 * @return array<int, int> típus => darabszám
	 */
	public function counts(): array {
		$counts = [];

		try {
			foreach ($this->csp->db()->query("SELECT `type_id`, COUNT(*) AS `c` FROM `" . self::table() . "` GROUP BY `type_id`")->rows as $row) {
				$counts[(int)$row['type_id']] = (int)$row['c'];
			}
		} catch (\Throwable $e) {
			return [];
		}

		return $counts;
	}

	/**
	 * @param array<int, int> $types
	 * @return array<string, int> ország => darabszám
	 */
	public function countryCounts(array $types): array {
		if (!$types) {
			return [];
		}

		$counts = [];

		foreach ($this->csp->db()->query("SELECT `country`, COUNT(*) AS `c` FROM `" . self::table() . "` WHERE `type_id` IN (" . implode(',', array_map('intval', $types)) . ") GROUP BY `country` ORDER BY `country`")->rows as $row) {
			$counts[(string)$row['country']] = (int)$row['c'];
		}

		return $counts;
	}

	/**
	 * Pontok beszúrása / frissítése. Visszaadja a feldolgozott pontok számát.
	 *
	 * @param array<int, array<string, mixed>> $points a locations/list elemei
	 */
	public function upsert(array $points, string $synced_at): int {
		$db = $this->csp->db();
		$values = [];

		foreach ($points as $point) {
			$row = self::fromApi($point);

			if ($row === null) {
				continue;
			}

			$values[] = "('" . $db->escape($row['loc_ident']) . "', " . (int)$row['type_id'] . ", '" . $db->escape($row['handler']) . "', '" . $db->escape($row['type_name']) . "', '" . $db->escape($row['name']) . "', '" . $db->escape($row['country']) . "', '" . $db->escape($row['zip']) . "', '" . $db->escape($row['city']) . "', '" . $db->escape($row['address']) . "', " . ($row['lat'] === null ? 'NULL' : sprintf('%.7F', $row['lat'])) . ", " . ($row['lng'] === null ? 'NULL' : sprintf('%.7F', $row['lng'])) . ", '" . $db->escape($row['open_hours']) . "', '" . $db->escape($synced_at) . "')";
		}

		if (!$values) {
			return 0;
		}

		foreach (array_chunk($values, 250) as $chunk) {
			$db->query("INSERT INTO `" . self::table() . "` (`loc_ident`, `type_id`, `handler`, `type_name`, `name`, `country`, `zip`, `city`, `address`, `lat`, `lng`, `open_hours`, `synced_at`) VALUES " . implode(',', $chunk) . " ON DUPLICATE KEY UPDATE `handler` = VALUES(`handler`), `type_name` = VALUES(`type_name`), `name` = VALUES(`name`), `country` = VALUES(`country`), `zip` = VALUES(`zip`), `city` = VALUES(`city`), `address` = VALUES(`address`), `lat` = VALUES(`lat`), `lng` = VALUES(`lng`), `open_hours` = VALUES(`open_hours`), `synced_at` = VALUES(`synced_at`)");
		}

		return count($values);
	}

	/**
	 * A szinkron előtt letöltött (azóta megszűnt) pontok törlése a megadott típusoknál.
	 *
	 * @param array<int, int> $types
	 */
	public function deleteTypesOlderThan(string $synced_at, array $types): int {
		if (!$types) {
			return 0;
		}

		$db = $this->csp->db();
		$db->query("DELETE FROM `" . self::table() . "` WHERE `synced_at` < '" . $db->escape($synced_at) . "' AND `type_id` IN (" . implode(',', array_map('intval', $types)) . ")");

		return (int)$db->countAffected();
	}

	public function truncate(): void {
		$this->csp->db()->query("TRUNCATE TABLE `" . self::table() . "`");
	}

	/**
	 * A locations/list elemének átalakítása táblasorrá (null, ha hiányzik az azonosító vagy a típus).
	 */
	public static function fromApi(array $point): ?array {
		$ident = trim((string)($point['id'] ?? ''));
		$type_id = (int)($point['typeId'] ?? 0);

		if ($ident === '' || $type_id <= 0) {
			return null;
		}

		$lat = is_numeric($point['lat'] ?? null) ? (float)$point['lat'] : null;
		$lng_raw = $point['long'] ?? ($point['lng'] ?? null);
		$lng = is_numeric($lng_raw) ? (float)$lng_raw : null;

		// A 0,0 koordináta hiányzó adatot jelent.
		if (!$lat || !$lng) {
			$lat = null;
			$lng = null;
		}

		return [
			'loc_ident'  => mb_substr($ident, 0, 64),
			'type_id'    => $type_id,
			'handler'    => mb_substr(strtolower((string)($point['handler'] ?? '')), 0, 32),
			'type_name'  => mb_substr((string)($point['typeName'] ?? ''), 0, 100),
			'name'       => mb_substr(trim((string)($point['name'] ?? '')), 0, 255),
			'country'    => strtoupper(mb_substr((string)($point['countryCode'] ?? 'HU') ?: 'HU', 0, 2)),
			'zip'        => mb_substr(trim((string)($point['zip'] ?? '')), 0, 16),
			'city'       => mb_substr(trim((string)($point['city'] ?? '')), 0, 100),
			'address'    => mb_substr(trim((string)($point['address'] ?? '')), 0, 255),
			'lat'        => $lat,
			'lng'        => $lng,
			'open_hours' => isset($point['openHours']) && is_string($point['openHours']) ? trim($point['openHours']) : '',
		];
	}

	private static function hydrate(array $row): array {
		return [
			'id'         => (string)$row['loc_ident'],
			'type_id'    => (int)$row['type_id'],
			'type_name'  => (string)$row['type_name'],
			'handler'    => (string)$row['handler'],
			'name'       => (string)$row['name'],
			'country'    => (string)$row['country'],
			'zip'        => (string)$row['zip'],
			'city'       => (string)$row['city'],
			'address'    => (string)$row['address'],
			'lat'        => $row['lat'] === null ? null : (float)$row['lat'],
			'lng'        => $row['lng'] === null ? null : (float)$row['lng'],
			'open_hours' => (string)($row['open_hours'] ?? ''),
		];
	}

	public static function formatAddress(array $point): string {
		return trim(sprintf('%s %s, %s', $point['zip'] ?? '', $point['city'] ?? '', $point['address'] ?? ''), ' ,');
	}
}
