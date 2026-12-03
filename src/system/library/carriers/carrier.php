<?php
/**
 * Egy Csomagpiac szállítási mód leírása.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Carriers;

use Opencart\System\Library\Extension\Csomagpiac\I18n;

class Carrier {
	public const KIND_HOME = 'home';

	public const KIND_POINT = 'point';

	public const KIND_LARGE = 'large';

	/**
	 * @param string          $key             A szállítási mód kulcsa (az OpenCart kódja: csomagpiac.{key}).
	 * @param string          $handler         Csomagpiac szállítókód (dpd, mpl, foxpost, packeta, pannonxp).
	 * @param string          $kind            home | point | large
	 * @param string          $label           A szállító neve (angol forrásszöveg, I18n-nel fordítva).
	 * @param string          $title           A pénztárban megjelenő alapértelmezett név (angol forrás).
	 * @param string|null     $service         Az API szolgáltatás neve (pl. foxpost_csomagpont, garantalt_futar).
	 * @param string|null     $serviceValue    Fix szolgáltatásérték (garantált futárnál a szállító).
	 * @param array<int, int> $pointTypes      Elfogadott csomagpont-típusok (locations typeId).
	 * @param string|null     $automata        Automatából feladás opció: mpl | null
	 * @param bool            $singlePackage   Csak egy csomag adható fel.
	 * @param string|null     $requiresService Ennek a szolgáltatásnak engedélyezve kell lennie a fiókban.
	 * @param string|null     $parcelRules     A kézbesítési mód csomagkorlátai (tájékoztató szöveg).
	 * @param bool            $foreign         Csak külföldi címre szállít (Packeta).
	 */
	public function __construct(
		public string $key,
		public string $handler,
		public string $kind,
		public string $label,
		public string $title,
		public ?string $service = null,
		public ?string $serviceValue = null,
		public array $pointTypes = [],
		public ?string $automata = null,
		public bool $singlePackage = false,
		public ?string $requiresService = null,
		public ?string $parcelRules = null,
		public bool $foreign = false,
	) {}

	public function code(): string {
		return 'csomagpiac.' . $this->key;
	}

	public function label(): string {
		return I18n::t($this->label);
	}

	public function defaultTitle(): string {
		return I18n::t($this->title);
	}

	public function parcelRules(): string {
		return $this->parcelRules === null ? '' : I18n::t($this->parcelRules);
	}

	public function isPoint(): bool {
		return $this->kind === self::KIND_POINT;
	}

	public function isLarge(): bool {
		return $this->kind === self::KIND_LARGE;
	}

	public function isHome(): bool {
		return $this->kind === self::KIND_HOME;
	}

	public function isForeign(): bool {
		return $this->foreign;
	}

	public function hasAutomata(): bool {
		return $this->automata !== null;
	}

	/**
	 * Az automata-feladás API szolgáltatás neve (pl. mpl_automata_feladas).
	 */
	public function automataService(): ?string {
		return $this->automata === null ? null : $this->automata . '_automata_feladas';
	}

	/**
	 * Kiválasztás közben a felületnek átadott adatok.
	 */
	public function toArray(): array {
		return [
			'key'      => $this->key,
			'code'     => $this->code(),
			'handler'  => $this->handler,
			'kind'     => $this->kind,
			'label'    => $this->label(),
			'foreign'  => $this->foreign,
			'automata' => $this->hasAutomata(),
			'single'   => $this->singlePackage,
		];
	}
}
