<?php
/**
 * Telepítőcsomag készítése: dist/csomagpiac.ocmod.zip (Bővítmények > Telepítő).
 *
 * Használat: php tools/build.php
 */
$root = dirname(__DIR__);
$src = $root . '/src';
$dist = $root . '/dist';
$target = $dist . '/csomagpiac.ocmod.zip';

if (!class_exists('ZipArchive')) {
	fwrite(STDERR, "The zip PHP extension is required.\n");
	exit(1);
}

$install = json_decode((string)file_get_contents($src . '/install.json'), true);
$library = (string)file_get_contents($src . '/system/library/csomagpiac.php');

if (!preg_match("/VERSION = '([^']+)'/", $library, $match) || $match[1] !== ($install['version'] ?? '')) {
	fwrite(STDERR, "Version mismatch between install.json and system/library/csomagpiac.php.\n");
	exit(1);
}

if (!is_dir($dist)) {
	mkdir($dist, 0755, true);
}

if (is_file($target)) {
	unlink($target);
}

$zip = new ZipArchive();

if ($zip->open($target, ZipArchive::CREATE) !== true) {
	fwrite(STDERR, "Cannot create $target\n");
	exit(1);
}

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
$count = 0;

foreach ($files as $file) {
	$path = str_replace(DIRECTORY_SEPARATOR, '/',substr($file->getPathname(), strlen($src) + 1));

	if (preg_match('#(^|/)(\.DS_Store|Thumbs\.db)$#', $path)) {
		continue;
	}

	$zip->addFile($file->getPathname(), $path);
	$count++;
}

// Licenc a csomag gyökerébe (telepítéskor extension/csomagpiac/LICENSE)
$zip->addFile($root . "/LICENSE", "LICENSE");
$count++;

$zip->close();

printf("%s: %d files, %s KB (version %s)\n", $target, $count, number_format(filesize($target) / 1024, 1), $install['version']);
