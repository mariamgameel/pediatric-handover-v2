# Pediatric Handover System

A clinical pediatric handover system for a closed hospital department where doctors record **immutable, append-only clinical updates**.

This repository contains both halves of the application:
- **Backend (repo root)**: Laravel 13 REST API (`/api/v1`, Sanctum Bearer tokens, MySQL 8).
- **Web Frontend (`frontend/`)**: React 18 + Vite + TypeScript + Tailwind CSS SPA. See [`frontend/README.md`](frontend/README.md) for frontend architecture, scripts, and tests.
- **Production Deployment**: See [`DEPLOY.md`](DEPLOY.md) for the Hostinger shared-hosting checklist, packaging commands, and smoke tests.

---

## Tech Stack

- **Backend**: PHP 8.4+, Laravel 13, MySQL 8, Laravel Sanctum (stateless Bearer tokens), Scramble OpenAPI 3.1 (`/docs/api`)
- **Frontend**: React 18, Vite 6, TypeScript (strict), Tailwind CSS, React Router v7, TanStack Query v5, React Hook Form + Zod v4, Vitest + MSW

---

## Local Development Setup

### Prerequisites
- PHP 8.4.1+ with extensions: `pdo_mysql`, `mbstring`, `openssl`, `bcmath`, `curl`, `json`, `zip`
- Composer 2.x, MySQL 8.x, Node.js 20+ & npm

### 1. Backend
```sh
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed
php artisan admin:create
php artisan serve
```

In local development, interactive API documentation is available when `API_DOCS_ENABLED=true`:
- **Swagger UI**: `http://127.0.0.1:8000/docs/api`
- **OpenAPI 3.1 JSON**: `http://127.0.0.1:8000/docs/api.json`

### 2. Frontend
```sh
cd frontend
cp .env.example .env
npm install
npm run dev
```

Open `http://127.0.0.1:5173`. Vite proxies `/api` to `http://127.0.0.1:8000` in development, so `CORS_ALLOWED_ORIGINS` can stay empty locally. In production (`app.<domain>` → `api.<domain>`), set `CORS_ALLOWED_ORIGINS=https://APP_ORIGIN` in the backend `.env` (see [`DEPLOY.md`](DEPLOY.md)).

---

## CLI Commands & Quality Checks

```sh
# Create or promote a hospital administrator
php artisan admin:create

# Import patient records from CSV
php artisan patients:import path/to/patients.csv
php artisan patients:import path/to/patients.csv --dry-run

# Backend tests & formatting
php artisan test
vendor/bin/pint --test

# Frontend typecheck & tests
cd frontend && npm run typecheck && npm run test
```

---

## API Overview (`/api/v1`)

All endpoints return the standardized JSON envelope (`{ success: true, message, data, meta? }` or `{ success: false, message, error: { code, details? }, errors? }`). All timestamps are stored and returned in UTC ISO-8601 and displayed in `Africa/Cairo` time.

| Group | Endpoints | Access Requirement |
| :--- | :--- | :--- |
| **Public Auth** | `POST /auth/register`, `POST /auth/login`, `POST /auth/google`, `POST /auth/forgot-password`, `POST /auth/reset-password` | Public (rate-limited) |
| **Session** | `GET /auth/me`, `POST /auth/logout`, `POST /auth/logout-all` | Authenticated, active & approved doctor (`auth:sanctum`, `doctor.active`) |
| **Profile** | `PATCH /profile`, `POST /profile/link-google`, `PUT /profile/password` | Authenticated, active & approved doctor |
| **Doctor Directory** | `GET /doctors/directory` | Authenticated, active & approved doctor |
| **Patients (Read)** | `GET /patients`, `GET /patients/{patient_id}` | Authenticated, active & approved doctor |
| **Clinical Updates** | `POST /patients/{patient_id}/updates`, `GET /patients/{patient_id}/updates`, `GET /updates/recent`, `GET /updates/{update_id}` | Authenticated, active & approved doctor (`corrects_update_id` requires original author or admin) |
| **Admin: Patients** | `POST /admin/patients`, `PUT /admin/patients/{patient_id}`, `DELETE /admin/patients/{patient_id}` | Authenticated admin (`admin` middleware + `admin` token ability) |
| **Admin: Doctors** | `GET /admin/doctors`, `GET /admin/doctors/{doctor_id}`, `POST /admin/doctors/{doctor_id}/approve`, `DELETE /admin/doctors/{doctor_id}`, `POST /admin/doctors/{doctor_id}/restore` | Authenticated admin (`admin` middleware + `admin` token ability) |

---

## Key Account & Security Workflows

- **Registration & Admin Approval**: New password or Google registrations return `202 Accepted` with no token and remain pending (`approved_at = null`) until approved by an admin.
- **Explicit Google Linking**: Unlinked email collisions return `409 account_exists_link_required`; doctors must sign in with their password and link via `POST /profile/link-google`. Email changes are locked (`403 email_change_not_allowed`) while Google is linked.
- **Change Password**: Available for accounts with a local password (`has_password = true`); keeps the current token active and revokes all other devices.
- **Forgot & Reset Password**: `POST /auth/forgot-password` always returns a generic `200 OK` and sends a 6-digit code (15-min expiry, 5-attempt lockout) after the HTTP response (`dispatchAfterResponse`).
- **Immutability**: Clinical updates are strictly append-only across Eloquent model guards, route allow-lists (`ClinicalUpdateRouteImmutabilityTest`), and MySQL `BEFORE UPDATE` / `BEFORE DELETE` triggers. Mistakes are recorded as corrections referencing `corrects_update_id`.

For production environment variables, Apache/LiteSpeed `.htaccess` setup, cron scheduling, SMTP configuration, and deploy archive commands, see [`DEPLOY.md`](DEPLOY.md).
