<?php
declare(strict_types=1);
require_once __DIR__ . '/../../backend/bootstrap.php';

header('Content-Type: application/json');

/** @var Database $db */
$db = $GLOBALS['qikj_db'];
/** @var JiraClient $jira */
$jira = $GLOBALS['qikj_jira'];

$method = $_SERVER['REQUEST_METHOD'];

// GET always reads the local cache only - this is why the UI feels instant
// and doesn't need to hit Jira just to render a list.
if ($method === 'GET') {
    $rows = $db->pdo->query('
        SELECT jira_key, project_key, issue_type, summary, status, assignee, priority,
               description, created_at, created_by, updated_at, is_dirty, last_synced_at
        FROM issues
        ORDER BY updated_at DESC
    ')->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['issues' => $rows]);
    exit;
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $key = $input['jira_key'] ?? null;
    $action = $_GET['action'] ?? 'stage';

    if (!$key) {
        http_response_code(400);
        echo json_encode(['error' => 'jira_key is required']);
        exit;
    }

    // "stage" = write the edit into the local cache and mark it dirty.
    // No network call to Jira happens here - this is what runs on blur,
    // so typing/tabbing through fields never triggers an API request.
    if ($action === 'stage') {
        $changes = $input['fields'] ?? [];
        $allowed = ['summary', 'status', 'assignee', 'priority', 'description'];
        $set = [];
        $params = ['key' => $key, 'edit_time' => date('c')];

        foreach ($changes as $field => $value) {
            if (in_array($field, $allowed, true)) {
                $set[] = "$field = :$field";
                $params[$field] = $value;
            }
        }

        if (!$set) {
            http_response_code(400);
            echo json_encode(['error' => 'No editable fields supplied']);
            exit;
        }

        // Merge with any already-staged dirty fields rather than overwriting the list.
        $existing = $db->pdo->prepare('SELECT dirty_fields FROM issues WHERE jira_key = ?');
        $existing->execute([$key]);
        $row = $existing->fetch(PDO::FETCH_ASSOC);
        $dirtyFields = $row && $row['dirty_fields'] ? json_decode($row['dirty_fields'], true) : [];
        $dirtyFields = array_unique(array_merge($dirtyFields, array_keys($changes)));

        $set[] = 'is_dirty = 1';
        $set[] = 'last_local_edit_at = :edit_time';
        $set[] = 'dirty_fields = :dirty_fields';
        $params['dirty_fields'] = json_encode(array_values($dirtyFields));

        $sql = 'UPDATE issues SET ' . implode(', ', $set) . ' WHERE jira_key = :key';
        $db->pdo->prepare($sql)->execute($params);

        echo json_encode(['staged' => true, 'dirty_fields' => array_values($dirtyFields)]);
        exit;
    }

    // "push" = the actual Save button. This is the only path that writes to Jira.
    if ($action === 'push') {
        $stmt = $db->pdo->prepare('SELECT * FROM issues WHERE jira_key = ?');
        $stmt->execute([$key]);
        $issue = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$issue) {
            http_response_code(404);
            echo json_encode(['error' => 'Issue not found in local cache']);
            exit;
        }

        $dirtyFields = $issue['dirty_fields'] ? json_decode($issue['dirty_fields'], true) : [];
        $payload = [];

        foreach ($dirtyFields as $field) {
            if ($field === 'assignee' && $issue['assignee']) {
                $payload['assignee'] = ['name' => $issue['assignee']];
            } elseif ($field === 'priority' && $issue['priority']) {
                $payload['priority'] = ['name' => $issue['priority']];
            } elseif (isset($issue[$field])) {
                $payload[$field] = $issue[$field];
            }
        }

        try {
            if ($payload) {
                $jira->updateIssue($key, $payload);
            }
            $db->pdo->prepare('
                UPDATE issues SET is_dirty = 0, dirty_fields = NULL, last_synced_at = :now WHERE jira_key = :key
            ')->execute(['now' => date('c'), 'key' => $key]);

            echo json_encode(['pushed' => true, 'fields' => array_keys($payload)]);
        } catch (Throwable $e) {
            // Last-write-wins with a warning: we don't diff against the server
            // copy first. If it changed since your last sync, this will
            // overwrite it. Fine for a single-user personal setup.
            http_response_code(502);
            echo json_encode(['error' => $e->getMessage()]);
        }
        exit;
    }

    http_response_code(400);
    echo json_encode(['error' => 'Unknown action: ' . $action]);
}
