<?php
/**
 * A Csomagpiac fiók adatainak gyorsítótára: engedélyezett szállítók, szolgáltatások, felvételi címek,
 * nagycsomag-szállítók és Packeta opciók.
 *
 * Az adminban és a cronban 12 óránként frissül; a vásárlói oldalon sosem várakoztatjuk a látogatót,
 * ott az utolsó ismert állapotot használjuk.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Api;

use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;

class AccountCache {
	private const SNAPSHOT = 'account_snapshot';

	private const FRESH = 'account_fresh';

	private const FAILURE = 'account_failure';

	private const TTL = 43200;

	private const FAILURE_TTL = 300;

	private ?array $snapshot = null;

	public function __construct(private Csomagpiac $csp) {}

	/**
	 * A fiók adatai; null, ha még nincs sikeres lekérés.
	 *
	 * @param bool $allow_refresh ha elavult, frissítsen-e (csak admin / cron)
	 */
	public function snapshot(bool $allow_refresh = false): ?array {
		if ($allow_refresh && $this->isStale()) {
			try {
				$this->refresh();
			} catch (ApiException $e) {
				$this->snapshot = null;
			}
		}

		if ($this->snapshot === null) {
			$stored = $this->csp->state()->get(self::SNAPSHOT);
			$this->snapshot = is_array($stored) ? $stored : null;
		}

		return $this->snapshot;
	}

	/**
	 * @throws ApiException Ha a fiók adatai nem kérhetők le.
	 */
	public function refresh(): array {
		$parcel = $this->csp->parcelApi();

		try {
			$handlers = $parcel->handlers();
			$services = $parcel->services();
			$locations = $parcel->senderLocations();
		} catch (ApiException $e) {
			$this->csp->state()->set(self::FAILURE, $e->getMessage(), self::FAILURE_TTL);

			throw $e;
		}

		// A nagycsomag API régebbi backendeken hiányozhat, vagy az ügyfélnél nincs engedélyezve.
		try {
			$large_handlers = $this->csp->largeApi()->handlers();
		} catch (ApiException $e) {
			$large_handlers = [];
		}

		// Packeta (API 1.6): 403, ha nincs engedélyezve; átmeneti hibánál az előző állapot marad.
		try {
			$packeta_options = $parcel->packetaOptions();
		} catch (ApiException $e) {
			$previous = $this->csp->state()->get(self::SNAPSHOT);
			$packeta_options = in_array($e->status(), [401, 403, 404], true) || !is_array($previous) ? [] : (array)($previous['packeta_options'] ?? []);
		}

		$snapshot = [
			'handlers'         => $handlers,
			'services'         => $services,
			'sender_locations' => $locations,
			'large_handlers'   => $large_handlers,
			'packeta_options'  => $packeta_options,
			'refreshed_at'     => time(),
		];

		$this->csp->state()->set(self::SNAPSHOT, $snapshot);
		$this->csp->state()->set(self::FRESH, 1, self::TTL);
		$this->csp->state()->delete(self::FAILURE);
		$this->snapshot = $snapshot;

		return $snapshot;
	}

	public function isStale(): bool {
		return $this->csp->settings()->hasToken() && !$this->csp->state()->get(self::FRESH) && !$this->csp->state()->get(self::FAILURE);
	}

	public function expire(): void {
		$this->csp->state()->delete(self::FRESH);
		$this->csp->state()->delete(self::FAILURE);
	}

	public function forget(): void {
		$this->csp->state()->delete(self::SNAPSHOT);
		$this->expire();
		$this->snapshot = null;
	}

	public function lastError(): ?string {
		$error = $this->csp->state()->get(self::FAILURE);

		return is_string($error) && $error !== '' ? $error : null;
	}

	/**
	 * Engedélyezett-e a szállító a fiókban (null: ismeretlen).
	 */
	public function allowsHandler(string $handler): ?bool {
		$snapshot = $this->snapshot();

		if ($snapshot === null) {
			return null;
		}

		if ($handler === 'pannonxp') {
			return $this->largeHandler('pannonxp') !== null;
		}

		// A Packeta külföldi csomagkezelő, a handlers listában nem szerepel: az opciói jelzik.
		if ($handler === 'packeta') {
			$options = $this->packetaOptions();

			return $options === null ? null : $options !== [];
		}

		return in_array($handler, (array)$snapshot['handlers'], true);
	}

	public function hasService(string $service): ?bool {
		$snapshot = $this->snapshot();

		return $snapshot === null ? null : in_array($service, (array)$snapshot['services'], true);
	}

	/**
	 * @return array<string, string>
	 */
	public function senderLocations(): array {
		return (array)($this->snapshot()['sender_locations'] ?? []);
	}

	/**
	 * @return array<int, array<string, mixed>>|null
	 */
	public function packetaOptions(): ?array {
		$snapshot = $this->snapshot();

		if ($snapshot === null || !isset($snapshot['packeta_options']) || !is_array($snapshot['packeta_options'])) {
			return null;
		}

		return array_values(array_filter($snapshot['packeta_options'], 'is_array'));
	}

	public function largeHandler(string $handler): ?array {
		foreach ((array)($this->snapshot()['large_handlers'] ?? []) as $large_handler) {
			if (is_array($large_handler) && ($large_handler['handler'] ?? '') === $handler) {
				return $large_handler;
			}
		}

		return null;
	}

	/**
	 * A fiókban engedélyezett szállítók kódjai (megjelenítéshez).
	 *
	 * @return array<int, string>
	 */
	public static function carrierCodes(array $snapshot): array {
		$carriers = array_merge((array)($snapshot['handlers'] ?? []), array_column((array)($snapshot['large_handlers'] ?? []), 'handler'));

		if (!empty($snapshot['packeta_options'])) {
			$carriers[] = 'packeta';
		}

		return array_values(array_unique(array_map('strval', $carriers)));
	}
}
