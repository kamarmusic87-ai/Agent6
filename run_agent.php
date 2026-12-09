<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("CLI only.\n");
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'database.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'scraper.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ai_filter.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'notifier.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'integrations.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'hunter_config.php';

function log_progress(string $message): void
{
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL);
}

function run_browser_agent(array $config): void
{
    $browser = $config['browser'] ?? [];
    if (($browser['enabled'] ?? false) !== true) {
        log_progress('Browser Agent dinonaktifkan; konektor RSS dan API tetap diproses.');
        return;
    }

    $scriptPath = (string) ($browser['script_path'] ?? '');
    $outputPath = (string) ($browser['output_path'] ?? '');
    if ($scriptPath === '' || !is_file($scriptPath) || $outputPath === '') {
        throw new RuntimeException('Konfigurasi atau file Browser Agent tidak lengkap.');
    }
    if (is_file($outputPath) && !unlink($outputPath)) {
        throw new RuntimeException('Tidak dapat membersihkan hasil Browser Agent dari siklus sebelumnya.');
    }

    $nodeCommand = trim((string) ($browser['node_command'] ?? 'node'));
    if ($nodeCommand === '') {
        throw new RuntimeException('NODE_COMMAND belum diatur.');
    }

    log_progress('Menjalankan Browser Agent Edge untuk hasil pencarian publik terbaru.');
    $command = escapeshellarg($nodeCommand) . ' ' . escapeshellarg($scriptPath);
    passthru($command, $exitCode);
    if ($exitCode !== 0) {
        throw new RuntimeException('Browser Agent berakhir dengan kode ' . $exitCode . '.');
    }
}

function send_pending_notifications(PDO $pdo, array $config): array
{
    $result = ['sent' => 0, 'errors' => 0];
    foreach (get_pending_notifications($pdo) as $row) {
        try {
            $lead = json_decode((string) $row['lead_json'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($lead) || ($lead['is_valid_lead'] ?? false) !== true) {
                throw new RuntimeException('Data lead tersimpan tidak valid.');
            }

            send_telegram_notification([
                'post_url' => $row['post_url'],
                'platform' => $row['platform'],
                'raw_text' => $row['raw_text'],
            ], $lead, $config);
            update_notification_status($pdo, (int) $row['id'], true);
            $result['sent']++;
            log_progress('Notifikasi tertunda berhasil dikirim: ' . $row['post_url']);
        } catch (Throwable $exception) {
            update_notification_status($pdo, (int) $row['id'], false, substr($exception->getMessage(), 0, 1000));
            $result['errors']++;
            log_progress('Gagal mengirim notifikasi tertunda: ' . $exception->getMessage());
        }
    }

    return $result;
}

function run_job_hunting_agent(array $config): int
{
    if (trim((string) ($config['telegram']['bot_token'] ?? '')) === ''
        || trim((string) ($config['telegram']['chat_id'] ?? '')) === '') {
        throw new RuntimeException('Isi TELEGRAM_BOT_TOKEN dan TELEGRAM_CHAT_ID terlebih dahulu.');
    }

    $provider = strtolower((string) ($config['ai']['provider'] ?? 'gemini'));
    $aiKeyName = $provider === 'openai' ? 'openai_api_key' : 'gemini_api_key';
    if (!in_array($provider, ['gemini', 'openai'], true)
        || trim((string) ($config['ai'][$aiKeyName] ?? '')) === '') {
        throw new RuntimeException('Atur AI_PROVIDER dan API key provider AI yang dipilih.');
    }

    $lockPath = (string) $config['lock_path'];
    $lockHandle = fopen($lockPath, 'c');
    if ($lockHandle === false) {
        throw new RuntimeException('Tidak dapat membuka file lock proses.');
    }
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        fclose($lockHandle);
        log_progress('Agent sudah berjalan; proses ini dihentikan agar tidak tumpang tindih.');
        return 0;
    }

    try {
        $pdo = open_agent_database((string) $config['database_path']);
        log_progress('Agent dimulai. Provider AI: ' . $provider . '.');

        $pendingResult = send_pending_notifications($pdo, $config);
        $sentCount = $pendingResult['sent'];
        $errorCount = $pendingResult['errors'];

        try {
            run_browser_agent($config);
        } catch (Throwable $exception) {
            $errorCount++;
            log_progress('Browser Agent gagal; RSS tetap akan diproses: ' . $exception->getMessage());
        }

        $posts = fetch_recent_posts($config);
        log_progress(sprintf('Semua konektor menemukan %d kandidat sebelum deduplikasi database.', count($posts)));

        $processedCount = 0;
        $leadCount = 0;
        foreach ($posts as $post) {
            if (processed_post_exists($pdo, $post['post_url'])) {
                log_progress('Lewati duplikat: ' . $post['post_url']);
                continue;
            }

            try {
                $lead = analyze_post_with_ai($post, $config);
                $rowId = save_processed_post($pdo, $post, $lead);
                if ($rowId === null) {
                    log_progress('Postingan sudah diproses oleh proses lain: ' . $post['post_url']);
                    continue;
                }
                $processedCount++;

                if (($lead['is_valid_lead'] ?? false) !== true) {
                    log_progress('Bukan lead klien: ' . $post['post_url']);
                    continue;
                }

                $leadCount++;
                try {
                    send_telegram_notification($post, $lead, $config);
                    update_notification_status($pdo, $rowId, true);
                    $sentCount++;
                    log_progress(sprintf(
                        'Lead %s (%s) di %s dikirim ke Telegram.',
                        $lead['category'],
                        $post['platform'],
                        $lead['location']
                    ));
                } catch (Throwable $exception) {
                    update_notification_status($pdo, $rowId, false, substr($exception->getMessage(), 0, 1000));
                    $errorCount++;
                    log_progress('Lead tersimpan; Telegram gagal dan akan dicoba ulang: ' . $exception->getMessage());
                }
            } catch (Throwable $exception) {
                $errorCount++;
                log_progress('Gagal memproses ' . $post['post_url'] . ': ' . $exception->getMessage());
            }
        }

        log_progress(sprintf(
            'Selesai. Kandidat diproses: %d; lead valid: %d; notifikasi terkirim: %d; error: %d.',
            $processedCount,
            $leadCount,
            $sentCount,
            $errorCount
        ));
        return $errorCount > 0 ? 1 : 0;
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}

try {
    $config = require __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
    $config = load_optional_integration_credentials($config);
    $config = hunter_apply_config_overrides($config);
    date_default_timezone_set((string) ($config['timezone'] ?? 'Asia/Jakarta'));
    exit(run_job_hunting_agent($config));
} catch (Throwable $exception) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] FATAL: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
