<?php
// Shared MySQL connection. Configure these values as environment variables;
// never commit a real database password into this file.

header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Asia/Kathmandu');

// For local PHP runs, load a project .env file when one exists. Hosted
// environments should provide the same values through their environment
// settings instead of uploading a .env file.
function load_local_env($path) {
    if (!is_readable($path)) {
        return;
    }

    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || strpos($line, '=') === false) {
            continue;
        }

        [$name, $value] = explode('=', $line, 2);
        $name = trim($name);
        $value = trim($value);
        if ($name !== '' && getenv($name) === false) {
            putenv($name . '=' . trim($value, "\"'"));
        }
    }
}

load_local_env(__DIR__ . '/.env');

$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('DB_PORT') ?: '3306';
$dbName = getenv('DB_NAME') ?: 'parkease';
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS') ?: '';

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    // Keep credentials and internal connection details out of the response.
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection failed.']);
    exit;
}

// Reads and decodes a JSON request body into an assoc array.
function read_json_body() {
    $raw = file_get_contents('php://input');
    return json_decode($raw, true) ?: [];
}

// Verifies a bearer-style token exists on the request and maps it back to
// a user. A real production system should use signed tokens (e.g. JWT)
// with expiry, rather than a raw session lookup like this.
function require_token($pdo, $token, $role = null) {
    if (!$token) return null;
    $sql = "SELECT * FROM users WHERE session_token = ?";
    if ($role) $sql .= " AND role = " . $pdo->quote($role);
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$token]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Normalizes a driver's vehicle plate number for display and duplicate checks.
function normalize_vehicle_number($raw) {
    $display = strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) $raw)));
    $key = (string) preg_replace('/[^A-Z0-9]/', '', $display);
    $valid = strlen($key) >= 4 && strlen($key) <= 25 && strlen($display) <= 30 && preg_match('/\d/', $key) && preg_match('/[A-Z]/', $key);
    return [
        'display' => $display,
        'key'     => $key,
        'valid'   => (bool) $valid,
    ];
}

function vehicle_type_label($type) {
    switch ($type) {
        case 'two_wheeler':  return 'Two-Wheeler';
        case 'four_wheeler': return 'Four-Wheeler';
        case 'both':         return 'Both (2W & 4W)';
        default:             return ucfirst(str_replace('_', ' ', (string) $type));
    }
}

// Automatically expires bookings past their end_time and frees their slots.
// Ensures a 1-hour reservation re-opens immediately after 1 hour without needing a cron job.
function release_expired_bookings(PDO $pdo) {
    try {
        $pdo->exec(
            "UPDATE bookings
             SET status = 'completed'
             WHERE status = 'active' AND end_time <= NOW()"
        );
        $pdo->exec(
            "UPDATE slots s
             SET s.status = 'free'
             WHERE s.status IN ('reserved', 'occupied')
               AND EXISTS (
                   SELECT 1 FROM bookings b
                   WHERE b.slot_id = s.slot_id
                     AND b.status = 'completed'
                     AND b.end_time <= NOW()
               )
               AND NOT EXISTS (
                   SELECT 1 FROM bookings b2
                   WHERE b2.slot_id = s.slot_id
                     AND b2.status = 'active'
                     AND b2.end_time > NOW()
               )"
        );
    } catch (Throwable $e) {
        error_log('release_expired_bookings failed: ' . $e->getMessage());
    }
}

// Syncs slot vehicle_type allocation when a zone's vehicle_type setting changes.
function sync_zone_slot_vehicle_types(PDO $pdo, int $zoneId, string $zoneVehicleType) {
    if ($zoneVehicleType === 'two_wheeler' || $zoneVehicleType === 'four_wheeler') {
        $stmt = $pdo->prepare('UPDATE slots SET vehicle_type = ? WHERE zone_id = ?');
        $stmt->execute([$zoneVehicleType, $zoneId]);
    } else {
        // Mixed zone: first half two-wheeler, second half four-wheeler
        $stmt = $pdo->prepare('SELECT slot_id FROM slots WHERE zone_id = ? ORDER BY slot_id ASC');
        $stmt->execute([$zoneId]);
        $slotIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $split = (int) ceil(count($slotIds) / 2);
        $upd = $pdo->prepare('UPDATE slots SET vehicle_type = ? WHERE slot_id = ?');
        foreach ($slotIds as $idx => $sid) {
            $type = ($idx < $split) ? 'two_wheeler' : 'four_wheeler';
            $upd->execute([$type, (int) $sid]);
        }
    }
}

release_expired_bookings($pdo);
