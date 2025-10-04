<?php
declare(strict_types=1);
session_start();
require_once '../API/db.php';

$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$info = '';
$application_id = $_POST['application_id'] ?? '';
$type    = $_POST['type'] ?? 'INFO';
$title   = $_POST['title'] ?? '';
$message = $_POST['message'] ?? '';
$closable = isset($_POST['closable']) ? 1 : 0;
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $closable = 1;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfOk = isset($_POST['csrf']) && hash_equals($_SESSION['csrf'], $_POST['csrf']);
    if ($csrfOk) {
        $validType = in_array($type, ['INFO','WARNING','ERROR'], true);
        if ($application_id !== '' && $title !== '' && $message !== '' && $validType) {
            $agentStmt = $pdo->prepare('SELECT id FROM agents WHERE application_id = :app LIMIT 1');
            $agentStmt->execute([':app' => $application_id]);
            $agentId = $agentStmt->fetchColumn();
            if ($agentId) {
                try {
                    $stmt = $pdo->prepare("INSERT INTO agent_messages (agent_id, message_type, title, body, closable, created_at)
                                           VALUES (:agent_id, :type, :title, :body, :closable, NOW())");
                    $stmt->execute([
                        ':agent_id' => $agentId,
                        ':type' => $type,
                        ':title' => $title,
                        ':body' => $message,
                        ':closable' => $closable
                    ]);
                    $_SESSION['flash'] = '✅ Dodano komunikat (ID: '.$pdo->lastInsertId().').';
                    $_SESSION['csrf'] = bin2hex(random_bytes(32));
                    header('Location: '.$_SERVER['PHP_SELF'].'?application_id='.urlencode($application_id));
                    exit;
                } catch (Throwable $e) {
                    $info = '❌ Błąd zapisu: '.$e->getMessage();
                }
            } else {
                $info = '❌ Nie znaleziono agenta o podanym ID.';
            }
        } else {
            $info = '❌ Błąd: uzupełnij wszystkie pola.';
        }
    } else {
        http_response_code(403);
        $info = '❌ Błędny token bezpieczeństwa (CSRF).';
    }
}

$filter_id = $_GET['application_id'] ?? '';
$rows = [];
if ($filter_id !== '') {
    $agentStmt = $pdo->prepare('SELECT id FROM agents WHERE application_id = :app LIMIT 1');
    $agentStmt->execute([':app' => $filter_id]);
    $agentId = $agentStmt->fetchColumn();
    if ($agentId) {
        $q = $pdo->prepare("SELECT id, message_type, title, closable, created_at
                        FROM agent_messages
                        WHERE agent_id = :agent_id AND delivered_at IS NULL
                        ORDER BY id DESC LIMIT 100");
        $q->execute([':agent_id'=>$agentId]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    }
}
?>
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <title>Panel komunikatów</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <style>
    @keyframes stars {
      from {background-position: 0 0;}
      to {background-position: 10000px 5000px;}
    }
    body {
      font-family: "Segoe UI", Roboto, sans-serif;
      background: radial-gradient(ellipse at bottom, #1b2735 0%, #090a0f 100%);
      color: #e0e0ff;
      margin:0;
      padding:20px;
      min-height:100vh;
      display:flex;
      flex-direction:column;
      align-items:center;
      background-image: url('./tlo.jpg');
      background-size: cover;
      background-position: center;
      background-attachment: fixed;
      background-repeat: repeat;
      animation: stars 200s linear infinite;
    }
    h1 { color:#9d4edd; text-shadow:0 0 10px #9d4edd; margin-bottom:20px; }
    h2 { color:#48cae4; margin-bottom:15px; }
    .container {
      width:100%; max-width:900px;
      display:flex; flex-direction:column; gap:25px;
    }
    .card {
      background: rgba(20,20,35,0.85);
      border: 1px solid rgba(100,100,255,0.3);
      border-radius: 16px;
      padding: 20px;
      box-shadow: 0 0 25px rgba(120,80,255,0.4);
    }
    label { display:block; font-weight:600; margin:10px 0 6px; }
    input[type="text"], textarea, select {
      width:100%; padding:12px;
      border:none; border-radius:8px;
      background: rgba(40,40,70,0.9);
      color:#fff; font-size:15px;
      box-shadow: inset 0 0 5px rgba(0,0,0,0.5);
    }
    textarea { resize:vertical; min-height:120px; }
    .checkbox {
      margin-top:15px;
      padding:10px;
      border-radius:8px;
      background: rgba(157,78,221,0.15);
      display:inline-block;
    }
    .checkbox label {
      font-weight:bold;
      color:#ffd60a;
      text-shadow:0 0 5px #ffea00;
    }
    .actions {
      margin-top:15px;
      display:flex;
      gap:12px;
      flex-wrap:wrap;
    }
    button {
      padding:12px 22px;
      border:none;
      border-radius:8px;
      font-weight:700;
      cursor:pointer;
      background: linear-gradient(45deg, #9d4edd, #3f37c9);
      color:#fff;
      box-shadow:0 0 12px rgba(157,78,221,0.7);
      transition:transform .2s, box-shadow .2s;
    }
    button:hover {
      transform:scale(1.05);
      box-shadow:0 0 20px rgba(157,78,221,1);
    }
    .flash,.info {
      padding:12px 16px;
      border-radius:8px;
      margin-bottom:10px;
      background:rgba(40,40,70,0.85);
      border-left:5px solid #48cae4;
      box-shadow:0 0 12px rgba(0,0,0,0.6);
    }
    table {
      width:100%;
      border-collapse:collapse;
      margin-top:15px;
      font-size:14px;
      border-radius:12px;
      overflow:hidden;
    }
    th, td {
      padding:12px;
      text-align:left;
    }
    th {
      background: rgba(70,70,120,0.9);
      color: #ffd60a;
    }
    tr {
      background: rgba(30,30,60,0.7);
      transition:background .2s;
    }
    tr:nth-child(even) { background: rgba(50,50,90,0.7); }
    tr:hover { background: rgba(80,80,140,0.8); }
    code { color:#48cae4; }
    @media(max-width:600px){
      table,thead,tbody,th,td,tr{display:block;width:100%;}
      tr{margin-bottom:12px;}
      th{display:none;}
      td{padding:8px;border-bottom:1px solid rgba(80,80,140,0.5);}
      td:before{
        content:attr(data-label);
        display:block;
        font-weight:bold;
        color:#48cae4;
        margin-bottom:4px;
      }
    }
  </style>
</head>
<body>
  <h1>🌌 Panel komunikatów</h1>
  <div class="container">
    <?php if ($flash): ?><div class="flash"><?= htmlspecialchars($flash) ?></div><?php endif; ?>
    <?php if ($info): ?><div class="info"><?= htmlspecialchars($info) ?></div><?php endif; ?>

    <div class="card">
      <h2>➕ Dodaj komunikat</h2>
      <form method="post" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
        <label>application_id</label>
        <input type="text" name="application_id" value="<?= htmlspecialchars($application_id) ?>">

        <label>Typ</label>
        <select name="type">
          <option value="INFO"   <?= $type==='INFO'?'selected':'' ?>>INFO</option>
          <option value="WARNING"<?= $type==='WARNING'?'selected':'' ?>>WARNING</option>
          <option value="ERROR"  <?= $type==='ERROR'?'selected':'' ?>>ERROR</option>
        </select>

        <label>Tytuł</label>
        <input type="text" name="title" value="<?= htmlspecialchars($title) ?>">

        <label>Wiadomość</label>
        <textarea name="message"><?= htmlspecialchars($message) ?></textarea>

        <div class="checkbox">
          <label><input type="checkbox" name="closable" <?= $closable?'checked':'' ?>> Zamykalny</label>
        </div>

        <div class="actions">
          <button type="submit">💾 Zapisz</button>
          <button type="reset">🧹 Wyczyść</button>
        </div>
      </form>
    </div>

    <div class="card">
      <h2>📋 Oczekujące</h2>
      <form method="get" class="actions">
        <input type="text" name="application_id" placeholder="application_id" value="<?= htmlspecialchars($filter_id) ?>" style="flex:1">
        <button type="submit">🔍 Pokaż</button>
      </form>
      <?php if ($filter_id !== ''): ?>
        <table>
          <thead>
            <tr><th>ID</th><th>Typ</th><th>Tytuł</th><th>Zamykalny</th><th>Dodano</th></tr>
          </thead>
          <tbody>
          <?php foreach ($rows as $r): ?>
            <tr>
              <td data-label="ID"><?= (int)$r['id'] ?></td>
              <td data-label="Typ"><?= htmlspecialchars($r['message_type']) ?></td>
              <td data-label="Tytuł"><?= htmlspecialchars($r['title']) ?></td>
              <td data-label="Zamykalny"><?= ((int)$r['closable']) ? '✅' : '❌' ?></td>
              <td data-label="Dodano"><?= htmlspecialchars($r['created_at']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>

    <div class="card">
      <p>🌐 API JSON: <code>requests.php?application_id=...&amp;token=...</code></p>
    </div>
  </div>
</body>
</html>
