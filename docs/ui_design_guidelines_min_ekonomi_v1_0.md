# UI Design Guidelines: Min Ekonomi (v1.19)

> **Version:** v1.19 | **Senast uppdaterad:** 2027-01-01

## 1. Designprinciper (Nordisk Fintech)
Gränssnittet bygger vidare på en skandinavisk, lugn och datatät fintech-estetik optimerad för snabb ekonomisk överblick utan visuellt brus:
* **Klarhet framför dekoration:** Ljusa arbetsytor, subtila linjer och generös kontrast. Inga tunga skuggor, skrikiga gradienter eller onödiga ramar.
* **PC-först (≥ 1280px) i Fas 1:** Designad för breda datatabeller, 12-månaders budgetmatriser och snabb tangentbords-/musinteraktion utan horisontell scroll i primära vyer.
* **Tydlig ekonomisk semantik:** Användaren ska på en halv sekund kunna skilja på *budgetutfall*, *extraordinära poster*, *interna överföringar*, *AI-förslag* och *verifierade fakta*.
* **Sekretess i gränssnittet:** Fullständiga kontonummer visas aldrig i normala vyer — endast visningsnamn och maskat suffix (t.ex. `Allkonto (****-4)`).

---

## 2. Färgpalett & Semantiska Färgtokens (Tailwind CSS)

### Basfärger (Ljust tema som standard)
| Roll | Tailwind-token | Hex | Användning |
| :--- | :--- | :--- | :--- |
| **Sidbakgrund** | `slate-50` | `#F8FAFC` | Huvudyta bakom kort och tabeller |
| **Kort & Paneler** | `white` | `#FFFFFF` | KPI-kort, tabellkort, modaler, slide-over |
| **Kontur / Avdelare** | `slate-200` | `#E2E8F0` | 1px-ramar, tabellrader, subtila skiljelinjer |
| **Primär text** | `slate-900` | `#0F172A` | Rubriker, belopp, nyckeltal |
| **Sekundär text** | `slate-600` | `#475569` | Etiketter, datum, tabellhuvuden |
| **Dämpad text** | `slate-400` | `#94A3B8` | Maskade suffix, interna överföringar, platshållare |
| **Primär accent** | `teal-700` / `teal-600` | `#0F766E` | Primära CTA-knappar, aktiv navigering, fokusringar |
| **Sekundär accent (AI)** | `indigo-600` / `indigo-50` | `#4F46E5` | AI-chatt, AI-förslagsbadges, OCR-staging |
| **System Admin-accent** | `slate-900` + `amber-500` | `#0F172A` | Tydlig visuell markering i toppbaren när `SYSTEM_ADMIN`-panelen är aktiv |

### Semantisk färgkodning för ekonomi
I en budgetapp betyder ett högre belopp *olika* saker beroende på om det är en inkomst eller en utgift:
* **Gynnsam avvikelse (`emerald-600` / `emerald-50`):** Inkomst *över* budget, utgift *under* budget, positiv nettoavkastning eller avstämt konto (grön prick).
* **Ogynnsam avvikelse (`rose-600` / `rose-50`):** Inkomst *under* budget, utgift *över* budget eller negativ avkastning.
* **Varning / Åtgärd krävs (`amber-600` / `amber-50`):** Nära budgettak (t.ex. 90–100 % förbrukat), avstämning saknas (gul prick), karantänrader eller tvetydig leverantör (t.ex. *Ellevio/Fortum*).
* **Extraordinär post (`violet-700` / `violet-50`):** Märkning för `is_extraordinary` (ikon ⚡ + lila pill-badge) så att extraordinära poster aldrig förväxlas med vanlig budgetavvikelse.
* **Intern överföring / Utlägg (`slate-500` / `slate-100`):** Neutral, dämpad stil med `⇄`-ikon så att överföringar mellan egna konton visuellt skiljs från konsumtion.

---

## 3. Typografi & Svensk Talformatering
* **Typsnitt:** `Inter` (eller systemets sans-serif-stack) för all UI-text.
* **Siffror (obligatoriskt):** Alla belopp, procenttal, datum och kontosuffix ska använda `font-variant-numeric: tabular-nums` (Tailwind: `tabular-nums`) och vara **högerjusterade** i tabeller så att ental, tusental och kommatecken alltid linjerar lodrätt.
* **Svenska formatregler:**
  * **Valuta i översikter/KPI/budget:** Helkronor med hårt mellanslag som tusentalsavgränsare: `86 542 kr`, `−14 857 kr` (äkta minustecken `−`, inte bindestreck).
  * **Valuta på transaktions- & investeringsnivå:** Två decimaler med kommatecken: `−544,13 kr`, `1 276,00 kr`.
  * **Procent:** En decimal med tecken vid förändring/avvikelse: `+4,2 %`, `−1,8 %`.
  * **Datum:** ISO-format i tabeller (`2026-12-04`) för snabb sortering och scanning; läsbart format i rubriker (`December 2026`, `Jan–Nov 2026`).
* **Typografisk skala:**
  * Sidtitel: `text-2xl font-semibold tracking-tight text-slate-900`
  * Sektionsrubrik: `text-base font-semibold text-slate-800`
  * KPI-värde: `text-2xl font-bold tabular-nums`
  * Tabelltext (PC-kompakt): `text-sm` (`14px`), tabellhuvuden `text-xs font-medium uppercase tracking-wider text-slate-500`.

---

## 4. Layout, Navigation & Informationsarkitektur (PC-först)

### Övergripande skal (≥ 1280px)
* **Vänster sidomeny (fast bredd `224px`, hopfällbar till `64px` ikonläge):**
  1. **Översikt** (`/`) — Landningssida Dashboard
  2. **Transaktioner** (`/transactions`) — inkl. röd/amber badge med antal *Att granska*
  3. **Budget & Prognos** (`/budget`)
  4. **Investeringar** (`/investments`)
  5. **Import & Avstämning** (`/import`) — inkl. badge vid karantänrader
  6. **Inställningar** (`/admin`) — synlig för `FAMILY_ADMIN` (och delvis för `FAMILY_MEMBER` gällande egen profil/AI-kostnad)
  7. *Avskild bottensektion (endast `SYSTEM_ADMIN`):* **Systemadmin** (`/sysadmin`) med tydlig mörk badge
  8. *Diskret versionsfot längst ned i sidomenyn:* `Min Ekonomi vX.Y.Z` i `text-xs text-slate-400 tabular-nums` (och enbart `vX.Y.Z` i hopfällt `64px`-läge). Samma diskreta versionsmärkning visas även längst ned på inloggningsvyn samt i systemöversikten under `/sysadmin`.
* **Toppbar (`56px` hög, sticky):**
  * Vänster: Sidtitel + brödsmulor (*Breadcrumbs*) vid drill-down (t.ex. `Översikt › Hus kostnader › Hus - el`).
  * Mitten/Höger: **Globala filterkontroller** (på relevanta vyer):
    * Periodväljare (*Innevarande månad*, *Föregående månad*, *YTD*, *Helår*, *Eget intervall*)
    * Segmented switch: `Exkl. extraordinära` (aktiv default) | `Inkl. extraordinära` | `Endast extraordinära`
    * Toggle: `Inkl. fastigheter/bolån` (på/av)
  * Längst till höger: Familjenamn, **AI-Chatt-knapp** (öppnar slide-over drawer) samt användarmeny/utloggning.
* **Maxbredd för arbetsyta:** `max-w-[1600px] mx-auto px-6 py-5` — utnyttjar breda PC-skärmar fullt ut (särskilt viktigt för 12-månaders budgetmatrisen).

---

## 5. Kärnkomponenter & Interaktionsmönster

### 5.1 Landningssida — PC-Dashboard (`/` via `dashboard.js` & `js/charts.js`)
0. **Global kontrollrad (full bredd, överst):** Innehåller enbart reglage som påverkar hela sidan — toggles för **Inkl. extraordinära ⚡**, **Inkl. fastigheter & bolån** och **Inkl. pension**, samt snabbknappen **Fråga AI om denna vy** längst till höger.
1. **Diagramsektion (full bredd, direkt under globala kontrollraden):**
   * Gemensam kontrollrad (`Månadsvis | Rullande 12-mån snitt`, `12 mån t.o.m.`, `‹`/`›`, snabbknapp **Nu** och datumspann). Standardspann vid start och **Nu** är **innevarande månad −5 till +6** (t.ex. `Jul 2026 – Jun 2027`).
   * Två likstora ApexCharts-kort sida vid sida (`grid-cols-2 gap-5`): **Kassaflöde & Ackumulerad prognos** och **Likviditet & Nettoförmögenhet** med aktivt datumspann i underrubriken och streckade/prickade prognoslinjer + `(Prognos)`-tooltip för framtida månader.
2. **2-kolumnslayout under diagrammen (`grid-cols-12 gap-5`):**
   * **Vänster kolumn (`xl:col-span-7`, tidsberoende budget- och utfallssektion):**
     * **Kontrollrad för tidsperiod:** Årsväljare, `YTD | Månad | Helår` (inkl. månadsväljare) samt årsspecifik **budgetversionsväljare** (inaktiverad *Ursprunglig (v1)* när endast `v1` finns; *Aktuell budget (vN)*, ev. mellanversioner och *Ursprunglig (v1)* vid revideringar).
     * **Kompakt Summeringstabell:** Ersätter de tidigare separata kassaflödes-/budget-KPI-korten. 4 rader (*Inkomster*, *Utgifter & Amortering*, *Helårsprognos resultat*, *Sparkvot* inkl. sparat belopp) med kolumnerna *Nyckeltal*, *Utfall / Prognos*, *Budget* och färgkodad *Avvikelse* (`tabular-nums`, högerjusterade belopp).
     * **Budget vs. Utfall & Helårsprognos:** Tabell per huvudkategori med horisontella förbrukningsstaplar och inline-expandering (Nivå 1 → Nivå 2).
   * **Höger kolumn (`xl:col-span-5`, oberoende av tidsvalet i vänsterkolumnen):**
     * **Att göra & Avstämning:** Antal okategoriserade, granskningsflaggade, karantänrader, väntande `import_staging_sessions` samt saknade avstämningar med direktlänkar.
     * **Balans- & Kontostatus:** Framhävd sammanfattningsheader överst i kortet för **Nettoförmögenhet** (`Inkl./Exkl. fastigh.`) och **Likviditet**, följt av familjens kontoklasser (inkl. valbar `Pensionssparande` med ägar-/fullmaktsbadge när `Inkl. pension` är aktiv) med maskade suffix och grön/gul/röd avstämningsprick.

### 5.2 3-nivåers Drill-down
* **Nivå 1 (Dashboard):** Klick på en huvudkategori (t.ex. *Hus kostnader*) fäller ut Nivå 2 inline i samma tabell.
* **Nivå 2 (Underkategorier inline):** Visar alla underkategorier (t.ex. *Hus - el*, *Hus - sopor*, *Lån - hus*) med budget, utfall, avvikelse och helårsprognos.
* **Nivå 3 (Filtrerad transaktionslista i `/transactions`):** Klick på en underkategori navigerar till `/transactions` med URL-parametrar (`year`, `month`, `category_group_id`, `category_id`, `include_extraordinary`, `needs_review`), tydlig brödsmulebanner **← Tillbaka till Ekonomiöversikt** + rensningsknapp och möjlighet att redigera poster inline.

### 5.3 Transaktionstabell, Granskningskö & Inline-åtgärder (`/transactions`)
* **Flikar överst:** `Alla transaktioner` | `Att granska (antal)` | `Extraordinära` | `Interna överföringar`.
* **Visuella statusbadges per rad:**
  * `Regel` (subtil grå badge) — mappad av statisk/kontextuell regel (`AUTO_RULE`).
  * `AI 94 %` (indigo badge med hover-tooltip som visar AI:ns korta motivering) — för `AI_PENDING` / `AI_AUTO`.
  * `Tvetydig` (amber badge) — för leverantörer med `always_review = 1` (t.ex. *Ellevio/Fortum* i överlappsspannet).
  * `⚡ Extraordinär` (lila badge) — hover visar `extraordinary_note`.
  * `✂ Splittad (3)` (teal konturbadge) — klick expanderar delraderna direkt under huvudraden.
* **Snabbåtgärder i Granskningskön (1-klicksflöde):** Varje rad har kompakta ikonknappar på högerkanten: **✓ Godkänn**, **✎ Byt kategori** (sökbar dropdown), **⚡ Extraordinär**, **✂ Splitta** (modal med live-kontroll att *Återstår att fördela = 0,00 kr*) samt **+ Skapa regel** (förfyller nyckelord + föreslaget beloppsintervall samt förbockad direktapplicering på befintliga ej låsta transaktioner).
* **Regelomkörning (`recategorize-modal.js`):** Tillgänglig via **Kör om regler** i `/transactions` och **Kör om regler på transaktioner** under `/admin` → *Kategoriseringsregler*. Kompakta filter för konto, datumintervall, valfritt `VERIFIED`/`MANUAL`-inkluderande, valfri AI-körning (`0 kr AI-kostnad när avbockad`), inline **Förhandsgranska (Dry-run)** samt sammanfattande resultatbanner efter körning.

### 5.4 Budgetmatris & Revidering (`/budget`)
* **12-månaders matris:** Låst vänsterkolumn (`sticky left-0`) med *Huvudkategori / Underkategori*, 12 smala månadskolumner (`Jan`–`Dec`) samt låsta högerkolumner (`Helår`, `Snitt/mån`, `Prognos`).
* **Tangentbordsnavigering:** Piltangenter och `Tab`/`Enter` för att redigera celler som i Excel, plus radmeny (`⋯`) med *Samma alla månader* och *Fördela kvartalsvis* samt summeringsrader längst ned (*Totala intäkter*, *Totala utgifter*, *Budgeterat resultat*, *Sparande*, *Sparkvot*).
* **Visuell indikation av budgetrevidering:** Vid aktiv revidering (t.ex. `v2` från 1 juli) visas en tunn vertikal streckad linje (`border-l-2 border-dashed border-teal-500`) mellan `Jun` och `Jul` samt en diskret versionsbadge (`v2 fr.o.m. jul`). En toggle överst låter användaren växla mellan *Aktuell budget* och *Jämför med ursprunglig budget (v1)*.
* **Inställningar (`/admin`):** Flikindelad PC-vy för `FAMILY_ADMIN` (*Konton & Saldon*, *Kategorier*, *Kategoriseringsregler*, *Excel Seed-import*, *Familjemedlemmar*, *AI-användning & Kostnad*, *Session & Säkerhet*), där konton grupperas efter de 6 kontoklasserna med maskade suffix och grön/gul avstämningsindikator, och regler kan filtreras och konfigureras med beloppsintervall, konto, månadsmask och `always_review`. Fliken **AI-användning & Kostnad** (visas som **Min AI-användning** för `FAMILY_MEMBER`) innehåller KPI-kort (denna månad, YTD, antal anrop), staplad ApexCharts-månadsgraf per workflow samt detaljtabeller per workflow och användare (USD + estimerad SEK).

### 5.5 Enhetlig Import, Universal Pre-Import Gate, Formatprofiler & OCR-Staging (`/import`)
* **Enhetlig tvåspårs-drag-and-drop-zon överst på `/import` *(Fas 1.4.5 / v2.20.0)*:** Accepterar `.csv`, `.xlsx`, `.xlsm`, `.txt` (Spår 1: automatisk tabellprofil, 0 AI-tokens efter första gången) samt `.pdf`, `.png`, `.jpg`, `.jpeg`, `.webp` (Spår 2: självlärande dokumentmallar över 5 kanoniska domäner med `bcmath`-kontroll och obligatorisk granskning) utan krav på manuell bankflik. Ovanför/under dropzonen finns en diskret, valfri väljare **`Dokumentmall (PDF/bild): Automatisk igenkänning`** för att manuellt tvinga en sparad dokumentmall (t.ex. för en skärmdump).
* **Universal Pre-Import Gate — 2-stegs modal/arbetsyta vid nytt eller tveksamt *(Fas 1.4.5)*:**
  * **Steg A — Format & Källa** *(visas vid nytt/ändrat/tveksamt format eller AI-konfidens `< 90 %`)*:
    * Tydlig amber varningslist med orsaker (t.ex. `"Nytt format upptäckt"`, `"AI-konfidens 82 % — kontrollera beloppstecken"`).
    * Redigerbara fält för **Källa/Institut**, **Måldomän**, **Kolumnmappning**, **Datumformat** samt toggle **Invertera belopp (+/−)**.
    * **Live-förhandsvisning (5 tolkade rader)** i `tabular-nums` med färgkodade `−`/`+`-belopp som uppdateras direkt via PHP-backend när användaren justerar en inställning.
    * Kryssruta *"Spara som verifierad formatprofil för automatisk igenkänning"*.
  * **Steg B — Konton & Källa** *(generaliserar Avanza Pre-Import Account Gate; visas vid nya/okända konton eller saknad kontokolumn)*:
    * Ett kort per upptäckt konto med maskad etikett (t.ex. `****8912`), radantal och 3 tydliga åtgärdsval: **[Koppla till befintligt konto]**, **[Skapa nytt konto]** (kräver visningsnamn + kontoklass/institut) och **[Ignorera permanent (t.ex. privat pension)]** (dämpad röd/grå ton med hjälptext om att inga rader lagras).
    * Saknar filen en kontokolumn visas istället en målkontoväljare + kryssruta *"Spara som standardkonto för denna formatprofil"*.
* **Formatprofiler & Alias-vy *(Fas 1.4.5 / v2.20.0)*:** En enhetlig tabell för både tabellprofiler (CSV/XLSX) och dokumentmallar (PDF/skärmdump) med tydliga typbadges (**`Tabell · 0 AI`** respektive **`Dokumentmall · AI`**), *Källa*, *Måldomän* (inkl. *Pensionsöversikt*), *Senast använd*, *Status: Verifierad* och *Antal kopplade kontoalias*, samt knapp **`Visa regler`** (öppnar modal med PII-fria extraktions-/ignorera-regler för dokumentmallar), radering och snabbknappen **Publicera globalt** (`amber`, endast `SYSTEM_ADMIN`). Verifierade familjeprofiler som redan matchar en aktiv global mall bär badgen **Global mall** (`emerald`).
* **Spår 2 — Självlärande dokumentgranskning (`extraction_mode === 'AI_DOCUMENT'`, v2.20.0):**
  * **Mallbanner överst:** Grön badge **`✓ Verifierad mall: ...`** vid matchning, indigofärgad **`✦ Förfinad mall`** efter användarjustering eller **`✦ Nytt dokumentformat — mall föreslagen`** vid nytt dokumentformat.
  * **Panel "Importmall & mappningsregler (0 PII)":** Automatiskt öppen vid nytt format eller vid `bcmath`-avvikelse, hopfällbar när en verifierad mall stämmer 100 %. Innehåller redigerbara fält för **Mallnamn**, **Källa**, **Måldomän** (alla 5 domäner inkl. `PENSION_SNAPSHOT`), **Extraktionsregler** och **Ignorera-regler**, svenskt återkopplingsfält + primärknapp **`↻ Uppdatera mall & testa igen`** (med laddningsindikator) samt kryssrutan *"Spara/uppdatera som verifierad dokumentmall för framtida importer"* (med påminnelse om 0 PII).
  * **Förhandsvisning & `bcmath`-kontroll:** För `PENSION_SNAPSHOT` visas redigerbara försäkringskort (Bolag, Produkt, maskat försäkringsnr, Kategori, Värdedatum, Kapital i `tabular-nums`, uttagsstart/längd, expanderbara fondrader med andelar & kurs) samt `Dokumentsumma (SEK)` och grön/amber **Kontrollsumma-badge (bcmath)**. För övriga 4 domäner behålls den inline-redigerbara radtabellen med rullande `bcmath`-saldokontroll. Informationslist bekräftar att originalfilen redan raderats från disk och att krypterad staging-kopia nollställs direkt vid import/avbryt. Steg B visar gröna matchade kontokort (Blind Index) och oförändrade åtgärdskort för okända konton.
* **Väntande importsessioner (`X fil(er) väntar på bekräftelse`, v2.20.4):** Klickbar gul badge under uppladdningszonen som fäller in/ut en kompakt lista över aktiva (ej utgångna) staging-sessioner med **`Återuppta granskning`** och **`Avbryt & radera`** (samma knappar finns under *Formatprofiler & Alias*). Sektionen *Avancerad / klassisk bankimport* är borttagen ur `/import`.
* **Importkvitto & Rollback:** Efter import visas ett koncist kvitto (`Nya rader`, `Överhoppade dubbletter`, `Ignorerade konton`, `Karantän`) och i batchhistoriken finns en skyddad knapp **Rulla tillbaka batch** (med bekräftelsedialog; omfattar `BANK_TRANSACTIONS`, Avanza samt `ACCOUNT_BALANCES` i Fas 1.4.5).

### 5.6 Investeringsportfölj (`/investments` & `/investments/asset/{id}` via `investments.js`)
* **Översta kontrollraden (oförändrad):** 3-läges pensionsfilter (`Exkl. pension | Inkl. pension | Endast pension`) + förklaringstext till vänster; `+ Ny köpkandidat`, `Importera fil (CSV / PDF)` och **Synka kurser nu** till höger.
* **Datum- & tidslinjepanel (Okalen-layout, utan styrelsemöten):** `JMF DATUM`, `VÄRDE DATUM`, snabbval (`1D`, `1V`, `1M`, `YTD`, `1Å`, `Allt`) samt interaktiv dual-thumb tidslinje-slider (`TIDSLINJE (JMF → VÄRDE)`) på desktop (`≥ 768px`, hopfällbar periodpanel på mobil).
* **5 KPI-kort (`grid-cols-5` på desktop, `2×2` + fullbredd på mobil):** *Totalt portföljvärde* (avstämningsbadge & förändring sedan `JMF`), *Innehavsvärde* (`%`-badge mot `JMF`, andel av totalt & antal aktiva innehav), *Kassa / Kontosaldo* (förändring & `%` likviditet), *Total avkastning SEK* (ackumulerat + period) och *Benchmark Alpha vs. OMXSPI* (`%-enh`, portfölj vs. OMXSPI).
* **Fullbreddsgraf (*Historisk utveckling vs. OMXSPI*):** Egna snabbval (`1D`–`Allt`), `FRÅN`/`TILL`-datum, toggle **Vald period | Sedan start**, 2 serier (`Familjens portfölj` eller valt konto + `OMXSPI`, omindexerade till `0,0 %` vid startdatum med streckad `0 %`-linje) samt tydlig borttagbar kontofilter-pill (`Konto: ... ✕`) när ett konto är valt.
* **Fullbreddstabell (*Konton – Kassa & Kapitalmatris*):** `Mobilkort | Tabell`-växlare, sticky kontokolumn, 13 kolumner (`Konto`, `Insatt`, `Uttaget`, `Överfört`, `Realiserat`, `Utdelning`, `Skatt/kostn.`, `Ränta`, `Övrigt`, `Investerat`, `Kontosaldo` med `✓ Avstämd`-badge, `Värde`, `Totalt`) + `Totalt`-rad. Klick på en kontorad/mobilkort markerar kontot och filtrerar både grafen och innehavstabellen (tvåvägssynkad med kontodropdownen).
* **Dedikerad Pensionsöversikt (`/pension` via `pension.js`, v2.20.8):** Sidomenyval direkt efter *Investeringar*. 3 flikar (*Översikt & Innehav*, *Uttagsprognos* och *Fullmakter & Delning*), ägarfilter-pills och 4 KPI-kort. Under KPI-korten ligger en **fullbredds diagramrad (`grid-cols-1 lg:grid-cols-3`)** med: (1) bred, hög **`Kapitalutveckling (SEK)`** (`lg:col-span-2`, `350 px`, `datetime`-axel, periodutvecklingsbadge, borttagbar kontofilter-pill samt snabbknapparna **`1M | 3M | 6M | YTD | 1Å | 3Å | Allt | Eget`** med datumväljare) och (2) matchande **Fördelnings-donut** (`lg:col-span-1`) med snabbväxeln **`Tillgångsslag | Pensionskategori`** (`#2563EB` Allmän, `#0F766E` Tjänstepension, `#D97706` Privat, `#64748B` Ej kategoriserad) och synlig `tabular-nums`-legend (belopp + `%`). Direkt under diagramraden visas **`Pensionskonton`** i ett kompakt fullbredds-grid (`grid-cols-1 md:grid-cols-2 xl:grid-cols-3`), följt av den sorterbara innehavstabellen med **`Ange ISIN`**.
* **Innehavstabell & Detaljvy:** Bibehållet tabellhuvud (`Aktiva`, `Bevakning`, `Indirekta`, `Avslutade`, `Avnoterade`, `Alla`, sökruta, `Alla familjekonton`-dropdown) plus `Mobilkort | Tabell`-växlare. Tabellens kolumner följer Okalens 10-kolumners layout: `TILLGÅNG` (namn, status/cert/`+N ISIN`, `TICKER · VALUTA · ANTAL st`), `KURS` (lokal valuta + `FX`), `1V / 1M / RSI` (kompakt 2-radscell), `GAV` (lokal valuta + SEK), `VÄRDE` (SEK + vikt `%`), `OREAL.` (SEK + `%`), `REAL.`, `UTDELN.`, `JMF` (`%` + SEK sedan `JMF DATUM`) och `VÄRDERING` (3-zons värderingsmätare eller 52V-spann). `tabular-nums`, högerjusterade belopp samt radklick till `/investments/asset/{id}` med kurshistorik och komplett transaktions-/corporate action-tabell.
* **Två bottendiagram sida vid sida (`grid-cols-1 lg:grid-cols-2 gap-6`):**
  * **Portföljallokering** (ApexCharts donut, `Inkl. kassa | Endast innehav`): topp 7 aktiva innehav + `Övriga innehav` + valfri `Kassa & Likviditet`, vit etikettext i skivor `≥ 4,5 %` och centrerat totalvärde (`Totalt värde` / `Innehavsvärde`).
  * **Totalt värdeskapande** (ApexCharts bar, `Totalt | Per år`): 5 komponenter (`Realiserat resultat`, `Orealiserat resultat`, `Utdelning`, `Ränta & Övrigt`, `Skatt & Kostnader` — grön/röd i `Totalt`, staplad per kalenderår i `Per år`).

### 5.7 AI-Chatt (Slide-Over Drawer & `/chat` via `chat.js`)
* **Helvy (`/chat`):** Vänsterkolumn med konversationshistorik och knapp **Ny chatt**; huvudområde med XSS-säker Markdown-rendering (endast vitlistade HTML-element), upp till **4 inline ApexCharts-diagram per svar** (`bar`, `horizontal_bar`, `line`, `area`, `donut` via `js/charts.js`), klickbara `follow_up_suggestions`-chips samt diskret kostnadsbadge per svar.
* **Slide-over-drawer (`max-w-[520px]` på PC):** Glider in från höger ovanpå valfri vy via topbaren eller Dashboard-knappen *Fråga AI om denna vy* och delar exakt samma `ChatService`/historik och `js/charts.js`-rendering, med knapp för att expandera till `/chat`.
* **Kontroller i chatt-huvudet:** 3-läges modellväljare (`Snabb` | `Standard` | `Djupanalys`), ny chatt-knapp och kostnadsindikator.

### 5.8 Systemadministration & Globala importmallar (`/sysadmin` via `sysadmin.js`)
* **Fliknavigering:** Under den mörka `slate-900`-bannern växlas mellan `Familjer & Inbjudningar` och `Globala importmallar` (med antal-badge och `amber`-indikator när nya befordringsbara familjeprofiler finns).
* **Sektion 1 — Globala mallar (`family_id IS NULL`):** Tabell med *Källa* + förkortat `format_fingerprint`, *Filtyp*, *Måldomän*, *Status* (`Aktiv`/`Inaktiv`), *Familjer* (aggregerad siffra) och *Senast använd*, samt åtgärderna **Visa / Redigera**, **Exportera**, **Inaktivera / Aktivera** och **Radera** (bekräftelsemodal) och knapp **+ Importera global mall (JSON)**.
* **Sektion 2 — Verifierade familjeprofiler redo att befordras:** Visar anonymiserad teknisk strukturmetadata (aldrig familje-ID, kontonamn eller kontonummer), statusbadge (`Ny globalt`, `Uppdaterad lokalt`, `Matchar global mall`) samt **Befordra till global mall** med förhandsvisnings-/redigeringsmodal (globalt visningsnamn, sanitiserad `profile_json`, överskrivningsval och valfri borttagning av källkopian).

---

## 6. Diagramstandard (ApexCharts.js)
Alla grafer delar en gemensam konfigurationsmodul (`charts.js`) så utseendet blir enhetligt:
* **Färgserie (huvudkategorier/konton):** Fast dämpad nordisk palett (`#0F766E` teal, `#2563EB` blå, `#D97706` bärnsten, `#7C3AED` violett, `#059669` smaragd, `#475569` skiffer, `#E11D48` ros).
* **Rutnät & Axlar:** Enbart horisontella streckade stödlinjer (`slate-200`), inga Y-axelramar, svenska tusentalsformat på tooltips (`12 450 kr`).
* **Budget vs. Utfall-staplar:** Budget visas som ljusgrå bakgrunds-/referensstapel (`slate-200`) eller tunn markörlinje; utfall färgas `emerald-500` (inom budget) eller `rose-500` (över budget).
* **Tomma tillstånd (Empty States):** Om en period saknar data visas aldrig en trasig graf — istället en centrerad ikon, kort förklaring och direktknapp (t.ex. *"Importera transaktioner"*).

---

## 7. Mobilvy (PWA — levererad i Fas 2.2 / v2.3.0)
Aktiveras automatiskt under `768px` (eller via `?view=mobile` på PC för testning) utan att påverka PC-vyn (`≥ 1280px`):
* **Logotyp & PWA-ikoner:** `logo-mark.png`, `favicon.ico`, `favicon-16x16.png`, `favicon-32x32.png`, `apple-touch-icon.png` (`#F8FAFC`, 11 % marginal), `icon-192.png`, `icon-512.png` och `icon-maskable-512.png` (`#F8FAFC`, 18 % safe-zone) genererade från `logo-source.png`.
* **4 bottenflikar (`≥ 44×44 px` tryckytor, `env(safe-area-inset-bottom)`):** `Översikt` (månadsväljare, `Inkl. bostad/lån` & `Inkl. pension`, 2×2 KPI-kort, kategoristatus + bottom-sheet, kontosaldon), `Granska` (svepbar kortkö med `Godkänn` / sökbar `Byt kategori` / `Extraordinär` / `+ Skapa regel`), `Ladda upp` (fil-/kameraväljare + mobilanpassad Universal Pre-Import Gate) och `Chatt` (fullhöjds mobilläge med historik-sheet).
* **iOS/Android-härdning:** `viewport-fit=cover`, `font-size: 16px` på formulärfält under `768px` (förhindrar auto-zoom), `touch-action: pan-y` på svepkort samt `overflow-x: hidden`.
* **Inga tunga 12-månadersmatriser i mobilvy:** `/budget`, `/admin` och `/sysadmin` visar ett tydligt PC-anpassat kort med valfri knapp för skrollbart läge; `/investments`, `/pension` och `/news` öppnas via toppmenyn i horisontellt skrollbara behållare.

---

## 8. Tillgänglighet & Responsiv Kvalitet
* **Kontrast:** Minst WCAG AA (`4.5:1`) på all brödtext och siffror; färg kombineras alltid med symbol eller text (`+` / `−`, `✓`, `⚡`, `⇄`) så färgblinda aldrig missar status.
* **Tangentbordsstöd:** `Esc` stänger modaler/slide-over; `Tab`/`Enter` navigerar budgetmatris och granskningskö; tydliga `focus-visible:ring-2 focus-visible:ring-teal-600`-ramar.
* **Laddningstillstånd:** Diskreta `animate-pulse` skeleton-block på KPI-kort och tabellrader under API-anrop (aldrig blockerande helskärms-spinnare).

---

## Ändringshistorik

| Version | Datum | Ändring |
| :--- | :--- | :--- |
| v1.0 | 2026-12-15 | Ursprungliga UI Design Guidelines (Nordisk Fintech, Tailwind-tokens, PC-först layout och ApexCharts-standard). |
| v1.1 | 2026-12-15 | Dokumenterade diskret visning av applikationsversion (`text-xs text-slate-400 tabular-nums`) i sidomeny, inloggningsvy och `/sysadmin` samt införde ändringshistorik. |
| v1.2 | 2026-12-15 | Uppdaterade avsnitt 5.4 med `Prognos`-kolumn, summeringsrader, revideringslinje samt flikindelad `/admin`-vy (Fas 1.2). |
| v1.3 | 2026-12-15 | Lade till fliken *Kategoriseringsregler* under `/admin` i avsnitt 5.4 samt verifierade UI-komponenter för `/transactions` (`transactions.js`) och `/import` (`import.js`) i Fas 1.3. |
| v1.4 | 2026-12-15 | Dokumenterade delad modal för regelomkörning (`recategorize-modal.js`) med Dry-run-förhandsgranskning och resultatbanner i `/transactions` och `/admin` samt direktapplicering i **+ Skapa regel**. |
| v1.5 | 2026-12-15 | Dokumenterade investeringsvyerna `/investments` & `/investments/asset/{id}` (`investments.js`, ApexCharts mot OMXSPI, `Parent_Asset_ID`-indikator, `EXITED`-växlare) samt fliken *Avanza (Investeringar)* i `/import`. |
| v1.6 | 2026-12-25 | Uppdaterade avsnitt 5.5 för enhetlig drag-and-drop-import, 2-stegs **Universal Pre-Import Gate** (Steg A: Format & live-förhandsvisning av 5 rader, Steg B: Konton & källa med 3 åtgärdsval) samt tabellvy för **Formatprofiler & Alias** (Fas 1.4.5). |
| v1.7 | 2026-12-25 | Dokumenterade badgen **Global mall** och snabbknappen **Publicera globalt** i avsnitt 5.5 (`/import`) samt lade till avsnitt 5.8 för fliken **Globala importmallar** i `/sysadmin` (`sysadmin.js`). |
| v1.8 | 2026-12-25 | Uppdaterade avsnitt 5.5 med tvåspårs-drag-and-drop-zon, **Saldokontroll-badge** (`bcmath`), redigerbar radtabell och gröna matchade kontokort för Spår 2 (`AI_DOCUMENT` / PDF & skärmdumpar). |
| v1.9 | 2026-12-25 | Synkade designriktlinjerna för **Fas 1.5 (v1.0.0)**: PC-Dashboard med global kontrollrad och 5 KPI-kort (`dashboard.js`), inline 3-nivåers drill-down med brödsmulebanner i `/transactions`, AI-chatt (`/chat` + `max-w-[520px]` drawer, `Snabb`/`Standard`/`Djupanalys`, XSS-säker Markdown & upp till 4 inline ApexCharts via `js/charts.js`) samt fliken **AI-användning & Kostnad** / **Min AI-användning** i `/admin`. |
| v1.10 | 2026-12-26 | Dokumenterade **Fas 2.1d (v2.0.0)** UI-mönster: XSS-säker GFM Markdown-tabellrendering (`tabular-nums`, auto-högerjustering), inline `[[CHART:i]]`-placering med `stacked`/`horizontal`/`sort`-badges, kopieringsknappar (*Kopiera svar* & *Kopiera chatt (Markdown)*), auto-växande `Shift+Enter`-textarea, bolagskontext-pill (*Fokus: Bolag (TICKER)*) samt kompakt 3-zons/52V-värderingsmätare (`valuation-gauge.js`) i `/investments`-tabellen. |
| v1.11 | 2026-12-26 | Dokumenterade **Fas 2.2 (v2.2.0)**: nya SPA-vyn `/pension` (`pension.js`), sidomenyvalet *Pension*, 7:e kontoklassen **Pensionssparande** med ägar-/fullmaktsbadges (`Mitt` / `Delat av ...`), Dashboard-togglen **Inkl. pension** + violett `Pension`-serie i nettoförmögenhetsgrafen, 3-läges pensionsfilter i `/investments` samt konsoliderad Avanza-/pensionsimport i `/import` (borttagen separat Avanza-flik, *Ignorerade externa konton* under *Formatprofiler & Alias*, obligatorisk ägarväljare vid `PENSION` i Steg B). |
| v1.12 | 2026-12-26 | Uppdaterade Avsnitt 7 för **Fas 2.2 (v2.3.0)**: komplett 4-fliks PWA-mobilvy (`mobile.js`, safe-area-insets, `16px`-inputskydd, svepkort, bottom-sheets), nya logotypen/favikoner/PWA-ikoner från `logo-source.png` samt förenklad direktinloggningsvy (`/login` utan kontrollkod). |
| v1.13 | 2026-12-30 | Uppdaterade Avsnitt 5.6 (**v2.9.3**): grafen **Portföljutveckling vs. OMXSPI** visar procentuell förändring från startdatum (`0,0 %`-baslinje, streckad `0 %`-referenslinje, svensk `%`-formatering på Y-axel och 2-decimals tooltip med `tabular-nums`). |
| v1.14 | 2026-12-31 | Uppdaterade Avsnitt 5.6 (**v2.12.0**): Okalen-inspirerad layout på `/investments` med datum- & tidslinjepanel (utan styrelsemöten), 5 KPI-kort (inkl. Benchmark Alpha vs. OMXSPI), fullbreddsgraf med `Vald period \| Sedan start` och kontofilter-pill, fullbreddstabell **Konton – Kassa & Kapitalmatris** (`Mobilkort \| Tabell`, 13 kolumner) med klickbar kontofiltrering, samt bibehållen toppkontrollrad och innehavstabellhuvud. |
| v1.15 | 2026-12-31 | Kompletterade Avsnitt 5.6 (**v2.13.0**): Okalens 10-kolumners innehavstabell (lokal kurs/GAV + FX, kompakt `1V / 1M / RSI`, `JMF`, `Mobilkort \| Tabell`) samt två bottendiagram sida vid sida (**Portföljallokering** och **Totalt värdeskapande**). |
| v1.16 | 2026-12-31 | Uppdaterade Avsnitt 5.1 (**v2.18.1**): ny PC-dashboardlayout — global kontrollrad överst, fullbreddsdiagram (`−5 / +6 mån` standardspann) följt av 2-kolumnslayout med tidsperiod/årsspecifik budgetväljare + kompakt summeringstabell i vänsterkolumnen och **Nettoförmögenhet & Likviditet** integrerat överst i **Balans- & Kontostatus** i högerkolumnen. |
| v1.17 | 2027-01-01 | Uppdaterade Avsnitt 5.5 (**v2.20.0**): valfri dokumentmallväljare ovanför uppladdningszonen (`Dokumentmall (PDF/bild)`), mallbanner (`✓ Verifierad mall` / `✦ Förfinad mall` / `✦ Nytt dokumentformat — mall föreslagen`), hopfällbar/auto-öppen panel **Importmall & mappningsregler (0 PII)** med svenskt återkopplingsfält + **`↻ Uppdatera mall & testa igen`**, redigerbara `PENSION_SNAPSHOT`-kort med expanderbara fonder & `bcmath`-kontrollsummebadge, samt badges **`Dokumentmall · AI`** / **`Tabell · 0 AI`** och **`Visa regler`**-modal i *Formatprofiler & Alias*. |
| v1.18 | 2027-01-01 | Uppdaterade Avsnitt 5.5 (**v2.20.4**): tog bort *Avancerad / klassisk bankimport* ur `/import` och lade till interaktiv badge **`X fil(er) väntar på bekräftelse`** med knapparna **`Återuppta granskning`** och **`Avbryt & radera`**. |
| v1.19 | 2027-01-01 | Uppdaterade Avsnitt 5.6 (**v2.20.8**): omstrukturerade `/pension` (*Översikt & Innehav*) med fullbredds diagramrad (`Kapitalutveckling (SEK)` ~67 % bredd, `350 px` höjd, tidsspannsfilter `1M`–`Allt`/`Eget`, periodbadge & kontopill + fördelnings-donut ~33 % med snabbväxel `Tillgångsslag \| Pensionskategori` och `tabular-nums`-legend) samt `Pensionskonton` i kompakt fullbredds-grid (`md:grid-cols-2 xl:grid-cols-3`). |