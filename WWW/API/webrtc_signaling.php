<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../lib/utils.php';

const SIGNALING_STORAGE_BASE = __DIR__ . '/../storage/webrtc';
const OFFER_TTL_SECONDS = 900; /* 15 minutes */

function signaling_respond(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    echo json_encode($payload, JSON_THROW_ON_ERROR);
}

function signaling_error(string $code, string $message, int $status = 400): void
{
    signaling_respond([
        'success' => false,
        'error' => $code,
        'message' => $message,
    ], $status);
}

function ensure_signaling_dir(string $applicationId): string
{
    if (!is_dir(SIGNALING_STORAGE_BASE) && !mkdir(SIGNALING_STORAGE_BASE, 0775, true) && !is_dir(SIGNALING_STORAGE_BASE)) {
        throw new RuntimeException('Nie można utworzyć katalogu sygnalizacji.');
    }
    $safe = preg_replace('/[^a-zA-Z0-9_.-]+/', '_', $applicationId) ?? '';
    $safe = trim($safe, '._-');
    if ($safe === '') {
        $safe = 'app';
    }
    $dir = SIGNALING_STORAGE_BASE . '/' . $safe;
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Nie można przygotować katalogu sygnalizacji.');
    }

    return $dir;
}

function signaling_state_path(string $applicationId, string $monitorId): string
{
    $dir = ensure_signaling_dir($applicationId);
    $safeMonitor = preg_replace('/[^a-zA-Z0-9_.-]+/', '-', $monitorId) ?? 'monitor';
    $safeMonitor = trim($safeMonitor, '.-');
    if ($safeMonitor === '') {
        $safeMonitor = 'monitor';
    }

    return $dir . '/monitor-' . $safeMonitor . '.json';
}

function read_signaling_state(string $applicationId, string $monitorId): array
{
    $path = signaling_state_path($applicationId, $monitorId);
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    if ($raw === false || $raw === '') {
        return [];
    }
    try {
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? $decoded : [];
    } catch (Throwable $e) {
        return [];
    }
}

function write_signaling_state(string $applicationId, string $monitorId, array $state): void
{
    $path = signaling_state_path($applicationId, $monitorId);
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Nie można utworzyć katalogu stanu sygnalizacji.');
    }
    $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    file_put_contents($path, $json, LOCK_EX);
}

function parse_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    try {
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? $decoded : [];
    } catch (Throwable $e) {
        return [];
    }
}

function normalize_candidates($raw): array
{
    if (!is_array($raw)) {
        return [];
    }
    $result = [];
    foreach ($raw as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $candidate = trim((string)($entry['candidate'] ?? ''));
        if ($candidate === '') {
            continue;
        }
        $serverUrl = null;
        if (isset($entry['server_url'])) {
            $serverUrl = trim((string)$entry['server_url']);
        } elseif (isset($entry['serverUrl'])) {
            $serverUrl = trim((string)$entry['serverUrl']);
        }
        if ($serverUrl === '') {
            $serverUrl = null;
        }
        $result[] = [
            'candidate' => $candidate,
            'sdp_mid' => isset($entry['sdp_mid']) ? trim((string)$entry['sdp_mid']) : null,
            'sdp_mline_index' => isset($entry['sdp_mline_index']) ? (int)$entry['sdp_mline_index'] : 0,
            'server_url' => $serverUrl,
        ];
    }

    return $result;
}

function normalize_description($raw): ?array
{
    if (!is_array($raw)) {
        return null;
    }
    $type = strtolower(trim((string)($raw['type'] ?? '')));
    $sdp = (string)($raw['sdp'] ?? '');
    if ($type === '' || $sdp === '') {
        return null;
    }
    return [
        'type' => $type,
        'sdp' => $sdp,
    ];
}

try {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $query = $_GET ?? [];
    $body = $method === 'POST' ? parse_json_body() : [];
    $action = strtolower(trim((string)($body['action'] ?? $query['action'] ?? '')));
    if ($action === '') {
        signaling_error('missing_action', 'Brak parametru action.');
        return;
    }

    $applicationId = (string)($body['application_id'] ?? $query['application_id'] ?? '');
    $token = (string)($body['token'] ?? $query['token'] ?? '');
    $monitorId = (string)($body['monitor'] ?? $query['monitor'] ?? '');
    if ($applicationId === '' || $token === '') {
        signaling_error('missing_auth', 'Brak identyfikatora aplikacji lub tokenu.');
        return;
    }
    if ($monitorId === '') {
        signaling_error('missing_monitor', 'Brak identyfikatora monitora.');
        return;
    }

    $state = read_signaling_state($applicationId, $monitorId);
    $now = time();

    switch ($action) {
        case 'publish_offer':
            $offerId = trim((string)($body['offer_id'] ?? ''));
            $offer = normalize_description($body['offer'] ?? null);
            $candidates = normalize_candidates($body['candidates'] ?? []);
            $descriptor = is_array($body['descriptor'] ?? null) ? $body['descriptor'] : [];
            if ($offerId === '' || $offer === null) {
                signaling_error('invalid_offer', 'Niepoprawne dane oferty.');
                return;
            }
            $state = [
                'offer_id' => $offerId,
                'offer' => $offer,
                'offer_candidates' => $candidates,
                'descriptor' => $descriptor,
                'answer' => null,
                'answer_candidates' => [],
                'pending_ice' => [
                    'viewer' => [],
                    'agent' => [],
                ],
                'monitor' => $monitorId,
                'token' => $token,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            write_signaling_state($applicationId, $monitorId, $state);
            signaling_respond(['success' => true]);
            return;

        case 'poll_answer':
            $offerId = trim((string)($body['offer_id'] ?? $query['offer_id'] ?? ''));
            if ($offerId === '' || ($state['offer_id'] ?? null) !== $offerId) {
                signaling_respond(['success' => false, 'reason' => 'offer_mismatch']);
                return;
            }
            if (!isset($state['answer']) || $state['answer'] === null) {
                signaling_respond(['success' => false, 'reason' => 'pending']);
                return;
            }
            signaling_respond([
                'success' => true,
                'answer' => $state['answer'],
                'candidates' => $state['answer_candidates'] ?? [],
            ]);
            return;

        case 'consume_offer':
            if (!isset($state['offer_id'])) {
                signaling_error('not_available', 'Brak aktywnej oferty.', 404);
                return;
            }
            $offerAge = $now - (int)($state['updated_at'] ?? $state['created_at'] ?? $now);
            if ($offerAge > OFFER_TTL_SECONDS) {
                signaling_error('offer_expired', 'Oferta wygasła.', 410);
                return;
            }
            signaling_respond([
                'success' => true,
                'offer_id' => $state['offer_id'],
                'offer' => $state['offer'] ?? null,
                'candidates' => $state['offer_candidates'] ?? [],
                'descriptor' => $state['descriptor'] ?? [],
            ]);
            return;

        case 'submit_answer':
            $offerId = trim((string)($body['offer_id'] ?? ''));
            $answer = normalize_description($body['answer'] ?? null);
            $candidates = normalize_candidates($body['candidates'] ?? []);
            if ($offerId === '' || $answer === null) {
                signaling_error('invalid_answer', 'Niepoprawne dane odpowiedzi.');
                return;
            }
            if (($state['offer_id'] ?? null) !== $offerId) {
                signaling_error('offer_mismatch', 'Oferta nie jest już aktywna.', 409);
                return;
            }
            $state['answer'] = $answer;
            $state['answer_candidates'] = $candidates;
            $state['updated_at'] = $now;
            write_signaling_state($applicationId, $monitorId, $state);
            signaling_respond(['success' => true]);
            return;

        case 'submit_ice':
            $offerId = trim((string)($body['offer_id'] ?? ''));
            $origin = strtolower(trim((string)($body['origin'] ?? '')));
            $candidates = normalize_candidates($body['candidates'] ?? []);
            if ($offerId === '' || $origin === '' || empty($candidates)) {
                signaling_error('invalid_ice', 'Niepoprawne dane ICE.');
                return;
            }
            if (($state['offer_id'] ?? null) !== $offerId) {
                signaling_error('offer_mismatch', 'Oferta nie jest już aktywna.', 409);
                return;
            }
            if (!isset($state['pending_ice']) || !is_array($state['pending_ice'])) {
                $state['pending_ice'] = [
                    'viewer' => [],
                    'agent' => [],
                ];
            }
            if (!isset($state['pending_ice'][$origin])) {
                $state['pending_ice'][$origin] = [];
            }
            $state['pending_ice'][$origin] = array_merge($state['pending_ice'][$origin], $candidates);
            $state['updated_at'] = $now;
            write_signaling_state($applicationId, $monitorId, $state);
            signaling_respond(['success' => true]);
            return;

        case 'poll_ice':
            $offerId = trim((string)($body['offer_id'] ?? $query['offer_id'] ?? ''));
            $target = strtolower(trim((string)($body['target'] ?? $query['target'] ?? '')));
            if ($offerId === '' || $target === '') {
                signaling_error('invalid_request', 'Brak identyfikatora oferty lub odbiorcy.');
                return;
            }
            if (($state['offer_id'] ?? null) !== $offerId) {
                signaling_error('offer_mismatch', 'Oferta nie jest już aktywna.', 409);
                return;
            }
            if (!isset($state['pending_ice'][$target]) || !is_array($state['pending_ice'][$target])) {
                signaling_respond(['success' => true, 'candidates' => []]);
                return;
            }
            $candidates = $state['pending_ice'][$target];
            $state['pending_ice'][$target] = [];
            $state['updated_at'] = $now;
            write_signaling_state($applicationId, $monitorId, $state);
            signaling_respond([
                'success' => true,
                'candidates' => $candidates,
            ]);
            return;

        default:
            signaling_error('unknown_action', 'Nieobsługiwana akcja.');
            return;
    }
} catch (Throwable $e) {
    signaling_error('server_error', 'Błąd serwera: ' . $e->getMessage(), 500);
}
