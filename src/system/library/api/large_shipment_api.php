<?php
/**
 * Nagycsomag (API 1.1+) végpontok: Pannon XP.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Api;

class LargeShipmentApi {
	public function __construct(private Client $client) {}

	/**
	 * Az ügyfélnek engedélyezett nagycsomag-szállítók a választható értékekkel és korlátokkal.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function handlers(): array {
		$response = $this->client->get('largeshipment/handlers');

		return array_values(array_filter((array)($response['data'] ?? []), 'is_array'));
	}

	public function create(array $payload): array {
		return $this->client->post('largeshipment/new', $payload, 90);
	}

	public function finalize(string $identifier): array {
		return $this->client->post('largeshipment/finalize/' . rawurlencode($identifier), [], 90);
	}

	public function status(string $identifier): array {
		return $this->client->get('largeshipment/status/' . rawurlencode($identifier));
	}

	/**
	 * @param array<int, string> $identifiers
	 * @return array{data: array<int, array<string, mixed>>, total_pages: int}
	 */
	public function list(array $identifiers, int $page = 1): array {
		$response = $this->client->get('largeshipment/list', [
			'identifiers'  => array_values($identifiers),
			'page'         => $page,
			'countPerPage' => 100,
		]);

		return [
			'data'        => array_values(array_filter((array)($response['data'] ?? []), 'is_array')),
			'total_pages' => max(1, (int)($response['pagination']['total_pages'] ?? 1)),
		];
	}

	public function label(string $identifier, string $format = 'a6'): string {
		return $this->client->download(sprintf('largeshipment/label/%s/%s', rawurlencode($identifier), $format === 'a4' ? 'a4' : 'a6'));
	}

	public function delete(string $identifier): void {
		$this->client->delete('largeshipment/delete/' . rawurlencode($identifier));
	}
}
