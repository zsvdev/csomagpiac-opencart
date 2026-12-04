<?php
/**
 * Függőség nélküli egységtesztek a tiszta logikára (díjszámítás, bemenet, csomagpont leírás).
 *
 * Használat: php tests/run.php
 */
$src = dirname(__DIR__) . '/src/system/library/';

require $src . 'shipping/cost_calculator.php';
require $src . 'checkout/checkout_state.php';
require $src . 'api/api_exception.php';
require $src . 'csomagpiac.php';
require $src . 'api/client.php';

if (!function_exists('str_ends_with')) {
	fwrite(STDERR, "PHP 8.0+ required\n");
	exit(1);
}

// A Csomagpiac osztály többi része OpenCart-függő; az unescape-et külön töltjük be.
$code = file_get_contents($src . 'csomagpiac.php');
preg_match('/public static function unescape\(mixed \$value\): mixed \{.*?\n\t\}\n/s', $code, $m);
eval('namespace TestHelpers; class Csp { ' . $m[0] . ' }');

use Opencart\System\Library\Extension\Csomagpiac\Shipping\CostCalculator as Calc;
use Opencart\System\Library\Extension\Csomagpiac\Checkout\CheckoutState;
use Opencart\System\Library\Extension\Csomagpiac\Api\ApiException;
use Opencart\System\Library\Extension\Csomagpiac\Api\Client;
use Opencart\System\Library\Extension\Csomagpiac\Csomagpiac;
use TestHelpers\Csp;

$failed = 0;
$count = 0;

function check(string $name, mixed $expected, mixed $actual): void {
	global $failed, $count;
	$count++;

	if ($expected !== $actual) {
		$failed++;
		echo "FAIL  $name\n      expected: " . var_export($expected, true) . "\n      actual:   " . var_export($actual, true) . "\n";
	}
}

$tiers = [['limit' => '0', 'price' => '1490'], ['limit' => '2', 'price' => '1990'], ['limit' => '10', 'price' => '2990']];

// Alapár
check('flat cost', 1290.0, Calc::calculate(['cost' => '1290'], 3.0, 10000.0));
check('flat cost with comma and space', 1290.5, Calc::calculate(['cost' => '1 290,5'], 3.0, 10000.0));

// Súlysávok: „e fölött” értelmezés
$weight = ['cost' => '5000', 'cost_by' => Calc::BY_WEIGHT, 'weight_rules' => $tiers];
check('weight 1 kg', 1490.0, Calc::calculate($weight, 1.0, 0.0));
check('weight exactly 2 kg stays in lower tier', 1490.0, Calc::calculate($weight, 2.0, 0.0));
check('weight 2.2 kg', 1990.0, Calc::calculate($weight, 2.2, 0.0));
check('weight 45 kg', 2990.0, Calc::calculate($weight, 45.0, 0.0));
check('weight 0 kg falls back to base cost', 5000.0, Calc::calculate($weight, 0.0, 0.0));
check('rules as JSON string', 1990.0, Calc::calculate(['cost_by' => Calc::BY_WEIGHT, 'weight_rules' => json_encode($tiers)], 3.0, 0.0));
check('unsorted rules', 1990.0, Calc::calculate(['cost_by' => Calc::BY_WEIGHT, 'weight_rules' => array_reverse($tiers)], 3.0, 0.0));

// Kosárérték sávok és a kettő kombinációja
$total = [['limit' => '0', 'price' => '1990'], ['limit' => '15000', 'price' => '990']];
$both = ['cost' => '3000', 'weight_rules' => $tiers, 'total_rules' => $total];
check('order total tier', 990.0, Calc::calculate(['cost_by' => Calc::BY_TOTAL, 'total_rules' => $total], 1.0, 20000.0));
check('smaller wins', 990.0, Calc::calculate($both + ['cost_by' => Calc::BY_SMALLER], 3.0, 20000.0));
check('bigger wins', 1990.0, Calc::calculate($both + ['cost_by' => Calc::BY_BIGGER], 3.0, 20000.0));

// Ingyenes határ, súlykorlát
check('free shipping above limit', 0.0, Calc::calculate(['cost' => '1190', 'free_min' => '20000'], 1.0, 20000.0));
check('below free limit', 1190.0, Calc::calculate(['cost' => '1190', 'free_min' => '20000'], 1.0, 19999.0));
check('over max weight hides the method', null, Calc::calculate(['cost' => '1190', 'max_weight' => '20'], 20.5, 0.0));
check('max weight boundary', 1190.0, Calc::calculate(['cost' => '1190', 'max_weight' => '20'], 20.0, 0.0));

// Bemenet visszaalakítása (OpenCart Request::clean)
check('unescape string', '&copy; <a href="x">OSM</a>', Csp::unescape('&amp;copy; &lt;a href=&quot;x&quot;&gt;OSM&lt;/a&gt;'));
check('unescape nested array', ['a' => ['b' => "O'Neil"]], Csp::unescape(['a' => ['b' => 'O&#039;Neil']]));
check('unescape keeps numbers', 5, Csp::unescape(5));

// Csomagpont leírás (a rendelés szállítási módjának nevében)
check('describe point', 'Foxpost Allee (1117 Budapest, Október 23. utca 8.)', CheckoutState::describe(['name' => 'Foxpost Allee', 'zip' => '1117', 'city' => 'Budapest', 'address' => 'Október 23. utca 8.']));
check('describe point without address', 'Z-BOX', CheckoutState::describe(['name' => 'Z-BOX']));

// API hibaüzenet: a fő üzenetben már szereplő mezőhiba nem ismétlődik
$x = "A Packeta feladási adataid még nincsenek beállítva.";
check('api error not duplicated', "Packeta: $x", (new ApiException("Packeta: $x", 422, ['packeta' => [$x]]))->fullMessage());
check('api error field messages kept', 'Hibás adatok (phone: Érvénytelen; zip: Hiányzik)', (new ApiException('Hibás adatok', 422, ['phone' => ['Érvénytelen'], 'zip' => 'Hiányzik']))->fullMessage());
check('api error without field errors', 'Hiba', (new ApiException('Hiba', 500))->fullMessage());

// Forrásazonosító: OpenCart (9); ha a Csomagpiac még nem ismeri, a közös webshop forrással (3) próbáljuk újra
check('source id is opencart', 9, Csomagpiac::SOURCE_ID);
$unknown = new ApiException('The given data was invalid.', 422, ['sourceId' => ['Forrás azonosító nem létezik']]);
check('rejected source is retried', true, Client::isRejectedSource($unknown, ['sourceId' => 9]));
check('rejected source (large shipment field)', true, Client::isRejectedSource(new ApiException('x', 422, ['source_id' => ['x']]), ['sourceId' => 9]));
check('legacy source is not retried again', false, Client::isRejectedSource($unknown, ['sourceId' => 3]));
check('other field errors are not retried', false, Client::isRejectedSource(new ApiException('x', 422, ['recipientZip' => ['x']]), ['sourceId' => 9]));
check('server errors are not retried', false, Client::isRejectedSource(new ApiException('x', 500, ['sourceId' => ['x']]), ['sourceId' => 9]));

echo $failed ? "\n$failed of $count checks failed\n" : "$count checks passed\n";
exit($failed ? 1 : 0);
