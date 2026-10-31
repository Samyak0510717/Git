<?php
// api/slot-status.php
// Returns every slot for a zone with its live status.
//
// GET /api/slot-status.php?zone_id=1
//
// Response:
// {
//   "zone_id": 1,
//   "zone_name": "New Road",
//   "total_slots": 40,
//   "slots": [
//     { "slot_number": 1, "slot_id": 1, "status": "free" },
//     ...
//   ]
// }

require __DIR__ . '/../db.php';

// Only allow GET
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

// Fetch zone info
$stmt = $pdo->prepare("SELECT zone_id, zone_name, total_slots FROM zones WHERE zone_id = ?");
$stmt->execute([$zone_id]);
$zone = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$zone) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Zone not found.']);
    exit;
}

// Fetch all slots for this zone, ordered by slot_id so the row number
// within the zone acts as the slot number (1-based).
$stmt = $pdo->prepare(
    "SELECT slot_id, status
       FROM slots
      WHERE zone_id = ?
      ORDER BY slot_id ASC"
);
$stmt->execute([$zone_id]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Build response with 1-based slot numbers
$slots = [];
$num   = 1;
foreach ($rows as $row) {
    $slots[] = [
        'slot_number' => $num,
        'slot_id'     => (int) $row['slot_id'],
        'status'      => $row['status'],   // "free" | "reserved" | "occupied"
    ];
    $num++;
}

echo json_encode([
    'zone_id'     => (int) $zone['zone_id'],
    'zone_name'   => $zone['zone_name'],
    'total_slots' => (int) $zone['total_slots'],
    'slots'       => $slots,
]);
