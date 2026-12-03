<?php
/**
 * A nagycsomag API (largeshipment/new) kérése egy rendelésből – Pannon XP.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Orders;

use Opencart\System\Library\Extension\Csomagpiac\Carriers\Registry;
use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;
use Opencart\System\Library\Extension\Csomagpiac\I18n;

class LargePayload {
	public const HANDLER = 'pannonxp';

	/**
	 * Pannon XP: 24 órás házhozszállítás.
	 */
	public const DELIVERY_MODE = 2;

	public const FALLBACK_MAX_BOX_KG = 39.0;

	public const MAX_BOXES = 99;

	public function __construct(private Csomagpiac $csp) {}

	/**
	 * A dobozonkénti súlykorlát kg-ban (API 1.4 óta maxBoxWeightKg; régebben maxItemWeightKg).
	 */
	public static function maxBoxWeightKg(?array $handler): float {
		foreach (['maxBoxWeightKg', 'maxItemWeightKg'] as $key) {
			$limit = $handler['limits'][$key] ?? null;

			if (is_numeric($limit) && (float)$limit > 0) {
				return (float)$limit;
			}
		}

		return self::FALLBACK_MAX_BOX_KG;
	}

	public function handler(): ?array {
		return $this->csp->account()->largeHandler(self::HANDLER);
	}

	/**
	 * Az alapértelmezett dobozlista: egy doboz a rendelés súlyával; ha az meghaladja a dobozonkénti
	 * korlátot, egyenlő részekre bontva.
	 *
	 * @return array<int, array{weight: float, length: int, width: int, height: int}>
	 */
	public function defaultBoxes(array $order): array {
		$settings = $this->csp->settings();
		$min_weight = max(1.0, $settings->float('pxp_min_weight'));
		$weight = max($min_weight, $this->csp->orderData()->weightKg((int)$order['order_id']));
		$max_weight = self::maxBoxWeightKg($this->handler());
		$count = (int)min(self::MAX_BOXES, max(1, ceil($weight / $max_weight)));
		$dimensions = $this->csp->orderData()->largestDimensionsCm((int)$order['order_id']) ?? $this->defaultDimensions();
		$per_box = round($weight / $count, 2);

		return array_fill(0, $count, ['weight' => $per_box] + $dimensions);
	}

	/**
	 * @return array{length: int, width: int, height: int}
	 */
	public function defaultDimensions(): array {
		$settings = $this->csp->settings();

		return [
			'length' => max(1, $settings->int('pxp_box_length')),
			'width'  => max(1, $settings->int('pxp_box_width')),
			'height' => max(1, $settings->int('pxp_box_height')),
		];
	}

	/**
	 * A dobozok: a mentett lista, vagy az alapértelmezett.
	 */
	public function boxes(array $order, Shipment $shipment): array {
		$boxes = $shipment->largeItems();

		return $boxes ?: $this->defaultBoxes($order);
	}

	/**
	 * A futár a feladási címről viszi el a dobozokat, ezért a nagy csomagnál kötelező.
	 * Ha sem a rendelésnél, sem a beállításokban nincs megadva, és a fiókban egyetlen cím van, azt használjuk.
	 *
	 * @throws \InvalidArgumentException Ha nem dönthető el, melyik címről induljon a küldemény.
	 */
	private function pickupPointId(Shipment $shipment): int {
		$location = (int)$this->csp->orderData()->senderLocation($shipment);

		if ($location > 0) {
			return $location;
		}

		$locations = array_keys($this->csp->account()->senderLocations());

		if (count($locations) === 1) {
			return (int)$locations[0];
		}

		throw new \InvalidArgumentException(I18n::t('Choose the pickup address for this shipment (Pannon XP needs it), or set a default pickup address in the settings.'));
	}

	/**
	 * @throws \InvalidArgumentException Hibás dobozadatnál.
	 */
	public function build(array $order, Shipment $shipment, array $boxes, bool $finalize): array {
		if (!$boxes) {
			throw new \InvalidArgumentException(I18n::t('Add at least one box.'));
		}

		$handler = $this->handler();
		$this->validateBoxes($boxes, $handler);

		$data = $this->csp->orderData();
		$recipient = $data->recipient($order);
		$category_id = $this->csp->settings()->int('pxp_category_id');

		$payload = [
			'handler'              => self::HANDLER,
			'deliveryMode'         => self::DELIVERY_MODE,
			'pickupPointId'        => $this->pickupPointId($shipment),
			'recipientName'        => OrderData::truncate($recipient['company'] !== '' && $recipient['company'] !== $recipient['name'] ? $recipient['name'] . ' (' . $recipient['company'] . ')' : $recipient['name'], 255),
			'recipientEmail'       => $recipient['email'],
			'recipientPhone'       => $recipient['phone'],
			'recipientCountryCode' => $recipient['country'] ?: 'HU',
			'recipientZip'         => $recipient['zip'],
			'recipientCity'        => OrderData::truncate($recipient['city'], 100),
			'recipientAddress'     => OrderData::truncate($recipient['address'], 255),
			'recipientAddress2'    => OrderData::truncate($recipient['address2'], 255),
			'description'          => $this->description($order),
			'items'                => array_map(static fn(array $box) => [
				'categoryId' => $category_id > 0 ? $category_id : 1,
				// Az API egész kilogrammot vár; felfelé kerekítünk.
				'weight'     => max(1, (int)ceil($box['weight'])),
				'length'     => max(1, (int)$box['length']),
				'width'      => max(1, (int)$box['width']),
				'height'     => max(1, (int)$box['height']),
			], array_values($boxes)),
			'smsNotification'      => $this->csp->settings()->bool('pxp_sms_notification'),
			'sourceId'             => Csomagpiac::SOURCE_ID,
			'sourceKey'            => $data->sourceKey($order),
			'finalize'             => $finalize,
		];

		$cod = $data->codAmount($order, $shipment);

		if ($cod > 0) {
			$payload['cashOnDelivery'] = $cod;
		}

		$carrier = $this->csp->carriers()->get('pannonxp');
		$insured_value = (new Insurance($this->csp))->value($order, $carrier, $shipment, false);

		if ($insured_value > 0) {
			$payload['insuredValue'] = $insured_value;
		}

		if ($payload['recipientAddress2'] === '') {
			unset($payload['recipientAddress2']);
		}

		return $payload;
	}

	/**
	 * @throws \InvalidArgumentException Ha egy doboz túllépi a korlátokat.
	 */
	public function validateBoxes(array $boxes, ?array $handler): void {
		if (count($boxes) > self::MAX_BOXES) {
			throw new \InvalidArgumentException(I18n::t('A shipment can contain at most %d boxes.', self::MAX_BOXES));
		}

		$limits = $handler['limits'] ?? [];
		$max = [
			'weight' => self::maxBoxWeightKg($handler),
			'length' => (float)($limits['maxItemLengthCm'] ?? 0),
			'width'  => (float)($limits['maxItemWidthCm'] ?? 0),
			'height' => (float)($limits['maxItemHeightCm'] ?? 0),
		];

		foreach (array_values($boxes) as $index => $box) {
			foreach (['weight', 'length', 'width', 'height'] as $field) {
				if ((float)$box[$field] <= 0) {
					throw new \InvalidArgumentException(I18n::t('Box #%d: weight and all dimensions are required.', $index + 1));
				}

				if ($max[$field] > 0 && (float)$box[$field] > $max[$field]) {
					throw new \InvalidArgumentException(I18n::t('Box #%1$d exceeds the carrier limit (%2$s %3$s).', $index + 1, I18n::number($max[$field], fmod($max[$field], 1.0) ? 1 : 0), $field === 'weight' ? 'kg' : 'cm'));
				}
			}
		}
	}

	private function description(array $order): string {
		$note = $this->csp->orderData()->note($order, 900);
		$reference = I18n::t('Order #%s', $order['order_id']);

		return OrderData::truncate($note !== '' ? $reference . ' – ' . $note : $reference, 1000);
	}
}
