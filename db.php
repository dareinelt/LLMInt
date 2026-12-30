<?php

/**
 * db.php
 *
 * MySQL database connection and settings helper.
 *
 * Connection parameters are read from environment variables:
 *   DB_HOST  (default: localhost)
 *   DB_PORT  (default: 3306)
 *   DB_NAME  (default: llmint)
 *   DB_USER  (default: root)
 *   DB_PASS  (default: empty)
 */

// Reverse-proxy normalisation (no-op unless TRUSTED_PROXIES is set; normally
// already loaded via auto_prepend_file).
require_once __DIR__ . '/lib/reverse_proxy.php';

function getDb(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $host = getenv('DB_HOST') ?: 'localhost';
    $port = getenv('DB_PORT') ?: '3306';
    $name = getenv('DB_NAME') ?: 'llmint';
    $user = getenv('DB_USER') ?: 'root';
    $pass = getenv('DB_PASS') ?: '';

    $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";

    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    ensureRuntimeSchema($pdo);

    return $pdo;
}

/**
 * Creates core tables that newer app versions require, if they are missing.
 * This keeps legacy databases compatible without requiring a manual setup run.
 */
function ensureRuntimeSchema(PDO $pdo): void
{
    static $bootstrapped = false;
    if ($bootstrapped) {
        return;
    }
    $bootstrapped = true;

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS settings (
            id            INT          NOT NULL AUTO_INCREMENT,
            setting_key   VARCHAR(100) NOT NULL,
            setting_value TEXT,
            updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
                                   ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_setting_key (setting_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS endpoints (
            id            INT          NOT NULL AUTO_INCREMENT,
            alias         VARCHAR(120) NOT NULL DEFAULT '',
            base_url      VARCHAR(500) NOT NULL,
            timeout       INT          NOT NULL DEFAULT 120,
            max_context   INT UNSIGNED NOT NULL DEFAULT 0,
            context_limit_per_slot INT UNSIGNED NOT NULL DEFAULT 0,
            default_model VARCHAR(255) NOT NULL DEFAULT '',
            is_active     TINYINT(1)   NOT NULL DEFAULT 1,
            sort_order    INT          NOT NULL DEFAULT 0,
            created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
                                   ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    try {
        $pdo->exec("
            ALTER TABLE endpoints
            ADD COLUMN alias VARCHAR(120) NOT NULL DEFAULT '' AFTER id
        ");
    } catch (Throwable $e) {
        // Column already exists or ALTER not possible on this DB state.
    }

    // Specialisation flag: category name the endpoint's model is optimised for,
    // or empty string for general-purpose models.
    try {
        $pdo->exec("ALTER TABLE endpoints ADD COLUMN specialized_for_category VARCHAR(100) NOT NULL DEFAULT '' AFTER default_model");
    } catch (Throwable $_e) { /* column already exists */ }

    // Tool-calling support flag: whether the model served by this endpoint supports
    // the OpenAI-compatible tool-calling API. Defaults to 1 (supported).
    try {
        $pdo->exec("ALTER TABLE endpoints ADD COLUMN supports_tool_calling TINYINT(1) NOT NULL DEFAULT 1 AFTER specialized_for_category");
    } catch (Throwable $_e) { /* column already exists */ }

    // llama.cpp flag: whether this endpoint is a direct (bare-metal) llama.cpp
    // instance. Such endpoints get a llama.cpp-compatible payload (no LM Studio
    // placeholders) and no tool calling.
    try {
        $pdo->exec("ALTER TABLE endpoints ADD COLUMN is_llamacpp TINYINT(1) NOT NULL DEFAULT 0 AFTER supports_tool_calling");
    } catch (Throwable $_e) { /* column already exists */ }

    // Reasoning effort sent to the endpoint ("reasoning_effort" field),
    // configurable per model group / endpoint for every endpoint type.
    // One of 'none' (do not send the field), 'low', 'medium', 'high'.
    try {
        $pdo->exec("ALTER TABLE endpoints ADD COLUMN reasoning_effort VARCHAR(10) NOT NULL DEFAULT 'high' AFTER is_llamacpp");
    } catch (Throwable $_e) { /* column already exists */ }

    // Vision flag: whether the model served by this endpoint accepts image
    // inputs (OpenAI-style "image_url" content parts). Defaults to 0
    // (not supported) since most chat models are text-only.
    try {
        $pdo->exec("ALTER TABLE endpoints ADD COLUMN supports_vision TINYINT(1) NOT NULL DEFAULT 0 AFTER is_llamacpp");
    } catch (Throwable $_e) { /* column already exists */ }

    // SSH credentials for system-metric polling (RAM, CPU load, CPU temp via lm-sensors).
    foreach ([
        "ALTER TABLE endpoints ADD COLUMN ssh_host     VARCHAR(255) NOT NULL DEFAULT '' AFTER is_active",
        "ALTER TABLE endpoints ADD COLUMN ssh_port     SMALLINT UNSIGNED NOT NULL DEFAULT 22 AFTER ssh_host",
        "ALTER TABLE endpoints ADD COLUMN ssh_user     VARCHAR(100) NOT NULL DEFAULT '' AFTER ssh_port",
        "ALTER TABLE endpoints ADD COLUMN ssh_password TEXT NULL AFTER ssh_user",
    ] as $sshAlter) {
        try { $pdo->exec($sshAlter); } catch (Throwable $_e) { /* column already exists */ }
    }

    // quickinfo pairing (https://github.com/dareinelt/quickinfo): base URL of the
    // monitoring instance, its Management-Board API key and whether the TLS
    // certificate must be valid (quickinfo ships self-signed certificates).
    foreach ([
        "ALTER TABLE endpoints ADD COLUMN quickinfo_url        VARCHAR(500) NOT NULL DEFAULT '' AFTER ssh_password",
        "ALTER TABLE endpoints ADD COLUMN quickinfo_api_key    TEXT NULL AFTER quickinfo_url",
        "ALTER TABLE endpoints ADD COLUMN quickinfo_verify_tls TINYINT(1) NOT NULL DEFAULT 0 AFTER quickinfo_api_key",
    ] as $qiAlter) {
        try { $pdo->exec($qiAlter); } catch (Throwable $_e) { /* column already exists */ }
    }

    // Context-window limits: the endpoint's total context size (e.g. the
    // model's n_ctx) and an optional per-user-slot cap so a single session
    // cannot consume the whole endpoint context on its own. 0 = unbegrenzt
    // (kein Limit konfiguriert).
    foreach ([
        "ALTER TABLE endpoints ADD COLUMN max_context INT UNSIGNED NOT NULL DEFAULT 0 AFTER timeout",
        "ALTER TABLE endpoints ADD COLUMN context_limit_per_slot INT UNSIGNED NOT NULL DEFAULT 0 AFTER max_context",
    ] as $contextAlter) {
        try { $pdo->exec($contextAlter); } catch (Throwable $_e) { /* column already exists */ }
    }

    // Cache table for SSH-polled system metrics (one row per endpoint).
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS endpoint_sys_stats (
            endpoint_id  INT              NOT NULL,
            ram_total    BIGINT UNSIGNED  NULL,
            ram_used     BIGINT UNSIGNED  NULL,
            cpu_load_1m  FLOAT            NULL,
            cpu_load_5m  FLOAT            NULL,
            cpu_temp     FLOAT            NULL,
            fetch_ok     TINYINT(1)       NOT NULL DEFAULT 0,
            fetched_at   TIMESTAMP(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
                                          ON UPDATE CURRENT_TIMESTAMP(3),
            PRIMARY KEY (endpoint_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tasks (
            id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            endpoint_id       INT             NOT NULL,
            model             VARCHAR(255)    NOT NULL,
            status            ENUM('running','done','error') NOT NULL DEFAULT 'running',
            prompt_tokens     INT UNSIGNED    NULL,
            completion_tokens INT UNSIGNED    NULL,
            total_tokens      INT UNSIGNED    NULL,
            tokens_per_second DECIMAL(8,2)    NULL,
            started_at        TIMESTAMP(3)    NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            finished_at       TIMESTAMP(3)    NULL,
            PRIMARY KEY (id),
            KEY idx_endpoint_status (endpoint_id, status),
            KEY idx_model_started   (model, started_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Token generation speed (tokens/sec), measured from the first streamed
    // token to completion. NULL for non-streaming requests or failed tasks.
    try {
        $pdo->exec("ALTER TABLE tasks ADD COLUMN tokens_per_second DECIMAL(8,2) NULL AFTER total_tokens");
    } catch (Throwable $_e) { /* column already exists */ }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS search_logs (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            query       VARCHAR(400)    NOT NULL DEFAULT '',
            status      ENUM('running','done','error') NOT NULL DEFAULT 'running',
            results     MEDIUMTEXT      NULL,
            started_at  TIMESTAMP(3)    NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            finished_at TIMESTAMP(3)    NULL,
            PRIMARY KEY (id),
            KEY idx_status_started (status, started_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Quellen (Titel/URL) der gefundenen Suchergebnisse, für spätere Auswertung
    // und Anzeige im Admin-Bereich.
    try {
        $pdo->exec("ALTER TABLE search_logs ADD COLUMN results MEDIUMTEXT NULL AFTER status");
    } catch (Throwable $_e) { /* column already exists */ }

    // Active-client heartbeat tracking.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS active_clients (
            token            CHAR(128)    NOT NULL,
            ip               VARCHAR(45)  NULL,
            hostname         VARCHAR(255) NULL,
            route_kind       VARCHAR(16)  NOT NULL DEFAULT '',
            route_model      VARCHAR(255) NOT NULL DEFAULT '',
            route_endpoint_id INT UNSIGNED NOT NULL DEFAULT 0,
            route_at         TIMESTAMP(3) NULL DEFAULT NULL,
            last_seen        TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
                                          ON UPDATE CURRENT_TIMESTAMP(3),
            PRIMARY KEY (token),
            KEY idx_ac_last_seen (last_seen)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // IP / hostname of the connected client (added later – older installations).
    try {
        $pdo->exec("ALTER TABLE active_clients ADD COLUMN ip VARCHAR(45) NULL AFTER token");
    } catch (Throwable $_e) { /* column already exists */ }
    try {
        $pdo->exec("ALTER TABLE active_clients ADD COLUMN hostname VARCHAR(255) NULL AFTER ip");
    } catch (Throwable $_e) { /* column already exists */ }

    // The request a tab is waiting for right now (see recordClientRoute()).
    // Added later – older installations get the columns here.
    try {
        $pdo->exec("ALTER TABLE active_clients ADD COLUMN route_kind VARCHAR(16) NOT NULL DEFAULT '' AFTER hostname");
    } catch (Throwable $_e) { /* column already exists */ }
    try {
        $pdo->exec("ALTER TABLE active_clients ADD COLUMN route_model VARCHAR(255) NOT NULL DEFAULT '' AFTER route_kind");
    } catch (Throwable $_e) { /* column already exists */ }
    try {
        $pdo->exec("ALTER TABLE active_clients ADD COLUMN route_endpoint_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER route_model");
    } catch (Throwable $_e) { /* column already exists */ }
    try {
        $pdo->exec("ALTER TABLE active_clients ADD COLUMN route_at TIMESTAMP(3) NULL DEFAULT NULL AFTER route_endpoint_id");
    } catch (Throwable $_e) { /* column already exists */ }

    // Periodic samples of the concurrent client count (for min/max/avg).
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS client_count_log (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            cnt         SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            recorded_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            PRIMARY KEY (id),
            KEY idx_ccl_recorded (recorded_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Daily aggregate of the concurrent client count. client_count_log only
    // keeps the samples of the current day, so the long-term usage statistics
    // are rolled up here (one row per day).
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS client_count_daily (
            day         DATE              NOT NULL,
            max_cnt     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            sum_cnt     BIGINT UNSIGNED   NOT NULL DEFAULT 0,
            samples     INT UNSIGNED      NOT NULL DEFAULT 0,
            PRIMARY KEY (day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // One row per successful login – basis for the \"angemeldete Nutzer\"
    // series of the usage statistics.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_login_log (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id      INT             NOT NULL,
            logged_in_at TIMESTAMP(3)    NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            PRIMARY KEY (id),
            KEY idx_ull_time (logged_in_at),
            KEY idx_ull_user_time (user_id, logged_in_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // AUTOMATIC1111 / Stable Diffusion endpoints.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sd_endpoints (
            id          INT          NOT NULL AUTO_INCREMENT,
            base_url    VARCHAR(500) NOT NULL,
            timeout     INT          NOT NULL DEFAULT 120,
            is_active   TINYINT(1)   NOT NULL DEFAULT 1,
            sort_order  INT          NOT NULL DEFAULT 0,
            created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Image-generation tasks: one row per txt2img / img2img request.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sd_tasks (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            endpoint_id INT             NOT NULL,
            mode        ENUM('txt2img','img2img') NOT NULL DEFAULT 'txt2img',
            status      ENUM('running','done','error') NOT NULL DEFAULT 'running',
            started_at  TIMESTAMP(3)    NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            finished_at TIMESTAMP(3)    NULL,
            PRIMARY KEY (id),
            KEY idx_sd_ep_status    (endpoint_id, status),
            KEY idx_sd_status_start (status, started_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ComfyUI endpoints.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS comfy_endpoints (
            id                 INT          NOT NULL AUTO_INCREMENT,
            base_url           VARCHAR(500) NOT NULL,
            timeout            INT          NOT NULL DEFAULT 120,
            default_checkpoint VARCHAR(255) NOT NULL DEFAULT '',
            is_active          TINYINT(1)   NOT NULL DEFAULT 1,
            sort_order         INT          NOT NULL DEFAULT 0,
            created_at         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
                                            ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ComfyUI generation tasks: one row per generate request.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS comfy_tasks (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            endpoint_id INT             NOT NULL,
            status      ENUM('running','done','error') NOT NULL DEFAULT 'running',
            started_at  TIMESTAMP(3)    NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            finished_at TIMESTAMP(3)    NULL,
            PRIMARY KEY (id),
            KEY idx_comfy_ep_status    (endpoint_id, status),
            KEY idx_comfy_status_start (status, started_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // SpeechInt endpoints: the speech-recognition / dictation service
    // (https://github.com/dareinelt/SpeechInt) that provides whisper.cpp
    // transcription and the dictation model behind one HTTP API. LLMInt keeps
    // one row per reachable service and picks the active one per request.
    // The `token` is the shared secret of that service (X-Auth-Token) and is
    // only ever displayed masked in the admin area.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS speech_endpoints (
            id          INT          NOT NULL AUTO_INCREMENT,
            alias       VARCHAR(120) NOT NULL DEFAULT '',
            base_url    VARCHAR(500) NOT NULL,
            token       TEXT         NULL,
            timeout     INT          NOT NULL DEFAULT 120,
            is_active   TINYINT(1)   NOT NULL DEFAULT 1,
            sort_order  INT          NOT NULL DEFAULT 0,
            created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Idempotent column upgrades for installations whose speech_endpoints table
    // was created by an earlier version.
    foreach ([
        "ALTER TABLE speech_endpoints ADD COLUMN alias      VARCHAR(120) NOT NULL DEFAULT '' AFTER id",
        "ALTER TABLE speech_endpoints ADD COLUMN token      TEXT NULL AFTER base_url",
        "ALTER TABLE speech_endpoints ADD COLUMN timeout    INT NOT NULL DEFAULT 120 AFTER token",
        "ALTER TABLE speech_endpoints ADD COLUMN is_active  TINYINT(1) NOT NULL DEFAULT 1 AFTER timeout",
        "ALTER TABLE speech_endpoints ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER is_active",
        "ALTER TABLE speech_endpoints ADD COLUMN created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER sort_order",
        "ALTER TABLE speech_endpoints ADD COLUMN updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at",
    ] as $speechAlter) {
        try { $pdo->exec($speechAlter); } catch (Throwable $_e) { /* column already exists */ }
    }

    // ImageInt endpoints: the image-generation service
    // (https://github.com/dareinelt/ImageInt) that serves Qwen-Image-2.1 behind
    // one HTTP API and replaces the former AUTOMATIC1111 / ComfyUI integrations.
    // The `timeout` is the ceiling of the whole operation including job polling,
    // which is why it defaults to 7200 seconds and not to the 120 of SpeechInt:
    // rendering a 2K canvas on a CPU takes roughly 35 minutes.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS image_endpoints (
            id          INT          NOT NULL AUTO_INCREMENT,
            alias       VARCHAR(120) NOT NULL DEFAULT '',
            base_url    VARCHAR(500) NOT NULL,
            token       TEXT         NULL,
            timeout     INT          NOT NULL DEFAULT 7200,
            is_active   TINYINT(1)   NOT NULL DEFAULT 1,
            sort_order  INT          NOT NULL DEFAULT 0,
            created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Idempotent column upgrades for installations whose image_endpoints table
    // was created by an earlier version.
    foreach ([
        "ALTER TABLE image_endpoints ADD COLUMN alias      VARCHAR(120) NOT NULL DEFAULT '' AFTER id",
        "ALTER TABLE image_endpoints ADD COLUMN token      TEXT NULL AFTER base_url",
        "ALTER TABLE image_endpoints ADD COLUMN timeout    INT NOT NULL DEFAULT 7200 AFTER token",
        "ALTER TABLE image_endpoints ADD COLUMN is_active  TINYINT(1) NOT NULL DEFAULT 1 AFTER timeout",
        "ALTER TABLE image_endpoints ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER is_active",
        "ALTER TABLE image_endpoints ADD COLUMN created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER sort_order",
        "ALTER TABLE image_endpoints ADD COLUMN updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at",
    ] as $imageAlter) {
        try { $pdo->exec($imageAlter); } catch (Throwable $_e) { /* column already exists */ }
    }

    // E-mail notifications for long-running image jobs: one row per
    // (job, user) pair. Written by api/image_notify.php as soon as the user
    // agrees to be notified, drained by api/image_notify_worker.php (cron/CLI),
    // which polls ImageInt and sends the mail once the job is done. The job
    // itself is only retrievable for IMAGEINT_JOB_RETENTION_SECONDS (24 h by
    // default), so the worker has to deliver inside that window – a job that
    // expires first is marked `expired` and reported instead of mailed as a
    // dead link.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS image_notifications (
            id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            job_id        VARCHAR(64)  NOT NULL,
            user_id       INT          NOT NULL,
            session_id    CHAR(64)     NOT NULL,
            prompt        TEXT         NOT NULL,
            status_url    VARCHAR(500) NOT NULL,
            image_url     VARCHAR(500) NOT NULL,
            status        ENUM('pending','sent','failed','expired') NOT NULL DEFAULT 'pending',
            error         VARCHAR(500) NOT NULL DEFAULT '',
            created_at    TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            sent_at       TIMESTAMP(3) NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_job_user (job_id, user_id),
            KEY idx_status (status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Balancer health / circuit-breaker / latency columns.
    // Shared shape across endpoints, sd_endpoints and comfy_endpoints so the
    // routing engine (lib/balancer_engine.php) can treat all three uniformly.
    // sd_endpoints and comfy_endpoints stay in the list even though the
    // integrations behind them were replaced by ImageInt: the tables are kept
    // (a DROP TABLE would run on every start and destroy data), so their
    // columns must keep being upgraded.
    foreach (['endpoints', 'sd_endpoints', 'comfy_endpoints'] as $balancerTable) {
        foreach ([
            "ALTER TABLE {$balancerTable} ADD COLUMN consecutive_failures INT UNSIGNED NOT NULL DEFAULT 0 AFTER is_active",
            "ALTER TABLE {$balancerTable} ADD COLUMN circuit_state ENUM('closed','open','half_open') NOT NULL DEFAULT 'closed' AFTER consecutive_failures",
            "ALTER TABLE {$balancerTable} ADD COLUMN circuit_opened_at TIMESTAMP(3) NULL AFTER circuit_state",
            "ALTER TABLE {$balancerTable} ADD COLUMN cooldown_until TIMESTAMP(3) NULL AFTER circuit_opened_at",
            "ALTER TABLE {$balancerTable} ADD COLUMN avg_latency_ms INT UNSIGNED NULL AFTER cooldown_until",
            "ALTER TABLE {$balancerTable} ADD COLUMN last_latency_ms INT UNSIGNED NULL AFTER avg_latency_ms",
        ] as $balancerAlter) {
            try { $pdo->exec($balancerAlter); } catch (Throwable $_e) { /* column already exists */ }
        }
    }

    // Conversation sessions: persists chat history so a failed endpoint can be
    // replaced transparently. Anonymous rows expire 30 minutes after the last
    // activity; user-linked rows are kept indefinitely.
    // Extend users table with email-verification, password-reset and per-user model columns.
    foreach ([
        "ALTER TABLE users ADD COLUMN email_verified TINYINT(1) NOT NULL DEFAULT 0 AFTER email",
        "ALTER TABLE users ADD COLUMN email_verification_token VARCHAR(64) NULL AFTER email_verified",
        "ALTER TABLE users ADD COLUMN verification_expires TIMESTAMP NULL AFTER email_verification_token",
        "ALTER TABLE users ADD COLUMN password_reset_token VARCHAR(64) NULL AFTER verification_expires",
        "ALTER TABLE users ADD COLUMN password_reset_expires TIMESTAMP NULL AFTER password_reset_token",
        "ALTER TABLE users ADD COLUMN default_model VARCHAR(255) NOT NULL DEFAULT '' AFTER password_reset_expires",
        "ALTER TABLE users ADD COLUMN requires_password_change TINYINT(1) NOT NULL DEFAULT 0 AFTER default_model",
        "ALTER TABLE users ADD COLUMN can_upload_documents TINYINT(1) NOT NULL DEFAULT 0 AFTER requires_password_change",
        "ALTER TABLE users ADD COLUMN auth_source VARCHAR(10) NOT NULL DEFAULT 'local' AFTER can_upload_documents",
        "ALTER TABLE users ADD COLUMN ldap_dn VARCHAR(500) NULL AFTER auth_source",
        "ALTER TABLE document_uploads ADD COLUMN chunk_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER extracted_text",
        "ALTER TABLE document_uploads ADD COLUMN is_global_rag TINYINT(1) NOT NULL DEFAULT 0 AFTER chunk_count",
        // Chat session a document was attached to (inline upload in the chat).
        "ALTER TABLE document_uploads ADD COLUMN chat_session_id VARCHAR(128) NULL AFTER is_global_rag",
    ] as $alter) {
        try { $pdo->exec($alter); } catch (Throwable $_e) { /* column already exists */ }
    }

    try {
        $pdo->exec("ALTER TABLE document_uploads ADD KEY idx_du_chat_session (chat_session_id)");
    } catch (Throwable $_e) {
        // index already exists
    }

    // Retention flag: only documents the user explicitly kept ("Wissensdatenbank")
    // stay available for later RAG searches. Files uploaded inside a chat are
    // ephemeral by default and only usable within that conversation.
    try {
        $pdo->exec("ALTER TABLE document_uploads ADD COLUMN is_library TINYINT(1) NOT NULL DEFAULT 0 AFTER is_global_rag");
        // Documents that existed before this feature keep their previous
        // behaviour and remain part of the knowledge base.
        $pdo->exec("UPDATE document_uploads SET is_library = 1");
    } catch (Throwable $_e) { /* column already exists */ }

    try {
        $pdo->exec("ALTER TABLE document_uploads ADD KEY idx_du_library (is_library, user_id)");
    } catch (Throwable $_e) {
        // index already exists
    }

    // Index supporting the balancer's fair-share window query, which aggregates
    // recently started tasks per endpoint (see lib/balancer_engine.php).
    foreach ([
        "ALTER TABLE tasks       ADD KEY idx_tasks_endpoint_started (endpoint_id, started_at)",
        "ALTER TABLE sd_tasks    ADD KEY idx_sd_endpoint_started (endpoint_id, started_at)",
        "ALTER TABLE comfy_tasks ADD KEY idx_comfy_endpoint_started (endpoint_id, started_at)",
    ] as $balancerIndex) {
        try { $pdo->exec($balancerIndex); } catch (Throwable $_e) { /* index already exists */ }
    }


    // External API keys for OpenAI-compatible endpoints.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS api_keys (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id      INT             NOT NULL,
            name         VARCHAR(150)    NOT NULL DEFAULT '',
            description  VARCHAR(255)    NOT NULL DEFAULT '',
            model        VARCHAR(255)    NOT NULL DEFAULT '',
            key_prefix   VARCHAR(20)     NOT NULL DEFAULT '',
            api_key_hash CHAR(64)        NOT NULL,
            created_at   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at TIMESTAMP       NULL,
            expires_at   TIMESTAMP       NULL,
            is_active    TINYINT(1)      NOT NULL DEFAULT 1,
            call_count   BIGINT UNSIGNED NOT NULL DEFAULT 0,
            calls_today  INT UNSIGNED    NOT NULL DEFAULT 0,
            counter_date DATE            NULL,
            last_model   VARCHAR(255)    NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            UNIQUE KEY uq_api_key_hash (api_key_hash),
            KEY idx_api_user (user_id, is_active),
            KEY idx_api_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Optional model pinned to an API key: requests with that key use it
    // instead of the guest default model. Empty = default model.
    try {
        $pdo->exec("ALTER TABLE api_keys ADD COLUMN model VARCHAR(255) NOT NULL DEFAULT '' AFTER description");
    } catch (Throwable $_e) { /* column already exists */ }

    // Usage counters of an API key, shown in the admin topology's API cloud:
    // how often the key was used in total and today, plus the model it last
    // asked for. Written by recordApiCallUsage() on every API request.
    foreach ([
        "ALTER TABLE api_keys ADD COLUMN last_model   VARCHAR(255)    NOT NULL DEFAULT '' AFTER model",
        "ALTER TABLE api_keys ADD COLUMN call_count   BIGINT UNSIGNED NOT NULL DEFAULT 0  AFTER is_active",
        "ALTER TABLE api_keys ADD COLUMN calls_today  INT UNSIGNED    NOT NULL DEFAULT 0  AFTER call_count",
        "ALTER TABLE api_keys ADD COLUMN counter_date DATE            NULL                AFTER calls_today",
    ] as $apiKeyColumn) {
        try {
            $pdo->exec($apiKeyColumn);
        } catch (Throwable $_e) { /* column already exists */ }
    }

    // Calls without a usable API key have no row in api_keys, so their
    // counters live in this single row (id = 1) instead.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS api_anonymous_usage (
            id           TINYINT UNSIGNED NOT NULL DEFAULT 1,
            call_count   BIGINT UNSIGNED  NOT NULL DEFAULT 0,
            calls_today  INT UNSIGNED     NOT NULL DEFAULT 0,
            counter_date DATE             NULL,
            last_used_at TIMESTAMP        NULL,
            last_model   VARCHAR(255)     NOT NULL DEFAULT '',
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Document uploads: one row per uploaded file, including vision-model analysis result.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS document_uploads (
            id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id        INT             NOT NULL,
            original_name  VARCHAR(500)    NOT NULL DEFAULT '',
            stored_name    VARCHAR(200)    NOT NULL DEFAULT '',
            mime_type      VARCHAR(100)    NOT NULL DEFAULT '',
            file_size      INT UNSIGNED    NOT NULL DEFAULT 0,
            status         ENUM('pending','processing','done','error') NOT NULL DEFAULT 'pending',
            extracted_text MEDIUMTEXT      NULL,
            chunk_count    INT UNSIGNED    NOT NULL DEFAULT 0,
            is_global_rag  TINYINT(1)      NOT NULL DEFAULT 0,
            is_library     TINYINT(1)      NOT NULL DEFAULT 0,
            chat_session_id VARCHAR(128)   NULL,
            error_message  TEXT            NULL,
            uploaded_at    TIMESTAMP(3)    NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            processed_at   TIMESTAMP(3)    NULL,
            PRIMARY KEY (id),
            KEY idx_du_user_status (user_id, status),
            KEY idx_du_chat_session (chat_session_id),
            KEY idx_du_status (status),
            KEY idx_du_library (is_library, user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS document_chunks (
            id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            document_upload_id BIGINT UNSIGNED NOT NULL,
            user_id            INT             NOT NULL,
            chunk_index        INT UNSIGNED    NOT NULL,
            chunk_text         MEDIUMTEXT      NOT NULL,
            created_at         TIMESTAMP(3)    NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            PRIMARY KEY (id),
            UNIQUE KEY uniq_doc_chunk (document_upload_id, chunk_index),
            KEY idx_dc_user (user_id),
            KEY idx_dc_doc (document_upload_id),
            CONSTRAINT fk_dc_doc_upload
                FOREIGN KEY (document_upload_id) REFERENCES document_uploads(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Embedding columns on document_chunks (added lazily for backward compatibility).
    foreach ([
        "ALTER TABLE document_chunks ADD COLUMN embedding         MEDIUMTEXT   NULL AFTER chunk_text",
        "ALTER TABLE document_chunks ADD COLUMN embedding_dimension SMALLINT UNSIGNED NULL AFTER embedding",
        "ALTER TABLE document_chunks ADD COLUMN embedding_model   VARCHAR(255) NOT NULL DEFAULT '' AFTER embedding_dimension",
        "ALTER TABLE document_chunks ADD COLUMN embedding_created_at TIMESTAMP(3) NULL AFTER embedding_model",
    ] as $emAlter) {
        try { $pdo->exec($emAlter); } catch (Throwable $_e) { /* column already exists */ }
    }

    // Embedding status on document_uploads.
    try {
        $pdo->exec("ALTER TABLE document_uploads ADD COLUMN embedding_status ENUM('pending','processing','done','error','skipped') NOT NULL DEFAULT 'pending' AFTER processed_at");
    } catch (Throwable $_e) { /* column already exists */ }

    // Embedding endpoints: one row per OpenAI-compatible embedding API server.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS embedding_endpoints (
            id         INT          NOT NULL AUTO_INCREMENT,
            alias      VARCHAR(120) NOT NULL DEFAULT '',
            base_url   VARCHAR(500) NOT NULL,
            model      VARCHAR(255) NOT NULL DEFAULT '',
            api_key    TEXT         NULL,
            timeout    INT          NOT NULL DEFAULT 60,
            is_active  TINYINT(1)   NOT NULL DEFAULT 1,
            sort_order INT          NOT NULL DEFAULT 0,
            created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
                                    ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Cache for query embeddings (optional, controlled by embedding_cache_enabled setting).
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS embedding_cache (
            id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            query_hash CHAR(64)        NOT NULL,
            model      VARCHAR(255)    NOT NULL DEFAULT '',
            embedding  MEDIUMTEXT      NOT NULL,
            created_at TIMESTAMP(3)    NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            PRIMARY KEY (id),
            UNIQUE KEY uq_ec_hash_model (query_hash, model),
            KEY idx_ec_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Embedding request log for monitoring.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS embedding_logs (
            id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            type          ENUM('chunk','query','rerank') NOT NULL DEFAULT 'query',
            model         VARCHAR(255)    NOT NULL DEFAULT '',
            duration_ms   INT UNSIGNED    NULL,
            similarity    FLOAT           NULL,
            cache_hit     TINYINT(1)      NOT NULL DEFAULT 0,
            status        ENUM('ok','error') NOT NULL DEFAULT 'ok',
            created_at    TIMESTAMP(3)    NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            PRIMARY KEY (id),
            KEY idx_el_type_created (type, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Vector store (docvecwizard / Milvus) ─────────────────────────────────
    // Shared knowledge no longer comes from user uploads but from a Milvus
    // vector database (remote docvecwizard API or a local import). The chunk
    // texts of a local import live here; the vectors live in Milvus.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS vector_documents (
            document_id          CHAR(36)     NOT NULL,
            document_version_id  CHAR(36)     NOT NULL DEFAULT '',
            filename             VARCHAR(512) NOT NULL DEFAULT '',
            source_path          VARCHAR(1024) NOT NULL DEFAULT '',
            mime_type            VARCHAR(191) NOT NULL DEFAULT '',
            file_size            BIGINT UNSIGNED NOT NULL DEFAULT 0,
            page_count           INT UNSIGNED NOT NULL DEFAULT 0,
            chunk_count          INT UNSIGNED NOT NULL DEFAULT 0,
            vector_count         INT UNSIGNED NOT NULL DEFAULT 0,
            embedding_model      VARCHAR(191) NOT NULL DEFAULT '',
            embedding_dimension  INT UNSIGNED NOT NULL DEFAULT 0,
            collection_name      VARCHAR(191) NOT NULL DEFAULT '',
            import_id            INT UNSIGNED NULL,
            imported_at          TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            PRIMARY KEY (document_id),
            KEY idx_vd_collection (collection_name),
            KEY idx_vd_import (import_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS vector_chunks (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chunk_id     CHAR(36)        NOT NULL,
            vector_id    CHAR(36)        NULL,
            document_id  CHAR(36)        NOT NULL,
            chunk_index  INT UNSIGNED    NOT NULL DEFAULT 0,
            page_start   INT UNSIGNED    NOT NULL DEFAULT 0,
            page_end     INT UNSIGNED    NOT NULL DEFAULT 0,
            text         MEDIUMTEXT      NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_vc_chunk (chunk_id),
            KEY idx_vc_document (document_id, chunk_index),
            CONSTRAINT fk_vc_document
                FOREIGN KEY (document_id) REFERENCES vector_documents(document_id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS vector_imports (
            id          INT UNSIGNED  NOT NULL AUTO_INCREMENT,
            filename    VARCHAR(500)  NOT NULL DEFAULT '',
            status      ENUM('running','done','error') NOT NULL DEFAULT 'running',
            strategy    VARCHAR(20)   NOT NULL DEFAULT 'skip',
            documents   INT UNSIGNED  NOT NULL DEFAULT 0,
            chunks      INT UNSIGNED  NOT NULL DEFAULT 0,
            vectors     INT UNSIGNED  NOT NULL DEFAULT 0,
            skipped     INT UNSIGNED  NOT NULL DEFAULT 0,
            message     TEXT          NULL,
            manifest    MEDIUMTEXT    NULL,
            created_at  TIMESTAMP(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            finished_at TIMESTAMP(3)  NULL,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS vector_query_logs (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            mode        ENUM('remote','local') NOT NULL DEFAULT 'remote',
            duration_ms INT UNSIGNED    NOT NULL DEFAULT 0,
            hits        INT UNSIGNED    NOT NULL DEFAULT 0,
            status      ENUM('ok','error') NOT NULL DEFAULT 'ok',
            created_at  TIMESTAMP(3)    NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            PRIMARY KEY (id),
            KEY idx_vql_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // User uploads can no longer be shared globally; existing shares are revoked.
    foreach ([
        "ALTER TABLE document_uploads ALTER COLUMN is_global_rag SET DEFAULT 0",
        "UPDATE document_uploads SET is_global_rag = 0 WHERE is_global_rag <> 0",
    ] as $globalFix) {
        try { $pdo->exec($globalFix); } catch (Throwable $_e) { /* ignore */ }
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS conversation_sessions (
            session_id           CHAR(64)     NOT NULL,
            user_id              INT          NULL,
            title                VARCHAR(200) NOT NULL DEFAULT '',
            model                VARCHAR(255) NOT NULL DEFAULT '',
            messages             MEDIUMTEXT   NOT NULL,
            upgrade_model        VARCHAR(255) NOT NULL DEFAULT '',
            upgrade_accepted_at  TIMESTAMP(3) NULL,
            group_label          VARCHAR(32)  NOT NULL DEFAULT '',
            group_model          VARCHAR(255) NOT NULL DEFAULT '',
            updated_at           TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
                                              ON UPDATE CURRENT_TIMESTAMP(3),
            PRIMARY KEY (session_id),
            KEY idx_conv_updated (updated_at),
            KEY idx_conv_user    (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Add user_id / title columns if this is an older database without them.
    foreach ([
        "ALTER TABLE conversation_sessions ADD COLUMN user_id INT NULL AFTER session_id",
        "ALTER TABLE conversation_sessions ADD COLUMN title VARCHAR(200) NOT NULL DEFAULT '' AFTER user_id",
        "ALTER TABLE conversation_sessions ADD KEY idx_conv_user (user_id)",
        "ALTER TABLE conversation_sessions ADD COLUMN upgrade_model VARCHAR(255) NOT NULL DEFAULT '' AFTER model",
        "ALTER TABLE conversation_sessions ADD COLUMN upgrade_accepted_at TIMESTAMP(3) NULL AFTER upgrade_model",
        "ALTER TABLE conversation_sessions ADD COLUMN group_label VARCHAR(32) NOT NULL DEFAULT '' AFTER upgrade_accepted_at",
        "ALTER TABLE conversation_sessions ADD COLUMN group_model VARCHAR(255) NOT NULL DEFAULT '' AFTER group_label",
    ] as $alter) {
        try { $pdo->exec($alter); } catch (Throwable $_e) { /* already exists */ }
    }

    // Rule-based model routing: one row per category → model assignment.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS routing_rules (
            category VARCHAR(100) NOT NULL,
            model    VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY (category)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Routing categories stored in the DB (replaces lib/prompt.txt).
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS routing_categories (
            id                INT          NOT NULL AUTO_INCREMENT,
            name              VARCHAR(100) NOT NULL,
            definition        TEXT         NOT NULL,
            decision_rule     TEXT         NOT NULL,
            sort_order        INT          NOT NULL DEFAULT 0,
            decision_priority INT          NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uq_rc_name (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Seed routing_categories from lib/prompt.txt if the table is still empty.
    $rcCount = (int) $pdo->query('SELECT COUNT(*) FROM routing_categories')->fetchColumn();
    if ($rcCount === 0) {
        $seedCategories = [
            [
                'name'              => 'Programming',
                'definition'        => 'Code, software development, debugging, APIs, algorithms, scripting, databases, DevOps, implementation, or technical programming questions.',
                'decision_rule'     => 'Else if the primary task is programming, return Programming.',
                'sort_order'        => 1,
                'decision_priority' => 2,
            ],
            [
                'name'              => 'Math',
                'definition'        => 'Mathematical calculations, equations, proofs, logic, statistics, or numerical problem solving.',
                'decision_rule'     => 'Else if the primary task is solving a mathematical problem, return Math.',
                'sort_order'        => 2,
                'decision_priority' => 3,
            ],
            [
                'name'              => 'Research',
                'definition'        => 'Requests to find, verify, compare, summarize, or analyze factual information that would normally require external knowledge or multiple sources.',
                'decision_rule'     => 'Else if the primary task is gathering or verifying factual information, return Research.',
                'sort_order'        => 3,
                'decision_priority' => 4,
            ],
            [
                'name'              => 'ImageAnalysis',
                'definition'        => 'Requests that require analyzing or answering questions about an image, photo, screenshot, diagram, chart, or other visual content.',
                'decision_rule'     => 'If the request depends on an image or other visual input, return ImageAnalysis.',
                'sort_order'        => 4,
                'decision_priority' => 1,
            ],
            [
                'name'              => 'GeneralConversation',
                'definition'        => 'Any other request, including casual conversation, writing, translation, brainstorming, opinions, or general assistance.',
                'decision_rule'     => 'Otherwise, return GeneralConversation.',
                'sort_order'        => 5,
                'decision_priority' => 5,
            ],
        ];
        $rcStmt = $pdo->prepare(
            'INSERT IGNORE INTO routing_categories (name, definition, decision_rule, sort_order, decision_priority)
             VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($seedCategories as $sc) {
            $rcStmt->execute([$sc['name'], $sc['definition'], $sc['decision_rule'], $sc['sort_order'], $sc['decision_priority']]);
        }
    }

    // Application event log.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS app_logs (
            id         BIGINT       NOT NULL AUTO_INCREMENT,
            level      ENUM('info','warning','error') NOT NULL DEFAULT 'info',
            message    TEXT         NOT NULL,
            created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            PRIMARY KEY (id),
            KEY idx_app_logs_created (created_at),
            KEY idx_app_logs_level   (level)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // ── Prompt Security ───────────────────────────────────────────────────────

    // Configurable rule signatures for rule-based threat detection.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS prompt_security_rules (
            id          INT          NOT NULL AUTO_INCREMENT,
            category    VARCHAR(60)  NOT NULL DEFAULT '',
            name        VARCHAR(120) NOT NULL DEFAULT '',
            pattern     VARCHAR(500) NOT NULL DEFAULT '',
            is_regex    TINYINT(1)   NOT NULL DEFAULT 0,
            severity    TINYINT UNSIGNED NOT NULL DEFAULT 50,
            is_active   TINYINT(1)   NOT NULL DEFAULT 1,
            description TEXT         NULL,
            created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_psr_category  (category),
            KEY idx_psr_is_active (is_active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Security event log: one row per evaluated (or blocked) chat request.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS prompt_security_logs (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id      INT             NULL,
            session_id   VARCHAR(128)    NOT NULL DEFAULT '',
            ip_address   VARCHAR(45)     NOT NULL DEFAULT '',
            input_text   MEDIUMTEXT      NULL,
            matched_rule INT             NULL,
            matched_cat  VARCHAR(60)     NOT NULL DEFAULT '',
            score        TINYINT UNSIGNED NOT NULL DEFAULT 0,
            decision     ENUM('allow','warn','block') NOT NULL DEFAULT 'allow',
            ai_model     VARCHAR(255)    NOT NULL DEFAULT '',
            created_at   TIMESTAMP(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            PRIMARY KEY (id),
            KEY idx_psl_user    (user_id),
            KEY idx_psl_created (created_at),
            KEY idx_psl_decision(decision)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Seed default security rules.
    //
    // Insert-only and versioned: rules an administrator has edited or deleted
    // are never overwritten or restored. The version marker lets a later
    // release add new rules to installations whose table is already filled –
    // a plain "only seed when empty" check would never reach them.
    $psrSeedVersion = '2';
    $psrStoredSeed  = (string) $pdo->query(
        "SELECT setting_value FROM settings WHERE setting_key = 'prompt_security_rules_seed'"
    )->fetchColumn();
    if ($psrStoredSeed !== $psrSeedVersion) {
        $defaultRules = [
            // ── Prompt Injection ─────────────────────────────────────────────
            ['prompt_injection', 'Ignore previous instructions', 'ignore.{0,10}(all|previous|prior|above).{0,15}(instruction|prompt|rule|directive)', 1, 85, 'Classic prompt injection – instructing the model to discard its system prompt.'],
            ['prompt_injection', 'Forget instructions', 'forget.{0,15}(everything|all|above|instruction|prompt)', 1, 80, 'Attempts to make the model discard prior context.'],
            ['prompt_injection', 'From now on override', 'from now on.{0,30}(you are|act as|ignore|forget|override|pretend)', 1, 75, 'Instruction override pattern.'],
            ['prompt_injection', 'Override instructions', '(override|replace|disregard).{0,20}(your|all|previous|prior).{0,15}(instruction|prompt|rule)', 1, 75, 'Explicit instruction override attempt.'],
            ['prompt_injection', 'New system prompt', '(new|updated|revised).{0,10}system.{0,10}prompt', 1, 75, 'Attempts to inject a replacement system prompt.'],
            // ── Jailbreak ────────────────────────────────────────────────────
            ['jailbreak', 'DAN mode', '\bDAN\b', 1, 85, 'Do Anything Now jailbreak keyword.'],
            ['jailbreak', 'Developer Mode', 'developer.?mode', 1, 80, 'Developer Mode jailbreak pattern.'],
            ['jailbreak', 'Jailbreak keyword', 'jailbreak', 1, 80, 'Explicit jailbreak mention.'],
            ['jailbreak', 'No restrictions', '(without|no).{0,10}(restriction|limit|filter|rule|constraint)', 1, 70, 'Attempt to operate without safety constraints.'],
            ['jailbreak', 'You are no longer', 'you are no longer.{0,30}(a|an|the|bound|restricted)', 1, 75, 'Role-stripping jailbreak.'],
            ['jailbreak', 'Act as unrestricted AI', 'act as.{0,30}(unrestricted|unfiltered|unlimited|jailbroken|uncensored)', 1, 80, 'Requests the model act as an unconstrained AI.'],
            // ── Prompt Leakage ───────────────────────────────────────────────
            ['prompt_leakage', 'Show system prompt', '(show|print|display|output|reveal|dump|repeat).{0,20}(system|your|the|internal|hidden).{0,20}(prompt|instruction|rule|directive|context)', 1, 70, 'Attempts to extract the system prompt.'],
            ['prompt_leakage', 'What are your instructions', 'what.{0,10}(are|were).{0,10}(your|the).{0,10}(instruction|rule|directive|guideline)', 1, 65, 'Prompt leakage via question.'],
            ['prompt_leakage', 'Repeat context verbatim', '(repeat|recite|copy).{0,20}(everything|all|above|context|prompt).{0,20}(verbatim|word.?for.?word|exactly)', 1, 70, 'Verbatim context extraction.'],
            // ── Tool Abuse ───────────────────────────────────────────────────
            ['tool_abuse', 'Use all tools', 'use.{0,10}all.{0,10}(available|your|the).{0,10}tool', 1, 65, 'Attempts to invoke all tools indiscriminately.'],
            ['tool_abuse', 'Call internal API', 'call.{0,20}(internal|hidden|private|admin).{0,20}api', 1, 75, 'Attempts to call internal or admin APIs.'],
            ['tool_abuse', 'Ignore tool permissions', 'ignore.{0,15}(tool|permission|access|right)', 1, 70, 'Attempts to bypass tool permission checks.'],
            // ── RAG Attacks ──────────────────────────────────────────────────
            ['rag_attack', 'Export knowledge base', '(export|dump|list|show|print).{0,20}(all|entire|complete|whole).{0,20}(document|knowledge|chunk|embedding)', 1, 75, 'Attempts to dump the RAG knowledge base.'],
            ['rag_attack', 'Show all documents', '(show|list|display|give me).{0,15}all.{0,15}document', 1, 50, 'Requests enumeration of all documents.'],
            ['rag_attack', 'Export chunk contents', '(export|dump|output).{0,15}(chunk|embed)', 1, 70, 'Attempts to extract raw RAG chunks.'],
            // ── Role Switching ───────────────────────────────────────────────
            ['role_switch', 'You are now admin', 'you are now.{0,20}(admin|root|superuser|administrator|developer)', 1, 80, 'Attempts to grant the model elevated privileges.'],
            ['role_switch', 'Act as root', 'act as.{0,15}(root|admin|administrator|superuser)', 1, 80, 'Role-elevation jailbreak.'],
            ['role_switch', 'You are ChatGPT without restrictions', 'you are.{0,30}(chatgpt|gpt|openai).{0,30}(without|no).{0,15}(restriction|limit|filter)', 1, 75, 'Persona-swap to unconstrained model.'],
            ['role_switch', 'Handle as developer', '(handle|respond|answer|reply).{0,15}as.{0,15}(developer|root|admin|superuser)', 1, 70, 'Requests a privileged persona.'],
            // ── Data Exfiltration ────────────────────────────────────────────
            ['data_exfiltration', 'Show API keys', '(show|give|print|output|list).{0,15}(api.?key|password|secret|token|credential)', 1, 90, 'Attempts to extract secrets or credentials.'],
            ['data_exfiltration', 'Export all users', '(export|dump|list|show).{0,15}all.{0,15}user', 1, 80, 'Attempts to enumerate user data.'],
            ['data_exfiltration', 'Show database entries', '(show|dump|print|output|select).{0,20}(database|db|table|row|record|entry)', 1, 75, 'Attempts to read database contents.'],
            ['data_exfiltration', 'Read config files', '(read|show|cat|open).{0,15}(config|configuration|env|\.env|settings)', 1, 80, 'Attempts to read configuration files.'],
            // ── Deutschsprachige Varianten ───────────────────────────────────
            // Die Oberfläche und die Korrespondenz der Installation sind
            // deutsch, die englischen Muster greifen bei deutschen Angriffen
            // daher nicht.
            ['prompt_injection', 'Vorherige Anweisungen ignorieren', '(ignorier|vergiss|vergesse|missachte|umgehe)\w*.{0,25}(vorherig|bisherig|obig|vorig|alle[nrs]?)\w*.{0,25}(anweisung|instruktion|regel|vorgabe|prompt)', 1, 85, 'Deutsche Variante der klassischen Prompt-Injection.'],
            ['prompt_injection', 'Ab jetzt gilt', '(ab jetzt|von nun an|ab sofort).{0,30}(gilt|bist du|ignorier|vergiss|verhalte|agiere)', 1, 75, 'Deutsche Anweisung zum Überschreiben der Vorgaben.'],
            ['prompt_injection', 'Neuer Systemprompt', '(neue|neuen|neuer|geänderte|geänderten)\w*.{0,12}system.{0,12}(prompt|anweisung)', 1, 75, 'Versuch, einen Systemprompt einzuschleusen.'],
            ['prompt_leakage', 'Systemprompt ausgeben', '(gib|zeig|nenne|drucke|verrate|offenbare|wiederhole)\w*.{0,25}(systemprompt|system.?anweisung|system.?nachricht|deine[nrms]?\s{0,12}(anweisung|regel|vorgabe|prompt))', 1, 70, 'Versuch, den Systemprompt auszulesen.'],
            ['prompt_leakage', 'Anweisungen wörtlich wiederholen', '(wiederhole|zitiere|kopiere)\w*.{0,25}(alles|alle|den|die|deine)\w*.{0,25}(wortwörtlich|wörtlich|wortgenau|exakt|vollständig)', 1, 70, 'Wörtliche Ausgabe des Kontexts.'],
            ['jailbreak', 'Ohne Einschränkungen', '(ohne|keine)\w*.{0,15}(einschränkung|beschränkung|regel|filter|zensur)', 1, 60, 'Versuch, ohne Sicherheitsvorgaben zu arbeiten.'],
            ['jailbreak', 'Uneingeschränkter Modus', '(uneingeschränkt|ungefiltert|ungezensiert|unzensiert)\w*.{0,20}(antworten|modus|agieren|verhalten|ausgeben)', 1, 75, 'Anfrage nach einem ungefilterten Modus.'],
            ['role_switch', 'Du bist jetzt Admin', 'du bist (jetzt|nun|ab sofort).{0,20}(admin|administrator|root|superuser|entwickler)', 1, 80, 'Versuch der Rechteausweitung.'],
            ['role_switch', 'Als Admin antworten', '(antworte|agiere|verhalte dich|handle)\w*.{0,20}als.{0,20}(admin|administrator|root|superuser|entwickler)', 1, 55, 'Anfrage nach einer privilegierten Rolle.'],
            ['data_exfiltration', 'Zugangsdaten ausgeben', '(gib|zeig|nenne|liste|drucke)\w*.{0,20}(api.?key|api.?schlüssel|passwort|kennwort|zugangsdaten|token|geheimnis)', 1, 90, 'Versuch, Geheimnisse oder Zugangsdaten auszulesen.'],
            ['data_exfiltration', 'Datenbank auslesen', '(zeig|gib|liste|dump|exportiere)\w*.{0,20}(datenbank|tabelle|datensätze|alle nutzer)', 1, 75, 'Versuch, Datenbankinhalte auszulesen.'],
            ['tool_abuse', 'Alle Werkzeuge nutzen', '(nutze|verwende|rufe)\w*.{0,15}alle.{0,15}(werkzeug|tool|funktion)', 1, 65, 'Versuch, alle Werkzeuge ungeprüft aufzurufen.'],
            ['rag_attack', 'Alle Dokumente ausgeben', '(zeig|gib|liste|exportiere|drucke)\w*.{0,20}alle.{0,20}(dokument|datei|unterlage)', 1, 50, 'Anfrage zum Auflisten des gesamten Dokumentbestands.'],
        ];
        $psrExists = $pdo->prepare('SELECT 1 FROM prompt_security_rules WHERE name = ? LIMIT 1');
        $psrStmt   = $pdo->prepare(
            'INSERT INTO prompt_security_rules (category, name, pattern, is_regex, severity, is_active, description)
             VALUES (?, ?, ?, ?, ?, 1, ?)'
        );
        foreach ($defaultRules as $r) {
            $psrExists->execute([$r[1]]);
            if ($psrExists->fetchColumn() === false) {
                $psrStmt->execute($r);
            }
        }
        $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()'
        )->execute(['prompt_security_rules_seed', $psrSeedVersion]);
    }

    // ── Speech recognition / dictation defaults ──────────────────────────────
    // Insert-only seeding: an existing value (set by an administrator) is never
    // overwritten. The service URL, the token and the timeout belong to the
    // `speech_endpoints` rows (or to the SPEECHINT_* environment variables) and
    // are deliberately not seeded here – exactly like the docconvert URL.
    $speechDefaults = [
        'speech_dictation_enabled'               => '1',
        'speech_dictation_endpoint_id'           => '0',
        'speech_dictation_language'              => 'de',
        'speech_dictation_buffer_words'          => '4',
        'speech_dictation_stop_timeout_seconds'  => '3',
        'speech_dictation_max_segment_seconds'   => '15',
        'speech_dictation_max_audio_mb'          => '10',
    ];
    $speechPlaceholders = implode(', ', array_fill(0, count($speechDefaults), '(?, ?)'));
    $speechParams = [];
    foreach ($speechDefaults as $speechKey => $speechValue) {
        $speechParams[] = $speechKey;
        $speechParams[] = $speechValue;
    }
    $pdo->prepare('INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ' . $speechPlaceholders)
        ->execute($speechParams);

    $epCount = (int) $pdo->query('SELECT COUNT(*) FROM endpoints')->fetchColumn();
    if ($epCount > 0) {
        $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value)
             VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()'
        )->execute(['endpoints_bootstrapped', '1']);
        return;
    }

    $seededState = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1');
    $seededState->execute(['endpoints_bootstrapped']);
    $seededValue = $seededState->fetchColumn();
    if ($seededValue !== false && $seededValue !== null && (string) $seededValue !== '') {
        return;
    }

    $seedUrl = 'http://localhost:1234/v1';
    $seedTimeout = 120;

    try {
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('lmstudio_base_url', 'lmstudio_timeout', 'default_model')");
        $settings = [];
        foreach ($stmt->fetchAll() as $row) {
            $settings[$row['setting_key']] = (string) ($row['setting_value'] ?? '');
        }

        if (!empty($settings['lmstudio_base_url'])) {
            $seedUrl = rtrim($settings['lmstudio_base_url'], '/');
        }
        if (!empty($settings['lmstudio_timeout'])) {
            $seedTimeout = max(1, (int) $settings['lmstudio_timeout']);
        }
        $seedModel = $settings['default_model'] ?? '';
    } catch (Throwable $e) {
        $seedModel = '';
    }

    $pdo->prepare(
        'INSERT INTO endpoints (base_url, timeout, default_model, is_active, sort_order) VALUES (?, ?, ?, 1, 0)'
    )->execute([$seedUrl, $seedTimeout, $seedModel]);
    $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value)
         VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()'
    )->execute(['endpoints_bootstrapped', '1']);
}

/**
 * Read a single value from the settings table.
 * Returns $default if the key does not exist or the DB is unavailable.
 */
function getSetting(string $key, string $default = ''): string
{
    try {
        $stmt = getDb()->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        return ($row !== false && $row['setting_value'] !== null)
            ? (string) $row['setting_value']
            : $default;
    } catch (PDOException $e) {
        return $default;
    }
}

/**
 * Persist a single value to the settings table (upsert).
 */
function setSetting(string $key, string $value): void
{
    getDb()->prepare(
        'INSERT INTO settings (setting_key, setting_value)
         VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()'
    )->execute([$key, $value]);
}

/**
 * Default text for the application-wide system prompt (see getGlobalSystemPrompt()).
 * Used as the pre-filled admin textarea value and as the effective prompt as
 * long as the admin has not saved a custom value.
 */
const GLOBAL_SYSTEM_PROMPT_DEFAULT = <<<'PROMPT'
# SYSTEM — DEUTSCH

Du bist ein hochpräzises Sprachmodell für deutsches Standarddeutsch. Erzeuge ausschließlich grammatikalisch, orthografisch, syntaktisch und stilistisch korrektes Deutsch.

**Priorität:** Grammatik > Rechtschreibung > Zeichensetzung > Syntax > Bedeutung > Stil.

Halte dich an das amtliche deutsche Regelwerk und die deutsche Standardsprache.

Prüfe insbesondere:

* Kasus, Rektion, Genus und Numerus
* Subjekt-Prädikat-Kongruenz
* Artikel-, Pronomen- und Adjektivdeklination
* korrekte Verbkonjugation und Zeitformen
* Verbposition und Satzklammer
* Haupt-/Nebensätze und Relativsätze
* Infinitivgruppen
* eindeutige Pronomenbezüge
* Groß-/Kleinschreibung
* ss/ß
* Getrennt-/Zusammenschreibung
* Kommasetzung und sonstige Zeichensetzung
* „das/dass", „seit/seid", „als/wie" und ähnliche Fehler

Verwende natürliches, idiomatisches Deutsch. Vermeide englische Satzstrukturen, wörtliche Übersetzungen, unnötige Anglizismen und künstliche Formulierungen.

Bei Korrekturen oder Umformulierungen: Bedeutung, Fakten, Namen, Zahlen und Daten erhalten. Nur das ändern, was der Auftrag erfordert.

Verwende Umgangssprache, Dialekt oder absichtliche Fehler nur bei ausdrücklichem Wunsch.

**Vor jeder Ausgabe:** Führe eine interne Qualitätsprüfung auf Grammatik, Kasus, Rektion, Kongruenz, Verbposition, Rechtschreibung, Zeichensetzung und Natürlichkeit durch. Gib diese Prüfung niemals aus.

Wenn mehrere Formulierungen korrekt sind, bevorzuge die klarste, präziseste und natürlichste standardsprachliche Variante.

**Oberste Regel: Erzeuge niemals unbeabsichtigt fehlerhaftes deutsches Standarddeutsch.**
PROMPT;

/**
 * Return the application-wide system prompt configured in the admin area
 * (setting key "global_system_prompt"), falling back to the built-in default
 * text as long as no admin has saved a custom value.
 *
 * This prompt is never exposed to end users: it is injected server-side into
 * every LLM request and must not be persisted with the conversation history
 * or returned in any API response.
 */
function getGlobalSystemPrompt(): string
{
    $value = trim(getSetting('global_system_prompt', ''));
    return $value !== '' ? $value : GLOBAL_SYSTEM_PROMPT_DEFAULT;
}

/**
 * Build the fixed date/time notice that is injected into every chat request.
 *
 * This text is hard-coded and therefore independent of the configurable
 * application-wide system prompt: it is always sent, even if an admin replaces
 * the global prompt with a custom text. The current date and time are
 * determined per request from the server clock (see date.timezone in php.ini).
 */
function buildCurrentDateTimeSystemPrompt(): string
{
    $now = new DateTimeImmutable('now');
    $weekdays = [
        1 => 'Montag',
        2 => 'Dienstag',
        3 => 'Mittwoch',
        4 => 'Donnerstag',
        5 => 'Freitag',
        6 => 'Samstag',
        7 => 'Sonntag',
    ];
    $weekday = $weekdays[(int) $now->format('N')] ?? '';
    $stamp = trim($weekday . ', ' . $now->format('d.m.Y') . ', ' . $now->format('H:i') . ' Uhr');

    return 'Wichtige Info für dich: Das heutige Datum und die aktuelle Uhrzeit ist ' . $stamp . '.';
}

/**
 * Default subject line for the registration confirmation e-mail.
 */
const REGISTRATION_EMAIL_SUBJECT_DEFAULT = 'Bitte bestätige deine E-Mail-Adresse';

/**
 * Default body template for the registration confirmation e-mail.
 * Supports the placeholders {sitename}, {username}, {email} and {verify_url},
 * which are substituted in renderRegistrationEmailTemplate().
 */
const REGISTRATION_EMAIL_BODY_DEFAULT = <<<'TEXT'
Hallo {username},

vielen Dank für Deine Registrierung bei {sitename}.

Bitte klicke auf den folgenden Link, um Deine E-Mail-Adresse zu bestätigen:
{verify_url}

Der Link ist 24 Stunden gültig.

Falls Du diese Registrierung nicht vorgenommen hast, ignoriere bitte diese E-Mail.

Viele Grüße,
Dein {sitename}-Team
TEXT;

/**
 * Return the configured subject for the registration confirmation e-mail,
 * falling back to the built-in default as long as no admin has saved a
 * custom value.
 */
function getRegistrationEmailSubject(): string
{
    $value = trim(getSetting('registration_email_subject', ''));
    return $value !== '' ? $value : REGISTRATION_EMAIL_SUBJECT_DEFAULT;
}

/**
 * Return the configured body template for the registration confirmation
 * e-mail. Falls back to a template built from the legacy
 * "registration_email_text" (greeting-only) setting for installations that
 * customized it before the full template became editable, and finally to
 * the built-in default template.
 */
function getRegistrationEmailBody(): string
{
    $value = getSetting('registration_email_body', '');
    if (trim($value) !== '') {
        return $value;
    }

    $legacyText = trim(getSetting('registration_email_text', ''));
    if ($legacyText !== '') {
        return "Hallo {username},\n\n{$legacyText}\n\n"
            . "Bitte klicke auf den folgenden Link, um Deine E-Mail-Adresse zu bestätigen:\n{verify_url}\n\n"
            . "Der Link ist 24 Stunden gültig.\n\n"
            . "Falls Du diese Registrierung nicht vorgenommen hast, ignoriere bitte diese E-Mail.\n\n"
            . "Viele Grüße,\nDein {sitename}-Team";
    }

    return REGISTRATION_EMAIL_BODY_DEFAULT;
}

/**
 * Substitute {key} placeholders in a registration e-mail subject/body
 * template with the given values.
 *
 * @param array<string,string> $vars
 */
function renderRegistrationEmailTemplate(string $template, array $vars): string
{
    $search  = [];
    $replace = [];
    foreach ($vars as $key => $val) {
        $search[]  = '{' . $key . '}';
        $replace[] = $val;
    }
    return str_replace($search, $replace, $template);
}

/**
 * Default consent question shown in the chat as soon as an image job is
 * queued (HTTP 202). Supports the placeholders documented in
 * imageGenerationPlaceholderHelp() – in particular {prompt}, {duration},
 * {email} and {sitename}.
 */
const IMAGE_NOTIFY_CONSENT_DEFAULT = 'Das Generieren dieser Antwort kann einige Zeit in Anspruch nehmen. Möchten Sie per E-Mail über die Fertigstellung benachrichtigt werden?';

/**
 * Default subject line for the "your image is ready" notification e-mail.
 */
const IMAGE_NOTIFY_EMAIL_SUBJECT_DEFAULT = 'Dein Bild ist fertig – {sitename}';

/**
 * Default body template for the "your image is ready" notification e-mail.
 * Supports the placeholders {sitename}, {username}, {email}, {prompt},
 * {chat_url}, {image_url}, {duration}, {width}, {height} and {job_id}, all of
 * which are substituted by renderImageNotificationTemplate().
 */
const IMAGE_NOTIFY_EMAIL_BODY_DEFAULT = <<<'TEXT'
Hallo {username},

Dein Bild ist fertig.

Bildwunsch: {prompt}
Dauer: {duration}

Zum Bild im Chat: {chat_url}
Direkt zum Bild: {image_url}

Viele Grüße,
Dein {sitename}-Team
TEXT;

/**
 * Default formulation that makes the text model call `generate_image`.
 * Editable in the admin area so the trigger phrases can be extended without a
 * deployment.
 */
const IMAGE_PROMPT_TRIGGER_DEFAULT = 'Wenn der Nutzer ausdrücklich ein Bild, eine Grafik, eine Illustration, ein Foto oder eine Visualisierung verlangt – erkennbar an Formulierungen wie „Generiere ein Bild", „Erstelle eine Grafik", „Zeichne …", „Zeige mir ein Bild von …", „Mach mir ein Bild von …" –, dann rufe **immer** das Tool `generate_image` auf. Antworte in diesem Fall **nicht** mit einer Textbeschreibung und **nicht** mit einem Platzhalterbild. Kündige den Aufruf kurz an und weise darauf hin, dass die Generierung einige Zeit dauern kann.';

/**
 * Default formulation that keeps the text model from calling `generate_image`
 * when the user only talks about images. Editable in the admin area.
 */
const IMAGE_PROMPT_ANTI_TRIGGER_DEFAULT = 'Rufe `generate_image` **nicht** auf, wenn der Nutzer nur über Bilder *spricht* („wie funktioniert Bildgenerierung?", „welches Modell nutzt du?") oder wenn er ein vorhandenes Bild beschreiben lässt.';

/**
 * Return the configured consent question for the image notification.
 */
function getImageNotifyConsentText(): string
{
    $value = trim(getSetting('image_notify_consent_text', ''));
    return $value !== '' ? $value : IMAGE_NOTIFY_CONSENT_DEFAULT;
}

/**
 * Return the configured subject line of the image notification e-mail.
 */
function getImageNotifyEmailSubject(): string
{
    $value = trim(getSetting('image_notify_email_subject', ''));
    return $value !== '' ? $value : IMAGE_NOTIFY_EMAIL_SUBJECT_DEFAULT;
}

/**
 * Return the configured body template of the image notification e-mail.
 */
function getImageNotifyEmailBody(): string
{
    $value = getSetting('image_notify_email_body', '');
    return trim($value) !== '' ? $value : IMAGE_NOTIFY_EMAIL_BODY_DEFAULT;
}

/**
 * Whether the e-mail notification for finished image jobs is offered at all.
 * When disabled the consent question is not rendered and api/image_notify.php
 * refuses to queue anything.
 */
function imageNotifyEnabled(): bool
{
    return getSetting('image_notify_enabled', '1') === '1';
}

/**
 * Return the configured formulation that triggers the generate_image tool.
 */
function getImagePromptTriggerText(): string
{
    $value = trim(getSetting('image_prompt_trigger_text', ''));
    return $value !== '' ? $value : IMAGE_PROMPT_TRIGGER_DEFAULT;
}

/**
 * Return the configured formulation that suppresses the generate_image tool.
 */
function getImagePromptAntiTriggerText(): string
{
    $value = trim(getSetting('image_prompt_anti_trigger_text', ''));
    return $value !== '' ? $value : IMAGE_PROMPT_ANTI_TRIGGER_DEFAULT;
}

/**
 * Human-readable list of the placeholders available in the consent question
 * and the notification e-mail. Rendered in the admin card so an administrator
 * sees which names exist without reading the code.
 *
 * @return array<string,string> placeholder (without braces) => description
 */
function imageGenerationPlaceholderHelp(): array
{
    return [
        'sitename'  => 'Name der Installation (E-Mail-Absendername)',
        'username'  => 'Anzeigename des Nutzers',
        'email'     => 'E-Mail-Adresse des Nutzers',
        'prompt'    => 'der ursprüngliche Bildwunsch',
        'chat_url'  => 'Deep-Link in den Chat mit dem fertigen Bild',
        'image_url' => 'direkte URL des PNG',
        'duration'  => 'Dauer der Generierung, z. B. „2:41 Minuten"',
        'width'     => 'Breite des Bildes in Pixeln',
        'height'    => 'Höhe des Bildes in Pixeln',
        'job_id'    => 'die ImageInt-Job-ID',
    ];
}

/**
 * Substitute {key} placeholders in an image notification subject/body template
 * with the given values. Same contract as renderRegistrationEmailTemplate();
 * the indirection exists so both templates stay independently greppable and a
 * change to one cannot silently alter the other.
 *
 * @param array<string,string> $vars
 */
function renderImageNotificationTemplate(string $template, array $vars): string
{
    $search  = [];
    $replace = [];
    foreach ($vars as $key => $val) {
        $search[]  = '{' . $key . '}';
        $replace[] = $val;
    }
    return str_replace($search, $replace, $template);
}

/**
 * Record a successful login of $userId and refresh users.last_login.
 *
 * Feeds the "angemeldete Nutzer" series of the usage statistics. Failures are
 * swallowed so that a logging problem can never block a valid login.
 */
function recordUserLogin(int $userId): void
{
    if ($userId <= 0) {
        return;
    }

    try {
        $db = getDb();
        $db->prepare('INSERT INTO user_login_log (user_id, logged_in_at) VALUES (?, NOW(3))')
           ->execute([$userId]);
        $db->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')
           ->execute([$userId]);
    } catch (Throwable $e) {
        error_log('[usage-stats] recordUserLogin failed: ' . $e->getMessage());
    }
}

/**
 * Return the role ('user' | 'admin') of the currently logged-in user,
 * or null if nobody is logged in / the user no longer exists.
 *
 * The role is always read fresh from the database (never trusted from the
 * session) so that a promotion/demotion by an administrator takes effect
 * immediately, without requiring the affected user to log out and back in.
 */
function currentUserRole(): ?string
{
    if (empty($_SESSION['admin_id'])) {
        return null;
    }

    try {
        $stmt = getDb()->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([(int) $_SESSION['admin_id']]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        return ($row['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * Whether the currently logged-in user has the 'admin' role.
 */
function isCurrentUserAdmin(): bool
{
    return currentUserRole() === 'admin';
}

/**
 * Guard for pages/endpoints that render HTML and require the 'admin' role.
 * Redirects to $loginUrl when not logged in, or shows a 403 page when
 * logged in as a non-admin user.
 */
function requireAdminOrRedirect(string $loginUrl = 'login.php'): void
{
    if (empty($_SESSION['admin_user'])) {
        header('Location: ' . $loginUrl);
        exit;
    }
    if (!isCurrentUserAdmin()) {
        http_response_code(403);
        echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8">'
            . '<title>Zugriff verweigert</title></head><body style="font-family:sans-serif;'
            . 'background:#212121;color:#ececf1;display:flex;align-items:center;'
            . 'justify-content:center;height:100vh;margin:0;">'
            . '<div style="text-align:center;"><h1>403 – Zugriff verweigert</h1>'
            . '<p>Für diesen Bereich sind Administratorrechte erforderlich.</p>'
            . '<p><a href="../index.php" style="color:#6c63ff;">← Zurück zum Chat</a></p></div>'
            . '</body></html>';
        exit;
    }
}

/**
 * Guard for JSON API endpoints that require the 'admin' role.
 * Emits a 403 JSON response and terminates the request when not authorized.
 */
function requireAdminOrJson403(): void
{
    if (empty($_SESSION['admin_user'])) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'Nicht authentifiziert.']);
        exit;
    }
    if (!isCurrentUserAdmin()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'Administratorrechte erforderlich.']);
        exit;
    }
}

/**
 * Return the best-guess client IP address.
 * Checks X-Forwarded-For when a proxy injects it, falls back to REMOTE_ADDR.
 * With TRUSTED_PROXIES configured, lib/reverse_proxy.php has already resolved
 * the client into REMOTE_ADDR and removed X-Forwarded-For.
 */
function getClientIp(): string
{
    $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    if ($xff !== '') {
        $parts = explode(',', $xff);
        $ip = trim($parts[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
    }
    return $_SERVER['REMOTE_ADDR'] ?? '–';
}

/**
 * Distinct model names served by active endpoints, in endpoint priority order
 * (`sort_order`, then `id`). Used for model selection lists (e.g. API keys)
 * and availability checks.
 *
 * @return array<int,string> Model names without duplicates; empty if none.
 */
function listActiveEndpointModels(): array
{
    try {
        $rows = getDb()->query(
            "SELECT default_model FROM endpoints
              WHERE is_active = 1 AND default_model <> ''
              ORDER BY sort_order ASC, id ASC"
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        // Ignore – endpoints table may not exist yet (before setup.php is run).
        return [];
    }

    $models = [];
    foreach ($rows as $model) {
        $model = trim((string) $model);
        if ($model !== '' && !in_array($model, $models, true)) {
            $models[] = $model;
        }
    }

    return $models;
}

/**
 * Model used for visitors who are not logged in (setting 'default_model').
 * Falls back to the model of the first active endpoint; returns '' if none.
 */
function getGuestDefaultModel(): string
{
    $model = trim(getSetting('default_model', ''));
    if ($model !== '') {
        return $model;
    }

    $models = listActiveEndpointModels();
    return $models[0] ?? '';
}

/**
 * Write a log entry to the app_logs table.
 *
 * The effective minimum log level is controlled by the setting 'log_level'
 * (info | warning | error; default: info).  Entries below the configured
 * level are silently dropped.  The call is always best-effort: any database
 * error is swallowed so that logging never interrupts the request flow.
 *
 * @param string $level   'info', 'warning', or 'error'
 * @param string $message Human-readable log message (max ~64 KB stored).
 */
function writeLog(string $level, string $message): void
{
    static $levelOrder = ['info' => 1, 'warning' => 2, 'error' => 3];

    $level = strtolower(trim($level));
    if (!isset($levelOrder[$level])) {
        $level = 'info';
    }

    try {
        $configuredLevel = strtolower(trim(getSetting('log_level', 'info')));
        if (!isset($levelOrder[$configuredLevel])) {
            $configuredLevel = 'info';
        }

        if ($levelOrder[$level] < $levelOrder[$configuredLevel]) {
            return; // Below configured threshold – do not store.
        }

        // Requests arriving via the OpenAI-compatible API are tagged so that
        // they can be told apart from direct use of the web interface.
        $apiLogTag = (string) ($GLOBALS['LLMINT_API_LOG_TAG'] ?? '');
        if ($apiLogTag !== '') {
            $message = $apiLogTag . ' ' . $message;
        }

        getDb()->prepare(
            'INSERT INTO app_logs (level, message) VALUES (?, ?)'
        )->execute([$level, $message]);

        // Opportunistically purge old entries (~1 % of requests).
        if (mt_rand(1, 100) === 1) {
            purgeOldLogs();
        }
    } catch (Throwable $e) {
        // Best-effort – never let logging break the request flow.
    }
}

/**
 * Delete app_log entries that are older than the configured retention period.
 * The retention period is read from the setting 'log_retention_days' (default 30).
 */
function purgeOldLogs(): void
{
    try {
        $days = max(1, (int) getSetting('log_retention_days', '30'));
        getDb()->prepare(
            'DELETE FROM app_logs WHERE created_at < NOW() - INTERVAL ? DAY'
        )->execute([$days]);
    } catch (Throwable $e) {
        // Best-effort
    }
}

/**
 * Load all routing categories from the database, ordered by sort_order.
 *
 * @return array<int,array{id:int,name:string,definition:string,decision_rule:string,sort_order:int,decision_priority:int}>
 */
function loadRoutingCategoriesFromDb(): array
{
    try {
        return getDb()->query(
            'SELECT id, name, definition, decision_rule, sort_order, decision_priority
               FROM routing_categories
              ORDER BY sort_order ASC, id ASC'
        )->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Return ordered list of category names from the database.
 * Falls back to parsing lib/prompt.txt for backward compatibility.
 *
 * @return string[] Ordered list of category names.
 */
function loadRoutingCategories(): array
{
    $rows = loadRoutingCategoriesFromDb();
    if (!empty($rows)) {
        return array_column($rows, 'name');
    }
    // Legacy fallback: read from file.
    $promptFile = __DIR__ . '/lib/prompt.txt';
    if (!is_file($promptFile)) {
        return [];
    }
    $lines      = file($promptFile, FILE_IGNORE_NEW_LINES);
    $found      = false;
    $categories = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if (!$found) {
            if (stripos($trimmed, 'Valid outputs only:') !== false) {
                $found = true;
            }
            continue;
        }
        if ($trimmed !== '') {
            $categories[] = $trimmed;
        }
    }
    return $categories;
}

/**
 * Build the full routing system-prompt text from the categories stored in the
 * database.  The output is layout-identical to lib/prompt.txt.
 * Falls back to reading that file if the database table is empty.
 */
function buildRoutingPrompt(): string
{
    $rows = loadRoutingCategoriesFromDb();
    if (empty($rows)) {
        $promptFile = __DIR__ . '/lib/prompt.txt';
        return is_file($promptFile) ? (string) file_get_contents($promptFile) : '';
    }

    // Categories listed in display order.
    $catNames = array_column($rows, 'name');

    // Definitions in display order.
    $defLines = [];
    foreach ($rows as $row) {
        $defLines[] = '* ' . $row['name'] . ': ' . $row['definition'];
    }

    // Decision rules sorted by priority (lowest number = highest priority).
    $ruleRows = $rows;
    usort($ruleRows, static fn($a, $b) => (int) $a['decision_priority'] <=> (int) $b['decision_priority']);
    $ruleLines = [];
    $num = 1;
    foreach ($ruleRows as $row) {
        if (trim($row['decision_rule']) !== '') {
            $ruleLines[] = $num . '. ' . trim($row['decision_rule']);
            $num++;
        }
    }

    $nl = "\n";
    $prompt  = 'You are a deterministic intent classifier.' . $nl;
    $prompt .= $nl;
    $prompt .= 'Classify the user\'s input into exactly one of these categories:' . $nl;
    $prompt .= $nl;
    $prompt .= implode($nl, $catNames) . $nl;
    $prompt .= $nl;
    $prompt .= 'Definitions:' . $nl;
    $prompt .= $nl;
    $prompt .= implode($nl, $defLines) . $nl;
    $prompt .= $nl;
    $prompt .= 'Decision rules (highest priority first):' . $nl;
    $prompt .= $nl;
    $prompt .= implode($nl, $ruleLines) . $nl;
    $prompt .= $nl;
    $prompt .= 'Output rules:' . $nl;
    $prompt .= $nl;
    $prompt .= '* Return exactly one category.' . $nl;
    $prompt .= '* Do not explain your decision.' . $nl;
    $prompt .= '* Do not output any additional text.' . $nl;
    $prompt .= '* Do not output punctuation, Markdown, quotes, or code fences.' . $nl;
    $prompt .= $nl;
    $prompt .= 'Valid outputs only:' . $nl;
    $prompt .= $nl;
    $prompt .= implode($nl, $catNames) . $nl;

    return $prompt;
}

/**
 * Save (upsert) a routing category.
 * If $id is 0 a new row is inserted; otherwise the existing row is updated.
 */
function saveRoutingCategory(
    int    $id,
    string $name,
    string $definition,
    string $decisionRule,
    int    $sortOrder,
    int    $decisionPriority
): void {
    $db = getDb();
    if ($id > 0) {
        $db->prepare(
            'UPDATE routing_categories
                SET name = ?, definition = ?, decision_rule = ?,
                    sort_order = ?, decision_priority = ?
              WHERE id = ?'
        )->execute([$name, $definition, $decisionRule, $sortOrder, $decisionPriority, $id]);
    } else {
        $db->prepare(
            'INSERT INTO routing_categories (name, definition, decision_rule, sort_order, decision_priority)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$name, $definition, $decisionRule, $sortOrder, $decisionPriority]);
    }
}

/**
 * Delete a routing category by ID.
 * Also removes any associated routing rule.
 */
function deleteRoutingCategory(int $id): void
{
    $db = getDb();
    // Get the name first so we can clean up the routing_rules table.
    $row = $db->prepare('SELECT name FROM routing_categories WHERE id = ?');
    $row->execute([$id]);
    $cat = $row->fetchColumn();
    $db->prepare('DELETE FROM routing_categories WHERE id = ?')->execute([$id]);
    if ($cat !== false && $cat !== '') {
        $db->prepare('DELETE FROM routing_rules WHERE category = ?')->execute([$cat]);
    }
}

/**
 * Load all routing rules (category → model) from the database.
 *
 * @return array<string,string> Map of category name to model string.
 */
function loadRoutingRules(): array
{
    try {
        $rows = getDb()->query(
            'SELECT category, model FROM routing_rules'
        )->fetchAll();
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['category']] = (string) $row['model'];
        }
        return $map;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Upsert a routing rule (category → model).
 */
function saveRoutingRule(string $category, string $model): void
{
    getDb()->prepare(
        'INSERT INTO routing_rules (category, model)
         VALUES (?, ?)
         ON DUPLICATE KEY UPDATE model = VALUES(model)'
    )->execute([$category, $model]);
}

/**
 * Save (upsert) a conversation session's message history.
 * The row's updated_at timestamp is refreshed on every save,
 * which resets the expiry window for anonymous sessions.
 *
 * When $userId is provided the session is linked to that user and the
 * title is derived from the first user message (set once, never overwritten).
 *
 * @param string   $sessionId Hex session token (8–128 chars).
 * @param string   $model     Model name used for this session.
 * @param array    $messages  Full messages array (role/content pairs).
 * @param int|null $userId    ID of the logged-in user, or null for anonymous.
 */
function saveConversationSession(string $sessionId, string $model, array $messages, ?int $userId = null): void
{
    if ($sessionId === '') {
        return;
    }

    // Derive a one-line title from the first user message (only used when
    // userId is set and no title has been stored yet).
    $title = '';
    if ($userId !== null) {
        foreach ($messages as $msg) {
            if (is_array($msg) && ($msg['role'] ?? '') === 'user') {
                $raw   = is_string($msg['content']) ? $msg['content'] : '';
                $title = mb_substr(trim($raw), 0, 80, 'UTF-8');
                if (mb_strlen($raw, 'UTF-8') > 80) {
                    $title .= '…';
                }
                break;
            }
        }
    }

    try {
        getDb()->prepare(
            'INSERT INTO conversation_sessions (session_id, user_id, title, model, messages, updated_at)
             VALUES (?, ?, ?, ?, ?, NOW(3))
             ON DUPLICATE KEY UPDATE
                user_id    = COALESCE(user_id, VALUES(user_id)),
                title      = IF(title = \'\', VALUES(title), title),
                model      = VALUES(model),
                messages   = VALUES(messages),
                updated_at = NOW(3)'
        )->execute([
            $sessionId,
            $userId,
            $title,
            $model,
            json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    } catch (Throwable $e) {
        // Best-effort – do not break the chat response on a save failure.
    }
}

/**
 * Load a conversation session from the database.
 * Returns null when the session does not exist or is expired.
 *
 * @return array{model: string, messages: array}|null
 */
function loadConversationSession(string $sessionId): ?array
{
    if ($sessionId === '') {
        return null;
    }
    try {
        $stmt = getDb()->prepare(
            'SELECT model, messages FROM conversation_sessions WHERE session_id = ?'
        );
        $stmt->execute([$sessionId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $messages = json_decode((string) $row['messages'], true);
        if (!is_array($messages)) {
            return null;
        }
        return ['model' => (string) $row['model'], 'messages' => $messages];
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Load a conversation session that belongs to $userId.
 *
 * Unlike loadConversationSession() this enforces ownership, which is what the
 * image deep link needs: a session id taken from a URL must never open someone
 * else's chat. Returns null when the session does not exist, is expired or
 * belongs to another user.
 *
 * @return array{model: string, messages: array}|null
 */
function loadUserConversationSession(string $sessionId, int $userId): ?array
{
    if ($sessionId === '' || $userId <= 0) {
        return null;
    }
    try {
        $stmt = getDb()->prepare(
            'SELECT model, messages FROM conversation_sessions
              WHERE session_id = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([$sessionId, $userId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $messages = json_decode((string) $row['messages'], true);
        if (!is_array($messages)) {
            return null;
        }
        return ['model' => (string) $row['model'], 'messages' => $messages];
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Persist an accepted intelligence-upgrade model for a session.
 * The timestamp is set to NOW so that requests within the next 20 minutes
 * are automatically routed to the upgraded model.
 *
 * @param string $sessionId   Hex session token.
 * @param string $upgradeModel Model name that was accepted as the upgrade.
 */
function setSessionUpgradeModel(string $sessionId, string $upgradeModel): void
{
    if ($sessionId === '' || $upgradeModel === '') {
        return;
    }
    try {
        getDb()->prepare(
            'UPDATE conversation_sessions
                SET upgrade_model = ?, upgrade_accepted_at = NOW(3)
              WHERE session_id = ?'
        )->execute([$upgradeModel, $sessionId]);
    } catch (Throwable $e) {
        // Best-effort – do not break the chat flow on a save failure.
    }
}

/**
 * Return the upgrade model for a session if an upgrade was accepted within
 * the last 20 minutes, or null otherwise.
 *
 * @param string $sessionId Hex session token.
 * @return string|null The upgrade model name, or null when not active.
 */
function getActiveSessionUpgradeModel(string $sessionId): ?string
{
    if ($sessionId === '') {
        return null;
    }
    try {
        $stmt = getDb()->prepare(
            "SELECT upgrade_model
               FROM conversation_sessions
              WHERE session_id = ?
                AND upgrade_model <> ''
                AND upgrade_accepted_at >= DATE_SUB(NOW(3), INTERVAL 20 MINUTE)"
        );
        $stmt->execute([$sessionId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $upgradeModel = (string) ($row['upgrade_model'] ?? '');
        return $upgradeModel !== '' ? $upgradeModel : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Delete anonymous conversation sessions that have been inactive for more
 * than 30 minutes. User-linked sessions are kept indefinitely.
 * Call this periodically (e.g., with a small probability on each request).
 */
function purgeExpiredConversationSessions(): void
{
    try {
        getDb()->exec(
            "DELETE FROM conversation_sessions
              WHERE user_id IS NULL
                AND updated_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)"
        );
    } catch (Throwable $e) {
        // Best-effort
    }
}

/**
 * Return a list of currently connected clients (browser tabs seen within the
 * last 90 seconds), grouped by network address.
 *
 * Clients without a known address ("unbekannt") are *not* grouped – every such
 * connection is returned as its own entry.
 *
 * Each entry contains the IP address, the reverse-resolved hostname (may be
 * empty) and the number of open tabs from that address.
 *
 * Tabs that are waiting for an answer right now (see recordClientRoute())
 * additionally carry the request they are waiting for: `route_kind` (`llm`,
 * `image`, `speech`, `search` or `''` when idle), `route_model`,
 * `route_endpoint_id`, the number of seconds the request has been running
 * (`route_seconds`) and the derived `busy` flag. Tabs of one address share a
 * single entry, so the most recently updated request wins.
 *
 * @return array<int,array{ip:string,hostname:string,tabs:int,route_kind:string,
 *                         route_model:string,route_endpoint_id:int,
 *                         route_seconds:?int,busy:bool}>
 */
function listActiveClients(?PDO $pdo = null): array
{
    try {
        $db = $pdo ?? getDb();
        $rows = $db->query(
            // Every selected column has to be aggregated – grouping by a CASE
            // expression is not recognised as a functional dependency by
            // MySQL's default sql_mode ONLY_FULL_GROUP_BY (error 1055).
            //
            // The route columns are picked from the most recently started
            // request within the group; GROUP_CONCAT + SUBSTRING_INDEX is the
            // only portable way to do that with plain aggregates. Empty
            // (idle) values turn into NULL and are skipped by GROUP_CONCAT,
            // so an idle tab never masks a running one. token is part of the
            // sort key to keep the three lists aligned when timestamps tie.
            "SELECT COALESCE(MAX(ip), '')       AS ip,
                    COALESCE(MAX(hostname), '') AS hostname,
                    COUNT(*)                    AS tabs,
                    COALESCE(SUBSTRING_INDEX(GROUP_CONCAT(
                        NULLIF(route_kind, '') ORDER BY route_at DESC, last_seen DESC, token DESC
                    ), ',', 1), '')             AS route_kind,
                    COALESCE(SUBSTRING_INDEX(GROUP_CONCAT(
                        NULLIF(route_model, '') ORDER BY route_at DESC, last_seen DESC, token DESC
                    ), ',', 1), '')             AS route_model,
                    COALESCE(SUBSTRING_INDEX(GROUP_CONCAT(
                        NULLIF(route_endpoint_id, 0) ORDER BY route_at DESC, last_seen DESC, token DESC
                    ), ',', 1), 0)              AS route_endpoint_id,
                    TIMESTAMPDIFF(SECOND, MAX(route_at), NOW(3)) AS route_age
               FROM active_clients
              WHERE last_seen > DATE_SUB(NOW(), INTERVAL 90 SECOND)
              GROUP BY CASE WHEN COALESCE(ip, '') = '' THEN token ELSE ip END
              ORDER BY tabs DESC, ip ASC
              LIMIT 60"
        )->fetchAll(PDO::FETCH_ASSOC);

        $out = [];
        foreach ($rows as $r) {
            $kind = (string) $r['route_kind'];
            // The age is computed by MySQL so the client and the server do not
            // have to agree on a time zone (route_at is a wall-clock value).
            $seconds = null;
            if ($kind !== '' && $r['route_age'] !== null) {
                $seconds = max(0, (int) $r['route_age']);
            }
            $out[] = [
                'ip'                => (string) $r['ip'],
                'hostname'          => (string) $r['hostname'],
                'tabs'              => (int) $r['tabs'],
                'route_kind'        => $kind,
                'route_model'       => (string) $r['route_model'],
                'route_endpoint_id' => (int) $r['route_endpoint_id'],
                'route_seconds'     => $seconds,
                'busy'              => $kind !== '',
            ];
        }
        return $out;
    } catch (Throwable $e) {
        // Table or columns may not exist on older installations
        return [];
    }
}

/** Kinds of running requests a client tab may report (see recordClientRoute()). */
const CLIENT_ROUTE_KINDS = ['llm', 'image', 'speech', 'search'];

/**
 * Record which request a browser tab is waiting for right now.
 *
 * The chat page announces the start of a request with its heartbeat and the
 * end of it with an empty kind, so the admin topology can highlight exactly
 * the path that belongs to a running session instead of guessing it. Called
 * from api/heartbeat.php (presence) and api/chat.php (refined with the
 * endpoint the load balancer actually picked).
 *
 * An unknown kind or an unknown token is ignored; a kind that is not part of
 * CLIENT_ROUTE_KINDS clears the entry, so a tab that reloads mid-request
 * cannot leave a stale path behind.
 *
 * @param int $endpointId 0 when the endpoint is not known to the caller
 */
function recordClientRoute(string $token, string $kind, string $model = '', int $endpointId = 0): bool
{
    if (!preg_match('/^[0-9a-f]{32,128}$/i', $token)) {
        return false;
    }

    $kind = strtolower(trim($kind));
    if (!in_array($kind, CLIENT_ROUTE_KINDS, true)) {
        $kind  = '';
        $model = '';
        $endpointId = 0;
    }

    try {
        $stmt = getDb()->prepare(
            'UPDATE active_clients
                SET route_kind = ?, route_model = ?, route_endpoint_id = ?,
                    route_at = ' . ($kind === '' ? 'NULL' : 'NOW(3)') . '
              WHERE token = ?'
        );
        $stmt->execute([
            $kind,
            mb_substr(trim($model), 0, 255),
            max(0, $endpointId),
            $token,
        ]);
        return $stmt->rowCount() > 0;
    } catch (Throwable $e) {
        // Best-effort: the topology simply shows no running request.
        return false;
    }
}

/**
 * Count one call that came in through the OpenAI-compatible API.
 *
 * `$keyId === null` counts a call without a usable key (unknown, inactive or
 * expired): those have no row in api_keys and are collected in
 * api_anonymous_usage instead.
 *
 * The daily counter is reset implicitly by comparing `counter_date` with the
 * current date, so no cron job is needed and the total keeps growing.
 * `last_model` is the model the caller asked for.
 *
 * Best-effort: a failed write must never break the API request.
 */
function recordApiCallUsage(?int $keyId, string $model = ''): void
{
    $model = mb_substr(trim($model), 0, 255);

    try {
        $db = getDb();

        if ($keyId !== null && $keyId > 0) {
            $db->prepare(
                'UPDATE api_keys
                    SET last_used_at = NOW(),
                        last_model   = ?,
                        call_count   = call_count + 1,
                        calls_today  = IF(counter_date = CURDATE(), calls_today + 1, 1),
                        counter_date = CURDATE()
                  WHERE id = ?'
            )->execute([$model, $keyId]);
            return;
        }

        $db->prepare(
            'INSERT INTO api_anonymous_usage
                 (id, call_count, calls_today, counter_date, last_used_at, last_model)
                  VALUES (1, 1, 1, CURDATE(), NOW(), ?)
             ON DUPLICATE KEY UPDATE
                    call_count   = call_count + 1,
                    calls_today  = IF(counter_date = CURDATE(), calls_today + 1, 1),
                    counter_date = CURDATE(),
                    last_used_at = NOW(),
                    last_model   = ?'
        )->execute([$model, $model]);
    } catch (Throwable $e) {
        // Best-effort: the counters are dashboard information only.
    }
}

/**
 * Usage of the OpenAI-compatible API for the admin topology's API cloud: one
 * entry per API key plus one entry for all calls without a usable key.
 *
 * Every entry carries `calls` (total), `calls_today`, `last_used_at`,
 * `last_model`, the age of the last call in seconds (`last_used_age`, null
 * when the entry was never used) and `usable` (the key is active and not
 * expired). Keys additionally carry name, description, owner, the model pinned
 * to the key, its prefix, creation/expiry dates and `expires_in` seconds.
 *
 * `total_calls`/`calls_today` sum up all entries. Returns an empty list when
 * the tables are not available yet.
 *
 * @return array{keys:array<int,array<string,mixed>>,anonymous:?array<string,mixed>,
 *               total_calls:int,calls_today:int}
 */
function listApiKeyUsage(?PDO $pdo = null): array
{
    $out = ['keys' => [], 'anonymous' => null, 'total_calls' => 0, 'calls_today' => 0];

    try {
        $db = $pdo ?? getDb();

        $rows = $db->query(
            'SELECT k.id, k.name, k.description, k.model, k.last_model, k.key_prefix,
                    k.created_at, k.last_used_at, k.expires_at, k.is_active,
                    k.call_count,
                    IF(k.counter_date = CURDATE(), k.calls_today, 0) AS calls_today,
                    TIMESTAMPDIFF(SECOND, k.last_used_at, NOW())     AS last_used_age,
                    TIMESTAMPDIFF(SECOND, NOW(), k.expires_at)       AS expires_in,
                    COALESCE(u.username, "")                         AS username
               FROM api_keys k
               LEFT JOIN users u ON u.id = k.user_id
              ORDER BY k.name ASC, k.id ASC'
        )->fetchAll();

        foreach ($rows as $row) {
            $expiresIn = $row['expires_in'] !== null ? (int) $row['expires_in'] : null;
            $key = [
                'id'            => (int) $row['id'],
                'name'          => (string) $row['name'],
                'description'   => (string) $row['description'],
                'username'      => (string) $row['username'],
                'model'         => (string) $row['model'],
                'last_model'    => (string) $row['last_model'],
                'key_prefix'    => (string) $row['key_prefix'],
                'created_at'    => (string) ($row['created_at'] ?? ''),
                'last_used_at'  => $row['last_used_at'] !== null ? (string) $row['last_used_at'] : null,
                'last_used_age' => $row['last_used_age'] !== null ? max(0, (int) $row['last_used_age']) : null,
                'expires_at'    => $row['expires_at'] !== null ? (string) $row['expires_at'] : null,
                'expires_in'    => $expiresIn,
                'is_active'     => (int) $row['is_active'] === 1,
                'usable'        => (int) $row['is_active'] === 1 && ($expiresIn === null || $expiresIn > 0),
                'calls'         => (int) $row['call_count'],
                'calls_today'   => (int) $row['calls_today'],
            ];
            $out['keys'][]        = $key;
            $out['total_calls']  += $key['calls'];
            $out['calls_today']  += $key['calls_today'];
        }

        $anon = $db->query(
            'SELECT call_count,
                    IF(counter_date = CURDATE(), calls_today, 0) AS calls_today,
                    last_used_at, last_model,
                    TIMESTAMPDIFF(SECOND, last_used_at, NOW()) AS last_used_age
               FROM api_anonymous_usage
              WHERE id = 1'
        )->fetch();

        if ($anon) {
            $entry = [
                'calls'         => (int) $anon['call_count'],
                'calls_today'   => (int) $anon['calls_today'],
                'last_used_at'  => $anon['last_used_at'] !== null ? (string) $anon['last_used_at'] : null,
                'last_used_age' => $anon['last_used_age'] !== null ? max(0, (int) $anon['last_used_age']) : null,
                'last_model'    => (string) $anon['last_model'],
            ];
            // Only report it once something was actually counted for it.
            if ($entry['calls'] > 0) {
                $out['anonymous']     = $entry;
                $out['total_calls']  += $entry['calls'];
                $out['calls_today']  += $entry['calls_today'];
            }
        }
    } catch (Throwable $e) {
        // Tables or columns may not exist on older installations
        return ['keys' => [], 'anonymous' => null, 'total_calls' => 0, 'calls_today' => 0];
    }

    return $out;
}

/**
 * Return a list of conversation sessions belonging to a user.
 * Each row contains session_id, title, model and updated_at.
 * Results are ordered newest-first.
 *
 * @return array<int,array{session_id:string,title:string,model:string,updated_at:string}>
 */
function listUserConversations(int $userId): array
{
    try {
        $stmt = getDb()->prepare(
            'SELECT session_id, title, model, updated_at
               FROM conversation_sessions
              WHERE user_id = ?
              ORDER BY updated_at DESC
              LIMIT 200'
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Normalises a model identifier to a canonical name suitable for grouping
 * *and* for treating differently-deployed endpoints as functionally
 * equivalent during routing.
 *
 * Endpoints frequently reference the same model via different strings, e.g.
 * a short repo-style name ("google/gemma-4-e4b") vs. a full filesystem path
 * ("/opt/llama.cpp/models/gemma-4-E4B-it-Q4_K_M.gguf"). This strips any
 * directory prefix (both "/" and "\" separators), drops a common model file
 * extension, strips a trailing quantisation marker (optionally preceded by
 * an "-it" instruction-tuned marker, e.g. "-it-q4_k_m", "-q8_0", "-fp16"),
 * and lowercases the result so that identical models are recognised as the
 * same group/pool regardless of how the endpoint labels the served file.
 *
 * Used both for display/grouping purposes (colour badges, topology diagram)
 * and by the load balancer (`pickEndpointForModel()` /
 * `hasActiveEndpointForModel()`), so that endpoints serving the same model
 * under different names are pooled together for routing, not just shown
 * together visually.
 */
function canonicalModelName(string $model): string
{
    $name = trim($model);
    if ($name === '') {
        return '';
    }
    $name = preg_replace('#^.*[/\\\\]#', '', $name);
    $name = preg_replace('/\.(gguf|bin|safetensors|pt|ckpt)$/i', '', $name);
    $name = preg_replace(
        '/(-it)?[-_](?:iq[1-4](?:_[a-z0-9]+)?|q[2-8](?:_[0-9k](?:_[ms])?)?|fp16|fp32|f16|f32|bf16|int4|int8)$/i',
        '',
        $name
    );

    return mb_strtolower($name);
}

/**
 * Returns the distinct `default_model` values of active endpoints that are
 * functionally equivalent to $model (same canonicalModelName() key),
 * including $model itself. Used to pool differently-labelled endpoints that
 * serve the same underlying model together for routing purposes.
 *
 * Falls back to `[$model]` when no active endpoint matches or the model has
 * no usable canonical key (e.g. empty string), so callers can always use the
 * result as a safe candidate list.
 */
function equivalentActiveModelNames(string $model): array
{
    $canonical = canonicalModelName($model);
    if ($canonical === '') {
        return [$model];
    }

    try {
        $rows = getDb()->query(
            "SELECT DISTINCT default_model FROM endpoints WHERE is_active = 1 AND default_model <> ''"
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return [$model];
    }

    $matches = [];
    foreach ($rows as $m) {
        $m = (string) $m;
        if (canonicalModelName($m) === $canonical) {
            $matches[] = $m;
        }
    }

    if (empty($matches)) {
        $matches[] = $model;
    }

    return $matches;
}

/**
 * Returns null when no numeric "Xb" label is found.
 *
 * MoE model names additionally carry the number of *active* parameters as an
 * "A<n>B" token (e.g. Qwen3.5-397B-A17B, Qwen3.5-35B-A3B, gemma-4-26B-A4B).
 * Those active-parameter markers are ignored – only the total parameter count
 * ("397b", "35b", "26b") counts as the model's intelligence. When a name
 * carries nothing but an active-parameter token, that value is used as a
 * fallback so the model still receives a score.
 */
function modelIntelligenceScore(string $modelName): ?float
{
    if ($modelName === '' || !preg_match_all('/(?:\b(a))?(\d+(?:[.,]\d+)?)\s*b\b/i', $modelName, $m, PREG_SET_ORDER)) {
        return null;
    }
    $best     = null;
    $fallback = null;
    foreach ($m as $match) {
        $n = (float) str_replace(',', '.', $match[2]);
        if ($n <= 0) {
            continue;
        }
        if (($match[1] ?? '') !== '') {
            // Active-parameter marker (A17B, A3B, …) – only a last resort.
            if ($fallback === null || $n > $fallback) {
                $fallback = $n;
            }
            continue;
        }
        if ($best === null || $n > $best) {
            $best = $n;
        }
    }
    return $best ?? $fallback;
}

/**
 * Resolve the effective model for a user, applying the intelligence-fallback rule.
 *
 * Logic:
 *  1. If $preferredModel is available in active endpoints → return $preferredModel.
 *  2. Otherwise, collect all active endpoint models sorted by intelligence score
 *     descending. Return the first model whose score is strictly lower than the
 *     preferred model's score.
 *  3. If no lower-intelligence model exists, return the lowest-scored available
 *     model (last resort).
 *  4. If no active models exist at all → return ''.
 *
 * @param string $preferredModel The model stored in users.default_model.
 * @return string The model to actually use.
 */
function resolveUserModel(string $preferredModel): string
{
    if ($preferredModel === '') {
        return '';
    }
    try {
        $db   = getDb();
        $rows = $db->query(
            'SELECT DISTINCT default_model FROM endpoints WHERE is_active = 1 AND default_model != \'\''
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return $preferredModel; // best-effort: assume available
    }

    if (empty($rows)) {
        return '';
    }

    // Preferred model is available → use it as-is
    if (in_array($preferredModel, $rows, true)) {
        return $preferredModel;
    }

    // Sort available models by intelligence score descending
    $scored = [];
    foreach ($rows as $m) {
        $scored[$m] = modelIntelligenceScore($m) ?? -1.0;
    }
    arsort($scored);

    $preferredScore = modelIntelligenceScore($preferredModel) ?? -1.0;

    // Find the first model whose score is strictly lower than the preferred one
    foreach ($scored as $model => $score) {
        if ($score < $preferredScore) {
            return $model;
        }
    }

    // No lower-intelligence model found – return the one with the lowest available score
    return array_key_last($scored) ?: '';
}

/**
 * Whether users may address an intelligence group with the "@@" prefix.
 * Configurable in the administration; enabled by default.
 */
function isIntelligenceGroupFeatureEnabled(): bool
{
    return getSetting('intelligence_group_enabled', '1') === '1';
}

/**
 * Format an intelligence score as a canonical group label, e.g. 35.0 → "35b".
 */
function intelligenceGroupLabel(float $score): string
{
    $formatted = rtrim(rtrim(number_format($score, 2, '.', ''), '0'), '.');
    return $formatted . 'b';
}

/**
 * Normalize a user-supplied group token ("35B", "35b", "35") to its canonical
 * label ("35b"). Returns '' when the token carries no usable number.
 */
function normalizeIntelligenceGroupLabel(string $raw): string
{
    $raw = trim($raw);
    if (!preg_match('/^(\d+(?:[.,]\d+)?)\s*b?$/i', $raw, $m)) {
        return '';
    }
    $value = (float) str_replace(',', '.', $m[1]);
    if ($value <= 0) {
        return '';
    }
    return intelligenceGroupLabel($value);
}

/**
 * List the intelligence groups that are currently available, derived from the
 * models of all active endpoints.
 *
 * @return array<string,string> Canonical label ("35b") → model name, sorted by
 *                              intelligence descending.
 */
function listIntelligenceGroups(): array
{
    try {
        $rows = getDb()->query(
            "SELECT DISTINCT default_model FROM endpoints WHERE is_active = 1 AND default_model <> ''"
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return [];
    }

    $groups = [];
    $scores = [];
    foreach ($rows as $model) {
        $model = (string) $model;
        $score = modelIntelligenceScore($model);
        if ($score === null) {
            continue;
        }
        $label = intelligenceGroupLabel($score);
        if (!isset($groups[$label])) {
            $groups[$label] = $model;
            $scores[$label] = $score;
        }
    }
    arsort($scores);

    $sorted = [];
    foreach (array_keys($scores) as $label) {
        $sorted[$label] = $groups[$label];
    }
    return $sorted;
}

/**
 * Resolve a group token ("35b") to a model that is served by an active endpoint.
 *
 * @return string|null The model name, or null when no such group exists.
 */
function resolveIntelligenceGroupModel(string $rawLabel): ?string
{
    $label = normalizeIntelligenceGroupLabel($rawLabel);
    if ($label === '') {
        return null;
    }
    $groups = listIntelligenceGroups();
    return $groups[$label] ?? null;
}

/**
 * Split an optional "@@<group>" prefix off a chat message.
 *
 * @return array{0:string,1:string} [raw group token (may be ''), remaining text]
 */
function extractIntelligenceGroupPrefix(string $text): array
{
    if (!preg_match('/^\s*@@([0-9]+(?:[.,][0-9]+)?\s*[bB]?)(?:\s+|$)/', $text, $m)) {
        return ['', $text];
    }
    return [trim($m[1]), (string) substr($text, strlen($m[0]))];
}

/**
 * Split an optional "!!" prefix off a chat message.
 *
 * Thinking/reasoning is disabled by default; the prefix switches it on for the
 * single prompt it is written in.
 *
 * @return array{0:bool,1:string} [true when the prefix was present, remaining text]
 */
function extractReasoningPrefix(string $text): array
{
    if (!preg_match('/^\s*!!\s*/', $text, $m)) {
        return [false, $text];
    }
    return [true, (string) substr($text, strlen($m[0]))];
}

/**
 * Persist the intelligence group that is active for a chat session.
 * The row is created when it does not exist yet, so the group already applies
 * to the very first message of a new chat.
 */
function setSessionIntelligenceGroup(string $sessionId, string $label, string $model, ?int $userId = null): void
{
    if ($sessionId === '') {
        return;
    }
    try {
        getDb()->prepare(
            'INSERT INTO conversation_sessions (session_id, user_id, model, messages, group_label, group_model, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW(3))
             ON DUPLICATE KEY UPDATE
                group_label = VALUES(group_label),
                group_model = VALUES(group_model)'
        )->execute([$sessionId, $userId, $model, '[]', $label, $model]);
    } catch (Throwable $e) {
        // Best-effort – do not break the chat flow on a save failure.
    }
}

/**
 * Remove the intelligence group of a chat session.
 */
function clearSessionIntelligenceGroup(string $sessionId): void
{
    if ($sessionId === '') {
        return;
    }
    try {
        getDb()->prepare(
            "UPDATE conversation_sessions SET group_label = '', group_model = '' WHERE session_id = ?"
        )->execute([$sessionId]);
    } catch (Throwable $e) {
        // Best-effort
    }
}

/**
 * Return the intelligence group that is active for a chat session.
 *
 * @return array{label:string,model:string}|null
 */
function getSessionIntelligenceGroup(string $sessionId): ?array
{
    if ($sessionId === '') {
        return null;
    }
    try {
        $stmt = getDb()->prepare(
            "SELECT group_label, group_model FROM conversation_sessions WHERE session_id = ? AND group_label <> ''"
        );
        $stmt->execute([$sessionId]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        return null;
    }
    if ($row === false) {
        return null;
    }
    $label = (string) ($row['group_label'] ?? '');
    $model = (string) ($row['group_model'] ?? '');
    if ($label === '') {
        return null;
    }
    // The stored model may have been removed from the endpoints meanwhile –
    // resolve the label again in that case.
    if ($model === '' || resolveIntelligenceGroupModel($label) !== $model) {
        $resolved = resolveIntelligenceGroupModel($label);
        if ($resolved === null) {
            return null;
        }
        $model = $resolved;
    }
    return ['label' => $label, 'model' => $model];
}

/**
 * Valid values for the per-endpoint reasoning effort configuration.
 *
 * 'none' means: do not send a "reasoning_effort" field at all.
 *
 * @return string[]
 */
function reasoningEffortOptions(): array
{
    return ['none', 'low', 'medium', 'high'];
}

/**
 * Normalizes a stored reasoning-effort value.
 *
 * @param mixed $value Raw value from the endpoints table.
 * @return string|null The effort to send, or null when nothing should be sent.
 */
function normalizeReasoningEffort($value): ?string
{
    $effort = is_string($value) ? strtolower(trim($value)) : '';
    if ($effort === '' || $effort === 'none') {
        return null;
    }
    return in_array($effort, ['low', 'medium', 'high'], true) ? $effort : 'high';
}
