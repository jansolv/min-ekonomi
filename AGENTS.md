# Min Ekonomi — Projektinstruktioner för Antigravity

## Projektöversikt & Arkitekturramar
Du utvecklar **Min Ekonomi**, en multi-tenant familjeekonomi- och investeringsapp för drift på **Miss Hosting (cPanel)**.

Följ alltid projektets gällande specifikationer i `/docs/`:
- `docs/kravspecifikation.md` (Funktionella & icke-funktionella krav, FR/NFR)
- `docs/arkitekturspecifikation.md` (34-tabellers multi-tenant-schema, kryptering, nyckelflöden)
- `docs/implementeringsplan.md` (Fasindelning Fas 1.1–2.2 & kravspårbarhetsmatris)
- `docs/ui_design_guidelines.md` (Nordisk Fintech, Tailwind-tokens, svensk talformatering, PC-först ≥ 1280px)
- `docs/anvandarguide.md` (Slutanvändarguide per roll)

## Icke-förhandlingsbara tekniska krav
1. **Driftmiljö:** Ren **PHP 8.2+ med 0 `vendor/`-beroenden**. Använd endast inbyggda PHP-tillägg (`PDO`, `openssl`, `hash_hkdf`, `hash_hmac`, `bcmath`, `ZipArchive`, `SimpleXML`, `zlib`, `curl`). Installera aldrig Composer-paket eller Node-byggsteg för produktion.
2. **Zero AI Math:** All budget-, saldo-, prognos-, split-, skuld- och GAV-beräkning utförs deterministiskt i PHP (`bcmath`) och MySQL (`DECIMAL(16,2)` / `DECIMAL(18,6)`). AI används endast för kategorisering, OCR/Vision och chatt.
3. **Multi-Tenant-isolering (`TenantGuard`):** Varje familjetabell kräver `family_id NOT NULL`. Hämta alltid `family_id` från serververifierad session — aldrig från klientparametrar.
4. **Kryptering & Dataminimering:** Bankkontonummer, clearingnummer, kortnummer och lånenummer får aldrig lagras i klartext eller exponeras i loggar/AI-anrop. Använd `CryptoService` (AES-256-GCM + HKDF per tenant + HMAC-SHA256 Blind Index) och `PiiScrubber`. Uppladdade källfiler raderas omedelbart (`unlink()`) efter godkänd/avbruten import.
5. **Roller (RBAC):** Respektera alltid 3-nivåers rollmodell: `SYSTEM_ADMIN`, `FAMILY_ADMIN`, `FAMILY_MEMBER`.
6. **Frontend & Svensk UX:** Tailwind CSS + Vanilla JS + ApexCharts.js. Svenskt gränssnitt, `tabular-nums`, högerjusterade belopp, äkta minustecken (`−`), hårt mellanslag som tusentalsavgränsare och maskade kontonummer (t.ex. `Allkonto (****-4)`).
7. **Cron-skript på Miss Hosting (`/cron/*.php`):** cPanel Cron körs med `/usr/local/bin/php -q <appmapp>/cron/<skript>.php >> <appmapp>/storage/logs/<logg>.log 2>&1`, där `PHP_SAPI` kan vara `cgi-fcgi` (inte enbart `cli`) och `getcwd()` är hemkatalogen. Samtliga cron-skript **MÅSTE** därför:
   - Blockera webbanrop med `if (!empty($_SERVER['REQUEST_METHOD']) || !empty($_SERVER['HTTP_HOST']))` (aldrig en hård `PHP_SAPI !== 'cli'`-spärr).
   - Alltid använda `__DIR__` / `dirname(__DIR__)` för `require_once` och filvägar — aldrig relativa sökvägar beroende av `getcwd()`.
   - Skriva en tydlig, tidsstämplad statusrad (`[YYYY-MM-DD HH:MM:SS] ...`) till `STDOUT` vid lyckad körning och till `STDERR` (med `defined('STDERR')` + fallback `php://stderr` för `cgi-fcgi`) vid fel.
8. **Versionshantering (`VERSION` & `/docs/`):** Stega alltid filen `VERSION` vid kod-, databas-, konfigurations- eller UI-ändringar (`PATCH` `+0.0.1` för fixar/justeringar/refaktorering, `MINOR` `+0.1.0` för nya funktioner/delfaser, `MAJOR` `+1.0.0` först vid slutförd huvudfas eller på användarens begäran; hoppa över vid rena `/docs/`- eller `.agents/`-commits). För varje ändrat dokument i `/docs/` ska alltid dokumentets versionsnummer (t.ex. `v1.1` → `v1.2`), datum och `## Ändringshistorik` uppdateras. Se `.agents/rules/docs-and-git-workflow.md`.
9. **Databasanslutningar & sessionslås vid långa externa/AI-anrop på Miss Hosting:** Gäller **alla** tjänster och endpoints som gör MindStudio-anrop eller andra externa HTTP-anrop (> 5–10 s), för att förhindra `SQLSTATE[HY000]: 2006 MySQL server has gone away` och sessionsköer:
   - **Släpp PHP-sessionslåset först:** Anropa `TenantGuard::releaseSessionLock()` (d.v.s. `session_write_close()` om `session_status() === PHP_SESSION_ACTIVE` och `$_SESSION` inte längre ska muteras) direkt efter `TenantGuard`/CSRF-kontroll — både före långa AI-anrop och på tunga läsande `GET`-endpoints — så att parallella anrop från SPA:n aldrig blockerar varandra.
   - **Stäng före och återanslut efter:** Ladda all nödvändig DB-data i minnet först, kör `Database::reset()` *omedelbart innan* det externa cURL-/MindStudio-anropet (när `!Database::hasActiveTransaction()`), och kör `Database::reconnect()` (eller `Database::ensureAlive()`) direkt efteråt i `try ... finally` innan något skrivs till databasen (inkl. `AiUsageLogger::log()`).
   - **Cacha aldrig en död PDO-referens över AI-anrop:** Tjänsteklasser som lever över ett MindStudio-anrop (t.ex. `*Service`, `AiUsageLogger` eller API-endpoints) får **aldrig** fortsätta använda en `$this->db` / `$this->pdo` som hämtats *före* `Database::reset()`. Hämta alltid färsk aktiv anslutning via `Database::resolveLive()` / `Database::ensureAlive()` / `Database::connection()` (eller uppdatera `$this->db = Database::reconnect()` explicit i samtliga inblandade instanser efter anropet). Skicka aldrig en redan öppnad `PDO`-instans vidare i konstruktorer när `$injectedPdo === null` räcker.
   - **cURL-timeout:** Långa MindStudio-flöden (rapporter, veckobrev, nyhetssvep, optimering) ska ha minst `180 s` timeout.
   - **Obligatoriskt testkrav:** Nya AI-tjänster ska ha ett enhetstest som anropar `Database::reset()` inuti det mockade AI-svaret och verifierar att både kostnadsloggning (`AiUsageLogger::log()`) och efterföljande DB-anrop går igenom utan död PDO-referens.