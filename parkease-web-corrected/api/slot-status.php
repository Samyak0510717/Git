<?php
// api/slot-status.php
// Returns every slot for a zone with its live status, vehicle_type, and active expiry time.
// GET /api/slot-status.php?zone_id=1

require __DIR__ . '/../db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$zone_id = isset($_GET['zone_id']) ? (int) $_GET['zone_id'] : 0;

if ($zone_id < 1) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'zone_id is required.']);
    exit;
}

$stmt = $pdo->prepare("SELECT zone_id, zone_name, location, vehicle_type, total_slots FROM zones WHERE zone_id = ?");
$stmt->execute([$zone_id]);
$zone = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$zone) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Zone not found.']);
    exit;
}

$stmt = $pdo->prepare(
    "SELECT s.slot_id,
            s.vehicle_type,
            s.status,
            (
                SELECT b.end_time
                FROM bookings b
                WHERE b.slot_id = s.slot_id
                  AND b.status = 'active'
                  AND b.end_time > NOW()
                ORDER BY b.booking_id DESC
                LIMIT 1
            ) AS reserved_until
     FROM slots s
     WHERE s.zone_id = ?
     ORDER BY s.slot_id ASC"
);
$stmt->execute([$zone_id]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$slots = [];
$num   = 1;
foreach ($rows as $row) {
    $slots[] = [
        'slot_number'    => $num,
        'slot_id'        => (int) $row['slot_id'],
        'vehicle_type'   => $row['vehicle_type'] ?: 'four_wheeler',
        'status'         => $row['status'],
        'reserved_until' => $row['reserved_until'] ?: null,
    ];
    $num++;
}

echo json_encode([
    'zone_id'      => (int) $zone['zone_id'],
    'zone_name'    => $zone['zone_name'],
    'location'     => $zone['location'],
    'vehicle_type' => $zone['vehicle_type'] ?: 'both',
    'total_slots'  => (int) $zone['total_slots'],
    'slots'        => $slots,
]);
