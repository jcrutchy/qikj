<?php
declare(strict_types=1);

/**
 * Thin PDO/SQLite wrapper. This is qikj's local cache - the whole point is that
 * the UI reads from here (fast, no network) and only talks to Jira on an
 * explicit sync or save action.
 */
class Database
{
    public PDO $pdo;

    public function __construct(string $path)
    {
        $this->pdo = new PDO('sqlite:' . $path);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA journal_mode = WAL;');
        $this->initSchema();
    }

    private function initSchema(): void
    {
        // Field discovery cache - populated from /rest/api/2/field.
        // This is what lets qikj work against any Jira Cloud instance without
        // hardcoding customfield_xxxxx IDs.
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS fields (
                field_id TEXT PRIMARY KEY,
                name TEXT NOT NULL,
                schema_type TEXT,
                custom INTEGER DEFAULT 0,
                orderable INTEGER DEFAULT 0,
                navigable INTEGER DEFAULT 0,
                searchable INTEGER DEFAULT 0,
                cached_at TEXT
            );
        ");

        // Issue cache. created_at / created_by are immutable once set and are
        // never re-fetched after the first sync - only the mutable fields
        // (status, assignee, summary, etc) get refreshed on subsequent syncs.
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS issues (
                jira_key TEXT PRIMARY KEY,
                project_key TEXT,
                issue_type TEXT,
                summary TEXT,
                status TEXT,
                assignee TEXT,
                priority TEXT,
                description TEXT,
                created_at TEXT,
                created_by TEXT,
                updated_at TEXT,
                raw_fields TEXT,
                dirty_fields TEXT,
                is_dirty INTEGER DEFAULT 0,
                last_synced_at TEXT,
                last_local_edit_at TEXT
            );
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS sync_meta (
                key TEXT PRIMARY KEY,
                value TEXT
            );
        ");
    }

    public function getMeta(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM sync_meta WHERE key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $row['value'] : null;
    }

    public function setMeta(string $key, string $value): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO sync_meta (key, value) VALUES (:key, :value)
            ON CONFLICT(key) DO UPDATE SET value = excluded.value
        ');
        $stmt->execute(['key' => $key, 'value' => $value]);
    }
}
