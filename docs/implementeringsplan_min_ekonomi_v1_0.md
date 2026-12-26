# Implementeringsplan: Min Ekonomi (v1.15)

> **Version:** v1.15 | **Senast uppdaterad:** 2026-12-26

Denna implementeringsplan kartlägger utvecklingen av **Min Ekonomi** steg för steg mot samtliga krav i **Kravspecifikation** och **Arkitekturspecifikation**. Planen är sekvenserad så att den deterministiska databas-, säkerhets- och bokföringskärnan byggs och verifieras innan AI-flöden kopplas på.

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
| **FR-4.6 – FR-4.8** | Generell självlärande importmotor (4 kanoniska måldomäner, `import_profiles`, MindStudio `analyze_import_format`, Universal Pre-Import Gate & `ACCOUNT_BALANCES`-rollback) | **Fas 1.4.5** | 
| **FR-4.4** | Tvåspårsimport Spår 2: MindStudio `extract_document_rows` för PDF & skärmdumpar med `bcmath`-saldokontroll och redigerbar Universal Pre-Import Gate | **Levererad (v0.8.0)** | 
| **FR-6.2 & FR-7.1–7.2** | PC-dashboard (KPI:er, Budget vs. Utfall, Balans), 3-nivåers drill-down & AI-chatt | **Levererad (Fas 1.5 / v1.0.0)** | 
| **FR-6.3** | Avancerad investerings-AI (6-sektions rapportanalys, PDF-export, nyhetssvep, veckobrev, djupkopplad chatt) | **Levererad (Fas 2.1 / v2.0.0)** | 
| **FR-7.3** | Komprimerad mobilversion (4-fliks PWA-vy) | **Levererad (Fas 2.2 / v2.3.0)** | 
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

### Fas 1.4.5: Generell & Självlärande Importmotor (Formatprofiler, Universal Gate & MindStudio `analyze_import_format`) *(Levererad)*

**Mål:** Generalisera importlagret så användaren kan ladda upp filer från valfri bank, kortutgivare, mäklare, fondplattform eller långivare via en enhetlig uppladdningsyta — med självlärande SHA-256-formatprofiler (0 AI-tokens vid återigenkänning), AI-assisterad formatanalys vid nytt/ändrat format och obligatorisk bekräftelsegate vid osäkerheter.

* **Leveranser:**

  * [x] **Databasmigrering (34 → 37 tabeller):** Skapat `import_profiles`, `account_import_aliases` och `import_staging_sessions` i `database/schema.sql`, idempotent migrationsskript `database/migrations/2026_12_25_phase1_4_5_universal_import.sql` samt global seed i `database/seed.sql` för Skandiabanken och Avanza; utökat `import_batches` (`import_profile_id`, `ACCOUNT_BALANCES`, `UNIVERSAL_IMPORT`) och `ai_usage_logs` (`ANALYZE_IMPORT_FORMAT`) samt generaliserat `CryptoService::buildSourceAccountBlindIndex()` & `encryptJsonPayload()`.

  * [x] **Backend-pipeline & API:** Implementerat `TabularFileExtractor`, typade platshållare i `PiiScrubber::scrubForFormatAnalysis()` (`<ACCOUNT_NO_1>`, `<CARD_NO_1>`, `<IBAN_1>`, `<SSN_1>`), `ImportProfileMatcher` (SHA-256-fingeravtryck + schema-drift 75–99 %), `ImportFormatAnalyzer` (`MindStudioClient::analyzeImportFormat()` + defensiv sanitisering), `UniversalImportGate` (krypterad staging-session 24 h TTL + omedelbar `@unlink()`), `CanonicalImportDispatcher`, `BalanceImportService` (inkl. rollback-stöd i `BankImportService::rollbackBatch()`), endpoints `/api/import/{universal,universal-confirm,profiles}.php`, config-nycklar (`analyze_import_workflow`, `import_auto_confidence`) samt städning av utgångna staging-sessioner i `/cron/cleanup_tmp_uploads.php`.

  * [x] **Frontend i `/import` (`import.js`):** Enhetlig drag-and-drop-uppladdning utan krav på bankflik, grön profil-badge vid direktträff, 2-stegs Universal Pre-Import Gate-modal (Steg A: Format & live-förhandsvisning av 5 tolkade rader direkt från PHP-parsern, Steg B: Konton & källa med *Koppla* / *Skapa nytt* / *Ignorera permanent* / *Standardkonto* + RBAC för `FAMILY_MEMBER`) samt fliken **Formatprofiler & Alias**.

  * [x] **CLI-verifiering (`tests/verify_phase1_4_5.php`):** Testat PII-platshållare (inkl. bevarat ISIN), Blind Index-bakåtkompatibilitet, mockade MindStudio-svar (Nordnet `INVESTMENT_TRANSACTIONS`, Amex `BANK_TRANSACTIONS` med teckenvändning och `mode: NONE`, SBAB `ACCOUNT_BALANCES` med defensiv sanitisering av `"balance_date": "Exportdatum:"`, hallucinerad placeholder & konfidensspärr vid `uncertainties`), schema-drift, återigenkänning med 0 AI-tokens, saldosnapshot-rollback, RBAC och omedelbar filradering.

### Fas 1.5: PC-Dashboard, 3-nivåers Drill-down, AI-Chatt & Live AI-kostnadsvy *(Levererad — Min Ekonomi v1.0.0 / Fas 1 komplett)*

**Mål:** Knyta ihop hela familjeekonomin på en blixtsnabb PC-landningssida med full 3-nivåers drill-down, krypterad AI-chatt och live AI-kostnadsuppföljning (PDF-/skärmdumpsimporten från den ursprungliga planen levererades redan i v0.8.0 via tvåspårsmodellen).

* **Leveranser:**

  * [x] **PC-Dashboard (`/` via `DashboardAnalyticsService.php`, `/api/dashboard/overview.php`, `dashboard.js`, `charts.js`):** Global kontrollrad (år, period `YTD`/`MONTH`/`FULL_YEAR`, budgetversion `Aktuell`/`v1`, *Exkl./Inkl. extraordinära*, *Inkl. fastigheter & bolån*, snabbknapp *Fråga AI om denna vy*), 5 `bcmath`-beräknade KPI-kort (Inkomster, Utgifter, Helårsprognos resultat, Sparkvot %, Nettoförmögenhet & Likviditet med prioritetsregel mot dubbelräkning på `INVESTMENT`), Budget vs. Utfall & Helårsprognos per huvudkategori, månadsvis kassaflöde & ackumulerad prognos (ApexCharts), Balans- & Kontostatus i 6 kontoklasser med maskade suffix och avstämningsprickar, likviditets-/nettoförmögenhetskurva samt Åtgärdskort.

  * [x] **3-nivåers Drill-down (`dashboard.js`, `transactions.js`, `TransactionService.php`, `/api/transactions/list.php`):** Inline-expandering från huvudkategori (Nivå 1) → underkategorier (Nivå 2) → filtrerad `/transactions`-vy (Nivå 3) med URL-parametrar (`year`, `month`, `category_group_id`, `category_id`, `include_extraordinary`, `needs_review`), brödsmula tillbaka (*Tillbaka till Ekonomiöversikt*) och direktredigering.

  * [x] **OCR/Vision- & PDF AI-extraktion (Spår 2 — levererad i v0.8.0):** Uppladdning av PDF och skärmdumpar (PNG/JPG/WebP) routas direkt till `AiDocumentExtractor` (`MindStudioClient::extractDocumentRows()` → `extract_document_rows`), verifieras deterministiskt med `bcmath`-saldokontroll, raderar originalfilen omedelbart, granskas i redigerbar `UniversalImportGate`-modal (utan formatprofil) och skrivs via `CanonicalImportDispatcher` med full rollback (`tests/verify_ai_document_import.php`).

  * [x] **AI-Chatt (`ChatContextBuilder.php`, `ChatService.php`, `MindStudioClient::financeChat()`, `/api/chat/{send,history}.php`, `chat.js`):** Helvy `/chat` + global slide-over-drawer (`max-w-[520px]`), kompakt PII-tvättad familjekontext, 3-läges modellväljare (`Snabb`/`Standard`/`Djupanalys`), 8-meddelandens historikfönster, AES-256-GCM-krypterad lagring i `chat_messages`, XSS-säker Markdown-rendering, defensivt sanitiserade inline ApexCharts (max 4 per svar), klickbara uppföljningschips och diskret kostnadsbadge per svar.

  * [x] **Live AI-kostnadsvy (`AiUsageService.php`, `/api/admin/ai-usage.php`, `admin.js`):** Flik *AI-användning & Kostnad* (`FAMILY_ADMIN`: familjens total, per månad/workflow/användare) och *Min AI-användning* (`FAMILY_MEMBER`: enbart egen förbrukning) samt aggregerad systemöversikt för `SYSTEM_ADMIN` (`scope=system`), KPI-kort och staplad ApexCharts-månadsgraf.

  * [x] **Verifiering & v1.0.0-release (`tests/verify_phase1_5.php`, migrering `2026_12_25_phase1_5_dashboard_chat_usage.sql`):** 18/18 tester godkända för Dashboard (`bcmath`), `ChatContextBuilder` (0 PII-läckage), `ChatService` (kryptering, 8-meddelandens fönster, diagramsanitisering, `FINANCE_CHAT`-loggning, RBAC/tenant-isolering) och `AiUsageService`; samtliga regressionssviter gröna. **Fas 1 komplett (v1.0.0).**

### Fas 2.1: Avancerad Investerings-AI (v2.0 — Okalen-paritet)

Detaljerad specifikation, gap-analys, databasmigrering (37 → 47 tabeller), MindStudio-kontrakt, RBAC-matris och deploychecklista finns i **[docs/implementeringsplan_fas2_1_okalen_paritet.md](implementeringsplan_fas2_1_okalen_paritet.md)**.

* **Spikade arkitekturbeslut:** Tenant-isolerad rapportlagring i `storage/reports/{raw,generated,backups}/<family_id>/` (privata bank-/Avanza-filer raderas fortsatt via `unlink()`), per-funktion MindStudio App-ID-nycklar med automatisk fallback till `mindstudio.app_id`, samt fyra separat verifierbara delsteg (`tests/verify_phase2_1a.php` – `tests/verify_phase2_1d.php`).

* [x] **Fas 2.1a — Databasgrund, Investeringskärna, Kurssynk-indikatorer & Tillgångsregister (`v1.1.0`, `tests/verify_phase2_1a.php` 37/37 OK):** 5-stegs status (`ACTIVE`/`INDIRECT_HOLDING`/`WATCHLIST`/`EXITED`/`DELISTED_FROZEN`), `underlying_asset_id` (`LONG`/`INVERSE`), `CORPORATE_ACTION_SUB`-härdning, `Parent_Asset_ID`-länkare, `sectors`/`kpi_definitions` (10 globala sektorer, 30 KPI:er), Wilder's `RSI_14` + `1V`/`1M` + `AVANZA:<orderbookId>` + dynamiska FX-valutor, `Database::reset()/reconnect()`, MindStudio App-ID-fallback & multi-step `_debugInfo`, CSRF auto-heal, ny flik *Investeringsregister & Sektorer* i `/admin` samt uppgraderad `/investments`- och detaljvy.

* [x] **Fas 2.1b — Kvartalsrapportanalys (6 sektioner), Lättläst omskrivning & Pure-PHP PDF-export (`v1.2.0`, `tests/verify_phase2_1b.php` 31/31 OK):** `ReportTextExtractor`, `ReportIngestionService`, `ReportAnalysisService`, `SimpleSwedishPdfWriter` (PDF 1.4 med WinAnsi ÅÄÖ), `ReportPdfGenerator`, `FinancialGlossaryLoader` (21 begrepp), 8 API-endpoints under `/api/reports/*`, `valuation-gauge.js`, `report-viewer.js`, värderingsband i kursgrafen samt panelen *Rapportverktyg & PDF* i `/admin` (batch-PDF + lättläst omskrivning med backup och låsta värderingsband).

* [x] **Fas 2.1c — Entitetsupptäckt, Dagligt nyhetssvep, Fredags-veckobrev & On-demand bolagsanalys (`v1.3.0`, `tests/verify_phase2_1c.php` 34/34 OK):** `EntityDiscoveryService`, `DailyNewsSweepService`, `WeeklyNewsletterService` (Outlook-säker HTML & `Mailer::send`), `/api/news/*`, `/api/admin/news-sources.php`, `/api/investments/refresh-analysis.php`, `cgi-fcgi`-säkra `cron/daily_news.php` & `cron/weekly_newsletter.php` med opt-in familjeloop, ny SPA-vy `/news`, nyhetsremsa på `/investments`, *Senaste analys*-kort på `/investments/asset/{id}` samt fliken *Nyheter & Veckobrev* i `/admin`.

* [x] **Fas 2.1d — AI-Chatt Djupkoppling, Familjens baskontext & UX-paritet (`v2.0.0`, `tests/verify_phase2_1d.php` 18/18 OK):** Berikad `ChatContextBuilder` (värderingsband, RSI, 1V/1M/52V, statusar, `focused_asset` med 6-sektionsrapport + 5 nyheter + kopplade certifikat, redigerbar `ai_base_context` per familj via `/api/admin/ai-context.php`, `PiiScrubber::scrubPublicFinanceArray()`), `ChatException`, `chat_sessions.context_family_asset_id`, GFM Markdown-tabeller, kopieringsknappar, `Shift+Enter`, `[[CHART:i]]` inline, `stacked`/`sort` i `charts.js`, *"Fråga AI om detta bolag"*, kompakt värderingsmätare i innehavstabellen och uppdaterad AI-kostnadsgraf med färger för alla 10 workflows + `SYSTEM_CRON`. **Hela Fas 2.1 komplett (v2.0.0).**

### Fas 2.2: Mobilversion (PWA-anpassad), Direktinloggning & Ikoner *(Levererad — v2.3.0)*

* [x] **4-fliks PWA-mobilvy (`public/assets/mobile.js`, `styles.css`, `chat.js`, `app.js`):** Aktiveras automatiskt under `768px` (eller `?view=mobile` för PC-test) utan regressioner på PC-vyn (`≥ 1280px`). Innehåller *Översikt* (månadsväljare, `Inkl. bostad/lån` & `Inkl. pension`, 2×2 KPI-kort, kategoristatus med drill-down-sheet, kontosaldon), *Granska* (svepbar kortkö med `Godkänn`, sökbar `Byt kategori`, `Extraordinär`, `+ Skapa regel` för `FAMILY_ADMIN`), *Ladda upp* (fil-/kamerauppladdning, mobilanpassad Universal Pre-Import Gate med `bcmath`-saldokontroll och `PENSION`-stöd) och *Chatt* (fullhöjdsmobilläge med historik-sheet).
* [x] **PWA Manifest, Säkerhetshärdad Service Worker & Ikoner:** `public/manifest.webmanifest`, `public/sw.js` (cachar ALDRIG `/api/*`, `/login`, `/invite`, `/auth`, icke-`GET`, `Authorization`/`X-CSRF-Token` eller HTML; svensk offline-sida; `CLEAR_CACHES` vid utloggning) samt 8 PHP GD-genererade ikon-/favikonvarianter från `logo-source.png` (`favicon-16x16.png`, `favicon-32x32.png`, `favicon.ico`, `logo-mark.png`, `icon-192.png`, `icon-512.png`, `apple-touch-icon.png`, `icon-maskable-512.png`).
* [x] **Direktinloggning via Magic Link (`Auth.php`, `Mailer.php`, `request-link.php`, `verify.php`, `app.js`):** Enkelt klick-flöde utan 2-siffrig kontrollkod (matchar Min Lista & Min Meny), med read-only anti-prefetch GET-inspektion (`inspectMagicLink`), same-browser `HttpOnly`-cookie (`minekonomi_login_ctx`), engångsförbrukning, 15 min TTL, rate-limiting (5/e-post, 15/IP per 15 min), `session_regenerate_id(true)`, `audit_logs` och verifierat via `tests/verify_phase2_2_pwa.php`.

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
| v1.6 | 2026-12-25 | Lade till ny delfas **Fas 1.4.5** (Generell & Självlärande Importmotor: `FR-4.6 – FR-4.8`, `import_profiles`, `account_import_aliases`, `import_staging_sessions`, MindStudio `analyze_import_format`, Universal Pre-Import Gate & `BalanceImportService`) i RTM och fasplan samt kopplade Fas 1.5 OCR/Vision-staging till samma gate och dispatcher. |
| v1.7 | 2026-12-25 | Markerade samtliga leveranser i **Fas 1.4.5** (37-tabellers schema + migrationsfil, `TabularFileExtractor`, `ImportProfileMatcher`, `ImportFormatAnalyzer`, `UniversalImportGate`, `CanonicalImportDispatcher`, `BalanceImportService`, endpoints `/api/import/{universal,universal-confirm,profiles}.php`, `import.js` & `tests/verify_phase1_4_5.php`) som levererade. |
| v1.8 | 2026-12-25 | Markerade `FR-4.4` (PDF- och skärmdumpsimport via MindStudio `extract_document_rows`, `bcmath`-saldokontroll och redigerbar staging i tvåspårsmodellen) som levererad i v0.8.0. |
| v1.9 | 2026-12-25 | Markerade samtliga leveranser i **Fas 1.5** (`PC-Dashboard`, `3-nivåers drill-down`, `AI-chatt` med `finance_chat`, `Live AI-kostnadsvy` & `tests/verify_phase1_5.php`) som levererade samt **Fas 1 (v1.0.0)** som komplett. |
| v1.10 | 2026-12-26 | Kompletterade Fas 2.1 med etappindelning (2.1a–2.1d) och länk till detaljerad implementeringsplan [implementeringsplan_fas2_1_okalen_paritet.md](implementeringsplan_fas2_1_okalen_paritet.md). |
| v1.11 | 2026-12-26 | Markerade **Fas 2.1a** som levererad (`v1.1.0`, migrering `2026_12_26_phase2_1a_investment_core.sql`, `tests/verify_phase2_1a.php` 37/37 OK). |
| v1.12 | 2026-12-26 | Markerade **Fas 2.1b** som levererad (`v1.2.0`, migrering `2026_12_26_phase2_1b_reports.sql`, `tests/verify_phase2_1b.php` 31/31 OK). |
| v1.13 | 2026-12-26 | Markerade **Fas 2.1c** som levererad (`v1.3.0`, migrering `2026_12_26_phase2_1c_news_newsletter.sql`, `tests/verify_phase2_1c.php` 34/34 OK). |
| v1.14 | 2026-12-26 | Markerade **Fas 2.1d** och hela **Fas 2.1 (v2.0.0)** som levererad i RTM och fasplan (migrering `2026_12_26_phase2_1d_chat_context.sql`, `tests/verify_phase2_1d.php`). |
| v1.15 | 2026-12-26 | Markerade **Fas 2.2 (`FR-7.3` — PWA 4-fliks mobilvy, säkerhetshärdad Service Worker, nya ikoner/favikoner samt direktinloggning via Magic Link utan kontrollkod)** som levererad (`v2.3.0`, `tests/verify_phase2_2_pwa.php`). |