<?php
// GET /api/v1/appointments/details?id=<apptid>
// Returns full detail for a single appointment owned by the authenticated practitioner:
//   - Appointment fields (service, location, check-in status, telehealth)
//   - Appointment note (plain text, from oa_appointments.notes)
//   - Patient notes (from `notes` table — AES-encrypted, decrypted here)
//   - Payment summary with line items (from oa_appt_invoices / oa_appt_inv_items),
//     or null when no invoice exists yet
//
// The pracid guard in the WHERE clause prevents accessing another practitioner's appointment.
//
// Success: { "ok": true, "data": { "id": 441, "patient_name": "...", ..., "payment": {...}|null } }
// Error:   { "ok": false, "error": "Appointment not found", "code": 404 }

require_once __DIR__ . '/../_include/api_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError('Method not allowed', 405);
}

$account  = resolveAccount();
$dbclinic = connectAccountDb($account);   // also sets PHP + MySQL timezone to clinic TZ
$auth     = requireAuth($dbsvr, $account['oaid']);

$pracid = $auth['pracid'];

// Validate ?id param
$apptid = intval($_GET['id'] ?? 0);
if ($apptid < 1) {
    jsonError('Missing or invalid appointment id', 400);
}

// ── 1. Appointment ────────────────────────────────────────────────────────────
// Joins: location name + service name (via oa_services_to_block).
// pracid guard ensures only the owning practitioner can pull this detail.
$stmt = $dbclinic->prepare(
    "SELECT
        a.id,
        a.patientid,
        a.patient_name,
        a.pracid,
        a.prac_name,
        a.start_time,
        a.duration,
        a.checked,
        a.has_transaction,
        a.zhr_approved,
        a.notes           AS appt_note,
        a.made_from,
        a.telehealth_url,
        a.locationid,
        a.serviceid,
        l.name            AS location_name,
        s.service_name
     FROM oa_appointments        AS a
     LEFT JOIN oa_locations      AS l ON l.id = a.locationid
     LEFT JOIN oa_services_to_block AS s ON s.id = a.serviceid
     WHERE a.id       = ?
       AND a.pracid   = ?
       AND a.cancelled = 0
     LIMIT 1"
);
$stmt->bind_param('ii', $apptid, $pracid);
$stmt->execute();
$appt = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$appt) {
    jsonError('Appointment not found', 404);
}

$clinicTz  = new DateTimeZone(date_default_timezone_get());
$startDT   = new DateTime($appt['start_time'], $clinicTz);
$endDT     = clone $startDT;
$endDT->modify('+' . intval($appt['duration']) . ' minutes');
$patientid = intval($appt['patientid']);

$telehealth_url = $appt['telehealth_url'] ?? '';

// ── 2. EHR status ─────────────────────────────────────────────────────────────
$estmt = $dbclinic->prepare(
    "SELECT datemodified FROM oa_ehrs WHERE apptid = ? LIMIT 1"
);
$estmt->bind_param('i', $apptid);
$estmt->execute();
$ehr = $estmt->get_result()->fetch_assoc();
$estmt->close();

if ($ehr) {
    $ehr_status       = intval($appt['zhr_approved']) ? 2 : 1;
    $ehrDT            = new DateTime($ehr['datemodified'], $clinicTz);
    $ehr_datemodified = $ehrDT->format(DateTime::ATOM);
} else {
    $ehr_status       = 0;
    $ehr_datemodified = null;
}

// ── 3. Patient notes ──────────────────────────────────────────────────────────
// Notes are AES-encrypted in the `notes` table; cryptString() (from api_bootstrap.php)
// decrypts them. Short or corrupt values decrypt to false — return empty string instead.
// Both public and private notes are returned (private flag let the iOS client style them).
$nstmt = $dbclinic->prepare(
    "SELECT
        id,
        note,
        username,
        pinned,
        private,
        DATE_FORMAT(creationtime, '%Y-%m-%d %h:%i %p') AS created_at
     FROM notes
     WHERE xid      = ?
       AND reltable = 'oa_patients'
       AND active   = 1
     ORDER BY pinned DESC, creationtime DESC"
);
$nstmt->bind_param('i', $patientid);
$nstmt->execute();
$nresult = $nstmt->get_result();
$nstmt->close();

$patient_notes = [];
while ($row = $nresult->fetch_assoc()) {
    $raw       = stripslashes($row['note'] ?? '');
    $decrypted = (strlen($raw) > 6) ? cryptString($raw, 2) : false;

    $patient_notes[] = [
        'id'         => intval($row['id']),
        'note'       => ($decrypted !== false) ? $decrypted : '',
        'username'   => stripslashes($row['username'] ?? ''),
        'pinned'     => intval($row['pinned']),
        'private'    => intval($row['private']),
        'created_at' => $row['created_at'],
    ];
}

// ── 4. Payment ────────────────────────────────────────────────────────────────
// Fetch the active, non-refund invoice for this appointment (at most one).
// Then fetch its line items.
$payment = null;

$istmt = $dbclinic->prepare(
    "SELECT id, inv_date, inv_total, pay_method, pay_success, note
     FROM oa_appt_invoices
     WHERE apptid   = ?
       AND active   = 1
       AND refundid < 1
     ORDER BY id DESC
     LIMIT 1"
);
$istmt->bind_param('i', $apptid);
$istmt->execute();
$inv = $istmt->get_result()->fetch_assoc();
$istmt->close();

if ($inv) {
    $invoiceid = intval($inv['id']);

    // Line items
    $lstmt = $dbclinic->prepare(
        "SELECT id, line_type, description, credit, debit
         FROM oa_appt_inv_items
         WHERE invoiceid = ?
         ORDER BY id ASC"
    );
    $lstmt->bind_param('i', $invoiceid);
    $lstmt->execute();
    $lresult = $lstmt->get_result();
    $lstmt->close();

    $line_items = [];
    while ($li = $lresult->fetch_assoc()) {
        $line_items[] = [
            'id'          => intval($li['id']),
            'line_type'   => $li['line_type'],
            'description' => stripslashes($li['description'] ?? ''),
            'debit'       => floatval($li['debit']),
            'credit'      => floatval($li['credit']),
        ];
    }

    $invDT   = new DateTime($inv['inv_date'], $clinicTz);

    $payment = [
        'invoiceid'   => $invoiceid,
        'inv_date'    => $invDT->format(DateTime::ATOM),
        'inv_total'   => floatval($inv['inv_total']),
        'pay_method'  => $inv['pay_method'],
        'pay_success' => intval($inv['pay_success']),
        'note'        => stripslashes($inv['note'] ?? ''),
        'line_items'  => $line_items,
    ];
}

// ── 5. Respond ────────────────────────────────────────────────────────────────
jsonOK([
    'id'              => intval($appt['id']),
    'patient_name'    => stripslashes($appt['patient_name'] ?? ''),
    'patientid'       => $patientid,
    'prac_name'       => stripslashes($appt['prac_name'] ?? ''),
    'pracid'          => intval($appt['pracid']),
    'start_time'      => $startDT->format(DateTime::ATOM),
    'end_time'        => $endDT->format(DateTime::ATOM),
    'duration'        => intval($appt['duration']),
    'location_name'   => stripslashes($appt['location_name'] ?? ''),
    'locationid'      => intval($appt['locationid']),
    'service_name'    => stripslashes($appt['service_name'] ?? ''),
    'checked'         => intval($appt['checked']),
    'has_transaction' => intval($appt['has_transaction']),
    'made_from'       => intval($appt['made_from']),   // 0 = admin, 1 = patient self-scheduled
    'is_telehealth'   => (strlen($telehealth_url) > 4) ? 1 : 0,
    'telehealth_url'  => $telehealth_url,
    'appt_note'         => stripslashes($appt['appt_note'] ?? ''),
    'ehr_status'        => $ehr_status,
    'ehr_datemodified'  => $ehr_datemodified,
    'patient_notes'     => $patient_notes,
    'payment'         => $payment,
]);
