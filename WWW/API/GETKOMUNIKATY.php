<?php
require_once __DIR__ . '/db.php';
header('Content-Type: application/json; charset=utf-8');

$application_id = $_GET['application_id'] ?? '';
$token          = $_GET['token'] ?? '';
$format         = $_GET['format'] ?? 'json';

if ($application_id === '' || $token === '') {
    http_response_code(400);
    echo json_encode(['success'=>false,'error'=>'missing_application_id_or_token']);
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

    $stmt = $pdo->prepare("
        SELECT id AS actionid, type, title, message, closable, is_modal
        FROM systeminfo_actions
        WHERE application_id = :id AND delivered_at IS NULL
        ORDER BY id ASC
        LIMIT 25
    ");
    $stmt->execute([':id'=>$application_id]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if ($format === 'tsv') {
        header('Content-Type: text/plain; charset=utf-8');
        foreach ($rows as $r) {
            $line = [
                $r['actionid'],
                $r['type'],
                (int)$r['closable'],
                (int)$r['is_modal'],
                str_replace(["\t","\n","\r"], ['\\t','\\n','\\r'], $r['title']),
                str_replace(["\t","\n","\r"], ['\\t','\\n','\\r'], $r['message']),
            ];
            echo implode("\t", $line) . "\n";
        }
        exit;
    }

    echo json_encode(['success'=>true,'actions'=>$rows], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success'=>false,'error'=>'server_error']);
}
