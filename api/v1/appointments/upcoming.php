<?php
// GET /api/v1/appointments/upcoming?days=14
// Returns a per-date summary (date + appointment count) for the authenticated practitioner,
// starting tomorrow through the requested number of days (default 14, max 90).
// Timezone is set to the clinic's timezone by connectAccountDb().
//
// Success: { "ok": true, "data": { "from": "2026-05-27", "to": "2026-06-09", "days": 14,
//            "dates": [ { "date": "2026-05-28", "count": 3 }, ... ] } }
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
    'from'  => $from,
    'to'    => $to,
    'days'  => $days,
    'dates' => $dates,
]);
