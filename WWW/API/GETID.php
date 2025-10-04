<?php
require_once __DIR__ . '/db.php';
header('Content-Type: application/json; charset=utf-8');

$raw = file_get_contents('php://input');
if (!$raw) {
    http_response_code(400);
    echo json_encode(['error' => 'no_data']);
    exit;
}

$data = json_decode($raw, true);
if (json_last_error() !== JSON_ERROR_NONE) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_json']);
    exit;
}

$ipinfo = isset($data['ipinfo']) ? json_encode($data['ipinfo'], JSON_UNESCAPED_UNICODE) : null;
$local  = isset($data['local']) ? json_encode($data['local'], JSON_UNESCAPED_UNICODE) : null;

$hostname = $data['ipinfo']['hostname'] ?? null;
$timezone = $data['ipinfo']['timezone'] ?? null;
$ip       = $data['ipinfo']['ip'] ?? null;
$country  = $data['ipinfo']['country'] ?? null;
$loc      = $data['ipinfo']['loc'] ?? null;

$computer_name = $data['local']['computer_name'] ?? null;
$cpu           = $data['local']['cpu'] ?? null;
$gpu           = $data['local']['gpu'] ?? null;
$ram_mb        = isset($data['local']['ram_mb']) ? (int)$data['local']['ram_mb'] : null;
$os_name       = $data['local']['os_name'] ?? null;
$os_version    = $data['local']['os_version'] ?? null;
$agent_version = $data['local']['agent_version'] ?? null;
$collected_at  = $data['local']['collected_at'] ?? null;

$application_id = str_pad((string)random_int(1, 999999), 6, '0', STR_PAD_LEFT);
$token = bin2hex(random_bytes(20));

try {
    $stmt = $pdo->prepare("
        INSERT INTO systeminfo
        (application_id, ipinfo_json, local_json, hostname, timezone, ip, country, loc, computer_name, cpu, ram_mb, token)
        VALUES (:application_id, :ipinfo, :local, :hostname, :timezone, :ip, :country, :loc, :computer_name, :cpu, :ram_mb, :token)
    ");
    $stmt->execute([
        ':application_id' => $application_id,
        ':ipinfo' => $ipinfo,
        ':local' => $local,
        ':hostname' => $hostname,
        ':timezone' => $timezone,
        ':ip' => $ip,
        ':country' => $country,
        ':loc' => $loc,
        ':computer_name' => $computer_name,
        ':cpu' => $cpu,
        ':ram_mb' => $ram_mb,
        ':token' => $token
    ]);
    
    try {
        $hardware = $pdo->prepare(
            'INSERT INTO systeminfo_hardware (application_id, cpu_model, gpu_model, ram_mb, os_name, os_version, agent_version, collected_at, updated_at)
             VALUES (:app, :cpu, :gpu, :ram, :os_name, :os_version, :agent_version, :collected_at, NOW())
             ON DUPLICATE KEY UPDATE
                cpu_model = VALUES(cpu_model),
                gpu_model = VALUES(gpu_model),
                ram_mb = VALUES(ram_mb),
                os_name = VALUES(os_name),
                os_version = VALUES(os_version),
                agent_version = VALUES(agent_version),
                collected_at = COALESCE(VALUES(collected_at), collected_at),
                updated_at = NOW()'
        );
        $hardware->execute([
            ':app' => $application_id,
            ':cpu' => $cpu,
            ':gpu' => $gpu,
            ':ram' => $ram_mb,
            ':os_name' => $os_name,
            ':os_version' => $os_version,
            ':agent_version' => $agent_version,
            ':collected_at' => $collected_at,
        ]);
    } catch (Throwable $e) {
    }
    echo json_encode(['success' => true, 'id' => $application_id, 'token' => $token]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'db_insert_failed', 'details' => $e->getMessage()]);
}
