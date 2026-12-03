<?php
/**
 * A rendelésből a küldeményhez szükséges közös adatok (címzett, súly, méret, utánvét, áruérték).
 *
 * Az OpenCart rendelési tábláiból közvetlenül olvas, így az adminban, a vásárlói oldalon és a cronban
 * is ugyanúgy működik.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Orders;

use Opencart\System\Library\Extension\Csomagpiac\Carriers\Carrier;
use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;

class OrderData {
	private array $orders = [];

	private array $products = [];

	private ?int $kg_class = null;

	private ?int $cm_class = null;

	private ?float $huf_rate = null;

	public function __construct(private Csomagpiac $csp) {}

	/**
	 * A rendelés adatai (oc_order sor, a szállítási / fizetési mód dekódolva, országkódokkal).
	 */
	public function order(int $order_id, bool $fresh = false): ?array {
		if ($fresh || !array_key_exists($order_id, $this->orders)) {
			$query = $this->csp->db()->query("SELECT o.*, sc.`iso_code_2` AS `shipping_iso`, pc.`iso_code_2` AS `payment_iso` FROM `" . DB_PREFIX . "order` o LEFT JOIN `" . DB_PREFIX . "country` sc ON (sc.`country_id` = o.`shipping_country_id`) LEFT JOIN `" . DB_PREFIX . "country` pc ON (pc.`country_id` = o.`payment_country_id`) WHERE o.`order_id` = '" . (int)$order_id . "'");

			if (!$query->num_rows) {
				$this->orders[$order_id] = null;
			} else {
				$order = $query->row;

				foreach (['shipping_method', 'payment_method'] as $field) {
					$decoded = json_decode((string)$order[$field], true);
					$order[$field] = is_array($decoded) ? $decoded : ['name' => (string)$order[$field], 'code' => ''];
				}

				$this->orders[$order_id] = $order;
			}
		}

		return $this->orders[$order_id];
	}

	public function forget(int $order_id): void {
		unset($this->orders[$order_id], $this->products[$order_id]);
	}

	public function shippingCode(array $order): string {
		return (string)($order['shipping_method']['code'] ?? '');
	}

	public function paymentCode(array $order): string {
		return (string)($order['payment_method']['code'] ?? '');
	}

	/**
	 * A rendelés Csomagpiac szállítási módja (a tárolt sorból, különben a rendelés szállítási kódjából).
	 */
	public function carrier(array $order, ?Shipment $shipment = null): ?Carrier {
		if ($shipment && $shipment->method() !== '') {
			$carrier = $this->csp->carriers()->get($shipment->method());

			if ($carrier) {
				return $carrier;
			}
		}

		return $this->csp->carriers()->fromShippingCode($this->shippingCode($order));
	}

	/**
	 * A rendelés termékei a súly- és méretadatokkal (a termék jelenlegi adatai alapján).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function products(int $order_id): array {
		if (!isset($this->products[$order_id])) {
			$this->products[$order_id] = $this->csp->db()->query("SELECT op.`order_product_id`, op.`product_id`, op.`name`, op.`model`, op.`quantity`, op.`price`, op.`total`, op.`tax`, p.`weight`, p.`weight_class_id`, p.`length`, p.`width`, p.`height`, p.`length_class_id`, p.`shipping` FROM `" . DB_PREFIX . "order_product` op LEFT JOIN `" . DB_PREFIX . "product` p ON (p.`product_id` = op.`product_id`) WHERE op.`order_id` = '" . (int)$order_id . "'")->rows;
		}

		return $this->products[$order_id];
	}

	/**
	 * A szállítandó termékek súlya kg-ban.
	 */
	public function weightKg(int $order_id): float {
		$weight = 0.0;

		foreach ($this->products($order_id) as $product) {
			if ($product['shipping'] !== null && !(int)$product['shipping']) {
				continue;
			}

			$weight += $this->toKg((float)$product['weight'], (int)$product['weight_class_id']) * (int)$product['quantity'];
		}

		return round($weight, 3);
	}

	/**
	 * A legnagyobb térfogatú termék méretei cm-ben, ha mindhárom ki van töltve.
	 *
	 * @return array{length: int, width: int, height: int}|null
	 */
	public function largestDimensionsCm(int $order_id): ?array {
		$best = null;
		$volume = 0.0;

		foreach ($this->products($order_id) as $product) {
			if ($product['shipping'] !== null && !(int)$product['shipping']) {
				continue;
			}

			$dimensions = [
				'length' => $this->toCm((float)$product['length'], (int)$product['length_class_id']),
				'width'  => $this->toCm((float)$product['width'], (int)$product['length_class_id']),
				'height' => $this->toCm((float)$product['height'], (int)$product['length_class_id']),
			];

			if (min($dimensions) <= 0) {
				continue;
			}

			$product_volume = $dimensions['length'] * $dimensions['width'] * $dimensions['height'];

			if ($product_volume > $volume) {
				$volume = $product_volume;
				$best = array_map(static fn($value) => (int)ceil($value), $dimensions);
			}
		}

		return $best;
	}

	/**
	 * A címzett adatai a szállítási (ennek hiányában a fizetési) címből.
	 *
	 * @return array{name: string, company: string, country: string, zip: string, city: string, address: string, address2: string, phone: string, email: string}
	 */
	public function recipient(array $order): array {
		$type = trim((string)$order['shipping_address_1']) !== '' ? 'shipping' : 'payment';
		$first = trim((string)$order[$type . '_firstname']);
		$last = trim((string)$order[$type . '_lastname']);
		$company = trim((string)$order[$type . '_company']);
		$name = trim($last . ' ' . $first);
		$country = strtoupper((string)($order[$type . '_iso'] ?? '')) ?: 'HU';

		return [
			'name'     => $name !== '' ? $name : $company,
			'company'  => $company,
			'country'  => $country,
			'zip'      => trim((string)$order[$type . '_postcode']),
			'city'     => trim((string)$order[$type . '_city']),
			'address'  => trim((string)$order[$type . '_address_1']),
			'address2' => trim((string)$order[$type . '_address_2']),
			'phone'    => self::normalizePhone((string)$order['telephone']),
			'email'    => trim((string)$order['email']),
		];
	}

	/**
	 * Utánvét összege (egész forint): a rendelésnél megadott felülírás, különben utánvétes fizetésnél
	 * a rendelés végösszege; egyébként 0.
	 */
	public function codAmount(array $order, Shipment $shipment): int {
		$override = (float)str_replace([',', ' '], ['.', ''], (string)$shipment->data['cod_override']);

		if ($override > 0) {
			return (int)round($override);
		}

		return $this->csp->settings()->isCodPayment($this->paymentCode($order)) ? (int)round($this->toHuf((float)$order['total'])) : 0;
	}

	/**
	 * Utánvétes-e a rendelés (fizetési mód vagy felülírás alapján).
	 */
	public function isCod(array $order, Shipment $shipment): bool {
		return $this->codAmount($order, $shipment) > 0;
	}

	/**
	 * A rendelt termékek értéke forintban (áfával, szállítási díj nélkül).
	 */
	public function goodsValue(array $order): int {
		$value = 0.0;

		foreach ($this->products((int)$order['order_id']) as $product) {
			$value += (float)$product['total'] + (float)$product['tax'] * (int)$product['quantity'];
		}

		return (int)round($this->toHuf($value));
	}

	/**
	 * A vásárlói megjegyzés (ha a beállítás nem tiltja).
	 */
	public function note(array $order, int $max_length): string {
		if ($this->csp->settings()->bool('disable_observation')) {
			return '';
		}

		return self::truncate(strip_tags(html_entity_decode((string)$order['comment'], ENT_QUOTES, 'UTF-8')), $max_length);
	}

	/**
	 * A felvételi (feladási) hely: rendelésenként felülírható, egyébként az alapértelmezett.
	 */
	public function senderLocation(Shipment $shipment): string {
		$location = trim((string)$shipment->data['pickup_loc']);

		return $location !== '' ? $location : $this->csp->settings()->string('pickup_loc');
	}

	/**
	 * Duplikációvédelmi kulcs: bolt azonosító + rendelésszám.
	 */
	public function sourceKey(array $order): string {
		return mb_substr(trim($this->csp->settings()->shopId() . '_' . $order['order_id']), 0, 128);
	}

	/**
	 * Az alapértelmezett pénznemben tárolt összeg forintban. Ha nincs HUF pénznem, az alapértelmezettet
	 * forintnak tekintjük.
	 */
	public function toHuf(float $amount): float {
		if ($this->huf_rate === null) {
			$query = $this->csp->db()->query("SELECT `value` FROM `" . DB_PREFIX . "currency` WHERE `code` = 'HUF' LIMIT 1");
			$this->huf_rate = $query->num_rows && (float)$query->row['value'] > 0 ? (float)$query->row['value'] : 1.0;
		}

		return $amount * $this->huf_rate;
	}

	public function toKg(float $weight, int $weight_class_id): float {
		if ($weight <= 0) {
			return 0.0;
		}

		$kg = $this->kgClassId();
		$library = $this->csp->registry()->get('weight');

		if ($library && $kg && $weight_class_id && $weight_class_id !== $kg) {
			return (float)$library->convert($weight, $weight_class_id, $kg);
		}

		return $weight;
	}

	public function toCm(float $length, int $length_class_id): float {
		if ($length <= 0) {
			return 0.0;
		}

		$cm = $this->cmClassId();
		$library = $this->csp->registry()->get('length');

		if ($library && $cm && $length_class_id && $length_class_id !== $cm) {
			return (float)$library->convert($length, $length_class_id, $cm);
		}

		return $length;
	}

	public function kgClassId(): int {
		if ($this->kg_class === null) {
			$query = $this->csp->db()->query("SELECT `weight_class_id` FROM `" . DB_PREFIX . "weight_class_description` WHERE LOWER(`unit`) = 'kg' LIMIT 1");
			$this->kg_class = $query->num_rows ? (int)$query->row['weight_class_id'] : (int)$this->csp->config()->get('config_weight_class_id');
		}

		return $this->kg_class;
	}

	public function cmClassId(): int {
		if ($this->cm_class === null) {
			$query = $this->csp->db()->query("SELECT `length_class_id` FROM `" . DB_PREFIX . "length_class_description` WHERE LOWER(`unit`) = 'cm' LIMIT 1");
			$this->cm_class = $query->num_rows ? (int)$query->row['length_class_id'] : (int)$this->csp->config()->get('config_length_class_id');
		}

		return $this->cm_class;
	}

	public static function truncate(string $value, int $length): string {
		$value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

		return mb_strlen($value) > $length ? rtrim(mb_substr($value, 0, $length)) : $value;
	}

	/**
	 * Szóközök, kötőjelek és zárójelek nélküli telefonszám.
	 */
	public static function normalizePhone(string $phone): string {
		return (string)preg_replace('/[\s\-\(\)\/\.]/', '', trim($phone));
	}
}
