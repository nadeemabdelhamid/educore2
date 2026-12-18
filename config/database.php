<?php

function getDB()
{
    static $pdo = null;

    if ($pdo !== null) {
        return $pdo;
    }

    $host = getenv('DB_HOST');
    $port = getenv('DB_PORT') ?: 4000;
    $user = getenv('DB_USER');
    $pass = getenv('DB_PASSWORD');
    $name = getenv('DB_NAME');

    // Check environment variables without exposing credentials
    error_log('DB_HOST: ' . ($host ? 'SET' : 'MISSING'));
    error_log('DB_USER: ' . ($user ? 'SET' : 'MISSING'));
    error_log('DB_PASSWORD: ' . ($pass !== false && $pass !== '' ? 'SET' : 'MISSING'));
    error_log('DB_NAME: ' . ($name ? 'SET' : 'MISSING'));

    try {
        if (!$host || !$user || !$pass || !$name) {
            throw new RuntimeException('One or more database environment variables are missing.');
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_SSL_CA => '/etc/ssl/certs/ca-certificates.crt',
            PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
        ];

        $dsn = "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4";

        $pdo = new PDO($dsn, $user, $pass, $options);

        error_log('DATABASE CONNECTION: SUCCESS');

        return $pdo;

    } catch (Throwable $e) {
        error_log('DATABASE ERROR: ' . $e->getMessage());
        throw new RuntimeException('Database connection failed');
    }
}
