# qikj

A lightweight, dependency-free client for Jira Cloud. Plain PHP, plain JS,
plain CSS/HTML - no framework, no build step, no Composer, no npm.

This is an unofficial client that talks to Jira Cloud's REST API.
It isn't affiliated with or endorsed by Atlassian.

## Why it's built this way

Jira Cloud's REST API doesn't send CORS headers for direct browser requests,
so a pure static HTML/JS page can't call it directly. qikj uses the smallest
possible backend to work around that: a handful of plain PHP scripts that
proxy requests to Jira and cache results in SQLite. Everything else - the UI,
the editing, the dirty-tracking - is vanilla JS reading from that local cache,
not from Jira directly. That's what keeps the UI fast: the issue list loads
from SQLite, not from a live API call.

```
qikj/
  backend/          # PHP classes - never served directly
    Database.php    # SQLite schema + helpers
    JiraClient.php  # the only thing that talks to Jira
    bootstrap.php   # loads config, wires everything up
  config/
    config.example.json
  public/           # this is your docroot
    index.html
    css/style.css
    js/api.js       # fetch wrapper for qikj's own endpoints
    js/app.js       # UI logic
    api/
      fields.php    # field self-discovery (/rest/api/2/field)
      issues.php    # GET: read cache. POST: stage edits or push to Jira.
      sync.php      # pulls issues from Jira into the local cache
qikj-data/          # outside of git repo
  config.json
  qikj.sqlite
```

## Setup

Requires PHP 8+ with `pdo_sqlite` and `curl` extensions (both are bundled
with PHP by default on most installs).

1. Get a free Jira Cloud site (up to 10 users, no credit card, no expiry) and
   create a project to test against, e.g. key `TEST`.
2. Create an API token at https://id.atlassian.com/manage-profile/security/api-tokens
3. Copy the config template and fill it in:
   ```
   cp config/config.example.json config/config.json
   ```
   ```json
   {
     "jira_base_url": "https://your-site.atlassian.net",
     "jira_email": "you@example.com",
     "jira_api_token": "your-api-token",
     "project_key": "TEST"
   }
   ```
4. Run PHP's built-in server from the `public/` folder:
   ```
   cd public
   php -S localhost:8000
   ```
5. Open http://localhost:8000 in your browser.
6. Click **Fields** to run field self-discovery, then **Sync from Jira** to
   pull issues into the local cache.

## How editing works

- Typing in a field and clicking away (blur) **stages** the change into the
  local SQLite cache only. No request to Jira happens at this point.
- Nothing is sent to Jira until you click **Save to Jira**. That's the only
  action that writes back to the API.
- Rows with unsaved local edits show a dirty indicator and are skipped by
  incoming syncs, so a background sync can never silently overwrite an edit
  you haven't saved yet.

## Known limitations (by design, for now)

- **Last-write-wins.** Saving doesn't diff against the current server copy
  first - if the issue changed in Jira since your last sync, your save will
  overwrite that change. Fine for a single-user personal setup; not fine for
  a busy shared project.
- **Field coverage.** The edit panel currently covers summary, status,
  assignee, priority, and description. Status transitions in real Jira
  workflows often require calling the transitions endpoint rather than
  setting the field directly - not yet handled here.
- **API v2, not v3.** Deliberately using `/rest/api/2/` to avoid dealing with
  Atlassian Document Format for rich text. Descriptions are treated as plain
  strings, which is a simplification.
- **No pagination UI yet.** Sync pages through all results server-side, but
  the issue list itself doesn't paginate in the browser.
- **Single project per config.** Multi-project/multi-site support would mean
  extending config.json to a list and adding a picker in the UI.
