# Deployment Guide — Hostinger Shared Hosting (Apache / LiteSpeed)

This guide covers deploying the **Pediatric Handover System** on Hostinger shared hosting.

- **Primary path (Single Domain):** Frontend + API served from ONE HTTPS domain (`https://brave-azure-porcupine-93.hostingersite.com`), using `public_html/` for the React build + `api.php` + `.htaccess`, and a non-public sibling folder `laravel/` for the Laravel application.
- **Alternative option (Two Subdomains):** See the [Two-Subdomain Option](#two-subdomain-option-appdomain--apidomain) section at the bottom if you later move to separate `app.<domain>` and `api.<domain>` subdomains.

> **WARNING — Temporary Hostinger Domain:** `https://brave-azure-porcupine-93.hostingersite.com` is a temporary testing domain. **Use ONLY fake/synthetic test data.** Never enter real patient names, dates of birth, medical record numbers, or real clinical notes on a temporary domain.

---

## Primary Path: Single-Domain Deployment (`public_html/` + sibling `laravel/`)

### Directory layout on Hostinger
```text
/home/<HOSTINGER_USER>/domains/brave-azure-porcupine-93.hostingersite.com/
├── laravel/                  # NOT web-accessible (from deploy/laravel.zip)
│   ├── .env                  # Created from .env.production.example (chmod 600)
│   ├── app/
│   ├── artisan
│   ├── bootstrap/
│   ├── config/
│   ├── database/
│   ├── routes/
│   ├── storage/
│   └── vendor/
└── public_html/              # Web root (from deploy/public_html.zip)
    ├── .htaccess             # Routes /api/* and /docs/* -> api.php; everything else -> index.html
    ├── api.php               # Laravel entry point pointing to ../laravel/
    ├── index.html
    └── assets/
```

### Build both deployment archives locally (one command)

From the repository root:

```sh
composer package:single
# or on Unix / Git Bash:
bash scripts/package-single.sh
```

This deletes any old `deploy/` and `frontend/deploy/` directories, builds the frontend in same-origin mode (`VITE_SAME_ORIGIN=true`, `VITE_API_BASE_URL=/api/v1`), and generates:
- `deploy/laravel.zip` (clean Laravel app + `--no-dev --optimize-autoloader` `vendor/`, without `public/` or root `.htaccess`)
- `deploy/public_html.zip` (React `dist/*`, `.htaccess`, and `api.php`)
- `deploy/laravel.env.checklist.txt` (server `.env` guide — kept outside both zips)

---

### Step-by-Step Hostinger Checklist (Single Domain)

#### Step 1 — Verify HTTPS Is Active
1. In Hostinger **hPanel → Security → SSL**, confirm SSL is active for `brave-azure-porcupine-93.hostingersite.com` and **Force HTTPS** is enabled.

#### Step 2 — Select PHP 8.4+ and Confirm Extensions
1. In **hPanel → Advanced → PHP Configuration**, select **PHP 8.4** (or newer 8.x).
2. In the **PHP Extensions** tab, confirm all of these are enabled:
   - `pdo_mysql`
   - `mbstring`
   - `openssl`
   - `bcmath`
   - `curl`
   - `json` (built-in on PHP 8.4)

#### Step 3 — Create the MySQL Database and User
1. In **hPanel → Databases → Management**, create a MySQL database and user with a strong password.
2. Record `DB_HOST` (typically `127.0.0.1`), `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`.

#### Step 4 — Upload and Extract `laravel.zip` into sibling `laravel/`
1. In **hPanel → Files → File Manager**, navigate to the domain folder (`/home/<HOSTINGER_USER>/domains/brave-azure-porcupine-93.hostingersite.com/`), **one level above `public_html/`**.
2. Create a new folder named `laravel` (as a sibling of `public_html/`, NOT inside `public_html/`).
3. Upload `deploy/laravel.zip` into `laravel/`, extract it there (so `artisan`, `app/`, `vendor/`, `bootstrap/`, `storage/`, and `.env.production.example` sit directly inside `laravel/`), and delete `laravel.zip` from the folder.

#### Step 5 — Upload and Extract `public_html.zip` into `public_html/`
1. Open `public_html/` in File Manager and remove any default Hostinger placeholder file (`default.php`, `index.html`, etc.).
2. Upload `deploy/public_html.zip` into `public_html/`, extract it directly into `public_html/`, and delete `public_html.zip`.
3. Enable **"Show hidden files"** in File Manager and confirm `index.html`, `.htaccess`, `api.php`, and `assets/` sit directly inside `public_html/`.

#### Step 6 — Create `laravel/.env`
Using `deploy/laravel.env.checklist.txt` as your reference, create `laravel/.env` from `laravel/.env.production.example` (either via File Manager or SSH):

```sh
cd /home/<HOSTINGER_USER>/domains/brave-azure-porcupine-93.hostingersite.com/laravel
cp .env.production.example .env
chmod 600 .env
nano .env
```

Confirm these values are set:
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://brave-azure-porcupine-93.hostingersite.com`
- `CORS_ALLOWED_ORIGINS=https://brave-azure-porcupine-93.hostingersite.com`
- `API_DOCS_ENABLED=false`, `API_DOCS_PERSIST_AUTH=false`
- `SESSION_DRIVER=array`, `CACHE_STORE=database`, `QUEUE_CONNECTION=sync`
- `HOSPITAL_TIMEZONE="Africa/Cairo"`, `SANCTUM_EXPIRATION=1440`
- Your real Hostinger `DB_*` and `MAIL_*` SMTP credentials

#### Step 7 — Run Laravel Initialization Commands (SSH or hPanel Terminal)
Inside `laravel/`, verify PHP 8.4 CLI (`php -v`) and run:

```sh
php artisan key:generate --force
php artisan migrate --force
php artisan admin:create
php artisan config:cache
php artisan route:cache
```

> **Fallback if SSH / hPanel Terminal is unavailable on your plan:**
> 1. **Generate `APP_KEY` locally** (`php artisan key:generate --show`) and paste the `base64:...` value into `laravel/.env` via File Manager.
> 2. **Run one-shot Artisan commands via hPanel → Advanced → Cron Jobs** (set to run 1–2 minutes in the future, then **delete the cron immediately after it runs**, checking output or `laravel/storage/logs/`):
>    - `/usr/bin/php /home/<USER>/domains/brave-azure-porcupine-93.hostingersite.com/laravel/artisan migrate --force`
>    - Set `ADMIN_DOCTOR_ID`, `ADMIN_NAME`, `ADMIN_EMAIL`, and a strong 12+ character `ADMIN_PASSWORD` in `laravel/.env`, then run one-shot: `.../artisan db:seed --class=AdminSeeder --force` (and clear `ADMIN_PASSWORD` from `.env` afterward).
>    - `.../artisan config:cache` and `.../artisan route:cache`.
> 3. Never upload a web-accessible PHP shell or route to run Artisan commands over HTTP.

#### Step 8 — Set Folder Permissions
```sh
chmod -R 775 storage bootstrap/cache
```
(Or via File Manager: set `laravel/storage` and `laravel/bootstrap/cache` recursively to `775`, and `laravel/.env` to `600`.)

#### Step 9 — Add the Every-Minute Scheduler Cron Job
Verify the exact PHP 8.4 CLI binary path (`which php && php -v` — typically `/usr/bin/php` or `/opt/alt/php84/usr/bin/php`), then in **hPanel → Advanced → Cron Jobs** add a **Custom** job running every minute (`* * * * *`):

```sh
/usr/bin/php /home/<HOSTINGER_USER>/domains/brave-azure-porcupine-93.hostingersite.com/laravel/artisan schedule:run >> /dev/null 2>&1
```

This runs daily cleanup of expired Sanctum tokens and expired password-reset codes.

#### Step 10 — Configure SMTP and Test Password Reset
1. Verify `MAIL_MAILER=smtp` (not `log`), `MAIL_SCHEME` (`smtps` for 465 or `smtp` for 587), `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, and `MAIL_FROM_ADDRESS` in `laravel/.env`.
2. Re-run `php artisan config:cache` after any `.env` change.
3. Open `https://brave-azure-porcupine-93.hostingersite.com/forgot-password`, request a reset code for a test password account, confirm the 6-digit email arrives, and complete `/reset-password`.

#### Step 11 — Run Automated & Manual Smoke Tests

##### How to run the smoke test script
From your local machine (repo root):

**Windows PowerShell:**
```powershell
# Basic checks (SPA, API 401 envelope, blocked paths, security & Cache-Control headers)
.\scripts\smoke-test.ps1 https://brave-azure-porcupine-93.hostingersite.com

# Full checks including live login + Bearer Authorization header test
.\scripts\smoke-test.ps1 https://brave-azure-porcupine-93.hostingersite.com -Email "your-admin@example.com" -Password "YourStrongPassword"
```

**Linux / macOS / Git Bash:**
```sh
bash scripts/smoke-test.sh https://brave-azure-porcupine-93.hostingersite.com

# Full checks including live login + Bearer Authorization header test
bash scripts/smoke-test.sh https://brave-azure-porcupine-93.hostingersite.com --email "your-admin@example.com" --password 'YourStrongPassword'
```

*(Passwords and tokens are never printed by either script; the temporary smoke-test token is immediately revoked via `/api/v1/auth/logout`.)*

##### Manual browser smoke checks (fake data only!)
- [ ] Sign in at `https://brave-azure-porcupine-93.hostingersite.com` → lands on `/activity`; token is in `sessionStorage` only.
- [ ] Hard refresh (`Ctrl+Shift+R`) on `/patients` → loads SPA cleanly (no 404).
- [ ] Create a fake patient, post a clinical update, post a correction, expand `Corrected (1)`, and verify `Africa/Cairo` timestamps.
- [ ] Register a fake doctor → lands on Pending Approval → approve them in Admin → Doctors.

---

### Rollback Notes

Before every update:
1. Back up the MySQL database in **hPanel → Databases → Backups** before running `php artisan migrate --force`.
2. Keep the previous `laravel.zip` and `public_html.zip` outside `public_html/` (e.g. `~/backups/`).
3. **Frontend rollback:** replace `public_html/` with the previous `public_html.zip` (`index.html` is served with `no-cache`, so browsers load the previous release immediately).
4. **Backend rollback:** extract the previous `laravel.zip` into `laravel/` (keeping your `laravel/.env` and `laravel/storage/`), restore the MySQL backup if schema changes need reverting, and run:
   ```sh
   php artisan config:clear
   php artisan route:clear
   php artisan config:cache
   php artisan route:cache
   ```
5. **Observation-only migration rollback boundary (`2026_12_15_000002`):** Once any observation-only clinical update (`content IS NULL`) exists in `clinical_updates`, migration `2026_12_15_000002_add_urgency_and_nullable_content_to_clinical_updates_table` **cannot be reversed safely through `php artisan migrate:rollback`**. Its `down()` method intentionally aborts with an error before dropping any index or column so urgency data is never lost and `NULL` clinical records are never coerced to empty strings or deleted. Use a forward fix instead (or restore a pre-migration database backup only during an immediate pre-traffic abort).
6. **External / mobile client compatibility:** If any external mobile client has not yet been updated to accept `ClinicalUpdate.content: string | null` and render `observations[]`, upgrade that client to send `X-Client-Capabilities: observation-only-updates` and handle nullable content, then enable `HOSPITAL_REQUIRE_OBSERVATION_CAPABILITY=true` in `.env` so older builds receive a safe `426 client_upgrade_required` response on observation-only records rather than crashing or hiding vitals.

---

## Two-Subdomain Option (`app.<domain>` + `api.<domain>`)

If you later deploy on two separate subdomains (`APP_ORIGIN` + `API_ORIGIN`):
1. **Backend (`deploy/api.zip`)**: Run `composer package:deploy` (or `bash scripts/package-deploy.sh`), upload to `api.<domain>` (preferred DocumentRoot: `public/`, or use the included root `.htaccess` fallback), and set `CORS_ALLOWED_ORIGINS=https://APP_ORIGIN` in `.env`.
2. **Frontend (`frontend/deploy/app.zip`)**: Set `VITE_SAME_ORIGIN=false` and `VITE_API_BASE_URL=https://API_ORIGIN/api/v1` in `frontend/.env.production`, update `connect-src 'self' https://API_ORIGIN` in `frontend/public/.htaccess`, and run `cd frontend && npm run build:deploy`.
