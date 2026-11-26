<?php
declare(strict_types=1);

function sms_test_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$client = __DIR__ . '/../includes/sms-client.php';
sms_test_assert(is_file($client), 'The shared iProgSMS client is missing.');
define('AICS_IPROGSMS_API_TOKEN', 'unit-test-token-private');
define('AICS_IPROGSMS_SMS_PROVIDER', '0');
require_once $client;

foreach (['09171234567', '+639171234567', '639171234567', '9171234567', '0917 123-4567'] as $phone) {
    $payload = aics_sms_payload($phone, 'AICS verification code: 123456');
    sms_test_assert($payload === [
        'api_token' => 'unit-test-token-private',
        'phone_number' => '639171234567',
        'message' => 'AICS verification code: 123456',
        'sms_provider' => 0,
    ], 'The iProgSMS JSON payload does not match the selected API contract.');
}

foreach (['', '+109171234567', '12345', 'call 09171234567', '+09171234567'] as $phone) {
    $rejected = false;
    try { aics_sms_payload($phone, 'Test'); } catch (RuntimeException) { $rejected = true; }
    sms_test_assert($rejected, 'An invalid destination number was accepted.');
}
$rejected = false;
try { aics_sms_payload('09171234567', '   '); } catch (RuntimeException) { $rejected = true; }
sms_test_assert($rejected, 'An empty SMS message was accepted.');

$accepted = aics_sms_parse_response(200, '{"status":200,"message":"Queued","message_id":"iSms-test"}');
sms_test_assert($accepted === ['provider' => 'iprogsms', 'status' => 'queued', 'message_id' => 'iSms-test'], 'Queue acceptance must return the provider message ID without claiming delivery.');
$stringStatus = aics_sms_parse_response(202, '{"status":"200","message_id":"iSms-string-status"}');
sms_test_assert($stringStatus['message_id'] === 'iSms-string-status', 'A numeric-string API status was rejected.');

foreach (['{"status":200}', '<html>Proxy error</html>'] as $body) {
    try {
        aics_sms_parse_response(200, $body);
        throw new LogicException('Expected an ambiguous send to be unconfirmed.');
    } catch (AicsSmsUnconfirmedException) {
        // Signup must retain the code when the provider may have queued it.
    }
}
foreach ([408, 502, 503, 504] as $httpStatus) {
    try {
        aics_sms_parse_response($httpStatus, '<html>Gateway error</html>');
        throw new LogicException('Expected a gateway timeout to be unconfirmed.');
    } catch (AicsSmsUnconfirmedException) {
        // A gateway error can arrive after the provider accepted the SMS.
    }
}
try {
    aics_sms_parse_response(200, '{"status":"error","message":"Insufficient credits"}');
    throw new LogicException('Expected a definite rejection.');
} catch (RuntimeException $error) {
    sms_test_assert(!$error instanceof AicsSmsUnconfirmedException, 'A definite rejection was treated as a possible queued send.');
}

foreach ([
    [200, '{"status":500,"message":"Invalid Token"}'],
    [200, '{"status":"error","message":"Insufficient credits"}'],
    [403, '{"status":200,"message_id":"must-not-accept"}'],
    [200, '<html>Proxy error</html>'],
    [200, '{"status":200}'],
    [200, '{"status":200,"message_id":""}'],
    [200, '{"status":200,"message_id":[]}'],
    [200, '{"message_id":"missing-status"}'],
] as [$httpStatus, $body]) {
    $rejected = false;
    try { aics_sms_parse_response($httpStatus, $body); } catch (RuntimeException) { $rejected = true; }
    sms_test_assert($rejected, 'A failed or ambiguous provider response was reported as a successful send.');
}
try {
    aics_sms_parse_response(401, '{"status":500,"message":"Invalid token unit-test-token-private"}');
    throw new LogicException('Expected the provider error to be rejected.');
} catch (RuntimeException $error) {
    sms_test_assert(!str_contains($error->getMessage(), 'unit-test-token-private'), 'A provider error leaked the API token.');
    sms_test_assert(str_contains($error->getMessage(), 'iProgSMS'), 'The provider failure should identify the SMS service.');
}

try {
    aics_sms_parse_response(400, json_encode(['status' => 'error', 'message' => str_repeat('é', 500)], JSON_THROW_ON_ERROR));
    throw new LogicException('Expected the long provider error to be rejected.');
} catch (RuntimeException $error) {
    sms_test_assert(json_encode($error->getMessage()) !== false, 'Truncating a provider error broke UTF-8 encoding.');
    sms_test_assert(substr_count($error->getMessage(), 'é') === 400, 'A provider error was not bounded to 400 characters.');
}

foreach (['../Applicants/php_files/signup-otp-service.php', '../Applicants/php_files/auth-password-reset-common.php', '../Pswdo/php_files/pswdo-data-lib.php'] as $file) {
    $source = file_get_contents(__DIR__ . '/' . $file);
    sms_test_assert(str_contains($source, 'aics_sms_send('), 'An SMS caller still bypasses the shared client.');
    sms_test_assert(!str_contains(strtolower($source), 'philsms'), 'A caller still contains the retired PhilSMS transport.');
}

echo "iProgSMS client checks passed.\n";
