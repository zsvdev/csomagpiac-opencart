<?php
/**
 * A bővítmény naplója (oc_csomagpiac_log). Az API token sosem kerül bele.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac;

class Logger {
	public const RETENTION_DAYS = 30;

	private const LEVELS = ['debug', 'info', 'warning', 'error'];

	private bool $cleaned = false;

	public function __construct(private Csomagpiac $csp) {}

	public static function table(): string {
		return DB_PREFIX . 'csomagpiac_log';
	}

	public function isDebug(): bool {
		return $this->csp->settings()->bool('debug_log');
	}

	public function debug(string $message, array $context = []): void {
		if ($this->isDebug()) {
			$this->log('debug', $message, $context);
		}
	}

	public function info(string $message, array $context = []): void {
		$this->log('info', $message, $context);
	}

	public function warning(string $message, array $context = []): void {
		$this->log('warning', $message, $context);
	}

	public function error(string $message, array $context = []): void {
		$this->log('error', $message, $context);
	}

	public function exception(\Throwable $e, string $where, array $context = []): void {
		$this->error(sprintf('%s: %s: %s in %s:%d', $where, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()), $context + ['trace' => substr($e->getTraceAsString(), 0, 2000)]);
	}

	public function log(string $level, string $message, array $context = []): void {
		$level = in_array($level, self::LEVELS, true) ? $level : 'info';
		$context = self::redact($context);

		try {
			$db = $this->csp->db();
			$db->query("INSERT INTO `" . self::table() . "` SET `level` = '" . $db->escape($level) . "', `message` = '" . $db->escape(mb_substr($message, 0, 2000)) . "', `context` = '" . $db->escape($context ? (string)json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) : '') . "', `date_added` = NOW()");

			if (!$this->cleaned && mt_rand(1, 50) === 1) {
				$this->cleaned = true;
				$db->query("DELETE FROM `" . self::table() . "` WHERE `date_added` < DATE_SUB(NOW(), INTERVAL " . self::RETENTION_DAYS . " DAY)");
			}
		} catch (\Throwable $e) {
			// A napló hibája ne akassza meg a működést (pl. még nincs tábla).
			$log = $this->csp->registry()->get('log');

			if ($log) {
				$log->write('Csomagpiac [' . $level . '] ' . $message);
			}
		}
	}

	/**
	 * @return array<int, array<string, string>>
	 */
	public function recent(int $limit = 50, string $level = ''): array {
		$where = $level !== '' ? " WHERE `level` = '" . $this->csp->db()->escape($level) . "'" : '';

		try {
			return $this->csp->db()->query("SELECT * FROM `" . self::table() . "`" . $where . " ORDER BY `log_id` DESC LIMIT " . (int)$limit)->rows;
		} catch (\Throwable $e) {
			return [];
		}
	}

	public function count(): int {
		try {
			return (int)$this->csp->db()->query("SELECT COUNT(*) AS `total` FROM `" . self::table() . "`")->row['total'];
		} catch (\Throwable $e) {
			return 0;
		}
	}

	public function clear(): void {
		$this->csp->db()->query("TRUNCATE TABLE `" . self::table() . "`");
	}

	/**
	 * A teljes napló egy letölthető szövegként, az elején a környezet összefoglalójával.
	 */
	public function export(array $summary): string {
		$lines = ['# Csomagpiac for OpenCart – napló', '# ' . date('Y-m-d H:i:s'), ''];

		foreach ($summary as $key => $value) {
			$lines[] = sprintf('%-28s %s', $key . ':', is_scalar($value) ? (string)$value : json_encode($value, JSON_UNESCAPED_UNICODE));
		}

		$lines[] = '';
		$lines[] = str_repeat('-', 80);

		$rows = $this->csp->db()->query("SELECT * FROM `" . self::table() . "` ORDER BY `log_id` ASC")->rows;

		foreach ($rows as $row) {
			$lines[] = sprintf('%s [%s] %s', $row['date_added'], strtoupper($row['level']), $row['message']);

			if ($row['context'] !== '') {
				$lines[] = '    ' . $row['context'];
			}
		}

		return implode("\n", $lines) . "\n";
	}

	/**
	 * Az érzékeny kulcsok (token, Authorization) kitakarása.
	 */
	public static function redact(array $context): array {
		foreach ($context as $key => $value) {
			if (is_string($key) && preg_match('/token|authorization|password|secret/i', $key)) {
				$context[$key] = '***';
			} elseif (is_array($value)) {
				$context[$key] = self::redact($value);
			}
		}

		return $context;
	}
}
