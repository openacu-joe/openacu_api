<?php
// POST /api/v1/auth/account
// Step 1 of 2-step login: validate the clinic account name.
// No X-OA-Account header required. No auth required.
//
// Request body:  { "account": "myclinic" }
// Success:       { "ok": true, "data": { "account": "myclinic", "clinic_name": "My Clinic" } }
// Failure:       { "ok": false, "error": "Account not found", "code": 404 }

require_once __DIR__ . '/../_include/api_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed', 405);
}

$body    = getBody();
$account = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($body['account'] ?? '')));

if (strlen($account) < 2 || strlen($account) > 30) {
    jsonError('Invalid account name', 400);
}

rateLimit($dbsvr, 'auth_account');

$stmt = $dbsvr->prepare(
    "SELECT id, name, active, dead FROM oa_account WHERE accname = ? LIMIT 1"
);
$stmt->bind_param('s', $account);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row || intval($row['active']) !== 1 || intval($row['dead']) === 1) {
    jsonError('Account not found', 404);
}

jsonOK([
    'account'     => $account,
    'clinic_name' => stripslashes($row['name']),
]);
