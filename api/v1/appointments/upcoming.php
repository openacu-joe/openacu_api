<?php
// GET /api/v1/appointments/upcoming?month=2026-05
// Returns a per-date summary (date + appointment count) for the authenticated practitioner
// for every day in the requested calendar month that has at least one non-cancelled appointment.
// ?month defaults to the clinic's current month if omitted.
// Timezone is set to the clinic's timezone by connectAccountDb().
//
// Success: { "ok": true, "data": { "month": "2026-05", "from": "2026-05-01", "to": "2026-05-31",
//            "dates": [ { "date": "2026-05-03", "count": 2 }, ... ] } }
//
// Use GET /api/v1/appointments/today?date=YYYY-MM-DD to fetch full appointment details
// for any specific date returned here.

require_once __DIR__ . '/../_include/api_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError('Method not allowed', 405);
}

$account  = resolveAccount($dbsvr);
$dbclinic = connectAccountDb($account);   // also sets PHP + MySQL timezone to clinic TZ
$auth     = requireAuth($dbsvr, $account['oaid']);

$pracid = $auth['pracid'];

// Resolve ?month=YYYY-MM — default to clinic-local current month
if (!empty($_GET['month'])) {
    $parsed = DateTimeImmutable::createFromFormat('Y-m', $_GET['month']);
    // createFromFormat sets day to 1 and time to 00:00:00; verify round-trip to catch garbage input
    if (!$parsed || $parsed->format('Y-m') !== $_GET['month']) {
        jsonError('Invalid month format — use YYYY-MM', 400);
    }
    $monthDT = $parsed;
} else {
    $monthDT = new DateTimeImmutable('first day of this month');
}

$month = $monthDT->format('Y-m');
$from  = $monthDT->format('Y-m-01');
$to    = $monthDT->format('Y-m-t');   // 't' = last day of the month

$start = $from . ' 00:00:00';
$end   = $to   . ' 23:59:59';

$stmt = $dbclinic->prepare(
    "SELECT
        DATE(a.start_time) AS appt_date,
        COUNT(*)           AS count
     FROM oa_appointments AS a
     WHERE a.pracid     = ?
       AND a.cancelled  = 0
       AND a.start_time BETWEEN ? AND ?
     GROUP BY DATE(a.start_time)
     ORDER BY appt_date ASC"
);
$stmt->bind_param('iss', $pracid, $start, $end);
$stmt->execute();
$result = $stmt->get_result();
$stmt->close();

$dates = [];
while ($row = $result->fetch_assoc()) {
    $dates[] = [
        'date'  => $row['appt_date'],
        'count' => intval($row['count']),
    ];
}

jsonOK([
    'month' => $month,
    'from'  => $from,
    'to'    => $to,
    'dates' => $dates,
]);
