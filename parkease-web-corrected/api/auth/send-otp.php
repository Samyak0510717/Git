<?php
require __DIR__ . '/../../db.php';
require_once __DIR__ . '/../lib/gmail_otp.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$body = read_json_body();
$email = strtolower(trim($body['email'] ?? ''));
$purpose = trim($body['purpose'] ?? 'register');

if (!in_array($purpose, ['register', 'reset_password'], true)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Invalid OTP purpose.']);
    exit;
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/@gmail\.com$/i', $email)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Enter a valid Gmail address (must end with @gmail.com).']);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT user_id FROM users WHERE email = ? LIMIT 1");
    $stmt->execute([$email]);
    $userExists = (bool) $stmt->fetch();

    if ($purpose === 'register' && $userExists) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'An account already exists for this Gmail address. Please log in.']);
        exit;
    }

    if ($purpose === 'reset_password' && !$userExists) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'No ParkEase account is registered with this Gmail address.']);
        exit;
    }

    $code = generate_otp($pdo, $email, $purpose);
    $sendResult = send_gmail_otp($email, $code);

    if (empty($sendResult['success']) || empty($sendResult['sent'])) {
        // Remove the unsent OTP so stale codes aren't left around
        $pdo->prepare("DELETE FROM otp_codes WHERE email = ? AND purpose = ?")->execute([$email, $purpose]);
        http_response_code(502);
        echo json_encode([
            'success' => false,
            'message' => $sendResult['message'] ?? 'Could not send verification OTP email. Please try again.',
        ]);
        exit;
    }

    echo json_encode([
        'success' => true,
        'message' => "A 6-digit verification OTP code has been sent to {$email}. Please check your inbox (and Spam folder).",
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to generate OTP code. Please try again.']);
}
