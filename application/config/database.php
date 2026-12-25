<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once __DIR__ . '/tiketsync.php';

$active_group = 'default';
$query_builder = TRUE;

// Note: system/database/drivers/mysqli/mysqli_driver.php executes
// SET SESSION ... time_zone = "+07:00" via MYSQLI_INIT_COMMAND immediately on connect.
$db['default'] = array(
	'dsn'          => '',
	'hostname'     => (string) tiketsync_config('DB_HOST', '127.0.0.1'),
	'port'         => (int) tiketsync_config('DB_PORT', 3306),
	'username'     => (string) tiketsync_config('DB_USER', 'root'),
	'password'     => (string) tiketsync_config('DB_PASSWORD', ''),
	'database'     => (string) tiketsync_config('DB_NAME', 'tiketsync'),
	'dbdriver'     => 'mysqli',
	'dbprefix'     => '',
	'pconnect'     => FALSE,
	'db_debug'     => (ENVIRONMENT !== 'production'),
	'cache_on'     => FALSE,
	'cachedir'     => '',
	'char_set'     => 'utf8mb4',
	'dbcollat'     => 'utf8mb4_unicode_ci',
	'swap_pre'     => '',
	'encrypt'      => FALSE,
	'compress'     => FALSE,
	'stricton'     => TRUE,
	'failover'     => array(),
	'save_queries' => TRUE,
);
