<?php
/**
 * A csomag API (shipment/new) kérése egy rendelésből.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Orders;

use Opencart\System\Library\Extension\Csomagpiac\Carriers\Carrier;
use Opencart\System\Library\Extension\Csomagpiac\Carriers\Packeta;
use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;
use Opencart\System\Library\Extension\Csomagpiac\I18n;

class ParcelPayload {
	public function __construct(private Csomagpiac $csp) {}

	/**
	 * @throws \InvalidArgumentException Hiányzó kötelező adatnál vagy túl nagy biztosított értéknél.
	 */
	public function build(array $order, Carrier $carrier, Shipment $shipment, bool $data_only): array {
		$data = $this->csp->orderData();
		$recipient = $data->recipient($order);
		$services = [];

		if ($carrier->isPoint()) {
			$point_id = $shipment->pointId();

			if ($point_id === '') {
				throw new \InvalidArgumentException(I18n::t('No pickup point is selected for this order.'));
			}

			$services[] = [
				// Packetánál a pont dönti el a szolgáltatást (átvevőhely / Z-BOX vagy partner átvevőpont).
				'name'  => $carrier->handler === Packeta::HANDLER ? Packeta::pointService($point_id) : $carrier->service,
				'value' => $point_id,
			];
		} elseif ($carrier->service !== null && $carrier->serviceValue !== null) {
			$services[] = ['name' => $carrier->service, 'value' => $carrier->serviceValue];
		}

		$automata = $this->usesAutomata($carrier, $shipment);

		if ($automata) {
			$services[] = ['name' => $carrier->automataService(), 'value' => 1];
		}

		$weights = $this->weights($order, $shipment, $carrier->singlePackage || $automata);
		$address = trim($recipient['address'] . ' ' . $recipient['address2']);

		$payload = [
			'pickupPointId'        => $data->senderLocation($shipment),
			'recipientName'        => OrderData::truncate($recipient['name'], 40),
			'recipientCountryCode' => $recipient['country'] ?: 'HU',
			'recipientZip'         => $recipient['zip'],
			'recipientCity'        => OrderData::truncate($recipient['city'], 40),
			'recipientAddress'     => OrderData::truncate($address, 40),
			'recipientPhone'       => OrderData::truncate($recipient['phone'], 20),
			'recipientEmail'       => $recipient['email'],
			'observation'          => $data->note($order, 100),
			'reference'            => OrderData::truncate((string)$order['order_id'], 100),
			'cashOnDelivery'       => $data->codAmount($order, $shipment),
			'packageCount'         => count($weights),
			'weights'              => $weights,
			'weightUnit'           => 'kg',
			'services'             => $services,
			'sourceId'             => Csomagpiac::SOURCE_ID,
			'sourceKey'            => $data->sourceKey($order),
		];

		// 40 karakternél hosszabb cím: második sor.
		if (mb_strlen($address) > 40) {
			$payload['recipientAddress'] = OrderData::truncate($recipient['address'], 40);
			$payload['recipientAddress2'] = OrderData::truncate($recipient['address2'], 40);
		}

		if ($payload['pickupPointId'] === '') {
			unset($payload['pickupPointId']);
		}

		if ($carrier->handler === Packeta::HANDLER) {
			$payload['cashOnDelivery'] = Packeta::roundCod($payload['cashOnDelivery']);
			$this->validatePacketa($shipment, $payload);

			$size = $this->packetaPackageSize($order, $shipment);

			if ($size !== null) {
				$payload['packageSizes'] = [$size];
			} elseif ($carrier->isPoint() && Packeta::requiresSize($shipment->pointId())) {
				throw new \InvalidArgumentException(I18n::t('This pickup point (InPost parcel locker) requires the package size. Enter the length, width and height of the package, or set the Packeta default package size in the Csomagpiac settings.'));
			}
		}

		if ($payload['cashOnDelivery'] === 0) {
			unset($payload['cashOnDelivery']);
		}

		$insured_value = (new Insurance($this->csp))->value($order, $carrier, $shipment, $automata);

		if ($insured_value > 0) {
			$payload['insuredValue'] = $insured_value;
		}

		if ($data_only) {
			$payload['datasync'] = 1;
		}

		return $payload;
	}

	/**
	 * @throws \InvalidArgumentException Ha a küldemény Packetával nem adható fel.
	 */
	private function validatePacketa(Shipment $shipment, array $payload): void {
		$country = strtoupper((string)$payload['recipientCountryCode']);

		if ($country === 'HU') {
			throw new \InvalidArgumentException(I18n::t('Packeta only delivers abroad; this order has a Hungarian shipping address.'));
		}

		if (trim((string)$payload['recipientEmail']) === '' || trim((string)$payload['recipientPhone']) === '') {
			throw new \InvalidArgumentException(I18n::t('Packeta requires both the recipient\'s email address and phone number.'));
		}

		$packeta = $this->csp->packeta();

		if ($payload['cashOnDelivery'] <= 0 || $packeta->options() === null) {
			return;
		}

		$mode = $shipment->pointId() !== '' ? Packeta::pointMode($shipment->pointId()) : Packeta::MODE_HOME;

		if (!$packeta->codAllowed($country, [$mode])) {
			throw new \InvalidArgumentException(I18n::t('Cash on delivery is not available with Packeta to this country / delivery method. The order needs a prepaid payment method or a different shipping method.'));
		}
	}

	/**
	 * A Packeta csomag mérete (cm): a rendelésnél megadott, különben a legnagyobb termék mérete,
	 * különben az alapértelmezett méret a beállításokból.
	 */
	public function packetaPackageSize(array $order, Shipment $shipment): ?array {
		return $shipment->packageSize() ?? $this->packetaAutomaticSize($order);
	}

	public function packetaAutomaticSize(array $order): ?array {
		return Shipment::normalizeSize($this->csp->orderData()->largestDimensionsCm((int)$order['order_id'])) ?? $this->defaultPacketaSize();
	}

	public function defaultPacketaSize(): ?array {
		$settings = $this->csp->settings();

		return Shipment::normalizeSize([
			'length' => $settings->string('packeta_size_length'),
			'width'  => $settings->string('packeta_size_width'),
			'height' => $settings->string('packeta_size_height'),
		]);
	}

	/**
	 * Automatából adja-e fel: a rendelésnél beállított érték, különben a mód alapbeállítása.
	 */
	public function usesAutomata(Carrier $carrier, Shipment $shipment): bool {
		if (!$carrier->hasAutomata()) {
			return false;
		}

		$override = $shipment->automata();

		return $override ?? (bool)(int)$this->csp->settings()->method($carrier->key)['automata'];
	}

	/**
	 * Csomagonkénti súlyok kg-ban; üresen a rendelés súlya (vagy az alapértelmezett súly).
	 *
	 * @return array<int, float>
	 */
	public function weights(array $order, Shipment $shipment, bool $single_package): array {
		$default = $this->csp->settings()->defaultWeightKg();
		$weights = [];

		foreach ($shipment->packageWeights() as $index => $weight) {
			if ($index === 1) {
				$order_weight = $this->csp->orderData()->weightKg((int)$order['order_id']);
				$weights[] = round($weight ?? ($order_weight > 0 ? $order_weight : $default), 2);
			} elseif (!$single_package) {
				$weights[] = round($weight ?? $default, 2);
			}
		}

		return $weights;
	}
}
