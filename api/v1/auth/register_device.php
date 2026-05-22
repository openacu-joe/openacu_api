<?php
// POST /api/v1/auth/device
// Register or update an APNs device token for push notifications.
// Requires Authorization header + X-OA-Account.
// iOS should call this after login and whenever the APNs token changes.
//
// Request body:  { "apns_token": "abc123...", "environment": "sandbox" }
//                environment: "sandbox" (dev/TestFlight) or "production" (App Store)
// Success:       { "ok": true, "data": { "message": "Device registered" } }

require_once __DIR__ . '/../_include/api_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed', 405);
}

$account = resolveAccount($dbsvr);
$auth    = requireAuth($dbsvr, $account['oaid']);
$body    = getBody();

$apns_token  = preg_replace('/[^a-f0-9]/i', '', trim($body['apns_token'] ?? ''));
$environment = (($body['environment'] ?? '') === 'sandbox') ? 'sandbox' : 'production';

if (strlen($apns_token) < 32 || strlen($apns_token) > 200) {
    jsonError('Invalid APNs token', 400);
}

$oaid   = $account['oaid'];
$pracid = $auth['pracid'];

// UPSERT: insert or update the timestamp if the token already exists for this prac
$stmt = $dbsvr->prepare(
    "INSERT INTO oa_device_tokens (oaid, pracid, apns_token, environment, created_at, updated_at)
     VALUES (?, ?, ?, ?, NOW(), NOW())
     ON DUPLICATE KEY UPDATE
       environment = VALUES(environment),
       updated_at  = NOW()"
);
$stmt->bind_param('iiss', $oaid, $pracid, $apns_token, $environment);
$stmt->execute();
$stmt->close();

jsonOK(['message' => 'Device registered']);
