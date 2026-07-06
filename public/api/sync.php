<?php
declare(strict_types=1);
require_once __DIR__ . '/../../backend/bootstrap.php';

header('Content-Type: application/json');

/** @var Database $db */
$db = $GLOBALS['qikj_db'];
/** @var JiraClient $jira */
$jira = $GLOBALS['qikj_jira'];
$config = $GLOBALS['qikj_config'];

$full = isset($_GET['full']);
$projectKey = $config['project_key'];

// Immutable fields are only ever needed the first time we see an issue.
// Mutable fields get re-pulled on every sync. Keeping these separate is what
// avoids re-querying things like creation date/user on every refresh.
$mutableFields = ['summary', 'status', 'assignee', 'priority', 'description', 'updated', 'issuetype', 'project'];
$immutableFields = ['created', 'creator'];

$lastSync = $db->getMeta('last_sync_' . $projectKey);

$jql = "project = \"$projectKey\"";
if (!$full && $lastSync) {
    $jql .= ' AND updated >= "' . date('Y-m-d H:i', strtotime($lastSync)) . '"';
}
$jql .= ' ORDER BY updated DESC';

try {
    $startAt = 0;
    $total = 0;
    $processed = 0;
    $skippedDirty = 0;

    do {
        $result = $jira->searchIssues($jql, array_merge($mutableFields, $immutableFields), $startAt, 50);
        $issues = $result['issues'] ?? [];
        $total = $result['total'] ?? count($issues);

        foreach ($issues as $issue) {
            if (upsert_issue($db, $issue)) {
                $processed++;
            } else {
                $skippedDirty++;
            }
        }

        $startAt += count($issues);
    } while ($startAt < $total && count($issues) > 0);

    $db->setMeta('last_sync_' . $projectKey, date('c'));

    echo json_encode([
        'synced' => $processed,
        'skipped_dirty' => $skippedDirty,
        'total_matching' => $total,
        'mode' => $full ? 'full' : 'incremental',
    ]);
} catch (Throwable $e) {
    http_response_code(502);
    echo json_encode(['error' => $e->getMessage()]);
}

/**
 * Upserts one issue into the cache. Returns false (and skips) if the issue has
 * unsaved local edits - we never let an incoming sync silently clobber
 * something you've staged but not pushed yet.
 */
function upsert_issue(Database $db, array $issue): bool
{
    $key = $issue['key'];
    $fields = $issue['fields'];

    $existing = $db->pdo->prepare('SELECT is_dirty FROM issues WHERE jira_key = ?');
    $existing->execute([$key]);
    $row = $existing->fetch(PDO::FETCH_ASSOC);
    if ($row && (int) $row['is_dirty'] === 1) {
        return false;
    }

    $stmt = $db->pdo->prepare('
        INSERT INTO issues (
            jira_key, project_key, issue_type, summary, status, assignee, priority,
            description, created_at, created_by, updated_at, raw_fields,
            is_dirty, last_synced_at
        ) VALUES (
            :key, :project_key, :issue_type, :summary, :status, :assignee, :priority,
            :description, :created_at, :created_by, :updated_at, :raw_fields,
            0, :synced_at
        )
        ON CONFLICT(jira_key) DO UPDATE SET
            summary = excluded.summary,
            status = excluded.status,
            assignee = excluded.assignee,
            priority = excluded.priority,
            description = excluded.description,
            updated_at = excluded.updated_at,
            raw_fields = excluded.raw_fields,
            last_synced_at = excluded.last_synced_at
    ');

    $stmt->execute([
        'key' => $key,
        'project_key' => $fields['project']['key'] ?? null,
        'issue_type' => $fields['issuetype']['name'] ?? null,
        'summary' => $fields['summary'] ?? '',
        'status' => $fields['status']['name'] ?? '',
        'assignee' => $fields['assignee']['displayName'] ?? null,
        'priority' => $fields['priority']['name'] ?? null,
        'description' => is_string($fields['description'] ?? null) ? $fields['description'] : '',
        'created_at' => $fields['created'] ?? null,
        'created_by' => $fields['creator']['displayName'] ?? null,
        'updated_at' => $fields['updated'] ?? null,
        'raw_fields' => json_encode($fields),
        'synced_at' => date('c'),
    ]);

    return true;
}
