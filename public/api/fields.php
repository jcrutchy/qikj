<?php
declare(strict_types=1);
require_once __DIR__ . '/../../backend/bootstrap.php';

header('Content-Type: application/json');

/** @var Database $db */
$db = $GLOBALS['qikj_db'];
/** @var JiraClient $jira */
$jira = $GLOBALS['qikj_jira'];

$forceRefresh = isset($_GET['refresh']);

if ($forceRefresh) {
    try {
        $fields = $jira->getFields();
    } catch (Throwable $e) {
        http_response_code(502);
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }

    $now = date('c');
    $stmt = $db->pdo->prepare("
        INSERT INTO fields (field_id, name, schema_type, custom, orderable, navigable, searchable, cached_at)
        VALUES (:id, :name, :type, :custom, :orderable, :navigable, :searchable, :cached_at)
        ON CONFLICT(field_id) DO UPDATE SET
            name = excluded.name,
            schema_type = excluded.schema_type,
            custom = excluded.custom,
            orderable = excluded.orderable,
            navigable = excluded.navigable,
            searchable = excluded.searchable,
            cached_at = excluded.cached_at
    ");

    foreach ($fields as $field) {
        $stmt->execute([
            'id' => $field['id'],
            'name' => $field['name'] ?? $field['id'],
            'type' => $field['schema']['type'] ?? null,
            'custom' => !empty($field['custom']) ? 1 : 0,
            'orderable' => !empty($field['orderable']) ? 1 : 0,
            'navigable' => !empty($field['navigable']) ? 1 : 0,
            'searchable' => !empty($field['searchable']) ? 1 : 0,
            'cached_at' => $now,
        ]);
    }
}

$rows = $db->pdo->query('SELECT * FROM fields ORDER BY custom ASC, name ASC')->fetchAll(PDO::FETCH_ASSOC);
echo json_encode(['fields' => $rows, 'count' => count($rows)]);
