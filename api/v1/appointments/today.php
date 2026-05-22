<?php
// GET /api/v1/appointments/today
// Returns all non-cancelled appointments for the authenticated practitioner today.
// Timezone is set to the clinic's timezone by connectAccountDb().
//
// Success: { "ok": true, "data": { "date": "2026-05-22", "appointments": [ ... ] } }

require_once __DIR__ . '/../_include/api_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError('Method not allowed', 405);
}

$account  = resolveAccount($dbsvr);
$dbclinic = connectAccountDb($account);   // also sets PHP + MySQL timezone to clinic TZ
$auth     = requireAuth($dbsvr, $account['oaid']);

$pracid = $auth['pracid'];

// Clinic-local today boundaries
$today      = date('Y-m-d');         // PHP is now in clinic TZ
$start      = $today . ' 00:00:00';
$end        = $today . ' 23:59:59';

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

$clinicTz    = new DateTimeZone(date_default_timezone_get());
$appointments = [];

while ($row = $result->fetch_assoc()) {
    $startDT = new DateTime($row['start_time'], $clinicTz);
    $endDT   = clone $startDT;
    $endDT->modify('+' . intval($row['duration']) . ' minutes');

    $telehealth_url = $row['telehealth_url'] ?? '';

    $appointments[] = [
        'id'            => intval($row['id']),
        'patient_name'  => stripslashes($row['patient_name'] ?? ''),
        'patientid'     => intval($row['patientid']),
        'prac_name'     => stripslashes($row['prac_name'] ?? ''),
        'pracid'        => intval($row['pracid']),
        'start_time'    => $startDT->format(DateTime::ATOM),
        'end_time'      => $endDT->format(DateTime::ATOM),
        'duration'      => intval($row['duration']),
        'location_name' => stripslashes($row['location_name'] ?? ''),
        'locationid'    => intval($row['locationid']),
        'checked'       => intval($row['checked']),
        'notes'         => stripslashes($row['notes'] ?? ''),
        'is_telehealth' => (strlen($telehealth_url) > 4) ? 1 : 0,
        'telehealth_url' => $telehealth_url,
        'made_from'     => intval($row['made_from']),   // 0 = admin, 1 = patient self-scheduled
    ];
}

jsonOK([
    'date'         => $today,
    'appointments' => $appointments,
]);
