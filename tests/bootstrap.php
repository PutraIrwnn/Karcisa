<?php
/**
 * Shared CLI test bootstrap for TiketSync unit & integration suites.
 */

date_default_timezone_set('Asia/Jakarta');

define('TIKETSYNC_ROOT', dirname(__DIR__));
require_once TIKETSYNC_ROOT . '/application/config/tiketsync.php';

$GLOBALS['__TS_ASSERTIONS'] = 0;
$GLOBALS['__TS_FAILURES'] = array();

/**
 * Connects to MySQL test server using TIKETSYNC_TEST_DB_PASS, config override, 'root', or ''.
 */
function tiketsync_test_db(bool $selectTestDb = true): mysqli
{
	$host = (string) tiketsync_config('DB_HOST', '127.0.0.1');
	$port = (int) tiketsync_config('DB_PORT', 3306);
	$user = (string) tiketsync_config('DB_USER', 'root');
	$dbName = (string) (getenv('TIKETSYNC_TEST_DB_NAME') !== false ? getenv('TIKETSYNC_TEST_DB_NAME') : 'tiketsync_test');

	$envPass = getenv('TIKETSYNC_TEST_DB_PASS');
	$candidates = ($envPass !== false)
		? array($envPass)
		: array((string) tiketsync_config('DB_PASSWORD', ''), 'root', '');
	$candidates = array_values(array_unique($candidates));

	$conn = null;
	foreach ($candidates as $pass)
	{
		$attempt = @new mysqli($host, $user, $pass, '', $port);
		if ($attempt && ! $attempt->connect_errno)
		{
			$conn = $attempt;
			break;
		}
	}

	if ($conn === null)
	{
		throw new RuntimeException('Unable to connect to MySQL test server at ' . $host . ':' . $port);
	}

	$conn->set_charset('utf8mb4');
	$conn->query("SET time_zone = '+07:00'");
	$conn->query("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@sql_mode, ''), 'STRICT_ALL_TABLES')");

	if ($selectTestDb)
	{
		if ( ! $conn->select_db($dbName))
		{
			tiketsync_test_reset_db($conn, $dbName);
		}
	}

	return $conn;
}

/**
 * Rebuilds the target test database from database/tiketsync.sql cleanly.
 */
function tiketsync_test_reset_db(mysqli $conn, string $dbName = 'tiketsync_test'): void
{
	$safeDb = preg_replace('/[^a-zA-Z0-9_]/', '', $dbName);
	if ($safeDb === '')
	{
		throw new InvalidArgumentException('Invalid test database name.');
	}

	$sqlFile = TIKETSYNC_ROOT . '/database/tiketsync.sql';
	if ( ! is_file($sqlFile))
	{
		throw new RuntimeException('Schema file missing: ' . $sqlFile);
	}

	if ( ! $conn->query("DROP DATABASE IF EXISTS `{$safeDb}`"))
	{
		throw new RuntimeException('Failed dropping test DB: ' . $conn->error);
	}
	if ( ! $conn->query("CREATE DATABASE `{$safeDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"))
	{
		throw new RuntimeException('Failed creating test DB: ' . $conn->error);
	}
	$conn->select_db($safeDb);
	$conn->set_charset('utf8mb4');
	$conn->query("SET time_zone = '+07:00'");

	$sql = file_get_contents($sqlFile);
	if ( ! $conn->multi_query($sql))
	{
		throw new RuntimeException('Failed importing tiketsync.sql: ' . $conn->error);
	}
	do
	{
		if ($res = $conn->store_result())
		{
			$res->free();
		}
		if ($conn->errno)
		{
			throw new RuntimeException('SQL import error: ' . $conn->error);
		}
	} while ($conn->more_results() && $conn->next_result());
}

function ts_assert(bool $condition, string $label): void
{
	$GLOBALS['__TS_ASSERTIONS']++;
	if ($condition)
	{
		echo "[PASS] {$label}\n";
		return;
	}
	$GLOBALS['__TS_FAILURES'][] = $label;
	echo "[FAIL] {$label}\n";
}

function ts_assert_eq($expected, $actual, string $label): void
{
	$ok = ($expected === $actual);
	$detail = $ok ? $label : $label . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')';
	ts_assert($ok, $detail);
}

function ts_test_summary(): void
{
	$total = $GLOBALS['__TS_ASSERTIONS'];
	$failed = count($GLOBALS['__TS_FAILURES']);
	echo "\nSummary: {$total} assertions, {$failed} failures.\n";
	exit($failed === 0 ? 0 : 1);
}
