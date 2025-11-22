# WebSocket relay

Serwer pośredniczący typu WebSocket zastępuje dotychczasowe heartbeat-y HTTP i pozwala na równoczesną obsługę wielu agentów. Działa jako lekka warstwa push między aplikacją agenta a panelem WWW.

## Jak uruchomić
1. Przejdź do katalogu `WWW/API/WebSocket`.
2. Zainstaluj zależności: `npm install`.
3. Wystartuj serwer: `WS_PORT=8081 API_BASE_URL="https://twoja-domena/API" PANEL_SHARED_TOKEN="panel-secret" npm start`.
4. W panelu i w agencie skonfiguruj adres websocketu: `ws(s)://<host>:<port>`.

### Zmienne środowiskowe
- `WS_PORT` – port nasłuchu (domyślnie `8081`).
- `API_BASE_URL` – bazowy adres istniejącego API PHP (używane do aktualizacji statusów w `status.php`).
- `PANEL_SHARED_TOKEN` – prosty shared-secret, który panel podaje w pierwszej wiadomości (pole `panel_token`).

## Format wiadomości
Pierwsza wiadomość musi być typu `hello`:
- Agent: `{ "type": "hello", "role": "agent", "application_id": "...", "token": "...", "agent_version": "..." }`
- Panel: `{ "type": "hello", "role": "panel", "panel_token": "panel-secret" }`

Agenci wysyłają:
- Status: `{ "type": "status", "application_id": "...", "token": "...", "status": "ONLINE" }`
- Log: `{ "type": "log", "application_id": "...", "token": "...", "level": "INFO", "message": "..." }`

Panel otrzymuje broadcasty `agent-online`, `agent-offline`, `status`, `log`.

## SQL migracja
Zamiast heartbeatów warto dodać znaczniki websocketowe:
```sql
ALTER TABLE agent_status
    ADD COLUMN last_socket_at DATETIME NULL AFTER last_heartbeat_at,
    ADD COLUMN socket_state VARCHAR(16) NULL AFTER last_status;
UPDATE agent_status SET last_socket_at = last_heartbeat_at WHERE last_socket_at IS NULL;
```
Wyłączenie starego timera heartbeatów po stronie bazy:
```sql
UPDATE settings SET value = 'websocket' WHERE `key` = 'agent_status_channel';
```
