<?php
declare(strict_types=1);

require_once __DIR__ . '/auth-common.php';
require_once __DIR__ . '/../../includes/sms-client.php';

const AICS_SIGNUP_OTP_TTL = 300;
const AICS_SIGNUP_OTP_RESEND_WAIT = 60;

/** @return array{http_status:int,body:array<string,mixed>} */
function aics_signup_otp_request(array &$session, string $attemptId, string $phone, int $now, ?callable $sendSms = null): array
{
    $remaining = aics_signup_otp_cooldown_remaining($session, $attemptId, $phone, $now, AICS_SIGNUP_OTP_RESEND_WAIT);
    if ($remaining > 0) {
        return ['http_status' => 429, 'body' => [
            'success' => false, 'error' => 'cooldown_active',
            'message' => 'Please wait before requesting another code.',
            'remaining_seconds' => $remaining, 'cooldown_seconds' => AICS_SIGNUP_OTP_RESEND_WAIT,
        ]];
    }
    $masked = substr($phone, 0, 4) . '***' . substr($phone, -4);
    $code = '';
    try {
        $code = sprintf('%06d', random_int(100000, 999999));
        $message = "AICS Portal: Your verification code is {$code}. It is valid for 5 minutes. Please do not share this code with anyone.";
        $result = $sendSms !== null ? $sendSms($phone, $message) : aics_sms_send($phone, $message);
    } catch (Throwable $error) {
        $uncertain = $error instanceof AicsSmsUnconfirmedException;
        if ($uncertain) aics_signup_otp_store_attempt($session, $attemptId, $phone, $code, $now, AICS_SIGNUP_OTP_TTL);
        $detail = $error->getMessage();
        foreach ([trim((string) AICS_IPROGSMS_API_TOKEN), $phone, aics_sms_normalize_phone($phone), $code] as $privateValue) {
            if ($privateValue !== '') $detail = str_replace($privateValue, '[redacted]', $detail);
        }
        error_log('AICS signup OTP request failed phone=' . $masked . ' error=' . $detail);
        return ['http_status' => 502, 'body' => [
            'success' => false, 'sms_delivered' => false,
            'error' => $uncertain ? 'sms_unconfirmed' : 'sms_send_failed',
            'message' => $uncertain
                ? 'We could not confirm the request. If an SMS arrives, you can use that code.'
                : 'We could not request your code right now. Please try again shortly.',
            'remaining_seconds' => $uncertain ? AICS_SIGNUP_OTP_RESEND_WAIT : 0,
        ]];
    }
    aics_signup_otp_store_attempt($session, $attemptId, $phone, $code, $now, AICS_SIGNUP_OTP_TTL);
    error_log('AICS signup OTP queued phone=' . $masked . ' message_id=' . $result['message_id'] . ' attempt=' . substr($attemptId, 0, 8));
    return ['http_status' => 200, 'body' => [
        'success' => true, 'sms_delivered' => false, 'sms_queued' => true,
        'message' => 'Verification code requested. Please check your SMS.',
        'phone' => $phone, 'message_id' => $result['message_id'],
        'cooldown_seconds' => AICS_SIGNUP_OTP_RESEND_WAIT, 'expires_in' => AICS_SIGNUP_OTP_TTL,
    ]];
}
