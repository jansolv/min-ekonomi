# Användarguide: Min Ekonomi (v1.31)

> **Version:** v1.31 | **Senast uppdaterad:** 2026-12-27

## 1. Kom igång & Inloggning
- **Roller i systemet:**
  - **Systemadministratör (`SYSTEM_ADMIN`):** Skapar/inaktiverar familjer, bjuder in första familjeadministratören och följer aggregerad AI-kostnad per familj utan insyn i privata transaktioner eller dekrypterade kontonummer.
  - **Familjeadministratör (`FAMILY_ADMIN`):** Administrerar familjens konton, budgetar, regler, importer och medlemmar.
  - **Familjemedlem (`FAMILY_MEMBER`):** Följer ekonomi, granskar/kategoriserar transaktioner, laddar upp underlag och använder AI-chatt.
- **Acceptera inbjudan (alla nya användare — `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  1. Öppna inbjudningslänken (`/invite?token=...`) som du fått via e-post (giltig i 72 timmar).
  2. Kontrollera familjenamn och tilldelad roll, fyll i ditt visningsnamn och klicka på **Acceptera inbjudan & logga in**.
  3. Du loggas in automatiskt och kommer direkt till din familjs arbetsyta.
- **Inloggning med Magic Link (`SYSTEM_ADMIN`, `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  1. Gå till `/login`, ange din registrerade e-postadress och klicka på **Skicka inloggningslänk**.
  2. Du ser vänteskärmen **Kontrollera din inkorg** med en visuell **2-siffrig kontrollkod**, live-nedräkning (`MM:SS`) och statusen *Väntar på godkännande från länken i mejlet…*.
  3. Öppna e-postmeddelandet (giltigt i 15 minuter, visar vilken enhet som begärde inloggningen och samma 2-siffriga kontrollkod) och klicka på **Logga in i Min Ekonomi**:
     - **Samma webbläsare:** Du loggas in automatiskt utan något extra steg.
     - **Annan enhet eller installerad Desktop PWA:** Jämför att den 2-siffriga koden stämmer och tryck på **Godkänn inloggning** — originalenheten eller app-fönstret loggas då in automatiskt utan att du behöver skriva in någon kod. (Vill du istället fortsätta i den webbläsare där länken öppnades väljer du *Öppna i webbläsaren istället* / *Öppna Min Ekonomi här istället*.)
- **Mobilvy & installera som app (PWA — `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  - På skärmar under 768 px (eller via `?view=mobile` på PC) visas automatiskt mobilvyn med 4 bottenflikar: **Översikt** (månadsstatus, `Inkl. bostad/lån`, `Inkl. pension` & kontosaldon), **Granska** (svep höger för godkänn, vänster för byt kategori), **Ladda upp** (välj skärmdump/fil eller fota kvitto direkt med kameran) och **Chatt** (fullhöjd AI-chatt med historik).
  - Öppna toppmenyn (☰) för att nå **Investeringar**, **Pensionssparande**, **Nyheter & Veckobrev**, **Sessionstimeout** och **Logga ut**.
  - På **iPhone (Safari):** tryck på *Dela* → *Lägg till på hemskärmen*. På **Android (Chrome):** välj *Installera app* / *Lägg till på startskärmen*.
- **Sessionstimeout & Utloggning (`SYSTEM_ADMIN`, `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  - Klicka på ditt namn uppe till höger i toppbaren (eller gå till **Inställningar** `/admin`) för att ställa in din personliga **inaktivitetstimeout** mellan **15 och 480 minuter** (standard: 120 minuter).
  - Klicka på **Logga ut** i användarmenyn för att avsluta sessionen omedelbart på både klient och server.
- **Navigering på PC:**
  - Sidomenyn till vänster (224 px) kan fällas ihop till kompakt ikonläge (64 px) med menyknappen högst upp till vänster.
  - Tangentbordet `Esc` stänger öppna menyer och sidopaneler.

## 2. Ekonomiöversikt (Dashboard — `FAMILY_ADMIN`, `FAMILY_MEMBER`)
- **Global kontrollrad:** Välj **År**, **Period** (*Hittills i år (YTD)*, *Vald månad* eller *Helår*) och **Budgetversion** (*Aktuell* eller *Ursprunglig v1*). Använd reglagen **Inkl. extraordinära ⚡** för att inkludera/exkludera engångsposter i budgetjämförelsen och **Inkl. fastigheter & bolån** för att styra balansräkningen i nettoförmögenheten.
- **5 KPI-kort:** Ger direkt överblick över **Inkomster**, **Utgifter** (exkl. interna överföringar), **Helårsprognos resultat**, **Sparkvot (%)** samt **Nettoförmögenhet & Likviditet** (med automatisk prioritetsregel mot dubbelräkning på investeringskonton).
- **3-nivåers Drill-down (*Budget vs. Utfall & Helårsprognos*):**
  1. **Nivå 1 (Huvudkategorier):** Se budget, utfall, avvikelse och helårsprognos med horisontella förbrukningsstaplar.
  2. **Nivå 2 (Underkategorier):** Klicka på en huvudkategori för att fälla ut samtliga underkategorier direkt i tabellen.
  3. **Nivå 3 (Transaktioner):** Klicka på en underkategori för att hoppa direkt till `/transactions` förfiltrerat på rätt kategori och period, med en tydlig **← Tillbaka till Ekonomiöversikt**-banner överst.
- **Åtgärdskort, Kassaflöde & Balansstatus:** Högerkolumnen listar väntande åtgärder (okategoriserade, granskningsflaggade, karantänrader, väntande staging-sessioner och saknade avstämningar) med direktlänkar, samt en ApexCharts-graf för månadsvis kassaflöde & ackumulerad prognos. Längst ned visas **Balans- & Kontostatus** för de 6 kontoklasserna med maskade kontosuffix och grön/gul avstämningsprick samt likviditets-/nettoförmögenhetskurvan.
- **Snabbfråga till AI:** Klicka på **Fråga AI om denna vy** i kontrollraden för att öppna AI-chattens sidopanel med dina aktuella filter förvalda.

## 3. Konton, Skulder & Fordringar (`/admin` → *Konton & Saldon*)
- **Läsa konton (`FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  - Under **Inställningar → Konton & Saldon** visas familjens samtliga konton grupperade i 6 kontoklasser: *Bankkonton & Likviditet*, *Kreditkort*, *Investeringar*, *Fordringar & Utlägg*, *Bolån & Skulder* samt *Manuella tillgångar*.
  - Kontonummer visas aldrig i klartext — enbart visningsnamn och maskat suffix (t.ex. `Allkonto (****-4)`).
- **Skapa, redigera och arkivera konton (`FAMILY_ADMIN`):**
  1. Klicka på **+ Lägg till konto**, välj kontoklass, ange bank/institut, visningsnamn, eventuellt konto-/kort-/lånenummer (krypteras direkt med AES-256-GCM) samt ingående saldo och datum.
  2. Använd **Inkludera i nettoförmögenhet** för att styra t.ex. manuella fastighetsvärderingar.
  3. För avslutade konton: klicka på **Redigera** och avmarkera *Aktivt konto* — kontot arkiveras med all historik bevarad.
- **Saldosnapshots & avstämningspunkter (`FAMILY_ADMIN`):**
  - Klicka på **Saldo / Avstämning** på valfritt konto för att registrera ett aktuellt saldosnapshot (särskilt användbart för bolån, fordringar och manuella tillgångar) eller en avstämningskontrollpunkt som deterministiskt beräknar eventuell differens.
- **Familjemedlemmar & inbjudningar (`FAMILY_ADMIN`):**
  - Under **Inställningar → Familjemedlemmar** ser du alla medlemmar i din familj och kan bjuda in nya `FAMILY_MEMBER` eller `FAMILY_ADMIN` via e-post (länken gäller i 72 timmar) samt återkalla väntande inbjudningar.

## 4. Budget & Helårsprognos (`/budget` & `/admin`)
- **Kategoriträd (`FAMILY_ADMIN` under `/admin` → *Kategorier*):**
  - Bygg familjens två-nivåers kategoriträd (Huvudkategorier med flödestyp + Underkategorier), eller klicka på **Ladda svensk standardmall (13 / 43)** (med bekräftelsedialog som varnar om familjen redan har befintliga kategorier) för att komma igång på ett klick.
  - **Inaktivera vs. Radera permanent:** Underkategorier utan bokförda transaktioner, splittar, kategoriregler eller aktiva budgetbelopp (skilda från noll) samt tomma huvudkategorier har knappen **Radera** (papperskorgsikon + bekräftelsedialog) som tar bort dem permanent (inklusive `0 kr`-budgetrader och AI-förslag). Kategorier som redan används har knappen **Radera** avaktiverad med förklarande tooltip — använd **Inaktivera** istället så historiken bevaras.
  - **Rulla tillbaka standardmall:** Klicka på **Rulla tillbaka standardmall** (med bekräftelsedialog) för att ta bort oanvända standardkategorier och tomma standardgrupper från 13/43-mallen utan att påverka några kategorier som har transaktioner, regler eller budgetbelopp.
- **Engångsimport från Excel (`FAMILY_ADMIN` under `/admin` → *Excel Seed-import*):**
  - **Ren ny-seedning (valfri nollställning):** Behöver du börja om från ett helt rent kategoriträd klickar du på den röda varningsknappen **Rensa kategorier, regler & budgetar** och bekräftar i dialogen. Funktionen rensar familjens budgetrader, budgetversioner, kategoriregler, underkategorier och huvudkategorier i säker ordning. **Säkerhetsspärr:** Totalrensningen blockeras automatiskt om familjen redan har bokförda transaktioner i systemet.
  - **Rekommenderad importordning (ger 0 kategoridubbletter och exakta 2026-summor):**
    1. **Steg 1 — Ladda upp `Budgetuträkning 2026 ny.xlsx`** (flikarna *Budget utgifter*, *Budget inkomster*, *Budget Diagram* och *Avstämning*; den ofullständiga fliken *Inmatning budget* ignoreras helt):
       - *Budget Diagram* (fr.o.m. rad 4 under `Utgifter` tills `SUMMA` i kolumn B): används för att mappa underkategorier (kolumn **B**) till rätt huvudkategori (kolumn **A**). Stavningsvarianten `Studiellån` normaliseras automatiskt till `Studielån`. Saknas en kategori i *Budget Diagram* matchas befintlig kategori i databasen och annars används prefix-/nyckelordsfallback (`Bil...` → `Bilkostnader`, `Huset...`/`Hus...` → `Huset`, `Norrfjärd...` → `Norrfjärd`, `Sparande...` / `Jämna Födelsedagar` → `Sparande`, `Studielån...` → `Studielån`, övriga → `Löpande utgifter`).
       - *Budget utgifter* (rad 3+, kolumn **D–O** = *Jan–Dec*): läser samtliga kategoriblock (även `0 kr`-kategorier som *Bil, bränsle*, *SL-kort*, *Sparande, kortsiktigt* och *Jämna Födelsedagar*) via blockets `Summa:`-rad (eller summerar blockets delrader som fallback). Parentesrader i kolumn **A** (t.ex. `(inkl försäkr + service)`) ignoreras som undertexter.
       - *Budget inkomster* (rad 3+ tills tom rad eller `Summa`): kolumn **A** (*Underkategori* under `Intäkter`, t.ex. *Lön Janne*, *Lön Åsa*, *Studiebidrag*, *Semestertillägg*, *Bonus*, *Skatteåterbäring*) samt **D–O** (*Jan–Dec*, inkl. `0 kr`-rader). Eventuell tidigare samlingsrad `Intäkter / Lön` (samt dess budgetrader) rensas automatiskt om den saknar kopplade transaktioner.
       - *Avstämning* (cell **C1**, eller filnamn / `target_year`, fallback `2026`): avgör vilket budgetår som importeras. Vid omkörning av budgetfilen ersätts befintliga budgetrader för det importerade årets målversion så att belopp aldrig dubbelräknas.
    2. **Steg 2 — Ladda upp `Ekonomiuppföljning v4.xlsm`** (fliken *Hjälp data*, rad 2 rubriker, data fr.o.m. rad 3): kolumn **A–C** (konton) ignoreras helt; kolumn **E** (*Underkategori*) och **F** (*Huvudkategori*) importerar saknade kategorier (befintliga kategorinamn återanvänds globalt i hela familjen så inga dubbletter skapas över olika huvudkategorier), medan kolumn **H** (*Innehåller*) och **I** (*Kategori*) importerar de prioriterade reglerna (där *Ellevio* och *Fortum* flaggas automatiskt med `always_review = 1`). Äldre kategorinamn som slagits ihop eller bytt namn i 2026-budgeten (t.ex. *Hus - el/sopor/vatten och avlopp/försäkring* → *Huset, drift*, *Lån - hus* → *Huset, lån*, *Jannes bil leasing* → *Bil, leasing*, *Jannes/Åsa bil övrigt* → *Bil, service & rep.*, *Tele Bredband Media* → *Tele & Media*, *Glasögon* → *Glasögon och Linser*, *Försäkringar* → *Försäkringar, övrigt*, *Presenter och julklappar* → *Presenter & Julklappar*, *Fritid och hobby* → *Fritid*) mappas automatiskt till motsvarande befintliga 2026-kategori.
  - **Importkvitto & säkerhet:** Importkvittot visar vilka flikar som lästes, antal skannade datarader, nya respektive befintliga huvud- och underkategorier, antal regler (inkl. hur många som mappades via sammanslagna kategorinamn), antal importerade intäkts- och utgiftskategorier samt kontrollerade årssummor (t.ex. `1 038 500 kr` intäkter och `974 303 kr` utgifter & sparande) och eventuella överhoppade rader. Vid behov kan du klicka på **Rensa oanvända felimporterade kategorier** (eller låta automatisk rensning vara ikryssad) för att säkert ta bort oanvända kontonamn. Uppladdade källfiler raderas automatiskt och omedelbart efter importen; inga banktransaktioner importeras från Excel.
- **Arbeta i 12-månaders budgetmatrisen (`/budget` — redigering `FAMILY_ADMIN`, läsning `FAMILY_MEMBER`):**
  - Navigera mellan celler med piltangenter, `Tab` och `Enter`; ändringar sparas automatiskt när du lämnar cellen.
  - Klicka på radmenyn (`⋯`) bredvid en underkategori för snabbverktygen **Samma alla månader (Jan–Dec)** eller **Fördela kvartalsvis (Jan/Apr/Jul/Okt)**.
  - Klicka på **Kopiera [föregående år]** för att snabbt skapa ett nytt budgetår baserat på fjolårets effektiva budget.
- **Löpande budgetrevidering & Helårsprognos (`FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  - Klicka på **+ Skapa budgetrevidering** (`FAMILY_ADMIN`) och välj startmånad (t.ex. `Jul`) — historiska månader (`Jan–Jun`) förblir oförändrade medan framtida månader förifylls i den nya versionen (`v2`) och avgränsas visuellt med en vertikal streckad linje.
  - Växla mellan **Aktuell budget** och **Jämför med ursprunglig (v1)** samt styr om extraordinära poster ska ingå i **Utfall YTD** och **Helårsprognos** (`Utfall YTD + återstående budget`). Längst ned visas summor för intäkter, utgifter, resultat, sparande och sparkvot (%).

## 5. Import av transaktioner, innehav & saldon (`/import` — `FAMILY_ADMIN`, `FAMILY_MEMBER`)
- **Enhetlig tvåspårsimport (`FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  1. Gå till **Import & Avstämning** (`/import`) och släpp valfri fil i uppladdningszonen överst på sidan — du behöver inte välja bankflik i förväg. Importmotorn använder automatiskt rätt spår:
     - **Spår 1 — Tabellfiler (`.csv`, `.xlsx`, `.xlsm`, `.txt`):** Använder självlärande formatprofiler (`import_profiles`). Kända format känns igen direkt via fingeravtryck och importeras med **0 AI-tokens**; nya eller ändrade format analyseras en gång och sparas efter bekräftelse.
     - **Spår 2 — PDF-dokument & skärmdumpar (`.pdf`, `.png`, `.jpg`, `.jpeg`, `.webp`, max 10 MB):** Skickas krypterat till AI-dokumentextraktion (`extract_document_rows`), raderas omedelbart från servern och verifieras deterministiskt med **`bcmath`-saldokontroll**. AI-extraherade dokument pausar **alltid** för mänsklig granskning innan något sparas (inga formatprofiler skapas för PDF/skärmdumpar).
  2. **Kända tabellformat (0 AI-tokens):** Om en CSV/Excel-fil matchar en sparad verifierad formatprofil (t.ex. Skandiabanken, Avanza eller en tidigare godkänd Nordnet-/Amex-/SBAB-profil) och alla konton känns igen importeras den direkt och en grön badge visas i kvittot (t.ex. *Känd profil: Nordnet · INVESTMENT_TRANSACTIONS · 0 AI-tokens*).
  3. **Universal Pre-Import Gate — Spår 1 (nytt eller ändrat tabellformat):** Vid nya/ändrade kolumner, osäker AI-analys (`< 90 %` eller osäkerhetsflaggor), okända konton eller saknat standardkonto pausas importen innan något skrivs till databasen (originalfilen raderas alltid omedelbart från disk och hålls krypterad i 24 timmar).
     - **Steg A — Format & förhandsvisning:** Kontrollera och justera *Källa/Institut*, *Måldomän* (`BANK_TRANSACTIONS`, `INVESTMENT_TRANSACTIONS`, `INVESTMENT_POSITIONS`, `ACCOUNT_BALANCES`), rubrikrad, decimaltecken, *Invertera belopp (+/−)* och kolumnmappning (inkl. *Instrumentvaluta*, *Transaktionsvaluta*, *Växelkurs* och *Resultat*) med live-förhandsvisning av 5 tolkade rader. Om en gammal profil matchat men gett `< 95 %` giltiga rader pausar importen automatiskt här — `FAMILY_ADMIN` kan då justera mappningen manuellt eller klicka på **Analysera format med AI** för att låta AI tolka om filformatet. Kryssa i **Spara som verifierad formatprofil** så känns formatet igen automatiskt framöver.
     - **Steg B — Konton & källa:** För varje nytt/okänt konto väljer du **Koppla till befintligt**, **Skapa nytt konto** (med kontoklass & institut) eller **Ignorera permanent** (t.ex. privat pension). Saknar filen kontokolumn väljer du målkonto och kan spara det som standardkonto för profilen.
  4. **Granska & redigera — Spår 2 (PDF & skärmdumpar):**
     - **Steg A — Granska & redigera extraherade rader:** Kontrollera *Källa/Institut*, *Måldomän*, AI-konfidens och **Saldokontroll-badgen** (grön *✓ Saldokontroll verifierad (bcmath)* eller amber *⚠ Saldoavvikelse på rad X*). Du kan redigera datum, beskrivning, belopp och saldo direkt i tabellen, ta bort felaktiga rader, klicka **+ Lägg till rad**, slå på *Invertera belopp (+/−)* och klicka **Räkna om & kontrollera saldo** för live-verifiering.
     - **Steg B — Konton & källa:** Konton som redan känns igen via Blind Index visas tydligt med grön markering; för nya eller saknade konton väljer du **Koppla till befintligt**, **Skapa nytt konto** (förifyllt med institut/kontonamn/kategori) eller **Ignorera permanent**.
     - **Behörighet:** `FAMILY_ADMIN` bekräftar nya formatprofiler, AI-extraherade dokument och kontobeslut. Om en `FAMILY_MEMBER` laddar upp en fil som kräver bekräftelse sparas den krypterad i vänteläge (max 24 h) tills `FAMILY_ADMIN` godkänner den.
- **Formatprofiler & Alias (`/import` → *Formatprofiler & Alias* — `FAMILY_ADMIN`, snabbpublicering `SYSTEM_ADMIN`):**
  - Här ser du familjens sparade formatprofiler, aktiva globala systemmallar (Skandiabanken & Avanza samt eventuella publicerade mallar), kopplade maskade kontoalias samt eventuella väntande importsessioner, och kan radera profiler eller alias som inte längre används.
  - Profiler som matchar en aktiv global systemmall markeras med badgen **Global mall**. Om du är inloggad som `SYSTEM_ADMIN` visas även snabbknappen **Publicera globalt** på verifierade familjeprofiler, som öppnar en bekräftelsemodal för att befordra formatet (sanitiserat och utan konton/privata data) så att övriga familjer känner igen filtypen med 0 AI-tokens.
- **Avancerad / klassisk bankimport (`Skandiabanken` & `Generisk bank-CSV`):**
  - Finns kvar under den ihopfällbara sektionen *Avancerad / klassisk bankimport* för direkt val av bankprofil och manuell kolumnmappning. Uppladdade källfiler raderas alltid omedelbart efter slutförd eller misslyckad import.
- **Dubblettskydd (`Intra_Day_Sequence` + `Row_Hash`):**
  - Överlappande datumintervall från tidigare exporter hoppas automatiskt över, medan flera identiska köp samma dag (t.ex. två köp på samma belopp hos samma butik) behålls via löpnummer per dag.
- **Karantän (`/import` → *Karantän* — `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  - Rader med oläsbart datum, saknat belopp eller formatavvikelse hamnar i **Karantän** med tydligt felmeddelande. Du kan rätta datum, beskrivning och belopp direkt i listan och klicka på **Importera rad**, eller **Avfärda** raden.
- **Batchhistorik & One-Click Rollback (`/import` → *Batchhistorik* — rollback endast `FAMILY_ADMIN`):**
  - I fliken **Batchhistorik** visas alla importer (`BANK_TRANSACTIONS`, Avanza, `UNIVERSAL_IMPORT`, `AI_DOCUMENT`, `VISION_OCR` och `ACCOUNT_BALANCES`) med antal nya rader, överhoppade dubbletter, karantänrader och status (`COMMITTED` / `ROLLED_BACK`).
  - `FAMILY_ADMIN` kan klicka på **Rulla tillbaka batch** (med bekräftelsedialog) för att i en databastransaktion radera samtliga transaktioner, splittar, AI-förslag, transfer-länkar, saldosnapshots eller karantänrader som hör till den batchen (även för batcher där samtliga rader hamnat i karantän).

## 6. Transaktioner, Granskningskö, Splittar & Extraordinära poster (`/transactions` & `/admin`)
- **Flikar & Filter (`/transactions` — `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  - Växla mellan flikarna **Alla transaktioner**, **Att granska** (med röd/amber antal-badge), **Extraordinära** och **Interna överföringar**.
  - Filtrera på fritext, konto, kategori, datumintervall och kategoriseringsstatus.
  - **Värdepapperskonton (`INVESTMENT` / Avanza) i `/transactions`:** Om du väljer ett Avanza-konto i kontofiltert växlar tabellen automatiskt till skrivskyddat investeringsläge och visar kontots `Investering`-märkta värdepapperstransaktioner (datum, värdepapper, typ, antal, kurs och belopp i SEK) med länk till `/investments`. Dessa poster räknas **aldrig** in i månadsbudgetens utfall.
- **4-stegs Hybrid Kategorisering & Tvetydiga leverantörer (t.ex. Ellevio/Fortum):**
  1. **Interna överföringar (`⇄`):** Överföringar mellan familjens egna konton och kreditkortsbetalningar inom ±3 bankdagar kopplas automatiskt och exkluderas från budgetutfallet.
  2. **Statiska & kontextuella regler (`Regel`):** Prioriterade nyckelordsregler samt kontextuella regler med beloppsintervall, konto och/eller månadsmask (t.ex. för att skilja *Ellevio* mellan *Hus - el* och *Nfj - el*).
  3. **Batchad AI-kategorisering (`AI XX %`):** Okategoriserade rader (tvättade från kontonummer, kortnummer och personnummer via `PiiScrubber`) skickas i batch om max 30 st till MindStudio (`categorize_batch`). Håll muspekaren över `AI XX %`-badgen för att läsa AI:ns korta motivering. Förslag med konfidens `≥ 90 %` utan `always_review`-regel godkänns automatiskt (`AI_AUTO`), medan poster med konfidens `< 90 %` eller flaggan `Tvetydig` (`always_review = 1`) alltid hamnar i **Att granska**. När du klickar på **Kör regler & AI på okategoriserade** visas laddningsläge under anropet och tydlig återkoppling vid resultat, saknad API-konfiguration eller ev. AI-fel (regelträffar sparas ändå).
  4. **Snabbåtgärder per rad:** Klicka på **✓** (1-klicksgodkännande), **✎** (sökbar kategoriväljare), **⚡** (markera som extraordinär med anteckning), **✂** (splitta) eller **+** (skapa regel direkt av transaktionen; kryssrutan *Applicera den nya regeln direkt på befintliga liknande transaktioner* är förbockad så regeln slår igenom direkt utan AI-kostnad). Du kan även kryssa i flera rader och klicka på **Godkänn markerade**.
- **Köra om kategoriseringsregler på befintliga transaktioner (`/transactions` & `/admin` — `FAMILY_ADMIN`, `FAMILY_MEMBER` i `/transactions`, endast `FAMILY_ADMIN` i `/admin`):**
  - Klicka på **Kör om regler** i verktygsfältet under `/transactions` eller **Kör om regler på transaktioner** under `/admin` → *Kategoriseringsregler*.
  - I modalen kan du välja konto och datumintervall, kryssa i om även manuellt godkända transaktioner (`VERIFIED`/`MANUAL`) ska ingå, samt välja om AI-kategorisering ska köras på rader som saknar regelträff (`0 kr AI-kostnad när avbockad`). Splittade transaktioner och interna överföringar skyddas alltid.
  - Klicka på **Förhandsgranska (Dry-run)** för att se exakt hur många transaktioner som skulle uppdateras, flaggas för granskning eller nollställas innan du klickar på **Kör om regler nu**.
- **Splittade transaktioner (`✂ Splittad (N)`):**
  - Klicka på **✂** för att dela upp ett kvitto/transaktion i två eller flera delrader med olika kategorier och egen `⚡ Extraordinär`-flagga. Live-räknaren visar *Återstår att fördela* och aktiverar **Spara splittar** först när differensen är exakt `0,00 kr`. Klicka på `✂ Splittad (N)`-badgen i tabellen för att expandera delraderna direkt under huvudraden.
- **Extraordinära poster (`⚡ Extraordinär`):**
  - Markera engångshändelser med **⚡** + anteckning. De exkluderas automatiskt från ordinarie budgetutfall i `/budget` om du inte väljer *Inkl. extraordinära* eller *Endast extraordinära*.
- **Kategoriseringsregler (`/admin` → *Kategoriseringsregler* — endast `FAMILY_ADMIN`):**
  - Lista, sök, skapa, redigera, prioritera och radera regler inklusive kontextuella villkor (`account_id`, `min_amount`, `max_amount`, månadsmask och `always_review`).

## 7. Investeringar, Pension & Fullmakter (`/investments`, `/pension` & `/import`)
- **Importera Avanza CSV & Pensionsunderlag (konsoliderat i `/import` — `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  1. All Avanza-import (`transaktioner.csv` 10, 11 eller 13 kolumner inkl. `Transaktionsvaluta`, `Valutakurs`, `Instrumentvaluta` och `Resultat`, samt `positioner.csv`) och pensionssaldoimport sker nu direkt i den **enhetliga uppladdningszonen** under **Import & Avstämning** (`/import`) — den tidigare separata Avanza-fliken är borttagen.
  2. Globala verifierade formatprofiler känner igen Avanzas CSV-format deterministiskt med **0 AI-tokens**.
  3. **Steg B — Konton & källa (Pensionsskydd & ägare):** Om filen innehåller okända kontonummer eller kontonamn (t.ex. `Tjänstepension 9988`) pausas importen innan något sparas:
     - **Koppla till befintligt konto:** Matchar kontonamn/alias mot ett synligt befintligt konto.
     - **Skapa nytt konto:** Välj kontoklass — kontonamn som antyder pension förväljs automatiskt som **Pensionssparande (`PENSION`)** och kräver val av **Ägare (familjemedlem)**.
     - **Ignorera permanent:** För externa konton du inte vill följa alls (0 rader sparas; hanteras nu under fliken *Formatprofiler & Alias* → *Ignorerade externa konton*).
  4. **Rollbehörighet (`FAMILY_MEMBER`):** Familjemedlemmar kan skapa och importera till sina **egna** `PENSION`-konton direkt via `/import`, men blockeras alltid från att importera till en annan familjemedlems pensionskonto (`403`).
  5. **Rollback av Avanza-batch (`FAMILY_ADMIN`):** Under fliken *Batchhistorik* kan `FAMILY_ADMIN` rulla tillbaka även en universell Avanza-import (**Rulla tillbaka batch**), varvid portfölj- och kontovärden räknas om.
- **Dedikerad Pensionsöversikt (`/pension` — `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  - Öppna **Pension** i vänstermenyn (direkt efter *Investeringar*) för en helt isolerad **"Endast pension"-vy**.
  - **Strikt privat som standard:** Ett `PENSION`-konto tillhör alltid en enskild familjemedlem (`owner_user_id`). **Inte ens `FAMILY_ADMIN` ser en annan familjemedlems pensionskonto** förrän ägaren själv ger läsfullmakt.
  - **Flik 1 — Översikt & Innehav:** Ägarfilter-pills (*Alla synliga*, *Mina konton*, delade ägare), 4 KPI-kort (*Totalt pensionskapital*, *Värdepapperspension*, *Saldobaserad pension*, *Likvida medel*), klickbar kontomatris med **Uppdatera saldo** (endast för egna konton), 2 ApexCharts-grafer (fördelning per tillgångsslag + kapitalutveckling utan dubbelräkning), sorterbar innehavstabell med värderingsmätare, **+ Nytt pensionskonto** samt **Fråga AI om min pension**.
  - **Flik 2 — Fullmakter & Delning:** Ge eller återkalla läsfullmakt (**`READ_ONLY`**) per konto eller för alla dina pensionskonton på en gång (**Dela alla / Återkalla alla**). En fullmakt ger aldrig rätt att ändra kontot, saldon eller transaktioner (`403`).
  - **Integritet i övriga vyer:**
    - **Översikt (`/`):** Kryssrutan **Inkl. pension** (av som standard) lägger till dina synliga pensionskonton som en 7:e kontoklass (*Pensionssparande*) och en violett `Pension`-serie i nettoförmögenhetsgrafen.
    - **Investeringar (`/investments`):** 3-läges pensionsfilter (**Exkl. pension** | **Inkl. pension** | **Endast pension**). Aktier som *enbart* finns på en annan medlems privata pensionskonto döljs helt i listor, detaljvyer, AI-chatt och delade nyhetssvep/fredags-veckobrev.
- **Investeringsöversikt (`/investments` — `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  - Toppkorten visar **Totalt portföljvärde** (innehav + likvid), **Orealiserat resultat (kr och %)**, **Realiserat + Utdelningar** samt **Kontant saldo**.
  - **Prioritetsregel mot dubbelräkning:** Om ett Avanza-konto först har ett manuellt saldosnapshot (t.ex. `100 000 kr` före import) och därefter får importerade transaktioner eller positioner, överskuggas det manuella snapshotet automatiskt av den importerade portföljdatan (likvid beräknas deterministiskt ur importerade transaktioner — aldrig ovanpå ett äldre totalsaldo). Saknar kontot importerad data visas det manuella saldosnapshotet som fallback.
  - **Kontomatrisen** listar familjens inkluderade Avanza-konton — klicka på ett konto för att filtrera innehavstabellen och grafen.
  - **Avkastningsgrafen (ApexCharts)** jämför portföljens utveckling mot indexet **OMXSPI**.
  - **Innehavstabellen** slår ihop historiska ISIN-byten och splits via `Parent_Asset_ID`, har **5-stegs statusfilter** (*Aktiva*, *Bevakning*, *Indirekta*, *Avslutade*, *Avnoterade*, *Alla*), klickbar kolumnsortering, kolumner för **1V**, **1M**, **RSI(14)** och en kompakt **Värdering**-kolumn (3-zons värderingsmätare Negativ/Neutral/Positiv eller 52V-spann) samt badges/länkar mellan certifikat (`Bull / LONG`, `Bear / INVERSE`) och underliggande bolag. Avnoterade (`DELISTED_FROZEN`) visas alltid med värdet `0 kr`, och indirekt exponerade bolag (`INDIRECT_HOLDING`) dubbelräknas aldrig i portföljvärdet.
  - **`+ Ny köpkandidat` (`FAMILY_ADMIN`, `FAMILY_MEMBER`):** Lägg till nya bevakningskandidater (`WATCHLIST`) direkt från `/investments`. Som `FAMILY_MEMBER` kan du skapa, redigera och ta bort `WATCHLIST`-kandidater utan transaktioner; så snart ett värdepapper köps via Avanza-import uppgraderas det automatiskt till `ACTIVE`.
- **Värdepappersdetalj (`/investments/asset/{id}`) & Kurssynk:**
  - Klicka på valfri rad i innehavstabellen för att öppna detaljvyn med **asset-switcher** i toppen (snabbbyte grupperat per status), knappen **Fråga AI om detta bolag** (öppnar AI-chattens sidopanel direkt laddad med bolagets 6-sektionsrapport, värderingsspann, 5 senaste nyheter och kopplade certifikat), indikator-pills för **1D**, **1V**, **1M**, **I år (YTD)**, **RSI(14)** (färgkodad ≥ 70 / ≤ 30) och **52V-spann**, länkade certifikat / underliggande bolag, fördelning per konto samt samtliga transaktioner och corporate actions.
  - **Interaktiv kursgraf (ApexCharts):** Slå på/av överläggen **GAV**, **MA50**, **MA200** samt **Köp/Sälj-markörer** (`K`/`S`). Behöriga användare kan även klicka på **Redigera** / **Ta bort** direkt i detaljvyn.
  - Både aktier, fonder (`FUND`), ETF:er och certifikat stöds i `positioner.csv`; när en fil saknar egen `Kurs`-kolumn beräknas NAV-kursen automatiskt (`Marknadsvärde / Volym`) så att fonders marknadsvärde och senaste kurs visas direkt.
  - Klicka på **Synka kurser nu** (`FAMILY_ADMIN` / `SYSTEM_ADMIN`) för att manuellt hämta senaste kurser (inkl. Financial Times NAV för fonder och `AVANZA:<orderbookId>` för certifikat) samt dynamiska valutakurser mot SEK för samtliga valutor i familjens register; misslyckad extern hämtning skriver aldrig över värdet med `0 kr`. Daglig automatisk synk kan köras via `/cron/sync_prices.php`.
- **Investeringsregister & Sektorer (`/admin` → *Investeringsregister & Sektorer* — endast `FAMILY_ADMIN`):**
  - **Tillgångsregister:** Redigera status, typ, sektor, land, kurssymbol (t.ex. `STO:BOL`, `NASDAQ:FLEX`, `005930.KS`, `AVANZA:<id>`) och `underlying_asset_id` för certifikat.
  - **`Parent_Asset_ID`-länkare:** Koppla okopplade dotterinstrument (UR/TR/BTU/BTA/TO) eller gamla split-ISIN till rätt modertillgång med automatiskt förslag och cykelskydd; portföljen räknas om direkt.
  - **Sektorer & KPI-definitioner:** Överblick över systemets globala sektorer/KPI-mallar (skrivskyddade för familjer, underhålls av `SYSTEM_ADMIN`) samt CRUD för familjens egna sektorer och KPI:er.
  - **Marknadsdatastatus:** Visar saknade eller gamla kurser, antal historikdagar, RSI-status, OMXSPI samt dynamiska FX-kurser — med knappar för **Synka kurser nu** och **Kör 90d historikbackfill**.
  - **Rapportverktyg & PDF (`FAMILY_ADMIN`):**
    - **Regenerera alla analys-PDF:er (0 AI-tokens):** Bygger om familjens samtliga svenska PDF-analyser med aktuell mall, ordlista och familjenamn.
    - **Skriv om rapporter till lättläst svenska:** Filtrera på år/kvartal och kör en batch-omskrivning rapport för rapport med live-progress, logg och *Avbryt*-knapp. En atomär JSON-backup sparas automatiskt före varje AI-anrop och svaret avvisas om något värderingsband skulle ändras.
- **Kvartalsrapporter, 6-sektions analys & värderingsmätare (`/investments/asset/{id}` — `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  - **3-zons värderingsmätare & värderingsband:** När en aktie har minst en analyserad kvartalsrapport visas en tydlig Negativ/Neutral/Positiv-mätare (eller 52V-spann för ETF/fond/certifikat) överst på detaljsidan. I kursgrafen kan du växla **Band** mellan *Av*, *Senaste* och *Stegvis*.
  - **Ladda upp & analysera (`FAMILY_ADMIN`, `FAMILY_MEMBER`):** Klicka på **+ Ladda upp kvartalsrapport** (stöder flerfils-PDF, DOCX, XLSX, PPTX, HTML, MD och TXT; publika bolagsrapporter sparas tenant-isolerat för familjen). Klicka på **Kör AI-analys** (kan ta upp till 180 s) eller använd **Importera analys-JSON (0 tokens)** för att läsa in en färdig 6-sektions analys utan MindStudio-anrop. Endast `FAMILY_ADMIN` får skriva över eller köra om en redan analyserad rapport.
  - **6-sektions rapportläsare, ordlista & PDF-export:** Välj period i kvartalsväljaren för att läsa samtliga 6 sektioner inkl. nyckeltalstabell (`t`, `t−1`, `YoY`), för muspekaren över markerade begrepp (21 termer i **Finansiell ordlista**), ladda ned bifogade originalfiler eller klicka på **↓ Ladda ned analys-PDF** för en svensk PDF-rapport.
- **Nyheter, Veckobrev & On-demand bolagsanalys (`/news`, `/investments`, `/investments/asset/{id}` & `/admin`):**
  - **Nyhetsremsa & Bolagsnyheter (`FAMILY_ADMIN`, `FAMILY_MEMBER`):** På `/investments` visas de senaste bolags- och makronyheterna med direktlänk till `/news`. På varje värdepapperssida (`/investments/asset/{id}`) finns kortet **Senaste analys** (prioriterar automatiskt en färsk *On-demand*-analys framför veckobrevets bedömning) med knappen **↻ Uppdatera analys** (åtkomlig för både `FAMILY_ADMIN` och `FAMILY_MEMBER`) samt sektionen **Senaste nyheter**.
  - **Nyheter & Veckobrev (`/news` — `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
    - *Alla nyheter & makro:* Filtrera på bolag, omfattning (*Alla / Bolag / Makro*), sektor, sentiment (*Positiv / Neutral / Negativ*), tidsintervall och fritext. Klicka på matchade bolags-pills för att hoppa direkt till värdepappersdetaljen. **`FAMILY_ADMIN`** har dessutom kontroller direkt i fliken för att köra manuellt nyhetssvep: välj **Alla innehav (batchar om upp till 4 bolag)** eller ett specifikt aktivt/indirekt/bevakat bolag, välj tidsperiod (**48 timmar (standard)** eller **7 dagar**) och klicka på **Kör nyhetssvep nu** (visar kvittensbanner med omfattning, period, antal sparade/överhoppade nyheter och AI-kostnad).
    - *Veckobrevsarkiv:* Bläddra mellan familjens veckoutgåvor med makroöversikt, portföljutveckling (1V/1M mot OMXSPI) och bolagskort med 3-zons värderingsmätare.
  - **Administration av nyheter & veckobrev (`/admin` → *Nyheter & Veckobrev* — endast `FAMILY_ADMIN`):**
    1. *Nyhetskällor & Makroämnen:* Lägg till/pausa/ta bort obligatoriska URL:er och makroteman eller ladda 5 svenska standard-makroämnen.
    2. *Entitetsupptäckt & Dagligt Nyhetssvep:* Uppdatera bolagens sökprofiler (VD, styrelse, dotterbolag, makro) och kör manuellt nyhetssvep för **Alla innehav (batchar om upp till 4 bolag)** + makro eller ett **specifikt bolag** (enbart bolagskörning med generella + bolagets egna käll-URL:er) med tidsperiod **48 timmar (standard)** eller **7 dagar**.
    3. *Fredags-veckobrev & Automatik:* Slå på/av familjens opt-in för automatiskt dagligt nyhetssvep (`cron/daily_news.php`) och fredags-veckobrev kl. 08:00 CET/CEST (`cron/weekly_newsletter.php`), välj mottagare (*Alla aktiva familjemedlemmar* eller *Utvalda medlemmar*), förhandsgranska e-postHTML, skicka testmail till dig själv eller skicka veckobrevet direkt.

## 8. AI-Chatt & Live AI-kostnadsvy
- **AI-Chatt (`/chat` & global slide-over-drawer — `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  - Öppna chatten som sidopanel från topbaren (eller via **Fråga AI om denna vy** på Översikt) för att ställa frågor ovanpå valfri sida, eller använd helvyn **AI-Chatt** (`/chat`) i sidomenyn för att bläddra i konversationshistorik och starta en **Ny chatt**.
  - **3 modelllägen:** Välj mellan **Snabb** (korta frågor och lägst kostnad), **Standard** (balanserad vardagsanalys) och **Djupanalys** (djupare genomgång av trender och portfölj).
  - **Interaktiva svar, GFM-tabeller, kopiering & integritet:** AI svarar utifrån en PII-tvättad sammanfattning av familjens ekonomi, hela investeringsportföljen (inkl. värderingszon, RSI, 1V/1M/52V) samt familjens egna **AI-baskontext** (inga kontonummer, personnummer, kortnummer eller e-postadresser lämnar servern). Svar kan innehålla formaterade tabeller, upp till **4 interaktiva grafer** placerade direkt i texten (stapel, liggande stapel, linje, area, donut, staplade eller sorterade) och klickbara uppföljningsfrågor. Använd **Enter** för att skicka, **Shift+Enter** för ny rad, **Kopiera svar** på varje AI-meddelande eller **Kopiera chatt (Markdown)** i huvudet. När du öppnat chatten från en bolagssida syns en tydlig fokus-pill (*Fokus: Bolag (TICKER)*) som kan tas bort med `✕` för att återgå till bred familjekontext. Samtliga chattmeddelanden lagras krypterat med AES-256-GCM per familj.
- **Familjens AI-baskontext (`/admin` → *AI-användning & Kostnad* — endast `FAMILY_ADMIN`):**
  - Ange familjens investeringshorisont, risknivå, skuldmål, sparregler och övriga riktlinjer (upp till **4 000 tecken** med live-teckenräknare). Texten tvättas via `PiiScrubber` och följer automatiskt med i varje AI-chattanrop för familjen.
- **Live AI-kostnadsvy (`/admin`):**
  - **`FAMILY_ADMIN` (*Inställningar → AI-användning & Kostnad*):** Ser familjens totala AI-kostnad (denna månad, hittills i år och antal anrop), färgkodad månadsgraf per workflow för samtliga 10 workflows (`CATEGORIZE_BATCH`, `ANALYZE_IMPORT_FORMAT`, `EXTRACT_DOCUMENT_ROWS`, `FINANCE_CHAT`, `QUARTERLY_REPORT`, `REPORT_REWRITE`, `ENTITY_DISCOVERY`, `DAILY_NEWS_SWEEP`, `WEEKLY_NEWSLETTER`, `SINGLE_ASSET_ANALYSIS`) samt detaljtabeller per workflow och användare — inklusive separat rad med **`Cron`-badge** för automatiska schemalagda körningar (`SYSTEM_CRON`).
  - **`FAMILY_MEMBER` (*Inställningar → Min AI-användning*):** Ser enbart sin egen AI-användning och kostnad (aldrig övriga medlemmars).
  - **`SYSTEM_ADMIN`:** Ser endast aggregerad systemkostnad per familj — aldrig privata prompts eller transaktioner.

## 9. Systemadministration (Endast `SYSTEM_ADMIN`)
Systemadministratörsvyn nås via den mörka bottenlänken **Systemadmin** (`/sysadmin`) i vänstermenyn och markeras med en mörk toppbar (`slate-900` + gul `SYSTEM_ADMIN`-badge).

- **Första uppstart (engångskörning via SSH/Terminal på Miss Hosting):**
  1. Importera `database/schema.sql` och därefter `database/seed.sql` i phpMyAdmin.
  2. Säkerställ att `config/.env.php` är skapad (med `chmod 600`) och har rätt `app.initial_system_admin_email`.
  3. Kör `php cron/bootstrap_sysadmin.php` i terminalen för att skapa eller aktivera första `SYSTEM_ADMIN`-kontot. Logga därefter in via Magic Link på `/login`.
- **Skapa och hantera familjer (tenants):**
  - Fyll i ett familjenamn under **Skapa ny familj** och klicka på **Skapa familj**. Varje familj får ett eget isolerat `family_id`.
  - I tabellen **Registrerade familjer** ser du antal aktiva medlemmar, väntande inbjudningar, månadens aggregerade AI-kostnad (SEK) samt kan klicka på **Inaktivera** / **Aktivera** för att pausa eller återöppna en familj.
- **Bjuda in första Familjeadministratör (`FAMILY_ADMIN`):**
  - Klicka på **Bjud in admin** vid en aktiv familj (eller välj familj i formuläret *Bjud in första Familjeadministratör*), ange mottagarens e-postadress och klicka på **Skicka**.
  - En inbjudningslänk (giltig i 72 timmar) skickas via SMTP. Under **Aktiva & senaste inbjudningar** kan du följa status (*Väntar*, *Accepterad*, *Utgången*, *Återkallad*) och klicka på **Återkalla** för väntande inbjudningar.
- **Globala importmallar (`/sysadmin` → *Globala importmallar* — endast `SYSTEM_ADMIN`):**
  - **Aktiva & inaktiva globala mallar (`family_id IS NULL`):** Visa samtliga globala systemmallar (källa, filtyp, måldomän, status, aggregerat antal familjer med matchande mall och senast använd). Använd **Visa / Redigera** för att granska eller ändra `profile_json`, **Exportera** för att ladda ned mallen som JSON-fil, **Inaktivera / Aktivera** för att pausa eller aktivera automatisk matchning, samt **Radera** (historiska importbatcher bevaras säkert).
  - **Befordra verifierad familjeprofil:** Längre ned visas anonymiserad teknisk strukturmetadata för verifierade familjeprofiler (aldrig familje-ID, kontonamn, kontonummer eller transaktionsdata). Klicka på **Befordra till global mall** för att justera globalt visningsnamn, granska sanitiserad `profile_json` och publicera mallen globalt (med skydd mot dubbletter på samma `format_fingerprint` och möjlighet att välja överskrivning).
  - **Importera JSON-mall:** Klicka på **+ Importera global mall (JSON)** för att klistra in en exporterad mall-JSON (t.ex. vid flytt mellan miljöer). Samtliga publiceringar, uppdateringar och raderingar loggas i `audit_logs`.
- **Schemalagda cron-jobb på Miss Hosting (cPanel Cron):**
  - Veckovis databasbackup (`.sql.gz`, 12 veckors gallring):
    `/usr/local/bin/php -q <appmapp>/cron/backup_db.php >> <appmapp>/storage/logs/cron_backup_db.log 2>&1`
  - Nattlig städning av temporära uppladdningar (> 24 h):
    `/usr/local/bin/php -q <appmapp>/cron/cleanup_tmp_uploads.php >> <appmapp>/storage/logs/cron_cleanup_tmp.log 2>&1`
- **Demofamilj för visning och test (`database/seed_demo_family.sql` — phpMyAdmin):**
  - För att skapa en fristående, realistisk demofamilj (**Familjen Demo**) utan att påverka befintliga familjer eller globala tabeller: öppna `database/seed_demo_family.sql`, ändra `@demo_admin_email` (och vid behov `@demo_member_email`) högst upp i filen till adresser som kan ta emot Magic Link-mejl, och kör filen i phpMyAdmin (MySQL 8.0+ / MariaDB 10.6+).
  - Demofamiljen innehåller samtliga 7 kontoklasser (inkl. `PENSION` med `READ_ONLY`-fullmakt), 12 månaders saldosnapshots, budget v1/v2, 151 banktransaktioner med splittar/överföringar/granskningskö, värdepappersportfölj med Q3 2026-rapporter, nyheter, 2 veckobrev och 15 syntetiska AI-kostnadsloggar (`chat_sessions`/`chat_messages` lämnas tomma).
  - Skriptet är 100 % idempotent och kan köras om för att återställa demofamiljen. För att ta bort **endast** `Familjen Demo` och dess demo-användare, kör `database/cleanup_demo_family.sql` i phpMyAdmin.
- **Aktuell appversion (`SYSTEM_ADMIN`, `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  - Installerad applikationsversion (t.ex. `v0.1.1`) visas alltid diskret längst ned i vänstermenyn, längst ned på inloggningssidan samt i systemöversikten under `/sysadmin`.

---

## Ändringshistorik

| Version | Datum | Ändring |
| :--- | :--- | :--- |
| v1.0 | 2026-12-15 | Grundstruktur samt dokumentation av Magic Link-inloggning, inbjudningar, sessionstimeout och Systemadmin (Fas 1.1). |
| v1.1 | 2026-12-15 | Dokumenterade visning av applikationsversion i gränssnittet samt införde standardiserad dokumentversionshantering. |
| v1.2 | 2026-12-15 | Fyllde i Avsnitt 3 (Konton, Skulder, Fordringar & Familjemedlemmar) och Avsnitt 4 (Kategorier, Excel Seed-import, Budgetmatris, Revidering & Helårsprognos) för Fas 1.2. |
| v1.3 | 2026-12-15 | Dokumenterade låst kolumnmappning för Excel Seed (`Hjälp data` E/F & H/I, `Inmatning budget` A–P), utökat importkvitto per år samt säker rensning av oanvända felimporterade kontokategorier. |
| v1.4 | 2026-12-15 | Uppdaterade Excel Seed-guiden med stöd för formelceller, 0-kr-rader samt utökad importdiagnostik (läst flik, skannade rader, nya/befintliga kategorier och överhoppade rader). |
| v1.5 | 2026-12-15 | Dokumenterade import av detaljerade intäktskategorier från fliken `Budget inkomster` (kolumn A, D–O) samt automatisk deduplicering/rensning av samlingsraden `Intäkter / Lön`. |
| v1.6 | 2026-12-15 | Uppdaterade Excel Seed-guiden till att läsa `Budgetuträkning 2026 ny.xlsx` från `Budget utgifter`, `Budget inkomster`, `Budget Diagram` och `Avstämning!C1` (istället för `Inmatning budget`) samt visa kontrollerade årssummor i importkvittot. |
| v1.7 | 2026-12-15 | Dokumenterade ny-seedning via knappen **Rensa kategorier, regler & budgetar** (inkl. transaktionsspärr), rekommenderad seed-ordning (1. budgetfil, 2. regelfil), global dubblettspärr, normalisering av `Studiellån` → `Studielån` samt automatisk mappning av sammanslagna kategorinamn. |
| v1.8 | 2026-12-15 | Fyllde i Avsnitt 5 (Bankimport, Karantän & Rollback) och Avsnitt 6 (Transaktioner, Granskningskö, 4-stegs Hybrid Kategorisering, Splittar, Extraordinära poster & Regeladmin) för Fas 1.3. |
| v1.9 | 2026-12-15 | Dokumenterade omkörning av kategoriseringsregler (`Kör om regler` med Dry-run, kontofilter, datumintervall, skydd för splittade/manuella rader och valfri AI-körning) i `/transactions` och `/admin` samt direktapplicering vid **+ Skapa regel**. |
| v1.10 | 2026-12-15 | Fyllde i Avsnitt 7 (Avanza-import med Pre-Import Account Gate/pensionsfilter, FX=1.0-karantän, portföljvy `/investments`, detaljvy `/investments/asset/{id}` och kurssynk) för Fas 1.4. |
| v1.11 | 2026-12-15 | Uppdaterade Avsnitt 7 för textbaserade Avanza-kontonamn i CSV (t.ex. `Bilspar`, `Mitt pensionsspar`) samt det tredje gate-valet **Koppla till befintligt konto**. |
| v1.12 | 2026-12-15 | Dokumenterade Avsnitt 6 (skrivskyddad visning av Avanza-transaktioner vid filtrering på `INVESTMENT`-konto i `/transactions`) samt Avsnitt 7 (prioritetsregel mot dubbelräkning av manuella saldosnapshots + One-Click Rollback för Avanza-batcher). |
| v1.13 | 2026-12-15 | Uppdaterade Avsnitt 7 med stöd för fonder (`FUND`) och automatisk NAV-beräkning från Avanza `positioner.csv` samt skydd mot `0 kr`-överskrivning vid kurssynk. |
| v1.14 | 2026-12-15 | Uppdaterade Avsnitt 4 med permanent radering av oanvända kategorier/grupper, **Rulla tillbaka standardmall** samt bekräftelsedialog för **Ladda svensk standardmall** i `/admin`. |
| v1.15 | 2026-12-25 | Uppdaterade Avsnitt 6 punkt 3 med ny gräns för AI-autogodkännande (`≥ 90 %`, `< 90 %` eller `always_review = 1` till **Att granska**), PII-tvätt inkl. personnummer samt laddningsläge och felåterkoppling på AI-knappen i `/transactions`. |
| v1.16 | 2026-12-25 | Uppdaterade Avsnitt 5 med den enhetliga självlärande importmotorn (Fas 1.4.5): drag-and-drop utan bankflik, 2-stegs Universal Pre-Import Gate, RBAC för `FAMILY_ADMIN`/`FAMILY_MEMBER`, fliken **Formatprofiler & Alias** samt rollback för `ACCOUNT_BALANCES`. |
| v1.17 | 2026-12-25 | Dokumenterade `SYSTEM_ADMIN`-flödet för globala importmallar i Avsnitt 9 (`/sysadmin` → *Globala importmallar*: befordran, redigering, aktivering/inaktivering, JSON-export/import och radering) samt snabbknappen **Publicera globalt** och badgen **Global mall** i Avsnitt 5. |
| v1.18 | 2026-12-25 | Uppdaterade Avsnitt 5 med tvåspårsimporten: skillnaden mellan Spår 1 (CSV/Excel med formatprofiler) och Spår 2 (PDF/skärmdumpar med AI-extraktion, `bcmath`-saldokontroll, inline-redigering och rollback). |
| v1.19 | 2026-12-25 | Fyllde i Avsnitt 2 (*Ekonomiöversikt & 3-nivåers drill-down*) och Avsnitt 8 (*AI-Chatt `/chat` + slide-over drawer med 3 modelllägen & Live AI-kostnadsvy i `/admin`*) för **Min Ekonomi v1.0.0 (Fas 1.5)**. |
| v1.20 | 2026-12-26 | Uppdaterade Avsnitt 7 för **Fas 2.1a (v1.1.0)**: 5-stegs statusfilter, kolumnsortering, `1V`/`1M`/`RSI(14)`, `+ Ny köpkandidat` (`WATCHLIST`), certifikatlänkar (`LONG`/`INVERSE`), asset-switcher, `52V`-spann, kursgraf med GAV/MA50/MA200/Köp&Sälj-markörer samt nya fliken `/admin` → *Investeringsregister & Sektorer*. |
| v1.21 | 2026-12-26 | Utökade Avsnitt 7 för **Fas 2.1b (v1.2.0)**: kvartalsrapportuppladdning (flerfil + 0-token JSON-import), 6-sektions rapportläsare, 21-begrepps ordlista med tooltips, 3-zons värderingsmätare & värderingsband i kursgrafen, svensk PDF-export samt underfliken *Rapportverktyg & PDF* (`FAMILY_ADMIN`) i `/admin`. |
| v1.22 | 2026-12-26 | Utökade Avsnitt 7 för **Fas 2.1c (v1.3.0)**: nya SPA-vyn `/news` (*Alla nyheter & makro* och *Veckobrevsarkiv*), nyhetsremsan på `/investments`, kortet *Senaste analys* med `↻ Uppdatera analys` (`FAMILY_ADMIN` & `FAMILY_MEMBER`) och bolagsnyheter på `/investments/asset/{id}` samt fliken *Nyheter & Veckobrev* (`FAMILY_ADMIN`) i `/admin`. |
| v1.23 | 2026-12-26 | Uppdaterade Avsnitt 7 & 8 för **Fas 2.1d (v2.0.0 — full Okalen-paritet)**: kompakt värderingsmätare i `/investments`-tabellen, *Fråga AI om detta bolag* på `/investments/asset/{id}`, GFM-tabeller/kopiering/`Shift+Enter`/bolagskontext-pill i chatten, redigerbar AI-baskontext (`FAMILY_ADMIN`, max 4 000 tecken) samt komplett 10-workflows AI-kostnadsöversikt inkl. `SYSTEM_CRON`. |
| v1.24 | 2026-12-26 | Uppdaterade Avsnitt 7 (v2.1.0): `FAMILY_ADMIN` kan nu välja **Alla innehav (batchar om upp till 4 bolag)** eller ett specifikt aktivt/indirekt/bevakat bolag samt tidsperiod **48 timmar (standard)** eller **7 dagar** vid manuellt nyhetssvep både på `/news` och i `/admin` → *Nyheter & Veckobrev*. |
| v1.25 | 2026-12-26 | Uppdaterade Avsnitt 7 (**Fas 2.2 — v2.2.0**): konsoliderad Avanza-import via den enhetliga uppladdningen i `/import` (borttagen separat Avanza-flik, 11-kol Avanza CSV-stöd, *Ignorerade externa konton* under *Formatprofiler & Alias*, `FAMILY_MEMBER`-stöd för egna `PENSION`-konton), ny dedikerad vy **`/pension`** (*Översikt & Innehav* samt *Fullmakter & Delning* med `READ_ONLY`-fullmakter per konto eller alla egna), `Inkl. pension`-switch i Översikt samt 3-läges pensionsfilter i `/investments`. |
| v1.26 | 2026-12-26 | Uppdaterade Avsnitt 5 & 7 (**v2.2.1**): stöd för Avanzas 13-kolumners UTF-8 BOM CSV (`Transaktionsvaluta`, `Valutakurs`, `Instrumentvaluta`, `Resultat`), automatisk paus i Steg A om en matchad profil tolkar `< 95 %` giltiga rader, ny knapp **Analysera format med AI** i Steg A (`FAMILY_ADMIN`) samt förtydligad rollback av karantänrader i `/import` → *Batchhistorik*. |
| v1.27 | 2026-12-26 | Uppdaterade Avsnitt 5 & 7 (**v2.2.3**): förbättrad förifyllning i *Steg B* (kort banknamn och maskat kontonamn i stället för AI-beskrivning), stabil kontomatchning även om källnamn ändras i *Steg A*, automatisk 0-token-matchning av Avanzas 13-kolumners CSV samt stöd för **Återbetalning utländsk källskatt**. |
| v1.28 | 2026-12-26 | Uppdaterade Avsnitt 1 (**Fas 2.2 — v2.3.0**): ny direktinloggning via Magic Link utan kontrollkod, guide för 4-fliks mobilvy (*Översikt*, *Granska*, *Ladda upp*, *Chatt*), kamerauppladdning samt installation som PWA-app på iPhone och Android. |
| v1.29 | 2026-12-26 | Uppdaterade Avsnitt 1 (**v2.3.1**): 3-stegs Magic Link-flöde som matchar Min Lista med visuell 2-siffrig kontrollkod, polling-vänteskärm och godkännande från annan enhet (utan manuell kodinmatning). |
| v1.30 | 2026-12-26 | Dokumenterade fristående SQL-seedning (`database/seed_demo_family.sql`) och rensning (`database/cleanup_demo_family.sql`) av **Familjen Demo** för phpMyAdmin i Avsnitt 9 (**v2.3.2**). |
| v1.31 | 2026-12-27 | Uppdaterade Avsnitt 1 (**v2.3.3**): inloggning från installerad **Desktop PWA** godkänns nu säkert när mejllänken öppnas i en vanlig webbläsarflik och synkar automatiskt in app-fönstret. |