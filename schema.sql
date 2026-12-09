CREATE TABLE IF NOT EXISTS processed_posts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    post_url TEXT NOT NULL UNIQUE,
    platform TEXT NOT NULL,
    raw_text TEXT NOT NULL,
    created_at TEXT NOT NULL,
    is_valid_lead INTEGER NOT NULL DEFAULT 0,
    lead_json TEXT,
    notification_status TEXT NOT NULL DEFAULT 'not_required'
        CHECK (notification_status IN ('not_required', 'pending', 'sent')),
    last_error TEXT,
    notified_at TEXT
);

CREATE INDEX IF NOT EXISTS idx_processed_posts_notification_status
    ON processed_posts (notification_status);
