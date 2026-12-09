<?php
declare(strict_types=1);

function open_agent_database(string $databasePath): PDO
{
    if (!extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('PHP PDO SQLite extension belum aktif.');
    }

    $databaseDirectory = dirname($databasePath);
    if (!is_dir($databaseDirectory) || !is_writable($databaseDirectory)) {
        throw new RuntimeException('Folder database tidak ditemukan atau tidak dapat ditulis: ' . $databaseDirectory);
    }

    $pdo = new PDO('sqlite:' . $databasePath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA journal_mode = WAL');

    $schemaPath = __DIR__ . DIRECTORY_SEPARATOR . 'schema.sql';
    $schema = file_get_contents($schemaPath);
    if ($schema === false) {
        throw new RuntimeException('Tidak dapat membaca schema.sql.');
    }

    $pdo->exec($schema);
    return $pdo;
}

function processed_post_exists(PDO $pdo, string $postUrl): bool
{
    $statement = $pdo->prepare('SELECT 1 FROM processed_posts WHERE post_url = :post_url LIMIT 1');
    $statement->execute(['post_url' => $postUrl]);
    return $statement->fetchColumn() !== false;
}

function save_processed_post(PDO $pdo, array $post, array $lead): ?int
{
    $isValidLead = ($lead['is_valid_lead'] ?? false) === true;
    $leadJson = json_encode($lead, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    $statement = $pdo->prepare(
        'INSERT OR IGNORE INTO processed_posts
            (post_url, platform, raw_text, created_at, is_valid_lead, lead_json, notification_status)
         VALUES
            (:post_url, :platform, :raw_text, :created_at, :is_valid_lead, :lead_json, :notification_status)'
    );
    $statement->execute([
        'post_url' => $post['post_url'],
        'platform' => $post['platform'],
        'raw_text' => $post['raw_text'],
        'created_at' => gmdate('c'),
        'is_valid_lead' => $isValidLead ? 1 : 0,
        'lead_json' => $leadJson,
        'notification_status' => $isValidLead ? 'pending' : 'not_required',
    ]);

    if ($statement->rowCount() === 0) {
        return null;
    }

    return (int) $pdo->lastInsertId();
}

function get_pending_notifications(PDO $pdo, int $limit = 100): array
{
    $statement = $pdo->prepare(
        'SELECT id, post_url, platform, raw_text, lead_json
         FROM processed_posts
         WHERE notification_status = :status AND is_valid_lead = 1
         ORDER BY id ASC
         LIMIT :limit'
    );
    $statement->bindValue(':status', 'pending', PDO::PARAM_STR);
    $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll();
}

function update_notification_status(PDO $pdo, int $id, bool $sent, ?string $error = null): void
{
    $statement = $pdo->prepare(
        'UPDATE processed_posts
         SET notification_status = :status,
             last_error = :last_error,
             notified_at = :notified_at
         WHERE id = :id'
    );
    $statement->execute([
        'status' => $sent ? 'sent' : 'pending',
        'last_error' => $sent ? null : $error,
        'notified_at' => $sent ? gmdate('c') : null,
        'id' => $id,
    ]);
}
