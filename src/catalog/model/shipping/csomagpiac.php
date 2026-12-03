<?php
/**
 * Csomagpiac szállítási díjak a pénztárban.
 *
 * Minden engedélyezett szállítási mód egy-egy ajánlat (csomagpiac.{kulcs}); a díjat a mód díjszabása adja.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\Catalog\Model\Extension\Csomagpiac\Shipping;

use Opencart\System\Library\Extension\Csomagpiac\Carriers\Carrier;
use Opencart\System\Library\Extension\Csomagpiac\Carriers\Packeta;
use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac as Csp;
use Opencart\System\Library\Extension\Csomagpiac\Orders\LargePayload;
use Opencart\System\Library\Extension\Csomagpiac\Shipping\CostCalculator;

class Csomagpiac extends \Opencart\System\Engine\Model {
	/**
	 * @param array<string, mixed> $address
	 * @return array<string, mixed>
	 */
	public function getQuote(array $address): array {
		$this->load->language('extension/csomagpiac/shipping/csomagpiac');

		$csp = Csp::get($this->registry);
		$settings = $csp->settings();

		if (!$settings->isEnabled() || !$csp->schema()->isInstalled()) {
			return [];
		}

		$country = strtoupper((string)($address['iso_code_2'] ?? ''));
		$weight = $this->cartWeightKg($csp);
		$total = (float)$this->cart->getTotal();
		$quotes = [];
		$sort = [];

		foreach ($csp->carriers()->all() as $carrier) {
			$method = $settings->method($carrier->key);

			if (empty($method['status']) || !$this->isAvailable($csp, $carrier, $method, $address, $country, $weight)) {
				continue;
			}

			$cost = CostCalculator::calculate($method, $weight, $total);

			if ($cost === null) {
				continue;
			}

			$tax_class_id = $settings->taxClassId();
			$net = $this->netCost($cost, $tax_class_id, $settings->costsIncludeTax());
			$title = trim((string)$method['title']) !== '' ? (string)$method['title'] : $carrier->defaultTitle();

			$quotes[$carrier->key] = [
				'code'         => $carrier->code(),
				'name'         => $title,
				'cost'         => $net,
				'tax_class_id' => $tax_class_id,
				'text'         => $this->currency->format($this->tax->calculate($net, $tax_class_id, (bool)$this->config->get('config_tax')), $this->session->data['currency'] ?? $this->config->get('config_currency')),
			];
			$sort[$carrier->key] = (int)$method['sort_order'];
		}

		if (!$quotes) {
			return [];
		}

		array_multisort($sort, SORT_ASC, $quotes);

		return [
			'code'       => 'csomagpiac',
			'name'       => $this->language->get('text_title'),
			'quote'      => $quotes,
			'sort_order' => $settings->int('sort_order'),
			'error'      => false,
		];
	}

	/**
	 * @param array<string, mixed> $method
	 * @param array<string, mixed> $address
	 */
	private function isAvailable(Csp $csp, Carrier $carrier, array $method, array $address, string $country, float $weight): bool {
		if ((int)$method['geo_zone_id'] > 0 && !$this->inGeoZone((int)$method['geo_zone_id'], $address)) {
			return false;
		}

		$account = $csp->account();

		// Ismeretlen fiókállapotnál nem rejtjük el a módot.
		if ($account->allowsHandler($carrier->handler) === false) {
			return false;
		}

		if ($carrier->requiresService !== null && $account->hasService($carrier->requiresService) === false) {
			return false;
		}

		if ($carrier->isForeign()) {
			$packeta = $csp->packeta();
			$countries = $carrier->isPoint() ? $packeta->pointCountries() : $packeta->countries([Packeta::MODE_HOME]);

			return $country !== 'HU' && in_array($country, $countries, true) && $weight <= Packeta::MAX_WEIGHT_KG;
		}

		if ($carrier->isLarge()) {
			$handler = $account->largeHandler(LargePayload::HANDLER);
			$countries = array_map('strtoupper', (array)($handler['countries'] ?? ['HU']));

			if ($country !== '' && !in_array($country, $countries, true)) {
				return false;
			}

			$max_kg = LargePayload::maxBoxWeightKg($handler);

			foreach ($this->cart->getProducts() as $product) {
				if (!$product['shipping'] || (int)$product['quantity'] <= 0) {
					continue;
				}

				$item_kg = $csp->orderData()->toKg((float)$product['weight'] / (int)$product['quantity'], (int)$product['weight_class_id']);

				if ($item_kg > $max_kg) {
					return false;
				}
			}

			return true;
		}

		// A hazai szállítók csak magyarországi címre visznek.
		return $country === 'HU';
	}

	/**
	 * @param array<string, mixed> $address
	 */
	private function inGeoZone(int $geo_zone_id, array $address): bool {
		$query = $this->db->query("SELECT 1 FROM `" . DB_PREFIX . "zone_to_geo_zone` WHERE `geo_zone_id` = '" . (int)$geo_zone_id . "' AND `country_id` = '" . (int)($address['country_id'] ?? 0) . "' AND (`zone_id` = '" . (int)($address['zone_id'] ?? 0) . "' OR `zone_id` = '0') LIMIT 1");

		return (bool)$query->num_rows;
	}

	private function cartWeightKg(Csp $csp): float {
		$weight = (float)$this->cart->getWeight();

		if ($weight <= 0) {
			return 0.0;
		}

		return $csp->orderData()->toKg($weight, (int)$this->config->get('config_weight_class_id'));
	}

	/**
	 * Bruttó díjnál a nettó visszaszámolása (százalékos adókulcsokkal).
	 */
	private function netCost(float $cost, int $tax_class_id, bool $includes_tax): float {
		if ($cost <= 0 || !$includes_tax || !$tax_class_id) {
			return $cost;
		}

		$factor = $this->tax->calculate(100.0, $tax_class_id, true) / 100.0;

		return $factor > 0 ? round($cost / $factor, 4) : $cost;
	}
}
