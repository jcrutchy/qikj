// qikj frontend - plain JS, no build step, no framework.

let issuesCache = [];
let selectedKey = null;
let stagedFields = {}; // fields edited but not yet staged to the server cache

const els = {
  statusLine: document.getElementById('status-line'),
  rows: document.getElementById('issue-rows'),
  detailPanel: document.getElementById('detail-panel'),
  detailKey: document.getElementById('detail-key'),
  dirtyIndicator: document.getElementById('dirty-indicator'),
  btnSave: document.getElementById('btn-save'),
  metaCreated: document.getElementById('meta-created'),
  metaCreator: document.getElementById('meta-creator'),
  metaSynced: document.getElementById('meta-synced'),
  fieldsModal: document.getElementById('fields-modal'),
  fieldsRows: document.getElementById('fields-rows'),
};

function setStatus(msg, isError = false) {
  els.statusLine.textContent = msg;
  els.statusLine.style.color = isError ? '#e2555c' : '';
}

function fmtDate(iso) {
  if (!iso) return '—';
  const d = new Date(iso);
  return isNaN(d) ? iso : d.toLocaleString();
}

async function loadIssues() {
  const data = await Api.getIssues();
  issuesCache = data.issues || [];
  renderIssueTable();
}

function renderIssueTable() {
  if (!issuesCache.length) {
    els.rows.innerHTML = '<tr><td colspan="8" class="empty">No issues cached yet. Click "Sync from Jira" to pull some in.</td></tr>';
    return;
  }

  els.rows.innerHTML = issuesCache.map(issue => `
    <tr data-key="${issue.jira_key}" class="${issue.jira_key === selectedKey ? 'selected' : ''}">
      <td>${issue.is_dirty ? '<span class="dirty-dot" title="Unsaved local changes"></span>' : ''}</td>
      <td>${issue.jira_key}</td>
      <td>${issue.issue_type || ''}</td>
      <td>${escapeHtml(issue.summary || '')}</td>
      <td>${issue.status || ''}</td>
      <td>${issue.assignee || ''}</td>
      <td>${issue.priority || ''}</td>
      <td>${fmtDate(issue.updated_at)}</td>
    </tr>
  `).join('');

  els.rows.querySelectorAll('tr[data-key]').forEach(tr => {
    tr.addEventListener('click', () => openDetail(tr.dataset.key));
  });
}

function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str;
  return div.innerHTML;
}

function openDetail(key) {
  const issue = issuesCache.find(i => i.jira_key === key);
  if (!issue) return;

  selectedKey = key;
  stagedFields = {};

  els.detailKey.textContent = issue.jira_key;
  document.getElementById('field-summary').value = issue.summary || '';
  document.getElementById('field-status').value = issue.status || '';
  document.getElementById('field-assignee').value = issue.assignee || '';
  document.getElementById('field-priority').value = issue.priority || '';
  document.getElementById('field-description').value = issue.description || '';
  els.metaCreated.textContent = fmtDate(issue.created_at);
  els.metaCreator.textContent = issue.created_by || '—';
  els.metaSynced.textContent = fmtDate(issue.last_synced_at);

  updateDirtyUI(!!issue.is_dirty);
  els.detailPanel.classList.remove('hidden');
  renderIssueTable();
}

function updateDirtyUI(isDirty) {
  els.dirtyIndicator.classList.toggle('hidden', !isDirty);
  els.btnSave.disabled = !isDirty;
}

function closeDetail() {
  selectedKey = null;
  stagedFields = {};
  els.detailPanel.classList.add('hidden');
  renderIssueTable();
}

// Edits are staged locally on blur - this writes to the SQLite cache only,
// never to Jira. That's the whole point of the Save button existing.
function wireFieldInputs() {
  els.detailPanel.querySelectorAll('[data-field]').forEach(input => {
    input.addEventListener('blur', async () => {
      if (!selectedKey) return;
      const field = input.dataset.field;
      const value = input.value;

      const issue = issuesCache.find(i => i.jira_key === selectedKey);
      if (issue && issue[field] === value) return; // no actual change

      stagedFields[field] = value;
      const result = await Api.stageEdit(selectedKey, { [field]: value });
      if (result.error) {
        setStatus('Stage failed: ' + result.error, true);
        return;
      }

      if (issue) {
        issue[field] = value;
        issue.is_dirty = 1;
      }
      updateDirtyUI(true);
      renderIssueTable();
      setStatus('Change staged locally (not yet saved to Jira)');
    });
  });
}

async function saveToJira() {
  if (!selectedKey) return;
  els.btnSave.disabled = true;
  setStatus('Saving ' + selectedKey + ' to Jira...');

  const result = await Api.pushEdit(selectedKey);
  if (result.error) {
    setStatus('Save failed: ' + result.error, true);
    els.btnSave.disabled = false;
    return;
  }

  const issue = issuesCache.find(i => i.jira_key === selectedKey);
  if (issue) {
    issue.is_dirty = 0;
    issue.last_synced_at = new Date().toISOString();
  }
  updateDirtyUI(false);
  els.metaSynced.textContent = fmtDate(issue ? issue.last_synced_at : null);
  renderIssueTable();
  setStatus('Saved ' + selectedKey + ' to Jira.');
}

async function runSync(full) {
  setStatus(full ? 'Running full sync...' : 'Syncing changes since last sync...');
  const result = await Api.sync(full);
  if (result.error) {
    setStatus('Sync failed: ' + result.error, true);
    return;
  }
  setStatus(`Synced ${result.synced} issue(s)` + (result.skipped_dirty ? `, skipped ${result.skipped_dirty} with unsaved local edits` : ''));
  await loadIssues();
}

async function openFieldsModal(refresh) {
  els.fieldsModal.classList.remove('hidden');
  els.fieldsRows.innerHTML = '<tr><td colspan="4">Loading...</td></tr>';
  const data = await Api.getFields(refresh);
  if (data.error) {
    els.fieldsRows.innerHTML = `<tr><td colspan="4">${escapeHtml(data.error)}</td></tr>`;
    return;
  }
  els.fieldsRows.innerHTML = data.fields.map(f => `
    <tr>
      <td>${f.field_id}</td>
      <td>${escapeHtml(f.name)}</td>
      <td>${f.schema_type || ''}</td>
      <td>${f.custom ? 'yes' : ''}</td>
    </tr>
  `).join('');
}

document.getElementById('btn-sync').addEventListener('click', () => runSync(false));
document.getElementById('btn-full-sync').addEventListener('click', () => runSync(true));
document.getElementById('btn-close-detail').addEventListener('click', closeDetail);
document.getElementById('btn-save').addEventListener('click', saveToJira);
document.getElementById('btn-fields').addEventListener('click', () => openFieldsModal(false));
document.getElementById('btn-refresh-fields').addEventListener('click', () => openFieldsModal(true));
document.getElementById('btn-close-fields').addEventListener('click', () => els.fieldsModal.classList.add('hidden'));

wireFieldInputs();
loadIssues();
setStatus('Loaded from local cache.');
