<?php
/**
 * Gmail OTP & Email Notification service for ParkEase.
 * Uses the Composer-installed phpmailer/phpmailer for real Gmail SMTP delivery.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function generate_otp($pdo, $email, $purpose) {
    $email = strtolower(trim($email));
    $code = sprintf('%06d', random_int(100000, 999999));
    
    // Clear previous codes for this email and purpose
    $stmt = $pdo->prepare("DELETE FROM otp_codes WHERE email = ? AND purpose = ?");
    $stmt->execute([$email, $purpose]);

    // Insert new OTP with 10-minute expiration
    $stmt = $pdo->prepare("INSERT INTO otp_codes (email, code, purpose, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))");
    $stmt->execute([$email, $code, $purpose]);

    return $code;
}

function verify_otp($pdo, $email, $code, $purpose) {
    $email = strtolower(trim($email));
    $code = trim($code);

    $stmt = $pdo->prepare("SELECT otp_id FROM otp_codes WHERE email = ? AND code = ? AND purpose = ? AND expires_at > NOW() LIMIT 1");
    $stmt->execute([$email, $code, $purpose]);
    $otp = $stmt->fetch();

    if ($otp) {
        $del = $pdo->prepare("DELETE FROM otp_codes WHERE otp_id = ?");
        $del->execute([$otp['otp_id']]);
        return true;
    }

    return false;
}

function send_gmail_otp($toEmail, $codeOrMessage, $subject = 'ParkEase Gmail Verification Code', $bodyMessage = null) {
    $toEmail = strtolower(trim($toEmail));
    $gmailUser = trim((string) (getenv('GMAIL_USER') ?: getenv('GMAIL_SENDER_EMAIL') ?: ''));
    $gmailPass = preg_replace('/\s+/', '', (string) (getenv('GMAIL_APP_PASSWORD') ?: ''));
    $smtpHost = trim((string) (getenv('SMTP_HOST') ?: 'smtp.gmail.com'));
    $smtpPort = (int) (getenv('SMTP_PORT') ?: 587);

    $content = $bodyMessage !== null
        ? $bodyMessage
        : "Your ParkEase Gmail verification code is: {$codeOrMessage}\n\nThis code will expire in 10 minutes. Do not share this code with anyone.";

    if (empty($gmailUser) || empty($gmailPass)) {
        error_log("send_gmail_otp failed: Gmail SMTP credentials are missing in .env");
        return [
            'success' => false,
            'message' => 'Email service is not configured on the server. Please check GMAIL_USER and GMAIL_APP_PASSWORD in .env.',
            'sent'    => false,
        ];
    }

    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = $smtpHost;
        $mail->SMTPAuth   = true;
        $mail->Username   = $gmailUser;
        $mail->Password   = $gmailPass;
        $mail->SMTPSecure = $smtpPort === 465 ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = $smtpPort;
        $mail->Timeout    = 15;

        $mail->setFrom($gmailUser, 'ParkEase');
        $mail->addAddress($toEmail);
        $mail->isHTML(false);
        $mail->Subject = $subject;
        $mail->Body    = $content;

        $mail->send();

        return [
            'success' => true,
            'message' => 'Verification code sent via Gmail SMTP.',
            'sent'    => true,
        ];
    } catch (Exception $e) {
        error_log("send_gmail_otp SMTP failed: " . $e->getMessage());
        return [
            'success' => false,
            'message' => 'Could not send verification email. Please check SMTP settings and try again.',
            'sent'    => false,
        ];
    }
}
