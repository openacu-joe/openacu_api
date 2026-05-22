<?php
// GET /api/v1/appointments/upcoming?days=14
// Returns non-cancelled appointments for the authenticated practitioner
// starting tomorrow through the requested number of days (default 14, max 90).
// Timezone is set to the clinic's timezone by connectAccountDb().
//
// Success: { "ok": true, "data": { "from": "2026-05-23", "to": "2026-06-05", "days": 14, "appointments": [...] } }

require_once __DIR__ . '/../_include/api_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError('Method not allowed', 405);
}

$account  = resolveAccount($dbsvr);
$dbclinic = connectAccountDb($account);   // also sets PHP + MySQL timezone to clinic TZ
$auth     = requireAuth($dbsvr, $account['oaid']);

$pracid = $auth['pracid'];

// Validate ?days param (default 14, clamped to 1–90)
$days = intval($_GET['days'] ?? 14);
if ($days < 1)  $days = 1;
if ($days > 90) $days = 90;

// Date range: tomorrow through tomorrow + (days - 1)
$from = date('Y-m-d', strtotime('+1 day'));   // PHP is now in clinic TZ
$to   = date('Y-m-d', strtotime('+' . $days . ' days'));

$start = $from . ' 00:00:00';
$end   = $to   . ' 23:59:59';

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
        a.notes,
        a.made_from,
        a.telehealth_url,
        a.locationid,
        l.name AS location_name
     FROM oa_appointments AS a
     LEFT JOIN oa_locations AS l ON l.id = a.locationid
     WHERE a.pracid     = ?
       AND a.cancelled  = 0
       AND a.start_time BETWEEN ? AND ?
     ORDER BY a.start_time ASC"
);
$stmt->bind_param('iss', $pracid, $start, $end);
$stmt->execute();
$result = $stmt->get_result();
$stmt->close();

$clinicTz     = new DateTimeZone(date_default_timezone_get());
$appointments = [];

while ($row = $result->fetch_assoc()) {
    $startDT = new DateTime($row['start_time'], $clinicTz);
    $endDT   = clone $startDT;
    $endDT->modify('+' . intval($row['duration']) . ' minutes');

    $telehealth_url = $row['telehealth_url'] ?? '';

    $appointments[] = [
        'id'             => intval($row['id']),
        'patient_name'   => stripslashes($row['patient_name'] ?? ''),
        'patientid'      => intval($row['patientid']),
        'prac_name'      => stripslashes($row['prac_name'] ?? ''),
        'pracid'         => intval($row['pracid']),
        'start_time'     => $startDT->format(DateTime::ATOM),
        'end_time'       => $endDT->format(DateTime::ATOM),
        'duration'       => intval($row['duration']),
        'location_name'  => stripslashes($row['location_name'] ?? ''),
        'locationid'     => intval($row['locationid']),
        'checked'        => intval($row['checked']),
        'notes'          => stripslashes($row['notes'] ?? ''),
        'is_telehealth'  => (strlen($telehealth_url) > 4) ? 1 : 0,
        'telehealth_url' => $telehealth_url,
        'made_from'      => intval($row['made_from']),   // 0 = admin, 1 = patient self-scheduled
    ];
}

jsonOK([
    'from'         => $from,
    'to'           => $to,
    'days'         => $days,
    'appointments' => $appointments,
]);
