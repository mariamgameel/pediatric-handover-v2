# Pediatric Handover System — Frontend

React 18 + Vite + TypeScript (strict) frontend for the closed pediatric hospital department handover system. Connects to the Laravel 13 REST API (`/api/v1`) using Sanctum Bearer tokens and displays all timestamps in the configured hospital timezone (`Africa/Cairo`).

---

## Tech Stack

- **React 18**, **Vite 6**, **TypeScript** (`strict: true`)
- **Tailwind CSS** (dark mode via `class`, logical properties `ms-`/`me-`/`ps-`/`pe-` for future RTL support)
- **React Router v7**, **TanStack Query v5**, **React Hook Form + Zod v4**
- Thin typed `fetch` API wrapper (no Axios)
- **Vitest + React Testing Library + MSW v2**
- Centralized English copy in `src/i18n/en.ts`

---

## Local Development Setup

### 1. Start the Laravel backend (port 8000)

From the repository root:

```sh
php artisan migrate && php artisan db:seed
php artisan admin:create
php artisan serve
```

### 2. Start the frontend

```sh
cd frontend
cp .env.example .env
npm install
npm run dev
```

Open `http://localhost:5173`. In development, Vite proxies `/api` directly to `http://127.0.0.1:8000` (configured in `vite.config.ts`), so no backend CORS configuration is required locally.

---

## Available Scripts

| Command | Description |
| --- | --- |
| `npm run dev` | Start the Vite dev server on port 5173 with `/api` proxy |
| `npm run build` | Run TypeScript typecheck and build production bundle to `frontend/dist` |
| `npm run preview` | Preview the built `frontend/dist` locally |
| `npm run typecheck` | Run `tsc --noEmit` in strict mode |
| `npm run test` | Run the full Vitest + MSW test suite once |
| `npm run test:watch` | Run Vitest in watch mode |

---

## Folder Structure

```text
frontend/
├── .env.example
├── index.html
├── vite.config.ts
└── src/
    ├── app/                  # App root, React Router definitions, QueryClient
    ├── api/                  # Typed fetch client, envelope/error mapping, resource modules, query keys
    ├── components/           # Shared accessible UI primitives (AppShell, Modal, ErrorBoundary, Alert, Button, FormField, ToastProvider)
    ├── features/
    │   ├── auth/             # AuthContext, route guards, Login, Register, Pending Approval, Forgot/Reset Password, Google flow
    │   ├── patients/         # Patients directory with debounced search, gender filter, sorting, pagination
    │   ├── updates/          # Recent activity feed (/activity), patient handover detail, cursor timeline, Doctor Directory filter, idempotent composer, corrections
    │   ├── profile/          # Account info, change password, link Google, session logout / logout-all
    │   └── admin/            # Doctor approvals/deactivate/restore + detail drawer, Patients CRUD
    ├── hooks/                # useDebounce, useIdleLock, useRateLimitCooldown, useTheme
    ├── i18n/                 # en.ts (single source of all user-facing strings)
    ├── lib/                  # env, sessionStorage token management, Cairo datetime/age formatters, Zod schemas, idempotency keys, Google GSI loader
    └── test/                 # Vitest setup, MSW server, test harness, phase & E2E test suites
```

---

## API Envelope, Error Handling & Security

- **Envelope**: All requests pass through `src/api/client.ts`, which parses `{ success, message, data, meta }` and `{ success: false, message, error: { code, details? }, errors?, meta? }`.
- **Validation (`422`)**: Field errors are mapped onto React Hook Form controls via `applyServerValidationErrors`.
- **Rate limits (`429`)**: `Retry-After` headers (seconds or HTTP-date) drive a live countdown banner and disable retries/submissions until cooldown ends.
- **Idempotency**: Composing a clinical update generates ONE UUID `Idempotency-Key` per draft and reuses the identical key across network/5xx/429 retries. `201` prepends the new update; `200` with `Idempotent-Replayed: true` deduplicates cleanly; `409 idempotency_key_conflict` refreshes the timeline and rotates the key.
- **Plain-text safety**: Clinical update content is always rendered as plain text (`whitespace-pre-wrap`), never via `dangerouslySetInnerHTML` or HTML parsers.
- **Session & idle lock**: Bearer tokens are stored **only in `sessionStorage`** (never `localStorage`). Any `401 unauthenticated` on an authenticated request, manual logout, or **30 minutes of inactivity** clears `sessionStorage`, drops the entire TanStack Query cache, and redirects to `/login`.
- **Zero PHI leakage**: Patient content is never logged to the console or placed in URLs/page titles (URLs only carry `patient_id`). A global `ErrorBoundary` prevents raw errors from appearing on screen.

---

## Deploying

### 1. Build environment variables

Set production environment variables before running `npm run build` (outputs static assets to `frontend/dist`):

```env
VITE_API_BASE_URL=https://api.your-hospital.org/api/v1
VITE_HOSPITAL_TIMEZONE=Africa/Cairo
VITE_GOOGLE_CLIENT_ID=
```

If the frontend and Laravel API are served on the **same origin** behind a reverse proxy (e.g. `/api` routed to Laravel), keep `VITE_API_BASE_URL=/api/v1`.

### 2. Backend CORS requirement (`CORS_ALLOWED_ORIGINS`)

The Laravel backend ships with `CORS_ALLOWED_ORIGINS` empty by default (all cross-origin browser requests blocked). If the frontend is hosted on a separate origin from the API, configure the backend `.env` with the **exact HTTPS frontend origin** (no trailing slash, no `*`):

```env
CORS_ALLOWED_ORIGINS=https://handover.your-hospital.org
```

### 3. Nginx SPA fallback & recommended security headers

Serve `frontend/dist` over HTTPS with SPA fallback (`try_files`) and strict security headers:

```nginx
server {
    listen 443 ssl http2;
    server_name handover.your-hospital.org;

    root /var/www/pedi-handover/frontend/dist;
    index index.html;

    # SPA fallback so React Router handles client routes (/patients/..., /admin/..., etc.)
    location / {
        try_files $uri $uri/ /index.html;
    }

    # Optional same-origin proxy to Laravel API
    # location /api/ {
    #     proxy_pass http://127.0.0.1:8000;
    #     proxy_set_header Host $host;
    #     proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    #     proxy_set_header X-Forwarded-Proto $scheme;
    # }

    # Security headers
    add_header Referrer-Policy "no-referrer" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "DENY" always;
    add_header Permissions-Policy "camera=(), microphone=(), geolocation=()" always;
    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;

    # Content-Security-Policy (without Google Sign-In)
    # If VITE_GOOGLE_CLIENT_ID is enabled, also allow https://accounts.google.com
    # in script-src, frame-src, and connect-src.
    add_header Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self' https://api.your-hospital.org; frame-ancestors 'none'; base-uri 'self'; form-action 'self';" always;
}
```

### 4. Enabling Google Sign-In later

Google Sign-In and Profile Google linking are feature-flagged off whenever `VITE_GOOGLE_CLIENT_ID` is empty:

1. Create an OAuth 2.0 Web Client ID in Google Cloud Console and add your exact frontend origin(s) (e.g. `https://handover.your-hospital.org` and `http://localhost:5173` for dev) to **Authorized JavaScript origins**.
2. Set `GOOGLE_CLIENT_IDS` in the Laravel backend `.env` to include that Client ID.
3. Set `VITE_GOOGLE_CLIENT_ID=<your-client-id>.apps.googleusercontent.com` in `frontend/.env` and rebuild.
4. Update the host CSP header above to include `https://accounts.google.com` in `script-src`, `frame-src`, and `connect-src`.

---

## Dependency Security Notes

- **Production dependencies (`npm audit --omit=dev`)**: **0 vulnerabilities** (`react-router-dom` v7.18.7, `zod` v4.6.7, `@hookform/resolvers` v5.9.2).
- **Dev-only dependencies (`npm audit`)**: 6 vulnerabilities remain strictly inside development/testing packages (`vitest` v2 / `vite-node` / `@vitest/mocker` / `tinypool` / `esbuild`). They are **not shipped** in `frontend/dist`; resolving them requires a breaking major upgrade to `vitest` v5.

---

## Backend Gaps

Features intentionally not faked because no corresponding API endpoint exists:

1. **Clinical chatbot endpoint**: No chatbot/assistant API exists.
2. **Google account unlink endpoint**: `POST /profile/link-google` exists, but there is no unlink endpoint. Linked accounts display a read-only "Google linked" status.
3. **Correction content preview in `GET /updates/{id}`**: The `corrections[]` array returns `{ update_id, created_at, author }` without `content`. Handled by jumping directly to loaded corrections in the timeline or fetching `GET /updates/{correction_id}` on demand via "View text".
