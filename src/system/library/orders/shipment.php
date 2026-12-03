<?php
/**
 * Egy rendelés Csomagpiac adatai (oc_csomagpiac_shipment sor): választott mód és pont, feladási
 * beállítások, valamint a létrejött küldemény azonosítói és állapota.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Orders;

class Shipment {
	public const MAX_PACKAGES = 5;

	public function __construct(public array $data) {}

	public static function blank(int $order_id, string $method = ''): self {
		return new self([
			'order_id'           => $order_id,
			'method'             => $method,
			'point_id'           => '',
			'point'              => null,
			'pickup_loc'         => '',
			'cod_override'       => '',
			'insured_value'      => '',
			'automata'           => null,
			'packages'           => null,
			'package_size'       => '',
			'large_items'        => null,
			'kind'               => '',
			'identifier'         => '',
			'handler_identifier' => '',
			'status'             => 0,
			'status_date'        => null,
			'label_file'         => '',
			'tracking_url'       => '',
			'cost'               => '',
			'datasync_date'      => null,
			'last_error'         => null,
		]);
	}

	public function orderId(): int {
		return (int)$this->data['order_id'];
	}

	public function method(): string {
		return (string)$this->data['method'];
	}

	public function exists(): bool {
		return (string)$this->data['identifier'] !== '';
	}

	public function identifier(): string {
		return (string)$this->data['identifier'];
	}

	public function handlerIdentifier(): string {
		return (string)$this->data['handler_identifier'];
	}

	/**
	 * A felhasználónak mutatott azonosító: a szállítóé, ha van, különben a Csomagpiacé.
	 */
	public function displayIdentifier(): string {
		return $this->handlerIdentifier() !== '' ? $this->handlerIdentifier() : $this->identifier();
	}

	public function isLarge(): bool {
		return (string)$this->data['kind'] === 'large';
	}

	public function hasLabel(): bool {
		return (string)$this->data['label_file'] !== '';
	}

	/**
	 * Feladás előtt (amíg nincs küldemény) módosíthatók az adatok.
	 */
	public function isEditable(): bool {
		return !$this->exists();
	}

	public function status(): int {
		return (int)$this->data['status'];
	}

	public function setStatus(int $status): void {
		if ($status !== $this->status()) {
			$this->data['status_date'] = date('Y-m-d H:i:s');
		}

		$this->data['status'] = $status;
	}

	public function pointId(): string {
		return (string)$this->data['point_id'];
	}

	public function point(): ?array {
		$point = $this->data['point'];

		if (is_string($point) && $point !== '') {
			$point = json_decode($point, true);
		}

		return is_array($point) ? $point : null;
	}

	public function setPoint(?array $point): void {
		$this->data['point_id'] = $point ? (string)$point['id'] : '';
		$this->data['point'] = $point;
	}

	/**
	 * Automatából feladás: null, ha nincs külön megadva (a mód alapbeállítása érvényes).
	 */
	public function automata(): ?bool {
		return $this->data['automata'] === null || $this->data['automata'] === '' ? null : (bool)(int)$this->data['automata'];
	}

	/**
	 * Csomagonkénti súlyok (1-től számozva); null = automatikus.
	 *
	 * @return array<int, float|null>
	 */
	public function packageWeights(): array {
		$packages = self::decode($this->data['packages']);
		$weights = [];

		foreach (array_values(is_array($packages) ? $packages : []) as $index => $weight) {
			if ($index >= self::MAX_PACKAGES) {
				break;
			}

			$weights[$index + 1] = is_numeric($weight) && (float)$weight > 0 ? (float)$weight : null;
		}

		return $weights ?: [1 => null];
	}

	/**
	 * A rendelésnél megadott csomagméret (Packeta).
	 *
	 * @return array{length: int, width: int, height: int}|null
	 */
	public function packageSize(): ?array {
		return self::normalizeSize(self::decode($this->data['package_size']));
	}

	/**
	 * Pannon XP dobozok.
	 *
	 * @return array<int, array{weight: float, length: int, width: int, height: int}>
	 */
	public function largeItems(): array {
		$items = self::decode($this->data['large_items']);
		$boxes = [];

		foreach (is_array($items) ? $items : [] as $item) {
			if (!is_array($item)) {
				continue;
			}

			$boxes[] = [
				'weight' => round((float)str_replace(',', '.', (string)($item['weight'] ?? 0)), 2),
				'length' => (int)($item['length'] ?? 0),
				'width'  => (int)($item['width'] ?? 0),
				'height' => (int)($item['height'] ?? 0),
			];
		}

		return $boxes;
	}

	/**
	 * @return array{length: int, width: int, height: int}|null
	 */
	public static function normalizeSize(mixed $size): ?array {
		if (!is_array($size)) {
			return null;
		}

		$normalized = [];

		foreach (['length', 'width', 'height'] as $key) {
			$value = (int)ceil((float)str_replace(',', '.', (string)($size[$key] ?? 0)));

			if ($value <= 0) {
				return null;
			}

			$normalized[$key] = $value;
		}

		return $normalized;
	}

	private static function decode(mixed $value): mixed {
		if (is_string($value) && $value !== '') {
			return json_decode($value, true);
		}

		return $value;
	}
}
