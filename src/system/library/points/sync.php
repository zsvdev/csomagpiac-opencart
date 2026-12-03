<?php
/**
 * Csomagpont-szinkron lépésenként: típusonként a hazai pontok (locations/list), majd a kiválasztott
 * országok Packeta pontjai (packeta/points). Egy lépés egy API-oldal, így az admin folyamatjelzővel,
 * a cron pedig időkerettel futtatja végig.
 *
 * Hiba esetén a meglévő pontok megmaradnak; a teljes letöltés után törlődnek a megszűnt pontok.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Points;

use Opencart\System\Library\Extension\Csomagpiac\Api\ApiException;
use Opencart\System\Library\Extension\Csomagpiac\Carriers\Packeta;
use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;

class Sync {
	public const STATE = 'points_state';

	public const CHAIN = 'points_chain';

	private const PER_PAGE = 500;

	private const MAX_PAGES = 500;

	public function __construct(private Csomagpiac $csp) {}

	/**
	 * A hazai módok csomagpont-típusai (a Packeta nélkül).
	 *
	 * @return array<int, int>
	 */
	public function domesticTypes(): array {
		$types = [];

		foreach ($this->csp->carriers()->all() as $carrier) {
			if ($carrier->isPoint() && !$carrier->isForeign()) {
				$types = array_merge($types, $carrier->pointTypes);
			}
		}

		$types = array_values(array_diff(array_unique(array_map('intval', $types)), self::packetaTypes()));
		sort($types);

		return $types;
	}

	/**
	 * @return array<int, int>
	 */
	public static function packetaTypes(): array {
		return [Packeta::TYPE_POINT, Packeta::TYPE_BOX, Packeta::TYPE_PARTNER];
	}

	/**
	 * Új szinkron indítása (a futó lánc felülíródik).
	 */
	public function start(): array {
		$account = $this->csp->account();
		$account->snapshot(true);

		$packeta = $account->packetaOptions() === null ? null : $this->csp->packeta()->pointCountries();

		$chain = [
			'id'         => gmdate('Y-m-d H:i:s'),
			'phase'      => 'domestic',
			'types'      => $this->domesticTypes(),
			'type_index' => 0,
			'countries'  => $packeta,
			'country_index' => 0,
			'page'       => 1,
			'total_pages' => 0,
			'count'      => 0,
			'domestic_complete' => true,
			'status'     => 'running',
			'error'      => null,
			'started_at' => time(),
		];

		$this->csp->state()->set(self::CHAIN, $chain);

		return $chain;
	}

	public function chain(): ?array {
		$chain = $this->csp->state()->get(self::CHAIN);

		return is_array($chain) ? $chain : null;
	}

	/**
	 * Egy lépés (egy API-oldal) végrehajtása.
	 */
	public function step(): array {
		$chain = $this->chain();

		if ($chain === null || $chain['status'] !== 'running') {
			return $chain ?? ['status' => 'idle'];
		}

		try {
			if ($chain['phase'] === 'domestic') {
				$chain = $this->stepDomestic($chain);
			} elseif ($chain['phase'] === 'packeta') {
				$chain = $this->stepPacketa($chain);
			}
		} catch (\Throwable $e) {
			$where = $chain['phase'] === 'domestic' ? 'type ' . ($chain['types'][$chain['type_index']] ?? '?') : 'Packeta ' . ($chain['countries'][$chain['country_index']] ?? '?');

			$this->csp->logger()->error(sprintf('Pickup point sync failed (%s, page %d): %s (existing points are kept)', $where, $chain['page'], $e->getMessage()));

			$chain['status'] = 'failed';
			$chain['error'] = $e->getMessage();
			$this->csp->state()->set(self::CHAIN, $chain);
			$this->saveState(['error' => $e->getMessage(), 'failed_at' => time()]);

			return $chain;
		}

		if ($chain['phase'] === 'done') {
			$chain = $this->finish($chain);
		}

		$this->csp->state()->set(self::CHAIN, $chain);

		return $chain;
	}

	/**
	 * A teljes szinkron egyben (cron), időkerettel. Ha kifut az időből, a következő futás folytatja.
	 */
	public function runAll(int $seconds = 240): array {
		$chain = $this->chain();

		if ($chain === null || $chain['status'] !== 'running' || (time() - (int)$chain['started_at']) > 6 * 3600) {
			$chain = $this->start();
		}

		$deadline = microtime(true) + $seconds;

		while ($chain['status'] === 'running' && microtime(true) < $deadline) {
			$chain = $this->step();
		}

		return $chain;
	}

	/**
	 * A folyamat aránya 0–100 (megközelítő).
	 */
	public static function progress(array $chain): int {
		if (($chain['status'] ?? '') !== 'running') {
			return 100;
		}

		$types = max(1, count((array)$chain['types']));
		$countries = is_array($chain['countries']) ? count($chain['countries']) : 0;
		$units = $types + $countries;
		$page_share = $chain['total_pages'] > 0 ? min(1, ($chain['page'] - 1) / $chain['total_pages']) : 0;
		$done = $chain['phase'] === 'domestic' ? $chain['type_index'] + $page_share : $types + $chain['country_index'] + $page_share;

		return (int)min(99, floor($done / max(1, $units) * 100));
	}

	private function stepDomestic(array $chain): array {
		$types = (array)$chain['types'];

		if ($chain['type_index'] >= count($types)) {
			return $this->toPacketa($chain);
		}

		$type_id = (int)$types[$chain['type_index']];
		$result = $this->csp->parcelApi()->locations($chain['page'], self::PER_PAGE, $type_id);

		$chain['count'] += $this->csp->points()->upsert($result['data'], $chain['id']);
		$chain['total_pages'] = $result['total_pages'];

		$done = $result['data'] === [] || $chain['page'] >= $result['total_pages'];

		if (!$done && $chain['page'] >= self::MAX_PAGES) {
			$done = true;
			$chain['domestic_complete'] = false;
		}

		if ($done) {
			$chain['type_index']++;
			$chain['page'] = 1;
			$chain['total_pages'] = 0;

			if ($chain['type_index'] >= count($types)) {
				return $this->toPacketa($chain);
			}
		} else {
			$chain['page']++;
		}

		return $chain;
	}

	private function toPacketa(array $chain): array {
		// A megszűnt hazai pontok törlése (csak teljes letöltés után).
		if ($chain['domestic_complete'] && $chain['count'] > 0) {
			$removed = $this->csp->points()->deleteTypesOlderThan($chain['id'], $this->domesticTypes());
			$chain['removed'] = ($chain['removed'] ?? 0) + $removed;
		}

		$chain['domestic_count'] = $chain['count'];
		$chain['phase'] = is_array($chain['countries']) ? 'packeta' : 'done';
		$chain['page'] = 1;
		$chain['total_pages'] = 0;

		return $chain;
	}

	private function stepPacketa(array $chain): array {
		$countries = (array)$chain['countries'];

		if ($chain['country_index'] >= count($countries)) {
			$chain['phase'] = 'done';

			return $chain;
		}

		$country = (string)$countries[$chain['country_index']];
		$result = $this->csp->parcelApi()->packetaPoints($country, $chain['page'], self::PER_PAGE);
		$by_code = array_column($this->csp->packeta()->options() ?? [], null, 'code');
		$points = array_values(array_filter(array_map(static fn(array $point) => Packeta::pointFromApi($point, $by_code), $result['data'])));

		$chain['count'] += $this->csp->points()->upsert($points, $chain['id']);
		$chain['total_pages'] = $result['total_pages'];

		if ($result['data'] === [] || $chain['page'] >= $result['total_pages'] || $chain['page'] >= self::MAX_PAGES) {
			$chain['country_index']++;
			$chain['page'] = 1;
			$chain['total_pages'] = 0;

			if ($chain['country_index'] >= count($countries)) {
				$chain['phase'] = 'done';
			}
		} else {
			$chain['page']++;
		}

		return $chain;
	}

	private function finish(array $chain): array {
		// A Packeta pontok takarítása: teljes letöltés után a megszűnt / már nem kért országok pontjai.
		if (is_array($chain['countries'])) {
			$chain['removed'] = ($chain['removed'] ?? 0) + $this->csp->points()->deleteTypesOlderThan($chain['id'], self::packetaTypes());
		}

		$chain['status'] = 'done';
		$chain['finished_at'] = time();

		$total = array_sum($this->csp->points()->counts());

		$this->csp->logger()->info(sprintf('Pickup point sync: %d points downloaded, %d removed, %d stored.', $chain['count'], $chain['removed'] ?? 0, $total));

		$this->saveState([
			'count'     => $total,
			'synced_at' => time(),
			'error'     => null,
			'version'   => substr(md5($chain['id'] . $chain['count']), 0, 12),
		]);

		return $chain;
	}

	public function state(): array {
		$state = $this->csp->state()->get(self::STATE, []);
		$state = is_array($state) ? $state : [];

		return [
			'count'     => (int)($state['count'] ?? 0),
			'synced_at' => (int)($state['synced_at'] ?? 0),
			'error'     => isset($state['error']) && is_string($state['error']) ? $state['error'] : null,
			'failed_at' => (int)($state['failed_at'] ?? 0),
			'version'   => (string)($state['version'] ?? '0'),
		];
	}

	private function saveState(array $changes): void {
		$state = $this->csp->state()->get(self::STATE, []);
		$this->csp->state()->set(self::STATE, array_merge(is_array($state) ? $state : [], $changes));
	}

	/**
	 * Kell-e szinkron (még nincs pont, vagy az utolsó sikeres szinkron több mint egy napja volt).
	 */
	public function isDue(): bool {
		$state = $this->state();

		return $this->csp->settings()->hasToken() && ($state['count'] === 0 || $state['synced_at'] < time() - 86400 + 600);
	}
}
