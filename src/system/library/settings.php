<?php
/**
 * A bővítmény beállításai (oc_setting, code = shipping_csomagpiac, kulcs = shipping_csomagpiac_*).
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac;

class Settings {
	public const CODE = 'shipping_csomagpiac';

	public const PREFIX = 'shipping_csomagpiac_';

	public const DEFAULT_TILE_URL = 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png';

	public const DEFAULT_TILE_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>';

	public const DEFAULT_TRACKING_TEXT = 'A csomag nyomon követéséhez kérlek, használd az alábbi hivatkozást: {trackinglink}';

	private ?array $cache = null;

	public function __construct(private Csomagpiac $csp) {}

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [
			'status'                => 0,
			'sort_order'            => 1,
			'token'                 => '',
			'dev_mode'              => 0,
			'pickup_loc'            => '',
			'default_weight'        => '1',
			'shop_id'               => '',
			'tax_class_id'          => 0,
			'cost_with_tax'         => 0,
			'disable_observation'   => 0,
			'label_format'          => 'a6',
			'bulk_layout'           => '4up',
			'cod_payments'          => ['cod'],
			'methods'               => [],
			'tracking_history'      => 1,
			'tracking_notify'       => 1,
			'tracking_text'         => self::DEFAULT_TRACKING_TEXT,
			'status_sync'           => 'disabled',
			'status_sync_excluded'  => [],
			'status_mapping'        => [],
			'status_mapping_notify' => 0,
			'map_tile_url'          => self::DEFAULT_TILE_URL,
			'map_tile_attribution'  => self::DEFAULT_TILE_ATTRIBUTION,
			'pxp_category_id'       => '1',
			'pxp_box_length'        => '40',
			'pxp_box_width'         => '30',
			'pxp_box_height'        => '30',
			'pxp_min_weight'        => '1',
			'pxp_sms_notification'  => 0,
			'pxp_insurance'         => 0,
			'mpl_insurance'         => 0,
			'packeta_size_length'   => '',
			'packeta_size_width'    => '',
			'packeta_size_height'   => '',
			'packeta_point_countries' => [],
			'update_check'          => 1,
			'debug_log'             => 0,
			'delete_data'           => 0,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function all(): array {
		if ($this->cache === null) {
			$values = [];

			foreach (self::defaults() as $key => $default) {
				$value = $this->csp->config()->has(self::PREFIX . $key) ? $this->csp->config()->get(self::PREFIX . $key) : null;
				$values[$key] = $value === null ? $default : $value;
			}

			$this->cache = $values;
		}

		return $this->cache;
	}

	public function get(string $key, mixed $fallback = null): mixed {
		$all = $this->all();

		return array_key_exists($key, $all) ? $all[$key] : $fallback;
	}

	public function string(string $key): string {
		$value = $this->get($key, '');

		return is_scalar($value) ? trim((string)$value) : '';
	}

	public function bool(string $key): bool {
		$value = $this->get($key);

		return $value === true || $value === 1 || $value === '1' || $value === 'yes' || $value === 'on';
	}

	public function float(string $key): float {
		return (float)str_replace([',', ' '], ['.', ''], $this->string($key));
	}

	public function int(string $key): int {
		return (int)$this->float($key);
	}

	/**
	 * @return array<mixed>
	 */
	public function getArray(string $key): array {
		$value = $this->get($key, []);

		if (is_string($value) && $value !== '' && ($value[0] === '[' || $value[0] === '{')) {
			$value = json_decode($value, true);
		}

		return is_array($value) ? $value : [];
	}

	/**
	 * Beállítások mentése (a többi kulcs változatlan marad).
	 *
	 * @param array<string, mixed> $values
	 */
	public function update(array $values, int $store_id = 0): void {
		$db = $this->csp->db();

		foreach ($values as $key => $value) {
			$full = self::PREFIX . $key;

			$db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '" . (int)$store_id . "' AND `key` = '" . $db->escape($full) . "'");

			if (is_array($value)) {
				$db->query("INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '" . (int)$store_id . "', `code` = '" . self::CODE . "', `key` = '" . $db->escape($full) . "', `value` = '" . $db->escape((string)json_encode($value)) . "', `serialized` = '1'");
			} else {
				$db->query("INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '" . (int)$store_id . "', `code` = '" . self::CODE . "', `key` = '" . $db->escape($full) . "', `value` = '" . $db->escape((string)$value) . "', `serialized` = '0'");
			}

			$this->csp->config()->set($full, $value);
		}

		$this->cache = null;
	}

	public function flush(): void {
		$this->cache = null;
	}

	// ------------------------------------------------------------------
	// Kényelmi getterek
	// ------------------------------------------------------------------

	public function isEnabled(): bool {
		return $this->bool('status');
	}

	public function token(): string {
		return $this->string('token');
	}

	public function hasToken(): bool {
		return $this->token() !== '';
	}

	public function isDevMode(): bool {
		return $this->bool('dev_mode');
	}

	public function shopId(): string {
		$shop_id = $this->string('shop_id');

		return $shop_id !== '' ? $shop_id : self::defaultShopId($this->csp->config());
	}

	public static function defaultShopId(\Opencart\System\Engine\Config $config): string {
		$url = (string)($config->get('config_url') ?: (defined('HTTP_CATALOG') ? HTTP_CATALOG : (defined('HTTP_SERVER') ? HTTP_SERVER : '')));

		return trim(preg_replace('~^https?://~i', '', $url), '/');
	}

	public function defaultWeightKg(): float {
		$weight = $this->float('default_weight');

		return $weight > 0 ? $weight : 1.0;
	}

	public function taxClassId(): int {
		return $this->int('tax_class_id');
	}

	public function costsIncludeTax(): bool {
		return $this->taxClassId() > 0 && $this->bool('cost_with_tax');
	}

	public function labelFormat(): string {
		return $this->string('label_format') === 'a4' ? 'a4' : 'a6';
	}

	public function bulkLayout(): string {
		return $this->string('bulk_layout') === 'single' ? 'single' : '4up';
	}

	/**
	 * Az utánvétes fizetési módok kódjai (az OpenCart fizetési mód kódjának első része, pl. cod).
	 *
	 * @return array<int, string>
	 */
	public function codPayments(): array {
		$codes = array_values(array_filter(array_map(static fn($code) => trim((string)$code), $this->getArray('cod_payments'))));

		return $codes ?: ['cod'];
	}

	public function isCodPayment(string $payment_code): bool {
		$code = explode('.', $payment_code)[0];

		return $code !== '' && in_array($code, $this->codPayments(), true);
	}

	/**
	 * Egy szállítási mód beállításai az alapértékekkel kiegészítve.
	 *
	 * @return array<string, mixed>
	 */
	public function method(string $key): array {
		$methods = $this->getArray('methods');
		$stored = isset($methods[$key]) && is_array($methods[$key]) ? $methods[$key] : [];
		$carrier = $this->csp->carriers()->get($key);

		$default_title = $carrier ? $carrier->defaultTitle() : $key;

		$method = array_merge([
			'status'       => 0,
			'title'        => $default_title,
			'geo_zone_id'  => 0,
			'cost'         => '0',
			'cost_by'      => Shipping\CostCalculator::BY_NONE,
			'weight_rules' => [],
			'total_rules'  => [],
			'free_min'     => '',
			'max_weight'   => '',
			'cod_cost'     => '0',
			'automata'     => 0,
			'sort_order'   => 0,
		], $stored);

		if (trim((string)$method['title']) === '') {
			$method['title'] = $default_title;
		}

		return $method;
	}

	/**
	 * @return array<int, string>
	 */
	public function packetaPointCountries(): array {
		$countries = array_map(static fn($code) => strtoupper(trim((string)$code)), $this->getArray('packeta_point_countries'));

		return array_values(array_unique(array_filter($countries, static fn(string $code) => (bool)preg_match('/^[A-Z]{2}$/', $code))));
	}

	/**
	 * Küldeménystátusz => rendelésstátusz azonosító.
	 *
	 * @return array<int, int>
	 */
	public function statusMapping(): array {
		$mapping = [];

		foreach ($this->getArray('status_mapping') as $status => $order_status_id) {
			if ((int)$order_status_id > 0) {
				$mapping[(int)$status] = (int)$order_status_id;
			}
		}

		return $mapping;
	}

	public function tileUrl(): string {
		$url = $this->string('map_tile_url');

		return $url !== '' ? $url : self::DEFAULT_TILE_URL;
	}

	public function tileAttribution(): string {
		$attribution = $this->string('map_tile_attribution');

		return $attribution !== '' ? $attribution : self::DEFAULT_TILE_ATTRIBUTION;
	}

	public function trackingText(): string {
		$text = $this->string('tracking_text');

		return $text !== '' ? $text : self::DEFAULT_TRACKING_TEXT;
	}
}
