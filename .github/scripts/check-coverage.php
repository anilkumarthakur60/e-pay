<?php

// Fails when the drivers, the signers or the recorder fall below the required line coverage.

if ($argc !== 3 || ! is_file($argv[1])) {
    fwrite(STDERR, "Usage: php check-coverage.php <clover.xml> <minimum percent>\n");
    exit(2);
}

$minimum = (float) $argv[2];
$groups = ['src/Drivers/' => [0, 0], 'src/Signers/' => [0, 0], 'src/Support/TransactionRecorder.php' => [0, 0]];
foreach (simplexml_load_file($argv[1])->xpath('//file') as $file) {
    foreach ($groups as $path => [$covered, $total]) {
        if (str_contains((string) $file['name'], '/'.$path)) {
            $groups[$path] = [$covered + (int) $file->metrics['coveredstatements'], $total + (int) $file->metrics['statements']];
        }
    }
}

$failed = false;
foreach ($groups as $path => [$covered, $total]) {
    $percent = $total ? $covered / $total * 100 : 0;
    $failed = $failed || $percent < $minimum;
    printf("%-40s %6.2f%% (minimum %.0f%%)\n", $path, $percent, $minimum);
}
exit($failed ? 1 : 0);
