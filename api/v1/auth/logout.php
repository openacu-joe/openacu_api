<?php
// POST /api/v1/auth/logout
// Revokes the caller's bearer token. Requires Authorization header + X-OA-Account.
//
// Success: { "ok": true, "data": { "message": "Logged out" } }

require_once __DIR__ . '/../_include/api_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed', 405);
}

$account = resolveAccount($dbsvr);
$auth    = requireAuth($dbsvr, $account['oaid']);

$stmt = $dbsvr->prepare(
    "UPDATE oa_api_tokens SET revoked = 1 WHERE id = ? AND oaid = ? LIMIT 1"
);
$stmt->bind_param('ii', $auth['tokenid'], $account['oaid']);
$stmt->execute();
$stmt->close();

jsonOK(['message' => 'Logged out']);
