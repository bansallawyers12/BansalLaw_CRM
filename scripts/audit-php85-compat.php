<?php

declare(strict_types=1);

$lock = json_decode((string) file_get_contents(__DIR__ . '/../composer.lock'), true);
$packages = array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []);
$aliases = [];
foreach ($lock['aliases'] ?? [] as $alias) {
    $aliases[$alias['package']] = $alias['alias'] ?? null;
}

$incompatible85 = [];
$incompatible86 = [];

foreach ($packages as $package) {
    $req = $package['require']['php'] ?? null;
    if ($req === null) {
        continue;
    }

    $label = sprintf(
        '%s@%s requires %s',
        $package['name'],
        $aliases[$package['name']] ?? $package['version'],
        $req
    );

    $excludes85 = false;
    if (preg_match('/(?:>=|~|\^)8\.6|>=9\.|\^9\.|~9\.0/', $req)
        && ! preg_match('/8\.5|\^8\.4|\^8\.3|\^8\.2|\^8\.1|\^8\.0|>=8\.[012345]|8\.4\s*-|~8\.5\.0/', $req)) {
        $excludes85 = true;
    }
    if (preg_match('/<\s*8\.5|<=\s*8\.4/', $req)) {
        $excludes85 = true;
    }
    if ($excludes85) {
        $incompatible85[] = $label;
    }

    $excludes86 = false;
    if (preg_match('/~8\.5\.0|<\s*8\.6|<=\s*8\.5/', $req) && ! preg_match('/8\.6|~8\.6/', $req)) {
        $excludes86 = true;
    }
    if (preg_match('/<\s*8\.5|<=\s*8\.4/', $req)) {
        $excludes86 = true;
    }
    if ($excludes86) {
        $incompatible86[] = $label;
    }
}

$composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);
$platformPhp = $composer['config']['platform']['php'] ?? ($lock['platform']['php'] ?? 'not pinned');

echo 'Installed packages: ' . count($packages) . PHP_EOL;
echo 'Project PHP constraint: ' . ($composer['require']['php'] ?? 'n/a') . PHP_EOL;
echo 'Composer platform pin: ' . $platformPhp . PHP_EOL . PHP_EOL;

$failed = false;

if (($composer['require']['php'] ?? '') !== '^8.5') {
    echo "FAIL: Project PHP constraint must be ^8.5 so both 8.5 and 8.6 are allowed.\n";
    $failed = true;
}

if ($incompatible85 === []) {
    echo "PASS: No installed package excludes PHP 8.5.\n";
} else {
    echo "FAIL: Packages incompatible with PHP 8.5:\n";
    echo implode(PHP_EOL, $incompatible85) . PHP_EOL;
    $failed = true;
}

if ($incompatible86 === []) {
    echo "PASS: No installed package excludes PHP 8.6.\n";
} else {
    echo "FAIL: Packages incompatible with PHP 8.6:\n";
    echo implode(PHP_EOL, $incompatible86) . PHP_EOL;
    $failed = true;
}

exit($failed ? 1 : 0);
