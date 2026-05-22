# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

This is the **backend PHP API layer** (`/api/v1/`) for **Open ACU** — a multi-tenant PHP/MySQL SaaS for acupuncture practice management. The API is consumed by the `OpenACU` iOS companion app (SwiftUI).

**Hosting:** The API lives at `https://openaxs.info/api/v1/` — a separate domain on the **same server** as the existing Open ACU app (`oasand.me`) and its MySQL databases. SSL is already configured on `openaxs.info`. The existing web app code is not modified.

**Full implementation plan:** `i-ve-never-developed-an-iterative-tome.md`

---

## Stack & Constraints

- **Raw PHP** — no Composer, no frameworks, no PSR autoloaders
- **MySQLi** (not PDO) — mirrors the existing app's DB pattern
- **Two MySQL databases per tenant:** `oasand` (master) + `sa_[account]` (per-clinic)
- **Auth:** opaque 64-char hex bearer tokens (no JWT)
- **Push notifications:** APNs via raw cURL HTTP/2 (no Firebase, no library)

---

## Directory Structure (target)

The `api/` directory lives in the **`openaxs.info` webroot** (not alongside the existing `oasand.me` app):

```
[openaxs.info webroot]/
├── .htaccess                         ← HTTPS enforcement + root redirect + API passthrough
└── api/
    └── v1/
        ├── _include/
        │   ├── api_bootstrap.php     ← DB connections + bearer token middleware
        │   ├── api_response.php      ← jsonOK() / jsonError() helpers
        │   └── apns.php              ← APNs push via raw cURL HTTP/2
        ├── auth/
        │   ├── account.php           ← POST /api/v1/auth/account  (step 1: validate account)
        │   ├── login.php             ← POST /api/v1/auth/login     (step 2: username + password)
        │   ├── logout.php            ← POST /api/v1/auth/logout
        │   └── register_device.php  ← POST /api/v1/auth/device
        ├── appointments/
        │   ├── today.php             ← GET  /api/v1/appointments/today
        │   ├── upcoming.php          ← GET  /api/v1/appointments/upcoming
        │   └── cancel.php            ← POST /api/v1/appointments/cancel
        └── cron/
            └── upcoming_reminders.php ← 15-min cron: push for upcoming appointments
```

---

## Response Envelope

Every endpoint returns:
```json
{ "ok": true, "data": { ... } }
{ "ok": false, "error": "message", "code": 401 }
```

---

## Multi-Tenant Resolution (api_bootstrap.php)

**Standard flow** (all protected endpoints + `login.php`):
1. Read + sanitize `X-OA-Account` header (alphanumeric, 2–30 chars)
2. Connect to `oasand`, query `oa_account` WHERE `accname` = header value → get `oaid` + encrypted `msqlcreds`
3. Decrypt credentials using the existing `cryptString` / `CryHelp` pattern from `config.php`
4. Open second MySQLi connection to `sa_[account]`
5. For protected endpoints: validate `Authorization: Bearer <token>` against `oa_api_tokens`, confirm `oaid` match

**Exception — `account.php` (step 1 of login):** Only queries `oasand` — no `sa_[account]` connection, no token check. It confirms the account exists and returns the clinic display name; `login.php` then does full resolution.

**Mirror this pattern exactly from:** `~/fred_upgrades/sand/connection/dbsvr_acc.php`

**Same-server advantage:** Because `openaxs.info` shares the same filesystem and MySQL server as the existing app, `api_bootstrap.php` can connect to MySQL via `localhost` and can `require` existing config/decryption files by absolute path (e.g., `require '/absolute/path/to/fred_upgrades/sand/config.php'`) to reuse `cryptString`/`CryHelp` without duplicating them.

---

## Database Tables (in `oasand` master DB)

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

---

## Authentication — 2-Step Login Flow

### Step 1: Account validation (`auth/account.php`)
- Request body: `{ "account": "myclinic" }` — no `X-OA-Account` header required yet
- Query `oasand.oa_account` WHERE `accname` = value → confirm it exists and is active
- Return: `{ "ok": true, "data": { "account": "myclinic", "clinic_name": "My Clinic Acupuncture" } }`
- On failure (not found / inactive): `{ "ok": false, "error": "Account not found", "code": 404 }`
- iOS stores `account` value after success; all subsequent requests send it as `X-OA-Account`

### Step 2: Credential check (`auth/login.php`)
Ported from `~/fred_upgrades/sand/admin/assets/js/login.php`:
- Requires `X-OA-Account` header (account already validated in step 1)
- Request body: `{ "username": "jsmith", "password": "..." }`
- Resolve account → connect `sa_[account]`
- Query `oa_users` WHERE `u = ? AND active = 1` → fetch `id`, `p` (bcrypt hash), `name`, `level`
- Verify password: `password_verify($password, $row['p'])` — **bcrypt, not pbkdf2**
- On success: `$token = bin2hex(random_bytes(32))` → INSERT `oa_api_tokens` → return token + pracid + prac_name
- On failure (bad credentials): `{ "ok": false, "error": "Invalid username or password", "code": 401 }`

---

## Critical Source Files to Port From

| File | Port into |
|------|-----------|
| `~/fred_upgrades/sand/connection/dbsvr_acc.php` | `api_bootstrap.php` — multi-tenant DB connection |
| `~/fred_upgrades/sand/admin/app/_include/data.php` | `appointments/today.php` + `upcoming.php` — `appointmentRangeData()` / `appointmentData()` |
| `~/fred_upgrades/sand/admin/index.php` | `auth/login.php` — pbkdf2 login pattern |
| `~/fred_upgrades/sand/admin/app/assets/_request/7Yte65dct/appt_cancel.php` | `appointments/cancel.php` — cancel logic + `logAppChange()` |
| `~/fred_upgrades/sand/admin/app/assets/_request/7Yte65dct/appts_count.php` | Reference for appointment query shape |

---

## Security

### Endpoint exposure summary

| Endpoint | Public? | Protection |
|----------|---------|------------|
| `auth/account.php` | Yes (by design) | Rate limiting required |
| `auth/login.php` | Yes (by design) | Rate limiting required |
| `auth/logout.php` | No | Bearer token |
| `auth/register_device.php` | No | Bearer token |
| `appointments/today.php` | No | Bearer token |
| `appointments/upcoming.php` | No | Bearer token |
| `appointments/cancel.php` | No | Bearer token |
| `cron/upcoming_reminders.php` | **Must not be web-accessible** | See below |

### Cron endpoint — keep out of webroot

`cron/upcoming_reminders.php` must not be reachable via HTTP. The server cron should call it directly:
```
*/15 * * * * php /path/to/api/v1/cron/upcoming_reminders.php
```
If it must stay in the webroot, block it in `.htaccess`:
```apache
<Directory "/api/v1/cron">
    Require all denied
</Directory>
```
Or as a fallback, add an IP guard at the top of the file:
```php
if ($_SERVER['REMOTE_ADDR'] !== '127.0.0.1') { http_response_code(403); exit; }
```

### Rate limiting on public auth endpoints

Add to `account.php` and `login.php` — max 10 attempts per IP per minute, then a short lockout. Implement with a lightweight counter in `oasand`:

```sql
CREATE TABLE oa_rate_limits (
    ip          VARCHAR(45) NOT NULL,
    endpoint    VARCHAR(50) NOT NULL,
    attempts    SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    window_start DATETIME NOT NULL DEFAULT NOW(),
    PRIMARY KEY (ip, endpoint)
);
```

Check and increment at the top of each public endpoint; reset `attempts` when `window_start` is more than 60 seconds ago.

### SQL injection — prepared statements everywhere

All queries must use MySQLi prepared statements. Never interpolate user input into a query string:
```php
// ✅ Correct
$stmt = $db->prepare("SELECT * FROM oa_account WHERE accname = ?");
$stmt->bind_param("s", $account);

// ❌ Never
$result = $db->query("SELECT * FROM oa_account WHERE accname = '$account'");
```

### Additional hardening (add to every endpoint file)

```php
// Enforce HTTPS
if (empty($_SERVER['HTTPS'])) { http_response_code(400); exit; }

// Enforce HTTP method
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

// Timing-safe token comparison (in api_bootstrap.php)
if (!hash_equals($storedToken, $incomingToken)) { /* 401 */ }
```

HTTPS redirect, root domain redirect, and API passthrough are all handled by the single `.htaccess` at the webroot (see `.htaccess` in this repo — deploy it to the `openaxs.info` webroot root). Visiting `https://openaxs.info/` 301-redirects to `https://openacu.net`; `/api/` requests pass through untouched.

---

## APNs Push (apns.php)

`sendApnsPush($deviceToken, $payload, $environment)` must:
1. Load `.p8` key from outside webroot (e.g., `/etc/openacu/AuthKey_XXXXXXXXXX.p8`)
2. Build APNs JWT manually (base64url — no library)
3. POST to `https://api[.sandbox].push.apple.com/3/device/{token}` with `CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2_0`

**Before implementing, verify:** `curl --version | grep HTTP2`

**Cancellation push payload shape:**
```json
{
  "aps": { "alert": { "title": "Appointment Cancelled", "body": "Alice Wong — 9:00 AM" }, "sound": "default", "badge": 1 },
  "appointment_id": 441
}
```

---

## Verification — Test Each Endpoint with curl First

```bash
# Step 1: Validate account
curl -X POST https://oaapi:8890/api/v1/auth/account \
  -H 'Content-Type: application/json' \
  -d '{"account":"accname"}'

# Step 2: Login (replace account with value from step 1)
curl -X POST https://oaapi:8890/api/v1/auth/login \
  -H 'Content-Type: application/json' \
  -H 'X-OA-Account: accname' \
  -d '{"username":"theadmin","password":"*R12ndkai$k"}'

# Today's appointments (replace TOKEN)
curl https://oaapi:8890/api/v1/appointments/today \
  -H 'Authorization: Bearer TOKEN' \
  -H 'X-OA-Account: accname'

# Upcoming (replace TOKEN, adjust days)
curl 'https://openaxs.info/api/v1/appointments/upcoming?days=14' \
  -H 'Authorization: Bearer TOKEN' \
  -H 'X-OA-Account: accname'
```

**Sequencing rule:** Verify each backend endpoint with curl before writing iOS code that consumes it.

---

## Development Phases

| Phase | Scope |
|-------|-------|
| 0 | Dev environment: Apple Developer portal, APNs key, cURL HTTP/2 check |
| 1 | DB tables + `api_bootstrap.php` + auth endpoints (login/logout/device) |
| 2 | Appointment endpoints (today, upcoming, cancel) |
| 3 | iOS: KeychainService + NetworkService + LoginView + AuthViewModel |
| 4 | iOS: TodayView + UpcomingView + cancel flow + tab navigation |
| 5 | Push: `apns.php` + cancel hook + cron job; iOS registration + notification handling |
| 6 | Polish: error states, offline handling, TestFlight upload |

---

## iOS App (companion — separate Xcode project)

- **Bundle ID:** `com.openacu.practitioner`
- **Min deployment:** iOS 17.0
- **State management:** `@Observable` (not `ObservableObject`)
- **Token storage:** Keychain under key `com.openacu.auth` stores `{ token, account, pracid, pracName }`, accessible after first unlock
- **Base URL:** `https://openaxs.info/api/v1/` (hardcoded — no subdomain construction needed)
- **Headers on every request (post-login):** `Authorization: Bearer <token>` + `X-OA-Account: <account>`
- **2-step login UI (`LoginView`):**
  - Screen/state 1: Single "Clinic account name" field → POST `auth/account` → on success show clinic name as confirmation, advance to state 2
  - Screen/state 2: Username + password fields → POST `auth/login` (with `X-OA-Account` now set) → on success store credentials in Keychain, show main tab view
  - Back button on state 2 returns to state 1 (account field pre-filled)
- **APNs device token registration:** save locally if user not yet logged in; POST `/api/v1/auth/device` after login completes
- **On `didReceiveRemoteNotification`:** call `TodayViewModel.load()` to refresh
