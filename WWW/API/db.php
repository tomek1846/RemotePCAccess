<?php
/* db.php – centralny plik połączenia z bazą */

define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'tomekfpl_remoteaccessor_db');
define('DB_USER', 'tomekfpl_remoteaccessor_db');
define('DB_PASS', 'xanGchaDBnbPkyQzqD9b');
define('DB_CHARSET', 'utf8mb4');

$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
} catch (PDOException $e) {
    error_log("DB connection error: " . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'database_unavailable']);
    exit;
}

return $pdo;