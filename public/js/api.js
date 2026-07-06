// Thin wrapper around qikj's own local endpoints. Nothing here talks to Jira
// directly - the PHP backend is the only thing that does that (Jira Cloud
// doesn't send CORS headers for direct browser calls).
const Api = {
  async getIssues() {
    const res = await fetch('api/issues.php');
    return res.json();
  },

  async sync(full = false) {
    const res = await fetch('api/sync.php' + (full ? '?full=1' : ''));
    return res.json();
  },

  async getFields(refresh = false) {
    const res = await fetch('api/fields.php' + (refresh ? '?refresh=1' : ''));
    return res.json();
  },

  // Local-only: writes into the SQLite cache and marks the issue dirty.
  // No network call to Jira happens here.
  async stageEdit(jiraKey, fields) {
    const res = await fetch('api/issues.php?action=stage', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ jira_key: jiraKey, fields }),
    });
    return res.json();
  },

  // The only path that actually writes to Jira - triggered by the Save button.
  async pushEdit(jiraKey) {
    const res = await fetch('api/issues.php?action=push', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ jira_key: jiraKey }),
    });
    return res.json();
  },
};
