<?php
declare(strict_types=1);

/**
 * Minimal wrapper around the Jira Cloud REST API (v2). No SDK, no dependencies -
 * just curl and json_decode. This class is the only thing in qikj that ever
 * makes a network call to Atlassian; everything else reads/writes the local
 * SQLite cache via Database.php.
 */
class JiraClient
{
    private string $baseUrl;
    private string $email;
    private string $apiToken;

    public function __construct(string $baseUrl, string $email, string $apiToken)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->email = $email;
        $this->apiToken = $apiToken;
    }

    private function request(string $method, string $path, ?array $body = null): array
    {
        $url = $this->baseUrl . $path;
        $ch = curl_init($url);

        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'Authorization: Basic ' . base64_encode($this->email . ':' . $this->apiToken),
        ];


curl_setopt($ch, CURLOPT_CAINFO, 'C:/php/extras/ssl/cacert.pem');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }

        $responseBody = curl_exec($ch);
        if ($responseBody === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("Jira request failed: $error");
        }
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $decoded = $responseBody !== '' ? json_decode($responseBody, true) : [];

        if ($status >= 400) {
            $message = is_array($decoded) && isset($decoded['errorMessages']) && $decoded['errorMessages']
                ? implode('; ', $decoded['errorMessages'])
                : "HTTP $status";
            throw new RuntimeException("Jira API error ($status): $message");
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Self-discovery: every field this Jira instance knows about, including
     * per-instance custom fields (customfield_10014 etc). This is what makes
     * qikj portable across different Jira Cloud sites/projects without any
     * hardcoded field IDs.
     */
    public function getFields(): array
    {
        return $this->request('GET', '/rest/api/2/field');
    }

    /** JQL search with a selective field list - don't pull fields you don't need. */
    public function searchIssues(string $jql, array $fields, int $startAt = 0, int $maxResults = 50): array
    {
        return $this->request('POST', '/rest/api/2/search/jql', [
            'jql' => $jql,
            'fields' => $fields,
            'maxResults' => $maxResults,
        ]);
    }

    public function getIssue(string $key, array $fields = []): array
    {
        $query = $fields ? ('?fields=' . implode(',', $fields)) : '';
        return $this->request('GET', "/rest/api/2/issue/$key$query");
    }

    /** Pushes local edits back to Jira. Only ever called from the explicit Save action. */
    public function updateIssue(string $key, array $fields): void
    {
        $this->request('PUT', "/rest/api/2/issue/$key", ['fields' => $fields]);
    }
}
