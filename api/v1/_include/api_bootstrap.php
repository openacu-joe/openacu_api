<?php
// api_bootstrap.php — loaded by every endpoint
// Provides: $dbsvr, cryptString(), resolveAccount(), connectAccountDb(), requireAuth(), rateLimit()

// ── 0. Response helpers ───────────────────────────────────────────────────────
require_once __DIR__ . '/api_response.php';

// ── 1. Output headers ────────────────────────────────────────────────────────
header('Content-Type: application/json');

// ── 2. Config ─────────────────────────────────────────────────────────────────
// Production: /etc/openacu/api_config.php  (outside webroot)
// Dev/MAMP fallback: api_config.php alongside this file (blocked by _include/.htaccess)
$configPath = '/etc/openacu/api_config.php';
if (!file_exists($configPath)) {
    $configPath = __DIR__ . '/api_config.php';
}
if (!file_exists($configPath)) {
    jsonError('Server configuration error', 500);
}
require_once $configPath;

// ── 3. Master DB connection (oasand) ─────────────────────────────────────────
$dbsvr = mysqli_connect(OA_DB_HOST, OA_DB_USER, OA_DB_PASS, OA_DB_MASTER, OA_DB_PORT);
if (!$dbsvr) {
    jsonError('Database connection failed', 500);
}
mysqli_set_charset($dbsvr, 'utf8mb4');

// ── 4. Encryption (mirrors cryptString() from the existing app's data.php) ───
//    direction 1 = encrypt, 2 = decrypt
function cryptString(string $input, int $direction): string|false {
    if (strlen($input) <= 6) return false;
    $method    = 'aes-256-cbc';
    $first_key  = OA_FIRST_KEY;
    $second_key = OA_SECOND_KEY;
    $iv_length  = openssl_cipher_iv_length($method);

    if ($direction === 1) {
        $iv               = openssl_random_pseudo_bytes($iv_length);
        $first_encrypted  = openssl_encrypt($input, $method, $first_key, OPENSSL_RAW_DATA, $iv);
        $second_encrypted = hash_hmac('sha3-512', $first_encrypted, $second_key, true);
        return base64_encode($iv . $second_encrypted . $first_encrypted);
    } else {
        $mix              = base64_decode($input);
        $iv               = substr($mix, 0, $iv_length);
        $second_encrypted = substr($mix, $iv_length, 64);
        $first_encrypted  = substr($mix, $iv_length + 64);
        $result           = openssl_decrypt($first_encrypted, $method, $first_key, OPENSSL_RAW_DATA, $iv);
        $second_check     = hash_hmac('sha3-512', $first_encrypted, $second_key, true);
        return hash_equals($second_encrypted, $second_check) ? $result : false;
    }
}

// ── 5. Rate limiting ──────────────────────────────────────────────────────────
// Max 10 attempts per IP per endpoint per 60-second window.
// Silently passes in sandbox mode to avoid friction during dev.
function rateLimit(mysqli $dbsvr, string $endpoint): void {
    if (defined('OA_SANDBOX') && OA_SANDBOX) return;

    $ip       = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $ip       = substr($ip, 0, 45); // IPv6 max length
    $endpoint = substr($endpoint, 0, 50);

    // Clean or increment the counter
    $stmt = $dbsvr->prepare(
        "INSERT INTO oa_rate_limits (ip, endpoint, attempts, window_start)
         VALUES (?, ?, 1, NOW())
         ON DUPLICATE KEY UPDATE
           attempts     = IF(TIMESTAMPDIFF(SECOND, window_start, NOW()) >= 60, 1,     attempts + 1),
           window_start = IF(TIMESTAMPDIFF(SECOND, window_start, NOW()) >= 60, NOW(), window_start)"
    );
    $stmt->bind_param('ss', $ip, $endpoint);
    $stmt->execute();
    $stmt->close();

    // Check current count
    $chk = $dbsvr->prepare(
        "SELECT attempts FROM oa_rate_limits
         WHERE ip = ? AND endpoint = ?
         AND TIMESTAMPDIFF(SECOND, window_start, NOW()) < 60
         LIMIT 1"
    );
    $chk->bind_param('ss', $ip, $endpoint);
    $chk->execute();
    $res = $chk->get_result();
    $row = $res->fetch_assoc();
    $chk->close();

    if ($row && intval($row['attempts']) > 10) {
        jsonError('Too many attempts. Please wait a minute and try again.', 429);
    }
}

// ── 6. Account resolution ─────────────────────────────────────────────────────
// Reads X-OA-Account header, validates the account in oasand, returns account data.
// Every endpoint except auth/account.php calls this.
function resolveAccount(mysqli $dbsvr): array {
    $raw     = $_SERVER['HTTP_X_OA_ACCOUNT'] ?? '';
    $account = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($raw)));

    if (strlen($account) < 2 || strlen($account) > 30) {
        jsonError('Missing or invalid X-OA-Account header', 400);
    }

    $stmt = $dbsvr->prepare(
        "SELECT id, name, msqlcreds, active, dead
         FROM oa_account WHERE accname = ? LIMIT 1"
    );
    $stmt->bind_param('s', $account);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || intval($row['active']) !== 1 || intval($row['dead']) === 1) {
        jsonError('Account not found', 404);
    }

    $decrypted = cryptString($row['msqlcreds'], 2);
    if ($decrypted === false) {
        jsonError('Account configuration error', 500);
    }

    return [
        'oaid'     => intval($row['id']),
        'accname'  => $account,
        'name'     => stripslashes($row['name']),
        'msqlpass' => $decrypted,   // decrypted DB password for this account
    ];
}

// ── 7. Account DB connection ──────────────────────────────────────────────────
// Opens a MySQLi connection to sa_[account].
// In sandbox mode: uses shared dev credentials.
// In production: uses per-account credentials from msqlpass.
function connectAccountDb(array $account): mysqli {
    $dbname = 'sa_' . $account['accname'];

    if (OA_SANDBOX) {
        $conn = mysqli_connect(OA_DB_HOST, OA_DB_USER, OA_DB_PASS, $dbname, OA_DB_PORT);
    } else {
        // Production: DB user = dbname (sa_[account]), pass = decrypted msqlcreds
        $conn = mysqli_connect(OA_DB_HOST, $dbname, $account['msqlpass'], $dbname, OA_DB_PORT);
    }

    if (!$conn) {
        jsonError('Account database connection failed', 500);
    }
    mysqli_set_charset($conn, 'utf8mb4');

    // Set clinic timezone from the oa table
    $tz_result = mysqli_query($conn, "SELECT timezone FROM oa LIMIT 1");
    if ($tz_row = mysqli_fetch_assoc($tz_result)) {
        $tz = $tz_row['timezone'];
        date_default_timezone_set($tz);
        $offset = (new DateTime('now', new DateTimeZone($tz)))->format('P');
        mysqli_query($conn, "SET time_zone='" . mysqli_real_escape_string($conn, $offset) . "'");
    }

    return $conn;
}

// ── 8. Bearer token auth ──────────────────────────────────────────────────────
// Validates Authorization: Bearer <token> against oa_api_tokens.
// Confirms the token belongs to the resolved oaid (cross-tenant guard).
// Returns [ 'tokenid', 'pracid', 'oaid' ] on success.
function requireAuth(mysqli $dbsvr, int $oaid): array {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

    if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $header, $matches)) {
        jsonError('Unauthorized', 401);
    }
    $incoming = strtolower($matches[1]);

    $stmt = $dbsvr->prepare(
        "SELECT id, token, pracid, oaid
         FROM oa_api_tokens
         WHERE token = ? AND revoked = 0
           AND (expires_at IS NULL OR expires_at > NOW())
         LIMIT 1"
    );
    $stmt->bind_param('s', $incoming);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // Validate token exists, matches oaid (timing-safe comparison on token string)
    if (!$row || !hash_equals($row['token'], $incoming) || intval($row['oaid']) !== $oaid) {
        jsonError('Unauthorized', 401);
    }

    // Update last_used timestamp
    $upd = $dbsvr->prepare("UPDATE oa_api_tokens SET last_used = NOW() WHERE id = ? LIMIT 1");
    $upd->bind_param('i', $row['id']);
    $upd->execute();
    $upd->close();

    return [
        'tokenid' => intval($row['id']),
        'pracid'  => intval($row['pracid']),
        'oaid'    => intval($row['oaid']),
    ];
}

// ── 9. Parse JSON request body ────────────────────────────────────────────────
function getBody(): array {
    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    return is_array($body) ? $body : [];
}
