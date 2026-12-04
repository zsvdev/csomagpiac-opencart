<?php
/**
 * HTTP kliens a Csomagpiac ügyfél API-hoz (/api/v1, Bearer token), cURL-lel.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Api;

use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;
use Opencart\System\Library\Extension\Csomagpiac\I18n;

class Client {
	public const PRODUCTION_URL = 'https://bestr.csomagpiac.hu';

	public const DEMO_URL = 'https://demo.csomagpiac.hu';

	public function __construct(private Csomagpiac $csp) {}

	/**
	 * Az alap URL. Saját tesztkörnyezethez a CSOMAGPIAC_API_URL konstanssal felülírható (config.php).
	 */
	public function baseUrl(): string {
		if (defined('CSOMAGPIAC_API_URL') && is_string(CSOMAGPIAC_API_URL) && CSOMAGPIAC_API_URL !== '') {
			return rtrim(CSOMAGPIAC_API_URL, '/');
		}

		return $this->csp->settings()->isDevMode() ? self::DEMO_URL : self::PRODUCTION_URL;
	}

	public function apiUrl(string $path = ''): string {
		return $this->baseUrl() . '/api/v1/' . ltrim($path, '/');
	}

	public function trackingUrl(string $identifier): string {
		return $this->baseUrl() . '/kuldemenykovetes?ident=' . rawurlencode($identifier);
	}

	public function hasToken(): bool {
		return $this->csp->settings()->hasToken();
	}

	public function get(string $path, array $query = [], int $timeout = 30): array {
		return $this->json('GET', $path, $query, null, $timeout);
	}

	public function post(string $path, array $body = [], int $timeout = 60): array {
		try {
			return $this->json('POST', $path, [], $body, $timeout);
		} catch (ApiException $e) {
			if (!self::isRejectedSource($e, $body)) {
				throw $e;
			}

			// A régebbi Csomagpiac rendszer még nem ismeri az OpenCart forrást: a közös webshop forrással küldjük.
			$this->csp->logger()->warning(sprintf('API POST %s: source %d is not known yet, retrying with %d', $path, Csomagpiac::SOURCE_ID, Csomagpiac::LEGACY_SOURCE_ID));
			$body['sourceId'] = Csomagpiac::LEGACY_SOURCE_ID;

			return $this->json('POST', $path, [], $body, $timeout);
		}
	}

	/**
	 * A Csomagpiac a küldött forrásazonosítót (sourceId) utasította el (validációs hiba erre a mezőre).
	 */
	public static function isRejectedSource(ApiException $e, array $body): bool {
		if (($body['sourceId'] ?? null) !== Csomagpiac::SOURCE_ID || $e->status() !== 422) {
			return false;
		}

		foreach (array_keys($e->errors()) as $field) {
			if (in_array(strtolower((string)$field), ['sourceid', 'source_id'], true)) {
				return true;
			}
		}

		return false;
	}

	public function delete(string $path, int $timeout = 30): array {
		return $this->json('DELETE', $path, [], null, $timeout);
	}

	/**
	 * Bináris (PDF) válasz letöltése.
	 */
	public function download(string $path, array $query = [], int $timeout = 45): string {
		[$status, $body] = $this->send('GET', $path, $query, null, $timeout);

		if (strncmp($body, '%PDF', 4) !== 0) {
			$decoded = json_decode($body, true);

			throw new ApiException(is_array($decoded) && isset($decoded['message']) ? (string)$decoded['message'] : I18n::t('The label could not be downloaded.'), $status);
		}

		return $body;
	}

	private function json(string $method, string $path, array $query, ?array $body, int $timeout): array {
		[$status, $raw] = $this->send($method, $path, $query, $body, $timeout);

		if ($raw === '') {
			return [];
		}

		$decoded = json_decode($raw, true);

		if (!is_array($decoded)) {
			$this->csp->logger()->error(sprintf('API %s %s: invalid JSON response', $method, $path), ['body' => mb_substr($raw, 0, 500)]);

			throw new ApiException(I18n::t('Unexpected response from Csomagpiac.'), $status);
		}

		return $decoded;
	}

	/**
	 * @return array{0: int, 1: string} HTTP státusz és törzs
	 */
	private function send(string $method, string $path, array $query, ?array $body, int $timeout): array {
		if (!$this->hasToken()) {
			throw new ApiException(I18n::t('The Csomagpiac API token is not set.'), 401);
		}

		$url = $this->apiUrl($path);

		if ($query) {
			$url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
		}

		$headers = [
			'Accept: application/json',
			'Authorization: Bearer ' . $this->csp->settings()->token(),
		];

		$curl = curl_init($url);

		curl_setopt_array($curl, [
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_USERAGENT      => 'CsomagpiacOpenCart/' . Csomagpiac::VERSION . '; OpenCart/' . (defined('VERSION') ? VERSION : '') . '; ' . $this->csp->settings()->shopId(),
			CURLOPT_SSL_VERIFYPEER => true,
		]);

		if ($body !== null) {
			$headers[] = 'Content-Type: application/json';
			curl_setopt($curl, CURLOPT_POSTFIELDS, (string)json_encode($body, JSON_UNESCAPED_UNICODE));
		}

		curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);

		$started = microtime(true);
		$raw = curl_exec($curl);
		$elapsed = (int)round((microtime(true) - $started) * 1000);
		$status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
		$error = curl_error($curl);

		curl_close($curl);

		if ($raw === false) {
			$this->csp->logger()->error(sprintf('API %s %s: connection failed after %d ms: %s', $method, $path, $elapsed, $error));

			throw new ApiException(I18n::t('Could not connect to Csomagpiac: %s', $error));
		}

		$raw = (string)$raw;

		if ($this->csp->logger()->isDebug()) {
			$this->csp->logger()->debug(sprintf('API %s %s: HTTP %d in %d ms', $method, $path, $status, $elapsed), [
				'query'    => $query,
				'request'  => $body,
				'response' => strncmp($raw, '%PDF', 4) === 0 ? sprintf('[PDF, %d bytes]', strlen($raw)) : mb_substr($raw, 0, 4000),
			]);
		}

		if ($status < 200 || $status >= 300) {
			$decoded = json_decode($raw, true);
			$message = is_array($decoded) && !empty($decoded['message']) ? (string)$decoded['message'] : I18n::t('Csomagpiac API error (HTTP %d).', $status);
			$errors = is_array($decoded) && isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : [];

			if (is_array($decoded) && isset($decoded['errors']) && is_array($decoded['errors'])) {
				$errors = $decoded['errors'];
			}

			if ($status === 401) {
				$message = I18n::t('The Csomagpiac API token is invalid or has been revoked.');
			}

			$this->csp->logger()->log($status >= 500 || $status === 401 ? 'error' : 'warning', sprintf('API %s %s: HTTP %d in %d ms: %s', $method, $path, $status, $elapsed, $message), ['errors' => $errors]);

			throw new ApiException($message, $status, $errors);
		}

		return [$status, $raw];
	}
}
