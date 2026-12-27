<?php
require __DIR__ . '/../db.php';
require_once __DIR__ . '/../mailer.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$body = read_json_body();
$zoneId = (int) ($body['zone_id'] ?? 0);
$hours = (int) ($body['hours'] ?? 0);
$token = $body['token'] ?? null;
$requestedSlotId = (int) ($body['slot_id'] ?? $body['slot_number'] ?? 0);

// Vehicle type validation
$vehicleType = strtolower(trim((string) ($body['vehicle_type'] ?? '')));
if (!in_array($vehicleType, ['two_wheeler', 'four_wheeler'], true)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Please select a vehicle type (Two-Wheeler or Four-Wheeler).']);
    exit;
}

// Vehicle number validation & normalization
$vehicleInfo = normalize_vehicle_number($body['vehicle_number'] ?? '');
if (!$vehicleInfo['valid']) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Please enter a valid vehicle number (e.g. BA 12 PA 3456).']);
    exit;
}
$vehicleNumber = $vehicleInfo['display'];
$vehicleKey = $vehicleInfo['key'];

// Payment method — Counter / Cash settlement
$paymentMethod = !empty($body['payment_method']) ? strtolower(trim($body['payment_method'])) : 'counter';
if (!in_array($paymentMethod, ['counter', 'cash', 'qr', 'khalti'])) {
    $paymentMethod = 'counter';
}

// Gmail address for token delivery — required, must be @gmail.com
$rawSendTo = strtolower(trim((string) ($body['send_to_email'] ?? '')));
if (empty($rawSendTo)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'A Gmail address is required to receive your booking token.']);
    exit;
}
if (!filter_var($rawSendTo, FILTER_VALIDATE_EMAIL) || !preg_match('/@gmail\.com$/i', $rawSendTo)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Please enter a valid Gmail address (@gmail.com) for token delivery.']);
    exit;
}

// Price comes from the database, validated server-side.
$rateStmt = $pdo->prepare('SELECT amount FROM rates WHERE duration_hours = ?');
$rateStmt->execute([$hours]);
$amount = $rateStmt->fetchColumn();

if ($amount === false) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Invalid duration.']);
    exit;
}
$amount = (float) $amount;

$user = require_token($pdo, $token, 'driver');
if (!$user && !empty($rawSendTo)) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? AND role = 'driver' LIMIT 1");
    $stmt->execute([$rawSendTo]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
}

if (!$user) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'message' => 'Please sign in or register with your Gmail account to reserve a parking slot and receive your booking token.'
    ]);
    exit;
}

try {
    $pdo->beginTransaction();

    // Ensure expired reservations are released before duplicate & slot checks
    release_expired_bookings($pdo);

    // Block duplicate active booking for the same vehicle number
    $dupStmt = $pdo->prepare(
        "SELECT b.token, b.end_time, z.zone_name
         FROM bookings b
         JOIN slots s ON s.slot_id = b.slot_id
         JOIN zones z ON z.zone_id = s.zone_id
         WHERE b.vehicle_key = ?
           AND b.status = 'active'
           AND b.end_time > NOW()
         LIMIT 1
         FOR UPDATE"
    );
    $dupStmt->execute([$vehicleKey]);
    $existing = $dupStmt->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        $pdo->rollBack();
        $untilText = date('g:i A', strtotime($existing['end_time']));
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'message' => "Vehicle {$vehicleNumber} already has an active booking (Token {$existing['token']} at {$existing['zone_name']} until {$untilText}). You cannot book another slot until it expires or is cancelled."
        ]);
        exit;
    }

    // Re-verify the specific slot server-side with row lock (FOR UPDATE)
    if ($requestedSlotId > 0) {
        $stmt = $pdo->prepare("SELECT slot_id, status, vehicle_type FROM slots WHERE slot_id = ? AND zone_id = ? FOR UPDATE");
        $stmt->execute([$requestedSlotId, $zoneId]);
        $slot = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$slot || strtolower($slot['status']) !== 'free') {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'The selected slot is no longer available. Please select another slot.']);
            exit;
        }
        if ($slot['vehicle_type'] !== $vehicleType) {
            $pdo->rollBack();
            $expected = vehicle_type_label($slot['vehicle_type']);
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => "This slot is reserved for {$expected} parking only. Please select a matching slot."]);
            exit;
        }
    } else {
        // Fallback auto-assign matching vehicle type
        $stmt = $pdo->prepare(
            "SELECT slot_id, status, vehicle_type
             FROM slots
             WHERE zone_id = ? AND status = 'free' AND vehicle_type = ?
             LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$zoneId, $vehicleType]);
        $slot = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$slot) {
            $pdo->rollBack();
            $typeLabel = vehicle_type_label($vehicleType);
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => "No free {$typeLabel} slots left in this zone."]);
            exit;
        }
    }

    $pdo->prepare("UPDATE slots SET status = 'reserved' WHERE slot_id = ?")->execute([$slot['slot_id']]);

    $bookingToken = 'PE-' . random_int(100000, 999999);

    // Use MySQL NOW() and DATE_ADD() so start_time and end_time always match DB expiry checks
    $stmt = $pdo->prepare(
        'INSERT INTO bookings (user_id, slot_id, vehicle_type, vehicle_number, vehicle_key, start_time, end_time, token)
         VALUES (?, ?, ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? HOUR), ?)'
    );
    $stmt->execute([$user['user_id'], $slot['slot_id'], $vehicleType, $vehicleNumber, $vehicleKey, $hours, $bookingToken]);
    $bookingId = $pdo->lastInsertId();

    $timeStmt = $pdo->prepare('SELECT start_time, end_time FROM bookings WHERE booking_id = ?');
    $timeStmt->execute([$bookingId]);
    $times = $timeStmt->fetch(PDO::FETCH_ASSOC);

    $pdo->prepare("INSERT INTO payments (booking_id, method, amount, status, paid_at) VALUES (?, ?, ?, 'paid', NOW())")
        ->execute([$bookingId, $paymentMethod, $amount]);

    $pdo->commit();

    $recipientEmail = !empty($user['email']) ? $user['email'] : $rawSendTo;

    $zStmt = $pdo->prepare('SELECT zone_name FROM zones WHERE zone_id = ?');
    $zStmt->execute([$zoneId]);
    $zoneName = $zStmt->fetchColumn() ?: "Zone #{$zoneId}";

    $slotLabel = 'Slot ' . $slot['slot_id'];
    $slStmt = $pdo->prepare('SELECT COUNT(*) FROM slots WHERE zone_id = ? AND slot_id <= ? ORDER BY slot_id');
    $slStmt->execute([$zoneId, $slot['slot_id']]);
    $slotNum = (int) $slStmt->fetchColumn();
    if ($slotNum > 0) {
        $prefix = chr(64 + ((($zoneId - 1) % 26) + 1));
        $slotLabel = $prefix . $slotNum;
    }

    $emailSent = false;
    try {
        $emailSent = send_booking_email(
            $recipientEmail,
            $bookingToken,
            $zoneName,
            $slotLabel,
            (int) $amount,
            $hours,
            $paymentMethod,
            $vehicleNumber,
            vehicle_type_label($vehicleType),
            $times['end_time'] ?? null
        );
    } catch (Throwable $mailEx) {
        error_log("Failed to send booking email: " . $mailEx->getMessage());
    }

    echo json_encode([
        'success'        => true,
        'amount'         => $amount,
        'emailSent'      => $emailSent,
        'token'          => $bookingToken,
        'recipient'      => $recipientEmail,
        'vehicle_type'   => $vehicleType,
        'vehicle_number' => $vehicleNumber,
        'start_time'     => $times['start_time'] ?? null,
        'end_time'       => $times['end_time'] ?? null,
    ]);
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Booking failed. Please try again.']);
}
