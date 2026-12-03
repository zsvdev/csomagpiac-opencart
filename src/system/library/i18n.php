<?php
/**
 * A könyvtár (API, küldeménykezelés) üzeneteinek fordítása.
 *
 * A forrásszöveg angol; magyar nyelvű áruházban (hu-hu) a magyar fordítás jelenik meg. A felületek
 * (admin, pénztár) szövegei az OpenCart nyelvi fájljaiban vannak, ez csak a közös üzenetekre kell.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac;

class I18n {
	private static string $language = 'en';

	private static ?array $messages = null;

	public static function setLanguage(string $code): void {
		$code = strtolower(substr($code, 0, 2));

		if ($code !== self::$language) {
			self::$language = $code;
			self::$messages = null;
		}
	}

	public static function language(): string {
		return self::$language;
	}

	/**
	 * Fordítás sprintf-paraméterekkel.
	 */
	public static function t(string $text, ...$args): string {
		if (self::$messages === null) {
			$file = __DIR__ . '/i18n/' . self::$language . '.php';
			self::$messages = is_file($file) ? (array)include $file : [];
		}

		$translated = self::$messages[$text] ?? $text;

		return $args ? vsprintf($translated, $args) : $translated;
	}

	/**
	 * Egész szám ezres tagolással (1 000 000).
	 */
	public static function number(float $value, int $decimals = 0): string {
		return self::$language === 'hu'
			? number_format($value, $decimals, ',', ' ')
			: number_format($value, $decimals, '.', ',');
	}
}
