<?php
declare(strict_types=1);

$listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!$listener) throw new RuntimeException('Cannot allocate a local test port.');
$address = stream_socket_get_name($listener, false);
fclose($listener);
$log = tempnam(sys_get_temp_dir(), 'aics-otp-test-');
$server = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/fixtures/signup-otp-gate-router.php'], [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__));
if (!is_resource($server)) throw new RuntimeException('Cannot start the local OTP test server.');
fclose($pipes[0]);
try {
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($socket) { fclose($socket); $ready = true; break; }
        usleep(50000);
    }
    if (!$ready) throw new RuntimeException('Local OTP server did not start.');
    $methodCheck = curl_init('http://' . $address . '/send');
    curl_setopt_array($methodCheck, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    curl_exec($methodCheck);
    $methodStatus = (int) curl_getinfo($methodCheck, CURLINFO_HTTP_CODE);
    curl_close($methodCheck);
    if ($methodStatus !== 405) throw new RuntimeException('GET must not be allowed to send OTP messages.');
    foreach ([
        'missing_attempt' => 'otp_required',
        'wrong_phone' => 'otp_required',
        'wrong_attempt' => 'otp_required',
        'wrong_code' => 'invalid_otp',
        'non_digit_code' => 'invalid_otp',
        'empty_code' => 'invalid_otp',
        'malformed_code' => 'invalid_otp',
        'expired' => 'otp_expired',
        'expiry_boundary' => 'otp_expired',
        'locked_correct' => 'otp_locked',
        'locked_wrong' => 'otp_locked',
        'valid_code' => 'id_required',
    ] as $case => $expected) {
        $curl = curl_init('http://' . $address . '/?case=' . $case);
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 5]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $redirect = (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL);
        curl_close($curl);
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
        if ($status !== 302 || ($query['auth'] ?? '') !== $expected) {
            throw new RuntimeException($case . ': expected ' . $expected . ', got HTTP ' . $status . ' / ' . ($query['auth'] ?? 'no auth code'));
        }
    }
    echo "Signup OTP HTTP gate checks passed (no SMS or database writes).\n";
} finally {
    proc_terminate($server);
    proc_close($server);
    if (is_file($log)) unlink($log);
}
