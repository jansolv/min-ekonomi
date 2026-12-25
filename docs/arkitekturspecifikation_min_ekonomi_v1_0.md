# Arkitekturspecifikation: Min Ekonomi (v1.16)

> **Version:** v1.16 | **Senast uppdaterad:** 2026-12-25

## 1. Arkitekturöversikt & Teknikstack
Applikationen bygger vidare på Okalens produktionsverifierade arkitektur för **Miss Hosting**, utökad med **multi-tenant-isolering**, **applikationskryptering (AES-256-GCM)** samt en komplett **budget-, transaktions- och balansräkningsmotor**.

* **Driftmiljö:** Miss Hosting cPanel (Apache/LiteSpeed, PHP 8.2+, MySQL 8.0 / MariaDB 10.6+, Cron, SMTP).
* **Backend:** Ren **PHP 8.2+ med 0 `vendor/`-beroenden** (inbyggd `openssl`, `hash_hkdf`, `hash_hmac`, `bcmath`, `ZipArchive`, `SimpleXML`, `zlib`, `curl`, `PDO`).
* **Frontend:** HTML5, **Tailwind CSS** (Nordisk Fintech-stil, `tabular-nums`, svensk tal-/datumformatering), Vanilla JS (SPA med rotrelativa sökvägar) och **ApexCharts.js**. Optimerad för PC (≥ 1280px) i Fas 1; separat mobilvy i Fas 2.
* **AI-lager:** MindStudio API v2 (cURL) för tre avgränsade uppgifter i Fas 1: (1) batchad transaktionskategorisering, (2) multimodal OCR/Vision för skärmdumpar och ostrukturerade PDF:er samt (3) interaktiv ekonomi- och portföljchatt.

```text
┌────────────────────────────────────────────────────────────────────────────┐
│  FRONTEND (PC-först ≥ 1280px, Fas 2 Mobilvy)                               │
│  HTML5 · Tailwind CSS · Vanilla JS (SPA) · ApexCharts.js · Slide-Over Chat │
└─────────────────────────────────────┬──────────────────────────────────────┘
                                      │ HTTPS + X-CSRF-Token + Session Cookie
                                      ▼
┌────────────────────────────────────────────────────────────────────────────┐
│  BACKEND (Miss Hosting — Ren PHP 8.2+, 0 vendor/)                          │
│                                                                            │
│  [Auth & RBAC]          Magic Link (Kontrollkod) · 3 Roller · Audit Log    │
│  [TenantGuard]          Låser family_id ur verifierad PHP-session          │
│  [CryptoService]        AES-256-GCM (HKDF per tenant) + HMAC Blind Index   │
│  [PiiScrubber]          Maskar kontonr/kortnr ur raw_row_json & AI-anrop   │
│                                                                            │
│  ┌─ INGESTION PIPELINE ──────────────┐  ┌─ DOMÄNMOTORER (Zero AI Math) ──┐ │
│  │ • ExcelSeedImporter (.xlsx/.xlsm) │  │ • BudgetAndForecastEngine      │ │
│  │ • SkandiabankenImporter           │  │ • CategorizationPipeline       │ │
│  │ • GenericBankCsvImporter          │  │ • TransferMatcher              │ │
│  │ • AvanzaImporter + AccountGate    │  │ • NetWorth & BalanceEngine     │ │
│  │ • VisionOcrStagingAdapter (AI)    │  │ • CorporateActionEngine (GAV)  │ │
│  │ • TempFileJanitor (omedelbar del) │  │ • ReconciliationEngine         │ │
│  └───────────────────────────────────┘  └────────────────────────────────┘ │
└──────────────────┬───────────────────────────────────┬─────────────────────┘
                   ▼                                   ▼
┌────────────────────────────────────┐  ┌────────────────────────────────────┐
│  MySQL 8.0+ / MariaDB (InnoDB)     │  │  EXTERNA TJÄNSTER                  │
│  • Multi-tenant (family_id)        │  │  • MindStudio API v2               │
│  • Krypterade kontonummer          │  │    - Batch-kategorisering          │
│  • Global marknadsdata (delad)     │  │    - Vision/OCR (Skärmdump/PDF)    │
│  • /storage/backups (ren PHP cron) │  │    - Ekonomi- & Portföljchatt      │
└────────────────────────────────────┘  │  • Google Sheets / Yahoo / FT      │
                                        │    - Daglig kurssynk & FX-kurser   │
                                        └────────────────────────────────────┘
```

---

## 2. Säkerhets-, Krypterings- & Multi-Tenant-arkitektur

### 2.1 Applikationskryptering (`CryptoService.php`)
Bankkontonummer, clearingnummer, kortnummer och lånenummer lagras **aldrig** i klartext i databasen:
1. **Nycklar utanför webbroten (`/config/.env.php`, `chmod 600`):**
   * `security.APP_ENC_ACTIVE_KEY_ID = 'v1'` (aktivt strängbaserat nyckel-ID vid nykryptering; byts till t.ex. `'v2'` vid nyckelrotation).
   * `security.APP_ENC_KEYS = ['v1' => 'base64:<32-bytes-base64>']` (karta med aktiva och historiska huvudnycklar för nyckelrotation).
   * `security.APP_BIDX_KEY = 'base64:<32-bytes-base64>'` (separat nyckel för Blind Index).
   * **Nyckelavkodning & validering:** `CryptoService.php` avkodar `base64:`-prefixet med strikt validering (`base64_decode($encoded, true)`) och verifierar att det avkodade binärvärdet är **exakt 32 bytes (256 bitar)** innan det används i `hash_hkdf`, `openssl_encrypt` och `hash_hmac` (samt stöder 64-teckens hex via `hex2bin` som fallback med samma 32-byteskrav). Ogiltig längd eller felaktig kodning kastar undantag direkt.
2. **Per-tenant nyckelhärledning & AAD:**
   * `tenantKey = hash_hkdf('sha256', $masterKey, 32, 'family-enc:' . $familyId)`
   * `openssl_encrypt($plaintext, 'aes-256-gcm', $tenantKey, OPENSSL_RAW_DATA, $iv, $tag, "family:$familyId:account")`
   * Lagras i formatet `<key_id>:<base64(iv || tag || ciphertext)>` (t.ex. `v1:...`), där `<key_id>` hämtas från `security.APP_ENC_ACTIVE_KEY_ID` vid kryptering och används för uppslag i `security.APP_ENC_KEYS` vid dekryptering. AAD binder chiffertexten kryptografiskt till rätt `family_id`.
3. **Blind Index för importmatchning:**
   * Kontonummer normaliseras (endast siffror, utan mellanslag/bindestreck/clearingprefix) och hashas med:
     `account_number_bidx = hash_hmac('sha256', "$familyId:$institution:$normalized", $bidxKey)`
   * Vid CSV/Excel-import matchar backend kontot mot `accounts.account_number_bidx` och `ignored_external_accounts.account_number_bidx` via index — helt utan att dekryptera andra konton.
4. **PII-tvätt (`PiiScrubber.php`) & Filradering:**
   * Rådata (`raw_row_json`), felloggar och AI-payloads tvättas alltid från kontonummer och kortnummer före lagring eller överföring.
   * Uppladdade källfiler sparas tillfälligt i `/storage/tmp_uploads/<uuid>.tmp` (skyddat med `.htaccess Require all denied`) och raderas omedelbart via `try ... finally { @unlink($tmpPath); }` (eller vid godkännande/avbryt i staging). En nattlig städ-cron raderar övergivna filer äldre än 24 timmar.

### 2.2 Multi-Tenant & 3-nivåers RBAC (`TenantGuard.php`, `Auth.php`)
* **Session & Tenant-kontext:** Efter Magic Link-inloggning lagras `user_id`, `is_system_admin`, `active_family_id` och `family_role` i serverns privata PHP-session (`/storage/sessions`, `chmod 700`).
* **Tvingande `family_id`:** Alla repositories tar emot ett `TenantContext`-objekt (skapat från sessionen, aldrig från klientens request-parametrar) och kräver `WHERE family_id = :family_id` i varje SQL-fråga.
* **Rollavgränsning:**
  * `SYSTEM_ADMIN` använder separata `/api/sysadmin/*`-endpoints för tenant-hantering, globala mallar och aggregerad AI-kostnad per familj.
  * `FAMILY_ADMIN` och `FAMILY_MEMBER` arbetar uteslutande inom sin egen `active_family_id`.

---

## 3. Databasmodell (Multi-Tenant MySQL, InnoDB, `utf8mb4`)

Databasen skiljer på **Globala delade tabeller** (marknadsdata, systemmallar) och **Tenant-isolerade tabeller** (samtliga har `family_id INT UNSIGNED NOT NULL` med FK till `families.id` och sammansatta index som inleds med `family_id`).

### 3.1 Tabellöversikt (34 kärntabeller i Fas 1)

| Domän | Tabeller | Centrala fält & ansvar |
| :--- | :--- | :--- |
| **1. Tenant, Auth & RBAC** *(7)* | `families`, `users`, `family_memberships`, `invitations`, `login_tokens`, `user_sessions`, `audit_logs` | `users.is_system_admin`, `family_memberships.role ENUM('FAMILY_ADMIN','FAMILY_MEMBER')`, inbjudningstokens (SHA-256), Magic Link med kontrollkod, sessionslogg och revisionsspår. |
| **2. Konton, Skulder & Filter** *(4)* | `accounts`, `ignored_external_accounts`, `account_balance_snapshots`, `reconciliation_checkpoints` | `accounts`: `account_category` (`LIQUID_BANK`, `CREDIT_CARD`, `INVESTMENT`, `RECEIVABLE`, `LIABILITY`, `MANUAL_ASSET`), `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `is_active`. `ignored_external_accounts`: `family_id`, `institution`, `account_number_bidx`, `label_masked` (pensionsfilter). |
| **3. Kategorier & Budget** *(4)* | `category_groups`, `categories`, `budget_versions`, `budget_lines` | `category_groups` (`flow_type`: `INCOME`, `EXPENSE`, `SAVING`, `INTERNAL_TRANSFER`, `REIMBURSABLE`, `DEBT_AMORTIZATION`); `categories`; `budget_versions` (`budget_year`, `version_no`, `effective_from_month`); `budget_lines` (`budget_version_id`, `category_id`, `month_no`, `amount_sek`). |
| **4. Banktransaktioner & Regler** *(5)* | `bank_transactions`, `transaction_splits`, `categorization_rules`, `ai_categorization_suggestions`, `transfer_links` | `bank_transactions`: `account_id`, `import_batch_id`, `booking_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash CHAR(64)`, `category_id`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `review_status`, `raw_row_json` (PII-tvättad). `categorization_rules`: `priority`, `match_type`, `pattern`, `account_id`, `min_amount`, `max_amount`, `month_mask`, `target_category_id`, `always_review`. |
| **5. Import & Staging** *(3)* | `import_batches`, `import_staging_rows`, `column_header_aliases` | Hanterar CSV, Excel, PDF, Excel Seed och AI-extraherade skärmdumpar; räknar `inserted_new`, `skipped_duplicates`, `skipped_ignored_accounts`, `quarantined_rows` och stödjer one-click rollback. |
| **6. Investeringar (Familj)** *(5)* | `family_assets`, `investment_transactions`, `position_snapshots`, `investment_performance_snapshots`, `transaction_type_mappings` | Okalens 20-beteendens modell (`parent_asset_id`, `canonical_behavior_code`, `row_hash`, `raw_row_json`) isolerad per `family_id` och kopplad till familjens inkluderade `accounts.id`. |
| **7. Global Marknadsdata & AI** *(6)* | `global_assets`, `daily_prices`, `fx_rates`, `ai_usage_logs`, `chat_sessions`, `chat_messages` | `global_assets`, `daily_prices` och `fx_rates` delas mellan alla familjer (1 kurssynk per ISIN/ticker). `ai_usage_logs` spårar kostnad i USD & SEK per `family_id`, `user_id` och `workflow_type`. |

*(I Fas 2 tillkommer Okalens tabeller för djupanalys och nyheter: `reports`, `report_files`, `asset_news`, `asset_news_links`, `weekly_newsletters` — samtliga med `family_id`.)*

---

## 4. Kärnmoduler & Dataflöden

### 4.1 Avanza Pre-Import Account Gate (`AvanzaAccountGate.php`)
1. Filen (`transaktioner.csv` eller `positioner.csv`) skannas i minnet efter unika kontoidentifierare (både numeriska kontonummer som `6328575` och textbaserade kontonamn utan siffror som `Mitt pensionsspar` / `Bilspar`).
2. Varje kontoidentifierare omvandlas via `CryptoService::buildAvanzaAccountBlindIndex()` till deterministiskt Blind Index: rena sifferkonton använder `family_id:Avanza:<siffror>`, medan textbaserade kontonamn normaliseras skiftläges- och blankstegsokänsligt med `family_id:Avanza:alias:<namn>`.
3. Konton som finns i `ignored_external_accounts` (t.ex. privata pensionskonton eller textnamnet `Mitt pensionsspar`) filtreras bort direkt i minnet — inga rader skrivs till DB.
4. Därefter matchas godkända familjekonton mot `accounts.account_number_bidx`, sparade alias-kopplingar i `column_header_aliases` (`source_profile = 'AVANZA_ACCOUNT_ALIAS'`) samt skiftlägesokänsligt mot aktiva Avanza-kontons `display_name`.
5. Om okända konton eller kontonamn hittas pausas importen i `STAGING` och UI visar en dialog där `FAMILY_ADMIN` väljer **Koppla till befintligt konto** (`LINK_EXISTING_ACCOUNT`), **Skapa nytt familjekonto** (`ADD_FAMILY_ACCOUNT`) eller **Ignorera permanent** (`IGNORE_PERMANENT`).
6. Godkända familjekonton körs genom `AvanzaCsvImporter` + `CorporateActionEngine` (med utökad täckning av Avanzas transaktionstyper inkl. `Prelskatt utdelning`, `Utbetalning aktielån`, `Värdepappersinsättning`, `Teckning likvid`, deduplicering, `FX=1.0`-karantän, GAV-beräkning från grunden och statusuppdatering).
7. **Prioritetsregel mot dubbelräkning (`PortfolioOverviewService` / `AccountService`):** Har ett `INVESTMENT`-konto importerade `investment_transactions` eller `position_snapshots`, används enbart importerad portföljdata (`kontantsaldo` beräknat deterministiskt från `0.00` i `CorporateActionEngine`, plus innehavens marknadsvärde) — äldre manuella `account_balance_snapshots` och `opening_balance_sek` överskuggas alltid och används endast som fallback innan någon Avanza-import har körts. Samtliga Avanza-batcher stödjer även transaktionell rollback via `POST /api/import/rollback.php`.
8. **Fonder (`Typ = FUND`), implicerad NAV & 0-kursspärr (`AvanzaPositionsImporter`, `PriceSyncService`, `PortfolioOverviewService`):** `positioner.csv` mappar `Typ`/`Marknad` (`FUND`, `STOCK`, `ETF`, `BOND`, `CERTIFICATE`) och trunkerar/rensar långa `Kortnamn`-värden säkert för fonder. Saknas `Kurs`-kolumn härleds NAV deterministiskt (`Marknadsvärde / Volym`) med `DecimalMath` och lagras som `AVANZA_POSITION` i `daily_prices`. Rader med `close_price <= 0` skrivs aldrig till och ignoreras alltid i värderingskedjan (`daily_prices > 0` om datum `>= snapshot_date` → `position_snapshots.market_value_sek` → äldre positiv kurs → anskaffningsvärde).

### 4.2 Hybrid 4-stegs Kategoriseringspipeline (`CategorizationPipeline.php`)
1. **Steg 1 — Intern överföring (`TransferMatcher`):** Matchar uttag/insättning mellan familjens konton (t.ex. Allkonto → Kreditkort eller Allkonto → Avanza) inom 0–3 bankdagar → `is_internal_transfer = 1`.
2. **Steg 2 — Statiska textregler:** Evaluerar familjens prioriterade regler i `categorization_rules` utan beloppsvillkor.
3. **Steg 3 — Kontextuella mönsterregler:** Evaluerar regler med `account_id`, `min_amount`/`max_amount` eller `month_mask`. För kända tvetydiga leverantörer (t.ex. *Ellevio* och *Fortum* i överlappszonen mellan *Hus - el* och *Nfj - el*) markeras `always_review = 1`.
4. **Steg 4 — Batchad AI-klassificering (`MindStudioClient` + `AiUsageLogger`):** Okategoriserade rader samt statiska `always_review = 1`-träffar tvättas från kontonummer, kortnummer, IBAN och svenska personnummer via `PiiScrubber` och skickas i grupper om max `categorize_batch_size` (30) transaktioner till `POST {api_base_url}/apps/run` med `workflow: 'categorize_batch'`, `includeBillingCost: true` och JSON-kodade variabler (`categories_json`, `examples_json`, `transactions_json` inkl. `always_review_hint`). Klienten kräver HTTP 200 och `success === true`, läser `result.categorization_result.suggestions` (med fallback för JSON-sträng/markdown-kodstängsel), validerar strikt att varje `tx_id` ingick i batchen och att `category_id` tillhör sessionens `family_id` i `categories`, samt loggar `$decoded['billingCost']` (omräknat till SEK via `fx_rates` eller `fallback_usd_sek_rate`) i `ai_usage_logs` (`workflow_type = 'CATEGORIZE_BATCH'`). Förslag sparas alltid i `ai_categorization_suggestions`; `confidence_pct >= auto_approve_confidence` (90) **och** ej `always_review_hint`/`always_review = 1` sätter `categorization_source = 'AI_AUTO'` / `review_status = 'APPROVED'` (`ACCEPTED`), annars `categorization_source = 'AI_PENDING'` / `review_status = 'NEEDS_REVIEW'` (`PENDING`). AI-fel loggas som `status = 'ERROR'` och returneras i `ai_error` utan att krascha importen.

### 4.3 Budgetrevidering & Helårsprognos (`BudgetAndForecastEngine.php`)
* För varje månad $m \in \{1..12\}$ väljs budgetbeloppet från den högsta `budget_versions.version_no` där `effective_from_month <= m`.
* Extraordinära poster (`is_extraordinary = 1`) exkluderas i standardvyn för *Budget vs. Utfall* och *Helårsprognos*, men inkluderas alltid i faktiska kontosaldon och kassaflöde.
* Alla summor, avvikelser, sparkvoter och prognoser beräknas med `bcmath` (0 AI-tokens).

### 4.4 Katalogstruktur på Miss Hosting
```text
/VERSION                      # Applikationens SemVer-version (Single Source of Truth, följer med FTPS-deploy)
/config/
  .env.php                    # DB, MindStudio, SMTP, APP_ENC_ACTIVE_KEY_ID, APP_ENC_KEYS, APP_BIDX_KEY (chmod 600)
  .env.example.php
/cron/
  .htaccess                   # Require all denied
  bootstrap_sysadmin.php      # Engångsskript (CLI/Cron) för att skapa första SYSTEM_ADMIN
  backup_db.php               # Veckovis ren PHP/PDO .sql.gz backup (12 veckor)
  cleanup_tmp_uploads.php     # Nattlig städning av temporära filer > 24h
/database/
  schema.sql                  # 34 tabeller (InnoDB, utf8mb4_unicode_ci, multi-tenant)
  seed.sql                    # 23 Avanza-mappningar, Skandiabanken/Avanza kolumnalias, OMXSPI
/public/                      # Webbrot
  .htaccess                   # SPA-routing + riktig 404 för saknade /api/ och /assets/ + skydd av dolda filer
  index.html
  /api/                       # REST-endpoints (health, auth/*, sysadmin/*, accounts/*, categories/*, family/*, import/*, budget/*)
    health.php
    /auth/                    # request-link, verify, me, logout, session-settings, accept-invite
    /sysadmin/                # families, invitations
    /accounts/                # index (CRUD 6 kontoklasser), snapshots (saldosnapshots & kontrollpunkter)
    /categories/              # index (GET med användningsstatistik/can_delete, POST/PATCH, DELETE permanent radering av oanvända poster, action=rollback_standard_template & svensk standardmall 13/43)
    /family/                  # members (familjemedlemmar & inbjudningar)
    /import/                  # excel-seed, reset-seed, bank (Skandiabanken/Generisk CSV/XLSX/text-PDF + kolumninspektion), avanza (transaktioner/positioner med Account Gate), avanza-gate (FAMILY_ADMIN beslut/avbryt), ignored-accounts (GET/DELETE), quarantine (rätta/importera eller avfärda), rollback (POST FAMILY_ADMIN + CSRF, bank + Avanza)
    /transactions/            # index (lista/filter + skrivskyddat INVESTMENT-läge för Avanza-konton + manuell pipeline-omkörning), recategorize (regelomkörning + dry_run + valfri AI), review (VERIFIED/MANUAL + skapa regel), split (CRUD transaction_splits med bcmath-validering), update (is_extraordinary + note)
    /rules/                   # index (CRUD categorization_rules inkl. kontextuella villkor)
    /budget/                  # index (matris & helårsprognos), revisions (v2+ & kopiera föregående år)
    /investments/             # overview (kontomatris, innehav & OMXSPI-serie), asset (detaljvy + parent_asset_id-historik), sync-prices (POST ADMIN + CSRF)
  /assets/                    # styles.css, app.js, sysadmin.js, budget.js, recategorize-modal.js, transactions.js, investments.js, import.js, admin.js
/cron/                        # bootstrap_sysadmin.php, backup_db.php, cleanup_tmp_uploads.php, sync_prices.php
/src/
  bootstrap.php
  /Core/                      # Config, AppVersion, Database, Auth, TenantContext, TenantGuard, CryptoService, PiiScrubber, Response, Mailer, DecimalMath
  /Services/
    /Accounts/                # AccountService (6 kontoklasser, kryptering, snapshots & avstämning)
    /Budget/                  # BudgetAndForecastEngine, CategoryService
    /Transactions/            # CategorizationPipeline, TransferMatcher, SplitService, TransactionService, RuleService
    /Import/                  # XlsxReader, ExcelSeedImporter, BankRowNormalizer, SkandiabankenImporter, GenericBankCsvImporter, BankImportService, AvanzaAccountGate, AvanzaCsvImporter, AvanzaPositionsImporter, VisionOcrStagingAdapter
    /Investments/             # CorporateActionEngine, PriceSyncService, PortfolioOverviewService
    /Chat/                    # ChatContextBuilder, ChatService
    /AI/                      # MindStudioClient, AiUsageLogger
/storage/                     # Samtliga undermappar skyddade med .htaccess Require all denied
  /backups/
  /logs/
  /sessions/                  # chmod 700
  /tmp_uploads/               # Temporära uppladdningar (raderas omedelbart efter import)
/tests/
  verify_phase1_1.php         # CLI-verifiering av CryptoService, PiiScrubber, DecimalMath, AppVersion & TenantContext
  verify_phase1_2.php         # CLI-verifiering av kontokryptering, standardmall, BudgetAndForecastEngine & ExcelSeedImporter
  verify_phase1_3.php         # CLI-verifiering av Bankimport, Intra_Day_Sequence, Row_Hash, Karantän, Rollback, TransferMatcher, 4-stegs CategorizationPipeline & SplitService
  verify_phase1_4.php         # CLI-verifiering av AvanzaAccountGate, AvanzaCsvImporter, AvanzaPositionsImporter, CorporateActionEngine, PriceSyncService & PortfolioOverviewService
```

### 4.5 Cron-konvention på Miss Hosting (cPanel)
På Miss Hosting exekveras schemalagda jobb via cPanel Cron med:
```bash
/usr/local/bin/php -q <appmapp>/cron/<skript>.php >> <appmapp>/storage/logs/cron_<namn>.log 2>&1
```
Eftersom `/usr/local/bin/php -q` kan köra under `PHP_SAPI = 'cgi-fcgi'` och med hemkatalogen som `getcwd()` följer samtliga skript i `/cron/` (inkl. framtida jobb i Fas 1.4 och Fas 2.1) följande konvention:
1. **Webbblockering utan `cli`-låsning:** Blockerar HTTP-anrop med `if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST']))` (samt `.htaccess Require all denied` i `/cron/`), så både `cli` och `cgi-fcgi` från cPanel Cron fungerar. Även `src/bootstrap.php` använder samma kontroll för att inte aktivera webb-JSON-felhanterare vid cron-körning.
2. **Absoluta filvägar:** Alla `require_once` och filsökvägar byggs från `__DIR__` / `dirname(__DIR__)` — aldrig relativa sökvägar mot `getcwd()`.
3. **Ren loggning för `>> ... 2>&1`:** Tidsstämplade statusrader (`[YYYY-MM-DD HH:MM:SS] ...`) skrivs till `STDOUT` vid lyckad körning och till `STDERR` (via `STDERR` i `cli` och `php://stderr` i `cgi-fcgi`) vid fel.

### 4.6 Versionshantering (`VERSION` & `AppVersion.php`)
* Filen `/VERSION` i projektroten är *Single Source of Truth* för applikationens SemVer-nummer (`MAJOR.MINOR.PATCH`) och synkas automatiskt till Miss Hosting via FTPS-deploy.
* `AppVersion::current()` läser och validerar `/VERSION` (fallback `0.0.0-dev`). Versionsnumret exponeras i `GET /api/health.php` och `GET /api/auth/me.php` så frontend visar aktuell version i sidomeny, inloggningsvy och `/sysadmin` utan extra anrop.

---

## Ändringshistorik

| Version | Datum | Ändring |
| :--- | :--- | :--- |
| v1.0 | 2026-12-15 | Ursprunglig arkitekturspecifikation, uppdaterad med `base64:`-nyckelformat, 34-tabellers schema och Miss Hosting cPanel Cron-konvention (`cgi-fcgi`). |
| v1.1 | 2026-12-15 | Införde applikationsversionshantering (`VERSION`, `AppVersion.php`, exponering i `/api/health.php` och `/api/auth/me.php`) samt standardiserad dokumentversionshantering. |
| v1.2 | 2026-12-15 | Dokumenterade Fas 1.2-moduler och endpoints (`AccountService`, `CategoryService`, `XlsxReader`, `ExcelSeedImporter`, `BudgetAndForecastEngine`, `/api/{accounts,categories,family,import,budget}/*` samt `tests/verify_phase1_2.php`). |
| v1.3 | 2026-12-15 | Skärpte `XlsxReader`/`ExcelSeedImporter` till strikt kolumnbokstavsmappning (`r`-attribut), låsta kolumner för `Hjälp data` (E/F, H/I) och `Inmatning budget` (A–P) samt säker rensningsåtgärd i `/api/import/excel-seed.php`. |
| v1.4 | 2026-12-15 | Utökade `XlsxReader` för samtliga XML-celltyper (`s`, `str`, `inlineStr`, `b`, `n`/`<f>+<v>`), Strict/Transitional OOXML och normalisering av `xl/worksheets/sheet*.xml`-sökvägar; inkluderade 0-kr-rader i `Inmatning budget`, återaktivering av arkiverade kategorier och utökad importdiagnostik. |
| v1.5 | 2026-12-15 | Lade till stöd i `ExcelSeedImporter` för fliken `Budget inkomster` (rad 3+, kolumn A & D–O) och automatisk borttagning/deduplicering av samlingsraden `Intäkter / Lön` för att undvika dubbelräkning. |
| v1.6 | 2026-12-15 | Bytte budgetkällan i `ExcelSeedImporter` från ofullständiga `Inmatning budget` till `Budget utgifter` (block + `Summa:`/fallback, D–O), `Budget inkomster` (A, D–O), `Budget Diagram` (huvudkategorier) och `Avstämning!C1` (+ valfritt `target_year` i `/api/import/excel-seed.php`) med kontrollerade årssummor i importkvittot. |
| v1.7 | 2026-12-15 | Lade till skyddad reset-endpoint `POST /api/import/reset-seed.php` (`ExcelSeedImporter::resetSeedData()` i FK-ordning med transaktionsspärr) samt global dubblettspärr på `(family_id, LOWER(TRIM(name)))`, normalisering av `Studiellån` → `Studielån`, ersättning av `budget_lines` per målversion/år och alias-mappning av sammanslagna kategorinamn. |
| v1.8 | 2026-12-15 | Dokumenterade Fas 1.3-moduler (`BankRowNormalizer`, `SkandiabankenImporter`, `GenericBankCsvImporter`, `BankImportService`, `TransferMatcher`, `CategorizationPipeline`, `SplitService`, `TransactionService`, `RuleService`, `MindStudioClient`, `AiUsageLogger`), endpoints under `/api/{import,transactions,rules}/*` samt `tests/verify_phase1_3.php`. |
| v1.9 | 2026-12-15 | Härdade `XlsxReader`, `SkandiabankenImporter`, `GenericBankCsvImporter` och `BankRowNormalizer` för Skandiabankens exporterade `.xlsx`-format (`x:`-prefixat SpreadsheetML-namespace, saknad `sharedStrings.xml`, `t="str"`-celler, `/xl/worksheets/sheet1.xml`-relationer, rubrikrad 4 med `Bokf. datum`, kontonummer från rad 1 via Blind Index samt både svenska och råa XML-decimaler). |
| v1.10 | 2026-12-15 | Lade till omkörning av kategoriseringsregler på befintliga transaktioner via `CategorizationPipeline::reprocessTransactions()` (stöd för `include_manual`, `account_id`, `date_from`/`date_to`, `rule_id`, `dry_run`, `run_ai = false` som standard och strikt skydd av `transaction_splits`), endpointen `POST /api/transactions/recategorize.php` samt delade frontend-modalen `recategorize-modal.js`. |
| v1.11 | 2026-12-15 | Dokumenterade Fas 1.4-moduler (`AvanzaAccountGate`, `AvanzaCsvImporter`, `AvanzaPositionsImporter`, `CorporateActionEngine`, `PriceSyncService`, `PortfolioOverviewService`), `/cron/sync_prices.php`, API-endpoints under `/api/import/{avanza,avanza-gate,ignored-accounts}.php` och `/api/investments/*`, `investments.js` samt `tests/verify_phase1_4.php`. |
| v1.12 | 2026-12-15 | Utökade `CryptoService` (`buildAvanzaAccountBlindIndex`, `formatAvanzaAccountLabel`), `AvanzaAccountGate` och `AvanzaCsvImporter` för textbaserade Avanza-kontonamn i CSV, `LINK_EXISTING_ACCOUNT`-koppling via `column_header_aliases` (`AVANZA_ACCOUNT_ALIAS`) samt full täckning av Avanzas svenska transaktionstyper. |
| v1.13 | 2026-12-15 | Införde prioritetsregel i `PortfolioOverviewService` och `AccountService` (samt ren `0.00`-initiering i `CorporateActionEngine`) som förhindrar dubbelräkning mellan manuella saldosnapshots och Avanza-import, stöd för Avanza-rollback i `BankImportService`/`rollback.php` samt skrivskyddat `INVESTMENT`-läge i `TransactionService`/`transactions.js`. |
| v1.14 | 2026-12-15 | Säkrat fondimport (`Typ = FUND`) i `AvanzaPositionsImporter` med `Kortnamn`-skydd och implicerad NAV-beräkning (`AVANZA_POSITION`), FT NAV-prioritet för fonder i `PriceSyncService` samt strikt `close_price > 0`-spärr och fallback-kedja i `PortfolioOverviewService` och `CorporateActionEngine`. |
| v1.15 | 2026-12-15 | Utökat `CategoryService` och `/api/categories/index.php` med användningsräknare (`can_delete`), permanent `DELETE`-radering med 409-spärr mot kopplade poster, transaktionell `rollbackStandardTemplate()` samt bekräftelsedialoger i `admin.js`. |
| v1.16 | 2026-12-25 | Kopplat `MindStudioClient`, `AiUsageLogger`, `CategorizationPipeline` och `config/.env.example.php` mot verifierat MindStudio API v2-flöde (`POST /apps/run`, `workflow = 'categorize_batch'`, `includeBillingCost = true`, JSON-kodade variabler inkl. `always_review_hint`, strikt HTTP 200/`success === true`, `result.categorization_result`-parsning med sträng-fallback, `billingCost`-parsning, strikt `tx_id`/`family_id`-validering, `auto_approve_confidence = 90` och icke-kraschande felhantering) samt utökat `PiiScrubber` med maskning av svenska personnummer. |