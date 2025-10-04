<?php
require_once __DIR__ . '/db.php';
header('Content-Type: application/json; charset=utf-8');

$application_id = $_GET['application_id'] ?? '';
$token          = $_GET['token'] ?? '';
$actionid       = isset($_GET['actionid']) ? (int)$_GET['actionid'] : 0;

if ($application_id === '' || $token === '' || $actionid <= 0) {
    http_response_code(400);
    echo json_encode(['success'=>false,'error'=>'missing_params']);
    exit;
}

try {
    $auth = $pdo->prepare("SELECT 1 FROM systeminfo WHERE application_id = :id AND token = :t LIMIT 1");
    $auth->execute([':id'=>$application_id, ':t'=>$token]);
    if (!$auth->fetchColumn()) {
        http_response_code(403);
        echo json_encode(['success'=>false,'error'=>'invalid_credentials']);
        exit;
    }

    $upd = $pdo->prepare("
        UPDATE systeminfo_actions
        SET delivered_at = NOW()
        WHERE id = :aid AND application_id = :id AND delivered_at IS NULL
        LIMIT 1
    ");
    $upd->execute([':aid'=>$actionid, ':id'=>$application_id]);

    echo json_encode(['success'=>true, 'updated'=>$upd->rowCount()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success'=>false,'error'=>'server_error']);
}
