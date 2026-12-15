# Min Ekonomi — Projektinstruktioner för Antigravity

## Projektöversikt & Arkitekturramar
Du utvecklar **Min Ekonomi**, en multi-tenant familjeekonomi- och investeringsapp för drift på **Miss Hosting (cPanel)**.

Följ alltid projektets gällande specifikationer i `/docs/`:
- `docs/kravspecifikation.md` (Funktionella & icke-funktionella krav, FR/NFR)
- `docs/arkitekturspecifikation.md` (31-tabellers multi-tenant-schema, kryptering, nyckelflöden)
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