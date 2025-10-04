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
$ram_mb        = isset($data['local']['ram_mb']) ? (int)$data['local']['ram_mb'] : null;

// wygeneruj id (application_id) i token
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

    // UWAGA: tutaj zwracamy id (tak jak aplikacja oczekuje)
    echo json_encode(['success' => true, 'id' => $application_id, 'token' => $token]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'db_insert_failed', 'details' => $e->getMessage()]);
}
