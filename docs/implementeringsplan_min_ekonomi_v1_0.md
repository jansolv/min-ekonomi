# Implementeringsplan: Min Ekonomi (v1.5)

> **Version:** v1.5 | **Senast uppdaterad:** 2026-12-15

Denna implementeringsplan kartlägger utvecklingen av **Min Ekonomi** steg för steg mot samtliga krav i **Kravspecifikation v1.0** och **Arkitekturspecifikation v1.0**. Planen är sekvenserad så att den deterministiska databas-, säkerhets- och bokföringskärnan byggs och verifieras innan AI-flöden kopplas på.

## 1. Kravspårbarhetsmatris (RTM)

| Krav-ID | Kortbeskrivning | Målfas | 
| ----- | ----- | ----- | 
| **FR-1.1 – FR-1.4** | Multi-tenant, inbjudning av `SYSTEM_ADMIN`, 3-nivåers RBAC, Magic Link & sessionslogg | **Fas 1.1** | 
| **FR-2.1 – FR-2.4** | 6 kontoklasser (inkl. fordringar/skulder), AES-256-GCM + Blind Index, avslutade konton | **Fas 1.1 & 1.2** | 
| **FR-3.1 – FR-3.4** | Tvånivå-kategorier, månadsbudget, budgetrevidering & deterministisk helårsprognos | **Fas 1.2** | 
| **FR-4.1** | Engångsimport av 232 kategoriregler & 2025–2026-budgetar från befintliga Excel-filer | **Fas 1.2** | 
| **FR-4.2 & FR-4.5** | Skandiabanken CSV/Excel, generisk bankadapter, `Row_Hash`, karantän, rollback & filradering | **Fas 1.3** | 
| **FR-5.1 – FR-5.3** | 4-stegs hybrid kategorisering (regler + AI), granskningskö, extraordinära poster & splittar | **Fas 1.3** | 
| **FR-4.3 & FR-6.1** | Avanza Pre-Import Account Gate (pensionsfilter), Avanza CSV, 20-beteendens GAV & kurssynk | **Fas 1.4** | 
| **FR-4.4** | AI Vision/OCR-staging för skärmdumpar & ostrukturerade PDF:er | **Fas 1.5** | 
| **FR-6.2 & FR-7.1–7.2** | PC-dashboard (KPI:er, Budget vs. Utfall, Balans), 3-nivåers drill-down & AI-chatt | **Fas 1.5** | 
| **FR-6.3** | Avancerad investerings-AI (6-sektions rapportanalys, PDF-export, nyhetssvep, veckobrev) | **Fas 2.1** | 
| **FR-7.3** | Komprimerad mobilversion (4-fliks PWA-vy) | **Fas 2.2** | 
| **NFR-1 – NFR-6** | Kryptering, TenantGuard, Zero AI Math, 0 `vendor/`, kostnadslogg & ren PHP-backup | **Alla faser** | 

## 2. Detaljerad Fasplan

### Fas 1.1: Infrastruktur, Multi-Tenant Databas, Kryptering & RBAC *(Levererad)*

**Mål:** Etablera en säker, driftklar grund på Miss Hosting med komplett databasschema, kryptering, inloggning och PC-skal.

* **Leveranser:**

  * [x] Katalogstruktur på Miss Hosting (`/config/.env.example.php`, `/storage/{sessions,tmp_uploads,logs,backups}` med `.htaccess`, `/public/.htaccess` med SPA-fallback, 404-skydd för `/api/` och `/assets/` samt skydd av dolda filer).

  * [x] Komplett `database/schema.sql` (34 tabeller med `family_id NOT NULL` på samtliga familjetabeller och sammansatta index) + idempotent `database/seed.sql` (23 Avanza-mappningar, Skandiabanken/Avanza kolumnalias och OMXSPI).

  * [x] Kärnklasser i `/src/bootstrap.php` och `/src/Core/`: `Config.php`, `AppVersion.php` (+ rotfilen `VERSION`), `Database.php`, `DecimalMath.php`, `Response.php`, `CryptoService.php` (AES-256-GCM med per-tenant HKDF + AAD + `base64:`-nyckelavkodning + HMAC-SHA256 Blind Index), `PiiScrubber.php`, `Mailer.php` (ren PHP SMTP).

  * [x] `Auth.php` (Cross-Device Magic Link med 2-siffrig kontrollkod, konfigurerbar timeout 15–480 min, `user_sessions`, `audit_logs`), `TenantContext.php`, `TenantGuard.php` (CSRF + 3-nivåers RBAC) samt endpoints under `/public/api/auth/*` och `/public/api/health.php`.

  * [x] `SYSTEM_ADMIN`-panel (`/sysadmin` + `/public/api/sysadmin/{families,invitations}.php`) samt CLI-skriptet `cron/bootstrap_sysadmin.php` för initial `SYSTEM_ADMIN`.

  * [x] Veckovis ren PHP/PDO-backup (`/cron/backup_db.php` med 12 veckors gallring) och nattlig temporärfilsstädning (`/cron/cleanup_tmp_uploads.php`).

  * [x] PC-optimerat navigationsskal i Tailwind CSS (Nordisk Fintech-stil, hopfällbar 224px/64px sidomeny, sticky toppbar, inloggnings-/inbjudningsvy, `/sysadmin` och platshållarvyer) samt verifieringsskript `tests/verify_phase1_1.php`.

### Fas 1.2: Konton, Kategorier, Excel Seed & Budgetmotor *(Levererad)*

**Mål:** Skapa komplett balansräkningsregister, importera familjens befintliga regler och budgetar samt driftsätta budget- och prognosvyn.

* **Leveranser:**

  * [x] Kontoregister (`AccountService.php`, `/api/accounts/{index,snapshots}.php`) med stöd för alla 6 kontoklasser (`LIQUID_BANK`, `CREDIT_CARD`, `INVESTMENT`, `RECEIVABLE`, `LIABILITY`, `MANUAL_ASSET`), AES-256-GCM-krypterade kontonummer, maskad visning, arkivering samt saldosnapshots och avstämningskontrollpunkter.

  * [x] Kategorihantering (`CategoryService.php`, `/api/categories/index.php`): Huvud- och underkategorier med `flow_type` samt svensk standardmall (13 huvudkategorier & 43 underkategorier), plus familjemedlemmar & inbjudningar (`/api/family/members.php`).

  * [x] **Excel Seed Importer (`XlsxReader.php`, `ExcelSeedImporter.php`, `/api/import/excel-seed.php`):** Ren PHP `.xlsx`/`.xlsm`-parser (`ZipArchive` + `SimpleXML`) som importerar kategoriträd och prioriterade kategoriregler från `Ekonomiuppföljning v4.xlsm` (fliken `Hjälp data`, inkl. `always_review = 1` för Ellevio/Fortum) samt komplett månadsbudget från `Budgetuträkning 2026 ny.xlsx` (flikarna `Budget utgifter`, `Budget inkomster`, `Budget Diagram` och `Avstämning!C1`, inkl. `0 kr`-kategorier och kontrollerade årssummor) med omedelbar radering av källfil i `try ... finally`.

  * [x] **Budget & Prognos (`/budget`, `BudgetAndForecastEngine.php`, `/api/budget/{index,revisions}.php`, `budget.js`, `admin.js`):** 12-månaders matris med sticky kolumner, tangentbordsnavigering, snabbverktyg (*Samma alla månader*, *Fördela kvartalsvis*, *Kopiera föregående år*), löpande budgetrevidering (`effective_from_month` med jämförelse mot v1) samt deterministisk helårsprognos (`bcmath`, 0 AI-tokens) och CLI-verifiering (`tests/verify_phase1_2.php`).

### Fas 1.3: Transaktionsimport & 4-stegs Hybrid Kategorisering *(Levererad)*

**Mål:** Möjliggöra ren, dubblettfri import av banktransaktioner med snabb hybrid kategorisering, splittar och extraordinära poster.

* **Leveranser:**

  * [x] `SkandiabankenImporter.php` (`.xlsx`, `.csv` i UTF-8/Windows-1252 och förberedd text-PDF via `zlib` för bankkonton och kreditkort) + `GenericBankCsvImporter.php` med `column_header_aliases` samt `BankRowNormalizer.php`.

  * [x] `BankImportService.php`: `Intra_Day_Sequence` + SHA-256 `Row_Hash`-deduplicering, karantänkö (`import_staging_rows`), batchhistorik med one-click rollback (`/api/import/{bank,quarantine,rollback}.php`) samt omedelbar `unlink()`-radering av källfiler.

  * [x] `TransferMatcher.php` (automatisk matchning av interna överföringar och kreditkortsbetalningar inom ±3 bankdagar).

  * [x] `CategorizationPipeline.php`: Statiska regler → Kontextuella belopps-/kontoregler (t.ex. Ellevio/Fortum) → Batchad AI-kategorisering via `MindStudioClient.php` (PII-tvättad) + `AiUsageLogger.php` (`ai_usage_logs`) → Human-in-the-Loop (`TransactionService.php`, `RuleService.php`, `/api/transactions/*`, `/api/rules/index.php`).

  * [x] **Transaktionsvy & Granskningskö (`/transactions`, `/import`, `/admin`):** Sök/filter, snabbgranskning av AI-förslag (1-klicksgodkännande, batchgodkännande + *"Skapa regel"*), inline-kategorisering, split-modal (`SplitService.php`, `transaction_splits`), toggle för extraordinära poster (`is_extraordinary`), import-/karantän-/rollback-vy samt regeladministration i `/admin` och CLI-verifiering (`tests/verify_phase1_3.php`).

### Fas 1.4: Investeringsmodul (Okalen-kärna) & Avanza Pensionsfilter *(Levererad)*

**Mål:** Lyfta in Okalens deterministiska investeringsmotor anpassad för multi-tenant och familjens Avanza-konton utan att blanda in privata pensionskonton.

* **Leveranser:**

  * [x] `AvanzaAccountGate.php` (`/api/import/{avanza,avanza-gate,ignored-accounts}.php`) + UI-dialog i `/import` för att permanent ignorera privata pensionskonton (`ignored_external_accounts`) eller koppla nya familjekonton vid uppladdning.

  * [x] `AvanzaCsvImporter.php` (`transaktioner.csv`), `AvanzaPositionsImporter.php` (`positioner.csv`) och `CorporateActionEngine.php` (20-beteendens GAV i `bcmath`, splits med automatisk ISIN-länkning via `parent_asset_id`, nyemissioner, inlösen, `FX=1.0`-karantän).

  * [x] Delad global marknadsdatasynk (`global_assets`, `daily_prices`, `fx_rates`, `PriceSyncService.php`, `/cron/sync_prices.php`, `POST /api/investments/sync-prices.php`).

  * [x] **Investeringsvy (`/investments`, `/investments/asset/{id}`, `PortfolioOverviewService.php`, `/api/investments/{overview,asset}.php`, `investments.js`):** Kontomatris för familjens Avanza-konton, innehavstabell (`Parent_Asset_ID`-hopslagning, `ACTIVE`/`EXITED`-filter), avkastningsgraf mot OMXSPI samt drill-down till enskilt värdepapper och CLI-verifiering (`tests/verify_phase1_4.php`).

### Fas 1.5: PC-Dashboard, 3-nivåers Drill-down, OCR-staging & AI-Chatt

**Mål:** Knyta ihop hela familjeekonomin på en blixtsnabb PC-landningssida med full drill-down, bild-/PDF-import och AI-chatt.

* **Leveranser:**

  * **PC-Dashboard (`/`):** Global kontrollrad (period, *Exkl./Inkl. extraordinära*, *Inkl. fastigheter/bolån*), 5 KPI-kort, Budget vs. Utfall & Helårsprognos per huvudkategori, Balans- & Kontostatus med likviditets-/nettoförmögenhetskurva samt Åtgärdskort.

  * **3-nivåers Drill-down:** Klick från huvudkategori → underkategorier → filtrerade transaktioner med direktredigering.

  * **OCR/Vision-staging (`VisionOcrStagingAdapter.php`):** Uppladdning av skärmdumpar (PNG/JPG/WebP) och ostrukturerade PDF:er → MindStudio Vision → granskningsvy → sparande + omedelbar filradering.

  * **AI-Chatt (`ChatContextBuilder.php`, `ChatService.php`):** Slide-over-drawer + `/chat` med familjens budget-, likviditets-, skuld- och portföljkontext, 3-läges modellväljare, 8-meddelandens fönster, upp till 4 inline ApexCharts per svar samt live AI-kostnadsvy i `/admin`.

### Fas 2.1: Avancerad Investerings-AI (v2.0 — Valbar utbyggnad från Okalen)

* 6-sektions kvartalsrapportanalys (`ReportIngestionService`, `ReportTextExtractor`, `ReportAnalysisService`) + pure-PHP PDF 1.4-export (`SimpleSwedishPdfWriter`).

* Dagligt nyhetssvep (`DailyNewsSweepService`) och fredags-veckobrev (`WeeklyNewsletterService`) anpassat per `family_id`.

### Fas 2.2: Mobilversion (v2.0 — PWA-anpassad)

* Komprimerad 4-fliks mobilvy (*Översikt*, *Granska*, *Ladda upp*, *Chatt*) med fokus på månadsstatus mot budget, aktuella kontosaldon, snabb AI-kategorisering och skärmdumpsuppladdning direkt från telefonen.

---

## Ändringshistorik

| Version | Datum | Ändring |
| :--- | :--- | :--- |
| v1.0 | 2026-12-15 | Ursprunglig implementeringsplan och RTM (Fas 1.1–2.2) samt leveransmarkering av Fas 1.1. |
| v1.1 | 2026-12-15 | Lade till `VERSION` och `AppVersion.php` under Fas 1.1 samt införde standardiserad dokumentversionshantering. |
| v1.2 | 2026-12-15 | Markerade samtliga leveranser i Fas 1.2 (Konton, Kategorier, Excel Seed, Familjemedlemmar, Budget & Prognos) som levererade. |
| v1.3 | 2026-12-15 | Uppdaterade Fas 1.2 Excel Seed Importer-beskrivningen till att spegla läsning från `Budget utgifter`, `Budget inkomster`, `Budget Diagram` och `Avstämning!C1` istället för `Inmatning budget`. |
| v1.4 | 2026-12-15 | Markerade samtliga leveranser i Fas 1.3 (Bankimport, Karantän, Rollback, TransferMatcher, 4-stegs CategorizationPipeline, SplitService, Extraordinära poster & PC-vyer) som levererade. |
| v1.5 | 2026-12-15 | Markerade samtliga leveranser i Fas 1.4 (AvanzaAccountGate, AvanzaCsvImporter, AvanzaPositionsImporter, CorporateActionEngine, PriceSyncService, PortfolioOverviewService, `/investments`-vyer & `tests/verify_phase1_4.php`) som levererade. |