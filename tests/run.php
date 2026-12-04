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
require $src . 'i18n.php';
require $src . 'update_checker.php';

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
use Opencart\System\Library\Extension\Csomagpiac\I18n;
use Opencart\System\Library\Extension\Csomagpiac\UpdateChecker as Updates;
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

// Frissítés-ellenőrzés: GitHub „latest release” feldolgozása, verzió-összevetés, időzítés, értesítés szövege
$release = [
	'tag_name' => 'v1.2.0', 'draft' => false, 'prerelease' => false, 'published_at' => '2026-12-10T10:00:00Z',
	'html_url' => 'https://github.com/zsvdev/csomagpiac-opencart/releases/tag/v1.2.0',
	'body' => "## Újdonságok\n- **Frissítésjelzés** az adminban\n- Javítás",
	'assets' => [
		['name' => 'Csomagpiac-for-OpenCart-1.2-telepitesi-utmutato.pdf', 'browser_download_url' => 'https://github.com/zsvdev/csomagpiac-opencart/releases/download/v1.2.0/guide.pdf'],
		['name' => 'csomagpiac.ocmod.zip', 'browser_download_url' => 'https://github.com/zsvdev/csomagpiac-opencart/releases/download/v1.2.0/csomagpiac.ocmod.zip'],
	],
];
$parsed = Updates::parseRelease($release);
check('release version', '1.2.0', $parsed['version'] ?? null);
check('release package link', 'https://github.com/zsvdev/csomagpiac-opencart/releases/download/v1.2.0/csomagpiac.ocmod.zip', $parsed['download_url'] ?? null);
check('release page link', 'https://github.com/zsvdev/csomagpiac-opencart/releases/tag/v1.2.0', $parsed['url'] ?? null);
check('release without package links to the release page', $release['html_url'], Updates::parseRelease(['assets' => []] + $release)['download_url'] ?? null);
check('foreign links are not used', 'https://github.com/zsvdev/csomagpiac-opencart/releases/tag/v1.2.0', Updates::parseRelease(['html_url' => 'https://evil.example/x', 'assets' => [['name' => 'csomagpiac.ocmod.zip', 'browser_download_url' => 'https://evil.example/x.zip']]] + $release)['download_url'] ?? null);
check('tag without v', '1.3.0', Updates::parseRelease(['tag_name' => '1.3.0'] + $release)['version'] ?? null);
check('prerelease ignored', null, Updates::parseRelease(['prerelease' => true] + $release));
check('draft ignored', null, Updates::parseRelease(['draft' => true] + $release));
check('non-version tag ignored', null, Updates::parseRelease(['tag_name' => 'latest'] + $release));
check('newer version', true, Updates::isNewer('1.1.0', '1.0.2'));
check('same version', false, Updates::isNewer('1.1.0', '1.1.0'));
check('older version', false, Updates::isNewer('1.0.2', '1.1.0'));
check('numeric compare (1.0.10 > 1.0.9)', true, Updates::isNewer('1.0.10', '1.0.9'));
check('invalid latest version', false, Updates::isNewer('1.1', '1.0.0'));
check('installed version is semantic', true, (bool)preg_match('/^\d+\.\d+\.\d+$/', Csomagpiac::VERSION));
$now = 1_800_000_000;
check('first check is due', true, Updates::due(null, $now));
check('successful check: not due within 12 h', false, Updates::due(['checked_at' => $now - 3600, 'ok' => true], $now));
check('successful check: due after 12 h', true, Updates::due(['checked_at' => $now - 43200, 'ok' => true], $now));
check('failed check: retried after 3 h', true, Updates::due(['checked_at' => $now - 10800, 'ok' => false], $now));
check('failed check: not retried within 3 h', false, Updates::due(['checked_at' => $now - 3600, 'ok' => false], $now));
check('release notes as html', '<p><strong>Újdonságok</strong></p><ul><li><strong>Frissítésjelzés</strong> az adminban</li><li>Javítás</li></ul>', Updates::notesHtml($release['body']));
check('release notes are escaped', '<p>&lt;script&gt;x&lt;/script&gt;</p>', Updates::notesHtml('<script>x</script>'));
check('release notes inline code', '<p>Töltsd le: <code>csomagpiac.ocmod.zip</code> &lt;bolt&gt;</p>', Updates::notesHtml('Töltsd le: `csomagpiac.ocmod.zip` <bolt>'));
I18n::setLanguage('hu');
$text = Updates::notificationText($parsed, '1.1.0');
check('notification names both versions', true, str_contains($text, 'Csomagpiac for OpenCart 1.2.0 (telepítve: 1.1.0)'));
check('notification links the package', true, str_contains($text, 'href="https://github.com/zsvdev/csomagpiac-opencart/releases/download/v1.2.0/csomagpiac.ocmod.zip"'));
check('notification explains the update', true, str_contains($text, 'extension/csomagpiac mappájába'));
check('notification title fits the column', true, mb_strlen(Updates::notificationTitle('10.10.10')) <= 64);
I18n::setLanguage('en');
echo $failed ? "\n$failed of $count checks failed\n" : "$count checks passed\n";
exit($failed ? 1 : 0);
