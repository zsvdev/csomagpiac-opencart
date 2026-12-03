<?php
/**
 * A címkék tárolása a storage mappában (system/storage/csomagpiac/labels), véletlenszerű fájlnévvel.
 * A fájlok csak az adminból, jogosultság-ellenőrzéssel tölthetők le.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Labels;

use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;
use Opencart\System\Library\Extension\Csomagpiac\I18n;

class LabelStorage {
	public function __construct(private Csomagpiac $csp) {}

	public function dir(): string {
		return Csomagpiac::storageDir('labels');
	}

	/**
	 * A PDF mentése; visszaadja a fájlnevet.
	 *
	 * @throws \RuntimeException Ha a fájl nem írható.
	 */
	public function save(int $order_id, string $identifier, string $pdf): string {
		if (strncmp($pdf, '%PDF', 4) !== 0) {
			throw new \RuntimeException(I18n::t('The label could not be downloaded.'));
		}

		$dir = $this->dir();

		if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
			throw new \RuntimeException(I18n::t('The label folder could not be created: %s', $dir));
		}

		$safe = preg_replace('/[^A-Za-z0-9_-]/', '', $identifier);
		$name = sprintf('%d-%s-%s.pdf', $order_id, $safe !== '' ? $safe : 'label', bin2hex(random_bytes(8)));

		if (@file_put_contents($dir . $name, $pdf) === false) {
			throw new \RuntimeException(I18n::t('The label could not be saved to %s.', $dir));
		}

		return $name;
	}

	/**
	 * A fájl teljes útvonala, ha létezik.
	 */
	public function path(string $name): ?string {
		$name = basename($name);

		if ($name === '' || !str_ends_with($name, '.pdf')) {
			return null;
		}

		$path = $this->dir() . $name;

		return is_file($path) ? $path : null;
	}

	public function deleteFile(string $name): void {
		$path = $this->path($name);

		if ($path !== null) {
			@unlink($path);
		}
	}
}
