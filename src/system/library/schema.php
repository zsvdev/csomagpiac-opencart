<?php
/**
 * Adatbázis táblák létrehozása / törlése.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac;

class Schema {
	public const VERSION = '1';

	public function __construct(private Csomagpiac $csp) {}

	/**
	 * @return array<string, string>
	 */
	public function tables(): array {
		$p = DB_PREFIX;

		return [
			$p . 'csomagpiac_point' => "CREATE TABLE IF NOT EXISTS `{$p}csomagpiac_point` (
				`point_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
				`loc_ident` varchar(64) NOT NULL,
				`type_id` smallint(5) unsigned NOT NULL,
				`handler` varchar(32) NOT NULL DEFAULT '',
				`type_name` varchar(100) NOT NULL DEFAULT '',
				`name` varchar(255) NOT NULL DEFAULT '',
				`country` char(2) NOT NULL DEFAULT 'HU',
				`zip` varchar(16) NOT NULL DEFAULT '',
				`city` varchar(100) NOT NULL DEFAULT '',
				`address` varchar(255) NOT NULL DEFAULT '',
				`lat` decimal(10,7) NULL,
				`lng` decimal(10,7) NULL,
				`open_hours` text NULL,
				`synced_at` datetime NOT NULL,
				PRIMARY KEY (`point_id`),
				UNIQUE KEY `type_ident` (`type_id`,`loc_ident`),
				KEY `loc_ident` (`loc_ident`),
				KEY `type_country` (`type_id`,`country`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

			$p . 'csomagpiac_shipment' => "CREATE TABLE IF NOT EXISTS `{$p}csomagpiac_shipment` (
				`order_id` int(11) NOT NULL,
				`method` varchar(64) NOT NULL DEFAULT '',
				`point_id` varchar(64) NOT NULL DEFAULT '',
				`point` text NULL,
				`pickup_loc` varchar(32) NOT NULL DEFAULT '',
				`cod_override` varchar(32) NOT NULL DEFAULT '',
				`insured_value` varchar(32) NOT NULL DEFAULT '',
				`automata` tinyint(1) NULL,
				`packages` text NULL,
				`package_size` varchar(255) NOT NULL DEFAULT '',
				`large_items` text NULL,
				`kind` varchar(16) NOT NULL DEFAULT '',
				`identifier` varchar(64) NOT NULL DEFAULT '',
				`handler_identifier` varchar(128) NOT NULL DEFAULT '',
				`status` smallint(5) NOT NULL DEFAULT '0',
				`status_date` datetime NULL,
				`label_file` varchar(255) NOT NULL DEFAULT '',
				`tracking_url` varchar(255) NOT NULL DEFAULT '',
				`cost` varchar(32) NOT NULL DEFAULT '',
				`datasync_date` datetime NULL,
				`last_error` text NULL,
				`date_added` datetime NOT NULL,
				`date_modified` datetime NOT NULL,
				PRIMARY KEY (`order_id`),
				KEY `identifier` (`identifier`),
				KEY `status` (`status`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

			$p . "csomagpiac_note" => "CREATE TABLE IF NOT EXISTS `{$p}csomagpiac_note` (
				`note_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
				`order_id` int(11) NOT NULL,
				`note` text NOT NULL,
				`date_added` datetime NOT NULL,
				PRIMARY KEY (`note_id`),
				KEY `order_id` (`order_id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

			$p . 'csomagpiac_log' => "CREATE TABLE IF NOT EXISTS `{$p}csomagpiac_log` (
				`log_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
				`level` varchar(10) NOT NULL DEFAULT 'info',
				`message` text NOT NULL,
				`context` mediumtext NULL,
				`date_added` datetime NOT NULL,
				PRIMARY KEY (`log_id`),
				KEY `date_added` (`date_added`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

			$p . 'csomagpiac_state' => "CREATE TABLE IF NOT EXISTS `{$p}csomagpiac_state` (
				`key` varchar(64) NOT NULL,
				`value` mediumtext NULL,
				`expires` int(11) NOT NULL DEFAULT '0',
				`date_modified` datetime NOT NULL,
				PRIMARY KEY (`key`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
		];
	}

	public function install(): void {
		foreach ($this->tables() as $sql) {
			$this->csp->db()->query($sql);
		}

		$dir = Csomagpiac::storageDir('labels');

		if (!is_dir($dir)) {
			@mkdir($dir, 0755, true);
		}

		// Védelem arra az esetre, ha a storage mappa mégis a webes gyökér alatt van.
		foreach ([Csomagpiac::storageDir(), $dir] as $folder) {
			if (is_dir($folder) && !is_file($folder . '.htaccess')) {
				@file_put_contents($folder . '.htaccess', "Require all denied\nDeny from all\n");
			}

			if (is_dir($folder) && !is_file($folder . 'index.html')) {
				@file_put_contents($folder . 'index.html', '');
			}
		}
	}

	public function isInstalled(): bool {
		try {
			return (bool)$this->csp->db()->query("SHOW TABLES LIKE '" . $this->csp->db()->escape(DB_PREFIX . 'csomagpiac_shipment') . "'")->num_rows;
		} catch (\Throwable $e) {
			return false;
		}
	}

	/**
	 * Táblák és címkék törlése (csak ha a beállításokban kérték).
	 */
	public function drop(): void {
		foreach (array_keys($this->tables()) as $table) {
			$this->csp->db()->query("DROP TABLE IF EXISTS `" . $table . "`");
		}

		$dir = Csomagpiac::storageDir();

		if (is_dir($dir)) {
			$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

			foreach ($it as $file) {
				$file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
			}

			@rmdir($dir);
		}
	}
}
