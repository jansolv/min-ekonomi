# Användarguide: Min Ekonomi (v1.1)

> **Version:** v1.1 | **Senast uppdaterad:** 2026-12-15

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
  2. Öppna e-postmeddelandet: det innehåller en engångslänk samt en **2-siffrig kontrollkod** (giltig i 15 minuter).
  3. Klicka på länken i e-postmeddelandet (eller ange token manuellt om du loggar in på en annan enhet), skriv in den 2-siffriga kontrollkoden och klicka på **Verifiera och logga in**.
- **Sessionstimeout & Utloggning (`SYSTEM_ADMIN`, `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  - Klicka på ditt namn uppe till höger i toppbaren (eller gå till **Inställningar** `/admin`) för att ställa in din personliga **inaktivitetstimeout** mellan **15 och 480 minuter** (standard: 120 minuter).
  - Klicka på **Logga ut** i användarmenyn för att avsluta sessionen omedelbart på både klient och server.
- **Navigering på PC:**
  - Sidomenyn till vänster (224 px) kan fällas ihop till kompakt ikonläge (64 px) med menyknappen högst upp till vänster.
  - Tangentbordet `Esc` stänger öppna menyer och sidopaneler.

## 2. Ekonomiöversikt (Dashboard)
- KPI-kort, globala filter (period, *Exkl./Inkl. extraordinära*, *Inkl. fastigheter/bolån*) och 3-nivåers drill-down. *(Fylls i vid Fas 1.5)*

## 3. Konton, Skulder & Fordringar
- Hantering av bankkonton, kreditkort, Avanza, fordringar/utlägg och bolån/skulder. *(Fylls i vid Fas 1.2)*

## 4. Budget & Helårsprognos
- Import av befintliga budgetar/regler från Excel, månadsmatris och budgetrevidering under pågående år. *(Fylls i vid Fas 1.2)*

## 5. Import av transaktioner & Avanza-pensionsfilter
- Import från Skandiabanken (CSV/Excel), Avanza (`transaktioner.csv` / `positioner.csv` inkl. permanent ignorering av privata pensionskonton) samt skärmdumpar/PDF via OCR-staging. *(Fylls i vid Fas 1.3–1.5)*

## 6. Transaktioner, Kategorisering & Extraordinära poster
- Arbeta i *Att granska*-kön, hantera tvetydiga leverantörer (t.ex. Ellevio/Fortum), splitta transaktioner och flagga extraordinära poster. *(Fylls i vid Fas 1.3)*

## 7. Investeringar & Portföljuppföljning
- Kontomatris, innehav, GAV, avkastning mot OMXSPI och drill-down per värdepapper. *(Fylls i vid Fas 1.4)*

## 8. AI-Chatt & Kostnadskontroll
- Använda slide-over-chatten, välja modell-läge (*Auto / Enkel / Djupanalys*) och följa AI-kostnader. *(Fylls i vid Fas 1.5)*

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
- **Schemalagda cron-jobb på Miss Hosting (cPanel Cron):**
  - Veckovis databasbackup (`.sql.gz`, 12 veckors gallring):
    `/usr/local/bin/php -q <appmapp>/cron/backup_db.php >> <appmapp>/storage/logs/cron_backup_db.log 2>&1`
  - Nattlig städning av temporära uppladdningar (> 24 h):
    `/usr/local/bin/php -q <appmapp>/cron/cleanup_tmp_uploads.php >> <appmapp>/storage/logs/cron_cleanup_tmp.log 2>&1`
- **Aktuell appversion (`SYSTEM_ADMIN`, `FAMILY_ADMIN`, `FAMILY_MEMBER`):**
  - Installerad applikationsversion (t.ex. `v0.1.1`) visas alltid diskret längst ned i vänstermenyn, längst ned på inloggningssidan samt i systemöversikten under `/sysadmin`.

---

## Ändringshistorik

| Version | Datum | Ändring |
| :--- | :--- | :--- |
| v1.0 | 2026-12-15 | Grundstruktur samt dokumentation av Magic Link-inloggning, inbjudningar, sessionstimeout och Systemadmin (Fas 1.1). |
| v1.1 | 2026-12-15 | Dokumenterade visning av applikationsversion i gränssnittet samt införde standardiserad dokumentversionshantering. |