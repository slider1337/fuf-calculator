<?php
declare(strict_types=1);
// Report only technical references. Never output the payload, member data or credentials.
$path = getenv('DB_PATH');
if (!$path || !is_file($path)) {
    fwrite(STDERR, "Bestehende Calculator-Datenbank fehlt.\n");
    exit(1);
}
$db = new PDO('sqlite:' . $path, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
]);
/** @return array<int,mixed> */
function handoverRows(PDO $db, string $sql): array
{
    $query = $db->prepare($sql);
    $query->execute();
    return array_values($query->fetchAll(PDO::FETCH_ASSOC));
}
$db->beginTransaction();
$jobs = [];
foreach (['participation_jobs', 'sync_jobs', 'term_update_jobs'] as $table) {
    // resolveUnknown() records the operator's final decision as a conflict.
    $unresolved = $table === 'term_update_jobs'
        ? " AND NOT (status='conflict' AND error_code IS 'term_update_resolved' AND completed_at IS NOT NULL)"
        : '';
    $jobs[$table] = handoverRows($db, "SELECT id, trip_id, status FROM $table
        WHERE status <> 'succeeded'$unresolved
        ORDER BY trip_id,id");
}
$links = handoverRows($db, 'SELECT trip_id,external_id FROM external_event_links ORDER BY trip_id');
$people = handoverRows($db, "SELECT r.trip_id,p.registration_id,p.id AS person_id,p.external_reference
    FROM registration_participants p JOIN registrations r ON r.id=p.registration_id
    WHERE p.external_reference IS NOT NULL AND p.external_reference <> ''
    ORDER BY r.trip_id,p.registration_id,p.id");
$db->commit();
$open = array_sum(array_map('count', $jobs));
echo json_encode(['openCount' => $open, 'jobs' => $jobs, 'eventLinks' => $links,
    'participationLinks' => $people], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
if ($open > 0) {
    foreach ($jobs as $table => $rows) {
        fprintf(STDERR, "%s: %d offene Aufträge\n", $table, count($rows));
    }
}
exit($open === 0 ? 0 : 2);
