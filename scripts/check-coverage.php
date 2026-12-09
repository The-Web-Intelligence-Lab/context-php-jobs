<?php

declare(strict_types=1);

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php scripts/check-coverage.php <clover-file> <minimum-percent>\n");
    exit(2);
}

$coverageFile = $argv[1];
$minimumCoverage = filter_var($argv[2], FILTER_VALIDATE_FLOAT);

if (false === $minimumCoverage || $minimumCoverage < 0 || $minimumCoverage > 100) {
    fwrite(STDERR, "Minimum coverage must be a percentage from 0 to 100.\n");
    exit(2);
}

if (!is_file($coverageFile) || false === ($coverage = simplexml_load_file($coverageFile))) {
    fwrite(STDERR, sprintf("Unable to read Clover coverage report: %s\n", $coverageFile));
    exit(2);
}

$metrics = $coverage->project->metrics ?? null;

if (null === $metrics) {
    fwrite(STDERR, "Clover report does not contain project metrics.\n");
    exit(2);
}

$statements = (int) $metrics['statements'];
$coveredStatements = (int) $metrics['coveredstatements'];

if (0 === $statements) {
    fwrite(STDERR, "Clover report contains no executable statements.\n");
    exit(2);
}

$coveragePercent = $coveredStatements / $statements * 100;
printf("Statement coverage: %.2f%% (minimum %.2f%%)\n", $coveragePercent, $minimumCoverage);

if ($coveragePercent < $minimumCoverage) {
    exit(1);
}
