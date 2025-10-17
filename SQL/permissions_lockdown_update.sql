-- Migracja uprawnień panelu administracyjnego.
-- Dodaje kolumnę global_lockdown do tabeli agent_permissions oraz usuwa legacyjne flagi.

-- 1. Dodaj kolumnę przechowującą stan całkowitej blokady (jeśli jeszcze nie istnieje).
--    W przypadku instalacji, które już mają taką kolumnę, pomiń lub zmodyfikuj to polecenie.
ALTER TABLE agent_permissions
    ADD COLUMN global_lockdown TINYINT(1) NOT NULL DEFAULT 0 AFTER can_manage;

-- 2. Przenieś poprzednie blokady z tabeli agent_permission_profiles (jeśli były zapisywane w JSON).
UPDATE agent_permissions AS perm
JOIN agent_permission_profiles AS prof ON prof.agent_id = perm.agent_id
SET perm.global_lockdown = CASE
        WHEN JSON_UNQUOTE(JSON_EXTRACT(prof.flags_json, '$.global_lockdown')) IN ('1', 'true', 'TRUE') THEN 1
        ELSE perm.global_lockdown
    END;

-- 3. Wyrównaj flagi zarządzania z nowym modelem widoczności.
UPDATE agent_permissions
SET can_manage = 0,
    can_rename = 0
WHERE is_visible = 0;

-- 4. Usuń nieużywane już kolumny z tabeli agent_permissions (dostosuj listę do swojej bazy).
ALTER TABLE agent_permissions
    DROP COLUMN view_metadata,
    DROP COLUMN view_activity,
    DROP COLUMN view_logs,
    DROP COLUMN manage_power,
    DROP COLUMN manage_terminal,
    DROP COLUMN queue_commands,
    DROP COLUMN file_manager_access,
    DROP COLUMN file_upload,
    DROP COLUMN file_download,
    DROP COLUMN file_delete,
    DROP COLUMN file_rename,
    DROP COLUMN file_edit;

-- 5. (Opcjonalnie) wyczyść tabelę profili uprawnień, jeśli nie przechowuje innych danych.
-- DELETE FROM agent_permission_profiles;
