# Code review — modificări necomise (working tree)

Data: 2026-11-29
Sursa: `/code-review` pe modificările necomise (`git diff origin/HEAD...HEAD` era gol).
Constatările nu au fost verificate a doua oară.

## De rezolvat înainte de merge

### 1. Blocarea contului de către altcineva (login + resetare parolă)
- **Fișier:** `app/Users/Providers/AppServiceProvider.php:53` (rutele în `routes/user.php:19-21`)
- **Problema:** limita pe cont face parte din limiterul `login`, care protejează și `/password/forgot` și `/password/reset`. Middleware-ul de throttle numără toate cererile, reușite sau nu. Cheia ignoră IP-ul și ruta.
- **Scenariu:** un atacator trimite 20 de cereri `POST /password/forgot` (sau `/login`) cu `victim@club.ro` și `organization_id=1`, de pe orice IP-uri. Timp de o oră, userul real primește 429 pe `/login` și pe `/password/reset`, deci nu își poate nici recupera contul.
- **Fix:** se numără doar login-urile eșuate (`RateLimiter::hit` în `AuthController` când verificarea parolei pică), sau fiecare rută primește limiterul ei și resetarea parolei rămâne în afara limitei pe cont.

### 2. Regula `current_password` la schimbarea propriului e-mail se poate ocoli
- **Fișier:** `app/Users/Http/Controllers/Api/UserController.php:277`, `app/Users/Http/Controllers/Api/GdprController.php`
- **Problema:** regula se aplică doar pe `/me/privacy/rectification`. Un operator își poate schimba propriul e-mail fără parolă prin:
  - `PUT /users/{self}` sau `/administrators/{self}`, pentru că `targetExceedsActor` întoarce false când userul se editează pe sine;
  - `/users/{self}/privacy/rectification`, unde `$user` e setat și verificarea e sărită.
- **Scenariu:** cu un bearer token de admin furat, `PATCH /users/{own_id} {"email":"attacker@x"}` reușește fără parolă. Următoarea resetare de parolă ajunge în inboxul atacatorului, exact ce comentariul din `GdprController` spune că nu trebuie să se întâmple.
- **Fix:** se cere și se verifică `current_password` ori de câte ori cel care face cererea e chiar userul editat și e-mailul se schimbă: în `UpdateUserRequest`/`UserController::update` și în `GdprController::rectify` (cu `$subject->is($request->user())` în loc de `! $user`).

### 3. Grupurile globale (`organization_id` NULL) dau 422
- **Fișier:** `app/Users/Http/Requests/UpdateUserRequest.php`, `app/Users/Http/Requests/StoreUserRequest.php`
- **Problema:** `group_ids.*` folosește acum `makeOwnedOnly`, care respinge grupurile cu `organization_id` NULL. `DatabaseSeeder` creează `admin`/`manager`/`staff` ca grupuri globale. Când userul se editează pe sine, nici nu își poate păstra setul actual de grupuri, pentru că o verificare separată de egalitate cere ca `group_ids` să rămână identice.
- **Scenariu:**
  - un user din grupul global `staff` e editat în UI (se schimbă doar telefonul, `group_ids` se trimite neschimbat) și primește 422 „The selected group_ids.0 is invalid”;
  - un admin din grupul global `admin` nu își mai poate salva propriul profil cât timp trimite `group_ids`.
- **Fix:** se acceptă id-urile pe care userul editat le are deja, chiar dacă grupurile sunt globale, sau grupurile globale se migrează pe fiecare organizație. Minimum: trebuie verificate seeder-ul și datele existente.

### 4. 429 pe pagina de login pentru toți cei din spatele aceluiași IP
- **Fișier:** `routes/user.php:22`
- **Problema:** căutările publice de organizație (`/organizations/slug/{slug}`, `/organizations/by-url`) folosesc `throttle:expensive` (10 cereri/min). Pentru cereri anonime cheia este IP + header-ul de organizație + „anonymous”, iar limita e comună cu toate celelalte rute `expensive`.
- **Scenariu:** membrii de pe Wi-Fi-ul sălii ies pe internet prin același IP (NAT). Dacă peste 10 oameni deschid pagina de login într-un minut, `/organizations/by-url` dă 429, UI-ul nu poate încărca organizația și login-ul e blocat.
- **Fix:** un limiter separat, mai generos, pentru căutările publice, pe IP și pe rută.

### 5. 403 fals „Shared resource is read-only”
- **Fișier:** `app/Users/Models/Concerns/BelongsToAuthenticatedOrganization.php:47`
- **Problema:** `guardSharedRow` tratează rândul ca resursă globală când `getOriginal('organization_id') === null`. Valoarea e null și când modelul a fost încărcat cu un `select()` fără coloana `organization_id`. Verificarea acoperă acum 19 modele, inclusiv `User`.
- **Scenariu:** codul face `User::query()->select(['id','email'])->find($id)->update([...])`, autentificat ca user al organizației, și primește 403 deși rândul aparține organizației.
- **Fix:** se verifică explicit dacă atributul există (`array_key_exists` pe `getOriginal()`, altfel se reîncarcă modelul), sau se face o interogare în baza de date.

## Minore

### 6. Politica de parolă ignoră grupurile noi din cerere
- **Fișier:** `app/Users/Http/Requests/UpdateUserRequest.php`, `StoreUserRequest.php`
- **Problema:** `passwordPolicyType()` alege politica după drepturile actuale ale userului editat (`users.manage`/`groups.manage`) și ignoră `group_ids` din aceeași cerere. `StoreUserRequest` o alege doar după calea rutei.
- **Scenariu:** `PATCH /users/5 {"password":"abcdefgh","group_ids":[adminGroupId]}` trece de politica de operator. Userul 5 devine administrator cu o parolă care nu respectă politica de administrator.
- **Fix:** politica se calculează din drepturile grupurilor cerute (`PrivilegeGuard::rightsOfGroups`), combinate cu drepturile actuale.

### 7. Golurile din protecția SSRF a hostului SMTP
- **Fișier:** `app/Users/Support/SmtpHostGuard.php:50`
- **Problema:** trec două tipuri de host:
  - un hostname care nu se rezolvă la nicio adresă, pentru că rezultatul gol al lui `resolve()` face bucla de verificare să treacă;
  - intervalul CGNAT 100.64.0.0/10, pe care `FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE` nu îl acoperă. De exemplu 100.100.100.200, o adresă de metadate cloud.
- **Fix:** se resping hosturile fără adrese rezolvate și se blochează explicit 100.64.0.0/10, 198.18.0.0/15 etc.

### 8. Trimitere tăcută prin mailerul de sistem
- **Fișier:** `app/Users/Services/OrganizationMailerService.php:33`
- **Problema:** setările SMTP salvate cu porturi custom valide (8025, 2587) pică acum verificarea `ALLOWED_PORTS` la trimitere. Mailurile pleacă prin mailerul de sistem, cu adresa From a platformei. Singura urmă e un warning în log.
- **Fix:** o verificare de date sau o migrare care marchează aceste setări, sau afișarea respingerii către organizație (de exemplu în GET-ul setărilor SMTP).

### 9. Documentația API se reactivează în producție
- **Fișier:** `.env.example:100`
- **Problema:** `config/security.php` dezactivează implicit documentația API în producție, dar `.env.example` setează `API_DOCS_ENABLED=true`, care anulează asta.
- **Scenariu:** un deploy pornit din `.env.example` cu `APP_ENV=production` expune public `/api/documentation` și JSON-ul OpenAPI, în ciuda middleware-ului `RestrictApiDocs`.
- **Fix:** `API_DOCS_ENABLED` se lasă gol sau comentat în `.env.example`, ori se setează `false`.
