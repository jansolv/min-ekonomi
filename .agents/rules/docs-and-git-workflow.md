---
trigger: always_on
description: Obligatoriskt arbetsflöde efter varje ändring — uppdatera specifikationer, användarguide, verifiera säkerhet/syntax samt committa och pusha till GitHub.
---

# Obligatoriskt arbetsflöde vid kod- och designändringar

Efter varje genomförd kod-, databas-, konfigurations- eller UI-ändring i projektet **MÅSTE** du slutföra följande steg i exakt denna ordning innan uppgiften markeras som klar:

## 1. Uppdatera specifikationer, dokumentation & versionsnummer
### 1.1 Stega appversionen (`VERSION`)
Vid varje kod-, databas-, konfigurations- eller UI-ändring **MÅSTE** filen `VERSION` i projektroten stegas enligt SemVer:
- **Öka `PATCH` (`+0.0.1`)** vid buggfixar, småjusteringar, säkerhetsfixar, konfiguration eller refaktorering.
- **Öka `MINOR` (`+0.1.0`, nollställ `PATCH` till `0`)** vid nya funktioner eller ny delfas.
- **Öka `MAJOR` (`+1.0.0`, nollställ `MINOR` och `PATCH` till `0`)** endast vid färdigställd huvudfas (`1.0.0` efter Fas 1, `2.0.0` efter Fas 2) eller på användarens uttryckliga begäran.
- *(Om en commit enbart rör `/docs/` eller `.agents/` utan kod-, databas-, konfigurations- eller UI-ändringar behöver inte `VERSION` stegas.)*

### 1.2 Uppdatera dokument i `/docs/` och stega dokumentversionen
Granska vilka dokument som berörs av ändringen och uppdatera dem direkt så att `/docs/` alltid speglar det faktiska systemet:
- **`docs/kravspecifikation*.md`**: Uppdatera om ett krav (FR/NFR) läggs till, ändras, omdefinieras eller flyttas mellan Fas 1 och Fas 2.
- **`docs/arkitekturspecifikation*.md`**: Uppdatera alltid vid ändringar i databastabeller, kolumner, index, API-endpoints, katalogstruktur, säkerhets-/krypteringsflöden, cron-jobb eller externa tjänster.
- **`docs/implementeringsplan*.md`**: Uppdatera status för pågående fas (t.ex. `[x]` på levererade delmoment), notera eventuella nya deluppgifter och håll kravspårbarhetsmatrisen (RTM) synkad.
- **`docs/ui_design_guidelines*.md`**: Uppdatera om färgtokens, layout, navigering, komponenter, badges, grafer eller tangentbordsgenvägar ändras.
- **`docs/anvandarguide.md`**: Uppdatera **alltid** när något synligt beteende, en vy, knapp, importflöde, inställning eller behörighet ändras. Håll språket på klar svenska och märk tydligt vilken roll som berörs (`SYSTEM_ADMIN`, `FAMILY_ADMIN`, `FAMILY_MEMBER`).

**Obligatorisk dokumentversionsstämpel för varje ändrad fil i `/docs/`:**
1. Öka dokumentets versionsnummer (t.ex. `v1.1` → `v1.2`) i både huvudrubriken (`# ... (vX.Y)`) och metadata-raden direkt under rubriken (`> **Version:** vX.Y | **Senast uppdaterad:** YYYY-MM-DD`).
2. Uppdatera datumet (`YYYY-MM-DD`) i metadata-raden.
3. Lägg till en ny rad i tabellen under `## Ändringshistorik` längst ned i dokumentet (`| Version | Datum | Ändring |`).

Om en ändring enbart är en intern refaktorering utan påverkan på krav/arkitektur/UI/användning, ange kort i svaret varför dokumenten inte behövde ändras.

## 2. Verifiering & säkerhetskontroll före commit
1. Kör `php -l <fil>` på samtliga ändrade eller nyskapade PHP-filer och åtgärda eventuella fel.
2. Kör `git status` och `git diff --cached` (eller `git diff`) och verifiera att **inga** av följande filer ingår:
   - `config/.env.php` eller hårdkodade API-nycklar, lösenord eller krypteringsnycklar
   - riktiga bank-/Avanza-filer (`.xlsx`, `.xlsm`, `.csv`, `.pdf`, skärmdumpar)
   - filer i `storage/backups/`, `storage/logs/`, `storage/sessions/` eller `storage/tmp_uploads/` (förutom `.gitkeep` och `.htaccess`)
3. Om `database/schema.sql` har ändrats: meddela användaren tydligt i slutsvaret vilken SQL-migrering som behöver köras i phpMyAdmin på Miss Hosting.

## 3. Automatisk Git Commit & Push till GitHub
1. Stagea alla avsedda ändringar (kod + uppdaterade `/docs/`-filer):
   `git add -A` *(verifiera först via `git status` att inget känsligt finns med)*.
2. Skapa en tydlig commit enligt Conventional Commits på svenska:
   - Format: `<typ>(<område>): <kort beskrivning>`
   - Exempel: `feat(fas-1.1): implementera CryptoService och TenantGuard samt uppdatera docs`
   - Typer: `feat`, `fix`, `docs`, `refactor`, `style`, `chore`, `security`
3. Pusha ändringarna till GitHub:
   `git push origin <aktuell-branch>` (vanligtvis `main`).
4. **Säkerhetsgränser för Git:**
   - Kör **aldrig** `git push --force` eller `git reset --hard` utan uttryckligt godkännande från användaren.
   - Om `git push` misslyckas (t.ex. p.g.a. autentisering eller konflikt), avbryt direkt och rapportera exakt felmeddelande till användaren.

## 4. Slutrapport efter utförd uppgift
Avsluta alltid svaret med en kort sammanfattning innehållande:
- Ny applikationsversion (`VERSION`, eller besked om att `VERSION` lämnades oförändrad vid ren dokumentationsändring)
- Vilka kodfiler som ändrats
- Vilka dokument i `/docs/` som uppdaterats samt deras nya versionsnummer (t.ex. `v1.1` → `v1.2`)
- Commit-hash och bekräftelse på att ändringen pushades till GitHub (vilket triggar automatisk deploy till Miss Hosting på `main`)
- Eventuella manuella steg på Miss Hosting (t.ex. SQL-migrering eller ny nyckel i `.env.php`).