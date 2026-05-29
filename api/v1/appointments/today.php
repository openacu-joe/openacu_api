<?php
// GET /api/v1/appointments/today?date=YYYY-MM-DD
// Returns full appointment details for the authenticated practitioner on the requested date.
// ?date defaults to the clinic's current date if omitted.
// Timezone is set to the clinic's timezone by connectAccountDb().
//
// Success: { "ok": true, "data": { "date": "2026-05-26", "appointments": [ ... ] } }

require_once __DIR__ . '/../_include/api_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError('Method not allowed', 405);
}

$account  = resolveAccount();
$dbclinic = connectAccountDb($account);   // also sets PHP + MySQL timezone to clinic TZ
$auth     = requireAuth($dbsvr, $account['oaid']);

$pracid = $auth['pracid'];

// Resolve requested date — default to clinic-local today
if (!empty($_GET['date'])) {
    $parsed = DateTimeImmutable::createFromFormat('Y-m-d', $_GET['date']);
    if (!$parsed || $parsed->format('Y-m-d') !== $_GET['date']) {
        jsonError('Invalid date format — use YYYY-MM-DD', 400);
    }
    $requestedDate = $parsed->format('Y-m-d');
} else {
    $requestedDate = date('Y-m-d');   // PHP is now in clinic TZ
}

$start = $requestedDate . ' 00:00:00';
$end   = $requestedDate . ' 23:59:59';

$stmt = $dbclinic->prepare(
    "SELECT
        a.id,
        a.patientid,
        a.pracid,
        a.prac_name,
        a.start_time,
        a.duration,
        a.checked,
        a.zhr_approved,
        a.notes,
        a.made_from,
        a.telehealth_url,
        a.locationid,
        l.name            AS location_name,
        p.first_name,
        p.last_name,
        (SELECT datemodified FROM oa_ehrs WHERE apptid = a.id LIMIT 1) AS ehr_datemodified
     FROM oa_appointments AS a
     LEFT JOIN oa_locations AS l ON l.id = a.locationid
     LEFT JOIN oa_patients  AS p ON p.id = a.patientid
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

    $hasEhr           = ($row['ehr_datemodified'] !== null);
    $ehr_status       = $hasEhr ? (intval($row['zhr_approved']) ? 2 : 1) : 0;
    $ehr_datemodified = $hasEhr
        ? (new DateTime($row['ehr_datemodified'], $clinicTz))->format(DateTime::ATOM)
        : null;

    $firstName    = stripslashes($row['first_name'] ?? '');
    $lastName     = stripslashes($row['last_name']  ?? '');
    $patientName  = (strlen($firstName) > 0 ? strtoupper($firstName[0]) . '. ' : '') . $lastName;

    $appointments[] = [
        'id'             => intval($row['id']),
        'patient_name'   => $patientName,
        'patientid'      => intval($row['patientid']),
        'prac_name'      => stripslashes($row['prac_name'] ?? ''),
        'pracid'         => intval($row['pracid']),
        'start_time'     => $startDT->format(DateTime::ATOM),
        'end_time'       => $endDT->format(DateTime::ATOM),
        'duration'       => intval($row['duration']),
        'location_name'  => stripslashes($row['location_name'] ?? ''),
        'locationid'     => intval($row['locationid']),
        'checked'           => intval($row['checked']),
        'ehr_status'        => $ehr_status,
        'ehr_datemodified'  => $ehr_datemodified,
        'notes'             => stripslashes($row['notes'] ?? ''),
        'is_telehealth'  => (strlen($telehealth_url) > 4) ? 1 : 0,
        'telehealth_url' => $telehealth_url,
        'made_from'      => intval($row['made_from']),   // 0 = admin, 1 = patient self-scheduled
    ];
}

jsonOK([
    'date'         => $requestedDate,
    'appointments' => $appointments,
]);
