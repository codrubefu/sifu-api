# Audit de securitate — sifu-api (Laravel)

Data: 2026-11-29 · Branch: `main` (commit `306c99e`) · Scop: doar backend-ul Laravel.

## Rezumat

Am verificat rutele, middleware-ul de autentificare și drepturi, izolarea între organizații (scope global, `OrganizationScopedExistsRule`), utilizatorii și grupurile, GDPR, documentele, plățile și callback-ul lor, rapoartele, câmpurile custom, șabloanele de e-mail, PDF-urile, SMTP și configurația (CORS, security, swagger, docker). Baza e solidă: tokenurile sunt hash-uite și expiră, tenant-ul e verificat pe aproape toate resursele, callback-ul are semnătură HMAC, URL-urile de download sunt semnate, iar Dompdf are `isRemoteEnabled=false`.

Constatări: **2 × P1, 5 × P2, 8 × P3**. **Verdict: nu e gata de producție** până nu se rezolvă cele două P1.

Priorități: **P1** blocant · **P2** înainte de lansare / în prima lună · **P3** recomandat.

---

## Constatări

### [P1] Escaladare de privilegii: cine are `users.manage` își poate da orice grup și poate prelua contul unui administrator

- **Locație:** `app/Users/Http/Controllers/Api/UserController.php:255-297`, `app/Users/Http/Requests/UpdateUserRequest.php` (`group_ids`, `password`, `email`), `app/Users/Http/Requests/StoreUserRequest.php`
- **Problemă:** Nu se verifică dacă cel care face modificarea are el însuși drepturile pe care le acordă. Nu se verifică nici rolul celui modificat: `/clients/{id}`, `/administrators/{id}` și `/users/{id}` duc în același `update`. Se pot schimba fără restricții `group_ids`, `password` (doar `min:8`, deci se ocolește și `PasswordPolicy::for('administrator')`), `email` și `active`. Aceeași problemă apare la `GroupController::update`: `groups.manage` poate adăuga orice drept în orice grup al organizației, inclusiv în cel din care face parte.
- **Exploatare:**
  1. Un recepționer primește `users.manage` doar ca să gestioneze membrii. El trimite `PATCH /api/users/{id_propriu}` cu `{"group_ids":[<id grup admin>]}` și obține toate drepturile.
  2. Alternativ, trimite `PATCH /api/administrators/{id_admin}` cu `{"password":"Parola123"}`, sau cu `{"email":"atacator@x.ro"}` urmat de `/password/forgot`, și preia contul adminului. Tokenurile adminului sunt revocate, deci adminul pierde și accesul.
- **Fix** (în `UpdateUserRequest` / `StoreUserRequest`):

```php
public function after(): array
{
    return [function (Validator $v) {
        $actor = $this->user();
        $target = $this->route('user');

        // 1. Nu poți acorda drepturi pe care nu le ai
        if ($this->has('group_ids')) {
            $granted = Right::query()
                ->whereHas('groups', fn ($q) => $q->whereKey($this->input('group_ids', [])))
                ->pluck('name');
            if ($granted->contains(fn ($r) => ! $actor->hasRight($r))) {
                $v->errors()->add('group_ids', 'Nu poți acorda drepturi pe care nu le deții.');
            }
        }

        // 2. Nu poți modifica un utilizator cu mai multe drepturi decât tine
        if ($target && ! $target->is($actor)
            && $target->rightNames()->diff($actor->rightNames())->isNotEmpty()) {
            $v->errors()->add('user', 'Nu poți modifica un utilizator cu privilegii superioare.');
        }

        // 3. Nu-ți poți modifica propriile grupuri
        if ($target?->is($actor) && $this->has('group_ids')) {
            $v->errors()->add('group_ids', 'Nu îți poți modifica propriile grupuri.');
        }
    }];
}

// Politica de parolă în funcție de țintă, nu doar min:8:
'password' => ['sometimes', 'nullable', 'string',
    PasswordPolicy::for($this->route('user')?->hasAnyRight(['users.manage']) ? 'administrator' : 'operator')],
```

`rightNames()` e un helper nou pe `User`: întoarce colecția de nume de drepturi efective. În `StoreGroupRequest` / `UpdateGroupRequest` adaugi aceeași regulă 1: `right_ids` nu poate conține drepturi pe care actorul nu le are.

- **Teste:**
  - un utilizator care are doar `users.manage` face `PATCH /api/users/{self}` cu `group_ids=[admin]` → 422;
  - același utilizator face `PATCH /api/administrators/{admin}` cu `password` sau `email` → 422;
  - un utilizator care are doar `groups.manage` face `PATCH /api/groups/{grupul_lui}` cu un drept pe care nu îl are → 422.

---

### [P1, condiționat] Rândurile globale (`organization_id IS NULL`) pot fi modificate sau șterse de orice organizație

- **Locație:** `app/Users/Models/Concerns/BelongsToAuthenticatedOrganization.php:28-31` (`orWhereNull`), `app/Users/Support/OrganizationScopedExistsRule.php`. Sunt afectate `update`/`destroy` din `GroupController`, `LocationController`, `LocationGroupController`, `GradeController`, `ServiceController`, `EventCategoryController`, `ArticleController`, `CustomFieldController` etc.
- **Problemă:** Scope-ul global face rândurile cu `organization_id` NULL vizibile tuturor organizațiilor. Route model binding le rezolvă, deci `update`/`destroy` merg și pe ele. `database/seeders/DatabaseSeeder.php:28-61` creează grupurile globale `admin` (toate drepturile), `manager` și `staff`, iar `LocationSeeder` creează locații globale. Comanda `CreateOrganizationAdmin` creează în schimb grupuri pe organizație, deci riscul există doar dacă `db:seed` a rulat vreodată în producție.
- **Exploatare:**
  - adminul organizației A trimite `PATCH /api/groups/{admin_global}` și schimbă drepturile sau numele grupului pentru toate organizațiile care îl folosesc;
  - orice `users.manage` își poate atribui grupul global `admin` (vezi P1 de mai sus), pentru că `OrganizationScopedExistsRule` acceptă rândurile NULL;
  - un `DELETE /api/locations/{globală}` afectează toate organizațiile.
- **Fix:**
  - rândurile partajate devin read-only pentru tenanți, cu un trait sau o policy comună:

    ```php
    // ex. într-un helper apelat la începutul fiecărui update/destroy
    abort_if($model->organization_id === null, 403, 'Resursă globală, read-only.');
    ```

  - pentru `group_ids`, `OrganizationScopedExistsRule` ar trebui să accepte doar grupuri ale organizației, nu și cele NULL;
  - pe producție, rulezi verificarea și cureți ce găsești:

    ```sql
    SELECT 'groups' t, id, name FROM groups WHERE organization_id IS NULL
    UNION ALL SELECT 'locations', id, name FROM locations WHERE organization_id IS NULL
    UNION ALL SELECT 'services', id, name FROM services WHERE organization_id IS NULL;
    ```

    Dacă există rânduri, le elimini sau le muți pe organizații.
- **Test:** organizația A face `PATCH`/`DELETE` pe un grup sau o locație cu `organization_id = null` → 403. Un utilizator cu `users.manage` face `PATCH /api/users/{x}` cu `group_ids=[grup global]` → 422.

---

### [P2] Utilizatorul își poate schimba singur e-mailul fără reautentificare

- **Locație:** `app/Users/Http/Controllers/Api/GdprController.php:72-94` (`PATCH /api/me/privacy/rectification`)
- **Problemă:** `email` se poate schimba fără `current_password`, fără confirmarea noii adrese și fără notificare pe adresa veche. Răspunsul întoarce modelul brut (`$subject->fresh()`), care expune `push_token`, `notification_consents` și alte câmpuri.
- **Exploatare:** Cineva fură un token (valabil 7 zile), schimbă e-mailul pe al lui, face `/password/forgot` și preia contul definitiv. Victima nu e anunțată.
- **Fix:**
  - pe varianta self-service ceri `'current_password' => ['required_with:email', 'current_password']`;
  - trimiți o notificare pe adresa veche;
  - ideal, schimbi adresa abia după confirmarea printr-un link trimis pe cea nouă;
  - răspunsul trece printr-un `UserResource`.
- **Test:** `PATCH /me/privacy/rectification` cu `email` și fără `current_password` → 422.

---

### [P2] Rate limiting pe login ocolibil, fără limită pe cont

- **Locație:** `app/Users/Providers/AppServiceProvider.php:49-62`
- **Problemă:** Cheia e `sha256(ip | organization_id | email)`. Un atacator care schimbă IP-ul are 5 încercări pe minut pentru fiecare IP, pe același cont, fără nicio limită globală pe cont. Același limiter acoperă `/password/forgot` și `/password/reset`.
- **Fix:**

```php
RateLimiter::for('login', fn (Request $r) => [
    Limit::perMinute(config('security.rate_limits.login_per_minute'))
        ->by($this->rateLimitKey($r, (string) $r->input('email'))),
    Limit::perHour(20)->by('acct|'.$r->input('organization_id').'|'.mb_strtolower((string) $r->input('email'))),
]);
```

- **Notă (P3):** dacă userul nu există, `Hash::check` nu rulează (`AuthController.php:27`), deci răspunsul vine mai repede și conturile pot fi enumerate după timp. Soluția e un `Hash::check($password, $dummyHash)` când userul lipsește.

---

### [P2] `per_page` nelimitat

- **Locație:** `UserController.php:71,114,251`, `GroupController.php:41`, `ServiceController.php:49`, `RightController.php:39`, `ArticleController.php:29,83`, `LocationGroupController.php:29`, `EventCategoryController.php:45`, `EventParticipantController.php:62,130`, `EventOccurrenceController.php:57` (implicit 200) și `:98`
- **Exploatare:** `GET /api/users?per_page=1000000` epuizează memoria serverului (DoS) și permite exportul în masă al datelor personale fără dreptul `reports.export`.
- **Fix:** un helper comun, folosit peste tot:

```php
function perPage(Request $r, int $default = 15, int $max = 100): int
{
    return min(max($r->integer('per_page', $default), 1), $max);
}
```

- **Test:** `GET /api/users?per_page=100000` întoarce `meta.per_page = 100`.

---

### [P2] SSRF prin setările SMTP ale organizației

- **Locație:** `app/Users/Http/Requests/StoreSmtpSettingRequest.php:18`, `UpdateSmtpSettingRequest.php` (`host` e orice string, `port` e liber)
- **Exploatare:** Un admin de organizație cu `smtp_settings.manage` pune `host=127.0.0.1`, `10.x.x.x` sau `169.254.169.254` și un `port` intern (6379 Redis, 3306 MySQL). Când aplicația trimite e-mailuri, deschide conexiuni din rețeaua serverului, ceea ce permite scanare de porturi și atacuri pe servicii interne.
- **Fix:**
  - o regulă de validare care rezolvă DNS-ul și respinge IP-urile private, loopback și link-local:

    ```php
    $ips = gethostbynamel($host) ?: [];
    foreach ($ips as $ip) {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            $fail('Host SMTP nepermis.');
        }
    }
    ```

  - porturi permise: `Rule::in([25, 465, 587, 2525])`;
  - aceeași verificare se reface la momentul trimiterii, în transportul per-organizație, ca protecție la DNS rebinding.

---

### [P2] Endpoint public care expune date financiare ale organizației

- **Locație:** `routes/user.php:21-22`, `app/Users/Http/Resources/OrganizationResource.php`
- **Problemă:** Fără autentificare, `GET /api/organizations/slug/{slug}` și `/organizations/by-url` întorc `cont` (IBAN), `bank`, `cui`, `capital`, plus contoarele `receipt_number`, `invoice_number` și `bill_number`. Contoarele dezvăluie volumul afacerii. Ruta `slug/{slug}` nu are nici throttle.
- **Fix:** un `PublicOrganizationResource` care întoarce doar `id`, `slug`, `name`, `url` și branding, plus `throttle:expensive` pe ruta cu slug. Datele complete rămân pe un endpoint autentificat.

---

### [P3] Alte observații

| # | Constatare | Locație | Recomandare |
|---|---|---|---|
| 1 | Swagger UI și JSON-ul public | `config/l5-swagger.php:67-72` (middleware gol); pachetul e în `require` | middleware `auth` / IP allowlist sau dezactivat în producție |
| 2 | Tokenuri valabile 7 zile, fără expirare la inactivitate | `config/security.php` (`BEARER_TOKEN_EXPIRATION_MINUTES=10080`) | scurtat la 8–24 h sau expirare la inactivitate pe baza `last_used_at` |
| 3 | Link de resetare valabil 24 h | `config/security.php` (`PASSWORD_SETUP_TOKEN_EXPIRATION_MINUTES=1440`) | 60 min pentru reset; valoare separată pentru contul nou |
| 4 | Parole minim 8 caractere și pentru admini, fără `uncompromised()` | `config/security.php`, `PasswordPolicy` | admin: minim 12 + `->uncompromised()` |
| 5 | Antivirus fail-open | `app/Users/Services/AntivirusScanner.php:15` | în producție refuzi upload-ul sau ridici o alertă dacă binarul lipsește |
| 6 | Callback plăți fără timestamp sau nonce, deci poate fi retrimis | `PaymentController.php:36-53` | `X-Payment-Timestamp` inclus în HMAC, fereastră de 5 min (acum atenuat de tranzițiile idempotente) |
| 7 | Export GDPR fără throttle | `routes/user.php` (`POST /me/privacy/exports`, `/users/{user}/privacy/exports`) | `throttle:expensive` |
| 8 | Valori implicite dev riscante | `.env.example` (`APP_DEBUG=true`, `SESSION_ENCRYPT=false`, `LOG_LEVEL=debug`), `docker-compose.yml` (parolele `root`/`secret`, portul 3307 expus) | acceptabil pentru dev; verifici că producția are `APP_DEBUG=false` și `LOG_LEVEL=warning` |

---

## Dependențe din alte roluri

- **Server / hosting (Hostico, cPanel):** document root-ul trebuie să fie `public/`, nu rădăcina proiectului, altfel `.env`, `storage/` și `vendor/` devin accesibile. `.env`-ul din producție nu l-am putut verifica (`APP_DEBUG`, `APP_KEY`, `PAYMENT_CALLBACK_SECRET`, `TRUSTED_PROXIES`).
- **Client / beneficiar:** cine primește `users.manage` sau `groups.manage` în fiecare organizație. Asta decide cât de gravă e problema P1 cu escaladarea. Tot clientul aprobă politica de parole și durata sesiunilor.

## Verificat fără probleme

- Tokenuri: hash SHA-256, expirare, revocare la logout, la schimbarea parolei și la dezactivare (`User.php:63`).
- `/me/password` cere `current_password`.
- Izolarea pe organizații la plăți (`receipt`, `attachModel`, `index`), rapoarte și exporturi (`tenantExport`), GDPR (`subject`, `exportStatus`, `download`, `process`), documente (inclusiv părinte/copil), câmpuri custom și push devices.
- Callback plăți: HMAC cu `hash_equals`, secret gol respins, `lockForUpdate`, stările terminale nu se mai schimbă.
- Upload: `mimes`, `max:10240`, disk privat, URL semnat 10 min, audit la download.
- Mass assignment: `#[Fillable]` explicit; `organization_id` setat pe server.
- Raw SQL: doar expresii interne sau binding-uri; n-am găsit SQL injection.
- Șabloane e-mail: substituție cu `strtr` (fără Blade sau SSTI), HTML escapat cu `e()`.
- Dompdf: `isRemoteEnabled=false` în toate cele 4 servicii PDF.
- CORS: origini exacte. Headere de securitate (`nosniff`, `X-Frame-Options`, `Referrer-Policy`, HSTS).
- SMTP: parola stocată cu cast `encrypted` și ascunsă (`has_password`).
- Login și reset: mesaje generice, fără enumerare prin conținutul răspunsului.

## Neverificat în detaliu

- Campanii și segmente (logica de audiență și preview), check-in, articole (feed/segmentare), `EnforceInstructorScope`.
- Joburile din cozi și comenzile de consolă.
- Istoricul git pentru secrete (de rulat `gitleaks detect`).
- Dependențele (de rulat `composer audit`).
- Configurația reală de producție (`.env`, server web).

## Ordine propusă de remediere

1. P1: escaladarea de privilegii (`UpdateUserRequest`, `StoreUserRequest`, `Store/UpdateGroupRequest`) + teste.
2. P1: interogarea SQL pe producție pentru rândurile NULL + protecția read-only pentru resursele globale + teste.
3. P2: limitarea `per_page` (helper comun).
4. P2: limiterul de login pe cont.
5. P2: reautentificare la schimbarea e-mailului.
6. P2: `PublicOrganizationResource`.
7. P2: validarea host-ului SMTP.
8. P3: de prioritizat cu clientul.
