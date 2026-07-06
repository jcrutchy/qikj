<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

define('QIKJ_ROOT', dirname(__DIR__));
define('QIKJ_DATA_ROOT', dirname(QIKJ_ROOT).'/qikj-data');
define('QIKJ_CONFIG_PATH', QIKJ_DATA_ROOT . '/config.json');
define('QIKJ_DB_PATH', QIKJ_DATA_ROOT . '/qikj.sqlite');

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/JiraClient.php';

function qikj_load_config(): array
{
    if (!file_exists(QIKJ_CONFIG_PATH)) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode([
            'error' => 'Missing config/config.json. Copy config/config.example.json to config/config.json and fill in your Jira site details.',
        ]);
        exit;
    }

    $raw = file_get_contents(QIKJ_CONFIG_PATH);
    $config = json_decode($raw, true);

    if (!is_array($config)) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'config/config.json is not valid JSON.']);
        exit;
    }

    foreach (['jira_base_url', 'jira_email', 'jira_api_token', 'project_key'] as $key) {
        if (empty($config[$key])) {
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode(['error' => "config/config.json is missing '$key'."]);
            exit;
        }
    }

    return $config;
}

$GLOBALS['qikj_config'] = qikj_load_config();
$GLOBALS['qikj_db'] = new Database(QIKJ_DB_PATH);
$GLOBALS['qikj_jira'] = new JiraClient(
    $GLOBALS['qikj_config']['jira_base_url'],
    $GLOBALS['qikj_config']['jira_email'],
    $GLOBALS['qikj_config']['jira_api_token']
);
