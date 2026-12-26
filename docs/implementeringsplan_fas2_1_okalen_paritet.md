# Implementeringsplan Fas 2.1: Avancerad Investerings-AI & Okalen-paritet (v1.5)

> **Version:** v1.5 | **Senast uppdaterad:** 2026-12-26

Denna plan beskriver hur **Min Ekonomi** uppnår full funktionell paritet med referensprojektet **Okalen** (`C:\Users\jan\Projects\okalen-app`) inom investeringskärna, kurssynk, kvartalsrapportanalys, PDF-export, nyhetsbevakning, fredags-veckobrev, on-demand bolagsanalys, AI-chattkontext och UX — korrekt anpassat till Min Ekonomis multi-tenant-arkitektur (`family_id` / `TenantGuard`), delade/privata tillgångsmodell (`global_assets` + `family_assets`), 3-nivåers RBAC (`SYSTEM_ADMIN`, `FAMILY_ADMIN`, `FAMILY_MEMBER`), `CryptoService` och `PiiScrubber`.

> **Driftprinciper (ej förhandlingsbara):** Ren PHP 8.2+ med `0` `vendor/`-beroenden, Zero AI Math (`bcmath`/`DecimalMath` + MySQL `DECIMAL`), `family_id` alltid från serververifierad session, `PiiScrubber` före alla AI-anrop samt Miss Hosting `cgi-fcgi`-säkra cron-skript (`AGENTS.md`).

---

## 1. Syfte, Avgränsning & Exkluderingslista

### 1.1 Syfte
Att stegvis porta och härda de driftbeprövade funktionerna från Okalen in i Min Ekonomi utan att bryta befintlig v1.0-funktionalitet (`1.0.2`), så att familjens investeringsportfölj får samma analysdjup, automationsgrad och UX-kvalitet som Okalen — men fullt isolerat per familj i en multi-tenant-miljö.

### 1.2 Spikade arkitekturbeslut
1. **Lagring av publika bolagsrapporter:** Uppladdade kvartals- och årsrapporter lagras tenant-isolerat under:
   - `storage/reports/raw/<family_id>/<asset_id>/` (original-PDF/HTML/MD/TXT)
   - `storage/reports/generated/<family_id>/<asset_id>/` (genererad analys-PDF)
   - `storage/reports/backups/<family_id>/` (atomär JSON-backup före lättläst omskrivning)
   
   Samtliga mappar skyddas av `storage/reports/.htaccess` (`Require all denied` + Apache 2.2-fallback) och strikt `realpath()`-validering vid varje läsning/nedladdning. **Privata bank- och Avanza-importfiler raderas fortsatt omedelbart via `unlink()`.**
2. **MindStudio-konfiguration:** Separata App-ID-nycklar per funktion i `config/.env.php` (`mindstudio.report_app_id`, `mindstudio.news_app_id`, `mindstudio.entity_app_id`, `mindstudio.newsletter_app_id`) plus motsvarande workflow-nycklar — med automatisk fallback till `mindstudio.app_id` (och för `entity`/`newsletter` även via `news_app_id`), så både klonade separata Okalen-appar och en samlad MindStudio-app fungerar.
3. **Etappindelning:** Genomförandet delas upp i fyra oberoende testbara och deploybara delsteg (**Fas 2.1a–2.1d**), vardera med eget migrationsskript och CLI-verifiering (`tests/verify_phase2_1a.php` – `tests/verify_phase2_1d.php`), som kan driftsättas ett i taget utan att påverka v1.0.

### 1.3 Explicit exkluderingslista (portas EJ till Min Ekonomi)
Följande Okalen-specifika delar utesluts medvetet:

| Okalen-komponent | Orsak till exkludering |
| :--- | :--- |
| `board_meetings`, `BoardMeetingService`, `/api/admin/board-meetings.php`, `BOARD_MEETING`-preset | Specifikt för investeringsklubbens styrelsemöten och jämförelsedatum. |
| `Return_Excl_Tax_Pct`, `Return_Excl_Tax_Only_Pct`, `CORPORATE_TAX`, `COMPANY_EXPENSE`, `account_baseline_adjustments`, hårdkodade SHB-konton (`260 455 628` / `562 698 132`) | Klubb-/bolagsskatt- och andelsägarlogik är inte tillämplig för familjens ISK/KF/AF-ekonomi. |
| `HandelsbankenPdfImporter`, `HistoricalPerformanceImporter`, `SimplePdfTextExtractor` | Ersatta av Min Ekonomis universella tvåspårsimport (Fas 1.4.5 + v0.8.0) och `PdfTextExtractor`. |
| `MOCK_DATA`, `mock-data.js`, `mock-analysis-data.js` | Min Ekonomi kör 100 % live databas/API utan mockdata i frontend. |
| Google Apps Script-webhook (`scripts/google-sheets-price-sync.gs`, `/api/sync-prices.php`, `/api/active-tickers.php`, `/api/market-data/trigger-sync.php`) | Min Ekonomi synkar kurser direkt server-side i PHP via `PriceSyncService` + `/cron/sync_prices.php`. *(Däremot hämtar vi idéerna `AVANZA:<orderbookId>`-certifikatskurs, 90-dagars Yahoo-backfill och *Marknadsdatastatus*-panelen direkt in i PHP.)* |
| Composer / `PHPMailer`-stöd i `Mailer.php` | Min Ekonomi har `0` `vendor/`-beroenden (`AGENTS.md` #1) och använder enbart sin inbyggda native PHP SMTP-klient. |

---

## 2. Komplett Gap-analys (Okalen vs. Min Ekonomi)

### 2.1 Investeringskärna, Corporate Actions & Kurssynk

| Funktion / Förbättring | Okalen (driftläge) | Min Ekonomi v1.0.2 idag | Åtgärd & Delsteg |
| :--- | :--- | :--- | :--- |
| **5-stegs tillgångsstatus** | `ACTIVE`, `INDIRECT_HOLDING` (t.ex. Samsung KRW via SEK-certifikat), `WATCHLIST` (0 aktier; uppgraderas automatiskt till `ACTIVE` vid `BUY` på samma ISIN; `MEMBER` kan CRUD:a `WATCHLIST` utan transaktioner), `EXITED`, `DELISTED_FROZEN` (tvingar `0,00 kr` marknadsvärde istället för kostnadsbas-fallback). | Endast `is_active TINYINT(1)`. | **Fas 2.1a:** Lägg till `status ENUM(...)` på `family_assets` med backfill från `is_active` och full logik i `PortfolioOverviewService` & `AssetDetailService`. |
| **Certifikat ↔ Underliggande bolag (`underlying_asset_id`)** | Separerad från `parent_asset_id`; auto-detekterar `LONG` vs `INVERSE` (Bull/Bear via `detectCertificateDirection()`); visar länkade certifikat på bolagssidan, i veckobrev och AI-chatt utan dubbelräkning av NAV; skyddar `INDIRECT_HOLDING` medan kopplat certifikat är `ACTIVE`. | Saknas (`parent_asset_id` finns endast för historiska ISIN). | **Fas 2.1a:** Lägg till `underlying_asset_id` och `exposure_direction` på `family_assets` samt bidirektionell visning utan dubbelräkning. |
| **Härdning av `CorporateActionEngine`** | Isolerar dotterinstrument (`CORPORATE_ACTION_SUB`: UR/TR/BTU/BTA/TO) i egen kostnads-/volym-bucket tills konvertering/inlösen; `SUBSCRIPTION_PAYMENT_CASH` ökar aldrig volym även om Avanza fyller `Antal`; intradagsordning `Quantity > 0` före `Quantity < 0`; dust-tröskel `0.000001`. | Har grundläggande 20-beteendens GAV och `parent_asset_id`-splits. | **Fas 2.1a:** Porta bucket-isolering, `SUBSCRIPTION_PAYMENT_CASH`-spärr, intradagsordning, dust-tröskel och `WATCHLIST → ACTIVE`-uppgradering. |
| **Visuell `Parent_Asset_ID`-länkare** | `/api/assets/hierarchy.php` hittar okopplade dotterinstrument och troliga gamla split-ISIN med `suggestedParentId` + cykelskydd. | Saknar UI/API för manuell omkoppling av `parent_asset_id`. | **Fas 2.1a:** Implementera `/api/investments/hierarchy.php` + UI i `/admin`. |
| **Kurssynk-indikatorer & `52V`-spann** | Wilder's `RSI_14` (≥15 kursdagar), helgsäker `Change_1V_Pct` (`≤ T−7d`) och `Change_1M_Pct` (`≤ T−30d`) i `DecimalMath` lagrade i `daily_prices`, plus `52V`-spann. | Lagrar endast rå `close_price` utan RSI/1V/1M/52V. | **Fas 2.1a:** Utöka `daily_prices` och `PriceSyncService` med deterministiska indikatorberäkningar. |
| **`AVANZA:<orderbookId>` & dynamiska FX-valutor** | Stöder Avanza-certifikat via `https://www.avanza.se/_api/market-guide/certificate/{id}` (och historik via `price-chart/stock/{id}?timePeriod=three_months`) samt valfria 3-ställiga ISO-valutor (`KRW`, `CHF`, `JPY`, `AUD`, `PLN`). | `PriceSyncService::SYNC_CURRENCIES` hårdkodar 6 valutor (`USD, EUR, NOK, DKK, GBP, CAD`). Saknar Avanza-certifikatskurs. | **Fas 2.1a:** Hämta dynamiskt alla utländska valutor från `ACTIVE`/`WATCHLIST`/`INDIRECT_HOLDING` och lägg till `AVANZA:<orderbookId>`-hämtning + `/api/investments/market-status.php`. |

### 2.2 Kvartalsrapportanalys, Lättläst Omskrivning & PDF-export

| Funktion / Förbättring | Okalen (driftläge) | Min Ekonomi v1.0.2 idag | Åtgärd & Delsteg |
| :--- | :--- | :--- | :--- |
| **Textextraktion (PDF/HTML/MD/TXT)** | `ReportTextExtractor`: ren PHP `zlib`/`FlateDecode` inkl. PDF-v1.5 ObjStm/XRef-streams + HTML/MD/TXT. | Endast generell `PdfTextExtractor` för bankimport. | **Fas 2.1b:** Porta `ReportTextExtractor` till `src/Services/Reports/`. |
| **Rapportinläsning & lagring** | `ReportIngestionService`: SHA-256-dedup, persistent lagring för nedladdning/omanalys samt rå-JSON-import. | Saknas. | **Fas 2.1b:** Porta med tenant-isolerad lagring under `storage/reports/raw/<family_id>/<asset_id>/`. |
| **6-sektions AI-analys & sökprofil** | `ReportAnalysisService`: `1_sektor_och_bolagstyp` .. `6_teoretiska_varderingsscenarier`, sekventiell `previous_analysis_json`, normalisering av `bear_bedomning`/`bull_bedomning` → `Negativ`/`Positiv`, automatisk uppdatering av `search_profile_json`. | Saknas. | **Fas 2.1b:** Porta komplett med `family_id`-isolering, `PiiScrubber` och `AiUsageLogger`. |
| **Lättläst omskrivning (batch)** | `rewrite_reports.flow` med obligatorisk atomär JSON-backup + strikt `DecimalMath`-validering att `neg_min..pos_max` är oförändrade. | Saknas. | **Fas 2.1b:** Porta med backup under `storage/reports/backups/<family_id>/`. |
| **Pure-PHP PDF 1.4-export (ÅÄÖ)** | `ReportPdfGenerator` + `SimpleSwedishPdfWriter` (WinAnsi-mappning) + bulk-PDF-regenerering. | Saknas. | **Fas 2.1b:** Porta med lagring under `storage/reports/generated/<family_id>/<asset_id>/`. |
| **Finansiell ordlista** | `config/financial_glossary.json` + `FinancialGlossaryLoader` för klickbara/hoverbara termer i rapportläsaren. | Saknas. | **Fas 2.1b:** Kopiera `financial_glossary.json` och porta loadern. |

### 2.3 Entitetsupptäckt & Dagligt Nyhetssvep

| Funktion / Förbättring | Okalen (driftläge) | Min Ekonomi v1.0.2 idag | Åtgärd & Delsteg |
| :--- | :--- | :--- | :--- |
| **Automatisk entitetsupptäckt** | `EntityDiscoveryService` (`EntityDiscovery.flow`): upptäcker `key_persons`, `board_members`, `group_companies`, `macro_and_commodity_sensitivities` för `STOCK` vars profil saknas eller är `> 90` dagar gammal. | Saknas. | **Fas 2.1c:** Porta med tenant-isolerad uppdatering av `family_assets.search_profile_json`. |
| **Dagligt tvåstegs nyhetssvep** | `DailyNewsSweepService`: `ASSETS` i batchar om max 4 aktier + 1 `MACRO`-pass; konfigurerbara `news_search_sources`; 2 kvalitetsgrindar (brus-/platshållarfilter + maxålder `lookback_hours + 24h`); URL-normalisering + SHA-256-dedup; `asset_news_links` många-till-många. | Saknas. | **Fas 2.1c:** Porta med `family_id`-dedup (`UNIQUE(family_id, url_hash)`), opt-in familjeloop i `cron/daily_news.php`. |

### 2.4 Fredags-veckobrev & On-Demand Bolagsanalys

| Funktion / Förbättring | Okalen (driftläge) | Min Ekonomi v1.0.2 idag | Åtgärd & Delsteg |
| :--- | :--- | :--- | :--- |
| **Veckobrev (AI + Outlook-säker HTML)** | `WeeklyNewsletterService`: veckans 1V/1M/RSI/52V/värderingszon + 7-dagarsnyheter + föregående veckobrev; `quiet_week_carry_forward`; 100 % tabellbaserad HTML-mall med `&#9660;`-mätare (klampad 2–98 %, ingen `position:absolute`). | Saknas. | **Fas 2.1c:** Porta med per-familj `family_newsletter_settings` (ersätter global `newsletter_recipients.json`), `cron/weekly_newsletter.php` och SMTP via Min Ekonomis inbyggda `Mailer`. |
| **On-demand enskild bolagsanalys** | `/api/assets/refresh-analysis.php` (`single_asset_analysis.flow`): sparar `ON_DEMAND`-rad i `asset_analyses` och visar på bolagssidan när den är nyare än veckobrevet. | Saknas. | **Fas 2.1c:** Implementera `/api/investments/refresh-analysis.php` + *↻ Uppdatera analys*-knapp. |

### 2.5 AI-Chatt & Kontextkoppling

| Funktion / Förbättring | Okalen (driftläge) | Min Ekonomi v1.0.2 idag | Åtgärd & Delsteg |
| :--- | :--- | :--- | :--- |
| **Investeringsdjup i `ChatContextBuilder`** | Full portföljtabell med värderingsband (`Neg/Neutral/Pos` + aktiv zon), `RSI(14)`, `1V`/`1M`/`52V`, `WATCHLIST`/`INDIRECT_HOLDING`/`DELISTED_FROZEN`/exited samt fokuserat bolag (hel 6-sektionsrapport + 5 senaste nyheter + kopplade certifikat). | Skickar endast `top_holdings` med 5 fält (`name, asset_type, weight_pct, market_value_sek, unrealized_pnl_pct`). | **Fas 2.1d:** Berika `family_context_json` i befintlig `finance_chat` utan att bryta AES-256-GCM-krypteringen av `chat_messages`. |
| **Redigerbar AI-baskontext** | `ai_base_context.txt` (max 4 000 tecken) redigerbar i `/admin`. | Saknas. | **Fas 2.1d:** Lagra per familj i `family_newsletter_settings.ai_base_context` (MySQL, aldrig global fil) + `/api/admin/ai-context.php`. |
| **Chatt-UX (`chat.js`)** | GFM Markdown-tabeller (`| col |`), *"Kopiera svar"* & *"Kopiera hela chatten som Markdown"*, auto-växande `Shift+Enter`-textarea, inline `[[CHART:i]]`-placering, `stacked`/`horizontal`/`sort` i diagram, bolagskontext vid öppning. | Saknar tabellrendering, kopieringsknappar, `Shift+Enter` auto-grow, inline `[[CHART:i]]` och *"Fråga AI om detta bolag"*-koppling. | **Fas 2.1d:** Uppgradera `public/assets/chat.js` (IIFE) och lägg till kontextknapp på `/investments/asset/{id}`. |

### 2.6 Admin, Drift, Säkerhet & Frontend-UX

| Funktion / Förbättring | Okalen (driftläge) | Min Ekonomi v1.0.2 idag | Åtgärd & Delsteg |
| :--- | :--- | :--- | :--- |
| **MySQL `wait_timeout`-skydd** | `Database::reset()` före långa MindStudio-anrop (60–180 s) och `Database::reconnect()` efteråt förhindrar *"MySQL server has gone away"*. | Saknas i `src/Core/Database.php`. | **Fas 2.1a:** Lägg till `Database::reset()` och `Database::reconnect()`. |
| **MindStudio multi-step token-/modellutläsning & debug-logg** | Ackumulerar `tokensSent`/`tokensReceived` och `resolvedModelId` ur `thread.posts[*].chatMessage._debugInfo`; sparar `storage/logs/mindstudio_last_run.json`. | Enklare enkelstegs-tokenutläsning; ingen debug-snapshot. | **Fas 2.1a:** Porta `_debugInfo`-parsern och skriv PII-tvättad debug-dump via `PiiScrubber`. |
| **CSRF auto-heal i frontend** | `apiJsonFetch` hämtar ny CSRF-token från `/api/auth/me.php` och gör 1 retry vid 403 CSRF-mismatch (t.ex. roterad session i annan flik). | Saknar automatisk retry vid CSRF-fel. | **Fas 2.1a:** Lägg till i `apiFetch` i `public/assets/app.js`. |
| **AI-kostnadsvy per workflow** | Staplat 6-månadersdiagram över alla workflows inkl. `SYSTEM_CRON` (`user_id = NULL`). | Stödjer endast v1.0-workflows (`CATEGORIZE_TX`, `ANALYZE_IMPORT_FORMAT`, `EXTRACT_DOCUMENT_ROWS`, `FINANCE_CHAT`). | **Fas 2.1a/2.1d:** Utöka `AiUsageLogger`, `AiUsageService` och grafens färg-/etikettkarta med samtliga Fas 2.1-workflows. |
| **Gemensamma UX-komponenter** | `valuation-gauge.js` (3-zons/52V), interaktiv kursgraf (`GAV`, `MA50`/`MA200`, köp-/säljmarkörer, stegvisa värderingsband), 6-sektions rapportläsare, ordlistetooltips, tabellsortering/statusfilter, nyhetsremsa i portföljen, `/news`-vy, batch-UI för lättläst/bulk-PDF/entiteter/nyheter/veckobrev. | Enkel innehavstabell utan sortering/gauge, enkel area-kursgraf utan overlays, ingen `/news`-vy. | **Fas 2.1a–2.1d:** Portas etappvis i strikt Vanilla JS IIFE-mönster (0 ESM-import). |

---

## 3. Databas- & Migrationsplan

### 3.1 Multi-tenant-princip
- **Globala standardmallar + valfria familjetillägg (`family_id NULL`):** `sectors` och `kpi_definitions` tillåter `family_id NULL` för delade globala standardsektorer/KPI:er (hanteras av `SYSTEM_ADMIN`), medan en familj kan lägga till egna sektorer/KPI:er med sitt `family_id`.
- **Strikt tenant-isolerade tabeller (`family_id BIGINT UNSIGNED NOT NULL` + `ON DELETE CASCADE`):** Samtliga övriga 8 nya tabeller (`reports`, `report_files`, `news_search_sources`, `asset_news`, `asset_news_links`, `weekly_newsletters`, `asset_analyses`, `family_newsletter_settings`) kräver `family_id NOT NULL` enligt `AGENTS.md` #3.
- **SQLite-portabilitet (för CLI-tester):** Nya PHP-tjänster får **inte** använda MySQL-specifika funktioner som `FIELD()`, `DATE_SUB(NOW(), ...)` eller `DATE_FORMAT()`. Använd standard-SQL (`CASE WHEN ... THEN ... END`, PHP-beräknade ISO-tidsstämplar och `SUBSTR(col, 1, 7)`).

### 3.2 Nya tabeller (10 st: 37 → 47 tabeller)

| Tabell & Delsteg | Viktigaste kolumner & datatyper | Index / `UNIQUE` / FK |
| :--- | :--- | :--- |
| **`sectors`** *(2.1a)* | `id`, `family_id BIGINT UNSIGNED NULL`, `name VARCHAR(100)`, `description VARCHAR(255) NULL`, `is_active TINYINT(1) DEFAULT 1`, `sort_order INT DEFAULT 0` | `UNIQUE(family_id, name)`, FK `family_id → families(id) ON DELETE CASCADE` |
| **`kpi_definitions`** *(2.1a)* | `id`, `family_id BIGINT UNSIGNED NULL`, `sector_id BIGINT UNSIGNED`, `name VARCHAR(120)`, `unit VARCHAR(32)`, `extraction_hint VARCHAR(255)`, `sort_order INT DEFAULT 0` | FK `sector_id → sectors(id) ON DELETE CASCADE`, index `(family_id, sector_id)` |
| **`reports`** *(2.1b)* | `id`, `family_id NOT NULL`, `family_asset_id NOT NULL`, `prior_report_id NULL`, `year SMALLINT`, `quarter ENUM('Q1','Q2','Q3','Q4','FY')`, `valuation_currency CHAR(3)`, `neg_min`, `neg_max`, `neutral_min`, `neutral_max`, `pos_min`, `pos_max` (samtliga `DECIMAL(16,4) NULL`), `overall_signal ENUM('POSITIVE','NEUTRAL','NEGATIVE') NULL`, `ai_analysis_json LONGTEXT NULL`, `is_easyread TINYINT(1) DEFAULT 0`, `generated_analysis_pdf_path VARCHAR(255) NULL`, `created_by_user_id NULL`, `created_at`, `updated_at` | `UNIQUE(family_id, family_asset_id, year, quarter)`, index `(family_id, family_asset_id, year DESC, quarter DESC)`, FK `family_asset_id → family_assets(id)`, `prior_report_id → reports(id) ON DELETE SET NULL` |
| **`report_files`** *(2.1b)* | `id`, `family_id NOT NULL`, `report_id NOT NULL`, `original_filename VARCHAR(255)`, `file_type ENUM('PDF','HTML','MD','TXT','JSON')`, `mime_type VARCHAR(100)`, `stored_file_path VARCHAR(255)`, `file_sha256 CHAR(64)`, `extracted_text LONGTEXT NULL`, `uploaded_by_user_id NULL`, `uploaded_at` | `UNIQUE(family_id, file_sha256)`, FK `report_id → reports(id) ON DELETE CASCADE` |
| **`news_search_sources`** *(2.1c)* | `id`, `family_id NOT NULL`, `source_type ENUM('MANDATORY_URL','MACRO_TOPIC')`, `target_scope VARCHAR(32) DEFAULT 'GLOBAL'`, `label VARCHAR(160)`, `value_text VARCHAR(768)`, `note VARCHAR(255) NULL`, `is_active TINYINT(1) DEFAULT 1`, `created_at` | index `(family_id, source_type, is_active)`, FK `family_id → families(id) ON DELETE CASCADE` |
| **`asset_news`** *(2.1c)* | `id`, `family_id NOT NULL`, `url_hash CHAR(64)`, `source_url VARCHAR(768)`, `source_name VARCHAR(120)`, `headline VARCHAR(500)`, `category ENUM('Bolag','Makro','Sektor')`, `news_summary TEXT`, `impact_analysis TEXT`, `overall_sentiment ENUM('POSITIVE','NEUTRAL','NEGATIVE')`, `published_at DATETIME`, `fetched_at DATETIME` | `UNIQUE(family_id, url_hash)`, index `(family_id, published_at DESC)`, FK `family_id → families(id) ON DELETE CASCADE` |
| **`asset_news_links`** *(2.1c)* | `id`, `family_id NOT NULL`, `news_id NOT NULL`, `family_asset_id NULL`, `is_macro TINYINT(1) DEFAULT 0`, `matched_entity_or_term VARCHAR(160) NULL`, `asset_impact_sentiment ENUM('POSITIVE','NEUTRAL','NEGATIVE')`, `asset_impact_note TEXT NULL` | `UNIQUE(family_id, news_id, family_asset_id, is_macro)`, FK `news_id → asset_news(id) ON DELETE CASCADE`, `family_asset_id → family_assets(id) ON DELETE CASCADE` |
| **`weekly_newsletters`** *(2.1c)* | `id`, `family_id NOT NULL`, `year_week VARCHAR(10)`, `newsletter_date DATE`, `subject VARCHAR(255)`, `macro_sentiment ENUM('POSITIVE','NEUTRAL','NEGATIVE')`, `macro_summary TEXT`, `portfolio_return_1w DECIMAL(8,2) NULL`, `omxspi_return_1w DECIMAL(8,2) NULL`, `payload_json LONGTEXT`, `html_content LONGTEXT`, `sent_at DATETIME NULL`, `recipient_count INT DEFAULT 0`, `created_at` | `UNIQUE(family_id, year_week)`, FK `family_id → families(id) ON DELETE CASCADE` |
| **`asset_analyses`** *(2.1c)* | `id`, `family_id NOT NULL`, `family_asset_id NOT NULL`, `newsletter_id NULL`, `source ENUM('WEEKLY_NEWSLETTER','ON_DEMAND')`, `analysis_date DATE`, `year_week VARCHAR(10) NULL`, `sentiment ENUM('POSITIVE','NEUTRAL','NEGATIVE')`, `signal_strength VARCHAR(32) NULL`, `signal_direction VARCHAR(16) NULL`, `signal_label VARCHAR(80)`, `signal_arrow VARCHAR(8)`, `quiet_week_carry_forward TINYINT(1) DEFAULT 0`, `summary TEXT`, `metrics_json LONGTEXT NULL`, `created_at` | index `(family_id, family_asset_id, analysis_date DESC, id DESC)`, FK `family_asset_id → family_assets(id) ON DELETE CASCADE`, `newsletter_id → weekly_newsletters(id) ON DELETE SET NULL` |
| **`family_newsletter_settings`** *(2.1c)* | `family_id BIGINT UNSIGNED PRIMARY KEY`, `news_sweep_enabled TINYINT(1) DEFAULT 0`, `newsletter_enabled TINYINT(1) DEFAULT 0`, `recipient_mode ENUM('ALL_ACTIVE','SELECTED') DEFAULT 'ALL_ACTIVE'`, `recipient_user_ids_json TEXT NULL`, `ai_base_context TEXT NULL`, `updated_by_user_id NULL`, `updated_at` | FK `family_id → families(id) ON DELETE CASCADE` (ersätter globala `newsletter_recipients.json` & `ai_base_context.txt`) |

### 3.3 Ändringar i befintliga tabeller (idempotent `ALTER TABLE`)
1. **`family_assets`** *(2.1a)*:
   - `status ENUM('ACTIVE','INDIRECT_HOLDING','WATCHLIST','EXITED','DELISTED_FROZEN') NOT NULL DEFAULT 'ACTIVE'` (backfill: `is_active = 1 → 'ACTIVE'`, `0 → 'EXITED'`)
   - `underlying_asset_id BIGINT UNSIGNED NULL` (FK → `family_assets(id) ON DELETE SET NULL`)
   - `exposure_direction ENUM('LONG','INVERSE') NULL`
   - `sector_id BIGINT UNSIGNED NULL` (FK → `sectors(id) ON DELETE SET NULL`)
   - `search_profile_json LONGTEXT NULL` & `search_profile_updated_at DATETIME NULL`
   - `market_mic VARCHAR(16) NULL`, `country VARCHAR(64) NULL`, `price_symbol VARCHAR(64) NULL` (stöder `STO:BOL`, `NASDAQ:FLEX`, `005930.KS`, `AVANZA:947022`)
   - Sammansatt index `(family_id, status)`
2. **`daily_prices`** *(2.1a)*:
   - `rsi_14 DECIMAL(6,2) NULL`, `change_1v_pct DECIMAL(8,2) NULL`, `change_1m_pct DECIMAL(8,2) NULL`
3. **`ai_usage_logs`** *(2.1a)*:
   - Utöka `workflow_type` (ENUM/VARCHAR) med: `QUARTERLY_REPORT`, `REPORT_REWRITE`, `ENTITY_DISCOVERY`, `DAILY_NEWS_SWEEP`, `WEEKLY_NEWSLETTER`, `SINGLE_ASSET_ANALYSIS` *(behåll befintliga `CATEGORIZE_TX`, `ANALYZE_IMPORT_FORMAT`, `EXTRACT_DOCUMENT_ROWS`, `FINANCE_CHAT`)*; säkerställ att `user_id` tillåter `NULL` för `SYSTEM_CRON`.
4. **`chat_sessions`** *(2.1d)*:
   - `context_family_asset_id BIGINT UNSIGNED NULL` (FK → `family_assets(id) ON DELETE SET NULL`).

### 3.4 Seed-data (`database/seed.sql` + migrationsskript)
- **10 globala sektorer (`family_id = NULL`):** `Industri & Verkstad`, `Teknik & Mjukvara`, `Hälsovård & Läkemedel`, `Finans & Investmentbolag`, `Fastighet`, `Energi & Råvaror`, `Konsument & Handel`, `Telekom & Media`, `Försvar & Säkerhet`, `Övrigt` med ~30 KPI-definitioner inkl. `extraction_hint` (hämtade från Okalens `database/seed.sql`).
- **Default-mall för makroämnen:** Riksbanken/ECB/Fed, SEK-växelkurs, OMXSPI, råvaror/energi — initieras per familj via 1-klicksknapp i `/admin` (skrivs med familjens `family_id`).

---

## 4. MindStudio-katalog & API-kontrakt

### 4.1 Gemensam anropsstandard & Fallback-kedja
- Endpoint: `POST {api_base_url}/apps/run` med `includeBillingCost: true` och timeout `90–180 s`.
- Före varje anrop: `Database::reset()`. Efter svar/undantag: `Database::reconnect()`.
- Token-/modellutläsning: extrahera ackumulerade `tokensSent`, `tokensReceived` och `resolvedModelId` ur flerstegs `thread.posts[*].chatMessage._debugInfo`.
- Debug-loggning: skriv senaste svaret till `storage/logs/mindstudio_last_run.json` **endast efter `PiiScrubber`**.
- **Fallback-kedja för App-ID:**
  - `report_app_id` → `app_id`
  - `news_app_id` → `app_id`
  - `entity_app_id` → `news_app_id` → `app_id`
  - `newsletter_app_id` → `news_app_id` → `app_id`

### 4.2 Samtliga workflows (6 nya + 1 utökad)

| `workflow_type` | Config-nyckel & default `.flow` | Exakta inputvariabler | Förväntat JSON-svar |
| :--- | :--- | :--- | :--- |
| **`QUARTERLY_REPORT`** | `report_workflow` (`Main.flow`) | `company_name`, `ticker`, `asset_type`, `quarter_label`, `instrument_currency`, `target_kpis_json`, `previous_analysis_json`, `report_text` | 6 sektioner (`1_sektor_och_bolagstyp` .. `6_teoretiska_varderingsscenarier`) + valfri `search_profile` (`key_persons`, `board_members`, `group_companies`, `macro_and_commodity_sensitivities`). Legacy `bear_bedomning`/`bull_bedomning` normaliseras till `Negativ`/`Positiv`. |
| **`REPORT_REWRITE`** | `report_rewrite_workflow` (`rewrite_reports.flow`) | `existing_analysis_json` | Identisk 6-sektions-JSON; PHP validerar alla 6 sektioner + exakt oförändrade `neg_min..pos_max` via `DecimalMath`. |
| **`ENTITY_DISCOVERY`** | `entity_workflow` (`EntityDiscovery.flow`) | `company_name`, `ticker`, `isin`, `country` | `{ key_persons[], board_members[], group_companies[], macro_and_commodity_sensitivities[] }`. |
| **`DAILY_NEWS_SWEEP`** | `news_workflow` (`Main.flow`) | `sweep_mode` (`ASSETS` \| `MACRO`), `lookback_hours` (`"24"`–`"168"`), `reference_date`, `assets_batch_json` (max 4 aktier), `mandatory_urls_json`, `macro_topics_json` | Artikelarray med `source_url`, `headline`, `news_summary`, `impact_analysis`, `overall_sentiment`, `published_at`, `associated_assets[]`. |
| **`WEEKLY_NEWSLETTER`** | `newsletter_workflow` (`WeeklyNewsletter.flow`) | `week_label`, `portfolio_summary_json`, `assets_payload_json`, `previous_newsletter_json` | `{ macro_summary, macro_sentiment, asset_narratives[] }`. |
| **`SINGLE_ASSET_ANALYSIS`** | `single_asset_workflow` (`single_asset_analysis.flow`) | `asset_payload_json`, `previous_analysis_text` | `{ overall_sentiment, signal_strength, signal_direction, signal_label, signal_arrow, quiet_week_carry_forward, conclusion }`. |
| **`FINANCE_CHAT`** *(utökad v1.0)* | `finance_chat_workflow` (befintlig) | Befintliga variabler + utökad `family_context_json` (`investments` med värderingsband, RSI, 1V/1M/52V, statusar, `focused_asset` med 6-sektionsrapport + 5 nyheter + kopplade certifikat, samt `ai_base_context`). | Befintligt v1.0-chattkontrakt med inline `[[CHART:i]]`-stöd. |

### 4.3 `PiiScrubber`-krav
Samtliga variabler passerar `PiiScrubber` före HTTP-anrop. Personnummer, e-postadresser, bankkontonummer, clearingnummer, kortnummer, lånenummer och interna server-sökvägar får aldrig läcka till MindStudio. Publika bolagsnamn, tickers och ISIN-koder bevaras intakta.

### 4.4 Promptanpassning (Okalen → Min Ekonomi)

| Workflow / Mall | Okalen-formulering att ersätta | Ny Min Ekonomi-formulering |
| :--- | :--- | :--- |
| `QUARTERLY_REPORT` & `REPORT_REWRITE` | *"OKALEN AB"*, *"investeringsklubben"*, *"styrelsens beslutsunderlag"* | *"Min Ekonomi"*, *"familjeportföljen"*, *"familjens långsiktiga investeringsunderlag"* |
| `DAILY_NEWS_SWEEP` | *"påverkan på OKALEN AB:s innehav"* | *"påverkan på familjeportföljens innehav"* |
| `WEEKLY_NEWSLETTER` | *"OKALEN AB:s fredagsveckobrev"*, *"avkastning exkl. bolagsskatt & bolagskostnader"* | *"Min Ekonomis veckobrev"*, *"portföljens avkastning (1V / 1M)"* (ta bort klubb-/bolagsskattstext) |
| `SINGLE_ASSET_ANALYSIS` | *"klubbens position"* | *"familjens position"* |
| `FINANCE_CHAT` | *"styrelsen / klubbmedlemmarna"* | *"familjen / hushållet"* |
| HTML-mail & PDF-sidfot | *"OKALEN AB · Investeringsklubb"* | *"Min Ekonomi · Familjeekonomi & Investeringar"* |

---

## 5. Säkerhet, RBAC, Multi-Tenant-matris & Miss Hosting Cron

### 5.1 Behörighetsmatris per funktion/endpoint

| Funktion / Endpoint | `SYSTEM_ADMIN` | `FAMILY_ADMIN` | `FAMILY_MEMBER` |
| :--- | :---: | :---: | :---: |
| Läsa bolagsanalys, rapporter, PDF, nyheter, veckobrev, hierarchy, marknadsdatastatus (`GET`) | 403 *(utan aktiv familj)* | Ja *(egen familj)* | Ja *(egen familj)* |
| `WATCHLIST`-kandidat skapa/redigera/radera (`POST /api/investments/assets.php`) | 403 | Ja *(alla statusar)* | Endast `status='WATCHLIST'` & `0` transaktioner |
| Redigera `ACTIVE`/`INDIRECT`/`EXITED`/`DELISTED`, `underlying_asset_id`, `parent_asset_id` | 403 | Ja | 403 |
| Ladda upp kvartalsrapport, köra 6-sektions AI-analys, JSON-import, debug-payload | 403 | Ja | 403 *(skyddar AI-budget)* |
| Lättläst batch-omskrivning & bulk-PDF-regenerering | 403 | Ja | 403 |
| Globala sektorer/KPI:er (`family_id IS NULL`) | Ja *(CRUD)* | Läs | Läs |
| Egna familjesektorer/KPI:er, nyhetskällor, entitetssynk, manuell nyhetssvep, veckobrevsmottagare/utskick, AI-baskontext | 403 | Ja | 403 |
| On-demand bolagsanalys (`POST /api/investments/refresh-analysis.php`) | 403 | Ja | Ja *(spåras på medlemmens `user_id`)* |
| AI-chatt inkl. *"Fråga AI om detta bolag"* | 403 *(utan aktiv familj)* | Ja | Ja *(spåras på medlemmens `user_id`)* |

### 5.2 Filisolering (`storage/reports/`)
- Skyddsfil `storage/reports/.htaccess` blockerar all direkt webbåtkomst (`Require all denied` + Apache 2.2 fallback).
- Samtliga nedladdnings-endpoints (`/api/reports/download.php`, `/api/reports/download-pdf.php`) verifierar först `report.family_id === $ctx->familyId` i databasen och därefter att `realpath($fullPath)` ligger strikt innanför `realpath(Config::storagePath("reports/raw/{$familyId}"))` respektive `generated/{$familyId}` (skyddar mot både path traversal och cross-tenant läckage).

### 5.3 Miss Hosting `cgi-fcgi`-säker Cron-arkitektur (`AGENTS.md` #7)
Gäller `cron/daily_news.php` och `cron/weekly_newsletter.php`:
1. Blockera webbanrop med `if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST']))` — **aldrig** `PHP_SAPI !== 'cli'`.
2. Använd alltid `__DIR__` / `dirname(__DIR__)` för `require_once` och filvägar.
3. Icke-blockerande exklusiv `flock` i `storage/logs/<jobb>.lock`.
4. Skriv tidsstämplade rader (`[YYYY-MM-DD HH:MM:SS] ...`) till `STDOUT` vid OK och till `STDERR` (med `defined('STDERR') ? STDERR : fopen('php://stderr', 'wb')`) vid fel.
5. **Multi-tenant familjeloop:** Hämta endast familjer med `is_active = 1` och opt-in-flagga (`news_sweep_enabled = 1` resp. `newsletter_enabled = 1` i `family_newsletter_settings`). Exekvera varje familj i isolerad `try { ... } catch (\Throwable $e)` med `Database::reset()`/`reconnect()` runt MindStudio-anrop och logga kostnader med `family_id` och `user_id = NULL`. Ett fel i en familj får aldrig stoppa övriga familjer.

---

## 6. Detaljerad Etappplan (Delsteg 2.1a–2.1d)

> **Frontend-konvention:** Samtliga JavaScript-filer skrivs i Min Ekonomis strikta Vanilla JS IIFE-mönster (`window.MinEkonomi...`), **utan** ESM `import`/`export` och **utan** Node-byggsteg.

### Delsteg 2.1a — Databasgrund, Investeringskärna, Kurssynk-indikatorer & Tillgångsregister `[x] Levererad (v1.1.0)`
- **Status:** `[x]` Levererad 2026-12-26 (`tests/verify_phase2_1a.php`: 37/37 OK).
- **Mål:** Etablera stabil databas-, drift-, beräknings- och kurssynkgrund för alla efterföljande AI-moduler.
- **Databas & migrering:** `database/migrations/2026_12_26_phase2_1a_investment_core.sql` + uppdatering av `database/schema.sql` och `database/seed.sql` (`sectors`, `kpi_definitions` med 10 sektorer / ~30 KPI:er, `ALTER TABLE` på `family_assets`, `daily_prices`, `ai_usage_logs`).
- **Filkarta (Okalen → Min Ekonomi):**
  - `src/Core/Database.php` → lägg till `reset()` & `reconnect()`
  - `src/Services/AI/MindStudioClient.php` → multi-step `_debugInfo`-token/modellutläsning, per-funktion App-ID-fallback, `PiiScrubber`-skyddad `mindstudio_last_run.json`
  - `src/Services/AI/AiUsageLogger.php` & `AiUsageService.php` → stöd för samtliga Fas 2.1-workflows & `SYSTEM_CRON`
  - `src/Services/Import/CorporateActionEngine.php` → `src/Services/Investments/CorporateActionEngine.php` (`CORPORATE_ACTION_SUB`, `SUBSCRIPTION_PAYMENT_CASH`, intradagsordning, dust-tröskel `0.000001`, `WATCHLIST → ACTIVE`)
  - `src/Services/Portfolio/{PortfolioOverviewService,AssetDetailService}.php` → `src/Services/Investments/{PortfolioOverviewService,AssetDetailService}.php` (5-stegs status, `DELISTED_FROZEN = 0 kr`, `underlying_asset_id` + `LONG`/`INVERSE`, `52V`-spann)
  - `src/Services/MarketData/PriceSyncService.php` → `src/Services/Investments/PriceSyncService.php` (Wilder's `RSI_14`, helgsäker `1V`/`1M`, `AVANZA:<orderbookId>`, dynamiska FX-valutor)
  - `public/assets/app.js` → CSRF auto-heal (1 retry vid 403 CSRF-mismatch)
- **Nya/ändrade API-endpoints:** `/api/investments/{assets,hierarchy,market-status}.php`, `/api/admin/sectors.php` samt utökad `/api/investments/{overview,asset}.php`.
- **Frontend-ändringar:** Uppgraderad `/investments` (statusfilter, kolumnsortering, certifikatlänkar, *+ Ny köpkandidat*), utökad `/investments/asset/{id}` (asset-switcher, `1D/1V/1M/YTD/RSI`-pills, `GAV`/`MA50`/`MA200`/köp-säljmarkörer i grafen), ny flik *Investeringsregister & Sektorer* i `/admin` (tillgångs-CRUD, `Parent_Asset_ID`-länkare, Sektor/KPI, Marknadsdatastatus).
- **Acceptanskriterier:** `CORPORATE_ACTION_SUB` förvränger inte moderbolagets GAV; `DELISTED_FROZEN` ger exakt `0,00 kr`; `FAMILY_MEMBER` kan bara CRUD:a `WATCHLIST` med 0 transaktioner; `AVANZA:<id>` och dynamisk FX (`KRW`/`CHF`) synkas; Wilder's `RSI_14` kräver ≥15 kursdagar.
- **CLI-verifiering:** `tests/verify_phase2_1a.php`.

### Delsteg 2.1b — Kvartalsrapportanalys (6 sektioner), Lättläst Omskrivning & Pure-PHP PDF-export `[x] Levererad (v1.2.0)`
- **Status:** `[x]` Levererad 2026-12-26 (`tests/verify_phase2_1b.php`: 31/31 OK).
- **Mål:** Full rapportinläsning, 6-sektions AI-analys, värderingsband, lättläst omskrivning och svensk PDF 1.4-export.
- **Databas & migrering:** `database/migrations/2026_12_26_phase2_1b_reports.sql` (`reports`, `report_files`), `storage/reports/.htaccess`, `config/financial_glossary.json`.
- **Filkarta (Okalen → Min Ekonomi):**
  - `config/financial_glossary.json` → `config/financial_glossary.json`
  - `src/Services/Reports/{ReportTextExtractor,ReportIngestionService,ReportAnalysisService,ReportPdfGenerator,SimpleSwedishPdfWriter,FinancialGlossaryLoader,ReportIngestionException}.php` → `src/Services/Reports/` (multi-tenant-anpassade med `family_id`, `PiiScrubber`, `realpath()`-vakt & `Database::reset()/reconnect()`).
- **Nya API-endpoints (`/public/api/reports/`):** `upload.php`, `analyze.php`, `import-json.php`, `download.php`, `download-pdf.php`, `regenerate-all-pdfs.php`, `rewrite-easyread.php`, `debug-payload.php`.
- **Frontend-ändringar (IIFE):** Ny `public/assets/valuation-gauge.js` (`window.MinEkonomiValuationGauge`), ny `public/assets/report-viewer.js` (eller modul i `investments.js`) med 6-sektions rapportläsare, `financial_glossary`-tooltips, stegvisa värderingsband i kursgrafen (`latest`/`step`), uppladdnings-/JSON-importmodal, PDF-nedladdning samt adminsektioner för bulk-PDF-regenerering och batch-omskrivning till lättläst svenska (med progressindikator & avbryt).
- **Acceptanskriterier:** Uppladdad PDF/HTML/MD sparas tenant-isolerat och kan laddas ned igen; path traversal och cross-tenant nedladdning blockeras (403/404); legacy `bear_bedomning`/`bull_bedomning` normaliseras till `Negativ`/`Positiv`; lättläst omskrivning skapar backup och nekar ändrade `neg_min..pos_max`; PDF startar med `%PDF-1.4` och hanterar ÅÄÖ via WinAnsi.
- **CLI-verifiering:** `tests/verify_phase2_1b.php`.

### Delsteg 2.1c — Entitetsupptäckt, Dagligt Nyhetssvep, Fredags-veckobrev & On-Demand Analys `[x] Levererad (v1.3.0)`
- **Status:** `[x]` Levererad 2026-12-26 (`tests/verify_phase2_1c.php`: 34/34 OK).
- **Mål:** Automatisk bolags-/makrobevakning, fredags-veckobrev via e-post/arkiv och on-demand uppdatering av enskilda bolag.
- **Databas & migrering:** `database/migrations/2026_12_26_phase2_1c_news_newsletter.sql` (`news_search_sources`, `asset_news`, `asset_news_links`, `weekly_newsletters`, `asset_analyses`, `family_newsletter_settings`).
- **Filkarta (Okalen → Min Ekonomi):**
  - `src/Services/News/{EntityDiscoveryService,DailyNewsSweepService,WeeklyNewsletterService,NewsSweepException}.php` → `src/Services/News/` (multi-tenant, SQLite-portabel SQL, inbyggd `Mailer` utan PHPMailer).
  - `cron/{daily_news,weekly_newsletter}.php` → `cron/{daily_news,weekly_newsletter}.php` (`cgi-fcgi`-säkra med `flock`, opt-in familjeloop i `try/catch`).
- **Nya API-endpoints:** `/api/news/{feed,newsletters,newsletter-settings,refresh-entities,run-sweep,run-newsletter}.php`, `/api/admin/news-sources.php`, `/api/investments/refresh-analysis.php`.
- **Frontend-ändringar (IIFE):** Ny SPA-vy `/news` (`public/assets/news.js`, ny menyrad i `public/index.html` & route i `public/assets/app.js`) med flikarna *Alla nyheter & makro* (filter, sök, expand) och *Veckobrevsarkiv*; *Senaste analys*-kort + *↻ Uppdatera analys*-knapp på `/investments/asset/{id}`; nyhetsremsa i `/investments`; adminpaneler i `/admin` för nyhetskällor, entitetssynk, manuell nyhetssvep, veckobrevsmottagare, förhandsvisning och utskick.
- **Acceptanskriterier:** Brus-/platshållarfilter och datumgrind (`lookback_hours + 24h`) rensar ogiltiga artiklar; URL-dedup sker per familj; cron-fel i Familj A stoppar inte Familj B; veckobrevets HTML saknar `position:absolute`; nyare `ON_DEMAND`-analys prioriteras framför veckobrevet på bolagssidan.
- **CLI-verifiering:** `tests/verify_phase2_1c.php`.

### Delsteg 2.1d — AI-Chatt Djupkoppling, Familjens Baskontext & Slutlig UX-paritet `[x] Levererad (v2.0.0)`
- **Status:** `[x]` Levererad 2026-12-26 (`tests/verify_phase2_1d.php`: 18/18 OK). **Hela Fas 2.1 (Okalen-paritet) är nu komplett och markerar release Min Ekonomi v2.0.0.**
- **Mål:** Ge AI-chatten fullt djup i portföljfrågor (rapporter, värdering, nyheter, certifikat och familjepolicy) samt slutföra UX-pariteten.
- **Databas & migrering:** `database/migrations/2026_12_26_phase2_1d_chat_context.sql` (`chat_sessions.context_family_asset_id`).
- **Filkarta (Okalen → Min Ekonomi):**
  - `src/Services/Chat/ChatContextBuilder.php` → utöka `src/Services/AI/ChatContextBuilder.php` (värderingsband, RSI, 1V/1M/52V, `WATCHLIST`/`INDIRECT`/`DELISTED`, `focused_asset` med 6-sektionsrapport + 5 nyheter + kopplade certifikat, `ai_base_context`, allt genom `PiiScrubber`).
  - `src/Services/AI/ChatService.php` → stöd för `context_asset_id` (verifierat mot `family_id`).
  - `/api/admin/ai-context.php` → läs/spara `family_newsletter_settings.ai_base_context` (max 4 000 tecken).
  - `public/assets/chat.js` → GFM Markdown-tabeller, kopiera svar / hela chatten som Markdown, auto-växande `Shift+Enter`, inline `[[CHART:i]]`, `stacked`/`horizontal`/`sort` i diagram, bolagskontext-pill.
- **Frontend-ändringar (IIFE):** *"Fråga AI om detta bolag"*-knapp på `/investments/asset/{id}`, kompakt `valuation-gauge` i `/investments`-tabellen, redigerbar AI-baskontext i `/admin` samt uppdaterad AI-kostnadsgraf med alla Fas 2.1-workflows.
- **Acceptanskriterier:** 0 PII-läckage i berikad `family_context_json`; `context_asset_id` från annan familj avvisas; `ai_base_context` nekar `> 4 000` tecken; `chat.js` renderar GFM-tabeller XSS-säkert.
- **CLI-verifiering:** `tests/verify_phase2_1d.php`.

---

## 7. Drift- & Deploychecklista (Miss Hosting & MindStudio)

Följande manuella engångssteg utförs successivt när respektive delsteg implementeras och deployas:

1. **MindStudio-flöden (engångssteg):**
   - Klona/anpassa Okalens 6 flöden (`Main.flow` rapport, `rewrite_reports.flow`, `EntityDiscovery.flow`, `Main.flow` nyheter, `WeeklyNewsletter.flow`, `single_asset_analysis.flow`).
   - Byt ut klubb-/styrelse-/bolagsskattstexter enligt tabellen i avsnitt 4.4.
   - Kopiera App-ID:n (valfritt separata appar eller samma samlade app).
2. **Nya nycklar i `config/.env.php` på Miss Hosting:**
   ```php
   'mindstudio' => [
       // ... befintliga v1.0-nycklar behålls orörda ...
       'app_id'                  => 'BEFINTLIGT_APP_ID',
       'report_app_id'           => '', // valfri; fallback -> app_id
       'news_app_id'             => '', // valfri; fallback -> app_id
       'entity_app_id'           => '', // valfri; fallback -> news_app_id -> app_id
       'newsletter_app_id'       => '', // valfri; fallback -> news_app_id -> app_id
       // Single Source of Truth för samtliga MindStudio-workflows:
       'workflows' => [
           'categorize_batch'      => 'categorize_batch',
           'analyze_import_format' => 'analyze_import_format',
           'extract_document_rows' => 'extract_document_rows',
           'finance_chat'          => 'finance_chat',
           'quarterly_report'      => 'Main.flow',
           'report_rewrite'        => 'rewrite_reports.flow',
           'entity_discovery'      => 'EntityDiscovery.flow',
           'daily_news_sweep'      => 'Main.flow',
           'weekly_newsletter'     => 'WeeklyNewsletter.flow',
           'single_asset_analysis' => 'single_asset_analysis.flow',
       ],
   ],
   ```
3. **SQL-migreringar i phpMyAdmin (exakt körordning):**
   1. `database/migrations/2026_12_26_phase2_1a_investment_core.sql`
   2. `database/migrations/2026_12_26_phase2_1b_reports.sql`
   3. `database/migrations/2026_12_26_phase2_1c_news_newsletter.sql`
   4. `database/migrations/2026_12_26_phase2_1d_chat_context.sql`
4. **Kataloger & behörigheter (vid 2.1b):**
   - Skapa `storage/reports/{raw,generated,backups}` med skrivbehörighet för PHP och verifiera att `storage/reports/.htaccess` blockerar direkt webbåtkomst.
5. **Nya cPanel Cron Jobs (vid 2.1c — anpassade för `cgi-fcgi` enligt `AGENTS.md` #7):**
   ```cron
   # Dagligt nyhetssvep vardagar kl. 06:30 och 18:30
   30 6,18 * * 1-5 /usr/local/bin/php -q /home/<cpanel_user>/<appmapp>/cron/daily_news.php >> /home/<cpanel_user>/<appmapp>/storage/logs/cron_daily_news.log 2>&1

   # Fredags-veckobrev fredagar kl. 16:30
   30 16 * * 5 /usr/local/bin/php -q /home/<cpanel_user>/<appmapp>/cron/weekly_newsletter.php >> /home/<cpanel_user>/<appmapp>/storage/logs/cron_weekly_newsletter.log 2>&1
   ```

---

## Ändringshistorik

| Version | Datum | Ändring |
| :--- | :--- | :--- |
| v1.0 | 2026-12-26 | Ursprunglig detaljerad implementeringsplan för Fas 2.1 (Okalen-paritet, Delsteg 2.1a–2.1d) baserad på fullständig kodinventering och gap-analys. |
| v1.1 | 2026-12-26 | Markerade **Delsteg 2.1a** som levererad (`v1.1.0`, `tests/verify_phase2_1a.php` 37/37 OK). |
| v1.2 | 2026-12-26 | Konsoliderade `.env.php`-exemplet i avsnitt 7 så att samtliga MindStudio-workflows ligger under `mindstudio['workflows']` (Single Source of Truth) utan dubblerade toppnycklar. |
| v1.3 | 2026-12-26 | Markerade **Delsteg 2.1b** som levererad (`v1.2.0`, `tests/verify_phase2_1b.php` 31/31 OK). |
| v1.4 | 2026-12-26 | Markerade **Delsteg 2.1c** som levererad (`v1.3.0`, `tests/verify_phase2_1c.php` 34/34 OK). |
| v1.5 | 2026-12-26 | Markerade **Delsteg 2.1d** och hela **Fas 2.1 (Okalen-paritet)** som levererad (**Min Ekonomi v2.0.0**). |
