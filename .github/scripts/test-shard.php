<?php

declare(strict_types=1);

[, $configuration, $suites, $shard, $total, $output] = array_pad($argv, 6, null);

if (null === $output || !ctype_digit((string) $shard) || !ctype_digit((string) $total) || (int) $shard < 1 || (int) $shard > (int) $total) {
    fwrite(\STDERR, "Usage: test-shard.php <phpunit config> <suite[,suite]> <shard> <total> <output config>\n");
    exit(2);
}

$document = new DOMDocument();
$document->preserveWhiteSpace = false;
$document->formatOutput = true;
if (!$document->load($configuration)) {
    fwrite(\STDERR, "Cannot read {$configuration}\n");
    exit(2);
}

$root = dirname(realpath($configuration));
$wanted = explode(',', $suites);
$files = [];
$testsuites = $document->getElementsByTagName('testsuites')->item(0);

foreach ($document->getElementsByTagName('testsuite') as $testsuite) {
    $name = $testsuite->getAttribute('name');
    if (!in_array($name, $wanted, true)) {
        continue;
    }
    $wanted = array_values(array_diff($wanted, [$name]));
    $excludes = [];
    foreach ($testsuite->getElementsByTagName('exclude') as $exclude) {
        $excludes[] = rtrim($exclude->textContent, '/').'/';
    }
    foreach ($testsuite->getElementsByTagName('directory') as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory->textContent, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if (!str_ends_with($path, 'Test.php')) {
                continue;
            }
            foreach ($excludes as $exclude) {
                if (str_starts_with($path, $exclude)) {
                    continue 2;
                }
            }
            $files[$path] = true;
        }
    }
}

if ([] !== $wanted) {
    fwrite(\STDERR, 'Unknown testsuite: '.implode(', ', $wanted)."\n");
    exit(2);
}

$files = array_keys($files);
sort($files, \SORT_STRING);

$shardSuite = $document->createElement('testsuite');
$shardSuite->setAttribute('name', 'shard');
foreach ($files as $index => $path) {
    if ($index % (int) $total === (int) $shard - 1) {
        $shardSuite->appendChild($document->createElement('file', $path));
    }
}

while ($testsuites->firstChild) {
    $testsuites->removeChild($testsuites->firstChild);
}
$testsuites->appendChild($shardSuite);

if (false === $document->save($root.'/'.$output)) {
    fwrite(\STDERR, "Cannot write {$output}\n");
    exit(1);
}

fwrite(\STDOUT, sprintf("Shard %d of %d: %d of %d test files\n", $shard, $total, $shardSuite->childNodes->length, count($files)));
