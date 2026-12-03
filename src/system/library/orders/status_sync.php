<?php
/**
 * Küldemény-státuszok szinkronizálása a Csomagpiacból, és a rendelésstátusz beállítása a leképezés alapján.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Orders;

use Opencart\System\Library\Extension\Csomagpiac\Api\ApiException;
use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;
use Opencart\System\Library\Extension\Csomagpiac\I18n;

class StatusSync {
	public const LAST_RUN = 'status_sync_last_run';

	private const CHUNK = 50;

	/**
	 * Ennyi napnál régebbi rendeléseket az automatikus szinkron már nem néz.
	 */
	public const MAX_AGE_DAYS = 60;

	public function __construct(private Csomagpiac $csp) {}

	/**
	 * Az automatikus szinkron időköze másodpercben (0 = kikapcsolva).
	 */
	public function interval(): int {
		return match ($this->csp->settings()->string('status_sync')) {
			'hourly'        => 3600,
			'twice_per_day' => 43200,
			'once_per_day'  => 86400,
			default         => 0,
		};
	}

	/**
	 * Esedékes-e az automatikus szinkron (a cron óránként hívja).
	 */
	public function isDue(): bool {
		$interval = $this->interval();

		if ($interval === 0 || !$this->csp->settings()->hasToken()) {
			return false;
		}

		return (int)$this->csp->state()->get(self::LAST_RUN, 0) <= time() - $interval + 300;
	}

	/**
	 * @return array<int, int>
	 */
	public function pendingOrderIds(): array {
		$excluded = array_map('intval', $this->csp->settings()->getArray('status_sync_excluded'));

		return $this->csp->shipments()->pendingOrderIds(self::MAX_AGE_DAYS, $excluded);
	}

	/**
	 * Az összes nyitott küldemény frissítése (cron vagy kézi indítás).
	 *
	 * @return array{success: bool, message: string, updated: int, checked: int}
	 */
	public function runAll(string $trigger = 'scheduled'): array {
		$ids = $this->pendingOrderIds();

		if (!$ids) {
			$this->csp->state()->set(self::LAST_RUN, time());

			return ['success' => true, 'message' => I18n::t('There are no open shipments to sync.'), 'updated' => 0, 'checked' => 0];
		}

		$result = $this->sync($ids);
		$this->csp->logger()->log($result['success'] ? 'info' : 'error', sprintf('%s status sync: %d orders checked – %s', ucfirst($trigger), count($ids), $result['message']));

		return $result + ['checked' => count($ids)];
	}

	/**
	 * A megadott rendelések küldeményeinek frissítése.
	 *
	 * @param array<int, int> $order_ids
	 * @return array{success: bool, message: string, updated: int}
	 */
	public function sync(array $order_ids): array {
		$parcel = [];
		$large = [];

		foreach ($order_ids as $order_id) {
			$shipment = $this->csp->shipments()->find((int)$order_id);

			if (!$shipment || !$shipment->exists()) {
				continue;
			}

			if ($shipment->isLarge()) {
				$large[$shipment->identifier()] = $shipment;
			} else {
				$parcel[$shipment->identifier()] = $shipment;
			}
		}

		if (!$parcel && !$large) {
			return ['success' => false, 'message' => I18n::t('None of the selected orders has a Csomagpiac shipment.'), 'updated' => 0];
		}

		$updated = 0;
		$errors = [];

		foreach ([[$parcel, false], [$large, true]] as [$group, $is_large]) {
			try {
				$updated += $this->syncGroup($group, $is_large);
			} catch (ApiException $e) {
				$errors[] = $e->getMessage();
			}
		}

		$this->csp->state()->set(self::LAST_RUN, time());

		if ($errors) {
			return ['success' => false, 'message' => implode(' ', array_unique($errors)), 'updated' => $updated];
		}

		return ['success' => true, 'message' => I18n::t('%d shipment status(es) checked.', $updated), 'updated' => $updated];
	}

	/**
	 * @param array<string, Shipment> $shipments azonosító => küldemény
	 * @throws ApiException API hibánál.
	 */
	private function syncGroup(array $shipments, bool $large): int {
		$updated = 0;

		foreach (array_chunk(array_keys($shipments), self::CHUNK) as $identifiers) {
			$identifiers = array_map('strval', $identifiers);
			$page = 1;

			do {
				$result = $large ? $this->csp->largeApi()->list($identifiers, $page) : $this->csp->parcelApi()->list($identifiers, $page);

				foreach ($result['data'] as $item) {
					$ident = (string)($item['cspIdentifier'] ?? '');

					if (!isset($shipments[$ident])) {
						continue;
					}

					$status = $large ? ShipmentStatus::fromLarge((string)($item['status']['id'] ?? '')) : (int)($item['statusId'] ?? 0);

					if ($status > 0) {
						$this->updateShipment($shipments[$ident], $status, $item);
						$updated++;
					}
				}

				$page++;
			} while ($page <= $result['total_pages'] && $page <= 50);
		}

		return $updated;
	}

	private function updateShipment(Shipment $shipment, int $status, array $item): void {
		$previous = $shipment->status();

		if (!empty($item['handlerIdentifier']) && $shipment->handlerIdentifier() === '') {
			$shipment->data['handler_identifier'] = (string)$item['handlerIdentifier'];
		}

		if (!empty($item['trackingUrl'])) {
			$shipment->data['tracking_url'] = (string)$item['trackingUrl'];
		}

		$shipment->setStatus($status);
		$this->csp->shipments()->save($shipment);

		if ($previous !== $status) {
			$this->csp->logger()->info(sprintf('Order #%d: shipment status %d → %d (%s)', $shipment->orderId(), $previous, $status, ShipmentStatus::label($status)));
			$this->csp->orderHistory()->note($shipment->orderId(), I18n::t('Csomagpiac: shipment status changed to "%s".', ShipmentStatus::label($status)));
			$this->applyOrderStatus($shipment->orderId(), $status);
		}
	}

	/**
	 * A rendelésstátusz beállítása a leképezés szerint; a $customer_comment (pl. követési link) akkor is
	 * a vásárlóhoz kerül, ha a státusz nem változik.
	 */
	public function applyOrderStatus(int $order_id, int $status, string $customer_comment = ''): void {
		$settings = $this->csp->settings();
		$history = $this->csp->orderHistory();
		$current = $history->currentStatusId($order_id);
		$target = $settings->statusMapping()[$status] ?? 0;

		// A még le nem zárt (0 státuszú) pénztári rendelést nem módosítjuk.
		if ($current <= 0) {
			return;
		}

		$change = $target > 0 && $target !== $current;

		if (!$change && $customer_comment === '') {
			return;
		}

		$notify = ($customer_comment !== '' && $settings->bool('tracking_notify')) || ($change && $settings->bool('status_mapping_notify'));

		$history->addHistory($order_id, $change ? $target : $current, $customer_comment, $notify);

		if ($change) {
			$history->note($order_id, I18n::t('Csomagpiac: order status updated by shipment status "%s".', ShipmentStatus::label($status)));
		}
	}
}
