<?php
/**
 * Utánvét díja: ha Csomagpiac szállítási mód és utánvétes fizetés van kiválasztva, a mód utánvét díja
 * külön sorként kerül a rendelés összesítőjébe.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\Catalog\Model\Extension\Csomagpiac\Total;

use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac as Csp;

class CsomagpiacCod extends \Opencart\System\Engine\Model {
	/**
	 * @param array<int, array<string, mixed>> $totals
	 * @param array<int, float>                $taxes
	 */
	public function getTotal(array &$totals, array &$taxes, float &$total): void {
		if (!$this->cart->hasShipping() || !class_exists(Csp::class)) {
			return;
		}

		$csp = Csp::get($this->registry);

		if (!$csp->settings()->isEnabled()) {
			return;
		}

		$fee = $csp->checkout()->codFee();

		if ($fee <= 0) {
			return;
		}

		$this->load->language('extension/csomagpiac/total/csomagpiac_cod');

		$tax_class_id = $csp->settings()->taxClassId();

		if ($tax_class_id && $csp->settings()->costsIncludeTax()) {
			$factor = $this->tax->calculate(100.0, $tax_class_id, true) / 100.0;
			$fee = $factor > 0 ? round($fee / $factor, 4) : $fee;
		}

		if ($tax_class_id) {
			foreach ($this->tax->getRates($fee, $tax_class_id) as $tax_rate) {
				$taxes[$tax_rate['tax_rate_id']] = ($taxes[$tax_rate['tax_rate_id']] ?? 0) + $tax_rate['amount'];
			}
		}

		$totals[] = [
			'extension'  => 'csomagpiac',
			'code'       => 'csomagpiac_cod',
			'title'      => $this->language->get('text_cod_fee'),
			'value'      => $fee,
			'sort_order' => (int)$this->config->get('total_csomagpiac_cod_sort_order'),
		];

		$total += $fee;
	}
}
