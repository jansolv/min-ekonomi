# Kravspecifikation: Min Ekonomi (v1.10)

> **Version:** v1.10 | **Senast uppdaterad:** 2027-01-02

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
  * **Generell & självlärande importmotor (Fas 1.4.5 / v2.20.0):** Källoberoende import till 5 kanoniska måldomäner (`BANK_TRANSACTIONS`, `INVESTMENT_TRANSACTIONS`, `INVESTMENT_POSITIONS`, `ACCOUNT_BALANCES`, `PENSION_SNAPSHOT`), SHA-256-formatprofiler och PII-fria dokumentmallar (`blueprint_json`) i `import_profiles`, AI-assisterad formatanalys (`analyze_import_format`) respektive dokumentmallanalys (`analyze_document_template`) samt Universal Pre-Import Gate med interaktiv mallförfining.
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
* **FR-1.4 (Lösenordslös 3-stegs Magic Link & Sessionslogg):** Matchar Min Listas 3-stegsflöde med visuell 2-siffrig kontrollkod, polling (automatisk inloggning på originalenheten/PWA:n när länken godkänns på annan enhet), read-only anti-prefetch GET-inspektion och same-browser-cookie — **utan** manuell inmatning av kontrollkoden. Rate-limiting, konfigurerbar inaktivitetstimeout (15 min–8 tim), server-side sessionsstädning, CSRF-skydd samt revisionslogg (`user_sessions`, `audit_logs`).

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

### 3.4 Multi-format Import, Generell Importmotor, Kontofilter & Filradering
* **FR-4.1 (Engångsimport av regler & budgetar från befintlig Excel):** Ren PHP `.xlsx`/`.xlsm`-importerare som laddar in kategoriträd, 232 prioriterade kategoriregler från `Ekonomiuppföljning v4.xlsm` samt 2025–2026-budgetar från `Budgetuträkning 2026 ny.xlsx`. Själva transaktionerna importeras rent direkt från bank och Avanza.
* **FR-4.2 (Deterministisk bank- & mäklarimport — 0 AI-tokens):**
  * Verifierade globala och familjespecifika formatprofiler (`import_profiles`) körs helt deterministiskt i PHP med 0 AI-tokens.
  * **Skandiabanken:** Import av `.xlsx` och `.csv` för bankkonton och kreditkort samt förberedd modul för text-PDF (fungerar som verifierad global systemprofil).
  * **Generisk bankadapter:** Konfigurerbar kolumnmappning (`column_header_aliases`, som gradvis ersätts/kompletteras av `import_profiles`) så andra familjer/banker (SHB, SEB, Swedbank, Nordea m.fl.) kan importera CSV/Excel utan kodändring.
  * **Avanza:** Import av `transaktioner.csv` och `positioner.csv` med Okalens 20-beteendens corporate action-motor (splits med ISIN-byte, nyemissioner, inlösen, källskatt, utdelning, preliminär utlandsaffär-karantän vid `FX = 1.0`).
* **FR-4.3 (Kontofiltrering & Konsoliderad Avanza-import — Familj vs. Privat Pension):**
  * All Avanza-import (`transaktioner.csv` 10/11 kolumner och `positioner.csv`) sker nu via den enhetliga uppladdningen under `/import` (`UniversalImportGate`, 0 AI-tokens via globala verifierade formatprofiler).
  * Kontonummer hashas i minnet (Blind Index) och klassificeras som:
    1. **Registrerat familjekonto (`accounts`):** Importeras normalt (respekterar ägar-/fullmaktsskydd för `PENSION`).
    2. **Permanent ignorerat konto (`ignored_external_accounts`, t.ex. externa konton man inte vill spåra):** Hoppas över helt — ingen transaktion, position eller `raw_row_json` sparas i databasen.
    3. **Okänt konto:** Importen pausar i Steg B där användaren väljer **[Koppla till befintligt]**, **[Skapa nytt konto]** (inkl. kontoklassen `PENSION` med obligatorisk ägare `owner_user_id`) eller **[Ignorera permanent]**. `FAMILY_MEMBER` kan skapa och importera till sina **egna** `PENSION`-konton (aldrig annans `PENSION`-konto, HTTP `403`).
* **FR-4.4 (Spår 2 — Självlärande dokumentmallar för PDF & skärmdumpar med `bcmath`-kontroll):** Uppladdning av `.pdf` (inkl. `Microsoft: Print To PDF`, `Skia/PDF` och skannade PDF:er) samt `.png`, `.jpg`, `.jpeg` och `.webp` (≤ 10 MB, validerad via `finfo` / magic-bytes) använder en generell, källoberoende dokumentmall-pipeline utan hårdkodade leverantörsparsrar:
  * **Känd verifierad mall (`import_profiles`, `PDF_AI`/`OCR_VISION`):** Lokal signaturmatchning via PDF `/Title` (`PdfMetadataReader`, inkl. UTF-16BE) eller manuellt vald mall i UI skickar `blueprint_json` till det snabba workflowet `extract_document_rows`.
  * **Nytt/okänt dokumentformat eller förfining:** Anropar den starkare multimodala modellen `analyze_document_template` som föreslår en PII-fri dokumentmall (`blueprint_json`) samt extraherar datat. I **Universal Pre-Import Gate** kan användaren förfina mallen i fri svensk text (`refine_template`) mot en per-tenant AES-256-GCM-krypterad kopia (`import_staging_sessions.source_document_enc`) utan omuppladdning.
  * **0 PII i mallar & Zero AI Math:** `DocumentTemplateService` tvättar `template_name`, `source_name`, `extraction_rules`, `ignore_rules` och `document_signature` med `PiiScrubber` samt maskerar kundbelopp och försäkrings-ID innan lagring i `import_profiles` (och vid `SYSTEM_ADMIN`-befordran till global mall). För `BANK_TRANSACTIONS` verifieras rullande saldon i PHP med `bcmath`, och för `PENSION_SNAPSHOT` verifieras fondsumma mot kontokapital, `andelar × kurs` samt totalbelopp mot dokumentsumma i `bcmath`.
  * **Alltid mänsklig granskning:** Originalfilen raderas alltid omedelbart från disk (`unlink()`), och AI-extraherade dokument pausar **alltid** (`NEEDS_CONFIRMATION`) för granskning och bekräftelse innan data skrivs via `CanonicalImportDispatcher`.
* **FR-4.5 (Idempotens, Karantän, Rollback & Omedelbar filradering):** `Intra_Day_Sequence` + SHA-256 `Row_Hash` förhindrar dubbletter; okända format hamnar i karantän; hela batcher (inklusive `ACCOUNT_BALANCES`- och `PENSION_SNAPSHOT`-batcher, där den senare raderar både `account_balance_snapshots` och `position_snapshots`) kan rullas tillbaka med ett klick. **Uppladdade källfiler raderas omedelbart (`unlink()`)** efter slutförd, avbruten eller i **Universal Pre-Import Gate** pausad import — pausad staging-data (inkl. `source_document_enc` för iterativ mallförfining) hålls krypterad per tenant i en kortlivad staging-session, nollställs (`NULL`) omedelbart vid `COMMITTED`/`CANCELLED` och städas automatiskt efter 24 h (nattlig städ-cron fungerar som extra skyddsnät).
* **FR-4.6 (Enhetlig, källoberoende tvåspårsimport till 5 kanoniska måldomäner):**
  * Användaren ska kunna ladda upp transaktions-, saldo- eller pensionsfiler via en gemensam uppladdningsyta (`/import`) utan att behöva välja bankflik i förväg: **Spår 1** (`.csv`, `.xlsx`, `.xlsm`, `.txt`) via självlärande tabellprofiler (`FR-4.7`), och **Spår 2** (`.pdf`, `.png`, `.jpg`, `.jpeg`, `.webp`) via självlärande dokumentmallar (`blueprint_json`, `FR-4.4`) — helt utan hårdkodade PDF-parsrar.
  * Varje importerad fil mappas deterministiskt mot en av appens fem kanoniska måldomäner:
    1. `BANK_TRANSACTIONS` → `bank_transactions` + `TransferMatcher` + `CategorizationPipeline` (lönekonto, sparkonto, kreditkort).
    2. `INVESTMENT_TRANSACTIONS` → `investment_transactions` + `CorporateActionEngine` (GAV, splits, utdelningar, mäklarspecifik mappning till `transaction_type_mappings`).
    3. `INVESTMENT_POSITIONS` → `position_snapshots` (inkl. automatisk implicerad NAV om kurskolumn saknas).
    4. `ACCOUNT_BALANCES` → `account_balance_snapshots` / `reconciliation_checkpoints` (kontosaldon, bolån/CSN-skulder, fordringar, sparkonton; respekterar befintlig prioritetsregel mot dubbelräkning på `INVESTMENT`-konton).
    5. `PENSION_SNAPSHOT` → `account_balance_snapshots` (saldobaserade pensionsförsäkringar), `global_assets`/`family_assets`/`position_snapshots`/`daily_prices` (fondkonton med andelar & kurs) samt förifylld `pension_account_plans` utan att någonsin skriva över manuella uttagsinställningar.
* **FR-4.7 (Självlärande formatigenkänning & AI-assisterad format-/mallanalys — "Lär en gång, återanvänd för alltid"):**
  * Varje godkänt källformat lagras som en strukturerad profil (`import_profiles`) kopplad till ett SHA-256-fingeravtryck: för tabeller över filtyp, normaliserade rubriker och strukturmarkörer; för dokumentmallar (`PDF_AI` / `OCR_VISION`) över `DOC_BLUEPRINT | source_name | target_domain | template_name` samt PII-fri `document_signature`.
  * **Automatisk igenkänning:** Tabellformat med exakt fingeravtryck körs helt deterministiskt med **0 AI-tokens**. Dokumentmallar matchas lokalt via PDF `/Title` (`document_signature.title_contains`) eller användarval i UI och extraheras därefter med den snabbare modellen `extract_document_rows` + `blueprint_json`.
  * **Nytt format eller schema-drift (MindStudio AI-stöd):** Om tabellfingeravtrycket är okänt eller delvis avviker (t.ex. 75–99 % rubrikmatchning), skickas **endast ett PII-tvättat strukturutdrag** till `analyze_import_format`. För nya/okända PDF- och bilddokument (samt vid manuell mallförfining) anropas `analyze_document_template`. All kontrollräkning och bokförings-/pensionsmatematik utförs alltid deterministiskt i PHP (`DecimalMath`/`bcmath`, *Zero AI Math*).
* **FR-4.8 (Universal Pre-Import Gate — obligatorisk bekräftelse & justering vid nytt eller tveksamt):**
  * Automatisk direktimport utan paus tillåts **endast** när samtliga 4 villkor är uppfyllda:
    1. Exakt träff på verifierad formatprofil (`is_verified = 1`).
    2. Samtliga källor och konton i filen är kända eller permanent ignorerade.
    3. Inga okända mäklartransaktionstyper förekommer.
    4. Minnesparsningen har hög giltighetsgrad (≥ 95 % giltiga rader) utan tecken- eller valutakonflikter.
  * **Alltid paus vid nytt eller tveksamt:** Vid ny källa, nytt/ändrat format, nytt konto, saknad kontoidentifierare, okänd transaktionstyp eller AI-konfidens `< 90 %` / rapporterade osäkerheter pausas importen innan något skrivs till huvudtabellerna.
  * Användaren får en interaktiv bekräftelse- och justeringsvy där hen kan:
    * Granska och ändra föreslagen **Källa/Institut**, **Måldomän**, **Kolumnmappning**, **Datum-/talformat**, **Teckenvändning (+/−)** och ev. transaktionstypsmappning — med **live-förhandsvisning av 5 tolkade rader** direkt från PHP-parsern.
    * För varje nytt/okänt konto (numeriskt nummer eller textalias) eller saknat konto välja: **Koppla till befintligt konto** (sparar alias/Blind Index), **Skapa nytt konto** (med val av kontoklass och institut), **Ignorera permanent** (t.ex. privata pensionskonton från valfri bank/mäklare), eller ange ett **standardkonto för profilen**.
  * **Behörighet (RBAC):** `FAMILY_ADMIN` godkänner/sparar nya formatprofiler och dokumentmallar samt skapar/kopplar/ignorerar konton. `FAMILY_MEMBER` kan importera direkt mot redan verifierade tabellprofiler och kända konton, samt skapa, förfina och spara dokumentmallar för sina **egna** `PENSION_SNAPSHOT`-konton; om en fil kräver övriga nya profiler eller annans/familjens konton sparas den säkert i `STAGING`-vänteläge för `FAMILY_ADMIN`-bekräftelse. `SYSTEM_ADMIN` kan underhålla och publicera globala standardmallar (`family_id IS NULL`) för både tabellfiler och dokumentmallar.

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
* **FR-6.4 (Fas 2.2 — Privata Pensionskonton, Fullmakter & `/pension`):**
  * 7:e kontoklass **`PENSION`** i `accounts` med obligatorisk **`owner_user_id`** (aktiv medlem i samma `family_id`).
  * **Strikt privat som standard:** Även `FAMILY_ADMIN` saknar insyn i en annan medlems `PENSION`-konto utan aktiv rad i **`account_access_grants`** (`READ_ONLY`). En fullmakt ger aldrig rätt att ändra kontot, transaktioner eller saldon (`403`).
  * **Dedikerad vy `/pension` ("Endast pension"):** Visar synliga värdepappers- och saldobaserade pensionskonton (t.ex. Avanza, MinPension, Alecta, AMF), ägarfilter, 4 KPI-kort, 2 översiktsgrafer, innehavstabell med kurskälla/datum och **`Ange ISIN`**-knapp (aktiverar daglig kurssynk för importerade pensionsfonder utan att skriva över med `0.00`), fliken **Uttagsprognos** (strikt låst till inloggad användares **egna** pensionskonton — `READ_ONLY`-fullmaktskonton exkluderas alltid; stackat ApexCharts-diagram för *Allmän pension*, *Tjänstepension*, *Privat pension* och *Skattefritt uttag* beräknat deterministiskt i `bcmath` med svensk skattemodul, makroparametrar, avgifter, arvsvinst, 2025 års paus-/förlängningsregler, `0/25/50/75/100 %`-schema för allmän pension, **alternativa uttagsplaner/scenarier** med sid-vid-sid-jämförelse och **Zero-AI-Math AI-pensionsoptimerare** via PII-tvättat MindStudio-anrop `optimize_pension_plan` som alltid simuleras och valideras i PHP innan sparning) och fliken *Fullmakter & Delning* (`SINGLE` / `ALL_OWN_PENSION`).
  * **Integrering & integritetsskydd:** Valfri `include_pension=0|1`-switch i Dashboard, 3-läges `pension_mode=exclude|include|only` i `/investments`, användarfiltrerad AI-chatt (`include_pension` / `pension_only`) samt exkludering av privat-pensions-unika aktier ur delade nyhetssvep och fredags-veckobrev.

### 3.7 PC-Dashboard, Drill-down & Mobilvy
* **FR-7.1 (Landningssida PC — Ekonomiöversikt ≥ 1280px):** 100 % deterministisk (0 AI-tokens, < 500 ms laddtid) med:
  * Global kontrollrad: Periodväljare (*Innevarande månad*, *Föregående månad*, *YTD*, *Helår*, *Eget intervall*), switch **Exkl./Inkl. extraordinära** samt switch **Inkl. fastigheter/bolån**.
  * 5 KPI-kort: *Nettoförmögenhet*, *Disponibel likviditet (Bank − Kreditkort)*, *Periodens resultat vs. budget*, *Helårsprognos resultat*, *Investeringar & Sparande*.
  * Budget vs. Utfall & Helårsprognos per huvudkategori (interaktiva diagram + tabell).
  * Balans- & Kontostatus (Bank, Kreditkort, Avanza, Fordringar, Bolån/Skulder) med grön/gul avstämningsindikator och likviditets-/nettoförmögenhetskurva.
  * Åtgärdskort: *Att granska (okategoriserade/AI-förslag)*, *Karantän* och *Senaste import per konto*.
* **FR-7.2 (3-nivåers Drill-down):** Dashboard (Huvudkategori) → Underkategorier (månadsutveckling mot budget) → Filtrerad transaktionslista med inline-redigering, split, extraordinär-toggle och *"Skapa regel"*. Motsvarande drill-down från portföljöversikt till enskilt värdepapper.
* **FR-7.3 (Fas 2.2 — Mobilvy / PWA, levererad i v2.3.0):** Komprimerad 4-fliks mobilvy under `768px` (*Översikt*, *Granska*, *Ladda upp*, *Chatt*) med PWA-manifest, säkerhetshärdad Service Worker (cachar aldrig API, autentiserad HTML eller ekonomidata), nya logotyper/favikoner/PWA-ikoner, kamerauppladdning, svepbar granskningskö och `CLEAR_CACHES` vid utloggning.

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
| v1.2 | 2026-12-25 | Lade till krav för Generell & Självlärande Importmotor (Fas 1.4.5): `FR-4.6` (4 kanoniska måldomäner), `FR-4.7` (SHA-256-formatprofiler + MindStudio `analyze_import_format`) och `FR-4.8` (Universal Pre-Import Gate inkl. RBAC) samt uppdaterade Avsnitt 2, `FR-4.2`, `FR-4.3`, `FR-4.4` och `FR-4.5` (`ACCOUNT_BALANCES`-rollback och omedelbar filradering vid paus). |
| v1.3 | 2026-12-25 | Uppdaterade `FR-4.4` och `FR-4.6` till levererad tvåspårsmodell: Spår 1 (`.csv`/`.xlsx`/`.xlsm` med formatprofiler) och Spår 2 (`.pdf`/`.png`/`.jpg`/`.jpeg`/`.webp` via MindStudio `extract_document_rows`, deterministisk `bcmath`-saldokontroll och obligatorisk mänsklig granskning). |
| v1.4 | 2026-12-26 | **Fas 2.2 (v2.2.0):** Lade till `FR-6.4` (kontoklass `PENSION`, obligatorisk `owner_user_id`, strikt privata konton som standard, `READ_ONLY`-fullmakter i `account_access_grants`, dedikerad `/pension`-vy, 3-läges pensionsfilter och integritetsskydd i nyhetssvep/veckobrev/AI-chatt) samt uppdaterade `FR-4.3` (konsoliderad Avanza-import via `/import` → `UniversalImportGate` med 11-kol Avanza CSV-mall och `FAMILY_MEMBER`-stöd för egna `PENSION`-konton). |
| v1.5 | 2026-12-26 | **Fas 2.2 (v2.3.0):** Uppdaterade `FR-1.4` till direktinloggning via Magic Link utan kontrollkod (anti-prefetch GET-inspektion, same-browser-cookie & rate-limiting) samt markerade `FR-7.3` (4-fliks PWA-mobilvy, manifest, säker Service Worker och ikoner) som levererad. |
| v1.6 | 2026-12-26 | **v2.3.1:** Rättade `FR-1.4` till exakt Min Lista-paritet: 3-stegs Magic Link med visuell 2-siffrig kontrollkod på vänteskärmen och i mejlet, enhetsinfo, automatisk polling (`poll-login.php`) och `/login/verify?token=...` utan något fjärde steg för manuell kodinmatning. |
| v1.7 | 2026-12-27 | **v2.4.0:** Utökade importkraven (`FR-4.6`–`FR-4.8`) med primitiv-baserad självlärande och bankoberoende typmappning (`ImportPrimitiveRegistry` med 10 fasta bokföringsprimitiver, `import_type_mappings` med 44 förseedade standardtermer och 4-nivås uppslagsordning), PII-fri hel-filsskanning och AI-/heuristikklassificering av okända transaktionstyper med användarkonfirmering i Universal Pre-Import Gate (Desktop & Mobil), generell deduplicering av parade nyemissions-/teckningsrader samt anonym global mallbefordran (inkl. typmappningar) för `SYSTEM_ADMIN`. |
| v1.8 | 2026-12-31 | **v2.19.0:** Utökade `FR-4.5`–`FR-4.6` med deterministisk import av PDF-utskrifter från **minPension.se** (`PENSION_SNAPSHOT`, 0 AI-tokens, rollback av både saldo- och fondpositionssnapshots, fallback till Spår 2) samt utökade `FR-6.4` med justerbara uttags-/avkastningsplaner (`pension_account_plans`), `Ange ISIN` för daglig kurssynk av pensionsfonder och stackad `Uttagsprognos` enligt minPensions modell (`Allmän`, `Tjänstepension`, `Privat`). |
| v1.9 | 2027-01-01 | **v2.20.0:** Ersatte hårdkodad `minPension.se`-PDF-parsing med en generell, självlärande dokumentmall-arkitektur (`blueprint_json`) över samtliga **5 kanoniska måldomäner** (`FR-4.4`–`FR-4.8`): lokal signaturmatchning via PDF `/Title` (`extract_document_rows`), analys & interaktiv svensk mallförfining (`analyze_document_template`, `refine_template`) via krypterad `source_document_enc` (nollställs direkt vid commit/cancel/24h), strikt PII-tvätt i `import_profiles`, deterministiska `bcmath`-kontroller för `PENSION_SNAPSHOT` och `BANK_TRANSACTIONS`, obligatorisk manuell granskning samt global publicering för `SYSTEM_ADMIN`. |
| v1.10 | 2027-01-02 | **v2.24.0:** Utökade `FR-6.4` med strikt egen-användar-isolering i **Uttagsprognos** (delade `READ_ONLY`-fullmaktskonton exkluderas alltid), **alternativa uttagsplaner (scenarier)** (`pension_scenarios` / `pension_scenario_account_overrides`: skapa/klona, byta namn, jämföra sid-vid-sid mot Basplan eller annat scenario, göra till Basplan, radera) samt **AI-pensionsoptimerare** (`optimize_pension_plan`, strikt PII-tvätt via `PiiScrubber`, hård PHP-sanitering & deterministisk `bcmath`-verifiering enligt *Zero AI Math* före sparning). |