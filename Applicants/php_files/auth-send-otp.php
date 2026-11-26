<?php
declare(strict_types=1);

require_once __DIR__ . '/auth-common.php';
require_once __DIR__ . '/../../includes/sms-client.php';

header('Content-Type: application/json; charset=utf-8');

const OTP_COOLDOWN_SECS = 300; // 5 minutes cooldown

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'method_not_allowed',
        'message' => 'Only POST requests are allowed.'
    ]);
    exit;
}

aics_start_session();

// Parse phone number from POST form data or JSON body
$rawInput = file_get_contents('php://input');
$jsonData = json_decode($rawInput, true);
$contactNumber = $_POST['contact_number'] ?? $jsonData['contact_number'] ?? $_GET['contact_number'] ?? '';
$contactNumber = trim((string) $contactNumber);
$attemptId = aics_normalize_signup_attempt_id(
    (string) ($_POST['signup_attempt_id'] ?? $jsonData['signup_attempt_id'] ?? $_GET['signup_attempt_id'] ?? '')
);

if ($attemptId === null) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_signup_attempt',
        'message' => 'This signup attempt is invalid. Please reload the registration page.'
    ]);
    exit;
}

$normalizedPhone = aics_normalize_mobile_number($contactNumber);
if ($normalizedPhone === null) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'invalid_contact',
        'message' => 'Please provide a valid Philippine mobile number (e.g. 09XXXXXXXXX).'
    ]);
    exit;
}

$now = time();
aics_signup_otp_migrate_legacy_attempt($_SESSION);

// Enforce the 5-minute cooldown only for this signup phone number.
$remaining = aics_signup_otp_cooldown_remaining($_SESSION, $attemptId, $normalizedPhone, $now, OTP_COOLDOWN_SECS);
if ($remaining > 0) {
    http_response_code(429);
    echo json_encode([
        'success' => false,
        'error' => 'cooldown_active',
        'message' => "Please wait before requesting a new OTP. Cooldown active ({$remaining}s remaining).",
        'remaining_seconds' => $remaining,
        'cooldown_seconds' => OTP_COOLDOWN_SECS
    ]);
    exit;
}

// Generate secure 6-digit numeric OTP
try {
    $otpCode = sprintf('%06d', random_int(100000, 999999));
} catch (Throwable) {
    $otpCode = sprintf('%06d', mt_rand(100000, 999999));
}

$smsMessage = "AICS Portal: Your verification code is {$otpCode}. It is valid for 5 minutes. Please do not share this code with anyone.";

try {
    $smsResult = aics_sms_send($normalizedPhone, $smsMessage);
} catch (Throwable $error) {
    http_response_code(502);
    echo json_encode([
        'success' => false,
        'sms_delivered' => false,
        'error' => 'sms_send_failed',
        'message' => $error->getMessage(),
    ]);
    return;
}

// Start the OTP lifetime and cooldown only after queue acceptance.
$now = time();
aics_signup_otp_store_attempt($_SESSION, $attemptId, $normalizedPhone, $otpCode, $now, OTP_COOLDOWN_SECS);

// The OTP itself is never returned to the browser.
echo json_encode([
    'success' => true,
    'sms_delivered' => false,
    'sms_queued' => true,
    'message' => "Verification code queued for {$normalizedPhone}. Please check your phone SMS.",
    'phone' => $normalizedPhone,
    'message_id' => $smsResult['message_id'],
    'cooldown_seconds' => OTP_COOLDOWN_SECS,
    'expires_in' => OTP_COOLDOWN_SECS
]);
