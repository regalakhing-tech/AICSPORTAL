<?php
declare(strict_types=1);

require_once __DIR__ . '/auth-common.php';
require_once __DIR__ . '/signup-otp-service.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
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
$contactNumber = $_POST['contact_number'] ?? $jsonData['contact_number'] ?? '';
$contactNumber = trim((string) $contactNumber);
$attemptId = aics_normalize_signup_attempt_id(
    (string) ($_POST['signup_attempt_id'] ?? $jsonData['signup_attempt_id'] ?? '')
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

aics_signup_otp_migrate_legacy_attempt($_SESSION);
$result = aics_signup_otp_request($_SESSION, $attemptId, $normalizedPhone, time());
http_response_code($result['http_status']);
echo json_encode($result['body']);
