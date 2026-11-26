<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

class AicsSmsUnconfirmedException extends RuntimeException {}

function aics_sms_transport_error(int $errorCode, int $requestSize): RuntimeException
{
    if ($requestSize <= 0) return new RuntimeException('iProgSMS connection failed (cURL ' . $errorCode . ').');
    return new AicsSmsUnconfirmedException('iProgSMS could not confirm the send (cURL ' . $errorCode . ').');
}

function aics_sms_normalize_phone(string $phone): string
{
    $phone = preg_replace('/[\s()-]+/', '', trim($phone)) ?? '';
    if (preg_match('/^09\d{9}$/D', $phone)) return '63' . substr($phone, 1);
    if (preg_match('/^\+?639\d{9}$/D', $phone)) return ltrim($phone, '+');
    if (preg_match('/^9\d{9}$/D', $phone)) return '63' . $phone;
    throw new RuntimeException('Invalid applicant mobile number. Use PH mobile format like 09XXXXXXXXX.');
}

/** @return array{api_token:string,phone_number:string,message:string,sms_provider:int} */
function aics_sms_payload(string $phone, string $message): array
{
    $token = trim((string) AICS_IPROGSMS_API_TOKEN);
    if ($token === '') throw new RuntimeException('iProgSMS is not configured. Set IPROGSMS_API_TOKEN on the server.');
    $provider = trim((string) AICS_IPROGSMS_SMS_PROVIDER);
    if (!in_array($provider, ['0', '1', '2'], true)) throw new RuntimeException('Invalid iProgSMS route. IPROGSMS_SMS_PROVIDER must be 0, 1, or 2.');
    $message = trim($message);
    if ($message === '') throw new RuntimeException('The SMS message cannot be empty.');
    return [
        'api_token' => $token,
        'phone_number' => aics_sms_normalize_phone($phone),
        'message' => $message,
        'sms_provider' => (int) $provider,
    ];
}

/** @return array{provider:string,status:string,message_id:string} */
function aics_sms_parse_response(int $httpStatus, string $body): array
{
    $response = json_decode($body, true);
    $status = is_array($response) ? ($response['status'] ?? null) : null;
    $messageId = is_array($response) && is_string($response['message_id'] ?? null)
        ? trim($response['message_id']) : '';
    if ($httpStatus >= 200 && $httpStatus < 300 && in_array($status, [200, '200', 'success'], true) && $messageId !== '') {
        return ['provider' => 'iprogsms', 'status' => 'queued', 'message_id' => $messageId];
    }

    $detail = is_array($response) && is_string($response['message'] ?? null) ? trim($response['message']) : '';
    $token = trim((string) AICS_IPROGSMS_API_TOKEN);
    if ($token !== '') $detail = str_replace([$token, rawurlencode($token), urlencode($token)], '[redacted]', $detail);
    if ($detail === '' || ($httpStatus >= 200 && $httpStatus < 300 && in_array($status, [200, '200', 'success'], true))) {
        $detail = 'Queue submission was not confirmed. Check provider history before retrying.';
    }
    preg_match('/^.{0,400}/us', $detail, $excerpt);
    if ($httpStatus >= 500 || $httpStatus === 408 || ($httpStatus >= 200 && $httpStatus < 300 && (in_array($status, [200, '200', 'success'], true) || !is_array($response) || $status === null))) {
        throw new AicsSmsUnconfirmedException('iProgSMS queue submission was not confirmed.');
    }
    throw new RuntimeException('iProgSMS sending failed: ' . ($excerpt[0] ?? 'Request rejected.'));
}

/** Sends once; a queued response does not confirm delivery to the handset.
 * @return array{provider:string,status:string,message_id:string}
 */
function aics_sms_send(string $phone, string $message): array
{
    $payload = aics_sms_payload($phone, $message);
    if (!function_exists('curl_init')) throw new RuntimeException('cURL is required to send SMS.');
    $curl = curl_init('https://www.iprogsms.com/api/v1/sms_messages');
    if ($curl === false) throw new RuntimeException('Unable to initialize the SMS service.');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $requestSize = (int) curl_getinfo($curl, CURLINFO_REQUEST_SIZE);
    $errorCode = curl_errno($curl);
    curl_close($curl);
    if ($body === false) throw aics_sms_transport_error($errorCode, $requestSize);
    return aics_sms_parse_response($httpStatus, (string) $body);
}
