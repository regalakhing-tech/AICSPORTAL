<?php
declare(strict_types=1);

$endpoint = __DIR__ . '/../Applicants/php_files/auth-send-otp.php';
if (!str_contains(file_get_contents($endpoint), 'aics_signup_otp_request(')) {
    throw new RuntimeException('Signup OTP has not been migrated to the shared SMS client.');
}
define('AICS_IPROGSMS_API_TOKEN', '');
$_SERVER['REQUEST_METHOD'] = 'POST';
$attemptId = '23456789-1234-4234-9234-123456789abc';
$phone = '09171234567';
$_POST = ['contact_number' => $phone, 'signup_attempt_id' => $attemptId];
ob_start();
require $endpoint;
$output = ob_get_clean();
$response = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
if (http_response_code() !== 502 || ($response['success'] ?? null) !== false || ($response['error'] ?? '') !== 'sms_send_failed') {
    throw new RuntimeException('A failed OTP send was reported as successful.');
}
if (aics_signup_otp_attempt($_SESSION, $attemptId, $phone) !== null) {
    throw new RuntimeException('An undelivered OTP was stored in the signup session.');
}
if (aics_signup_otp_cooldown_remaining($_SESSION, $attemptId, $phone, time(), 300) !== 0) {
    throw new RuntimeException('A failed send started a successful-send cooldown.');
}
if (str_contains($output, 'otp_code')) throw new RuntimeException('An OTP code was exposed in the response.');
echo "Signup OTP send failure checks passed.\n";
