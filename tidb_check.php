<?php
// Run once at https://yourdomain.com/tidb_check.php, then DELETE this file.
require_once __DIR__ . '/config/database.php';
header('Content-Type: text/plain; charset=utf-8');

$t = @fsockopen(DB_HOST, DB_PORT, $errno, $errstr, 6);
echo "1. Network to " . DB_HOST . ":" . DB_PORT . " ... " . ($t ? "OK" : "FAILED ($errstr) - your host may block outbound port " . DB_PORT) . "\n";
if ($t) fclose($t); else exit;

try {
    $pdo = getDB();
    echo "2. Login + TLS ........ OK\n";
    echo "3. Server version ..... " . $pdo->query("SELECT VERSION()")->fetchColumn() . "\n";
    $ssl = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch();
    echo "4. TLS cipher ......... " . ($ssl['Value'] ?? 'none (connection NOT encrypted)') . "\n";
    echo "5. sql_mode ........... " . $pdo->query("SELECT @@sql_mode")->fetchColumn() . "\n";
    $fk = $pdo->query("SHOW VARIABLES LIKE 'tidb_enable_foreign_key'")->fetch();
    echo "6. Foreign keys ....... " . ($fk ? "tidb_enable_foreign_key=" . $fk['Value'] : "n/a") . "\n";
    $n = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn();
    echo "7. Tables in " . DB_NAME . " ... $n (expected 34)\n";
} catch (Throwable $e) {
    echo "FAILED: " . $e->getMessage() . "\n";
}
echo "\nDELETE this file now.\n";
