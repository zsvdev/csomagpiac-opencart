<?php
/**
 * Értékbiztosítás (biztosított áruérték) a Pannon XP és az MPL küldeményekhez.
 *
 * A Csomagpiac csak ennél a két szállítónál adja tovább a biztosított értéket: a Pannon XP-nél a
 * nagycsomag API, az MPL-nél a csomag API insuredValue mezőjében. A többi szállítónál nem kerül a kérésbe.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Orders;

use Opencart\System\Library\Extension\Csomagpiac\Carriers\Carrier;
use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;
use Opencart\System\Library\Extension\Csomagpiac\I18n;

class Insurance {
	public const MAX_LARGE_FALLBACK = 500000;

	public const MAX_PARCEL = 1000000;

	public const MAX_MPL_LOCKER = 500000;

	public const MAX_MPL_LOCKER_DROP_OFF = 400000;

	public function __construct(private Csomagpiac $csp) {}

	public static function supports(Carrier $carrier): bool {
		return $carrier->isLarge() || $carrier->handler === 'mpl';
	}

	public static function settingKey(Carrier $carrier): string {
		return $carrier->isLarge() ? 'pxp_insurance' : 'mpl_insurance';
	}

	public static function maxLarge(?array $large_handler): int {
		$limit = $large_handler['limits']['maxInsuredValue'] ?? null;

		return is_numeric($limit) && (int)$limit > 0 ? (int)$limit : self::MAX_LARGE_FALLBACK;
	}

	public static function maxParcel(Carrier $carrier, bool $locker_drop_off): int {
		$max = $carrier->service === 'mpl_automata' ? self::MAX_MPL_LOCKER : self::MAX_PARCEL;

		return $locker_drop_off ? min($max, self::MAX_MPL_LOCKER_DROP_OFF) : $max;
	}

	/**
	 * A rendelésnél megadott érték (0 = nincs biztosítás), ennek hiányában bekapcsolt beállításnál
	 * a termékek értéke a korlátig.
	 *
	 * @throws \InvalidArgumentException Ha a megadott érték túllépi a korlátot.
	 */
	public static function resolve(string $override, int $goods_value, bool $insure_by_default, int $max): int {
		$override = trim($override);

		if ($override === '') {
			return $insure_by_default ? max(0, min($goods_value, $max)) : 0;
		}

		$value = max(0, (int)round((float)str_replace([',', ' '], ['.', ''], $override)));

		if ($value > $max) {
			throw new \InvalidArgumentException(I18n::t('The insured value can be at most %s Ft.', I18n::number($max)));
		}

		return $value;
	}

	/**
	 * A rendelés biztosítási korlátja Ft-ban (0, ha a szállító nem támogatja).
	 */
	public function limit(Carrier $carrier, Shipment $shipment, bool $automata): int {
		if ($carrier->isLarge()) {
			return self::maxLarge($this->csp->account()->largeHandler('pannonxp'));
		}

		return self::supports($carrier) ? self::maxParcel($carrier, $automata) : 0;
	}

	/**
	 * A beállítás szerinti alapérték (rendelésenkénti felülírás nélkül).
	 */
	public function defaultValue(array $order, Carrier $carrier, Shipment $shipment, bool $automata): int {
		if (!self::supports($carrier)) {
			return 0;
		}

		return self::resolve('', $this->csp->orderData()->goodsValue($order), $this->csp->settings()->bool(self::settingKey($carrier)), $this->limit($carrier, $shipment, $automata));
	}

	/**
	 * A kérésbe kerülő biztosított áruérték Ft-ban (0 = nincs biztosítás).
	 *
	 * @throws \InvalidArgumentException Ha a rendelésnél megadott érték túllépi a korlátot.
	 */
	public function value(array $order, Carrier $carrier, Shipment $shipment, bool $automata): int {
		if (!self::supports($carrier)) {
			return 0;
		}

		return self::resolve((string)$shipment->data['insured_value'], $this->csp->orderData()->goodsValue($order), $this->csp->settings()->bool(self::settingKey($carrier)), $this->limit($carrier, $shipment, $automata));
	}
}
