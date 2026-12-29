<?php

$lock = json_decode(file_get_contents(__DIR__ . '/../composer.lock'), true);
$packages = array_merge($lock['packages'], $lock['packages-dev'] ?? []);

$incompatible = [];

foreach ($packages as $package) {
    $req = $package['require']['php'] ?? null;
    if ($req === null) {
        continue;
    }

    $excludes84 = false;

    // Packages that explicitly require PHP 8.5+ and exclude 8.4.
    if (preg_match('/(?:>=|~|\^)8\.5|>=8\.6|>=9\.|\^9\.|~9\.0/', $req)
        && ! preg_match('/8\.4|\^8\.3|\^8\.2|\^8\.1|\^8\.0|>=8\.[01234]|8\.3\s*-/', $req)) {
        $excludes84 = true;
    }

    if (preg_match('/<\s*8\.4|<=\s*8\.3/', $req)) {
        $excludes84 = true;
    }

    if ($excludes84) {
        $incompatible[] = sprintf('%s@%s requires %s', $package['name'], $package['version'], $req);
    }
}

$composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);
$platformPhp = $composer['config']['platform']['php'] ?? ($lock['platform']['php'] ?? 'not pinned');

echo 'Installed packages: ' . count($packages) . PHP_EOL;
echo 'Project PHP constraint: ' . ($composer['require']['php'] ?? 'n/a') . PHP_EOL;
echo 'Composer platform pin: ' . $platformPhp . PHP_EOL . PHP_EOL;

if (($composer['require']['php'] ?? '') !== '^8.4') {
    echo "FAIL: Project PHP constraint must be ^8.4.\n";
    exit(1);
}

if ($incompatible === []) {
    echo "PASS: No installed package excludes PHP 8.4.\n";
} else {
    echo "FAIL: Packages incompatible with PHP 8.4:\n";
    echo implode(PHP_EOL, $incompatible) . PHP_EOL;
    exit(1);
}
