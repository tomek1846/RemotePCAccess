<?php
require_once __DIR__ . '/db.php';
header('Content-Type: application/json; charset=utf-8');

// pobierz parametry z linka GET
$application_id = $_GET['application_id'] ?? null;
$token = $_GET['token'] ?? null;

if (!$application_id || !$token) {
    http_response_code(400);
    echo json_encode(['error' => 'missing_application_id_or_token']);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT application_id, created_at, ipinfo_json, local_json, 
               hostname, timezone, ip, country, loc, 
               computer_name, cpu, ram_mb, token
        FROM systeminfo
        WHERE application_id = :application_id AND token = :token
        LIMIT 1
    ");
    $stmt->execute([
        ':application_id' => $application_id,
        ':token' => $token
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        echo json_encode(['success' => true, 'data' => $row], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    } else {
        http_response_code(404);
        echo json_encode(['error' => 'not_found']);
    }
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'db_query_failed', 'details' => $e->getMessage()]);
}
