<?php
/**
 * TiketSync CLI Test Runner
 * Executes every tests/unit/test_*.php and tests/integration/test_*.php in an isolated PHP process.
 */

$root = dirname(__DIR__);
$patterns = array(
	$root . '/tests/unit/test_*.php',
	$root . '/tests/integration/test_*.php',
);

$files = array();
foreach ($patterns as $pattern)
{
	$matched = glob($pattern);
	if (is_array($matched))
	{
		sort($matched);
		$files = array_merge($files, $matched);
	}
}

if (count($files) === 0)
{
	echo "No test files found.\n";
	exit(1);
}

$passedSuites = 0;
$failedSuites = array();

foreach ($files as $file)
{
	$rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
	echo "=== RUN {$rel} ===\n";
	$output = array();
	$exitCode = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $output, $exitCode);
	echo implode("\n", $output) . "\n\n";

	if ($exitCode === 0)
	{
		$passedSuites++;
	}
	else
	{
		$failedSuites[] = $rel . " (exit {$exitCode})";
	}
}

echo 'Total suites: ' . count($files) . " | Passed: {$passedSuites} | Failed: " . count($failedSuites) . "\n";
if (count($failedSuites) > 0)
{
	echo 'Failed suites: ' . implode(', ', $failedSuites) . "\n";
	exit(1);
}

exit(0);
