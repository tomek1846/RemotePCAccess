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
        SELECT s.application_id, s.created_at, s.ipinfo_json, s.local_json,
               s.hostname, s.timezone, s.ip, s.country, s.loc,
               s.computer_name, s.cpu, s.ram_mb, s.token,
               h.cpu_model AS hardware_cpu,
               h.gpu_model AS hardware_gpu,
               h.ram_mb AS hardware_ram,
               h.os_name AS hardware_os_name,
               h.os_version AS hardware_os_version,
               h.agent_version AS hardware_agent_version,
               h.collected_at AS hardware_collected_at
        FROM systeminfo s
        LEFT JOIN systeminfo_hardware h ON h.application_id = s.application_id
        WHERE s.application_id = :application_id AND s.token = :token
        LIMIT 1
    ");
    $stmt->execute([
        ':application_id' => $application_id,
        ':token' => $token
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        $hardware = [
            'cpu' => $row['hardware_cpu'] ?? $row['cpu'] ?? null,
            'gpu' => $row['hardware_gpu'] ?? null,
            'ram_mb' => isset($row['hardware_ram']) ? (float) $row['hardware_ram'] : ($row['ram_mb'] ?? null),
            'os_name' => $row['hardware_os_name'] ?? null,
            'os_version' => $row['hardware_os_version'] ?? null,
            'agent_version' => $row['hardware_agent_version'] ?? null,
            'collected_at' => $row['hardware_collected_at'] ?? null,
        ];

        unset(
            $row['hardware_cpu'],
            $row['hardware_gpu'],
            $row['hardware_ram'],
            $row['hardware_os_name'],
            $row['hardware_os_version'],
            $row['hardware_agent_version'],
            $row['hardware_collected_at']
        );

        $row['hardware'] = $hardware;
        echo json_encode(['success' => true, 'data' => $row], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    } else {
        http_response_code(404);
        echo json_encode(['error' => 'not_found']);
    }
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'db_query_failed', 'details' => $e->getMessage()]);
}
