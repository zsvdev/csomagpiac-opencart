<?php
/**
 * Csomagpiac for OpenCart – a bővítmény szolgáltatásainak közös belépési pontja.
 *
 * Az admin, a vásárlói oldal és a cron is ezen keresztül éri el a beállításokat, az API-t,
 * a csomagpontokat és a küldeménykezelést. Példányonként (registry-nként) egy példány készül.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac;

class Csomagpiac {
	public const VERSION = '1.1.0';

	public const CODE = 'csomagpiac';

	/**
	 * A Csomagpiac forrásazonosítója az OpenCart bővítményhez (parcel_sources): a portálon „OpenCart · <bolt>”.
	 */
	public const SOURCE_ID = 9;

	/**
	 * A webshop-bővítmények közös forrása (WooCommerce), ha a Csomagpiac még nem ismeri az OpenCart forrást.
	 */
	public const LEGACY_SOURCE_ID = 3;

	private static array $instances = [];

	private array $services = [];

	public function __construct(private \Opencart\System\Engine\Registry $registry) {
		I18n::setLanguage($this->languageCode());
	}

	public static function get(\Opencart\System\Engine\Registry $registry): self {
		$key = spl_object_id($registry);

		if (!isset(self::$instances[$key])) {
			self::$instances[$key] = new self($registry);
		}

		return self::$instances[$key];
	}

	public function registry(): \Opencart\System\Engine\Registry {
		return $this->registry;
	}

	public function db(): \Opencart\System\Library\DB {
		return $this->registry->get('db');
	}

	public function config(): \Opencart\System\Engine\Config {
		return $this->registry->get('config');
	}

	public function languageCode(): string {
		$language = $this->registry->get('language');
		$code = $language ? (string)$language->get('code') : '';

		return $code !== '' && $code !== 'code' ? $code : 'en';
	}

	public function settings(): Settings {
		return $this->services['settings'] ??= new Settings($this);
	}

	public function state(): State {
		return $this->services['state'] ??= new State($this);
	}

	public function logger(): Logger {
		return $this->services['logger'] ??= new Logger($this);
	}

	public function client(): Api\Client {
		return $this->services['client'] ??= new Api\Client($this);
	}

	public function parcelApi(): Api\ParcelApi {
		return $this->services['parcel_api'] ??= new Api\ParcelApi($this->client());
	}

	public function largeApi(): Api\LargeShipmentApi {
		return $this->services['large_api'] ??= new Api\LargeShipmentApi($this->client());
	}

	public function account(): Api\AccountCache {
		return $this->services['account'] ??= new Api\AccountCache($this);
	}

	public function carriers(): Carriers\Registry {
		return $this->services['carriers'] ??= new Carriers\Registry();
	}

	public function packeta(): Carriers\Packeta {
		return $this->services['packeta'] ??= new Carriers\Packeta($this);
	}

	public function points(): Points\Repository {
		return $this->services['points'] ??= new Points\Repository($this);
	}

	public function pointsSync(): Points\Sync {
		return $this->services['points_sync'] ??= new Points\Sync($this);
	}

	public function shipments(): Orders\ShipmentRepository {
		return $this->services['shipments'] ??= new Orders\ShipmentRepository($this);
	}

	public function orderData(): Orders\OrderData {
		return $this->services['order_data'] ??= new Orders\OrderData($this);
	}

	public function shipmentService(): Orders\ShipmentService {
		return $this->services['shipment_service'] ??= new Orders\ShipmentService($this);
	}

	public function statusSync(): Orders\StatusSync {
		return $this->services['status_sync'] ??= new Orders\StatusSync($this);
	}

	public function orderHistory(): Orders\OrderHistory {
		return $this->services['order_history'] ??= new Orders\OrderHistory($this);
	}

	public function labels(): Labels\LabelStorage {
		return $this->services['labels'] ??= new Labels\LabelStorage($this);
	}

	public function schema(): Schema {
		return $this->services['schema'] ??= new Schema($this);
	}

	public function updates(): UpdateChecker {
		return $this->services['updates'] ??= new UpdateChecker($this);
	}

	public function checkout(): Checkout\CheckoutState {
		return $this->services['checkout'] ??= new Checkout\CheckoutState($this);
	}

	/**
	 * Az OpenCart a kéréskor HTML-entitásokká alakítja a bemenetet (Request::clean);
	 * a beállítások és API-adatok nyers szöveget várnak, ezért visszaalakítjuk.
	 */
	public static function unescape(mixed $value): mixed {
		if (is_array($value)) {
			return array_map([self::class, 'unescape'], $value);
		}

		return is_string($value) ? html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $value;
	}

	/**
	 * A tárolási mappa (címkék): a DIR_STORAGE alatt, a webes gyökérből nem érhető el.
	 */
	public static function storageDir(string $sub = ''): string {
		return rtrim(DIR_STORAGE, '/\\') . '/csomagpiac/' . ($sub !== '' ? trim($sub, '/') . '/' : '');
	}

	public static function loadPdfLibrary(): void {
		if (!class_exists('FPDF', false)) {
			require_once __DIR__ . '/vendor/fpdf/fpdf.php';
		}

		require_once __DIR__ . '/vendor/fpdi/autoload.php';
	}
}
