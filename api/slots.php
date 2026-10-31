<?php
// api/slots.php
// Returns available and occupied slots for a given zone with labels (A1, A2...)
// GET /api/slots.php?zone_id=1

require_once __DIR__ . '/../db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$zoneId = isset($_GET['zone_id']) ? (int) $_GET['zone_id'] : 0;
if ($zoneId < 1) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'zone_id parameter is required.']);
    exit;
}

// Fetch zone info
$stmt = $pdo->prepare("SELECT zone_id, zone_name FROM zones WHERE zone_id = ?");
$stmt->execute([$zoneId]);
$zone = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$zone) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Zone not found.']);
    exit;
}

// Fetch slots for this zone
$stmt = $pdo->prepare("SELECT slot_id, status FROM slots WHERE zone_id = ? ORDER BY slot_id ASC");
$stmt->execute([$zoneId]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Map zone_id to prefix letter (Zone 1 -> A, Zone 2 -> B, Zone 3 -> C, etc.)
$letterIndex = (($zoneId - 1) % 26) + 65;
$prefix = chr($letterIndex);

$slots = [];
$num = 1;
foreach ($rows as $row) {
    $label = $prefix . $num;
    $slots[] = [
        'id'          => (int) $row['slot_id'],
        'slot_id'     => (int) $row['slot_id'],
        'label'       => $label,
        'slot_number' => $num,
        'status'      => strtolower($row['status']), // 'free', 'reserved', 'occupied'
    ];
    $num++;
}

echo json_encode($slots);
