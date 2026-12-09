<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'http.php';

function send_telegram_notification(array $post, array $lead, array $config): void
{
    $telegram = $config['telegram'];
    $botToken = trim((string) ($telegram['bot_token'] ?? ''));
    $chatId = trim((string) ($telegram['chat_id'] ?? ''));
    if ($botToken === '' || $chatId === '') {
        throw new RuntimeException('TELEGRAM_BOT_TOKEN dan TELEGRAM_CHAT_ID wajib diatur.');
    }

    $url = (string) ($post['post_url'] ?? '');
    if (!filter_var($url, FILTER_VALIDATE_URL) || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
        throw new RuntimeException('URL postingan tidak valid; notifikasi dibatalkan.');
    }

    $message = implode("\n", [
        '*Lead Whoofstudio Baru*',
        '*Platform:* ' . telegram_markdown_v2_escape((string) ($post['platform'] ?? 'Tidak diketahui')),
        '*Kategori:* ' . telegram_markdown_v2_escape((string) ($lead['category'] ?? 'Tidak diketahui')),
        '*Lokasi:* ' . telegram_markdown_v2_escape((string) ($lead['location'] ?? 'Tidak disebutkan')),
        '*Anggaran:* ' . telegram_markdown_v2_escape((string) ($lead['budget'] ?? 'Tidak disebutkan')),
        '*Tenggat:* ' . telegram_markdown_v2_escape((string) ($lead['deadline'] ?? 'Tidak disebutkan')),
        '',
        '*Ringkasan kebutuhan:*',
        telegram_markdown_v2_escape((string) ($lead['summary'] ?? '')),
        '',
        '*Alasan cocok:*',
        telegram_markdown_v2_escape((string) ($lead['fit_reason'] ?? '')),
        '',
        '*Postingan asli:* [Buka postingan](' . telegram_markdown_v2_escape_url($url) . ')',
        '',
        '*Draf pitching \\(tinjau dan kirim manual\\):*',
        telegram_markdown_v2_escape((string) ($lead['pitch_draft'] ?? '')),
    ]);

    if (strlen($message) > 4000) {
        throw new RuntimeException('Pesan notifikasi terlalu panjang untuk dikirim dengan aman.');
    }

    $response = http_post_json(
        rtrim((string) $telegram['endpoint'], '/') . '/bot' . $botToken . '/sendMessage',
        [],
        [
            'chat_id' => $chatId,
            'text' => $message,
            'parse_mode' => 'MarkdownV2',
            'disable_web_page_preview' => true,
        ],
        (int) $config['http_timeout_seconds'],
        (int) $config['rate_limit_seconds']
    );

    if (($response['ok'] ?? false) !== true) {
        throw new RuntimeException('Telegram menolak notifikasi.');
    }
}

function telegram_markdown_v2_escape(string $text): string
{
    return str_replace(
        ['\\', '_', '*', '[', ']', '(', ')', '~', '`', '>', '#', '+', '-', '=', '|', '{', '}', '.', '!'],
        ['\\\\', '\\_', '\\*', '\\[', '\\]', '\\(', '\\)', '\\~', '\\`', '\\>', '\\#', '\\+', '\\-', '\\=', '\\|', '\\{', '\\}', '\\.', '\\!'],
        $text
    );
}

function telegram_markdown_v2_escape_url(string $url): string
{
    return str_replace(['\\', ')'], ['\\\\', '\\)'], $url);
}
