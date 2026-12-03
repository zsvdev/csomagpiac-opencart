<?php
/**
 * A Packeta (csak külföldi kézbesítés) szabályai a Csomagpiac API 1.6 alapján.
 *
 * A kézbesítési opciókat (ország, mód, utánvét) a GET /packeta/options adja, a fiók adataival együtt
 * gyorsítótárazva. Házhozszállítás: garantalt_futar = packeta; pontra: packeta_atvevohely (Packeta
 * átvevőhely / Z-BOX) vagy packeta_partnerpont (partner átvevőpont, azonosítója "{carrierId}:{pontkód}").
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Carriers;

use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;

class Packeta {
	public const HANDLER = 'packeta';

	public const MODE_POINT = 'pp';

	public const MODE_HOME = 'hd';

	public const MODE_PARTNER_POINT = 'carrier_pp';

	public const SERVICE_POINT = 'packeta_atvevohely';

	public const SERVICE_PARTNER_POINT = 'packeta_partnerpont';

	public const TYPE_POINT = 13;

	public const TYPE_BOX = 14;

	public const TYPE_PARTNER = 15;

	/**
	 * A legnagyobb (számlázható) súly kg-ban.
	 */
	public const MAX_WEIGHT_KG = 15.0;

	/**
	 * A forint utánvét 5-tel osztható összeg lehet.
	 */
	public const COD_ROUNDING = 5;

	/**
	 * Partner átvevőpont szállítók, amelyek kötelezően kérik a csomag méreteit (InPost, Lengyelország).
	 */
	public const SIZE_REQUIRED_CARRIER_IDS = [3060];

	public function __construct(private Csomagpiac $csp) {}

	/**
	 * A fiók Packeta opciói; null, ha még nem ismert.
	 */
	public function options(): ?array {
		return $this->csp->account()->packetaOptions();
	}

	/**
	 * @param array<int, string> $modes
	 * @return array<int, array<string, mixed>>
	 */
	public function optionsFor(string $country, array $modes): array {
		$country = strtoupper($country);

		return array_values(array_filter($this->options() ?? [], static fn(array $option) => $option['country'] === $country && in_array($option['mode'], $modes, true)));
	}

	/**
	 * @param array<int, string> $modes
	 */
	public function supports(string $country, array $modes): bool {
		$country = strtoupper($country);

		return $country !== '' && $country !== 'HU' && $this->optionsFor($country, $modes) !== [];
	}

	/**
	 * @param array<int, string> $modes
	 * @return array<int, string>
	 */
	public function countries(array $modes): array {
		$countries = [];

		foreach ($this->options() ?? [] as $option) {
			if (in_array($option['mode'], $modes, true)) {
				$countries[] = $option['country'];
			}
		}

		$countries = array_values(array_unique($countries));
		sort($countries);

		return $countries;
	}

	/**
	 * A csomagpontos kézbesítés országai: az elérhetők közül a beállításokban kiválasztottak (üres: mind).
	 *
	 * @return array<int, string>
	 */
	public function pointCountries(): array {
		return self::filterCountries($this->countries([self::MODE_POINT, self::MODE_PARTNER_POINT]), $this->csp->settings()->packetaPointCountries());
	}

	public static function filterCountries(array $available, array $selected): array {
		return $selected ? array_values(array_intersect($available, $selected)) : $available;
	}

	/**
	 * Kérhető-e utánvét az országba a megadott módok mindegyikénél (ismeretlen opciónál nem).
	 *
	 * @param array<int, string> $modes
	 */
	public function codAllowed(string $country, array $modes): bool {
		$options = $this->optionsFor($country, $modes);

		if ($options === []) {
			return false;
		}

		foreach ($options as $option) {
			if (empty($option['codAllowed'])) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Azoknak az opcióknak a nevei, amelyeknél nem kérhető utánvét.
	 *
	 * @return array<int, string>
	 */
	public static function codBlockedLabels(array $options): array {
		$labels = [];

		foreach ($options as $option) {
			if (empty($option['codAllowed'])) {
				$labels[] = (string)($option['label'] ?? '') !== '' ? (string)$option['label'] : (string)($option['code'] ?? '');
			}
		}

		$labels = array_values(array_unique(array_filter($labels)));
		sort($labels);

		return $labels;
	}

	/**
	 * A pont azonosítójából a pont módja: a partner átvevőpontoké "{carrierId}:{pontkód}".
	 */
	public static function pointMode(string $point_id): string {
		return str_contains($point_id, ':') ? self::MODE_PARTNER_POINT : self::MODE_POINT;
	}

	public static function requiresSize(string $point_id): bool {
		if (self::pointMode($point_id) !== self::MODE_PARTNER_POINT) {
			return false;
		}

		$carrier_id = strstr($point_id, ':', true);

		return ctype_digit((string)$carrier_id) && in_array((int)$carrier_id, self::SIZE_REQUIRED_CARRIER_IDS, true);
	}

	public static function pointService(string $point_id): string {
		return self::pointMode($point_id) === self::MODE_PARTNER_POINT ? self::SERVICE_PARTNER_POINT : self::SERVICE_POINT;
	}

	public static function roundCod(int $amount): int {
		return $amount > 0 ? (int)(round($amount / self::COD_ROUNDING) * self::COD_ROUNDING) : 0;
	}

	/**
	 * A GET /packeta/points elemének átalakítása a helyi pontlista (locations/list) formájára.
	 *
	 * @param array<string, array<string, mixed>> $options_by_code
	 */
	public static function pointFromApi(array $point, array $options_by_code): ?array {
		$id = trim((string)($point['pointId'] ?? ''));

		if ($id === '') {
			return null;
		}

		$option_code = (string)($point['option'] ?? '');
		$partner = ($point['service'] ?? '') === self::SERVICE_PARTNER_POINT || self::pointMode($id) === self::MODE_PARTNER_POINT;
		$name = trim((string)($point['name'] ?? ''));

		if (isset($point['typeId']) && in_array((int)$point['typeId'], [self::TYPE_POINT, self::TYPE_BOX, self::TYPE_PARTNER], true)) {
			$type_id = (int)$point['typeId'];
		} elseif ($partner) {
			$type_id = self::TYPE_PARTNER;
		} else {
			$type_id = stripos($name, 'z-box') !== false || stripos($name, 'zbox') !== false ? self::TYPE_BOX : self::TYPE_POINT;
		}

		return [
			'id'          => $id,
			'typeId'      => $type_id,
			'typeName'    => $partner ? self::partnerTypeName((string)($options_by_code[$option_code]['label'] ?? '')) : '',
			'handler'     => self::HANDLER,
			'name'        => $name,
			'countryCode' => (string)($point['country'] ?? ''),
			'zip'         => (string)($point['zip'] ?? ''),
			'city'        => (string)($point['city'] ?? ''),
			'address'     => (string)($point['address'] ?? ''),
			'lat'         => $point['latitude'] ?? null,
			'long'        => $point['longitude'] ?? null,
		];
	}

	/**
	 * "Lengyelország – InPost csomagautomata" → "InPost csomagautomata".
	 */
	public static function partnerTypeName(string $option_label): string {
		$parts = preg_split('/\s+[–-]\s+/u', $option_label, 2);

		return trim((string)($parts[1] ?? $option_label));
	}
}
