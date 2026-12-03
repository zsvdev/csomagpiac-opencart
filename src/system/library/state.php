<?php
/**
 * Kis kulcs–érték tár a bővítmény belső állapotához (fiókadatok, szinkronok állapota).
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac;

class State {
	private array $cache = [];

	public function __construct(private Csomagpiac $csp) {}

	public static function table(): string {
		return DB_PREFIX . 'csomagpiac_state';
	}

	public function get(string $key, mixed $default = null): mixed {
		if (!array_key_exists($key, $this->cache)) {
			try {
				$query = $this->csp->db()->query("SELECT `value`, `expires` FROM `" . self::table() . "` WHERE `key` = '" . $this->csp->db()->escape($key) . "'");
			} catch (\Throwable $e) {
				return $default;
			}

			if (!$query->num_rows || ((int)$query->row['expires'] > 0 && (int)$query->row['expires'] < time())) {
				$this->cache[$key] = null;
			} else {
				$this->cache[$key] = json_decode((string)$query->row['value'], true);
			}
		}

		return $this->cache[$key] ?? $default;
	}

	/**
	 * @param int $ttl másodperc; 0 = nem jár le
	 */
	public function set(string $key, mixed $value, int $ttl = 0): void {
		$db = $this->csp->db();
		$expires = $ttl > 0 ? time() + $ttl : 0;

		$db->query("REPLACE INTO `" . self::table() . "` SET `key` = '" . $db->escape($key) . "', `value` = '" . $db->escape((string)json_encode($value, JSON_UNESCAPED_UNICODE)) . "', `expires` = '" . (int)$expires . "', `date_modified` = NOW()");

		$this->cache[$key] = $value;
	}

	public function delete(string $key): void {
		$this->csp->db()->query("DELETE FROM `" . self::table() . "` WHERE `key` = '" . $this->csp->db()->escape($key) . "'");
		unset($this->cache[$key]);
	}

	/**
	 * Egyszerű zár (pl. szinkronokhoz). Igazzal tér vissza, ha sikerült megszerezni.
	 */
	public function lock(string $name, int $ttl): bool {
		$key = 'lock_' . $name;

		if ($this->get($key)) {
			return false;
		}

		$this->set($key, time(), $ttl);

		return true;
	}

	public function unlock(string $name): void {
		$this->delete('lock_' . $name);
	}

	public function isLocked(string $name): bool {
		return (bool)$this->get('lock_' . $name);
	}
}
