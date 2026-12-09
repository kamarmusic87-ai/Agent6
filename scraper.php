<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'http.php';

function fetch_recent_posts(array $config): array
{
    $postsByUrl = [];
    foreach (fetch_threads_api_posts($config) as $post) {
        $postsByUrl[$post['post_url']] = $post;
    }

    foreach (fetch_brave_search_posts($config) as $post) {
        $postsByUrl[$post['post_url']] ??= $post;
    }

    foreach (fetch_google_alerts_posts($config) as $post) {
        $postsByUrl[$post['post_url']] ??= $post;
    }

    foreach (fetch_browser_agent_posts($config) as $post) {
        $postsByUrl[$post['post_url']] ??= $post;
    }

    $maxCandidates = max(1, (int) ($config['max_candidates_per_run'] ?? 50));
    return array_slice(array_values($postsByUrl), 0, $maxCandidates);
}

function load_browser_source_settings(): array
{
    $settingsPath = __DIR__ . DIRECTORY_SEPARATOR . 'browser_sources.json';
    $json = file_get_contents($settingsPath);
    if ($json === false) {
        throw new RuntimeException('Tidak dapat membaca browser_sources.json.');
    }

    try {
        $settings = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('browser_sources.json bukan JSON yang valid.', 0, $exception);
    }

    if (!is_array($settings)
        || !is_array($settings['keywords'] ?? null)
        || !is_array($settings['sites'] ?? null)) {
        throw new RuntimeException('browser_sources.json harus berisi daftar keywords dan sites.');
    }

    return $settings;
}

function fetch_threads_api_posts(array $config): array
{
    $accessToken = trim((string) ($config['threads_access_token'] ?? ''));
    if ($accessToken === '') {
        return [];
    }

    $settings = load_browser_source_settings();
    $keywords = $settings['threads_api_keywords'] ?? $settings['keywords'];
    if (!is_array($keywords)) {
        throw new RuntimeException('threads_api_keywords harus berupa daftar kata kunci.');
    }

    $keywords = array_values(array_unique(array_filter(
        $keywords,
        static fn ($keyword): bool => is_string($keyword) && trim($keyword) !== ''
    )));
    if ($keywords === []) {
        return [];
    }
    $maxQueries = min(20, max(1, (int) ($config['threads_api_max_queries_per_run'] ?? 12)));
    $runSlot = intdiv(time(), 2 * 60 * 60);
    $firstIndex = ($runSlot * $maxQueries) % count($keywords);
    $scheduledKeywords = [];
    for ($index = 0; $index < min($maxQueries, count($keywords)); $index++) {
        $scheduledKeywords[] = $keywords[($firstIndex + $index) % count($keywords)];
    }
    $posts = [];

    foreach ($scheduledKeywords as $keyword) {
        $query = http_build_query([
            'q' => trim($keyword),
            'search_type' => 'RECENT',
            'search_mode' => 'KEYWORD',
            'media_type' => 'TEXT',
            'fields' => 'id,text,media_type,permalink,timestamp,username',
            'limit' => 25,
            'since' => time() - 86400,
            'until' => time(),
            'access_token' => $accessToken,
        ], '', '&', PHP_QUERY_RFC3986);

        try {
            $body = http_get_text(
                'https://graph.threads.com/v1.0/keyword_search?' . $query,
                ['Accept: application/json'],
                (int) $config['http_timeout_seconds'],
                (int) $config['rate_limit_seconds']
            );
            $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($response) || !is_array($response['data'] ?? null)) {
                throw new RuntimeException('Respons Threads Keyword Search tidak memiliki daftar data.');
            }
        } catch (Throwable $exception) {
            $error = str_replace($accessToken, '[redacted]', $exception->getMessage());
            fwrite(STDERR, 'Threads API berhenti pada kata kunci "' . $keyword . '": ' . $error . PHP_EOL);
            break;
        }

        foreach ($response['data'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $url = trim((string) ($item['permalink'] ?? ''));
            $text = trim((string) ($item['text'] ?? ''));
            if ($url === '' || $text === '' || platform_from_post_url($url) !== 'Threads') {
                continue;
            }

            $rawText = implode("\n", array_filter([
                !empty($item['username']) ? 'Pengguna: @' . trim((string) $item['username']) : '',
                'Postingan: ' . $text,
                !empty($item['timestamp']) ? 'Waktu publikasi: ' . trim((string) $item['timestamp']) : '',
            ]));
            $posts[$url] = [
                'post_url' => $url,
                'platform' => 'Threads',
                'raw_text' => function_exists('mb_substr')
                    ? mb_substr($rawText, 0, 5000, 'UTF-8')
                    : substr($rawText, 0, 5000),
            ];
        }
    }

    return array_values($posts);
}

function fetch_brave_search_posts(array $config): array
{
    $search = is_array($config['search'] ?? null) ? $config['search'] : [];
    $apiKey = trim((string) ($search['brave_api_key'] ?? $config['brave_search_api_key'] ?? ''));
    if ($apiKey === '') {
        return [];
    }

    $settings = load_browser_source_settings();
    $pairs = [];
    foreach ($settings['keywords'] as $keyword) {
        if (!is_string($keyword) || trim($keyword) === '') {
            continue;
        }
        foreach ($settings['sites'] as $site) {
            if (!is_array($site)
                || !is_string($site['platform'] ?? null)
                || !is_string($site['query'] ?? null)) {
                continue;
            }
            $pairs[] = ['keyword' => trim($keyword), 'site' => $site];
        }
    }
    if ($pairs === []) {
        return [];
    }

    $maxQueries = min(20, max(1, (int) ($search['max_queries_per_run'] ?? 12)));
    $runSlot = intdiv(time(), 2 * 60 * 60);
    $firstIndex = ($runSlot * $maxQueries) % count($pairs);
    $scheduledPairs = [];
    for ($index = 0; $index < min($maxQueries, count($pairs)); $index++) {
        $scheduledPairs[] = $pairs[($firstIndex + $index) % count($pairs)];
    }

    $endpoint = (string) ($search['brave_api_endpoint'] ?? 'https://api.search.brave.com/res/v1/web/search');
    $posts = [];
    foreach ($scheduledPairs as $pair) {
        $query = implode(' ', [
            $pair['site']['query'],
            '"' . $pair['keyword'] . '"',
            (string) ($settings['location_query'] ?? ''),
        ]);
        $url = rtrim($endpoint, '?') . '?' . http_build_query([
            'q' => $query,
            'count' => 5,
            'country' => 'ID',
            'search_lang' => 'id',
            'ui_lang' => 'id-ID',
            'freshness' => 'pd',
        ], '', '&', PHP_QUERY_RFC3986);

        try {
            $body = http_get_text(
                $url,
                ['Accept: application/json', 'X-Subscription-Token: ' . $apiKey],
                (int) $config['http_timeout_seconds'],
                (int) $config['rate_limit_seconds']
            );
            $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $results = $response['web']['results'] ?? null;
            if (!is_array($results)) {
                throw new RuntimeException('Respons Brave Search tidak memiliki daftar web results.');
            }
        } catch (Throwable $exception) {
            $error = str_replace($apiKey, '[redacted]', $exception->getMessage());
            fwrite(STDERR, 'Brave Search berhenti pada sumber ' . $pair['site']['platform'] . ': ' . $error . PHP_EOL);
            break;
        }

        foreach ($results as $result) {
            if (!is_array($result)) {
                continue;
            }
            $postUrl = trim((string) ($result['url'] ?? ''));
            $platform = platform_from_post_url($postUrl);
            if ($platform !== $pair['site']['platform'] || isset($posts[$postUrl])) {
                continue;
            }

            $rawText = implode("\n", array_filter([
                !empty($result['title']) ? 'Judul: ' . trim((string) $result['title']) : '',
                !empty($result['description']) ? 'Cuplikan: ' . trim((string) $result['description']) : '',
                !empty($result['age']) ? 'Waktu publikasi: ' . trim((string) $result['age']) : '',
            ]));
            if ($rawText === '') {
                continue;
            }
            $posts[$postUrl] = [
                'post_url' => $postUrl,
                'platform' => $platform,
                'raw_text' => function_exists('mb_substr')
                    ? mb_substr($rawText, 0, 5000, 'UTF-8')
                    : substr($rawText, 0, 5000),
            ];
        }
    }

    return array_values($posts);
}

function fetch_google_alerts_posts(array $config): array
{
    $feedUrls = $config['google_alerts_rss_urls'] ?? [];
    if (!is_array($feedUrls) || $feedUrls === []) {
        return [];
    }
    if (!function_exists('simplexml_load_string')) {
        throw new RuntimeException('PHP SimpleXML extension dibutuhkan untuk membaca RSS Google Alerts.');
    }

    $posts = [];
    foreach ($feedUrls as $feedUrl) {
        if (!is_string($feedUrl) || !is_google_alert_feed_url($feedUrl)) {
            fwrite(STDERR, "Lewati URL feed Google Alerts yang tidak valid; gunakan https://www.google.com/alerts/feeds/...\n");
            continue;
        }

        try {
            $feedContent = http_get_text(
                $feedUrl,
                ['Accept: application/rss+xml, application/atom+xml, application/xml, text/xml'],
                (int) $config['http_timeout_seconds'],
                (int) $config['rate_limit_seconds']
            );
            $feedItems = parse_google_alert_feed($feedContent);
            foreach ($feedItems as $item) {
                $url = unwrap_google_alert_url($item['url']);
                $platform = platform_from_post_url($url);
                if ($platform === null) {
                    continue;
                }

                $rawText = implode("\n", array_filter([
                    $item['title'] !== '' ? 'Judul: ' . $item['title'] : '',
                    $item['description'] !== '' ? 'Cuplikan: ' . $item['description'] : '',
                    $item['published_at'] !== '' ? 'Waktu publikasi: ' . $item['published_at'] : '',
                ]));
                if ($rawText !== '') {
                    $posts[$url] = [
                        'post_url' => $url,
                        'platform' => $platform,
                        'raw_text' => $rawText,
                    ];
                }
            }
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Gagal membaca salah satu feed Google Alerts: ' . $exception->getMessage() . PHP_EOL);
        }
    }

    return array_values($posts);
}

function is_google_alert_feed_url(string $url): bool
{
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
        return false;
    }

    $host = strtolower((string) ($parts['host'] ?? ''));
    $path = (string) ($parts['path'] ?? '');
    return ($host === 'google.com' || $host === 'www.google.com')
        && str_starts_with($path, '/alerts/feeds/');
}

function parse_google_alert_feed(string $feedContent): array
{
    $previousErrorMode = libxml_use_internal_errors(true);
    try {
        $xml = simplexml_load_string($feedContent, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        $xmlErrors = libxml_get_errors();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrorMode);
    }

    if ($xml === false) {
        $details = isset($xmlErrors[0]) ? trim($xmlErrors[0]->message) : 'format XML tidak dikenal';
        throw new RuntimeException('RSS Google Alerts tidak valid: ' . $details);
    }

    $items = [];
    if (isset($xml->channel->item)) {
        foreach ($xml->channel->item as $item) {
            $items[] = $item;
        }
    } elseif (isset($xml->entry)) {
        foreach ($xml->entry as $item) {
            $items[] = $item;
        }
    }

    $parsedItems = [];
    foreach ($items as $item) {
        $url = '';
        if (isset($item->link['href'])) {
            $url = (string) $item->link['href'];
        } elseif (isset($item->link)) {
            $url = trim((string) $item->link);
        }

        $description = isset($item->description)
            ? (string) $item->description
            : (string) ($item->summary ?? '');
        $publishedAt = isset($item->pubDate)
            ? (string) $item->pubDate
            : (string) ($item->updated ?? '');

        if ($url === '') {
            continue;
        }

        $parsedItems[] = [
            'url' => $url,
            'title' => clean_feed_text((string) ($item->title ?? '')),
            'description' => clean_feed_text($description),
            'published_at' => clean_feed_text($publishedAt),
        ];
    }

    return $parsedItems;
}

function clean_feed_text(string $text): string
{
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim((string) preg_replace('/\s+/u', ' ', $text));
}

function unwrap_google_alert_url(string $url): string
{
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return $url;
    }

    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($host !== 'google.com' && $host !== 'www.google.com') {
        return $url;
    }

    parse_str((string) ($parts['query'] ?? ''), $query);
    foreach (['url', 'q'] as $parameter) {
        $targetUrl = $query[$parameter] ?? null;
        if (is_string($targetUrl) && filter_var($targetUrl, FILTER_VALIDATE_URL)) {
            return $targetUrl;
        }
    }

    return $url;
}

function fetch_browser_agent_posts(array $config): array
{
    $outputPath = (string) ($config['browser']['output_path'] ?? '');
    if ($outputPath === '' || !is_file($outputPath)) {
        return [];
    }

    $json = file_get_contents($outputPath);
    if ($json === false) {
        throw new RuntimeException('Tidak dapat membaca hasil Browser Agent.');
    }

    try {
        $items = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('File hasil Browser Agent bukan JSON yang valid.', 0, $exception);
    }
    if (!is_array($items)) {
        throw new RuntimeException('Format hasil Browser Agent tidak sesuai.');
    }

    $posts = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $url = trim((string) ($item['post_url'] ?? ''));
        $rawText = trim((string) ($item['raw_text'] ?? ''));
        $platform = platform_from_post_url($url);
        if ($platform === null || $rawText === '') {
            continue;
        }

        $posts[$url] = [
            'post_url' => $url,
            'platform' => $platform,
            'raw_text' => $rawText,
        ];
    }

    return array_values($posts);
}

function platform_from_post_url(string $url): ?string
{
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
        return null;
    }

    $host = strtolower((string) ($parts['host'] ?? ''));
    $path = (string) ($parts['path'] ?? '');

    if ($host === 'threads.com' || str_ends_with($host, '.threads.com')
        || $host === 'threads.net' || str_ends_with($host, '.threads.net')) {
        return 'Threads';
    }
    if (($host === 'instagram.com' || str_ends_with($host, '.instagram.com'))
        && preg_match('~^/(?:p|reel|tv)/~', $path) === 1) {
        return 'Instagram';
    }
    if (($host === 'linkedin.com' || str_ends_with($host, '.linkedin.com'))
        && (str_contains($path, '/posts/')
            || str_contains($path, '/feed/update/')
            || str_contains($path, '/jobs/view/'))) {
        return 'LinkedIn';
    }
    if (($host === 'projects.co.id' || str_ends_with($host, '.projects.co.id'))
        && str_contains($path, '/public/browse_projects/')) {
        return 'Projects.co.id';
    }
    if ($host === 'sribu.com' || str_ends_with($host, '.sribu.com')) {
        return 'Sribu';
    }
    if (($host === 'upwork.com' || str_ends_with($host, '.upwork.com'))
        && (str_contains($path, '/jobs/') || str_contains($path, '/freelance-jobs/'))) {
        return 'Upwork';
    }
    if (($host === 'freelancer.com' || str_ends_with($host, '.freelancer.com'))
        && str_contains($path, '/projects/')) {
        return 'Freelancer';
    }
    if (($host === 'x.com' || str_ends_with($host, '.x.com'))
        && preg_match('~/(?:[^/]+/)?status/\d+~', $path) === 1) {
        return 'X';
    }

    return null;
}
