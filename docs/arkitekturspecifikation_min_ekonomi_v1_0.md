# Arkitekturspecifikation: Min Ekonomi (v1.32)

> **Version:** v1.32 | **Senast uppdaterad:** 2026-12-26

## 1. Arkitekturöversikt & Teknikstack
Applikationen bygger vidare på Okalens produktionsverifierade arkitektur för **Miss Hosting**, utökad med **multi-tenant-isolering**, **applikationskryptering (AES-256-GCM)** samt en komplett **budget-, transaktions- och balansräkningsmotor**.

* **Driftmiljö:** Miss Hosting cPanel (Apache/LiteSpeed, PHP 8.2+, MySQL 8.0 / MariaDB 10.6+, Cron, SMTP).
* **Backend:** Ren **PHP 8.2+ med 0 `vendor/`-beroenden** (inbyggd `openssl`, `hash_hkdf`, `hash_hmac`, `bcmath`, `ZipArchive`, `SimpleXML`, `zlib`, `curl`, `PDO`).
* **Frontend:** HTML5, **Tailwind CSS** (Nordisk Fintech-stil, `tabular-nums`, svensk tal-/datumformatering), Vanilla JS (SPA med rotrelativa sökvägar) och **ApexCharts.js**. Optimerad för PC (≥ 1280px) i Fas 1; separat mobilvy i Fas 2.
* **AI-lager:** MindStudio API v2 (cURL) för fyra avgränsade uppgifter i Fas 1: (1) batchad transaktionskategorisering (`categorize_batch`), (2) självlärande importformatanalys vid nytt eller ändrat tabellformat (`analyze_import_format`, Spår 1), (3) AI-dokumentextraktion för PDF-dokument och skärmdumpar (`extract_document_rows`, Spår 2 med deterministisk `bcmath`-saldokontroll) samt (4) interaktiv ekonomi- och portföljchatt (`finance_chat`, Fas 1.5).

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
│  │ • TabularFileExtractor (1.4.5)    │  │ • BudgetAndForecastEngine      │ │
│  │ • ImportProfileMatcher (1.4.5)    │  │ • CategorizationPipeline       │ │
│  │ • ImportFormatAnalyzer (AI 1.4.5) │  │ • TransferMatcher              │ │
│  │ • UniversalImportGate (1.4.5)     │  │ • NetWorth & BalanceEngine     │ │
│  │ • CanonicalImportDispatcher       │  │ • CorporateActionEngine (GAV)  │ │
│  │ • Skandia / Avanza / Balance Svc  │  │ • ReconciliationEngine         │ │
│  │ • VisionOcrStagingAdapter (AI)    │  │ • ExcelSeedImporter (.xlsx)    │ │
│  │ • TempFileJanitor (omedelbar del) │  └────────────────────────────────┘ │
│  └───────────────────────────────────┘                                     │
└──────────────────┬───────────────────────────────────┬─────────────────────┘
                   ▼                                   ▼
┌────────────────────────────────────┐  ┌────────────────────────────────────┐
│  MySQL 8.0+ / MariaDB (InnoDB)     │  │  EXTERNA TJÄNSTER                  │
│  • Multi-tenant (family_id)        │  │  • MindStudio API v2               │
│  • Krypterade kontonummer          │  │    - Batch-kategorisering          │
│  • Formatprofiler & staging (1.4.5)│  │    - Formatanalys (1.4.5)          │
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
   * Vid CSV/Excel-import matchar backend kontot mot `accounts.account_number_bidx`, `account_import_aliases.alias_bidx` *(Fas 1.4.5)* och `ignored_external_accounts.account_number_bidx` via index — helt utan att dekryptera andra konton.
   * **Generalisering i Fas 1.4.5:** `CryptoService::buildAvanzaAccountBlindIndex()` generaliseras till källoberoende `CryptoService::buildSourceAccountBlindIndex(int $familyId, string $sourceKey, string $rawIdentifier): string` (fullt bakåtkompatibel med befintliga Skandiabanken- och Avanza-hashar så ingen migrering av existerande Blind Index krävs).
4. **PII-tvätt (`PiiScrubber.php`) & Filradering:**
   * Rådata (`raw_row_json`), felloggar och AI-payloads tvättas alltid från kontonummer, kortnummer, IBAN och svenska personnummer före lagring eller överföring.
   * **Typade platshållare för formatanalys *(Fas 1.4.5)*:** Inför anrop till MindStudio `analyze_import_format` ersätter en utökad `PiiScrubber`-funktion kontonummer, kortnummer, IBAN och personnummer med stabila typade platshållare (`<ACCOUNT_NO_1>`, `<CARD_NO_1>`, `<IBAN_1>`, `<SSN_1>`) så att AI ser *var* kontoidentifieraren finns i filstrukturen utan att någonsin se rådata.
   * Uppladdade källfiler sparas tillfälligt i `/storage/tmp_uploads/<uuid>.tmp` (skyddat med `.htaccess Require all denied`) och raderas omedelbart via `try ... finally { @unlink($tmpPath); }` — **även** när importen pausas i `UniversalImportGate`. Pausad staging-data lagras istället krypterad per tenant med AES-256-GCM i `import_staging_sessions.payload_enc` (TTL 24 timmar). En nattlig städ-cron raderar övergivna temporära filer och utgångna staging-sessioner.

### 2.2 Multi-Tenant & 3-nivåers RBAC (`TenantGuard.php`, `Auth.php`)
* **Session & Tenant-kontext:** Efter Magic Link-inloggning lagras `user_id`, `is_system_admin`, `active_family_id` och `family_role` i serverns privata PHP-session (`/storage/sessions`, `chmod 700`).
* **Tvingande `family_id`:** Alla repositories tar emot ett `TenantContext`-objekt (skapat från sessionen, aldrig från klientens request-parametrar) och kräver `WHERE family_id = :family_id` i varje SQL-fråga.
* **Rollavgränsning:**
  * `SYSTEM_ADMIN` använder separata `/api/sysadmin/*`-endpoints för tenant-hantering, globala mallar och aggregerad AI-kostnad per familj.
  * `FAMILY_ADMIN` och `FAMILY_MEMBER` arbetar uteslutande inom sin egen `active_family_id`.

---

## 3. Databasmodell (Multi-Tenant MySQL, InnoDB, `utf8mb4`)

Databasen skiljer på **Globala delade tabeller** (marknadsdata, systemmallar) och **Tenant-isolerade tabeller** (samtliga har `family_id INT UNSIGNED NOT NULL` med FK till `families.id` och sammansatta index som inleds med `family_id`).

### 3.1 Tabellöversikt (37 kärntabeller i Fas 1 — samtliga levererade t.o.m. Fas 1.4.5)

| Domän | Tabeller | Centrala fält & ansvar |
| :--- | :--- | :--- |
| **1. Tenant, Auth & RBAC** *(7)* | `families`, `users`, `family_memberships`, `invitations`, `login_tokens`, `user_sessions`, `audit_logs` | `users.is_system_admin`, `family_memberships.role ENUM('FAMILY_ADMIN','FAMILY_MEMBER')`, inbjudningstokens (SHA-256), Magic Link med kontrollkod, sessionslogg och revisionsspår. |
| **2. Konton, Skulder & Filter** *(5)* | `accounts`, `account_import_aliases` *(1.4.5)*, `ignored_external_accounts`, `account_balance_snapshots`, `reconciliation_checkpoints` | `accounts`: `account_category` (`LIQUID_BANK`, `CREDIT_CARD`, `INVESTMENT`, `RECEIVABLE`, `LIABILITY`, `MANUAL_ASSET`), `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `is_active`. `account_import_aliases`: `id`, `family_id`, `account_id`, `source_name`, `alias_bidx CHAR(64)`, `alias_label_masked`, `created_at` (multi-format-matchning utan klartext). `ignored_external_accounts`: `family_id`, `source_name` (generell för valfri bank/mäklare; bakåtkompatibel med Avanza), `account_number_bidx`, `label_masked` (pensionsfilter). |
| **3. Kategorier & Budget** *(4)* | `category_groups`, `categories`, `budget_versions`, `budget_lines` | `category_groups` (`flow_type`: `INCOME`, `EXPENSE`, `SAVING`, `INTERNAL_TRANSFER`, `REIMBURSABLE`, `DEBT_AMORTIZATION`); `categories`; `budget_versions` (`budget_year`, `version_no`, `effective_from_month`); `budget_lines` (`budget_version_id`, `category_id`, `month_no`, `amount_sek`). |
| **4. Banktransaktioner & Regler** *(5)* | `bank_transactions`, `transaction_splits`, `categorization_rules`, `ai_categorization_suggestions`, `transfer_links` | `bank_transactions`: `account_id`, `import_batch_id`, `booking_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash CHAR(64)`, `category_id`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `review_status`, `raw_row_json` (PII-tvättad). `categorization_rules`: `priority`, `match_type`, `pattern`, `account_id`, `min_amount`, `max_amount`, `month_mask`, `target_category_id`, `always_review`. |
| **5. Import & Staging** *(5)* | `import_batches`, `import_staging_rows`, `column_header_aliases`, `import_profiles` *(1.4.5)*, `import_staging_sessions` *(1.4.5)* | `import_batches` innehåller `import_profile_id` (`INT UNSIGNED NULL`, FK till `import_profiles.id`) samt stöd i `source_type` för `ACCOUNT_BALANCES`, `UNIVERSAL_IMPORT`, `AI_DOCUMENT` och `VISION_OCR` (samt rollback i `BankImportService::rollbackBatch()`). `import_profiles`: `id`, `family_id` (`NULL` = global systemmall), `source_name`, `file_kind` (`ENUM('CSV','XLSX','PDF_TEXT','OCR_VISION')`), `target_domain`, `format_fingerprint CHAR(64)`, `profile_json`, `default_account_id NULL`, `is_verified TINYINT(1)`. `import_staging_sessions`: `file_kind` (`ENUM('CSV','XLSX','PDF_TEXT','PDF_AI','OCR_VISION')`), `proposed_profile_json`, `payload_enc MEDIUMTEXT` (AES-256-GCM via `CryptoService`), `gate_reasons_json`, `status`, `expires_at` (24 h TTL). |
| **6. Investeringar (Familj)** *(5)* | `family_assets`, `investment_transactions`, `position_snapshots`, `investment_performance_snapshots`, `transaction_type_mappings` | Okalens 20-beteendens modell (`parent_asset_id`, `canonical_behavior_code`, `row_hash`, `raw_row_json`) isolerad per `family_id` och kopplad till familjens inkluderade `accounts.id`. |
| **7. Global Marknadsdata & AI** *(6)* | `global_assets`, `daily_prices`, `fx_rates`, `ai_usage_logs`, `chat_sessions`, `chat_messages` | `global_assets`, `daily_prices` och `fx_rates` delas mellan alla familjer (1 kurssynk per ISIN/ticker). `ai_usage_logs` spårar kostnad i USD & SEK per `family_id`, `user_id`, `workflow_type` (`CATEGORIZE_BATCH`, `ANALYZE_IMPORT_FORMAT`, `EXTRACT_DOCUMENT_ROWS`, `FINANCE_CHAT`) och `model_mode VARCHAR(20) NULL`. `chat_sessions.model_mode` använder `ENUM('fast','standard','deep','AUTO','SIMPLE')` (där äldre `'DEEP'` mappas skiftlägesokänsligt till `'deep'` under `utf8mb4_unicode_ci`). `chat_messages` lagrar AES-256-GCM-krypterat innehåll via `CryptoService::encryptString()`/`decryptString()`, `follow_up_json` och `model_mode`. |

*(I Fas 2 tillkommer Okalens tabeller för djupanalys och nyheter: `reports`, `report_files`, `asset_news`, `asset_news_links`, `weekly_newsletters` — samtliga med `family_id`.)*

---

## 4. Kärnmoduler & Dataflöden

### 4.1 Generell & Självlärande Importmotor *(Fas 1.4.5)* samt Avanza-flöde

#### 4.1.1 Tvåspårsmodell för enhetlig import *(Spår 1: Fas 1.4.5 · Spår 2: v0.8.0)*
`UniversalImportGate::processUpload()` routar uppladdningar via två spår med gemensam konto-gate, krypterad 24 h staging och `CanonicalImportDispatcher`:
* **Spår 1 — Strukturerade tabellfiler (`.csv`, `.xlsx`, `.xlsm`, `.txt`):** Använder `TabularFileExtractor` → `ImportProfileMatcher` (SHA-256, 0 AI-tokens) → ev. `ImportFormatAnalyzer` (`analyze_import_format`) → `UniversalImportGate`. `BankRowNormalizer` stöder nu även svenska textdatum (`23 dec 2026`, `7 okt 2026`, `1 maj 2026`, `3 januari 2026` m.fl.), typografiska minustecken (`−` U+2212, `–` U+2013, `—` U+2014), hårda mellanslag (`\u{00A0}`, `\u{202F}`) samt valutasuffix/-prefix (`kr`, `kr.`, `:-`, `SEK`, `EUR`, `USD`).
* **Spår 2 — PDF-dokument & skärmdumpar (`.pdf`, `.png`, `.jpg`, `.jpeg`, `.webp` via `AiDocumentExtractor.php`):**
  1. Validerar filstorlek (`≤ mindstudio.extract_max_file_bytes`, default 10 MB) och faktisk MIME-typ via `finfo` (med strikt magic-bytes-fallback för `%PDF-`, PNG, JPEG och WebP om `fileinfo` saknas — aldrig enbart filändelse).
  2. Läser filen i minnet, base64-kodar och raderar originalfilen **omedelbart** i `try ... finally { @unlink($tmpPath); }` redan före nätverksanropet.
  3. Anropar `MindStudioClient::extractDocumentRows()` (`POST {api_base_url}/apps/run`, `workflow = extract_document_rows`, `includeBillingCost = true`, variablerna `file_base64`, `file_url: ""`, `mime_type`, `filename_clean`, `schema_context_json`), parsar `result.extracted_document_result` och loggar kostnaden i `ai_usage_logs` (`workflow_type = 'EXTRACT_DOCUMENT_ROWS'`).
  4. Sanitiserar svaret defensivt mot strikta vitlistor (`target_domain`, `suggested_account_category`, `canonical_behavior_code`) och kör deterministisk `bcmath`-saldokontroll (`AiDocumentExtractor::verifyRunningBalances()`, testar både nyast först och äldst först exakt på öret → `VERIFIED` / `MISMATCH` med exakta `row_no` / `NOT_APPLICABLE`).
  5. **Alltid mänsklig granskning (FR-4.4):** Pausar alltid i `UniversalImportGate` (`extraction_mode = 'AI_DOCUMENT'`, `file_kind = 'PDF_AI'` eller `'OCR_VISION'`), sparar **aldrig** i `import_profiles` och maskerar kontoidentifierare i API-svar (ursprungliga värden återställs via `row_no` ur krypterad staging). Stöder live-redigering och omräkning via `action = 'preview'` samt deterministisk inläsning och rollback via `CanonicalImportDispatcher` (`source_type = 'AI_DOCUMENT'` / `'VISION_OCR'` / `'ACCOUNT_BALANCES'`, med kortformsnormalisering i `normalizeCanonicalBehaviorCode()`).

Den enhetliga importmotorn ersätter behovet av separata manuella bankflikar samtidigt som befintliga kärnmotorer och specialparsrar återanvänds fullt ut:
1. **Steg 1 — Filavkodare (`TabularFileExtractor.php` + `PdfTextExtractor.php`):** Ren PHP-avkodning för CSV (auto-detektering av UTF-8 BOM, teckenkodning UTF-8/Windows-1252 och avgränsare `;`/`,`/`\t`), `.xlsx`/`.xlsm` (via `XlsxReader`) och digital text-`.pdf` (via delad `PdfTextExtractor` byggd enbart på `zlib` med stöd för `/Filter /FlateDecode`, array-filter `[/FlateDecode]`, `/ASCII85Decode` + `/FlateDecode`, `/ASCIIHexDecode`, PNG-/TIFF-prediktorer, PDF 1.5+ `/Type /ObjStm`-objektströmmar, `/ToUnicode` CMap `beginbfchar`/`beginbfrange` inkl. array-form till UTF-8, hex- och literal-strängar med WinAnsi/oktala escapes samt X/Y-koordinatrekonstruktion för tabellkolumner) till en enhetlig råtabell (`rows`, `file_kind`, `sheet_names`, `footer_lines`, `page_count`). För flersidiga bank-PDF:er sammanfogas radbrutna beskrivningar per sida (`Δy ≤ 18 pt`, samma beskrivningskolumn), och upprepade sidrubriker (sida 2+), sidnummer, upprepade sidfötter och avslutande lagtext (> 80 tecken utan datum/belopp) filtreras bort ur tabellraderna medan bankens bolagsrad bevaras i `footer_lines` (för PII-tvättad `footer_hint` till AI). *(I Fas 1.5 matar `VisionOcrStagingAdapter` in samma kanoniska struktur för skärmdumpar och skannade PDF:er.)*
2. **Steg 2 — Formatigenkänning (`ImportProfileMatcher.php` + `ImportFormatAnalyzer.php`):**
   * Beräknar deterministiskt `format_fingerprint = SHA-256(file_kind + '|' + normalized_headers + '|' + structure_marker)` och matchar mot samtliga kandidatrader `0..25` (≥ 2 celler) så att varierande adress-/metarader ovanför transaktionstabellen ändå ger exakt profilträff (**0 AI-tokens**).
   * Söker strikt i prioriteringsordning: (0) familjens egen verifierade profil (`family_id = :fid AND is_verified = 1`), (1) aktiv global systemmall (`family_id IS NULL AND is_verified = 1`, t.ex. Skandiabanken CSV/XLSX & Avanza — medvetet utan förseedad `PDF_TEXT`-mall för att verifiera det självlärande flödet), (2) övriga (overifierad familjeprofil). Inaktiverade globala mallar (`is_verified = 0`) matchas aldrig automatiskt. Vid exakt träff: **0 AI-tokens**.
   * **Global befordran & hantering (`GlobalImportProfileService.php`, `/api/sysadmin/import-profiles.php`):** Endast `SYSTEM_ADMIN` (+ CSRF) kan lista globala mallar (med aggregerat antal matchande familjer) och anonymiserad strukturmetadata för verifierade familjeprofiler (aldrig `family_id`, kontonamn, kontonummer eller `default_account_id`), befordra en familjeprofil till global mall (`family_id = NULL`, `default_account_id = NULL`, `PiiScrubber`-tvättad och strikt rensad från privata nycklar), importera/exportera JSON-mallar, aktivera/inaktivera eller radera globala mallar (`ON DELETE SET NULL` på `import_batches.import_profile_id`). Skydd mot MySQL `NULL`-dubbletter sker transaktionellt (`SELECT id FROM import_profiles WHERE family_id IS NULL AND format_fingerprint = :fp FOR UPDATE`). Åtgärder loggas i `audit_logs` (`GLOBAL_IMPORT_PROFILE_PUBLISHED`, `GLOBAL_IMPORT_PROFILE_UPDATED`, `GLOBAL_IMPORT_PROFILE_DELETED`).
   * Vid okänt format eller schema-drift (75–99 % rubriköverlapp): anropar MindStudio API v2 (`POST {api_base_url}/apps/run`, `workflow: 'analyze_import_format'`, `includeBillingCost: true`) med max 15 rader (20 för `PDF_TEXT`) **efter utökad `PiiScrubber`** med typade platshållare (`<ACCOUNT_NO_1>`, `<CARD_NO_1>`, `<IBAN_1>`, `<SSN_1>`, `<HOLDER_NAME>`, `<ADDRESS>`, `<POSTAL_CITY>`) samt PII-tvättad `footer_hint`. Före rensning av `column_map` auto-justeras `header_row_index` över rader `0..25` om AI pekat på en övre sammanfattningstabell, följt av generell rubrikfallback (`BankRowNormalizer::canonicalizeHeaderAlias()`). Returnerar föreslaget formatschema, konfidensgrad (`0–100 %`) och osäkerhetsflaggor, och loggas i `ai_usage_logs` (`workflow_type = 'ANALYZE_IMPORT_FORMAT'`).
3. **Steg 3 — Universal Pre-Import Gate (`UniversalImportGate.php`):**
   * Generaliserar `AvanzaAccountGate` till alla källor och två kontrollplan:
     * **Format-gate:** Pausar vid ny/ändrad/osäker profil, AI-konfidens `< 90 %` (`mindstudio.import_auto_confidence`), okända mäklartransaktionstyper eller parsningstest `< 95 %` giltiga rader.
     * **Konto-gate:** Pausar vid okända kontonummer/textalias, saknad kontokolumn eller ny källa.
   * Vid paus krypteras det normaliserade staging-underlaget per tenant via `CryptoService` (AES-256-GCM) i `import_staging_sessions` (TTL 24 h) så att originalfilen på disk ändå raderas omedelbart via `try ... finally { @unlink($tmpPath); }`.
4. **Steg 4 — Kanonisk inläsning (`CanonicalImportDispatcher.php`):**
   * Routar deterministiskt (0 AI-tokens, `DecimalMath`/`bcmath`, *Zero AI Math*) till:
     * `BankImportService` (`BANK_TRANSACTIONS`),
     * `InvestmentImportService` / `CorporateActionEngine` (`INVESTMENT_TRANSACTIONS`),
     * `PositionImportService` (`INVESTMENT_POSITIONS`),
     * `BalanceImportService` (`ACCOUNT_BALANCES`, med idempotent `Row_Hash`/datum+konto-hantering och one-click rollback via `POST /api/import/rollback.php`).
   * Befintliga specialparsrar (`SkandiabankenImporter`, `AvanzaCsvImporter`, `AvanzaPositionsImporter`) behålls som verifierade globala systemprofiler/adaptrar bakom samma dispatcher så noll befintlig funktionalitet bryts.

#### 4.1.2 Avanza Pre-Import Account Gate (`AvanzaAccountGate.php` — Levererad i Fas 1.4)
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

### 4.3.1 Dashboard, 3-nivåers Drill-down, AI-Chatt & Live AI-kostnadsvy *(Fas 1.5)*
* **`DashboardAnalyticsService.php` (`GET /api/dashboard/overview.php`):** Deterministisk `bcmath`-aggregering för aktiv `family_id` utifrån `year`, `month`, `period_mode` (`YTD`/`MONTH`/`FULL_YEAR`), `include_extraordinary`, `include_real_estate` och `budget_version` (`current`/`initial`). Returnerar 5 KPI-kort, Budget vs. Utfall & Helårsprognos per `category_groups` inkl. inline `subcategories` (Nivå 1 → 2), `monthly_cashflow`, `net_worth_series` (med prioritetsregel mot dubbelräkning på `INVESTMENT`), 6 kontoklasser med maskade suffix och avstämningsstatus samt `action_items`. Nivå 3 kopplas till `/transactions` via `TransactionService` (`category_group_id`, `year`, `month`, `include_extraordinary`, `needs_review`) och aliaset `/api/transactions/list.php`.
* **SQL-portabilitet:** Standard-SQL (`SUBSTR(bt.booking_date, 6, 2)` i `BudgetAndForecastEngine` och `CASE ... END` i `AccountService`) används istället för MySQL-specifika `MONTH()`/`FIELD()` så deterministiska beräkningar fungerar identiskt i MySQL 8 och SQLite CLI-tester.
* **`ChatContextBuilder.php` & `ChatService.php` (`POST /api/chat/send.php`, `GET/POST/DELETE /api/chat/history.php`):**
  * `ChatContextBuilder` bygger kompakt, deterministisk och PII-tvättad `family_context_json` (`as_of_date`, `period`, `kpis`, `budget_by_group`, `top_subcategories`, `monthly_cashflow`, `accounts_summary` med maskade suffix, `investments_summary` med topp-15 innehav) — **0** hela kontonummer, personnummer eller råa transaktionsrader.
  * `ChatService` validerar `model_mode` (`fast`/`standard`/`deep`), hämtar de senaste 8 meddelandena (dekrypterade via `CryptoService::decryptString()` och PII-tvättade) och anropar `MindStudioClient::financeChat()` (`workflow: 'finance_chat'`, `includeBillingCost: true`).
  * Defensiv sanitisering av `result.chat_result`: validerar `answer_markdown`, `follow_up_suggestions` (max 4 strängar) och `charts` (max 4 objekt, `type` ∈ `['bar','horizontal_bar','line','area','donut']`, `unit` ∈ `['SEK','%','antal']`, identiska serielängder och icke-negativa `donut`-värden). Meddelanden lagras krypterat med AES-256-GCM via `CryptoService::encryptString()`/`decryptString()` och kostnaden loggas i `ai_usage_logs` (`workflow_type = 'FINANCE_CHAT'`, `model_mode`).
* **`AiUsageService.php` (`GET /api/admin/ai-usage.php`):** Live AI-kostnadsrapport per månad, workflow och användare (USD + estimerad SEK via växelkurs) med strikt RBAC: `FAMILY_ADMIN` ser hela familjens aggregerade förbrukning, `FAMILY_MEMBER` ser enbart sin egen och `SYSTEM_ADMIN` kan begära `scope=system` för systemaggregat utan privata prompts eller transaktioner.

### 4.3.2 Investeringskärna, 5-stegs status, Indikatorer & Sektorregister *(Fas 2.1a, v1.1.0)*
* **39-tabellers schema (`database/migrations/2026_12_26_phase2_1a_investment_core.sql`):**
  * Nya tabeller: `sectors` (globala + familjespecifika via `family_id NULL`), `kpi_definitions` (kopplade till `sectors` med `extraction_hint`). Seedade med 10 globala sektorer och 30 KPI-definitioner (`8` universella + `22` sektor-KPI:er).
  * Utökade kolumner: `family_assets` (`status ENUM('ACTIVE','INDIRECT_HOLDING','WATCHLIST','EXITED','DELISTED_FROZEN')`, `underlying_asset_id`, `exposure_direction ENUM('LONG','INVERSE')`, `sector_id`, `search_profile_json`, `search_profile_updated_at`, `market_mic`, `country`, `price_symbol`), `daily_prices` (`rsi_14`, `change_1v_pct`, `change_1m_pct`) samt `ai_usage_logs` (6 nya `workflow_type`-värden och `user_id NULL` för `SYSTEM_CRON`).
* **Drift- & AI-infrastruktur:** `Database::reset()`/`reconnect()` kring långa MindStudio-anrop (`long_timeout_seconds = 180`), `MindStudioClient::resolveAppId()` fallback-kedja (`report`/`news`/`entity`/`newsletter` → `app_id`), kanonisk `MindStudioClient::resolveWorkflowName()` (läser `mindstudio.workflows.<key>` som Single Source of Truth med tyst bakåtkompatibel fallback till äldre platta toppnycklar), `runWorkflow()`, multi-step `_debugInfo`-token-/modellutläsning, `PiiScrubber`-skyddad `storage/logs/mindstudio_last_run.json` samt CSRF auto-heal i `public/assets/app.js`.
* **Investerings- och kurssynktjänster:**
  * `CorporateActionEngine`: isolerade `CORPORATE_ACTION_SUB`-buckets, `SUBSCRIPTION_PAYMENT_CASH`-spärr, intradagsordning `quantity > 0` före `< 0`, dust-tröskel `0.000001`, auto-uppgradering `WATCHLIST → ACTIVE` vid `BUY` samt skydd av `INDIRECT_HOLDING` mot auto-`EXITED`.
  * `AssetDetailService`: levererar `1D`/`1V`/`1M`/`YTD`/`RSI(14)`/`52V`-spann, `MA50`/`MA200`-serier, `trade_markers`, `switcher_assets`, certifikatlänkar (`LONG`/`INVERSE`) utan dubbelräkning av NAV samt `DELISTED_FROZEN = 0.00 SEK`.
  * `AssetRegistryService`: CRUD för `family_assets` (RBAC: `FAMILY_MEMBER` endast 0-tx `WATCHLIST`), `Parent_Asset_ID`-länkare med strikt cykelskydd (`CONFLICT_CYCLE`), globala + familjescopade sektorer/KPI:er samt marknadsdatastatus (via `fx_rates.base_currency`/`quote_currency`/`rate`).
  * `PriceSyncService`: Wilder's `RSI_14` (kräver ≥ 15 kursdagar), helgsäker `1V`/`1M` i `DecimalMath`, `AVANZA:<orderbookId>`-kurs- & 90d-historikhämtning samt dynamisk FX-valutalista (t.ex. `KRW`, `CHF`).
* **Nya API-endpoints:** `/api/investments/{assets,hierarchy,market-status}.php`, `/api/admin/sectors.php` samt utökad `/api/investments/overview.php?status=...`. Verifierade i `tests/verify_phase2_1a.php`.

### 4.4 Katalogstruktur på Miss Hosting
```text
/VERSION                      # Applikationens SemVer-version (Single Source of Truth, följer med FTPS-deploy)
/config/
  .env.php                    # DB, MindStudio, SMTP, APP_ENC_ACTIVE_KEY_ID, APP_ENC_KEYS, APP_BIDX_KEY (chmod 600)
  .env.example.php            # Inkl. mindstudio.workflows (Single Source of Truth för 10 aktiva workflows), extract_max_file_bytes (10 MB) & import_auto_confidence = 90
/cron/
  .htaccess                   # Require all denied
  bootstrap_sysadmin.php      # Engångsskript (CLI/Cron) för att skapa första SYSTEM_ADMIN
  backup_db.php               # Veckovis ren PHP/PDO .sql.gz backup (12 veckor)
  cleanup_tmp_uploads.php     # Nattlig städning av temporära filer > 24h (och utgångna import_staging_sessions i Fas 1.4.5)
/database/
  schema.sql                  # 37 tabeller i Fas 1 (InnoDB, utf8mb4_unicode_ci, multi-tenant)
  seed.sql                    # 23 Avanza-mappningar, kolumnalias, globala import_profiles (Skandiabanken & Avanza), OMXSPI
  /migrations/
    2026_12_25_phase1_4_5_universal_import.sql   # Idempotent migrering 34 -> 37 tabeller (phpMyAdmin)
    2026_12_25_two_track_ai_document_import.sql  # Utökar ENUM för EXTRACT_DOCUMENT_ROWS, PDF_AI & AI_DOCUMENT
    2026_12_25_phase1_5_dashboard_chat_usage.sql # Utökar ai_usage_logs (FINANCE_CHAT, model_mode), chat_sessions & chat_messages (follow_up_json, model_mode)
/public/                      # Webbrot
  .htaccess                   # SPA-routing + riktig 404 för saknade /api/ och /assets/ + skydd av dolda filer
  index.html
  /api/                       # REST-endpoints (health, auth/*, sysadmin/*, accounts/*, categories/*, family/*, import/*, budget/*)
    health.php
    /auth/                    # request-link, verify, me, logout, session-settings, accept-invite
    /sysadmin/                # families, invitations, import-profiles (globala importmallar & befordran)
    /accounts/                # index (CRUD 6 kontoklasser), snapshots (saldosnapshots & kontrollpunkter)
    /categories/              # index (GET med användningsstatistik/can_delete, POST/PATCH, DELETE permanent radering av oanvända poster, action=rollback_standard_template & svensk standardmall 13/43)
    /family/                  # members (familjemedlemmar & inbjudningar)
    /import/                  # excel-seed, reset-seed, bank, avanza, avanza-gate, ignored-accounts, quarantine, rollback (bank + Avanza + ACCOUNT_BALANCES i 1.4.5); Fas 1.4.5: universal.php (enhetlig uppladdning/analys), universal-confirm.php (live-förhandsvisning/bekräfta/avbryt staging), profiles.php (CRUD import_profiles & account_import_aliases)
    /transactions/            # index/list (lista/filter inkl. drill-down-parametrar + skrivskyddat INVESTMENT-läge + manuell pipeline-omkörning), recategorize, review, split, update
    /dashboard/               # overview (5 KPI:er, Budget vs. Utfall inkl. Nivå 2, kassaflöde, 6 kontoklasser, nettoförmögenhet & åtgärdskort)
    /chat/                    # send (finance_chat + krypterad historik + diagramsanitisering), history (sessioner, ny chatt, radera)
    /admin/                   # ai-usage (live AI-kostnadsvy med RBAC för FAMILY_ADMIN, FAMILY_MEMBER & SYSTEM_ADMIN)
    /rules/                   # index (CRUD categorization_rules inkl. kontextuella villkor)
    /budget/                  # index (matris & helårsprognos), revisions (v2+ & kopiera föregående år)
    /investments/             # overview (kontomatris, innehav & OMXSPI-serie), asset (detaljvy + parent_asset_id-historik), sync-prices (POST ADMIN + CSRF)
  /assets/                    # styles.css, app.js, js/charts.js, dashboard.js, chat.js, sysadmin.js, budget.js, recategorize-modal.js, transactions.js, investments.js, import.js, admin.js
/cron/                        # bootstrap_sysadmin.php, backup_db.php, cleanup_tmp_uploads.php, sync_prices.php
/src/
  bootstrap.php
  /Core/                      # Config, AppVersion, Database, Auth, TenantContext, TenantGuard, CryptoService, PiiScrubber, Response, Mailer, DecimalMath
  /Services/
    /Accounts/                # AccountService (6 kontoklasser, kryptering, snapshots & avstämning)
    /Budget/                  # BudgetAndForecastEngine, CategoryService
    /Transactions/            # CategorizationPipeline, TransferMatcher, SplitService, TransactionService, RuleService
    /Import/                  # XlsxReader, ExcelSeedImporter, BankRowNormalizer, PdfTextExtractor, SkandiabankenImporter, GenericBankCsvImporter, BankImportService, AvanzaAccountGate, AvanzaCsvImporter, AvanzaPositionsImporter, AiDocumentExtractor, TabularFileExtractor, ImportProfileMatcher, ImportFormatAnalyzer, GlobalImportProfileService, UniversalImportGate, CanonicalImportDispatcher, BalanceImportService
    /Investments/             # CorporateActionEngine, PriceSyncService, PortfolioOverviewService
    /Dashboard/               # DashboardAnalyticsService
    /AI/                      # MindStudioClient, AiUsageLogger, AiUsageService, ChatContextBuilder, ChatService
/storage/                     # Samtliga undermappar skyddade med .htaccess Require all denied
  /backups/
  /logs/                      # Bl.a. app_errors.log (PII-tvättad fellogg med spårbart error_id ERR-<hex>, skrivs av Response::logError())
  /sessions/                  # chmod 700
  /tmp_uploads/               # Temporära uppladdningar (raderas omedelbart efter import)
/tests/
  verify_phase1_1.php         # CLI-verifiering av CryptoService, PiiScrubber, DecimalMath, AppVersion & TenantContext
  verify_phase1_2.php         # CLI-verifiering av kontokryptering, standardmall, BudgetAndForecastEngine & ExcelSeedImporter
  verify_phase1_3.php         # CLI-verifiering av Bankimport, Intra_Day_Sequence, Row_Hash, Karantän, Rollback, TransferMatcher, 4-stegs CategorizationPipeline & SplitService
  verify_phase1_4.php         # CLI-verifiering av AvanzaAccountGate, AvanzaCsvImporter, AvanzaPositionsImporter, CorporateActionEngine, PriceSyncService & PortfolioOverviewService
  verify_phase1_4_5.php       # CLI-verifiering av TabularFileExtractor, ImportProfileMatcher, ImportFormatAnalyzer (mock), UniversalImportGate, CanonicalImportDispatcher & BalanceImportService
  verify_global_profiles.php  # CLI-verifiering av GlobalImportProfileService (RBAC, PII-sanitisering, NULL-dubblettskydd, cross-tenant-matchning & audit_logs)
  verify_ai_document_import.php # CLI-verifiering av tvåspårsimport Spår 2 (AiDocumentExtractor, bcmath-saldokontroll, BankRowNormalizer)
  verify_phase1_5.php         # CLI-verifiering av DashboardAnalyticsService, ChatContextBuilder, ChatService, diagramsanitisering & AiUsageService
  verify_phase2_1a.php        # CLI-verifiering av investeringskärna, 5-stegs status, certifikatlänkar, RSI/1V/1M & sektorregister
  verify_phase2_1b.php        # CLI-verifiering av kvartalsrapporter, 6-sektionsanalys, lättläst omskrivning, PDF 1.4 & RBAC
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
| v1.17 | 2026-12-25 | Arkitekturtillägg för Generell & Självlärande Importmotor (Fas 1.4.5): 4-stegs enhetlig importpipeline (`TabularFileExtractor`, `ImportProfileMatcher`, `ImportFormatAnalyzer` via MindStudio `analyze_import_format`, `UniversalImportGate`, `CanonicalImportDispatcher`, `BalanceImportService`), utökning från 34 till 37 tabeller (`import_profiles`, `account_import_aliases`, `import_staging_sessions`), `CryptoService::buildSourceAccountBlindIndex()`, typade platshållare i `PiiScrubber`, nya API-endpoints (`/api/import/{universal,universal-confirm,profiles}.php`), utökad `ai_usage_logs.workflow_type` (`ANALYZE_IMPORT_FORMAT`) samt config-nycklar (`analyze_import_workflow`, `import_auto_confidence`). |
| v1.18 | 2026-12-25 | Markerade Fas 1.4.5 som levererad i `schema.sql` (37 tabeller), `seed.sql` (5 globala verifierade `import_profiles` med exakta SHA-256-fingeravtryck), idempotent migrationsskript `database/migrations/2026_12_25_phase1_4_5_universal_import.sql`, tjänster under `src/Services/Import/`, endpoints under `public/api/import/` samt `tests/verify_phase1_4_5.php`. |
| v1.19 | 2026-12-25 | Härdat post-commit-hantering i `CanonicalImportDispatcher`, `UniversalImportGate` och `BankImportService` (isolerade `try/catch` för eftersteg, `account_id`-sättning för `METADATA_CELL`-filer, alternativ Skandia-matchning och `JSON_INVALID_UTF8_SUBSTITUTE`). Infört PII-tvättad spårbar felloggning i `storage/logs/app_errors.log` med `error.error_id` (`ERR-<hex>`) i `Response.php`, `universal.php`, `universal-confirm.php` och `app.js`. Uppgraderat ren PHP-PDF-extraktor via ny delad `PdfTextExtractor.php` (`/Filter [/FlateDecode]`, `/ASCII85Decode`, PNG/TIFF-prediktor, `/ObjStm`, `/ToUnicode` CMap `bfchar`/`bfrange`, hex-/literal-strängar och X/Y-tabellrekonstruktion) samt utökat `tests/verify_phase1_4_5.php`. |
| v1.20 | 2026-12-25 | Generell förbättring av flersidig bank-PDF-import utan förseedad `PDF_TEXT`-profil: `PdfTextExtractor::extractStructuredDocument()` (sammanfogning av radbrutna beskrivningar, filtrering av upprepade rubriker/sidnummer/sidfötter/lagtext samt `footer_lines`), `BankRowNormalizer::canonicalizeHeaderAlias()`, utökad adress-/namn-PII i `PiiScrubber::scrubForFormatAnalysis()` (`<HOLDER_NAME>`, `<ADDRESS>`, `<POSTAL_CITY>`), `footer_hint` + auto-justering av `header_row_index` (0..25) och rubrikfallback i `ImportFormatAnalyzer`, flerrads-fingeravtryck i `ImportProfileMatcher`, dynamisk `METADATA_CELL`-fallback och exkludering av icke-datarader från `validity_pct` i `CanonicalImportDispatcher` samt syntetiskt 2-sidigt PDF-test i `tests/verify_phase1_4_5.php`. |
| v1.21 | 2026-12-25 | Lade till `SYSTEM_ADMIN`-funktion för globala importmallar (`GlobalImportProfileService.php`, `/public/api/sysadmin/import-profiles.php`, fliken *Globala importmallar* i `sysadmin.js` och snabbknapp *Publicera globalt* i `import.js`): befordran av verifierade familjeprofiler till `family_id IS NULL` med obligatorisk PII-sanitisering, transaktionellt `NULL`-dubblettskydd (`FOR UPDATE`), strikt matchningsprioritet i `ImportProfileMatcher` (`has_global_match`, exkludering av inaktiverade globala mallar), JSON-export/import, `audit_logs` samt `tests/verify_global_profiles.php`. |
| v1.22 | 2026-12-25 | Uppgraderade importmotorn till tvåspårsmodell (v0.8.0): `AiDocumentExtractor.php`, `MindStudioClient::extractDocumentRows()` (`extract_document_rows`), deterministisk `bcmath`-saldokontroll (`verifyRunningBalances()`), `finfo` + magic-bytes MIME-kontroll, omedelbar `unlink()`, Spår 2-staging i `UniversalImportGate` (`extraction_mode = 'AI_DOCUMENT'`, sparar aldrig i `import_profiles`), `source_type`-stöd + `normalizeCanonicalBehaviorCode()` i `CanonicalImportDispatcher`, rollback-stöd för `AI_DOCUMENT`/`VISION_OCR` i `BankImportService`, härdad `BankRowNormalizer` (svenska textdatum & Unicode-minus), nya ENUM-värden (`EXTRACT_DOCUMENT_ROWS`, `PDF_AI`, `AI_DOCUMENT`), migreringen `2026_12_25_two_track_ai_document_import.sql`, `.env.example.php`-nycklar (`extract_document_workflow`, `extract_max_file_bytes`) samt `tests/verify_ai_document_import.php`. |
| v1.23 | 2026-12-25 | Dokumenterade **Fas 1.5 (v1.0.0)**: `DashboardAnalyticsService`, `ChatContextBuilder`, `ChatService`, `AiUsageService`, `MindStudioClient::financeChat()`, `CryptoService::encryptString()/decryptString()`, `finance_chat`-kontraktet, `ai_usage_logs` (`FINANCE_CHAT`, `model_mode`), `chat_sessions`/`chat_messages` (`follow_up_json`, `model_mode`), endpoints `/api/dashboard/overview.php`, `/api/transactions/list.php`, `/api/chat/{send,history}.php` & `/api/admin/ai-usage.php`, frontend-modulerna `js/charts.js`, `dashboard.js` & `chat.js`, SQL-portabilitet (`SUBSTR`/`CASE`), migreringen `2026_12_25_phase1_5_dashboard_chat_usage.sql` samt `tests/verify_phase1_5.php`. |
| v1.24 | 2026-12-25 | Åtgärdade MySQL-fel `#1291` genom att ta bort skiftlägesdubbletten `'DEEP'` ur `chat_sessions.model_mode` (`ENUM('fast','standard','deep','AUTO','SIMPLE')`) i `database/schema.sql` och `database/migrations/2026_12_25_phase1_5_dashboard_chat_usage.sql`. |
| v1.25 | 2026-12-26 | Dokumenterade **Fas 2.1a (v1.1.0)**: 39-tabellers schema (`sectors`, `kpi_definitions`), nya kolumner på `family_assets`/`daily_prices`/`ai_usage_logs`, `Database::reset()/reconnect()`, MindStudio App-ID-fallback & multi-step `_debugInfo`, `AssetDetailService`, `AssetRegistryService`, `PriceSyncService`-indikatorer (`RSI_14`, `1V`/`1M`, `AVANZA:<id>`, 90d backfill, dynamisk FX), nya API-endpoints (`/api/investments/{assets,hierarchy,market-status}.php`, `/api/admin/sectors.php`), migrering `2026_12_26_phase2_1a_investment_core.sql` samt `tests/verify_phase2_1a.php`. |
| v1.26 | 2026-12-26 | Konsoliderade samtliga MindStudio-workflows under `mindstudio.workflows` (Single Source of Truth) i `config/.env.example.php`, tog bort oanvända platshållare (`vision_ocr`, `chat_simple`, `chat_deep`) samt lade till bakåtkompatibel legacy-alias-fallback i `MindStudioClient::resolveWorkflowName()`. |
| v1.27 | 2026-12-26 | Dokumenterade **Fas 2.1b (v1.2.0)**: 41-tabellers schema (nya `reports` och `report_files` med `INT UNSIGNED` FK:s & per-familj `UNIQUE`), `Config::storagePath()`, skyddad lagring under `storage/reports/{raw,pdf_analyses,backups}/<family_id>/` (`.htaccess Require all denied`), `config/financial_glossary.json` (21 begrepp), 7 tjänster under `src/Services/Reports/` (`ReportIngestionException`, `FinancialGlossaryLoader`, `ReportTextExtractor`, `SimpleSwedishPdfWriter`, `ReportPdfGenerator`, `ReportIngestionService`, `ReportAnalysisService`), 8 endpoints under `/api/reports/{upload,analyze,import-json,download,download-pdf,regenerate-all-pdfs,rewrite-easyread,debug-payload}.php`, utökad `AssetDetailService` (`reports`, `latest_valuation`, `valuation_bands`, `financial_glossary`), frontend (`valuation-gauge.js`, `report-viewer.js`, `charts.js`-värderingsband, *Rapportverktyg & PDF* i `admin.js`), migrering `2026_12_26_phase2_1b_reports.sql` samt `tests/verify_phase2_1b.php`. |
| v1.28 | 2026-12-26 | Dokumenterade **Fas 2.1c (v1.3.0)**: 47-tabellers schema (6 nya tenant-isolerade tabeller med `INT UNSIGNED` FK:s: `news_search_sources`, `asset_news`, `asset_news_links`, `weekly_newsletters`, `asset_analyses`, `family_newsletter_settings` inkl. `ai_base_context` för Fas 2.1d), 4 tjänster under `src/Services/News/` (`NewsSweepException`, `EntityDiscoveryService`, `DailyNewsSweepService`, `WeeklyNewsletterService` med `family_memberships`, Outlook-säker HTML, `Mailer::send($email, $subject, $plain, $html)` & `scrubPii: false`), 2 `cgi-fcgi`-säkra cron-skript (`cron/daily_news.php`, `cron/weekly_newsletter.php` med `flock`, DST-vakt `Europe/Stockholm` & isolerad opt-in familjeloop), 8 nya endpoints (`/api/news/{feed,newsletters,newsletter-settings,refresh-entities,run-sweep,run-newsletter}.php`, `/api/admin/news-sources.php`, `/api/investments/refresh-analysis.php`), utökad `AssetDetailService` (`news`, `latest_analysis_card`) & `PortfolioOverviewService` (`recent_news`), frontend (`news.js`, `/news`-route, nyhetsremsa i `investments.js`, *Senaste analys* + `↻ Uppdatera analys`, fliken *Nyheter & Veckobrev* i `admin.js`), migrering `2026_12_26_phase2_1c_news_newsletter.sql` samt `tests/verify_phase2_1c.php`. |
| v1.29 | 2026-12-26 | Dokumenterade **Fas 2.1d (v2.0.0 — full Okalen-paritet, 47 tabeller & 10 aktiva workflows)**: `chat_sessions.context_family_asset_id` (`INT UNSIGNED NULL`, FK `→ family_assets(id) ON DELETE SET NULL`), idempotent migrering `2026_12_26_phase2_1d_chat_context.sql`, `PiiScrubber` e-postmaskering + ISIN-undantag + `scrubPublicFinanceText()`/`scrubPublicFinanceArray()`, `PortfolioOverviewService` (`latest_valuation`, `range_52w`), `MindStudioClient::financeChat()` (`contextAlreadyScrubbed`, `long_timeout_seconds` för `deep`, `Database::reset()/reconnect()`), `ChatException`, berikad `ChatContextBuilder` (`ai_base_context` max 4 000 tecken + `audit_logs`, full `investments`-sektion och `focused_asset` med 6-sektionsrapport + 5 nyheter + kopplade certifikat), `ChatService` (`context_asset_id`, `clear_context_asset`, `stacked`/`sort`, `[[CHART:i]]`), `/api/admin/ai-context.php`, `AiUsageService::WORKFLOW_COLORS` (10 workflows + `SYSTEM_CRON`), frontend (`chat.js` GFM-tabeller/kopiering/`Shift+Enter`/bolagskontext-pill, `charts.js`, kompakt värderingsmätare & *Fråga AI om detta bolag* i `investments.js`, AI-baskontextpanel i `admin.js`) samt `tests/verify_phase2_1d.php`. |
| v1.30 | 2026-12-26 | Dokumenterade **Okalen-paritet för manuellt nyhetssvep (v2.1.0)**: `POST /api/news/run-sweep.php` & `DailyNewsSweepService::runSweep()` accepterar valfri `family_asset_id` (alias `asset_id`) samt `lookback_hours` (`48` default, `168` = 7 dagar, spann `24..168`), strikt tenant-/statusvalidering (`404 ASSET_NOT_FOUND`, `422 ASSET_NOT_SWEEPABLE`), enskilt bolag kör exakt 1 `ASSETS`-anrop utan `MACRO` med filtrerade `mandatory_urls_json` och tom strukturerad `search_profile`-fallback, utökad kvittens (`scope`, `target_asset`, `inserted_count`, `skipped_count`, `message`), `sweep_assets` i `getFeed()`, matchande `FAMILY_ADMIN`-kontroller i `news.js`/`admin.js` (samt `?v=2.1.0` i `index.html`) och nya tester (`8a`–`8c`) i `tests/verify_phase2_1c.php`. |
| v1.31 | 2026-12-26 | Dokumenterade **Fas 2.2 (v2.2.0 — Privata Pensionskonton, Fullmakter & Konsoliderad Avanza-import, 48 tabeller)**: `accounts.account_category` utökad med `'PENSION'`, `accounts.owner_user_id INT UNSIGNED NULL` (FK `→ users(id) ON DELETE RESTRICT`), ny tabell `account_access_grants` (`READ_ONLY`, `UNIQUE(family_id, account_id, granted_to_user_id)`), idempotent migrering `database/migrations/2026_12_26_phase2_2_pension_accounts.sql`, global 11-kolumns Avanza CSV-formatprofil i `seed.sql`, central `AccountVisibilityService.php` & `PensionOverviewService.php`, nya endpoints `GET/POST /api/accounts/pension-grants.php` & `GET /api/pension/overview.php`, integrering i `AccountService`, `DashboardAnalyticsService` (`include_pension=0|1`, 7:e klass `Pensionssparande`, `pension`-serie i `net_worth_series`), `CorporateActionEngine`, `PortfolioOverviewService` (`pension_mode=exclude|include|only`), `AssetDetailService`/`AssetRegistryService`, `TransactionService`/`SplitService` (`READ_ONLY`-spärr `403`), `ChatContextBuilder`/`ChatService`, `DailyNewsSweepService`/`WeeklyNewsletterService` (exkluderar privat-pensions-unika aktier), konsoliderad Avanza-import i `UniversalImportGate`/`ImportFormatAnalyzer`/`AiDocumentExtractor`/`BankImportService`, frontend (`pension.js`, `/pension`, `dashboard.js`, `investments.js`, `import.js`, `chat.js`, `admin.js`, `js/charts.js`, `?v=2.2.0`) samt `tests/verify_pension_accounts.php` (45 OK). |
| v1.32 | 2026-12-26 | **Avanza 13-kolumners CSV & 95 %-spärr (v2.2.1):** Lade till global verifierad 13-kolumners Avanza CSV-formatprofil (`585a65b2c5c17391c47b58cb1ba080695b6dcdefeec15c96a177a04968baa6ae`) i `database/seed.sql` och idempotent korrigeringsmigrering `database/migrations/2026_12_26_fix_avanza_13col_profile.sql`; konsekvent UTF-8 BOM-strippning (`BankRowNormalizer::stripBom()`, `TabularFileExtractor`, `ImportProfileMatcher`); stöd för både rubriknamn och numeriska kolumnindex samt `instrument_currency`/`currency`/`transaction_currency`/`fx_rate`/`realized_result_sek` och karantän-förifyllning i `CanonicalImportDispatcher` & `ImportFormatAnalyzer`; strikt 95 %-giltighetsspärr (blockerar auto-commit och profilsparning vid 0 giltiga rader), `force_ai_analysis` i `POST /api/import/universal.php` och `reanalyze_ai` (`reanalyzeStagingSessionWithAi()`) i `POST /api/import/universal-confirm.php`; uppdaterade `import.js` (knappen **Analysera format med AI** i Steg A + karantänantal i rollback-modal/toast) och `?v=2.2.1` i `index.html`; utökade `tests/verify_pension_accounts.php` (68 OK). |