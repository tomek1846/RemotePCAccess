# WebSocket transport (TLS)

Nowa komunikacja agent ⇄ serwer ⇄ panel działa wyłącznie przez WebSocket (TLS). Serwer jest uruchamiany przez `node websocket-server.js` w katalogu `WWW/API/Websocket` i korzysta z certyfikatów podanych zmiennymi środowiskowymi `WS_CERT_PATH` i `WS_KEY_PATH`.

## Uruchomienie serwera

```bash
cd WWW/API/Websocket
npm install
WS_CERT_PATH=/etc/ssl/certs/server.crt \
WS_KEY_PATH=/etc/ssl/private/server.key \
WS_PORT=8443 \
node websocket-server.js
```

Dane bazy można nadpisać zmiennymi `DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME`. Połączenie jest szyfrowane TLS (wymagane ścieżki certyfikatu i klucza). W razie potrzeby dodaj `WS_CA_PATH` dla certyfikatów pośrednich.

## Format komunikatów

Każda ramka to JSON:

```json
{
  "type": "hello|register|data|modules|log|action|panel_hello",
  "application_id": "...",
  "token": "...",
  "payload": { "dowolne": "dane" },
  "correlation_id": "uuid"
}
```

* **register** – agent rejestruje się, w odpowiedzi otrzymuje `register_ack` z `application_id` i `token`.
* **hello** – heartbeat + stan użytkownika, ekranów, CPU/GPU, RAM, IP, wersja agenta, MAC, OS, ISP, strefa czasowa.
* **data** – refresh danych (snapshoty, synchronizacja dashboardu).
* **modules** – akcje z modułów (internet, explorer, powershell, restart/wyłączenie, blokady itd.).
* **log** – logi/wyjątki.
* **panel_hello** – przeglądarka inicjuje podsłuch aktualizacji.
* **action** – panel wysyła polecenie do agenta, serwer przekazuje dalej i odsyła `action_ack`.

## Zmiany w bazie danych

Wykonaj migracje (MariaDB/MySQL 10+):

```sql
CREATE TABLE IF NOT EXISTS ws_sessions (
  application_id VARCHAR(190) PRIMARY KEY,
  token VARCHAR(190) NOT NULL,
  last_hello DATETIME NOT NULL,
  last_ip VARCHAR(100) NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'online',
  last_payload JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ws_logs (
  id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
  application_id VARCHAR(190) NOT NULL,
  token VARCHAR(190) NOT NULL,
  level VARCHAR(32) NOT NULL,
  message TEXT NOT NULL,
  context JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (application_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ws_module_events (
  id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
  application_id VARCHAR(190) NOT NULL,
  token VARCHAR(190) NOT NULL,
  module VARCHAR(100) NOT NULL,
  action VARCHAR(100) NOT NULL,
  meta JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (application_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ws_data_snapshots (
  application_id VARCHAR(190) PRIMARY KEY,
  token VARCHAR(190) NOT NULL,
  payload JSON NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

## Monitorowanie połączenia

* Panel (np. `computer.php`) otwiera kanał `wss://<host>:<port>/ws` i otrzymuje komunikaty `agent_status` z ostatnim heartbeatem.
* Agent przy braku połączenia przełącza się na retry i loguje błąd – brak progów offline i zbędnych heartbeatów HTTP.
* Każdy komunikat ma `correlation_id`, które serwer odsyła w `*_ack` umożliwiając śledzenie opóźnień na setkach komputerów jednocześnie.
