<?php

declare(strict_types=1);

/**
 * migrate_client_agent.php — CLI migration for the client agent's schema
 * (client/backend/bootstrap.php).
 *
 * Creates client_scripts, one row per installed agent with its lists and sync
 * state, and adds the pro_users.agent_signing_* columns that hold each
 * account's signing key pair (the private key encrypted with the key that
 * CLIENT_BACKEND_KEK_PATH points at). Both were first created by hand in
 * production; the definitions here match that schema.
 *
 * As elsewhere in this schema there is no foreign key to pro_users.
 *
 * Idempotent: every part is checked on its own, so a second run prints only
 * [skip] lines. Existing rows and keys are never changed.
 *
 * Usage: php migrate_client_agent.php
 * Then:  php check_signing_keys.php
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('CLI only');
}

define('TEMPMAIL_APP', true);
require_once __DIR__ . '/config.php';

try {
    if (tableHasColumn('client_scripts', 'script_id')) {
        echo "[skip] client_scripts: table already exists\n";
    } else {
        $pdo->exec("CREATE TABLE client_scripts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            script_id VARCHAR(32) NOT NULL,
            owner_pro_user_id BIGINT UNSIGNED NULL DEFAULT NULL,
            label VARCHAR(255) NOT NULL DEFAULT 'New script',
            target_host VARCHAR(255) NULL DEFAULT NULL,
            target_path VARCHAR(255) NOT NULL DEFAULT '/client/agent/agent.php',
            greylist_days INT NOT NULL DEFAULT 30,
            whitelist_json LONGTEXT NOT NULL,
            blacklist_json LONGTEXT NOT NULL,
            spam_filters_json LONGTEXT NULL DEFAULT NULL,
            pending_sync_at DATETIME NULL DEFAULT NULL,
            last_webhook_sent_at DATETIME NULL DEFAULT NULL,
            sync_status VARCHAR(32) NOT NULL DEFAULT 'idle',
            sync_message VARCHAR(255) NULL DEFAULT NULL,
            last_webhook_result_json LONGTEXT NULL DEFAULT NULL,
            dry_run TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY ux_client_scripts_script_id (script_id),
            KEY idx_client_scripts_owner_pro_user_id (owner_pro_user_id),
            KEY idx_client_scripts_pending_sync_at (pending_sync_at),
            KEY idx_client_scripts_sync_status (sync_status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        echo "[done] client_scripts: table created\n";
    }

    // Fixed names and definitions, never taken from input.
    $signingColumns = [
        'agent_signing_public_key' => 'ALTER TABLE pro_users ADD COLUMN agent_signing_public_key TEXT NULL DEFAULT NULL',
        'agent_signing_private_key_enc' => 'ALTER TABLE pro_users ADD COLUMN agent_signing_private_key_enc LONGTEXT NULL DEFAULT NULL',
        'agent_signing_key_version' => 'ALTER TABLE pro_users ADD COLUMN agent_signing_key_version INT NOT NULL DEFAULT 1',
        'agent_signing_updated_at' => 'ALTER TABLE pro_users ADD COLUMN agent_signing_updated_at DATETIME NULL DEFAULT NULL',
    ];
    foreach ($signingColumns as $column => $sql) {
        if (tableHasColumn('pro_users', $column)) {
            echo "[skip] pro_users.$column: already exists\n";
            continue;
        }
        $pdo->exec($sql);
        echo "[done] pro_users.$column: column added\n";
    }
} catch (Exception $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    exit(1);
}

exit(0);
