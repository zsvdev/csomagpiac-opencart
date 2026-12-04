<?php
/**
 * A Csomagpiac API hibája.
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Api;

class ApiException extends \RuntimeException {
	/**
	 * @param array<string, mixed> $errors mezőnkénti validációs hibák (422 esetén)
	 */
	public function __construct(string $message, private int $status = 0, private array $errors = []) {
		parent::__construct($message, $status);
	}

	public function status(): int {
		return $this->status;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function errors(): array {
		return $this->errors;
	}

	public function isNotFound(): bool {
		return $this->status === 404;
	}

	/**
	 * Felhasználónak mutatható üzenet a mezőhibákkal együtt.
	 */
	public function fullMessage(): string {
		$messages = [];

		foreach ($this->errors as $field => $field_messages) {
			foreach ((array)$field_messages as $message) {
				// A fő üzenetben már szereplő mezőhibát nem ismételjük (pl. „Packeta: X (packeta: X)”).
				if (is_scalar($message) && trim((string)$message) !== '' && mb_stripos($this->getMessage(), trim((string)$message)) === false) {
					$messages[] = is_string($field) ? sprintf('%s: %s', $field, $message) : (string)$message;
				}
			}
		}

		$messages = array_unique($messages);

		return $messages ? $this->getMessage() . ' (' . implode('; ', $messages) . ')' : $this->getMessage();
	}
}
