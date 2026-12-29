<?php

declare(strict_types=1);

/**
 * Apply narrow PHP 8.6 compatibility patches to dependencies that have not
 * published a tagged release yet. Safe to run repeatedly.
 */

$root = dirname(__DIR__);

$replacements = [
    $root . '/vendor/webklex/php-imap/src/Message.php' => [
        'is_long(' => 'is_int(',
    ],
    $root . '/vendor/phpoffice/phpword/src/PhpWord/Shared/PCLZip/pclzip.lib.php' => [
        'is_integer(' => 'is_int(',
    ],
    $root . '/vendor/aws/aws-crt-php/src/AWS/CRT/NativeResource.php' => [
        'spl_object_hash($this)' => '(string) spl_object_id($this)',
    ],
    $root . '/vendor/dompdf/dompdf/src/Frame.php' => [
        'spl_object_hash($this->_node)' => '(string) spl_object_id($this->_node)',
        'spl_object_hash($this->_parent->_node)' => '(string) spl_object_id($this->_parent->_node)',
        'spl_object_hash($this->_prev_sibling->_node)' => '(string) spl_object_id($this->_prev_sibling->_node)',
        'spl_object_hash($this->_next_sibling->_node)' => '(string) spl_object_id($this->_next_sibling->_node)',
        'spl_object_hash($frame->get_node())' => '(string) spl_object_id($frame->get_node())',
    ],
];

$changed = 0;

foreach ($replacements as $file => $map) {
    if (! is_file($file)) {
        fwrite(STDERR, "Skip missing file: {$file}\n");
        continue;
    }

    $original = (string) file_get_contents($file);
    $updated = strtr($original, $map);

    if ($updated !== $original) {
        file_put_contents($file, $updated);
        $changed++;
        echo 'Patched ' . substr($file, strlen($root) + 1) . PHP_EOL;
    }
}

if ($changed === 0) {
    echo "PHP 8.6 vendor patches already applied.\n";
}
