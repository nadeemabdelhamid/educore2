<?php
// ─────────────────────────────────────────────────
//  CHANGE THESE 4 VALUES BEFORE GOING LIVE
//  In cPanel: MySQL Databases → create DB + user
//  DB_HOST is almost always 'localhost' on cPanel
//  DB_NAME and DB_USER must include your cPanel
//  account prefix, e.g. "myuser_educore"
// ─────────────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_USER', 'YOUR_CPANEL_USERNAME_HERE');
define('DB_PASS', 'YOUR_DATABASE_PASSWORD_HERE');
define('DB_NAME', 'YOUR_CPANEL_USERNAME_DBNAME_HERE');

function getDB()
{
    static $pdo = null;
    if ($pdo === null) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            die(json_encode(['error' => 'Database connection failed: ' . $e->getMessage()]));
        }
    }
    return $pdo;
}
