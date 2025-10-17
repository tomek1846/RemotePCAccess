-- Nowa struktura tabeli uprawnień agentów.
-- Przed uruchomieniem poleceń usuń (DROP TABLE) poprzednie tabele, jeśli istnieją:
--   DROP TABLE IF EXISTS agent_permissions;
--   DROP TABLE IF EXISTS agent_permission_profiles;
-- Następnie utwórz jedną tabelę przechowującą komplet uprawnień w formacie JSON.

CREATE TABLE agent_permission_records (
    agent_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    permissions_json LONGTEXT NOT NULL,
    changed_by_ip VARCHAR(45) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_permission_records_agent FOREIGN KEY (agent_id)
        REFERENCES agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
