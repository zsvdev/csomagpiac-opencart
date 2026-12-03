<?php
/**
 * A könyvtár fordítandó szövegeinek kigyűjtése, és a hiányzó magyar fordítások jelzése.
 *
 * Használat: php tools/extract-strings.php
 */
$root = dirname(__DIR__) . '/src/system/library';
$strings = [];

$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

foreach ($iterator as $file) {
	$path = str_replace('\\', '/', $file->getPathname());

	if (substr($path, -4) !== '.php' || strpos($path, '/vendor/') !== false || strpos($path, '/i18n/') !== false) {
		continue;
	}

	$source = file_get_contents($path);

	preg_match_all("/I18n::t\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $source, $matches);

	foreach ($matches[1] as $text) {
		$strings[stripslashes($text)] = true;
	}

	preg_match_all("/(?:label|title|parcelRules): '((?:[^'\\\\]|\\\\.)*)'/", $source, $matches);

	foreach ($matches[1] as $text) {
		$strings[stripslashes($text)] = true;
	}
}

ksort($strings);

$hu = is_file($root . '/i18n/hu.php') ? include $root . '/i18n/hu.php' : [];
$missing = array_diff(array_keys($strings), array_keys($hu));
$unused = array_diff(array_keys($hu), array_keys($strings));

echo count($strings), " strings, ", count($missing), " missing in hu.php, ", count($unused), " unused\n";

foreach ($missing as $text) {
	echo "MISSING: ", $text, "\n";
}

foreach ($unused as $text) {
	echo "UNUSED: ", $text, "\n";
}

exit($missing ? 1 : 0);
