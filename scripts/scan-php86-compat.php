<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$lock = json_decode((string) file_get_contents($root . '/composer.lock'), true);
$packages = array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []);

echo "=== Composer PHP constraints that may exclude 8.6 ===\n";
$blocked = [];
foreach ($packages as $package) {
    $req = $package['require']['php'] ?? null;
    if ($req === null) {
        continue;
    }
    $excludes86 = false;
    if (preg_match('/~8\.5\.0|<\s*8\.6|<=\s*8\.5/', $req) && ! preg_match('/8\.6|~8\.6/', $req)) {
        $excludes86 = true;
    }
    if (preg_match('/<\s*8\.5|<=\s*8\.4/', $req)) {
        $excludes86 = true;
    }
    if ($excludes86) {
        $blocked[] = sprintf('%s@%s requires %s', $package['name'], $package['version'], $req);
    }
}
if ($blocked === []) {
    echo "None found.\n";
} else {
    echo implode(PHP_EOL, $blocked) . PHP_EOL;
}

$dirs = ['app', 'bootstrap', 'config', 'database', 'routes', 'tests', 'scripts'];
$patterns = [
    'noncanonical_cast' => '/\((?:integer|boolean|double|binary)\)/i',
    'curl_close' => '/\bcurl_close\s*\(/',
    'imagedestroy' => '/\bimagedestroy\s*\(/',
    'finfo_close' => '/\bfinfo_close\s*\(/',
    'xml_parser_free' => '/\bxml_parser_free\s*\(/',
    'setAccessible' => '/->setAccessible\s*\(/',
    'pdo_mysql_attr' => '/PDO::MYSQL_ATTR_/',
    'http_response_header' => '/\$http_response_header\b/',
    'sleep_wakeup' => '/function\s+__(?:sleep|wakeup)\s*\(/',
    'is_double_alias' => '/\b(?:is_double|is_long|is_integer|doubleval)\s*\(/',
    'spl_object_hash' => '/\bspl_object_hash\s*\(/',
    'mbregex' => '/\bmb_(?:ereg|eregi|split|regex_)/',
    'metaphone' => '/\bmetaphone\s*\(/',
    'strcoll' => '/\bstrcoll\s*\(/',
    'sort_locale' => '/\bSORT_LOCALE_STRING\b/',
    'utf8_encode' => '/\butf8_(?:en|de)code\s*\(/',
    'each' => '/\beach\s*\(/',
    'create_function' => '/\bcreate_function\s*\(/',
    'money_format' => '/\bmoney_format\s*\(/',
    'filter_sanitize_string' => '/FILTER_SANITIZE_STRING/',
    'define_case_insensitive' => '/\bdefine\s*\([^)]+,[^)]+,\s*(?:true|false)\s*\)/',
    'mysqli_stmt_init' => '/\b(?:mysqli_stmt_init|->stmt_init)\s*\(/',
    'mysqli_get_charset' => '/\b(?:mysqli_get_charset|->get_charset)\s*\(/',
    'splfileobject_csv' => '/SplFileObject[\s\S]{0,80}->(?:fgetcsv|fputcsv|setCsvControl|getCsvControl)\s*\(/',
    'nullable_debuginfo' => '/function\s+__debugInfo\s*\([^)]*\)\s*:\s*\?array/',
    'implicit_nullable' => '/function\s+\w+\s*\([^)]*(?<!\?|\\|\|)[A-Z\\\\][\w\\\\]*\s+\$\w+\s*=\s*null/',
];

echo "\n=== Application pattern scan ===\n";
$hits = [];
foreach ($dirs as $dir) {
    $path = $root . DIRECTORY_SEPARATOR . $dir;
    if (! is_dir($path)) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $contents = (string) file_get_contents($file->getPathname());
        $relative = substr($file->getPathname(), strlen($root) + 1);
        foreach ($patterns as $name => $regex) {
            if (preg_match_all($regex, $contents, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $match) {
                    $line = substr_count(substr($contents, 0, $match[1]), "\n") + 1;
                    $hits[] = sprintf('%s:%d [%s] %s', $relative, $line, $name, trim($match[0]));
                }
            }
        }
        if (preg_match_all('/finally\s*\{/', $contents, $finallyMatches, PREG_OFFSET_CAPTURE)) {
            foreach ($finallyMatches[0] as $finallyMatch) {
                $start = $finallyMatch[1];
                $brace = strpos($contents, '{', $start);
                if ($brace === false) {
                    continue;
                }
                $depth = 0;
                $len = strlen($contents);
                for ($i = $brace; $i < $len; $i++) {
                    $ch = $contents[$i];
                    if ($ch === '{') {
                        $depth++;
                    } elseif ($ch === '}') {
                        $depth--;
                        if ($depth === 0) {
                            $block = substr($contents, $brace, $i - $brace + 1);
                            if (preg_match('/\breturn\b/', $block)) {
                                $line = substr_count(substr($contents, 0, $start), "\n") + 1;
                                $hits[] = sprintf('%s:%d [return_in_finally] return inside finally', $relative, $line);
                            }
                            break;
                        }
                    }
                }
            }
        }
        if (preg_match_all('/function\s+__(?:construct|destruct)\s*\([^)]*\)\s*(?::[^{]+)?\{/', $contents, $ctorMatches, PREG_OFFSET_CAPTURE)) {
            foreach ($ctorMatches[0] as $ctorMatch) {
                $brace = strpos($contents, '{', $ctorMatch[1]);
                if ($brace === false) {
                    continue;
                }
                $depth = 0;
                $len = strlen($contents);
                for ($i = $brace; $i < $len; $i++) {
                    $ch = $contents[$i];
                    if ($ch === '{') {
                        $depth++;
                    } elseif ($ch === '}') {
                        $depth--;
                        if ($depth === 0) {
                            $block = substr($contents, $brace, $i - $brace + 1);
                            if (preg_match('/\breturn\s+[^;]+;/', $block) || preg_match('/\byield\b/', $block)) {
                                $line = substr_count(substr($contents, 0, $ctorMatch[1]), "\n") + 1;
                                $hits[] = sprintf('%s:%d [construct_return] return/yield in construct/destruct', $relative, $line);
                            }
                            break;
                        }
                    }
                }
            }
        }
    }
}

if ($hits === []) {
    echo "No application hits.\n";
} else {
    echo implode(PHP_EOL, $hits) . PHP_EOL;
}

echo "\n=== php -l on application files ===\n";
$lintFails = 0;
$lintCount = 0;
foreach (array_merge($dirs, ['public']) as $dir) {
    $path = $root . DIRECTORY_SEPARATOR . $dir;
    if (! is_dir($path)) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $lintCount++;
        $output = [];
        $code = 0;
        exec('php -d display_errors=1 -d error_reporting=E_ALL -l ' . escapeshellarg($file->getPathname()) . ' 2>&1', $output, $code);
        $text = implode("\n", $output);
        if ($code !== 0 || stripos($text, 'Deprecated') !== false || stripos($text, 'Warning') !== false) {
            $lintFails++;
            echo $text . PHP_EOL;
        }
    }
}
echo "Linted {$lintCount} files, issues: {$lintFails}\n";
