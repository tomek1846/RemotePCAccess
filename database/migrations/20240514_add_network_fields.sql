ALTER TABLE agent_hardware
    ADD COLUMN local_ip VARCHAR(45) NULL AFTER monitors,
    ADD COLUMN local_ips_json LONGTEXT NULL AFTER local_ip,
    ADD COLUMN public_ip VARCHAR(45) NULL AFTER local_ips_json,
    ADD COLUMN current_user VARCHAR(191) NULL AFTER public_ip,
    ADD COLUMN local_users_json LONGTEXT NULL AFTER current_user;
