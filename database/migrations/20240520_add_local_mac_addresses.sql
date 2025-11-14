ALTER TABLE agent_hardware
    ADD COLUMN local_mac_addresses_json LONGTEXT NULL AFTER local_users_json;
