# Kravspecifikation: Min Ekonomi (v1.1)

> **Version:** v1.1 | **Senast uppdaterad:** 2026-12-15

## 1. Projektöversikt & Mål
* **Syfte:** En webbapplikation för att budgetera, följa upp kassaflöde, hantera skulder/fordringar samt spåra familjens sparande och investeringar.
* **Målgrupp & Multi-Tenant:** Byggd från grunden som en **multi-tenant-applikation** för att kunna hantera flera helt isolerade familjer. Nya familjer skapas och bjuds in av `SYSTEM_ADMIN` (ingen publik självregistrering).
* **Huvudmål:** Kombinera deterministisk familjeekonomi (budget, transaktioner, likviditet, nettoförmögenhet och Avanza-investeringar) med AI-assisterad kategorisering, skärmdumps-/PDF-tolkning och en interaktiv AI-chatt — med högsta möjliga datasäkerhet (krypterade kontonummer), noll AI-matematik (*Zero AI Math*) och låg driftskostnad på Miss Hosting.
* **Plattformsstrategi:** Optimerad för **PC-användning (≥ 1280px)** i Fas 1 med tät, tydlig dashboard och drill-down i flera steg. En mer begränsad och snabbarbetad **mobilversion (PWA-anpassad)** levereras i Fas 2.

---

## 2. Fasindelning
* **Fas 1 (Kärna & Lansering v1.0):**
  * Multi-tenant, 3-nivåers RBAC och lösenordslös Magic Link-inloggning.
  * AES-256-GCM-kryptering av bankkontonummer + Blind Index.
  * Komplett balansräkning: Bankkonton (Skandiabanken m.fl.), Kreditkort, Investeringskonton (Avanza med pensionsfilter), Fordringar/Utlägg samt Bolån/Skulder.
  * Engångsimport av kategoriregler (232 st) och budgetar (2025–2026) från befintliga Excel-filer; ren transaktionsimport direkt från bank och Avanza.
  * Månadsbudget med löpande revidering, extraordinära poster, splittade transaktioner och helårsprognos.
  * Hybrid 4-stegs kategorisering (interna överföringar → statiska regler → kontextuella belopps-/kontoregler → batchad AI + granskningskö).
  * Deterministisk investeringsmodul (Okalen-kärna: Avanza CSV, 20-beteendens corporate actions, GAV, daglig kurssynk) + interaktiv AI-chatt.
  * PC-dashboard med 3-nivåers drill-down och förberedd OCR/Vision-staging för skärmdumpar och PDF:er.
* **Fas 2 (Utbyggnad v2.0):**
  * Avancerad investerings-AI från Okalen (6-sektions kvartalsrapportanalys med pure-PHP PDF-export, dagligt nyhetssvep och fredags-veckobrev).
  * Dedikerad, komprimerad mobilvy (4 bottenflikar: *Översikt*, *Granska*, *Ladda upp*, *Chatt*).

---

## 3. Funktionella krav (FR)

### 3.1 Multi-tenant, Autentisering & Behörigheter (RBAC)
* **FR-1.1 (Multi-tenant-isolering):** Varje familj (*tenant*) har en unik `family_id`. Samtliga konton, transaktioner, budgetar, kategorier, regler, investeringar och chattar är strikt isolerade per `family_id`.
* **FR-1.2 (Inbjudningsbaserad onboarding):** Endast `SYSTEM_ADMIN` kan skapa nya familjer och skicka inbjudan till en familjs första `FAMILY_ADMIN`. Därefter bjuder `FAMILY_ADMIN` själv in övriga familjemedlemmar.
* **FR-1.3 (Tre användarroller):**
  * **`SYSTEM_ADMIN` (Appägare/Utvecklare):** Skapar/inaktiverar familjer, hanterar globala bank-/importmallar, övervakar global kurssynk, systemhälsa och totala AI-kostnader per familj. Har i normalläget ingen insyn i andra familjers dekrypterade kontonummer eller privata transaktioner.
  * **`FAMILY_ADMIN` (Familjeadministratör):** Full åtkomst inom den egna familjen — hanterar familjemedlemmar, konton, Avanza-kontofilter (familj vs. ignorerade pensionskonton), kategorier, budgetar, kategoriseringsregler, filimporter, karantän, avstämning samt ser familjens totala AI-kostnad.
  * **`FAMILY_MEMBER` (Familjemedlem):** Full läsåtkomst till familjens dashboard, budget, transaktioner och investeringar; kan kategorisera/flagga/splitta transaktioner, ladda upp underlag (CSV/Excel/skärmdump/PDF till staging), använda AI-chatt och se egen AI-användning.
* **FR-1.4 (Lösenordslös Magic Link & Sessionslogg):** Cross-Device Magic Link-inloggning med 2-siffrig kontrollkod, konfigurerbar inaktivitetstimeout (15 min–8 tim), server-side sessionsstädning, CSRF-skydd samt revisionslogg (`user_sessions`, `audit_logs`).

### 3.2 Konton, Kryptering, Fordringar & Skulder
* **FR-2.1 (Sex kontoklasser för komplett balansräkning):**
  1. `LIQUID_BANK`: Lönekonton, Allkonto, banksparkonton (t.ex. Skandiabanken).
  2. `CREDIT_CARD`: Kreditkort (utestående skuld dras automatiskt från disponibel likviditet).
  3. `INVESTMENT`: Värdepapperskonton och investeringssparkonton (Avanza ISK, KF, AF, Bilspar, Sparkonto).
  4. `RECEIVABLE`: Fordringar & utlägg (t.ex. tjänstekort mot arbetsgivare, privata lån/utlägg till anhöriga).
  5. `LIABILITY`: Bolån (permanentbostad), fritidshuslån (Norrfjärd), CSN och övriga lån.
  6. `MANUAL_ASSET` *(valfritt)*: Uppskattade realtillgångar (t.ex. bostad/fritidshus) med av/på-switch på dashboarden.
* **FR-2.2 (Applikationskryptering av känsliga fält):** Bankkontonummer, clearingnummer, kortnummer och lånenummer får **aldrig** lagras i klartext i databasen. De krypteras med AES-256-GCM (per-tenant härledd nyckel) och matchas vid filimport via ett kryptografiskt Blind Index (HMAC-SHA256). I UI visas enbart visningsnamn och maskat suffix (t.ex. `Allkonto (****-4)`).
* **FR-2.3 (Avslutade konton & saldokontrollpunkter):** Konton kan arkiveras med bevarad historik och stödjer ingående balanser samt manuella saldokontrollpunkter (*checkpoints*) för löpande avstämning.
* **FR-2.4 (Skuld- & fordringsuppföljning):** Skulder och fordringar uppdateras via kopplade amorterings-/utläggstransaktioner eller periodiska saldosnapshots. Dashboarden visar både **Likvid nettoförmögenhet** och **Total nettoförmögenhet** (inkl. skulder).

### 3.3 Kategorier, Familjebudget & Prognos
* **FR-3.1 (Tvånivå-kategorihierarki):** Varje familj hanterar egna **Huvudkategorier** (`category_groups`) och **Underkategorier** (`categories`) med ekonomisk roll: `INCOME`, `EXPENSE`, `SAVING`, `INTERNAL_TRANSFER`, `REIMBURSABLE` (tjänsteutlägg/fordringar) samt `DEBT_AMORTIZATION` (amortering skild från ränta).
* **FR-3.2 (Säsongsanpassad månadsbudget):** Budget anges per underkategori och månad (jan–dec) med snabbverktyg (*Samma alla månader*, *Kvartalsvis*, *Kopiera föregående år*).
* **FR-3.3 (Löpande budgetrevidering):** Budgeten kan justeras under pågående år (t.ex. fr.o.m. 1 juli) genom en ny budgetversion med `effective_from_month`, så historiska månader behåller sin då gällande budget medan framtida månader uppdateras. Användaren kan jämföra utfall mot både *Ursprunglig budget* och *Aktuell reviderad budget*.
* **FR-3.4 (Deterministisk helårsprognos):** Per kategori och totalt beräknas automatiskt:
  $$\text{Helårsprognos} = \text{Utfall YTD} + \sum \text{Budget för återstående månader}$$
  inklusive ackumulerad budgetavvikelse (kr och %) samt sparkvot.

### 3.4 Multi-format Import, Avanza-pensionsfilter & Filradering
* **FR-4.1 (Engångsimport av regler & budgetar från befintlig Excel):** Ren PHP `.xlsx`/`.xlsm`-importerare som laddar in kategoriträd, 232 prioriterade kategoriregler från `Ekonomiuppföljning v4.xlsm` samt 2025–2026-budgetar från `Budgetuträkning 2026 ny.xlsx`. Själva transaktionerna importeras rent direkt från bank och Avanza.
* **FR-4.2 (Deterministisk bank- & mäklarimport — 0 AI-tokens):**
  * **Skandiabanken:** Import av `.xlsx` och `.csv` för bankkonton och kreditkort samt förberedd modul för text-PDF.
  * **Generisk bankadapter:** Konfigurerbar kolumnmappning (`column_header_aliases`) så andra familjer/banker (SHB, SEB, Swedbank, Nordea m.fl.) kan importera CSV/Excel utan kodändring.
  * **Avanza:** Import av `transaktioner.csv` och `positioner.csv` med Okalens 20-beteendens corporate action-motor (splits med ISIN-byte, nyemissioner, inlösen, källskatt, utdelning, preliminär utlandsaffär-karantän vid `FX = 1.0`).
* **FR-4.3 (Avanza Kontofiltrering — Familj vs. Privat Pension):**
  * Varje Avanza-fil passerar en **Pre-Import Account Gate** innan data skrivs till databasen.
  * Kontonummer hashas i minnet (Blind Index) och klassificeras som:
    1. **Registrerat familjekonto (`accounts`):** Importeras normalt.
    2. **Permanent ignorerat konto (`ignored_external_accounts`, t.ex. privata pensionskonton):** Hoppas över helt — ingen transaktion, position eller `raw_row_json` sparas i databasen.
    3. **Okänt konto:** Importen pausar och låter `FAMILY_ADMIN` välja **[Lägg till som familjekonto]** eller **[Ignorera permanent]**.
* **FR-4.4 (Skärmdumpar & ostrukturerade PDF:er via AI Vision/OCR):** Uppladdning av PNG/JPG/WebP eller skannad PDF skickas till ett multimodalt AI-flöde som extraherar transaktioner eller kontosaldon till en **Staging-granskningsvy** där användaren verifierar innan sparande.
* **FR-4.5 (Idempotens, Karantän, Rollback & Omedelbar filradering):** `Intra_Day_Sequence` + SHA-256 `Row_Hash` förhindrar dubbletter; okända format hamnar i karantän; hela batcher kan rullas tillbaka med ett klick. **Uppladdade källfiler raderas omedelbart (`unlink()`)** efter slutförd eller avbruten import (med nattlig städ-cron efter 24 h som skyddsnät).

### 3.5 Transaktionshantering, Hybrid Kategorisering & Extraordinära Poster
* **FR-5.1 (Fyrstegs Hybrid Kategoriseringsmotor):**
  1. **Intern överföring & kreditkortskvittning:** Parar flöden mellan familjens egna konton (`is_internal_transfer = 1`).
  2. **Statiska textregler (0 kr AI):** Prioriterade nyckelordsregler (`contains` / `starts_with` / `regex`).
  3. **Kontextuella mönsterregler (0 kr AI):** Regler baserade på kombinationen **Beskrivning + Konto + Beloppsintervall + Månad/Säsong** samt flaggan `always_review` för tvetydiga leverantörer (t.ex. *Ellevio* och *Fortum* där belopp/säsong skiljer *Hus - el* från *Nfj - el*).
  4. **Batchad AI-kategorisering + Granskningskö:** Återstående/tvetydiga rader (tvättade från kontonummer) skickas i batch till billig AI-modell som returnerar `{category_id, confidence_pct, reason}`. Poster under tröskelvärde (eller med `always_review`) hamnar i en snabb **Att granska-kö** där användaren kan godkänna, byta kategori eller skapa ny regel med ett klick.
* **FR-5.2 (Extraordinära poster):** Varje transaktion eller splittrad kan flaggas med `is_extraordinary = 1` + anteckning. Samtliga budget- och utfallsvyer har en global växlare: **Exkl. extraordinära (standard)** / **Inkl. extraordinära** / **Endast extraordinära**.
* **FR-5.3 (Splittade transaktioner):** En banktransaktion kan delas upp i flera kategorirader (med egen `is_extraordinary`-flagga) där delbeloppens summa valideras exakt mot originalbeloppet.

### 3.6 Investeringar & AI-Chatt
* **FR-6.1 (Fas 1 — Familjens Investeringsportfölj):** Deterministisk portföljuppföljning per `family_id` för familjens inkluderade Avanza-konton: kontomatris, innehavstabell med `Parent_Asset_ID`-hopslagning, exakt GAV, realiserat/orealiserat resultat, utdelningar, skatter/courtage, avkastningsgraf mot OMXSPI samt delad daglig kurssynk (Google Sheets / Yahoo / FT NAV via ISIN).
* **FR-6.2 (Fas 1 — Interaktiv AI-Chatt):** Slide-over-drawer + helskärmsvy `/chat` matad med deterministisk familjekontext (budget vs. utfall, likviditet, skulder/fordringar, portföljläge), 3-läges modellväljare (*Auto / Enkel / Djupanalys*), 8-meddelandens kontextfönster, upp till 4 inline ApexCharts-diagram per svar samt loggning av AI-kostnad i `ai_usage_logs`.
* **FR-6.3 (Fas 2 — Avancerad Investerings-AI):** 6-sektions kvartalsrapportanalys med pure-PHP PDF-export, dagligt nyhetssvep och fredags-veckobrev för familjens aktieinnehav.

### 3.7 PC-Dashboard, Drill-down & Mobilvy
* **FR-7.1 (Landningssida PC — Ekonomiöversikt ≥ 1280px):** 100 % deterministisk (0 AI-tokens, < 500 ms laddtid) med:
  * Global kontrollrad: Periodväljare (*Innevarande månad*, *Föregående månad*, *YTD*, *Helår*, *Eget intervall*), switch **Exkl./Inkl. extraordinära** samt switch **Inkl. fastigheter/bolån**.
  * 5 KPI-kort: *Nettoförmögenhet*, *Disponibel likviditet (Bank − Kreditkort)*, *Periodens resultat vs. budget*, *Helårsprognos resultat*, *Investeringar & Sparande*.
  * Budget vs. Utfall & Helårsprognos per huvudkategori (interaktiva diagram + tabell).
  * Balans- & Kontostatus (Bank, Kreditkort, Avanza, Fordringar, Bolån/Skulder) med grön/gul avstämningsindikator och likviditets-/nettoförmögenhetskurva.
  * Åtgärdskort: *Att granska (okategoriserade/AI-förslag)*, *Karantän* och *Senaste import per konto*.
* **FR-7.2 (3-nivåers Drill-down):** Dashboard (Huvudkategori) → Underkategorier (månadsutveckling mot budget) → Filtrerad transaktionslista med inline-redigering, split, extraordinär-toggle och *"Skapa regel"*. Motsvarande drill-down från portföljöversikt till enskilt värdepapper.
* **FR-7.3 (Fas 2 — Mobilvy):** Komprimerad 4-fliks mobilvy (*Översikt*, *Granska*, *Ladda upp*, *Chatt*).

---

## 4. Icke-funktionella krav (NFR)
* **NFR-1 (Kryptering & Sekretess):** AES-256-GCM med per-tenant HKDF-nyckel + HMAC-SHA256 Blind Index. PII-tvätt av `raw_row_json` och felloggar. Omedelbar radering av uppladdade källfiler.
* **NFR-2 (Hård Multi-Tenant-isolering):** `family_id NOT NULL` på alla familjetabeller; central `TenantGuard` injicerar `family_id` från serververifierad session.
* **NFR-3 (Zero AI Math):** All budget-, saldo-, skuld-, prognos- och GAV-matematik utförs deterministiskt i PHP (`bcmath`) och SQL (`DECIMAL(16,2)` / `DECIMAL(18,6)`).
* **NFR-4 (Drift på Miss Hosting):** Ren PHP 8.2+ med **0 `vendor/`-beroenden**, MySQL 8.0+/MariaDB, cPanel Cron och SMTP.
* **NFR-5 (Kostnadskontroll & Prestanda):** Tiered model routing, batchad AI-kategorisering, full AI-kostnadsloggning per familj/användare i USD & SEK. Dashboard laddas < 500 ms.
* **NFR-6 (Backup & Nyckelseparation):** Veckovis ren PHP/PDO-backup (`/cron/backup_db.php`) med 12 veckors rullande historik till `.htaccess`-skyddad `/storage/backups/`. Krypteringsnycklar i `/config/.env.php` lagras separat från databasbackuper.

---

## Ändringshistorik

| Version | Datum | Ändring |
| :--- | :--- | :--- |
| v1.0 | 2026-12-15 | Ursprunglig kravspecifikation för Min Ekonomi (Fas 1 & Fas 2, FR-1.1–FR-7.3, NFR-1–NFR-6). |
| v1.1 | 2026-12-15 | Införde standardiserad dokumentversionshantering (metadata-rad och ändringshistorik). |