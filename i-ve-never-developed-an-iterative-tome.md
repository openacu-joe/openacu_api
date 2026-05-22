# Open ACU iOS Companion App — Implementation Plan

## Context

**Open ACU** is a multi-tenant PHP/MySQL SaaS for acupuncture practice management. Each clinic gets a subdomain (e.g., `myclinic.oasand.me`) and its own per-account database (`sa_myclinic`), alongside a shared master database (`oasand`).

The goal is a **practitioner-facing iOS schedule app** that:
- Displays today's and upcoming appointments pulled from the existing MySQL database
- Sends push notifications for upcoming appointments and cancellations
- Authenticates the practitioner against the same credentials as the web app

The web app has **no existing REST API** — it uses 207 PHP AJAX endpoints that return JSON. We will add a clean `/api/v1/` layer without touching the existing app. The user has an Apple Developer account, Xcode installed, and comes from a web development background.

---

## Architecture Overview

```
iOS App (SwiftUI)
    ↕ HTTPS + Bearer token + X-OA-Account header
New PHP API Layer  (/api/v1/)
    ↕ MySQLi (existing pattern)
oasand master DB  +  sa_[account] per-clinic DB
    ↑
APNs cron job (server)  →  Apple Push Notification Service  →  iOS device
```

---

## Part 1 — Backend API Layer (PHP)

### 1.1 New Directory Structure

Add alongside the existing `app/` directory (do NOT mix with `app/assets/_request/`):

```
[web-root]/
└── api/
    └── v1/
        ├── _include/
        │   ├── api_bootstrap.php     ← DB connections, token auth middleware
        │   ├── api_response.php      ← jsonOK() / jsonError() helpers
        │   └── apns.php              ← APNs push via raw cURL HTTP/2
        ├── auth/
        │   ├── login.php             ← POST /api/v1/auth/login
        │   ├── logout.php            ← POST /api/v1/auth/logout
        │   └── register_device.php  ← POST /api/v1/auth/device
        ├── appointments/
        │   ├── today.php             ← GET  /api/v1/appointments/today
        │   ├── upcoming.php          ← GET  /api/v1/appointments/upcoming
        │   └── cancel.php            ← POST /api/v1/appointments/cancel
        └── cron/
            └── upcoming_reminders.php ← Server cron: push for upcoming appts
```

### 1.2 Auth — Simple Opaque Bearer Token (not JWT)

Rationale: No Composer dependency; fits raw MySQLi pattern; easy to revoke; simpler than JWT for pure PHP.

**New table in `oasand` (master DB):**
```sql
CREATE TABLE oa_api_tokens (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    oaid        INT UNSIGNED NOT NULL,
    pracid      INT UNSIGNED NOT NULL,
    token       CHAR(64) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT NOW(),
    last_used   DATETIME,
    expires_at  DATETIME,          -- NULL = no expiry for v1
    revoked     TINYINT(1) NOT NULL DEFAULT 0,
    INDEX idx_token (token),
    INDEX idx_oaid  (oaid)
);

CREATE TABLE oa_device_tokens (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    oaid           INT UNSIGNED NOT NULL,
    pracid         INT UNSIGNED NOT NULL,
    apns_token     VARCHAR(200) NOT NULL,
    environment    ENUM('sandbox','production') NOT NULL DEFAULT 'production',
    created_at     DATETIME NOT NULL DEFAULT NOW(),
    updated_at     DATETIME NOT NULL DEFAULT NOW() ON UPDATE NOW(),
    UNIQUE KEY uniq_device (oaid, pracid, apns_token),
    INDEX idx_pracid (oaid, pracid)
);
```

Both tables live in `oasand` so they're accessible before the per-account DB is resolved.

### 1.3 Multi-Tenant Resolution in Every API Request

iOS app sends `X-OA-Account: myclinic` on every request. `api_bootstrap.php`:
1. Reads and sanitizes `X-OA-Account` header (alphanumeric, 2–30 chars)
2. Connects to `oasand`, queries `oa_account` for `accname` → gets `oaid` + encrypted `msqlcreds`
3. Decrypts credentials using the existing `cryptString` / `CryHelp` pattern from `config.php`
4. Opens second connection to `sa_[account]`
5. For protected endpoints: validates `Authorization: Bearer <token>` against `oa_api_tokens`, confirms `oaid` matches

**Reference file:** `~/fred_upgrades/sand/connection/dbsvr_acc.php` — mirror this pattern exactly.

### 1.4 API Endpoints

All responses use the envelope: `{ "ok": true, "data": {...} }` or `{ "ok": false, "error": "msg", "code": 401 }`

| Method | Path | Auth? | Description |
|--------|------|-------|-------------|
| POST | `/api/v1/auth/login` | No | Returns token |
| POST | `/api/v1/auth/logout` | Yes | Revokes token |
| POST | `/api/v1/auth/device` | Yes | Register APNs device token |
| GET | `/api/v1/appointments/today` | Yes | Today's appointments for pracid |
| GET | `/api/v1/appointments/upcoming` | Yes | Next N days (`?days=14`) |
| POST | `/api/v1/appointments/cancel` | Yes | Cancel + send push |

**Login logic** (port from `~/fred_upgrades/sand/admin/index.php`):
1. Resolve account → connect to `sa_[account]`
2. Query practitioner table for username → fetch pbkdf2 hash + salt
3. Verify: `base64_encode(pbkdf2($password, $salt, 1000, 32)) === $storedHash`
4. On success: `$token = bin2hex(random_bytes(32))` → INSERT into `oa_api_tokens` → return token + pracid + prac_name

**Appointment queries** (port from `data.php`):
- `today.php`: filter by today's date, `cancelled = 0`, `pracid` from token
- `upcoming.php`: date range from tomorrow + N days, same filters
- Reference: `appointmentRangeData()` in `~/fred_upgrades/sand/admin/app/_include/data.php`

**Cancel flow** (port from `appt_cancel.php`):
- UPDATE appointment to `cancelled = 1`
- Call `logAppChange()` (existing function)
- Then: loop `oa_device_tokens` for this `pracid` → call `sendApnsPush()`

### 1.5 APNs Push — Raw cURL HTTP/2 (no Composer)

`_include/apns.php` implements `sendApnsPush($deviceToken, $payload, $environment)`:
1. Loads `.p8` key file from outside webroot (e.g., `/etc/openacu/AuthKey_XXXXXXXXXX.p8`)
2. Builds APNs JWT (header.payload.signature — just base64url encoding, no library needed)
3. POSTs to `https://api[.sandbox].push.apple.com/3/device/{token}` via cURL with `CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2_0`

**Verify cURL supports HTTP/2 first:** `curl --version | grep HTTP2`

**Cancellation push payload:**
```json
{
  "aps": { "alert": { "title": "Appointment Cancelled", "body": "Alice Wong — 9:00 AM" }, "sound": "default", "badge": 1 },
  "appointment_id": 441
}
```

**Upcoming reminder cron** (`cron/upcoming_reminders.php`):
- Run every 15 minutes via server cron
- Query appointments starting in next 30 minutes across all active practitioners
- Send APNs push for each

---

## Part 2 — iOS App (SwiftUI + Swift)

### 2.1 Project Setup in Xcode

- **Template:** App → SwiftUI interface, Swift language
- **Bundle ID:** `com.openacu.practitioner` (must match Apple Developer portal exactly)
- **Minimum deployment target:** iOS 17.0
- **Capabilities to add immediately:** Push Notifications, Keychain Sharing
- **Signing:** Automatic (let Xcode manage provisioning profiles)

### 2.2 File Structure

```
OpenACU/
├── App/
│   ├── OpenACUApp.swift          ← @main, wires AppDelegate
│   └── AppDelegate.swift         ← UNUserNotificationCenter + APNs registration
├── Models/
│   ├── Appointment.swift         ← Codable struct matching API JSON
│   ├── StoredCredentials.swift   ← Codable; token + account stored in Keychain
│   └── PushPayload.swift         ← Decodable; APNs payload parser
├── Services/
│   ├── NetworkService.swift      ← URLSession + async/await; all API calls
│   ├── KeychainService.swift     ← Security framework wrapper
│   └── NotificationService.swift ← UNUserNotificationCenter + device token upload
├── ViewModels/
│   ├── AuthViewModel.swift       ← @Observable; login state
│   ├── TodayViewModel.swift      ← @Observable; today's appts
│   └── UpcomingViewModel.swift   ← @Observable; upcoming appts list
└── Views/
    ├── RootView.swift             ← isAuthenticated → LoginView or TabView
    ├── Auth/LoginView.swift       ← subdomain + username + password fields
    └── Appointments/
        ├── TodayView.swift
        ├── UpcomingView.swift
        └── AppointmentRowView.swift
```

### 2.3 Key Technical Patterns

**Networking (all API calls):**
```swift
// NetworkService.swift
func request<T: Decodable>(path: String, method: String = "GET", body: Encodable? = nil) async throws -> T
// Reads account from Keychain to build base URL: https://[account].oasand.me/api/v1/
// Attaches: Authorization: Bearer <token>, X-OA-Account: <account>
```

**Keychain (token persistence):**
```swift
// StoredCredentials: { token, account, pracid, pracName }
// Stored under key "com.openacu.auth", accessible after first unlock
// Survives app updates; checked on launch to skip login screen
```

**State management (iOS 17):**
```swift
@Observable class AuthViewModel { var isAuthenticated = false }
// Use @Observable (not ObservableObject) — simpler syntax for new iOS devs
```

**Multi-tenant login UX:** Three fields — clinic subdomain, username, password. Subdomain used to build base URL and sent as `X-OA-Account` header.

### 2.4 Push Notification Registration Flow

1. On app launch → `UNUserNotificationCenter.requestAuthorization(options: [.alert, .sound, .badge])`
2. If granted → `UIApplication.shared.registerForRemoteNotifications()`
3. `AppDelegate.didRegisterForRemoteNotificationsWithDeviceToken` → convert `Data` to hex string → `POST /api/v1/auth/device`
4. If user isn't logged in yet when token arrives: save token locally, register after login completes
5. `didReceiveRemoteNotification` → refresh appointment list (call `TodayViewModel.load()`)

**Sandbox during dev, production for TestFlight/App Store** — environment stored alongside device token in DB.

### 2.5 Key Screens

| Screen | Notes |
|--------|-------|
| `LoginView` | Subdomain + username + password; error message on failure |
| `TodayView` | `List` of `AppointmentRowView`; pull-to-refresh; empty state text |
| `UpcomingView` | Grouped `List` by date; swipe-to-cancel with confirmation alert |
| `AppointmentRowView` | Patient name (bold), time, duration, location; reused by both list views |
| `RootView` | `if isAuthenticated { TabView { TodayView, UpcomingView } } else { LoginView }` |

---

## Part 3 — Apple Developer Account Setup

### Steps in developer.apple.com

1. **Identifiers → App IDs → +**
   - Description: `Open ACU Practitioner`
   - Bundle ID (explicit): `com.openacu.practitioner`
   - ✅ Enable: **Push Notifications**
   - Save

2. **Keys → +**
   - Key Name: `Open ACU APNs Key`
   - ✅ Enable: **Apple Push Notifications service (APNs)**
   - Register → **Download .p8 file** (one-time only — save it securely)
   - Note: **Key ID** (10 chars) and **Team ID** (top-right corner of portal)

3. **No provisioning profile needed for APNs** — the .p8 key + Key ID + Team ID is all the server needs.

4. **For device testing (TestFlight):**
   - Devices → + → add your device's UDID
   - Use Xcode Automatic Signing — it handles provisioning profiles automatically

### Three values to store securely for PHP push code:
- `.p8` file path on server (outside webroot)
- Key ID (10-char string)
- Team ID (10-char string)

---

## Part 4 — Development Phases

| Phase | What | Est. Time |
|-------|------|-----------|
| **0** | Dev environment: Apple Developer portal setup, APNs key, Xcode project skeleton, verify cURL HTTP/2 | 1 day |
| **1** | Backend: DB tables + `api_bootstrap.php` + auth endpoints (login/logout/device) — **test with curl before touching Xcode** | 4–6 days |
| **2** | Backend: Appointment endpoints (today, upcoming, cancel) | 3–4 days |
| **3** | iOS: KeychainService + NetworkService + LoginView + AuthViewModel — confirm end-to-end login | 5–7 days |
| **4** | iOS: TodayView + UpcomingView + AppointmentRowView + tab navigation + cancel flow | 5–7 days |
| **5** | Push notifications: PHP `apns.php` + cancel hook + cron job; iOS registration + notification handling | 4–6 days |
| **6** | Polish: error states, offline handling, app icon, TestFlight upload | 3–5 days |
| **Total** | | **25–36 working days** |

**Key sequencing rule:** Build and verify each backend endpoint with `curl` before starting the iOS code that consumes it. This separates concerns and avoids debugging two layers simultaneously.

---

## Critical Files to Reference

| File | Purpose |
|------|---------|
| `~/fred_upgrades/sand/connection/dbsvr_acc.php` | Multi-tenant DB connection pattern to replicate in `api_bootstrap.php` |
| `~/fred_upgrades/sand/admin/app/_include/data.php` | `appointmentRangeData()` + `appointmentData()` to port to JSON endpoints |
| `~/fred_upgrades/sand/admin/index.php` | Login + pbkdf2 auth pattern to port to `auth/login.php` |
| `~/fred_upgrades/sand/admin/app/assets/_request/7Yte65dct/appt_cancel.php` | Cancel logic to wrap in `appointments/cancel.php` |
| `~/fred_upgrades/sand/admin/app/assets/_request/7Yte65dct/appts_count.php` | Appointment count queries (reference for today endpoint) |

---

## Verification Checklist

**After each backend endpoint:**
```bash
# Test login
curl -X POST https://myclinic.oasand.me/api/v1/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"account":"myclinic","username":"jsmith","password":"..."}'

# Test today (replace TOKEN)
curl https://myclinic.oasand.me/api/v1/appointments/today \
  -H 'Authorization: Bearer TOKEN' \
  -H 'X-OA-Account: myclinic'
```

**After iOS login screen:** Check Keychain contains token (use Xcode debugger or print to console).

**Push notification test:** Use Apple's `apns-tool` CLI or send a raw cURL push from the server in sandbox mode to a real device running from Xcode.

**End-to-end test:** Cancel an appointment via iOS app → confirm `cancelled=1` in DB → confirm push appears on device.
