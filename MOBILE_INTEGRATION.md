# Mobile App Integration Guide — Pediatric Handover System

This document contains everything the mobile app developer needs to integrate **Google Sign-In** and **Firebase Cloud Messaging (FCM) Push Notifications** with the live Laravel backend.

---

## 1. Backend API Overview

| Setting | Value |
| :--- | :--- |
| **Live Base URL** | `https://pd-system.online/api/v1` |
| **Swagger / OpenAPI Docs** | `https://pd-system.online/docs/api` |
| **Authentication** | Stateless Laravel Sanctum Bearer Token (`Authorization: Bearer <token>`, 24-hour TTL) |
| **Required Headers (Authenticated)** | `Accept: application/json`, `Authorization: Bearer <token>` |
| **Recommended Client Header** | `X-Client-Capabilities: observation-only-updates` *(enables safe rendering of structured vital-only clinical updates where `content` is `null`)* |
| **Timestamps** | All API timestamps are UTC ISO-8601 (`...Z`). Display them in `Africa/Cairo` timezone. |

### Standard Response Envelope
- **Success:** `{ "success": true, "message": string | null, "data": ..., "meta"?: { ... } }`
- **Error:** `{ "success": false, "message": string, "error": { "code": string, "details"?: { ... } }, "errors"?: { ... }, "meta"?: { ... } }`

---

## 2. Google Sign-In Configuration

> **Important:** The backend verifies **Google OpenID Connect `id_token` JWTs** directly against Google's JWKS (`https://accounts.google.com`). Send the **Google Sign-In `idToken`**, **NOT** a Firebase Auth ID token.

### OAuth 2.0 Client IDs (Already Configured on Backend & Google Cloud)

| Client | Google Cloud Project | Client ID | Notes |
| :--- | :--- | :--- | :--- |
| **Web Client ID** *(use as `serverClientId`)* | `pedi-access` | `440183025430-ii1f0i4sr6f8p0s17sk504sdmgdcvp7o.apps.googleusercontent.com` | **Pass this as `serverClientId` on Android** (and `GIDServerClientID` on iOS) when requesting an `idToken`. |
| **Android OAuth Client** | `pedi-access` | `440183025430-pr8kalucicmksg47ed0refbvcebmsdm8.apps.googleusercontent.com` | Registered for package `com.pediaccess.handover` with SHA-1 `5E:8F:16:06:2E:A3:CD:2C:4A:0D:54:78:76:BA:A6:F3:8C:AB:F6:25`. |
| **Firebase Web Client ID** *(also accepted)* | `pd-app-30a4a` | `369037373381-pjsh4s55mn257313fbm8penq2ou0bet8.apps.googleusercontent.com` | Also whitelisted in backend `GOOGLE_CLIENT_IDS`. |

### Android / iOS Notes
- **Android:** When calling Google Sign-In / Credential Manager, pass `serverClientId = "440183025430-ii1f0i4sr6f8p0s17sk504sdmgdcvp7o.apps.googleusercontent.com"` so Google returns a non-null `idToken` with an audience the backend trusts.
- **Release Builds:** The SHA-1 currently registered (`5E:8F:16:06:2E:A3:CD:2C:4A:0D:54:78:76:BA:A6:F3:8C:AB:F6:25`) is for the current signing key. When publishing a release / Play Store build with a new keystore, share the new SHA-1 so it can be added to `pedi-access`.
- **iOS:** When creating an iOS build, create an iOS OAuth Client ID in Google Cloud (`pedi-access`) for your final Bundle ID and share that Client ID so it can be added to `GOOGLE_CLIENT_IDS` on the backend.

### Google Auth API Flow

#### A. Sign In / Register with Google
`POST /api/v1/auth/google` (Public)

```json
{
  "id_token": "<google_openid_connect_id_token>",
  "device_name": "Samsung Galaxy S24"
}
```

**Possible Responses:**
1. **`200 OK` (Existing approved Google-linked doctor):**
   Returns `{ "data": { "token": "<bearer_token>", "token_type": "Bearer", "doctor": { ... } } }`.
2. **`422 Unprocessable Entity` with `error.code = "doctor_id_required"` (First-time Google user):**
   Response includes `meta: { "email": "...", "name": "..." }`. Prompt the user to enter their Hospital Doctor ID and resubmit the same request with `"doctor_id"`:
   ```json
   {
     "id_token": "<google_openid_connect_id_token>",
     "doctor_id": "DOC-10234",
     "device_name": "Samsung Galaxy S24"
   }
   ```
   This returns **`202 Accepted`** (no token yet — account is pending admin approval).
3. **`403 Forbidden` with `error.code = "account_pending_approval"`:**
   Doctor registered, waiting for an administrator to approve their account.
4. **`409 Conflict` with `error.code = "account_exists_link_required"`:**
   An email/password account already exists for that email. Ask the doctor to sign in with their password first, then link Google from their profile via `POST /api/v1/profile/link-google`:
   ```json
   {
     "id_token": "<google_openid_connect_id_token>",
     "current_password": "<doctor_password>"
   }
   ```

---

## 3. Firebase Cloud Messaging (FCM) Push Notifications

The Laravel backend sends push notifications directly via the **Firebase Cloud Messaging HTTP v1 API** (`FIREBASE_PUSH_ENABLED=true` is already live on `https://pd-system.online`).

### Firebase Project Details

| Setting | Value |
| :--- | :--- |
| **Firebase Project Name** | `pd-app` |
| **Firebase Project ID** | `pd-app-30a4a` |
| **Firebase Project Number / Sender ID** | `369037373381` |

> **Action Needed Before Adding `google-services.json` to Android:**
> The Firebase project `pd-app-30a4a` currently has placeholder apps registered under package/bundle ID `com.pd`, while the Android app uses **`com.pediaccess.handover`**.
> Before compiling FCM into the mobile app:
> 1. In Firebase Console (`pd-app-30a4a`) → **Project settings → Your apps → Add app → Android**, register **`com.pediaccess.handover`** (with SHA-1 `5E:8F:16:06:2E:A3:CD:2C:4A:0D:54:78:76:BA:A6:F3:8C:AB:F6:25`) and download the new `google-services.json` → place at `android/app/google-services.json`.
> 2. For iOS, register the real iOS Bundle ID, download `GoogleService-Info.plist` into Xcode/Runner, and upload your Apple **APNs Authentication Key (`.p8`)** under Firebase Console → **Project settings → Cloud Messaging → Apple app configuration**.
>
> *(No backend changes are required when adding apps inside `pd-app-30a4a` — the backend's Service Account key covers all apps in the project.)*

---

## 4. Device Token API Endpoints

All endpoints below require `Authorization: Bearer <token>` from an active, approved doctor.

### 1. Register or Refresh an FCM Device Token
`POST /api/v1/devices/tokens`

Call this:
- Right after a doctor logs in (password or Google)
- Whenever Firebase fires `onTokenRefresh`

**Request Body:**
```json
{
  "token": "<fcm_registration_token>",
  "platform": "android",
  "device_name": "Pixel 8"
}
```
- `token`: required, string, 20–512 characters
- `platform`: required, one of `"android"`, `"ios"`, `"web"`
- `device_name`: optional, string, max 100 characters

**Response (`200 OK`):**
```json
{
  "success": true,
  "message": "Device registered for push notifications.",
  "data": {
    "device": {
      "id": 1,
      "platform": "android",
      "device_name": "Pixel 8",
      "last_used_at": "2026-12-16T11:30:00Z",
      "created_at": "2026-12-16T11:30:00Z",
      "updated_at": "2026-12-16T11:30:00Z"
    }
  }
}
```
*(Raw FCM tokens are never echoed back in API responses. If a shared hospital device logs in as a different doctor, ownership of that FCM token automatically transfers to the newly logged-in doctor.)*

### 2. List Registered Devices
`GET /api/v1/devices/tokens`

**Response (`200 OK`):**
```json
{
  "success": true,
  "message": null,
  "data": {
    "devices": [
      {
        "id": 1,
        "platform": "android",
        "device_name": "Pixel 8",
        "last_used_at": "2026-12-16T11:30:00Z",
        "created_at": "2026-12-16T11:30:00Z",
        "updated_at": "2026-12-16T11:30:00Z"
      }
    ]
  }
}
```

### 3. Unregister a Device Token
`DELETE /api/v1/devices/tokens`

**Request Body:**
```json
{
  "token": "<fcm_registration_token>"
}
```

**Response (`200 OK`):**
```json
{
  "success": true,
  "message": "Device unregistered from push notifications.",
  "data": null
}
```

### 4. Automatic Cleanup on Logout / Account Deactivation
- **`POST /api/v1/auth/logout`** accepts an optional `"device_token"` field in the request body to unregister that device in the same call:
  ```json
  {
    "device_token": "<fcm_registration_token>"
  }
  ```
- **`POST /api/v1/auth/logout-all`** automatically deletes **all** FCM device tokens for the doctor.
- **Stale / uninstalled tokens:** When Firebase returns `UNREGISTERED` or an invalid registration token error, the backend automatically prunes that token from MySQL.

---

## 5. Push Notification Payloads (Deep Linking)

> **Medical Privacy (PHI-Safe):** Lock-screen titles and bodies intentionally **never** include patient full names or clinical note text. Use the `data` payload below to open the right screen inside the authenticated app.

All messages are sent with:
- **Android:** `priority: "HIGH"`
- **iOS (APNs):** `apns-priority: "10"`, `aps.sound: "default"`

| Event | Recipients | Title & Body | `data` Payload |
| :--- | :--- | :--- | :--- |
| **Urgent Clinical Update** | All *other* active, approved doctors (excludes author) | **Title:** `Urgent Clinical Update`<br>**Body:** `An urgent clinical update was recorded for patient {patient_id}. Open the app to review.` | `{ "type": "urgent_clinical_update", "patient_id": "PAT-10001", "update_id": "01..." }` |
| **New Doctor Registered** | Active, approved admins | **Title:** `Doctor Approval Required`<br>**Body:** `Doctor {doctor_id} registered and is waiting for administrator approval.` | `{ "type": "doctor_registration_pending", "doctor_id": "DOC-10234" }` |
| **Doctor Account Approved** | That doctor's registered devices (if any) | **Title:** `Account Approved`<br>**Body:** `Your Pediatric Handover System account has been approved. You can now sign in.` | `{ "type": "doctor_approved", "doctor_id": "DOC-10234" }` |
| **Server Test Push** | Target doctor (`php artisan firebase:test-push <doctor_id>`) | **Title:** `Pediatric Handover Test`<br>**Body:** `Firebase push notifications are connected and working!` | `{ "type": "test_notification", "doctor_id": "DOC-10001" }` |

---

## 6. Mobile Developer Verification Checklist

1. **Google Sign-In:**
   - Configure `serverClientId = 440183025430-ii1f0i4sr6f8p0s17sk504sdmgdcvp7o.apps.googleusercontent.com`.
   - Test signing in with a Google account → send `id_token` to `POST https://pd-system.online/api/v1/auth/google`.
   - Handle `200` (logged in), `422 doctor_id_required` (prompt for Hospital Doctor ID → `202` pending), `403 account_pending_approval`, and `409 account_exists_link_required`.
2. **Push Notifications:**
   - Add updated `google-services.json` (for `com.pediaccess.handover`) / `GoogleService-Info.plist` (with APNs `.p8` key configured in Firebase).
   - Request notification permission on Android 13+ (`POST_NOTIFICATIONS`) and iOS.
   - After login (and on FCM token refresh), send the FCM token to `POST https://pd-system.online/api/v1/devices/tokens`.
   - Pass `"device_token"` on `POST /api/v1/auth/logout` (or call `DELETE /api/v1/devices/tokens`).
   - Handle deep links for `data.type` (`urgent_clinical_update`, `doctor_registration_pending`, `doctor_approved`, `test_notification`).
   - Ask the backend admin to run `php artisan firebase:test-push <your_doctor_id>` on Hostinger to verify live push delivery!
