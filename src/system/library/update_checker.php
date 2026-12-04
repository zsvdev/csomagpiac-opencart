<?php
/**
 * Új bővítményverzió keresése a GitHub kiadások között (zsvdev/csomagpiac-opencart).
 *
 * Legfeljebb 12 óránként kérdez rá a legutóbbi kiadásra (hiba után 3 óra múlva újra), az eredményt az
 * állapottárban tartja. Ha van újabb verzió, az admin a beállításoknál és a küldeménylistán jelzi, és
 * verziónként egyszer az OpenCart értesítései (csengő) közé is felvesz egy bejegyzést.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac;

class UpdateChecker {
	public const REPOSITORY = 'zsvdev/csomagpiac-opencart';

	public const API_URL = 'https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest';

	public const RELEASES_URL = 'https://github.com/' . self::REPOSITORY . '/releases';

	public const PACKAGE = 'csomagpiac.ocmod.zip';

	public const STATE_KEY = 'update_info';

	public const NOTIFIED_KEY = 'update_notified';

	public const CHECK_INTERVAL = 43200;

	public const RETRY_INTERVAL = 10800;

	private const TIMEOUT = 5;

	/**
	 * @var callable|null fn(string $url, int $timeout): array{0: int, 1: string} – tesztekhez
	 */
	private $fetcher;

	public function __construct(private Csomagpiac $csp, ?callable $fetcher = null) {
		$this->fetcher = $fetcher;
	}

	public function isEnabled(): bool {
		return $this->csp->settings()->bool('update_check');
	}

	/**
	 * A legutóbbi ellenőrzés eredménye.
	 *
	 * @return array{checked_at: int, ok: bool, latest: ?array, error: string}|null
	 */
	public function info(): ?array {
		$info = $this->csp->state()->get(self::STATE_KEY);

		return is_array($info) ? $info : null;
	}

	public function isDue(): bool {
		return self::due($this->info(), time());
	}

	/**
	 * Esedékes-e az újabb ellenőrzés (sikeres után 12, sikertelen után 3 óra múlva).
	 */
	public static function due(?array $info, int $now): bool {
		if (!$info || empty($info['checked_at'])) {
			return true;
		}

		$interval = !empty($info['ok']) ? self::CHECK_INTERVAL : self::RETRY_INTERVAL;

		return $now - (int)$info['checked_at'] >= $interval;
	}

	/**
	 * Ellenőrzés, ha be van kapcsolva és esedékes; a hibát csak naplózza. Újabb verziónál értesítést is küld.
	 */
	public function maybeCheck(): void {
		if (!$this->isEnabled() || !$this->isDue() || !$this->csp->state()->lock('update_check', 60)) {
			return;
		}

		try {
			$this->check();
			$this->notify();
		} catch (\Throwable $e) {
			$this->csp->logger()->exception($e, 'Update check');
		} finally {
			$this->csp->state()->unlock('update_check');
		}
	}

	/**
	 * A legutóbbi kiadás lekérése a GitHubról és elmentése.
	 *
	 * @return array{checked_at: int, ok: bool, latest: ?array, error: string}
	 */
	public function check(): array {
		$info = ['checked_at' => time(), 'ok' => false, 'latest' => null, 'error' => ''];

		try {
			[$status, $body] = $this->fetch(self::API_URL);
			$decoded = json_decode($body, true);

			if ($status === 404) {
				$info['ok'] = true;
			} elseif ($status !== 200 || !is_array($decoded)) {
				$message = is_array($decoded) && !empty($decoded['message']) ? (string)$decoded['message'] : '';
				$info['error'] = trim(sprintf('HTTP %d %s', $status, $message));
			} elseif (($latest = self::parseRelease($decoded)) === null) {
				$info['error'] = 'Unexpected release data';
			} else {
				$info['ok'] = true;
				$info['latest'] = $latest;
			}
		} catch (\Throwable $e) {
			$info['error'] = $e->getMessage();
		}

		if ($info['ok']) {
			$this->csp->logger()->debug(sprintf('Update check: latest release %s (installed %s)', $info['latest']['version'] ?? '-', Csomagpiac::VERSION));
		} else {
			$this->csp->logger()->warning('Update check failed: ' . $info['error']);
		}

		$this->csp->state()->set(self::STATE_KEY, $info);

		return $info;
	}

	/**
	 * Az elérhető újabb verzió adatai, ha van.
	 *
	 * @return array{version: string, tag: string, url: string, download_url: string, notes: string, published_at: string}|null
	 */
	public function available(): ?array {
		$latest = $this->info()['latest'] ?? null;

		return is_array($latest) && self::isNewer((string)($latest['version'] ?? ''), Csomagpiac::VERSION) ? $latest : null;
	}

	/**
	 * Verziónként egy bejegyzés az OpenCart értesítései közé (admin fejléc, csengő ikon).
	 */
	public function notify(): void {
		$update = $this->available();

		if (!$update || $this->csp->state()->get(self::NOTIFIED_KEY) === $update['version']) {
			return;
		}

		$db = $this->csp->db();

		try {
			// Az OpenCart megjelenítéskor html_entity_decode-ot futtat a szövegen (és a címet nyersen írja ki), ezért kódolva tároljuk.
			$title = htmlspecialchars(self::notificationTitle($update['version']), ENT_QUOTES, 'UTF-8');
			$text = htmlspecialchars(self::notificationText($update, Csomagpiac::VERSION), ENT_QUOTES, 'UTF-8');

			$db->query("INSERT INTO `" . DB_PREFIX . "notification` SET `title` = '" . $db->escape(mb_substr($title, 0, 64)) . "', `text` = '" . $db->escape($text) . "', `status` = '0', `date_added` = NOW()");
		} catch (\Throwable $e) {
			$this->csp->logger()->exception($e, 'Update notification');

			return;
		}

		$this->csp->state()->set(self::NOTIFIED_KEY, $update['version']);
		$this->csp->logger()->info(sprintf('New version available: %s (installed %s)', $update['version'], Csomagpiac::VERSION));
	}

	/**
	 * Az admin sáv adatai (a sablonok ugyanazt a jelölést használják).
	 *
	 * @return array<string, string>|null
	 */
	public function banner(): ?array {
		$update = $this->isEnabled() ? $this->available() : null;

		if (!$update) {
			return null;
		}

		return [
			'version'      => $update['version'],
			'title'        => I18n::t('Csomagpiac for OpenCart %1$s is available (installed: %2$s).', $update['version'], Csomagpiac::VERSION),
			'how'          => I18n::t('To update, copy the contents of the downloaded package into the extension/csomagpiac folder of the shop (overwriting the files). Do not uninstall the extension: that deletes its settings.'),
			'download_url' => $update['download_url'],
			'download'     => I18n::t('Download'),
			'url'          => $update['url'],
			'changes'      => I18n::t('What\'s new?'),
		];
	}

	/**
	 * A GitHub „latest release” válaszából a szükséges adatok. Piszkozat, előzetes vagy nem verziószámos kiadás: null.
	 *
	 * @return array{version: string, tag: string, url: string, download_url: string, notes: string, published_at: string}|null
	 */
	public static function parseRelease(array $release): ?array {
		$tag = (string)($release['tag_name'] ?? '');

		if (!empty($release['draft']) || !empty($release['prerelease']) || !preg_match('/^v?(\d+\.\d+\.\d+)$/', $tag, $match)) {
			return null;
		}

		$url = (string)($release['html_url'] ?? '');

		if (!str_starts_with($url, 'https://github.com/')) {
			$url = self::RELEASES_URL . '/tag/' . rawurlencode($tag);
		}

		$download = '';

		foreach ((array)($release['assets'] ?? []) as $asset) {
			$asset_url = (string)($asset['browser_download_url'] ?? '');

			if (($asset['name'] ?? '') === self::PACKAGE && str_starts_with($asset_url, 'https://github.com/')) {
				$download = $asset_url;
			}
		}

		return [
			'version'      => $match[1],
			'tag'          => $tag,
			'url'          => $url,
			'download_url' => $download !== '' ? $download : $url,
			'notes'        => mb_substr(trim((string)($release['body'] ?? '')), 0, 4000),
			'published_at' => (string)($release['published_at'] ?? ''),
		];
	}

	public static function isNewer(string $latest, string $current): bool {
		return $latest !== '' && preg_match('/^\d+\.\d+\.\d+$/', $latest) && version_compare($latest, $current, '>');
	}

	public static function notificationTitle(string $version): string {
		return I18n::t('Csomagpiac %s is available', $version);
	}

	/**
	 * Az értesítés szövege (HTML): mi változott, letöltés, hogyan kell frissíteni.
	 */
	public static function notificationText(array $update, string $installed): string {
		$link = static fn(string $href, string $text): string => '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</a>';

		$html = '<p>' . htmlspecialchars(I18n::t('Csomagpiac for OpenCart %1$s is available (installed: %2$s).', $update['version'], $installed), ENT_QUOTES, 'UTF-8') . '</p>';

		if (($update['notes'] ?? '') !== '') {
			$html .= self::notesHtml($update['notes']);
		}

		$html .= '<p>' . $link($update['download_url'], I18n::t('Download')) . ' · ' . $link($update['url'], I18n::t('Release page')) . '</p>';
		$html .= '<p>' . htmlspecialchars(I18n::t('To update, copy the contents of the downloaded package into the extension/csomagpiac folder of the shop (overwriting the files). Do not uninstall the extension: that deletes its settings.'), ENT_QUOTES, 'UTF-8') . '</p>';

		return $html;
	}

	/**
	 * A kiadás leírása (Markdown) egyszerű HTML-ként: címsorok, felsorolás, félkövér, `kód`, bekezdések. Minden más szövegként jelenik meg.
	 */
	public static function notesHtml(string $markdown): string {
		$html = '';
		$list = false;

		foreach (preg_split('/\R/', trim($markdown)) as $line) {
			$line = trim($line);
			$text = htmlspecialchars(preg_replace('/^(#+|[-*])\s+/', '', $line), ENT_QUOTES, 'UTF-8');
			$text = preg_replace(['/\*\*(.+?)\*\*/', '/`([^`]+)`/'], ['<strong>$1</strong>', '<code>$1</code>'], $text);
			$is_item = (bool)preg_match('/^[-*]\s+/', $line);

			if ($list && !$is_item) {
				$html .= '</ul>';
				$list = false;
			}

			if ($line === '') {
				continue;
			}

			if ($is_item) {
				$html .= ($list ? '' : '<ul>') . '<li>' . $text . '</li>';
				$list = true;
			} elseif (str_starts_with($line, '#')) {
				$html .= '<p><strong>' . $text . '</strong></p>';
			} else {
				$html .= '<p>' . $text . '</p>';
			}
		}

		return $html . ($list ? '</ul>' : '');
	}

	/**
	 * @return array{0: int, 1: string}
	 */
	private function fetch(string $url): array {
		if ($this->fetcher) {
			return ($this->fetcher)($url, self::TIMEOUT);
		}

		$curl = curl_init($url);

		curl_setopt_array($curl, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => self::TIMEOUT,
			CURLOPT_CONNECTTIMEOUT => 3,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_USERAGENT      => 'CsomagpiacOpenCart/' . Csomagpiac::VERSION,
			CURLOPT_HTTPHEADER     => ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'],
		]);

		$body = curl_exec($curl);
		$status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
		$error = curl_error($curl);

		curl_close($curl);

		if ($body === false) {
			throw new \RuntimeException('Connection failed: ' . $error);
		}

		return [$status, (string)$body];
	}
}
