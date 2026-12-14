# Pediatric Handover System - API Backend

A secure, clinical pediatric handover backend system for a closed hospital department, designed as a stateless RESTful JSON API serving native mobile applications (iOS and Android).

## Tech Stack
- **Language**: PHP 8.4+ (`>=8.4.1` required by Symfony 8.2 dependencies; Strict Types, PSR-12)
- **Framework**: Laravel 13
- **Database**: MySQL 8.x
- **Authentication**: Laravel Sanctum (Stateless Bearer Personal Access Tokens)
- **API Documentation**: Scramble OpenAPI 3.1 & Interactive Swagger UI (available at `/docs/api`)

---

## Setup & Installation

### Prerequisites
- PHP 8.4.1 or higher with extensions: `pdo_mysql`, `mbstring`, `openssl`, `bcmath`, `curl`, `json`
- Composer 2.x
- MySQL 8.x

### 1. Clone & Install Dependencies
```bash
composer install
```

### 2. Environment Configuration
Copy `.env.example` to `.env`:
```bash
cp .env.example .env
```

Generate the application key:
```bash
php artisan key:generate
```

Configure your MySQL database settings in `.env`:
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=pedi_handover
DB_USERNAME=your_db_username
DB_PASSWORD=your_db_password
DB_TIMEZONE="+00:00"
```

Configure API, authentication, email, and documentation settings in `.env`:
```env
# Session driver is set to array for stateless API operation
SESSION_DRIVER=array

# Comma-separated Google Client IDs for Web / Android / iOS
GOOGLE_CLIENT_IDS=your_client_id_web,your_client_id_android,your_client_id_ios

# Optional independent regex patterns for external hospital IDs (defaults to /^[A-Za-z0-9\-_]+$/)
# HOSPITAL_DOCTOR_ID_PATTERN="/^[A-Za-z0-9\-_]+$/"
# HOSPITAL_PATIENT_ID_PATTERN="/^[A-Za-z0-9\-_]+$/"

# API Documentation toggles (default: false; keep false in production/staging)
API_DOCS_ENABLED=false
# Keep false to avoid storing Bearer tokens in browser localStorage; opt-in for local convenience only
API_DOCS_PERSIST_AUTH=false

# Sanctum token expiration in minutes (default: 1440 = 24 hours)
SANCTUM_EXPIRATION=1440

# Comma-separated allowed CORS origins (leave empty for native mobile-only API)
CORS_ALLOWED_ORIGINS=

# Email configuration (development uses log; for SMTP use smtp on port 587 or smtps on port 465)
MAIL_MAILER=log
MAIL_SCHEME=smtp
MAIL_HOST=127.0.0.1
MAIL_PORT=587
MAIL_USERNAME=null
MAIL_PASSWORD=null
MAIL_FROM_ADDRESS="no-reply@hospital.local"
MAIL_FROM_NAME="${APP_NAME}"
```

### 3. Database Migration & Seeding
Create the database in MySQL:
```sql
CREATE DATABASE pedi_handover CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Run database migrations:
```bash
php artisan migrate
```

Seed initial reference data:
```bash
php artisan db:seed
```

### 4. CLI Commands
Create or promote a hospital administrator account:
```bash
php artisan admin:create
```

Import hospital patient data from CSV:
```bash
php artisan patients:import path/to/patients.csv
php artisan patients:import path/to/patients.csv --dry-run
```

### 5. Running Tests & Quality Checks
Run the test suite:
```bash
php artisan test
```

Format code with Laravel Pint:
```bash
vendor/bin/pint
```

### 6. Serving the Application
Start the PHP development server:
```bash
php artisan serve
```

Access the interactive Swagger UI (when `APP_ENV=local` or enabled for admins):
- **Swagger UI**: `http://127.0.0.1:8000/docs/api`
- **OpenAPI 3.1 JSON Spec**: `http://127.0.0.1:8000/docs/api.json`

---

## API Overview & Access Requirements

All application routes are prefixed with `/api/v1` and return a standardized JSON envelope (`{ success, message, data, meta? }` or `{ success: false, message, error: { code, details? } }`).

| Group | Endpoints | Access Requirement |
| :--- | :--- | :--- |
| **Public Auth** | `POST /auth/register`, `POST /auth/login`, `POST /auth/google`, `POST /auth/forgot-password`, `POST /auth/reset-password` | Public (rate-limited) |
| **Session** | `GET /auth/me`, `POST /auth/logout`, `POST /auth/logout-all` | Authenticated, active & approved doctor (`auth:sanctum`, `doctor.active`) |
| **Profile** | `PATCH /profile`, `POST /profile/link-google`, `PUT /profile/password` | Authenticated, active & approved doctor |
| **Patients (Read)** | `GET /patients`, `GET /patients/{patient_id}` | Authenticated, active & approved doctor |
| **Clinical Updates** | `POST /patients/{patient_id}/updates`, `GET /patients/{patient_id}/updates`, `GET /updates/{update_id}` | Authenticated, active & approved doctor (`corrects_update_id` requires original author or admin) |
| **Admin: Patients** | `POST /admin/patients`, `PUT /admin/patients/{patient_id}`, `DELETE /admin/patients/{patient_id}` | Authenticated admin (`admin` middleware + `admin` token ability) |
| **Admin: Doctors** | `GET /admin/doctors`, `GET /admin/doctors/{doctor_id}`, `POST /admin/doctors/{doctor_id}/approve`, `DELETE /admin/doctors/{doctor_id}`, `POST /admin/doctors/{doctor_id}/restore` | Authenticated admin (`admin` middleware + `admin` token ability) |

---

## Key Account & Security Workflows

### Doctor Registration & Admin Approval
1. A new doctor submits `POST /api/v1/auth/register` (email/password) or `POST /api/v1/auth/google` (verified Google ID token + `doctor_id`).
2. The account is created in a **pending** state (`approved_at = null`) and the API responds with `202 Accepted` and **no Bearer token**.
3. Login attempts while pending are rejected with `403` (`account_pending_approval`).
4. An administrator reviews pending accounts (`GET /api/v1/admin/doctors?status=pending`) and approves them via `POST /api/v1/admin/doctors/{doctor_id}/approve`.
5. Once approved, the doctor can sign in via `POST /api/v1/auth/login` or `POST /api/v1/auth/google` to obtain a Sanctum Bearer token.

### Change Password
1. An authenticated doctor calls `PUT /api/v1/profile/password` with `current_password`, `password`, and `password_confirmation`.
2. The password must meet the same strength rules as registration (minimum 10 characters, mixed case, and numbers, up to 72 bytes) and cannot reuse the current password.
3. On success, the current Bearer token stays active, all other device tokens are revoked, and an entry is written to the `audit` log channel.
4. Google-only accounts (without a password) receive `403` (`password_change_not_allowed`).

### Forgot & Reset Password (Mobile 6-Digit Code)
1. The client submits `POST /api/v1/auth/forgot-password` with `{ "email": "..." }`. The endpoint always returns the same `200 OK` response regardless of account status.
2. For eligible password-based, non-deactivated accounts, a 6-digit code is stored hashed (15-minute expiry, replacing any previous code) and emailed **after** the HTTP response is sent. Nothing is sent for unknown, Google-only, or deactivated accounts.
3. The client submits `POST /api/v1/auth/reset-password` with `email`, `code`, `password`, and `password_confirmation`.
4. Codes are single-use and invalidated after 5 failed attempts. On success, all Sanctum tokens are revoked and existing admin approval status is preserved (pending accounts remain pending).

### Explicit Google Account Linking
1. `POST /api/v1/auth/google` never silently links a Google identity to an existing password account; unlinked email collisions return `409` (`account_exists_link_required`).
2. To link Google, the doctor logs in with their password and calls `POST /api/v1/profile/link-google` with `current_password` and a verified Google `id_token` whose email matches their account email.
3. On success, `google_id` is attached, all other tokens are revoked, and email changes via `PATCH /api/v1/profile` are locked (`403 email_change_not_allowed`) while linked.

---

## Production Configuration Guidance

* **Environment & Debug Mode:** Production must run with `APP_ENV=production`, `APP_DEBUG=false`, HTTPS termination, and a strong `ADMIN_PASSWORD` (at least 12 characters, non-default).
* **API Documentation Access:** Set `APP_ENV=production`, `API_DOCS_ENABLED=false`, and `API_DOCS_PERSIST_AUTH=false`. Scramble's `RestrictedDocsAccess` middleware always allows `/docs/api` when `APP_ENV=local`, so `APP_ENV=production` is required to enforce the admin-only gate. Leaving `API_DOCS_PERSIST_AUTH=false` prevents Swagger UI from storing Sanctum Bearer tokens in browser `localStorage`.
* **SMTP Email (Password Reset):** Development uses `MAIL_MAILER=log` (codes are written to `storage/logs/laravel.log`). For real SMTP delivery in production, configure `MAIL_MAILER=smtp`, `MAIL_SCHEME=smtp` for port `587` (STARTTLS) or `MAIL_SCHEME=smtps` for port `465` (implicit TLS), plus `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, and `MAIL_FROM_NAME`. Password reset emails are dispatched after the HTTP response (`dispatchAfterResponse`), so no queue worker is required.
* **CORS:** Keep `CORS_ALLOWED_ORIGINS` empty for native iOS/Android mobile clients; if a web admin client is added later, specify an explicit comma-separated allowlist of HTTPS origins.
* **Scheduled Cleanup:** Configure system cron to run Laravel's scheduler every minute so daily token and reset-code cleanup executes automatically:
  ```cron
  * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
  ```
  Scheduled jobs in `routes/console.php` run daily: `sanctum:prune-expired --hours=24` and deletion of expired rows in `doctor_password_reset_tokens`.

---

## Clinical Updates are Immutable

Clinical updates within the Pediatric Handover System represent permanent, authoritative medical records and are strictly append-only. No doctor or administrator may alter or delete existing updates. Mistakes or revisions must be recorded by creating a new correction update referencing the original (`corrects_update_id`).

Immutability is enforced across multiple layers of defense:
1. **Model Guard**: The Eloquent `ClinicalUpdate` model registers `updating` and `deleting` event listeners that unconditionally throw a `LogicException`.
2. **Route Guard**: The routing layer registers only `POST` (create), `GET` (index), and `GET` (show) endpoints. Automated route guards verify that no route exists allowing `PUT`, `PATCH`, or `DELETE` on clinical updates.
3. **Database-Level Triggers**: Database migrations create `BEFORE UPDATE` and `BEFORE DELETE` triggers in MySQL/MariaDB raising `SQLSTATE '45000'` with the message `'Clinical updates are immutable'`.
4. **Least-Privilege Database Recommendation**: For production deployments, configure the application's MySQL database user with `SELECT`, `INSERT`, and limited schema privileges, explicitly withholding `UPDATE` and `DELETE` grants on the `clinical_updates` table.
