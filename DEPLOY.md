# Deployment Guide — Hostinger Shared Hosting (Apache / LiteSpeed)

This guide deploys the **Pediatric Handover System** across two HTTPS subdomains on Hostinger shared hosting:

- **Frontend (React SPA):** `https://APP_ORIGIN` (e.g. `app.<domain>`)
- **Backend (Laravel 13 API):** `https://API_ORIGIN` (e.g. `api.<domain>`)

> **WARNING — Temporary / Preview Domains:** If you deploy first on a temporary or Hostinger preview domain, **use ONLY fake data**. Never enter real patient names, dates of birth, medical record numbers, or clinical notes until you are on the final hospital-approved HTTPS domain with backups and access controls verified.

---

## Before You Upload: Build Both Deployment Archives Locally

Never commit real domains, `.env` files, or `.zip` archives to git (`deploy/` and `frontend/deploy/` are gitignored).

### 1. Build the Backend Archive (`deploy/api.zip`)

From the repository root:

```sh
composer package:deploy
```

(On Linux/macOS/Git Bash you can also run `bash scripts/package-deploy.sh`.)

This stages a clean copy of the backend, runs `composer install --no-dev --optimize-autoloader` inside staging (leaving your local dev `vendor/` untouched), excludes `.env`, `.git`, `.claude`, `tests/`, `frontend/`, logs, caches, and agent/IDE files, preserves empty `storage/` and `bootstrap/cache` directories with `.gitkeep`, and writes `deploy/api.zip`.

### 2. Build the Frontend Archive (`frontend/deploy/app.zip`)

1. Copy `frontend/.env.production.example` to `frontend/.env.production` and replace `API_ORIGIN` with your real API subdomain:
   ```env
   VITE_API_BASE_URL=https://API_ORIGIN/api/v1
   VITE_HOSPITAL_TIMEZONE=Africa/Cairo
   VITE_GOOGLE_CLIENT_ID=
   ```
   *(The production build intentionally fails if `VITE_API_BASE_URL` is empty or a relative path such as `/api/v1`.)*
2. Replace `https://API_ORIGIN` inside `frontend/public/.htaccess` (in the `Content-Security-Policy` `connect-src` directive) with your real API origin. If you later enable `VITE_GOOGLE_CLIENT_ID`, also switch to the commented Google Identity Services CSP line in that file.
3. Build and package:
   ```sh
   cd frontend
   npm run build:deploy
   ```
   This produces `frontend/deploy/app.zip` containing `index.html`, `.htaccess`, and the code-split `/assets/*` bundle.

---

## Step-by-Step Hostinger Checklist

### Step 1 — Create Subdomains and Enable HTTPS
1. In Hostinger **hPanel → Websites → Domains → Subdomains**, create two subdomains:
   - `APP_ORIGIN` (e.g. `app.<domain>`)
   - `API_ORIGIN` (e.g. `api.<domain>`)
2. **Preferred API web root:** When creating `API_ORIGIN` (or under **Advanced → Document Root**), point its custom folder directly to `.../api/public` so only Laravel's `public/` directory is web-accessible.
   - *Fallback if hPanel does not allow pointing to `public/`:* leave the subdomain pointed at the Laravel root folder. The root-level `.htaccess` included in `api.zip` blocks direct access to `.env`, `storage/`, `vendor/`, `bootstrap/`, `database/`, `.git`, `.claude`, `composer.*`, and `artisan`, and routes requests into `public/`.
3. Under **Security → SSL**, install/verify SSL certificates for **both** `APP_ORIGIN` and `API_ORIGIN`, and enable **Force HTTPS**.

### Step 2 — Select PHP 8.4+ and Confirm Required Extensions
1. In **hPanel → Advanced → PHP Configuration**, select **PHP 8.4** (or newer 8.x supported by Composer).
2. Open the **PHP Extensions** tab and confirm all of the following are enabled:
   - `pdo_mysql`
   - `mbstring`
   - `openssl`
   - `bcmath`
   - `curl`
   - `json` (built-in on PHP 8.4)

### Step 3 — Create the MySQL Database and User
1. In **hPanel → Databases → Management**, create a new MySQL database and database user with a strong randomly generated password.
2. Record:
   - `DB_HOST` (usually `127.0.0.1` or `localhost` on Hostinger)
   - `DB_DATABASE`
   - `DB_USERNAME`
   - `DB_PASSWORD`

### Step 4 — Upload and Unzip `api.zip`
1. Upload `deploy/api.zip` to the `API_ORIGIN` directory (via hPanel File Manager or SFTP/SSH).
2. Extract `api.zip` into the `API_ORIGIN` root folder (so `artisan`, `app/`, `public/`, `vendor/`, `.htaccess`, and `.env.production.example` sit at the API root).
3. Delete `api.zip` from the web directory after extraction (keep a copy outside the web root for rollback).

### Step 5 — Configure `.env` and Initialize Laravel over SSH
Connect via Hostinger SSH (**hPanel → Advanced → SSH Access**) and `cd` into the `API_ORIGIN` root directory:

```sh
cp .env.production.example .env
chmod 600 .env
nano .env
```

Fill in every placeholder in `.env`:
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://API_ORIGIN`
- `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- `CORS_ALLOWED_ORIGINS=https://APP_ORIGIN` (exact HTTPS origin, no trailing slash, never `*`)
- `API_DOCS_ENABLED=false`, `API_DOCS_PERSIST_AUTH=false`
- `SESSION_DRIVER=array`, `QUEUE_CONNECTION=sync`, `CACHE_STORE=database`
- `MAIL_MAILER=smtp` and your real SMTP credentials (see Step 8)
- `HOSPITAL_TIMEZONE="Africa/Cairo"`, `SANCTUM_EXPIRATION=1440`

Then run (using your Hostinger PHP 8.4 binary — verify with `php -v`):

```sh
php artisan key:generate --force
php artisan migrate --force
php artisan admin:create
php artisan config:cache
php artisan route:cache
```

> **Note:** Never run `php artisan db:seed` in production to create sample accounts. First-admin creation in production must always use `php artisan admin:create`.

### Step 6 — Set Folder Permissions
Ensure the web server and PHP can write to `storage/` and `bootstrap/cache`:

```sh
chmod -R 775 storage bootstrap/cache
```

Confirm `.env` remains restricted (`600` or `640`) and never world-readable.

### Step 7 — Add the Laravel Scheduler Cron Job
This prunes expired Sanctum tokens (`sanctum:prune-expired --hours=24`) and expired password-reset codes daily.

1. First check the exact PHP 8.4 CLI path over SSH:
   ```sh
   which php
   php -v
   ```
   (On Hostinger, PHP 8.4 CLI is commonly `/usr/bin/php` or `/opt/alt/php84/usr/bin/php`.)
2. In **hPanel → Advanced → Cron Jobs**, add a **Custom** cron job running **every minute** (`* * * * *`):
   ```sh
   /usr/bin/php /home/<HOSTINGER_USER>/domains/<DOMAIN>/api/artisan schedule:run >> /dev/null 2>&1
   ```
   Replace `/usr/bin/php` with your verified PHP 8.4 CLI binary path and update the absolute path to `artisan`.

### Step 8 — Configure SMTP and Test Password Reset Email
1. Confirm `MAIL_MAILER=smtp` (NOT `log`), `MAIL_SCHEME` (`smtps` for port `465` or `smtp` for port `587`), `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, and `MAIL_FROM_ADDRESS` are set in `.env`.
2. After any `.env` edit, refresh the config cache:
   ```sh
   php artisan config:cache
   ```
3. Verify outbound SMTP delivery by triggering **Forgot password** on the frontend with a real test mailbox and confirming the 6-digit reset code arrives within a minute and successfully resets the password.

### Step 9 — Upload and Unzip `app.zip`
1. Upload `frontend/deploy/app.zip` to the `APP_ORIGIN` document root.
2. Extract `app.zip` directly into the `APP_ORIGIN` root so `index.html`, `.htaccess`, and `assets/` sit at the top level.
3. Verify `.htaccess` is present (enable "Show hidden files" in hPanel File Manager) and confirm `https://API_ORIGIN` inside its CSP header matches your real API subdomain.
4. Delete `app.zip` from the web root after extraction.

### Step 10 — Post-Deploy Smoke Tests
Run every check below on the live HTTPS domains (using fake data only if this is a test/temporary domain):

- [ ] **Login**: Open `https://APP_ORIGIN`, sign in with your admin account created via `php artisan admin:create`, confirm you land on `/activity`, and verify Bearer token is stored only in `sessionStorage`.
- [ ] **Hard refresh SPA fallback**: Navigate to `https://APP_ORIGIN/patients` and perform a hard refresh (`Ctrl+Shift+R`). Confirm the page loads cleanly (no Apache 404).
- [ ] **Create patient & add clinical update**: Create a fake test patient in Admin → Manage Patients, open their timeline, and post a clinical update. Verify the timestamp matches `Africa/Cairo` time.
- [ ] **Correction**: Click **Correct this update**, post a correction, confirm `Corrects → [original]` and `Corrected (1)` expand properly, and confirm no edit/delete controls exist.
- [ ] **Doctor registration & admin approval**: Register a test doctor account (lands on Pending Approval), sign in as admin, confirm the amber pending badge appears, and approve the test doctor in Admin → Doctors.
- [ ] **Forgot-password email**: Trigger Forgot Password for a password account, verify the 6-digit email arrives via SMTP, and complete Reset Password.
- [ ] **Block `.env` exposure**: Request `https://API_ORIGIN/.env` in a browser or via `curl -I https://API_ORIGIN/.env` — must return **403** or **404** (never 200).
- [ ] **Block API docs**: Request `https://API_ORIGIN/docs/api` and `https://API_ORIGIN/docs/api.json` — must return **403**.
- [ ] **CORS check**: Open browser DevTools Network tab during login/timeline actions and confirm zero CORS errors and clean `OPTIONS` preflight `204` responses.

---

## Rollback Note

Before every subsequent release:
1. **Back up the MySQL database** via hPanel → Databases → Backups (or `mysqldump`) before running `php artisan migrate --force`.
2. **Keep the previous `api.zip` and `app.zip`** in a non-public backup directory (e.g. `~/backups/`).
3. **To roll back the frontend**: replace `APP_ORIGIN` files with the previous `app.zip` (users receive the prior `index.html` immediately because `index.html` is served with `no-cache`).
4. **To roll back the backend**:
   - Restore the previous `api.zip` over the API directory (preserving your `.env` and `storage/`).
   - If a migration ran and must be reverted, restore the pre-deploy MySQL backup (prefer restoring a backup over `migrate:rollback` on immutable clinical tables).
   - Clear and rebuild caches over SSH:
     ```sh
     php artisan config:clear
     php artisan route:clear
     php artisan config:cache
     php artisan route:cache
     ```
