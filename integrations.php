<?php
declare(strict_types=1);

function load_optional_integration_credentials(array $config): array
{
    $credentials = [];
    $credentialsPath = __DIR__ . DIRECTORY_SEPARATOR . 'credentials.local.json';
    if (is_file($credentialsPath)) {
        $json = file_get_contents($credentialsPath);
        if ($json === false) {
            throw new RuntimeException('Tidak dapat membaca credentials.local.json.');
        }
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('credentials.local.json bukan JSON yang valid.', 0, $exception);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Format credentials.local.json tidak sesuai.');
        }
        $credentials = $decoded;
    }

    $getSecret = static function (string $environmentName, array $values, string $configValue = ''): string {
        $environmentValue = getenv($environmentName);
        if (is_string($environmentValue) && trim($environmentValue) !== '') {
            return trim($environmentValue);
        }
        if ($configValue !== '') {
            return $configValue;
        }
        $storedValue = $values[$environmentName] ?? '';
        return is_string($storedValue) ? trim($storedValue) : '';
    };

    $config['threads_access_token'] = $getSecret(
        'THREADS_ACCESS_TOKEN',
        ['THREADS_ACCESS_TOKEN' => $credentials['threads_access_token'] ?? ''],
        trim((string) ($config['threads_access_token'] ?? ''))
    );

    $search = is_array($config['search'] ?? null) ? $config['search'] : [];
    $search['brave_api_key'] = $getSecret(
        'BRAVE_SEARCH_API_KEY',
        ['BRAVE_SEARCH_API_KEY' => $credentials['brave_search_api_key'] ?? ''],
        trim((string) ($search['brave_api_key'] ?? $config['brave_search_api_key'] ?? ''))
    );
    $search['brave_api_endpoint'] = (string) (
        $search['brave_api_endpoint'] ?? 'https://api.search.brave.com/res/v1/web/search'
    );
    $search['max_queries_per_run'] = max(1, (int) ($search['max_queries_per_run'] ?? 12));
    $config['search'] = $search;

    return $config;
}
