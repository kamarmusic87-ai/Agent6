<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'http.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'hunter_config.php';

function integration_send_json(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function integration_require_local_request(): void
{
    $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (!in_array($remoteAddress, ['127.0.0.1', '::1'], true)) {
        integration_send_json(['ok' => false, 'error' => 'Layanan hanya menerima koneksi dari komputer ini.'], 403);
    }

    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $isLocalOrigin = $origin === ''
        || $origin === 'null'
        || preg_match('/^https?:\/\/(?:127\.0\.0\.1|localhost)(?::\d{1,5})?$/i', $origin) === 1;
    if (!$isLocalOrigin) {
        integration_send_json(['ok' => false, 'error' => 'Origin tidak diizinkan.'], 403);
    }

    if ($origin !== '') {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Cache-Control: no-store');
}

function integration_credentials_path(): string
{
    return __DIR__ . DIRECTORY_SEPARATOR . 'credentials.local.json';
}

function integration_read_credentials(): array
{
    $path = integration_credentials_path();
    if (!is_file($path)) {
        return [];
    }

    $json = file_get_contents($path);
    if ($json === false) {
        throw new RuntimeException('Tidak dapat membaca credentials.local.json.');
    }
    try {
        $credentials = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('credentials.local.json bukan JSON yang valid.', 0, $exception);
    }
    if (!is_array($credentials)) {
        throw new RuntimeException('Format credentials.local.json tidak sesuai.');
    }

    return $credentials;
}

function integration_write_json_file(string $path, array $data): void
{
    $temporaryPath = $path . '.' . getmypid() . '.tmp';
    $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    if (file_put_contents($temporaryPath, $json, LOCK_EX) === false) {
        throw new RuntimeException('Tidak dapat menulis file konfigurasi sementara.');
    }
    if (!rename($temporaryPath, $path)) {
        @unlink($temporaryPath);
        throw new RuntimeException('Tidak dapat menyimpan file konfigurasi lokal.');
    }
}

function integration_status_path(): string
{
    return __DIR__ . DIRECTORY_SEPARATOR . 'integration_status.json';
}

function integration_studio_state_path(): string
{
    return __DIR__ . DIRECTORY_SEPARATOR . 'studio_state.json';
}

function integration_read_studio_state(): ?array
{
    $path = integration_studio_state_path();
    if (!is_file($path)) {
        return null;
    }

    $json = file_get_contents($path);
    if ($json === false || trim($json) === '') {
        return null;
    }
    $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    return is_array($decoded) ? $decoded : null;
}

function integration_read_status(): array
{
    $path = integration_status_path();
    if (!is_file($path)) {
        return [];
    }

    $json = file_get_contents($path);
    if ($json === false) {
        throw new RuntimeException('Tidak dapat membaca integration_status.json.');
    }
    try {
        $status = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('integration_status.json bukan JSON yang valid.', 0, $exception);
    }
    if (!is_array($status)) {
        throw new RuntimeException('Format integration_status.json tidak sesuai.');
    }

    return $status;
}

function integration_record_status(string $name, string $state, string $message): array
{
    $statuses = integration_read_status();
    $statuses[$name] = [
        'state' => $state,
        'message' => $message,
        'checked_at' => gmdate('c'),
    ];
    integration_write_json_file(integration_status_path(), $statuses);
    return $statuses[$name];
}

function integration_connector_status(array $credentials, array $statuses, string $name, string $credentialName): array
{
    $configured = is_string($credentials[$credentialName] ?? null)
        && trim($credentials[$credentialName]) !== '';
    $lastStatus = $statuses[$name] ?? [];

    return [
        'configured' => $configured,
        'state' => $configured ? (string) ($lastStatus['state'] ?? 'not_tested') : 'missing',
        'message' => $configured
            ? (string) ($lastStatus['message'] ?? 'Key tersimpan. Jalankan tes koneksi.')
            : 'API key belum diisi.',
        'checked_at' => $configured ? ($lastStatus['checked_at'] ?? null) : null,
    ];
}

function integration_get_status(): array
{
    $credentials = integration_read_credentials();
    $statuses = integration_read_status();

    return [
        'ok' => true,
        'connectors' => [
            'brave' => integration_connector_status($credentials, $statuses, 'brave', 'brave_search_api_key'),
            'threads' => integration_connector_status($credentials, $statuses, 'threads', 'threads_access_token'),
        ],
        'web_sources' => [
            'Instagram (post publik terindeks)',
            'LinkedIn (post dan lowongan publik terindeks)',
            'Projects.co.id',
            'Sribu',
            'Upwork',
            'Freelancer',
        ],
    ];
}

function integration_validate_secret(mixed $value, string $label): string
{
    if (!is_string($value)) {
        throw new RuntimeException($label . ' harus berupa teks.');
    }
    $secret = trim($value);
    if (strlen($secret) > 4096 || str_contains($secret, "\r") || str_contains($secret, "\n")) {
        throw new RuntimeException($label . ' tidak valid.');
    }
    return $secret;
}

function integration_redact_secret(string $message, string $secret): string
{
    $variants = array_unique([$secret, rawurlencode($secret), urlencode($secret)]);
    foreach ($variants as $variant) {
        if ($variant !== '') {
            $message = str_ireplace($variant, '[secret disamarkan]', $message);
        }
    }

    return $message;
}

function integration_save_credentials(array $input): array
{
    $credentials = integration_read_credentials();
    $updates = [
        'brave' => ['input' => 'braveApiKey', 'stored' => 'brave_search_api_key'],
        'threads' => ['input' => 'threadsAccessToken', 'stored' => 'threads_access_token'],
    ];
    $statuses = integration_read_status();
    $changed = false;

    foreach ($updates as $name => $fields) {
        $clearField = 'clear' . ucfirst($name);
        if (($input[$clearField] ?? false) === true) {
            unset($credentials[$fields['stored']]);
            $statuses[$name] = [
                'state' => 'missing',
                'message' => 'Kredensial telah dihapus.',
                'checked_at' => gmdate('c'),
            ];
            $changed = true;
            continue;
        }

        if (!array_key_exists($fields['input'], $input)) {
            continue;
        }
        $secret = integration_validate_secret($input[$fields['input']], $fields['input']);
        if ($secret === '') {
            continue;
        }
        $credentials[$fields['stored']] = $secret;
        $statuses[$name] = [
            'state' => 'not_tested',
            'message' => 'Key tersimpan. Jalankan tes koneksi untuk memeriksa API.',
            'checked_at' => gmdate('c'),
        ];
        $changed = true;
    }

    if (!$changed) {
        throw new RuntimeException('Masukkan key baru atau pilih Hapus untuk mengubah konfigurasi.');
    }

    integration_write_json_file(integration_credentials_path(), $credentials);
    integration_write_json_file(integration_status_path(), $statuses);
    return integration_get_status();
}

function integration_test_brave(array $credentials): array
{
    $apiKey = trim((string) ($credentials['brave_search_api_key'] ?? ''));
    if ($apiKey === '') {
        return ['state' => 'missing', 'message' => 'Masukkan Brave Search API key terlebih dahulu.'];
    }

    try {
        $query = http_build_query(['q' => 'video editor Indonesia', 'count' => 1, 'country' => 'ID']);
        $body = http_get_text(
            'https://api.search.brave.com/res/v1/web/search?' . $query,
            ['Accept: application/json', 'X-Subscription-Token: ' . $apiKey],
            20,
            0
        );
        $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($response) || !is_array($response['web']['results'] ?? null)) {
            throw new RuntimeException('Respons Brave Search tidak memiliki hasil web yang valid.');
        }
        return [
            'state' => 'connected',
            'message' => 'Brave Search terhubung; tes API berhasil.',
        ];
    } catch (Throwable $exception) {
        return [
            'state' => 'error',
            'message' => integration_redact_secret($exception->getMessage(), $apiKey),
        ];
    }
}

function integration_test_threads(array $credentials): array
{
    $accessToken = trim((string) ($credentials['threads_access_token'] ?? ''));
    if ($accessToken === '') {
        return ['state' => 'missing', 'message' => 'Masukkan Threads API Access Token terlebih dahulu.'];
    }

    try {
        $query = http_build_query([
            'q' => 'video editor',
            'search_type' => 'RECENT',
            'search_mode' => 'KEYWORD',
            'media_type' => 'TEXT',
            'fields' => 'id,text,permalink,timestamp,username',
            'limit' => 1,
            'since' => time() - 86400,
            'until' => time(),
            'access_token' => $accessToken,
        ], '', '&', PHP_QUERY_RFC3986);
        $body = http_get_text(
            'https://graph.threads.com/v1.0/keyword_search?' . $query,
            ['Accept: application/json'],
            20,
            0
        );
        $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($response) || !is_array($response['data'] ?? null)) {
            throw new RuntimeException('Respons Threads Search tidak memiliki daftar data yang valid.');
        }
        return [
            'state' => 'connected',
            'message' => 'Token diterima dan endpoint pencarian aktif. Izin threads_keyword_search tetap perlu disetujui untuk hasil publik.',
        ];
    } catch (Throwable $exception) {
        return [
            'state' => 'error',
            'message' => integration_redact_secret($exception->getMessage(), $accessToken),
        ];
    }
}

integration_require_local_request();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$route = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');

try {
    if ($method === 'GET' && $route === '/api/status') {
        integration_send_json(integration_get_status());
    }

    if ($method === 'GET' && $route === '/api/hunter-custom') {
        integration_send_json(['ok' => true, 'config' => hunter_load_custom_config()]);
    }

    if ($method === 'GET' && $route === '/api/studio-state') {
        integration_send_json(['ok' => true, 'state' => integration_read_studio_state()]);
    }

    if ($method === 'POST' && in_array($route, ['/api/credentials', '/api/test/brave', '/api/test/threads', '/api/hunter-custom', '/api/studio-state'], true)) {
        $maxBodyBytes = $route === '/api/studio-state'
            ? 2097152
            : ($route === '/api/hunter-custom' ? 65536 : 16384);
        $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($contentLength > $maxBodyBytes) {
            integration_send_json(['ok' => false, 'error' => 'Request terlalu besar.'], 413);
        }
        if (!str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {
            integration_send_json(['ok' => false, 'error' => 'Content-Type harus application/json.'], 415);
        }
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || strlen($rawBody) > $maxBodyBytes) {
            integration_send_json(['ok' => false, 'error' => 'Tidak dapat membaca request JSON.'], 400);
        }
        try {
            $input = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            integration_send_json(['ok' => false, 'error' => 'Request bukan JSON yang valid.'], 400);
        }
        if (!is_array($input)) {
            integration_send_json(['ok' => false, 'error' => 'Format request harus berupa object JSON.'], 400);
        }

        if ($route === '/api/credentials') {
            integration_send_json(integration_save_credentials($input));
        }

        if ($route === '/api/hunter-custom') {
            integration_send_json(['ok' => true, 'config' => hunter_save_custom_config($input)]);
        }

        if ($route === '/api/studio-state') {
            integration_write_json_file(integration_studio_state_path(), $input);
            integration_send_json(['ok' => true]);
        }

        $connector = $route === '/api/test/brave' ? 'brave' : 'threads';
        $credentials = integration_read_credentials();
        $result = $connector === 'brave'
            ? integration_test_brave($credentials)
            : integration_test_threads($credentials);
        $result['checked_at'] = gmdate('c');
        $statuses = integration_read_status();
        $statuses[$connector] = $result;
        integration_write_json_file(integration_status_path(), $statuses);
        integration_send_json(['ok' => true, 'connector' => $result]);
    }

    integration_send_json(['ok' => false, 'error' => 'Endpoint tidak ditemukan.'], 404);
} catch (Throwable $exception) {
    integration_send_json(['ok' => false, 'error' => $exception->getMessage()], 500);
}
