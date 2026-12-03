<?php
/**
 * A Csomagpiac küldemény-státuszok (a csomag API azonosítói; a nagycsomag státuszok ezekre képeződnek le).
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Orders;

use Opencart\System\Library\Extension\Csomagpiac\I18n;

class ShipmentStatus {
	public const NONE = 0;

	public const RECORDED = 1;

	public const PRINTED = 2;

	public const DATA_SENT = 3;

	public const PROCESSING = 4;

	public const DELIVERED = 5;

	public const PROCESSED = 6;

	public const RETURNED = 7;

	public const CANCELLED = 9;

	public const INVOICED = 21;

	public const CLOSED = 99;

	public const TO_DELETE = 101;

	/**
	 * Az automatikus szinkronból kimaradó, lezárt állapotok.
	 */
	public const FINAL = [self::DELIVERED, self::RETURNED, self::CANCELLED, self::INVOICED, self::CLOSED, self::TO_DELETE];

	/**
	 * A rendelésstátusz-leképezésben választható állapotok.
	 */
	public const MAPPABLE = [self::RECORDED, self::PRINTED, self::PROCESSING, self::DELIVERED, self::RETURNED, self::CANCELLED];

	/**
	 * @return array<int, string>
	 */
	public static function labels(): array {
		return [
			self::NONE       => I18n::t('Not shipped yet'),
			self::RECORDED   => I18n::t('Data sent'),
			self::PRINTED    => I18n::t('Label printed'),
			self::DATA_SENT  => I18n::t('Data sent'),
			self::PROCESSING => I18n::t('In transit'),
			self::DELIVERED  => I18n::t('Delivered'),
			self::PROCESSED  => I18n::t('Processed'),
			self::RETURNED   => I18n::t('Returned'),
			self::CANCELLED  => I18n::t('Cancelled'),
			self::INVOICED   => I18n::t('Invoiced'),
			self::CLOSED     => I18n::t('Closed'),
			self::TO_DELETE  => I18n::t('Marked for deletion'),
		];
	}

	public static function label(int $status): string {
		return self::labels()[$status] ?? I18n::t('Unknown (%d)', $status);
	}

	public static function isFinal(int $status): bool {
		return in_array($status, self::FINAL, true);
	}

	/**
	 * Bootstrap színosztály a státusz jelvényhez.
	 */
	public static function tone(int $status): string {
		return match (true) {
			$status === self::NONE => 'secondary',
			$status === self::DELIVERED => 'success',
			in_array($status, [self::RETURNED, self::CANCELLED, self::TO_DELETE], true) => 'danger',
			in_array($status, [self::PROCESSING, self::PROCESSED], true) => 'info',
			self::isFinal($status) => 'dark',
			default => 'warning',
		};
	}

	/**
	 * Nagycsomag (largeshipment) státusz leképezése.
	 */
	public static function fromLarge(string $status): int {
		return match ($status) {
			'new'         => self::RECORDED,
			'confirmed'   => self::PRINTED,
			'in_progress' => self::PROCESSING,
			'delivered'   => self::DELIVERED,
			'returned'    => self::RETURNED,
			'cancelled'   => self::CANCELLED,
			default       => self::PROCESSING,
		};
	}
}
