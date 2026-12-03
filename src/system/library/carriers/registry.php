<?php
/**
 * A Csomagpiac szállítási módok egyetlen igazságforrása.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Carriers;

use Opencart\System\Library\Extension\Csomagpiac\I18n;

class Registry {
	/**
	 * @var array<string, Carrier>|null
	 */
	private ?array $carriers = null;

	/**
	 * @return array<string, Carrier>
	 */
	public function all(): array {
		if ($this->carriers === null) {
			$this->carriers = [];

			foreach ($this->definitions() as $carrier) {
				$this->carriers[$carrier->key] = $carrier;
			}
		}

		return $this->carriers;
	}

	/**
	 * A kulcsból vagy az OpenCart szállítási kódból (csomagpiac.foxpost_point) is felismeri.
	 */
	public function get(string $key): ?Carrier {
		if (str_starts_with($key, 'csomagpiac.')) {
			$key = substr($key, 11);
		}

		return $this->all()[$key] ?? null;
	}

	public function fromShippingCode(string $code): ?Carrier {
		return str_starts_with($code, 'csomagpiac.') ? $this->get($code) : null;
	}

	/**
	 * @return array<string, Carrier>
	 */
	public function pointCarriers(): array {
		return array_filter($this->all(), static fn(Carrier $carrier) => $carrier->isPoint());
	}

	/**
	 * Csomagpont-típusok nevei (a pontok adatai is tartalmazzák, ez a tartalék).
	 *
	 * @return array<int, string>
	 */
	public static function pointTypeLabels(): array {
		return [
			1  => I18n::t('DPD parcel shop'),
			3  => I18n::t('Post office'),
			4  => I18n::t('PostaPont'),
			5  => I18n::t('MPL parcel locker'),
			6  => I18n::t('PostaPont'),
			7  => I18n::t('PostaPont'),
			10 => I18n::t('Foxpost parcel locker'),
			11 => I18n::t('Packeta Z-BOX'),
			12 => I18n::t('Packeta Z-Point'),
			13 => I18n::t('Packeta pickup point'),
			14 => I18n::t('Packeta Z-BOX'),
			15 => I18n::t('Partner pickup point'),
		];
	}

	/**
	 * @return array<int, Carrier>
	 */
	private function definitions(): array {
		return [
			new Carrier(
				key: 'dpd_home',
				handler: 'dpd',
				kind: Carrier::KIND_HOME,
				label: 'DPD home delivery',
				title: 'DPD home delivery',
				service: 'garantalt_futar',
				serviceValue: 'dpd',
				requiresService: 'garantalt_futar',
			),
			new Carrier(
				key: 'mpl_home',
				handler: 'mpl',
				kind: Carrier::KIND_HOME,
				label: 'MPL home delivery',
				title: 'MPL home delivery',
				service: 'garantalt_futar',
				serviceValue: 'mpl',
				automata: 'mpl',
				requiresService: 'garantalt_futar',
				parcelRules: 'MPL home delivery: up to 40 kg and 120 × 60 × 60 cm per parcel, value and cash on delivery up to 2,000,000 Ft, multiple packages allowed.',
			),
			new Carrier(
				key: 'pannonxp',
				handler: 'pannonxp',
				kind: Carrier::KIND_LARGE,
				label: 'Pannon XP large parcel delivery',
				title: 'Pannon XP home delivery',
			),
			new Carrier(
				key: 'dpd_point',
				handler: 'dpd',
				kind: Carrier::KIND_POINT,
				label: 'DPD parcel shop',
				title: 'DPD parcel shop',
				service: 'csomagpontra_szallitas',
				pointTypes: [1],
				singlePackage: true,
			),
			new Carrier(
				key: 'foxpost_point',
				handler: 'foxpost',
				kind: Carrier::KIND_POINT,
				label: 'Foxpost parcel locker / pickup point',
				title: 'Foxpost parcel locker',
				service: 'foxpost_csomagpont',
				pointTypes: [10, 11, 12],
				singlePackage: true,
			),
			new Carrier(
				key: 'mpl_point',
				handler: 'mpl',
				kind: Carrier::KIND_POINT,
				label: 'MPL PostaPont',
				title: 'MPL PostaPont',
				service: 'mpl_csomagpont',
				pointTypes: [4, 6, 7],
				automata: 'mpl',
				parcelRules: 'MPL PostaPont: up to 20 kg and 120 × 60 × 60 cm per parcel, value and cash on delivery up to 2,000,000 Ft, no oversized parcels, multiple packages allowed.',
			),
			new Carrier(
				key: 'mpl_locker',
				handler: 'mpl',
				kind: Carrier::KIND_POINT,
				label: 'MPL parcel locker',
				title: 'MPL parcel locker',
				service: 'mpl_automata',
				pointTypes: [5],
				automata: 'mpl',
				singlePackage: true,
				parcelRules: 'MPL parcel locker: up to 20 kg and 50 × 31 × 35 cm, value and cash on delivery up to 500,000 Ft, single package only, no oversized parcels.',
			),
			new Carrier(
				key: 'mpl_post',
				handler: 'mpl',
				kind: Carrier::KIND_POINT,
				label: 'MPL post office (poste restante)',
				title: 'Pick up at the post office',
				service: 'mpl_posta',
				pointTypes: [3],
				automata: 'mpl',
				parcelRules: 'MPL poste restante: up to 30 kg (20 kg at some post offices) and 120 × 60 × 60 cm per parcel, value and cash on delivery up to 2,000,000 Ft, multiple packages allowed.',
			),

			// Packeta: csak külföldi címre (magyarországi feladással).
			new Carrier(
				key: 'packeta_home',
				handler: Packeta::HANDLER,
				kind: Carrier::KIND_HOME,
				label: 'Packeta home delivery (abroad)',
				title: 'Packeta home delivery',
				service: 'garantalt_futar',
				serviceValue: Packeta::HANDLER,
				singlePackage: true,
				foreign: true,
			),
			new Carrier(
				key: 'packeta_point',
				handler: Packeta::HANDLER,
				kind: Carrier::KIND_POINT,
				label: 'Packeta pickup point (abroad)',
				title: 'Packeta pickup point',
				service: Packeta::SERVICE_POINT,
				pointTypes: [Packeta::TYPE_POINT, Packeta::TYPE_BOX, Packeta::TYPE_PARTNER],
				singlePackage: true,
				foreign: true,
			),
		];
	}
}
