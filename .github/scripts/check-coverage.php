<?php

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php check-coverage.php <coverage.xml> <minimum>\n");
    exit(2);
}

$minimum = (float) $argv[2];
$coverage = simplexml_load_file($argv[1]);
if ($coverage === false) {
    fwrite(STDERR, "Unable to read coverage report.\n");
    exit(2);
}

$covered = 0;
$valid = 0;
foreach ($coverage->xpath('//class') ?: [] as $class) {
    $file = (string) $class['name'];
    if (! str_contains($file, '/src/Drivers/')
        && ! str_contains($file, '/src/Signers/')
        && ! str_contains($file, '/src/Support/TransactionRecorder.php')) {
        continue;
    }
    foreach ($class->xpath('./metrics') ?: [] as $metrics) {
        $statements = (int) $metrics['statements'];
        $coveredStatements = (int) $metrics['coveredstatements'];
        $valid += $statements;
        $covered += $coveredStatements;
    }
}

if ($valid === 0) {
    fwrite(STDERR, "No relevant coverage metrics found.\n");
    exit(2);
}

$percent = ($covered / $valid) * 100;
printf("Relevant source coverage: %.2f%% (minimum %.2f%%)\n", $percent, $minimum);
exit($percent >= $minimum ? 0 : 1);
