<?php
declare(strict_types=1);

function otp_request_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
$service = __DIR__ . '/../Applicants/php_files/signup-otp-service.php';
otp_request_assert(is_file($service), 'The signup OTP delivery service is missing.');
require $service;
$attempt = '23456789-1234-4234-9234-123456789abc';
$phone = '09171234567';
$session = [];
$log = tempnam(sys_get_temp_dir(), 'aics-otp-unit-');
ini_set('error_log', $log);
try {
    $sentCode = '';
    $calls = 0;
    $send = static function (string $recipient, string $message) use (&$sentCode, &$calls, $phone): array {
        $calls++;
        otp_request_assert($recipient === $phone, 'The code was sent to another phone.');
        preg_match('/\b(\d{6})\b/', $message, $match);
        $sentCode = $match[1] ?? '';
        return ['provider' => 'iprogsms', 'status' => 'queued', 'message_id' => 'iSms-otp-unit'];
    };
    $result = aics_signup_otp_request($session, $attempt, $phone, 1000, $send);
    otp_request_assert($result['http_status'] === 200 && $result['body']['sms_queued'] === true, 'The accepted OTP request was not reported as queued.');
    otp_request_assert($result['body']['cooldown_seconds'] === 60 && $result['body']['expires_in'] === 300, 'Resend timing and code validity must be independent.');
    $saved = aics_signup_otp_attempt($session, $attempt, $phone);
    otp_request_assert(strlen($sentCode) === 6 && $saved['code'] === $sentCode && $saved['expires_at'] === 1300, 'The actual sent code was not saved with a five-minute lifetime.');
    $repeat = aics_signup_otp_request($session, $attempt, $phone, 1020, $send);
    otp_request_assert($repeat['http_status'] === 429 && $repeat['body']['remaining_seconds'] === 40 && $calls === 1, 'The resend guard allowed a duplicate send.');
    otp_request_assert(!array_key_exists('otp_code', $result['body']) && !array_key_exists('code', $result['body']), 'The HTTP response exposed an OTP code.');

    $rejected = [];
    $failed = aics_signup_otp_request($rejected, $attempt, $phone, 1000, static function (): array { throw new RuntimeException('Provider rejected request'); });
    otp_request_assert($failed['http_status'] === 502 && $failed['body']['error'] === 'sms_send_failed' && aics_signup_otp_attempt($rejected, $attempt, $phone) === null, 'A definite provider rejection stored a valid OTP.');

    $connected = $session;
    $connectionFailure = aics_signup_otp_request($connected, $attempt, $phone, 1061, static function (): array { throw aics_sms_transport_error(6, 0); });
    otp_request_assert($connectionFailure['body']['error'] === 'sms_send_failed' && $connectionFailure['body']['remaining_seconds'] === 0, 'A connection failure before sending was reported as possibly queued.');
    otp_request_assert(aics_signup_otp_attempt($connected, $attempt, $phone)['code'] === $sentCode, 'A connection failure invalidated the previous valid SMS code.');
    $postTimeout = aics_sms_transport_error(28, 300);
    otp_request_assert($postTimeout instanceof AicsSmsUnconfirmedException, 'A timeout after submitting the SMS was reported as definitely rejected.');

    $uncertain = [];
    $unconfirmed = aics_signup_otp_request($uncertain, $attempt, $phone, 1000, static function (): array { throw new AicsSmsUnconfirmedException('Timed out'); });
    otp_request_assert($unconfirmed['http_status'] === 502 && $unconfirmed['body']['error'] === 'sms_unconfirmed' && $unconfirmed['body']['remaining_seconds'] === 60, 'An uncertain send must have a bounded retry wait.');
    $late = aics_signup_otp_attempt($uncertain, $attempt, $phone);
    otp_request_assert($late !== null && $late['expires_at'] === 1300 && strlen($late['code']) === 6, 'A code that arrives after a timeout cannot be verified.');

    for ($index = 0; $index < 5; $index++) {
        $wrong = $sentCode === '111111' ? '222222' : '111111';
        aics_signup_otp_verify($session, $attempt, $phone, $wrong, 1030);
    }
    otp_request_assert(aics_signup_otp_verify($session, $attempt, $phone, $sentCode, 1031) === 'otp_locked', 'An exhausted verification attempt accepted a code.');
    aics_signup_otp_request($session, $attempt, $phone, 1061, $send);
    otp_request_assert(aics_signup_otp_verify($session, $attempt, $phone, $sentCode, 1062) === 'valid', 'A fresh resend did not reset the failed-verification limit.');
    echo "Signup OTP request checks passed (no network sends).\n";
} finally {
    ini_restore('error_log');
    if (is_file($log)) unlink($log);
}
