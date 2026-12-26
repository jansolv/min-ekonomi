<?php

declare(strict_types=1);

/**
 * Min Ekonomi — Mall för miljökonfiguration
 *
 * INSTRUKTION:
 * 1. Kopiera denna fil till config/.env.php (lokalt och på Miss Hosting).
 * 2. Fyll i riktiga värden och generera egna kryptografiska nycklar.
 * 3. Sätt filrättigheter chmod 600 på config/.env.php på Miss Hosting.
 * 4. config/.env.php är ignorerad i .gitignore och får ALDRIG committas till Git.
 * 5. Förvara en separat offline-kopia av APP_ENC_KEYS och APP_BIDX_KEY
 *    (dessa inkluderas inte i databasbackuperna i /storage/backups/).
 */

return [
    // -------------------------------------------------------------------------
    // 1. Applikation & Driftmiljö
    // -------------------------------------------------------------------------
    'app' => [
        'name'                       => 'Min Ekonomi',
        'env'                        => 'production', // 'development' eller 'production'
        'debug'                      => false,        // Sätt ALLTID till false i produktion
        'url'                        => 'https://ekonomi.dindoman.se', // Utan avslutande snedstreck
        'timezone'                   => 'Europe/Stockholm',
        'locale'                     => 'sv_SE',
        'initial_system_admin_email' => 'admin@dindoman.se', // Används vid seed av första SYSTEM_ADMIN
    ],

    // -------------------------------------------------------------------------
    // 2. Databas (MySQL 8.0+ / MariaDB 10.6+ på Miss Hosting)
    // -------------------------------------------------------------------------
    'db' => [
        'host'     => 'localhost',
        'port'     => 3306,
        'database' => 'cpaneluser_minekonomi',
        'username' => 'cpaneluser_dbuser',
        'password' => 'BYT_UT_MOT_STARKT_LOSENORD',
        'charset'  => 'utf8mb4',
    ],

    // -------------------------------------------------------------------------
    // 3. Kryptering & Säkerhet (AES-256-GCM + HKDF + HMAC-SHA256 Blind Index)
    // -------------------------------------------------------------------------
    'security' => [
        // Huvudnycklar för AES-256-GCM (minst 32 slumpmässiga bytes i base64).
        // Stöd för nyckelrotation: lägg till 'v2' och byt active_key_id vid rotation.
        'APP_ENC_ACTIVE_KEY_ID' => 'v1',
        'APP_ENC_KEYS'          => [
            'v1' => 'base64:BYT_UT_MOT_32_BYTES_BASE64_NYCKEL',
        ],

        // Separat nyckel för HMAC-SHA256 Blind Index (matchning av kontonummer vid import)
        'APP_BIDX_KEY' => 'base64:BYT_UT_MOT_32_BYTES_BASE64_BLIND_INDEX_NYCKEL',

        // Sessioner & inloggning (Magic Link med 2-siffrig kontrollkod)
        'session_save_path'            => dirname(__DIR__) . '/storage/sessions',
        'session_cookie_name'          => 'minekonomi_sid',
        'session_cookie_secure'        => true,  // false endast vid lokal HTTP-utveckling
        'session_idle_timeout_minutes' => 120,   // Standardvärde (konfigurerbart 15–480 min per användare)
        'magic_link_ttl_minutes'       => 15,
        'invitation_ttl_hours'         => 72,
    ],

    // -------------------------------------------------------------------------
    // 4. E-post (Miss Hosting SMTP — Magic Link & Inbjudningar)
    // -------------------------------------------------------------------------
    'smtp' => [
        'host'       => 'mail.dindoman.se',
        'port'       => 465,     // 465 (ssl) eller 587 (tls)
        'encryption' => 'ssl',   // 'ssl' eller 'tls'
        'username'   => 'noreply@dindoman.se',
        'password'   => 'BYT_UT_MOT_SMTP_LOSENORD',
        'from_email' => 'noreply@dindoman.se',
        'from_name'  => 'Min Ekonomi',
    ],

    // -------------------------------------------------------------------------
    // 5. AI-lager (MindStudio API v2 — Kategorisering, Vision/OCR & Chatt)
    // -------------------------------------------------------------------------
    'mindstudio' => [
        'api_base_url'          => 'https://api.mindstudio.ai/developer/v2',
        'api_key'               => 'BYT_UT_MOT_MINDSTUDIO_API_NYCKEL',
        'app_id'                => 'BYT_UT_MOT_MINDSTUDIO_APP_ID',
        // Valfria separata App-ID:n per Fas 2.1-modul (tom sträng faller automatiskt tillbaka via kedjan):
        // report_app_id -> app_id | news_app_id -> app_id | entity_app_id/newsletter_app_id -> news_app_id -> app_id
        'report_app_id'         => '',
        'news_app_id'           => '',
        'entity_app_id'         => '',
        'newsletter_app_id'     => '',
        'workflows'             => [
            'categorize_batch'      => 'categorize_batch',            // Verifierat MindStudio-workflow
            'analyze_import_format' => 'analyze_import_format',       // Självlärande importformatanalys (Fas 1.4.5)
            'extract_document_rows' => 'extract_document_rows',       // Tvåspårsimport: PDF & skärmdumpar (Spår 2)
            'finance_chat'          => 'finance_chat',                // Ekonomi- & portföljchatt (Fas 1.5)
            'vision_ocr'            => 'extract_screenshot_pdf.flow', // Multimodal Vision/OCR
            'chat_simple'           => 'finance_chat_fast.flow',      // Enkel fråga (Tier 1)
            'chat_deep'             => 'finance_chat_deep.flow',      // Djupanalys (Tier 2)
            // Fas 2.1 — Investerings-AI (Okalen-paritet)
            'quarterly_report'      => 'Main.flow',
            'report_rewrite'        => 'rewrite_reports.flow',
            'entity_discovery'      => 'EntityDiscovery.flow',
            'daily_news_sweep'      => 'Main.flow',
            'weekly_newsletter'     => 'WeeklyNewsletter.flow',
            'single_asset_analysis' => 'single_asset_analysis.flow',
        ],
        'analyze_import_workflow'   => 'analyze_import_format',
        'extract_document_workflow' => 'extract_document_rows',
        'chat_workflow'             => 'finance_chat',
        'report_workflow'           => 'Main.flow',
        'report_rewrite_workflow'   => 'rewrite_reports.flow',
        'entity_workflow'           => 'EntityDiscovery.flow',
        'news_workflow'             => 'Main.flow',
        'newsletter_workflow'       => 'WeeklyNewsletter.flow',
        'single_asset_workflow'     => 'single_asset_analysis.flow',
        'extract_max_file_bytes'    => 10 * 1024 * 1024, // Max filstorlek (10 MB) för Spår 2 (PDF/skärmdump)
        'import_auto_confidence'    => 90,    // Lägsta AI-konfidens (%) för importprofil utan extra paus
        'categorize_batch_size'   => 30,    // Max antal transaktioner per AI-anrop
        'auto_approve_confidence' => 90,    // Lägsta konfidens (%) för AI_AUTO när always_review ej matchar
        'timeout_seconds'         => 60,
        'long_timeout_seconds'    => 180,   // Timeout för långa rapport-/nyhets-/veckobrevsanrop (Fas 2.1)
        'fallback_usd_sek_rate'   => 10.50, // Reservkurs om fx_rates saknar aktuell USD/SEK
    ],

    // -------------------------------------------------------------------------
    // 6. Global Marknadsdata (Daglig kurssynk & Valutakurser)
    // -------------------------------------------------------------------------
    'market_data' => [
        'google_sheets_csv_url' => '',       // Valfri publicerad Google Sheet CSV-URL för kurser
        'enable_yahoo_fallback' => true,
        'enable_ft_fallback'    => true,
        'benchmark_symbol'      => 'OMXSPI', // Jämförelseindex i portföljöversikten
        'http_timeout_seconds'  => 15,
    ],

    // -------------------------------------------------------------------------
    // 7. Lagring, Uppladdning & Cron-jobb
    // -------------------------------------------------------------------------
    'storage' => [
        'backups_path'           => dirname(__DIR__) . '/storage/backups',
        'logs_path'              => dirname(__DIR__) . '/storage/logs',
        'tmp_uploads_path'       => dirname(__DIR__) . '/storage/tmp_uploads',
        'backup_retention_weeks' => 12, // Veckovis .sql.gz-backup (/cron/backup_db.php)
        'tmp_upload_max_age_hrs' => 24, // Nattlig städning (/cron/cleanup_tmp_uploads.php)
        'max_upload_mb'          => 15,
    ],
];