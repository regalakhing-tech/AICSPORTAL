<?php
declare(strict_types=1);

define('AICS_IPROGSMS_API_TOKEN', '');
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/send') {
    require __DIR__ . '/../../Applicants/php_files/auth-send-otp.php';
    return;
}
require_once __DIR__ . '/../../Applicants/php_files/auth-common.php';
aics_start_session();
$_SESSION = [];
$attempt = '23456789-1234-4234-9234-123456789abc';
$phone = '09171234567';
$case = (string) ($_GET['case'] ?? 'missing_attempt');
$_POST = [
    'first_name' => 'OTP', 'middle_name' => '', 'last_name' => 'Regression',
    'contact_number' => $phone, 'email' => '', 'date_of_birth' => '1995-01-01',
    'password' => 'RegressionPass2026', 'confirm_password' => 'RegressionPass2026',
    'signup_attempt_id' => $attempt, 'otp_code' => '123456',
];
if ($case !== 'missing_attempt') {
    $sentAt = in_array($case, ['expired', 'expiry_boundary'], true) ? time() - 300 : time();
    aics_signup_otp_store_attempt($_SESSION, $attempt, $phone, '123456', $sentAt, 300);
    if ($case === 'expired') $_SESSION['aics_signup_otp_attempts'][$attempt][$phone]['expires_at']--;
}
if ($case === 'wrong_code') $_POST['otp_code'] = '654321';
if ($case === 'non_digit_code') $_POST['otp_code'] = '1a23456';
if ($case === 'empty_code') $_POST['otp_code'] = '';
if ($case === 'wrong_phone') $_POST['contact_number'] = '09181234567';
if ($case === 'wrong_attempt') $_POST['signup_attempt_id'] = '33456789-1234-4234-9234-123456789abc';
if ($case === 'malformed_code') $_SESSION['aics_signup_otp_attempts'][$attempt][$phone]['code'] = '';
if ($case === 'locked_correct' || $case === 'locked_wrong') $_SESSION['aics_signup_otp_attempts'][$attempt][$phone]['failures'] = 5;
if ($case === 'locked_wrong') $_POST['otp_code'] = '654321';
require __DIR__ . '/../../Applicants/php_files/auth-signup.php';
