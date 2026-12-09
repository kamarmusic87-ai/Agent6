<?php
declare(strict_types=1);

function wait_for_http_rate_limit(int $rateLimitSeconds): void
{
    $lastRequestAt = (float) ($GLOBALS['whoofstudio_last_http_request_at'] ?? 0.0);
    if ($lastRequestAt <= 0 || $rateLimitSeconds <= 0) {
        return;
    }

    $elapsed = microtime(true) - $lastRequestAt;
    if ($elapsed < $rateLimitSeconds) {
        sleep(max(1, (int) ceil($rateLimitSeconds - $elapsed)));
    }
}

function request_http_body(
    string $url,
    array $headers,
    int $timeoutSeconds,
    int $rateLimitSeconds,
    ?string $requestBody = null
): string {
    if (!extension_loaded('curl')) {
        throw new RuntimeException('PHP cURL extension belum aktif.');
    }

    wait_for_http_rate_limit($rateLimitSeconds);
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Tidak dapat memulai request HTTP.');
    }

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => min(15, $timeoutSeconds),
        CURLOPT_TIMEOUT => $timeoutSeconds,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'WhoofstudioJobHuntingAgent/1.0',
    ];
    if ($requestBody === null) {
        $options[CURLOPT_HTTPGET] = true;
    } else {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $requestBody;
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
    }
    curl_setopt_array($curl, $options);

    $responseBody = curl_exec($curl);
    $curlError = curl_error($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $GLOBALS['whoofstudio_last_http_request_at'] = microtime(true);

    if ($responseBody === false) {
        throw new RuntimeException('Request HTTP gagal: ' . ($curlError !== '' ? $curlError : 'kesalahan cURL tidak diketahui'));
    }
    if ($httpStatus < 200 || $httpStatus >= 300) {
        $message = 'tidak ada detail dari server';
        $errorData = json_decode($responseBody, true);
        if (is_array($errorData)) {
            $candidate = $errorData['error']['message'] ?? $errorData['message'] ?? null;
            if (is_string($candidate) && $candidate !== '') {
                $message = $candidate;
            }
        }

        throw new RuntimeException(sprintf('HTTP %d: %s', $httpStatus, $message));
    }

    return $responseBody;
}

function http_post_json(
    string $url,
    array $headers,
    array $payload,
    int $timeoutSeconds,
    int $rateLimitSeconds
): array {
    try {
        $requestBody = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (JsonException $exception) {
        throw new RuntimeException('Gagal membuat JSON request: ' . $exception->getMessage(), 0, $exception);
    }

    $responseBody = request_http_body(
        $url,
        $headers,
        $timeoutSeconds,
        $rateLimitSeconds,
        $requestBody
    );

    try {
        $response = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('Server mengembalikan JSON tidak valid.', 0, $exception);
    }
    if (!is_array($response)) {
        throw new RuntimeException('Format respons API tidak sesuai.');
    }

    return $response;
}

function http_get_text(
    string $url,
    array $headers,
    int $timeoutSeconds,
    int $rateLimitSeconds
): string {
    return request_http_body(
        $url,
        $headers,
        $timeoutSeconds,
        $rateLimitSeconds
    );
}
