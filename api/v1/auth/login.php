<?php
// POST /api/v1/auth/login
// Step 2 of 2-step login: verify username + password, return bearer token.
// Requires X-OA-Account header (account was validated in step 1).
// No Authorization header required.
//
// Request body:  { "username": "jsmith", "password": "secret" }
// Success:       { "ok": true, "data": { "token": "...", "pracid": 3, "prac_name": "...",
//                                        "level": 1, "account": "myclinic", "clinic_name": "..." } }

require_once __DIR__ . '/../_include/api_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed', 405);
}

$body = getBody();

// Sanitize inputs — match existing app's field length limits
$username = substr(trim($body['username'] ?? ''), 0, 60);
$password = substr(trim($body['password'] ?? ''), 0, 72); // bcrypt max effective length

if (strlen($username) < 3) {
    jsonError('Username is required', 400);
}
if (strlen($password) < 6) {
    jsonError('Password is required', 400);
}

// Resolve account → connect to correct master + account DB
// (sets global $dbsvr — must happen before rateLimit)
$account    = resolveAccount();
$dbsvr_acc  = connectAccountDb($account);

rateLimit($dbsvr, 'auth_login');

// Look up user — prepared statement, no string interpolation
$stmt = $dbsvr_acc->prepare(
    "SELECT id, p, name, level FROM oa_users WHERE u = ? AND active = 1 LIMIT 1"
);
$stmt->bind_param('s', $username);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Verify password with bcrypt (same as existing app's password_verify pattern)
if (!$row || !password_verify($password, $row['p'])) {
    // Generic message — don't reveal whether username or password was wrong
    jsonError('Invalid username or password', 401);
}

$pracid    = intval($row['id']);
$prac_name = stripslashes($row['name']);
$level     = intval($row['level']);

// Generate and store opaque bearer token
$token = bin2hex(random_bytes(32)); // 64 hex chars

$ins = $dbsvr->prepare(
    "INSERT INTO oa_api_tokens (oaid, pracid, token, created_at) VALUES (?, ?, ?, NOW())"
);
$ins->bind_param('iis', $account['oaid'], $pracid, $token);
$ins->execute();
$ins->close();

jsonOK([
    'token'       => $token,
    'pracid'      => $pracid,
    'prac_name'   => $prac_name,
    'level'       => $level,
    'account'     => ($account['sandbox'] ? '#' : '') . $account['accname'],
    'clinic_name' => $account['name'],
]);
