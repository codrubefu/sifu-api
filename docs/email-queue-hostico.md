# Emailuri prin Database Queue + Cron pe Hostico (shared hosting)

Laravel 13 / PHP ≥ 8.3. Sistemul nu are nevoie de Redis, Supervisor sau procese permanente:
emailurile stau în tabela `jobs`, iar un cron pornește periodic un worker care golește coada
și se oprește singur. Peste tot se aplică o limită globală de **500 emailuri / oră**, contorizată
persistent în baza de date.

## 1. Arhitectură

```
Cod aplicație ──► Mail::queue(PasswordSetupMail) ──────────┐
              ──► NotificationRequested → SendNotificationDelivery (job)  ──┤  tabela jobs
                                                                          ▼
cron (la 1–5 min) → schedule:run → queue:work database --stop-when-empty --max-time=120 --timeout=90 --tries=3
                                                                          │
              job middleware DeferWhenEmailRateLimited ◄──────────────────┘
                                                                          │
              Mailer (orice mailer: smtp, organization_{id}, Mail::build)  │
                                                                          ▼
              RateLimitedTransport  ── rezervă slot (email_rate_limits) ──► SMTP
                                    └─ scrie email_logs (cine/ce/cui/status)
```

| Componentă | Fișier | Rol |
| --- | --- | --- |
| `RateLimitedMailManager` | `app/Notifications/Mail/RateLimitedMailManager.php` | Înlocuiește `mail.manager` (înregistrat în `AppServiceProvider::register`). Fiecare mailer construit (configurat, dinamic `organization_{id}`, on-demand `Mail::build`) trimite prin `RateLimitedTransport`. |
| `RateLimitedTransport` | `app/Notifications/Mail/RateLimitedTransport.php` | Singurul punct prin care un email părăsește aplicația. Rezervă slotul **înainte** de SMTP, apoi confirmă sau eliberează. Nu poate fi ocolit de trimiteri sincrone. |
| `EmailRateLimiter` | `app/Notifications/Services/EmailRateLimiter.php` | Contor pe fereastră orară fixă, rezervare atomică, eliberare, recuperare rezervări blocate. Citește limita doar din `config('mail.max_per_hour')`. |
| `DeferWhenEmailRateLimited` | `app/Notifications/Jobs/Middleware/DeferWhenEmailRateLimited.php` | Middleware pe joburile de email: la limită atinsă, reprogramează jobul pentru începutul ferestrei următoare fără să consume încercări. |
| `EmailContext` | `app/Notifications/Mail/EmailContext.php` | Metadate interne (`X-Sifu-*`: organizație, user, tip, cheie idempotență) citite și **eliminate** de transport înainte de SMTP. |
| `EmailLog` | `app/Notifications/Models/EmailLog.php` | Jurnal: ce email, de către ce organizație, cui, cu ce status. |
| `email:queue-status` | `app/Console/Commands/EmailQueueStatus.php` | Monitorizare. |

### Inventarul emailurilor existente

| Email | Cale | Mod | Motiv |
| --- | --- | --- | --- |
| Cont creat (`account.created`) | `UserController` → `Mail::queue(PasswordSetupMail)` | Asincron (coadă) | Nu necesită răspuns imediat; link-ul duce la formularul „am uitat parola”. |
| Resetare parolă (`password.reset`) | `PasswordResetController` → `Mail::queue(PasswordSetupMail)` | Asincron (coadă) | Răspunsul HTTP e identic oricum (anti-enumerare); emailul pleacă la următorul cron. |
| Notificări (servicii, evenimente, anunțuri, campanii, chitanță plată) | `NotificationRequested` → `SendNotificationDelivery` → `NotificationSender::mail` | Asincron (coadă) | Comunicări către mai mulți membri. |

Nu există trimiteri sincrone în codul actual. Dacă se adaugă una (`Mail::send`, `Mail::raw`),
ea trece tot prin `RateLimitedTransport`: când limita e atinsă aruncă
`App\Notifications\Mail\EmailRateLimitExceeded` (nimic nu ajunge la SMTP). Codul care trimite
sincron trebuie fie să trateze excepția, fie — recomandat — să folosească `Mail::queue`, ca
emailul să nu se piardă.

### Limita de 500/oră — cum funcționează

* **Fereastră fixă** = ora de ceas în timezone-ul aplicației (`UTC`): 10:00:00–10:59:59 etc.
  Atenție: la granița orei pot pleca 500 la 10:59 și încă 500 la 11:00 (proprietatea oricărei
  ferestre fixe).
* **Rezervare atomică**: `UPDATE email_rate_limits SET reserved = reserved + 1 WHERE window_start = ? AND reserved < limit`.
  Motorul (MySQL InnoDB: lock pe rând; SQLite: lock de scriere) execută actualizarea atomic,
  deci două procese concurente nu pot lua ultimul slot amândouă. Rândul ferestrei se creează
  cu `INSERT OR IGNORE`. Rezervarea + rândul din `email_logs` se fac într-o tranzacție scurtă,
  închisă **înainte** de conversația SMTP.
* **După SMTP**:
  * acceptat → `email_logs.status = sent`, slotul rămâne consumat;
  * respins explicit de server (cod 4xx/5xx — `UnexpectedResponseException`) sau conexiunea/
    autentificarea nu a reușit → `failed`, slotul se **eliberează** (sigur: serverul nu a acceptat);
  * conexiune întreruptă în mijlocul conversației → `uncertain`, slotul **rămâne** consumat.
    SMTP nu e „exactly once”: serverul poate fi acceptat mesajul înainte de întrerupere.
    Preferăm să nu depășim limita; jobul se reîncearcă (posibil duplicat, vezi mai jos).
* **Rezervări rămase blocate** (proces omorât între rezervare și rezultat): după 15 minute
  devin `uncertain` (task programat orar + la fiecare `email:queue-status`). Își păstrează
  slotul doar până la finalul ferestrei lor — nu blochează niciodată mai mult de o oră.
* **Limită atinsă în worker**: middleware-ul `DeferWhenEmailRateLimited` pune în coadă o copie
  nouă a jobului cu `available_at` = începutul orei următoare și șterge jobul curent, în
  aceeași tranzacție pe conexiunea cozii. Rezultat: jobul rămâne în `jobs`, `attempts = 0`,
  nu ajunge în `failed_jobs`, workerul nu face `sleep()` și se oprește (`--stop-when-empty`
  ignoră joburile cu `available_at` în viitor). La prima rulare cron după resetare, jobul pleacă.
  `SendNotificationDelivery` face și o verificare ieftină înainte de randare/PDF; încercarea
  `notification_attempts` nu se creează, iar livrarea rămâne `pending`.

### Duplicate și retry

* `--tries=3` pentru `PasswordSetupMail`; `SendNotificationDelivery` are propriile `tries = 4`
  și backoff `[60, 300, 900]` s. După epuizare → `failed_jobs`.
* Fiecare email are o **cheie de idempotență** (`password-setup:{uuid}` generat la creare și
  serializat cu jobul; `notification-delivery:{id}`). Dacă există deja în `email_logs` un rând
  `sent` cu aceeași cheie, transportul nu mai trimite și scrie un rând `duplicate`
  (ex.: SMTP a acceptat, dar workerul a murit înainte de a șterge jobul).
* `SendNotificationDelivery` sare peste livrările deja `sent`/`skipped`.
* Joburi întrerupte (worker omorât): rândul rămâne în `jobs` cu `reserved_at`; după
  `retry_after` (180 s) e preluat de următoarea rulare.

## 2. Configurație `.env`

```dotenv
QUEUE_CONNECTION=database
QUEUE_WORK_VIA_SCHEDULER=true      # Hostico: workerul pornește din scheduler
DB_QUEUE_RETRY_AFTER=180           # > --timeout=90 (obligatoriu)
CACHE_STORE=database               # lock-ul anti-suprapunere al scheduler-ului

MAIL_MAILER=smtp
MAIL_HOST=mail.domeniul-tau.ro     # din cPanel → Email Accounts → Connect Devices
MAIL_PORT=465
MAIL_SCHEME=smtps                  # 465 = SSL implicit; pentru 587 (STARTTLS) pune smtp
MAIL_ENCRYPTION=                   # alternativ: ssl (→ smtps) / tls (→ smtp + STARTTLS)
MAIL_USERNAME=noreply@domeniul-tau.ro
MAIL_PASSWORD=                     # NU se comite; se completează doar pe server
MAIL_FROM_ADDRESS="noreply@domeniul-tau.ro"
MAIL_FROM_NAME="${APP_NAME}"
MAIL_TIMEOUT=30                    # secunde; trebuie să fie < --timeout=90
MAIL_MAX_PER_HOUR=500              # limita globală (config/mail.php → max_per_hour)
```

Note:

* Laravel 13 deduce schema SMTP din `MAIL_SCHEME`; dacă lipsește, din port (465 → `smtps`).
  `MAIL_ENCRYPTION=ssl` e mapat în `config/mail.php` la `smtps`; `tls` înseamnă STARTTLS automat.
* Setările SMTP per organizație (`smtp_settings`) trec prin același transport și aceeași limită
  globală; în `email_logs.mailer` apar ca `organization_{id}`.
* `MAIL_MAX_PER_HOUR=0` blochează toate emailurile.
* După orice modificare în `.env` pe server: `php artisan config:clear` (sau `config:cache`).

## 3. Migrări

Tabelele `jobs`, `job_batches`, `failed_jobs` există deja
(`0001_01_01_000002_create_jobs_table.php`). Noi:
`2026_11_29_000003_create_email_rate_limits_and_logs_tables.php`:

* `email_rate_limits` — un rând per fereastră (`window_start` unic, `reserved`).
* `email_logs` — `organization_id`, `user_id`, `mailer`, `type` (ex. `account.created`,
  `password.reset`, `payment.confirmed`, `campaign`), `subject`, `recipients`,
  `idempotency_key`, `status` (`reserved|sent|failed|uncertain|duplicate`), `counted`,
  `window_start`, `message_id`, `error`, `sent_at`. Ștergerea organizației șterge și logurile
  ei (FK cascade); ștergerea GDPR a unui user păstrează rândul (contează în fereastră), dar
  golește `user_id`, `recipients`, `subject`.

```bash
php artisan migrate --force
```

## 4. Cron în cPanel (Hostico)

### Identificarea PHP CLI

Nu presupune `php` din PATH — în cron, PHP-ul implicit poate fi altă versiune decât cea a
site-ului. Ai nevoie de PHP ≥ 8.3 **CLI**:

* cPanel → **Select PHP Version** / **MultiPHP Manager**: vezi versiunea domeniului
  (ex. 8.3). Binarele CloudLinux sunt de obicei `/opt/alt/php83/usr/bin/php`; pe EasyApache
  `/opt/cpanel/ea-php83/root/usr/bin/php`.
* Din **Terminal** (cPanel → Advanced → Terminal) sau SSH:

  ```bash
  which php; php -v                         # PHP-ul implicit din shell
  ls /opt/alt/php8*/usr/bin/php 2>/dev/null # CloudLinux alt-php
  ls /opt/cpanel/ea-php8*/root/usr/bin/php 2>/dev/null
  /opt/alt/php83/usr/bin/php -v             # verifică: trebuie să scrie "(cli)"
  /opt/alt/php83/usr/bin/php -m | grep -iE 'pdo_mysql|mbstring|openssl|pcntl'
  ```

  Dacă `php -v` afișează `(cgi-fcgi)`, nu e binarul CLI — caută altul. `pcntl` lipsește
  adesea pe shared hosting; atunci `--timeout` nu poate opri forțat un job blocat, dar
  `MAIL_TIMEOUT=30` și `--max-time=120` limitează în continuare durata.
* Calea aplicației: de obicei `/home/<user_cpanel>/sifu-api` (folderul cu `artisan`).

### Script cron: `deploy/hostico-cron.sh` (cel mai simplu)

Scriptul găsește singur un PHP potrivit (≥ 8.3, CLI, cu `pdo_mysql`; încearcă `/usr/local/bin/php`,
`/opt/alt/php8x`, `/opt/cpanel/ea-php8x`, `php`; se poate forța cu `PHP_BIN=...`), rulează
`schedule:run` și scrie în `storage/logs/cron.log` (rotit peste 5 MB):

```cron
* * * * * /bin/bash /home/USER/sifu-api/deploy/hostico-cron.sh
```

Diagnostic manual (PHP-urile găsite, `.env`, config cache, `schedule:list`, `schedule:run`,
`email:queue-status`, ultimele linii din loguri): `bash deploy/hostico-cron.sh diag`.

### Comanda Cron (fără script)

cPanel → **Cron Jobs** → Add New Cron Job. Hostico poate impune minimum 5 minute; alege
„Every 5 minutes” (`*/5 * * * *`) sau „Every minute” dacă e permis:

```cron
*/5 * * * * cd /home/USER/sifu-api && /opt/alt/php83/usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Cu `QUEUE_WORK_VIA_SCHEDULER=true`, scheduler-ul rulează (`routes/console.php`):

```bash
php artisan queue:work database --stop-when-empty --max-time=120 --timeout=90 --tries=3
```

* se oprește când nu mai sunt joburi disponibile sau după 120 s;
* `withoutOverlapping(5)`: lock atomic în cache-ul `database`; o rulare cron nouă nu pornește
  alt worker cât timp primul rulează (lock-ul expiră după 5 min dacă procesul a fost omorât);
* ce nu s-a procesat rămâne în `jobs` și se reia la următoarea rulare.

Același cron rulează și celelalte taskuri programate (campanii, notificări zilnice la 08:00,
articole). Cu cron la 5 minute, taskurile „every minute” rulează la 5 minute, iar emailurile
pleacă cu o întârziere de cel mult ~5 minute.

### Alternativă: worker direct din cron (fără scheduler)

Dacă vrei un cron separat doar pentru coadă, lasă `QUEUE_WORK_VIA_SCHEDULER=false` (ca să nu
pornească doi workeri) și folosește `flock` ca protecție la suprapunere:

```cron
*/5 * * * * cd /home/USER/sifu-api && /usr/bin/flock -n storage/framework/queue-work.lock /opt/alt/php83/usr/bin/php artisan queue:work database --stop-when-empty --max-time=120 --timeout=90 --tries=3 >> /dev/null 2>&1
```

Ai nevoie în continuare de cronul `schedule:run` pentru celelalte taskuri.

### Pentru logul cronului (debug temporar)

Înlocuiește `>> /dev/null 2>&1` cu `>> /home/USER/sifu-api/storage/logs/cron.log 2>&1`.

## 5. Monitorizare

```bash
php artisan email:queue-status
```

Afișează: limita, fereastra curentă, sloturi folosite (sent / în curs / uncertain), sloturi
eliberate prin eșec, sloturi disponibile, momentul următoarei resetări, joburi restante
(gata / amânate, din care de email), joburi în curs / blocate, joburi eșuate (toate / email)
și statusul: `IDLE`, `WAITING` (așteaptă cronul), `PROCESSING`, `SCHEDULED`, `RECOVERING`,
`PAUSED` (limita atinsă).

Loguri (`storage/logs/laravel.log`): `email.sent`, `email.failed` (cu `slot_released`),
`email.rate_limit.reached`, `email.deferred`, `email.duplicate_skipped`,
`email.reservations_recovered`. Logurile nu conțin adresele destinatarilor (acestea sunt
doar în `email_logs`).

Interogări utile:

```sql
-- emailuri pe organizație, azi
SELECT organization_id, status, COUNT(*) FROM email_logs
WHERE created_at >= CURDATE() GROUP BY organization_id, status;

-- ce s-a trimis în ora curentă
SELECT * FROM email_rate_limits ORDER BY window_start DESC LIMIT 5;
```

## 6. Emailuri eșuate

```bash
php artisan queue:failed                 # lista din failed_jobs
php artisan queue:retry all              # le repune în coadă (sau: queue:retry <uuid>)
php artisan queue:forget <uuid>          # șterge unul
php artisan queue:flush                  # golește failed_jobs
```

Cauza SMTP exactă e în `email_logs.error` și în `failed_jobs.exception`. Joburile reîncercate
respectă limita: dacă nu e capacitate, sunt amânate, nu eșuează.

## 7. Verificarea limitei

```bash
php artisan email:queue-status           # "Slots used in window" și "Available slots"
php artisan tinker --execute="dump(app(App\Notifications\Services\EmailRateLimiter::class)->remaining());"
```

Teste automate: `php artisan test --filter='EmailRateLimit|EmailSmtpTransport'`.

## 8. Reluarea procesării

* Automat: joburile amânate au `available_at` = ora următoare; prima rulare cron după acel
  moment le trimite (până la 500).
* Manual (ex. după o pană SMTP): `php artisan queue:retry all`, apoi
  `php artisan queue:work database --stop-when-empty --max-time=120 --timeout=90 --tries=3`.
* După deploy de cod: `php artisan queue:restart` (workerul curent se oprește după jobul în
  curs; următorul cron pornește codul nou).

## 9. Debugging

| Simptom | Verificare |
| --- | --- |
| Nu pleacă nimic, `WAITING` | Cronul nu rulează: verifică calea PHP CLI, `cd` în folderul corect, logul cron; `QUEUE_WORK_VIA_SCHEDULER=true`; `php artisan schedule:list` trebuie să arate `queue.work-via-scheduler`. |
| `PAUSED` | Limita orară e atinsă; vezi „Next limit reset”. |
| `RECOVERING` / joburi blocate | Un worker a fost omorât (limită CPU/timp Hostico). Se reiau după `retry_after`. |
| Joburi în `failed_jobs` | `queue:failed`, apoi `email_logs.error` (ex. `535 Authentication failed`, `550 ...`). |
| Rânduri `uncertain` | Conexiune SMTP întreruptă sau proces omorât; destinatarul poate fi primit mesajul. |
| `Call to undefined function Illuminate\Queue\pcntl_alarm()` în `laravel.log`, joburi cu `attempts` > `--tries` rămase rezervate, apoi `MaxAttemptsExceededException` | Hostingul încarcă `pcntl`, dar are `pcntl_alarm` în `disable_functions`. Rezolvat în cod de `App\Notifications\Queue\SignalSafeWorker` (folosește semnale doar dacă funcțiile sunt apelabile); necesită deploy + `php artisan config:clear`. |
| Lock blocat după crash | Se eliberează singur în 5 min; forțat: `php artisan schedule:clear-cache`. |
| Configurația nu se schimbă | `php artisan config:clear`. |

Test SMTP rapid de pe server (trece prin limită și apare în `email_logs`):

```bash
php artisan tinker --execute="Mail::raw('Test', fn(\$m) => \$m->to('tu@exemplu.ro')->subject('Test SMTP'));"
```

## 10. Limitările shared hosting

* Fără procese permanente: latența emailurilor = intervalul cronului (≤ 5 min la Hostico).
* Hostico poate omorî procese care depășesc limite CPU/memorie/timp; de aceea `--max-time=120`.
* `pcntl` poate lipsi sau poate fi încărcat cu funcțiile dezactivate (`disable_functions`, cazul Hostico) → workerul (`SignalSafeWorker`) rulează fără semnale, iar `--timeout` nu poate întrerupe forțat un job; `MAIL_TIMEOUT` și `--max-time` limitează durata.
* Furnizorul poate avea propriile limite (pe oră/zi, pe cont de email); `MAIL_MAX_PER_HOUR`
  trebuie setat la cel mult limita reală a contului SMTP.
* Fereastra fixă poate permite până la 2×limită în 60 de minute care traversează ora fixă.
* SMTP nu garantează livrare exact o dată: după o întrerupere ambiguă poate exista un duplicat.
* O trimitere sincronă făcută în interiorul unei tranzacții DB care ulterior face rollback
  anulează și rezervarea (emailul plecat nu mai e numărat). Codul actual nu face asta;
  emailurile noi trebuie trimise prin coadă.
