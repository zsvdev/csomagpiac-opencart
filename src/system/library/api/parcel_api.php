<?php
/**
 * Csomag (API 1.0) végpontok: DPD, MPL, Foxpost, Packeta.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Api;

class ParcelApi {
	public function __construct(private Client $client) {}

	/**
	 * Az ügyfélnek engedélyezett szállítók kódjai (pl. dpd, mpl, foxpost).
	 *
	 * @return array<int, string>
	 */
	public function handlers(): array {
		$response = $this->client->get('handlers');
		$handlers = isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;

		return array_values(array_filter(array_map(static fn($handler) => is_scalar($handler) ? strtolower((string)$handler) : '', $handlers)));
	}

	/**
	 * Az ügyfélnek engedélyezett szolgáltatások nevei.
	 *
	 * @return array<int, string>
	 */
	public function services(): array {
		$response = $this->client->get('client/services');
		$services = isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;
		$names = [];

		foreach ($services as $service) {
			if (is_array($service) && isset($service['name'])) {
				$names[] = (string)$service['name'];
			} elseif (is_string($service)) {
				$names[] = $service;
			}
		}

		return array_values(array_unique($names));
	}

	/**
	 * Az ügyfél felvételi (feladási) címei: id => címke.
	 *
	 * @return array<string, string>
	 */
	public function senderLocations(): array {
		$response = $this->client->get('pickuppoints');
		$locations = [];

		foreach ((array)($response['data'] ?? []) as $location) {
			if (!is_array($location) || !isset($location['id'])) {
				continue;
			}

			$locations[(string)$location['id']] = trim(sprintf('%s – %s %s, %s', $location['name'] ?? '', $location['zip'] ?? '', $location['city'] ?? '', $location['address'] ?? ''), ' –,');
		}

		return $locations;
	}

	/**
	 * Csomagpontok egy oldala (típusonként).
	 *
	 * @return array{data: array<int, array<string, mixed>>, total_pages: int}
	 */
	public function locations(int $page, int $per_page = 500, ?int $type_id = null): array {
		$query = ['page' => $page, 'countPerPage' => $per_page];

		if ($type_id !== null && $type_id > 0) {
			$query['typeId'] = $type_id;
		}

		$response = $this->client->get('locations/list', $query, 60);

		return [
			'data'        => array_values(array_filter((array)($response['data'] ?? []), 'is_array')),
			'total_pages' => max(0, (int)($response['pagination']['total_pages'] ?? 0)),
		];
	}

	/**
	 * A Packeta kézbesítési opciói (API 1.6). Ha a fiókban nincs engedélyezve, az API 403-at ad.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function packetaOptions(): array {
		$response = $this->client->get('packeta/options');
		$options = [];

		foreach ((array)($response['data'] ?? []) as $option) {
			if (!is_array($option) || empty($option['code']) || empty($option['country']) || empty($option['mode'])) {
				continue;
			}

			$options[] = [
				'code'        => (string)$option['code'],
				'country'     => strtoupper((string)$option['country']),
				'mode'        => (string)$option['mode'],
				'label'       => (string)($option['label'] ?? ''),
				'service'     => isset($option['service']) ? (string)$option['service'] : null,
				'codAllowed'  => !empty($option['codAllowed']),
				'transitTime' => isset($option['transitTime']) ? (string)$option['transitTime'] : null,
			];
		}

		return $options;
	}

	/**
	 * Packeta átvevőpontok egy oldala egy országban (API 1.6).
	 *
	 * @return array{data: array<int, array<string, mixed>>, total_pages: int}
	 */
	public function packetaPoints(string $country, int $page, int $per_page = 500): array {
		$response = $this->client->get('packeta/points', [
			'country'      => strtoupper($country),
			'page'         => $page,
			'countPerPage' => $per_page,
		], 60);

		return [
			'data'        => array_values(array_filter((array)($response['data'] ?? []), 'is_array')),
			'total_pages' => max(0, (int)($response['pagination']['lastPage'] ?? 0)),
		];
	}

	/**
	 * Küldemény rögzítése (datasync=1 esetén címke nélkül).
	 */
	public function create(array $payload): array {
		return $this->client->post('shipment/new', $payload, 90);
	}

	public function label(string $identifier, string $format = 'a6'): string {
		return $this->client->download(sprintf('shipment/download/%s/%s', rawurlencode($identifier), $format === 'a4' ? 'a4' : 'a6'));
	}

	public function delete(string $identifier): void {
		$this->client->delete('shipment/delete/' . rawurlencode($identifier));
	}

	/**
	 * Küldemények állapota azonosítók alapján (egy oldal).
	 *
	 * @param array<int, string> $identifiers
	 * @return array{data: array<int, array<string, mixed>>, total_pages: int}
	 */
	public function list(array $identifiers, int $page = 1): array {
		$response = $this->client->get('shipment/list', [
			'identifiers'  => array_values($identifiers),
			'page'         => $page,
			'countPerPage' => 100,
		]);

		return [
			'data'        => array_values(array_filter((array)($response['data'] ?? []), 'is_array')),
			'total_pages' => max(1, (int)($response['pagination']['total_pages'] ?? 1)),
		];
	}

	/**
	 * Egy küldemény állapottörténete.
	 */
	public function history(string $identifier): array {
		$response = $this->client->get('shipment/history/' . rawurlencode($identifier));

		return isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;
	}
}
