<?php
/**
 * A pénztár állapota: a választott Csomagpiac mód, az átvételi pont és az utánvét szabályai.
 *
 * A választott pontokat szállítási módonként a munkamenet tárolja (csomagpiac_points[kulcs]).
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Checkout;

use Opencart\System\Library\Extension\Csomagpiac\Carriers\Carrier;
use Opencart\System\Library\Extension\Csomagpiac\Carriers\Packeta;
use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;

class CheckoutState {
	public const SESSION_KEY = 'csomagpiac_points';

	public function __construct(private Csomagpiac $csp) {}

	private function session(): array {
		$session = $this->csp->registry()->get('session');

		return $session ? $session->data : [];
	}

	/**
	 * A munkamenetben választott Csomagpiac szállítási mód.
	 */
	public function carrier(): ?Carrier {
		$code = (string)($this->session()['shipping_method']['code'] ?? '');

		return $this->csp->carriers()->fromShippingCode($code);
	}

	public function shippingCountry(): string {
		return strtoupper((string)($this->session()['shipping_address']['iso_code_2'] ?? ''));
	}

	/**
	 * A módhoz választott pont, ha még érvényes (létezik a ponttáblában és a cím országához illik).
	 */
	public function point(Carrier $carrier): ?array {
		$stored = $this->session()[self::SESSION_KEY][$carrier->key] ?? null;

		if (!is_array($stored) || empty($stored['id'])) {
			return null;
		}

		return $this->validPoint($carrier, (string)$stored['id']);
	}

	/**
	 * A pont ellenőrzése: a mód pont-típusai közt van, és külföldi (Packeta) módnál a szállítási cím országában.
	 */
	public function validPoint(Carrier $carrier, string $point_id): ?array {
		if (!$carrier->isPoint() || $point_id === '') {
			return null;
		}

		$point = $this->csp->points()->find($point_id, $carrier->pointTypes);

		if (!$point) {
			return null;
		}

		$country = $this->shippingCountry();

		if ($carrier->isForeign() && $country !== '' && $point['country'] !== $country) {
			return null;
		}

		return $point;
	}

	public function remember(Carrier $carrier, array $point): void {
		$session = $this->csp->registry()->get('session');
		$points = (array)($session->data[self::SESSION_KEY] ?? []);
		$points[$carrier->key] = $point;
		$session->data[self::SESSION_KEY] = $points;
	}

	/**
	 * Hiányzik-e a pont a választott módhoz (ilyenkor a rendelés nem véglegesíthető).
	 */
	public function isPointMissing(): bool {
		$carrier = $this->carrier();

		return $carrier !== null && $carrier->isPoint() && $this->point($carrier) === null;
	}

	/**
	 * Kérhető-e utánvét a választott móddal (csak Packetánál van korlát).
	 */
	public function codAllowed(): bool {
		$carrier = $this->carrier();

		if (!$carrier || $carrier->handler !== Packeta::HANDLER || $this->csp->packeta()->options() === null) {
			return true;
		}

		$packeta = $this->csp->packeta();
		$country = $this->shippingCountry();

		if ($carrier->isPoint()) {
			$point = $this->point($carrier);

			return $point
				? $packeta->codAllowed($country, [Packeta::pointMode((string)$point['id'])])
				: $packeta->codAllowed($country, [Packeta::MODE_POINT]) || $packeta->codAllowed($country, [Packeta::MODE_PARTNER_POINT]);
		}

		return $packeta->codAllowed($country, [Packeta::MODE_HOME]);
	}

	/**
	 * A választott mód utánvét díja (a beállított pénznemben, 0 = nincs).
	 */
	public function codFee(): float {
		$carrier = $this->carrier();

		if (!$carrier) {
			return 0.0;
		}

		$payment = (string)($this->session()['payment_method']['code'] ?? '');

		if ($payment === '' || !$this->csp->settings()->isCodPayment($payment)) {
			return 0.0;
		}

		$fee = (float)str_replace([' ', ','], ['', '.'], (string)($this->csp->settings()->method($carrier->key)['cod_cost'] ?? '0'));

		return max(0.0, $fee);
	}

	/**
	 * A pont megjelenítendő neve (rendelés szállítási mód neve, admin).
	 */
	public static function describe(array $point): string {
		$address = trim(sprintf('%s %s, %s', $point['zip'] ?? '', $point['city'] ?? '', $point['address'] ?? ''), ' ,');

		return trim((string)($point['name'] ?? '')) . ($address !== '' ? ' (' . $address . ')' : '');
	}
}
