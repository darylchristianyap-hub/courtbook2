<?php
// Database settings. Prefer environment variables for hosted deployments.
// Supported variables: CB_DB_* or Railway's MYSQL* variables.

const DB_HOST = 'localhost';
const DB_PORT = '3306';
const DB_NAME = 'courtbook_db';
const DB_USER = 'root';
const DB_PASS = '';

const APP_TIMEZONE = 'Asia/Manila';   // venue timezone: all booking times use this

date_default_timezone_set(APP_TIMEZONE);

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $host = getenv('CB_DB_HOST') ?: (getenv('MYSQLHOST') ?: DB_HOST);
        $port = getenv('CB_DB_PORT') ?: (getenv('MYSQLPORT') ?: DB_PORT);
        $name = getenv('CB_DB_NAME') ?: (getenv('MYSQLDATABASE') ?: DB_NAME);
        $user = getenv('CB_DB_USER') ?: (getenv('MYSQLUSER') ?: DB_USER);
        $passEnv = getenv('CB_DB_PASS');
        $pass = $passEnv !== false ? $passEnv : (getenv('MYSQLPASSWORD') !== false ? getenv('MYSQLPASSWORD') : DB_PASS);

        $databaseUrl = getenv('DATABASE_URL');
        if ($databaseUrl) {
            $url = parse_url($databaseUrl);
            if ($url) {
                $host = $url['host'] ?? $host;
                $port = (string)($url['port'] ?? $port);
                $name = isset($url['path']) ? ltrim($url['path'], '/') : $name;
                $user = $url['user'] ?? $user;
                $pass = isset($url['pass']) ? $url['pass'] : $pass;
            }
        }

        $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';charset=utf8mb4';
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '" . date('P') . "'",
        ]);
    }
    return $pdo;
}
