<?php
/**
 * Szállítási díj számítása egy mód beállításaiból (alapár, súly / kosárérték sávok, ingyenes határ, súlykorlát).
 *
 * @package Csomagpiac\OpenCart
 */
namespace Opencart\System\Library\Extension\Csomagpiac\Shipping;

class CostCalculator {
	public const BY_NONE = 'none';

	public const BY_WEIGHT = 'weight';

	public const BY_TOTAL = 'order_total';

	public const BY_SMALLER = 'all_smaller_wins';

	public const BY_BIGGER = 'all_bigger_wins';

	/**
	 * @param array<string, mixed> $settings a mód beállításai
	 * @param float                $weight   a kosár súlya kg-ban
	 * @param float                $total    a kosár bruttó értéke
	 * @return float|null null, ha a mód a kosárra nem érhető el (túl nehéz)
	 */
	public static function calculate(array $settings, float $weight, float $total): ?float {
		$max_weight = self::number($settings['max_weight'] ?? '');

		if ($max_weight !== null && $max_weight > 0 && $weight > $max_weight) {
			return null;
		}

		$free_min = self::number($settings['free_min'] ?? '');

		if ($free_min !== null && $free_min > 0 && $total >= $free_min) {
			return 0.0;
		}

		$cost = self::number($settings['cost'] ?? '') ?? 0.0;
		$cost_by = (string)($settings['cost_by'] ?? self::BY_NONE);

		$by_weight = in_array($cost_by, [self::BY_WEIGHT, self::BY_SMALLER, self::BY_BIGGER], true)
			? self::tierPrice(self::rules($settings['weight_rules'] ?? []), $weight)
			: null;

		$by_total = in_array($cost_by, [self::BY_TOTAL, self::BY_SMALLER, self::BY_BIGGER], true)
			? self::tierPrice(self::rules($settings['total_rules'] ?? []), $total)
			: null;

		$candidates = array_values(array_filter([$by_weight, $by_total], static fn($price) => $price !== null));

		return match ($cost_by) {
			self::BY_WEIGHT  => $by_weight ?? $cost,
			self::BY_TOTAL   => $by_total ?? $cost,
			self::BY_SMALLER => $candidates ? min($candidates) : $cost,
			self::BY_BIGGER  => $candidates ? max($candidates) : $cost,
			default          => $cost,
		};
	}

	/**
	 * „E fölött X → Y” sávok: a legmagasabb, még illeszkedő határ ára.
	 *
	 * @param array<int, array{limit: float, price: float}> $rules
	 */
	public static function tierPrice(array $rules, float $value): ?float {
		$price = null;
		$best = null;

		foreach ($rules as $rule) {
			if ($rule['limit'] < $value && ($best === null || $rule['limit'] >= $best)) {
				$best = $rule['limit'];
				$price = $rule['price'];
			}
		}

		return $price;
	}

	/**
	 * Sávok normalizálása: [{limit, price}] határ szerint növekvő sorrendben.
	 *
	 * @return array<int, array{limit: float, price: float}>
	 */
	public static function rules(mixed $rules): array {
		if (is_string($rules)) {
			$rules = json_decode($rules, true);
		}

		$normalized = [];

		foreach (is_array($rules) ? $rules : [] as $rule) {
			if (!is_array($rule)) {
				continue;
			}

			$limit = self::number($rule['limit'] ?? '');
			$price = self::number($rule['price'] ?? '');

			if ($limit !== null && $price !== null) {
				$normalized[] = ['limit' => $limit, 'price' => $price];
			}
		}

		usort($normalized, static fn($a, $b) => $a['limit'] <=> $b['limit']);

		return $normalized;
	}

	public static function number(mixed $value): ?float {
		if (is_int($value) || is_float($value)) {
			return (float)$value;
		}

		if (!is_string($value)) {
			return null;
		}

		$value = str_replace([' ', ','], ['', '.'], trim($value));

		return is_numeric($value) ? (float)$value : null;
	}
}
