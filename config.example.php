<?php
declare(strict_types=1);

$env = static function (string $name, string $fallback = ''): string {
    $value = getenv($name);
    return $value === false || $value === '' ? $fallback : $value;
};

$localCredentials = [
    'ai_provider' => 'gemini',
    'gemini_api_key' => '',
    'openai_api_key' => '',
    'telegram_bot_token' => '',
    'telegram_chat_id' => '',
    'threads_access_token' => '',
    'brave_search_api_key' => '',
    'google_alerts_rss_urls' => [],
];

$credentialFile = __DIR__ . DIRECTORY_SEPARATOR . 'credentials.local.json';
if (is_file($credentialFile)) {
    $credentialJson = file_get_contents($credentialFile);
    if ($credentialJson === false) {
        throw new RuntimeException('Tidak dapat membaca credentials.local.json.');
    }
    try {
        $storedCredentials = json_decode($credentialJson, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('credentials.local.json bukan JSON yang valid.', 0, $exception);
    }
    if (!is_array($storedCredentials)) {
        throw new RuntimeException('Format credentials.local.json tidak sesuai.');
    }

    foreach ([
        'ai_provider',
        'gemini_api_key',
        'openai_api_key',
        'telegram_bot_token',
        'telegram_chat_id',
        'threads_access_token',
        'brave_search_api_key',
    ] as $name) {
        if (isset($storedCredentials[$name]) && is_string($storedCredentials[$name])) {
            $localCredentials[$name] = $storedCredentials[$name];
        }
    }
    if (isset($storedCredentials['google_alerts_rss_urls']) && is_array($storedCredentials['google_alerts_rss_urls'])) {
        $localCredentials['google_alerts_rss_urls'] = $storedCredentials['google_alerts_rss_urls'];
    }
}

return [
    'timezone' => 'Asia/Jakarta',
    'database_path' => __DIR__ . DIRECTORY_SEPARATOR . 'database.sqlite',
    'rate_limit_seconds' => 1,
    'http_timeout_seconds' => 40,
    'max_candidates_per_run' => 50,
    'lock_path' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'whoofstudio-job-hunting-agent.lock',

    'google_alerts_rss_urls' => $localCredentials['google_alerts_rss_urls'],
    'threads_access_token' => $env('THREADS_ACCESS_TOKEN', $localCredentials['threads_access_token']),
    'search' => [
        'brave_api_key' => $env('BRAVE_SEARCH_API_KEY', $localCredentials['brave_search_api_key']),
        'brave_api_endpoint' => 'https://api.search.brave.com/res/v1/web/search',
        'max_queries_per_run' => 12,
    ],

    'browser' => [
        'enabled' => true,
        'node_command' => $env('NODE_COMMAND', 'node'),
        'script_path' => __DIR__ . DIRECTORY_SEPARATOR . 'browser_agent.mjs',
        'output_path' => __DIR__ . DIRECTORY_SEPARATOR . 'browser_posts.json',
    ],

    'ai' => [
        'provider' => strtolower($env('AI_PROVIDER', $localCredentials['ai_provider'])),
        'gemini_api_key' => $env('GEMINI_API_KEY', $localCredentials['gemini_api_key']),
        'gemini_model' => $env('GEMINI_MODEL', 'gemini-2.5-flash'),
        'gemini_endpoint' => 'https://generativelanguage.googleapis.com/v1beta',
        'openai_api_key' => $env('OPENAI_API_KEY', $localCredentials['openai_api_key']),
        'openai_model' => $env('OPENAI_MODEL', 'gpt-4o-mini'),
        'openai_endpoint' => 'https://api.openai.com/v1/chat/completions',
        'max_input_chars' => 6000,
    ],

    'telegram' => [
        'bot_token' => $env('TELEGRAM_BOT_TOKEN', $localCredentials['telegram_bot_token']),
        'chat_id' => $env('TELEGRAM_CHAT_ID', $localCredentials['telegram_chat_id']),
        'endpoint' => 'https://api.telegram.org',
    ],
];
