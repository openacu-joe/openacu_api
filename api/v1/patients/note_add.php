<?php
// POST /api/v1/patients/note_add
// Add a patient note (not an appointment note). Notes are AES-encrypted at rest.
// Requires Authorization header + X-OA-Account.
//
// Request body:  { "patientid": 123, "note": "...", "private": 0|1 }
// Success:       { "ok": true, "data": { "id": 456, "note": "...", "username": "...",
//                                        "private": 0, "created_at": "..." } }

require_once __DIR__ . '/../_include/api_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed', 405);
}

$account  = resolveAccount();
$dbclinic = connectAccountDb($account);
$auth     = requireAuth($dbsvr, $account['oaid']);

$body = getBody();

$patientid = intval($body['patientid'] ?? 0);
$note      = trim($body['note'] ?? '');
$private   = intval($body['private'] ?? 0) === 1 ? 1 : 0;

// Leading ! marks the note private (mirrors the web app convention); strip it from the text
if (strlen($note) > 0 && $note[0] === '!') {
    $private = 1;
    $note    = ltrim(substr($note, 1));
}

if ($patientid < 1) {
    jsonError('Invalid patientid', 400);
}
if (strlen($note) < 2) {
    jsonError('Note is too short', 400);
}

// Look up the practitioner's display name for the username field
$ustmt = $dbclinic->prepare("SELECT name FROM oa_users WHERE id = ? AND active = 1 LIMIT 1");
$ustmt->bind_param('i', $auth['pracid']);
$ustmt->execute();
$urow = $ustmt->get_result()->fetch_assoc();
$ustmt->close();

if (!$urow) {
    jsonError('Practitioner not found', 403);
}

$username  = stripslashes($urow['name']);
$notecry   = cryptString(addslashes($note), 1);

$stmt = $dbclinic->prepare(
    "INSERT INTO notes (xid, reltable, active, note, username, userid, source, private, creationtime)
     VALUES (?, 'oa_patients', 1, ?, ?, ?, 'app', ?, NOW())"
);
$stmt->bind_param('issii', $patientid, $notecry, $username, $auth['pracid'], $private);
$stmt->execute();
$newid = $dbclinic->insert_id;
$stmt->close();

jsonOK([
    'id'         => $newid,
    'note'       => $note,
    'username'   => $username,
    'private'    => $private,
    'created_at' => date('Y-m-d h:i A'),
]);
