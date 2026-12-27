<?php
require __DIR__ . '/../../db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$body = read_json_body();
$token = $body['token'] ?? null;
$locations = $body['locations'] ?? [];

$admin = require_token($pdo, $token, 'admin');
if (!$admin) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please sign in again.']);
    exit;
}

if (!is_array($locations) || count($locations) === 0) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'No locations provided.']);
    exit;
}

$cleanLocations = [];
foreach ($locations as $loc) {
    $id = isset($loc['id']) ? (int) $loc['id'] : 0;
    $name = trim((string) ($loc['name'] ?? ''));
    $location = trim((string) ($loc['location'] ?? ''));
    $vehicleType = isset($loc['vehicle_type']) ? strtolower(trim((string) $loc['vehicle_type'])) : null;

    if ($id < 1) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Invalid zone ID.']);
        exit;
    }
    if ($name === '') {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Location name cannot be empty.']);
        exit;
    }
    if ($vehicleType !== null && !in_array($vehicleType, ['both', 'two_wheeler', 'four_wheeler'], true)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => "Invalid vehicle type for \"{$name}\"."]);
        exit;
    }
    $nameLen = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
    $locLen = function_exists('mb_strlen') ? mb_strlen($location) : strlen($location);

    if ($nameLen > 100) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => "Name for zone #{$id} must be 100 characters or fewer."]);
        exit;
    }
    if ($locLen > 150) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => "Address/location for \"{$name}\" must be 150 characters or fewer."]);
        exit;
    }

    $cleanLocations[] = [
        'id'           => $id,
        'name'         => $name,
        'location'     => $location !== '' ? $location : null,
        'vehicle_type' => $vehicleType,
    ];
}

try {
    $pdo->beginTransaction();

    $checkStmt = $pdo->prepare('SELECT zone_id, vehicle_type FROM zones WHERE zone_id = ?');
    $updateStmt = $pdo->prepare('UPDATE zones SET zone_name = ?, location = ?, vehicle_type = ? WHERE zone_id = ?');

    foreach ($cleanLocations as $loc) {
        $checkStmt->execute([$loc['id']]);
        $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => "Zone #{$loc['id']} not found."]);
            exit;
        }
        $nextType = $loc['vehicle_type'] ?? ($existing['vehicle_type'] ?: 'both');
        $updateStmt->execute([$loc['name'], $loc['location'], $nextType, $loc['id']]);
        if ($nextType !== ($existing['vehicle_type'] ?: 'both')) {
            sync_zone_slot_vehicle_types($pdo, $loc['id'], $nextType);
        }
    }

    $pdo->commit();

    $rows = $pdo->query(
        "SELECT z.zone_id AS id, z.zone_name AS name, z.location AS location, z.vehicle_type AS vehicleType,
                z.total_slots AS totalSlots,
                SUM(CASE WHEN s.status = 'free' THEN 1 ELSE 0 END) AS freeSlots,
                SUM(CASE WHEN s.vehicle_type = 'two_wheeler' THEN 1 ELSE 0 END) AS twoWheelerTotal,
                SUM(CASE WHEN s.vehicle_type = 'two_wheeler' AND s.status = 'free' THEN 1 ELSE 0 END) AS twoWheelerFree,
                SUM(CASE WHEN s.vehicle_type = 'four_wheeler' THEN 1 ELSE 0 END) AS fourWheelerTotal,
                SUM(CASE WHEN s.vehicle_type = 'four_wheeler' AND s.status = 'free' THEN 1 ELSE 0 END) AS fourWheelerFree
         FROM zones z
         LEFT JOIN slots s ON s.zone_id = z.zone_id
         GROUP BY z.zone_id, z.zone_name, z.location, z.vehicle_type, z.total_slots
         ORDER BY z.zone_id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$row) {
        $row['id'] = (int) $row['id'];
        $row['vehicleType'] = $row['vehicleType'] ?: 'both';
        $row['totalSlots'] = (int) $row['totalSlots'];
        $row['freeSlots'] = (int) $row['freeSlots'];
        $row['twoWheelerTotal'] = (int) $row['twoWheelerTotal'];
        $row['twoWheelerFree'] = (int) $row['twoWheelerFree'];
        $row['fourWheelerTotal'] = (int) $row['fourWheelerTotal'];
        $row['fourWheelerFree'] = (int) $row['fourWheelerFree'];
    }

    echo json_encode([
        'success' => true,
        'message' => 'Locations updated.',
        'locations' => $rows,
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not update locations.']);
}
