import { api, toast } from '../../lib/api.js';

// Debounced autosave with optimistic concurrency (revision) and a local
// recovery copy so an interrupted session can be restored.
export class Autosave {
  constructor({ uuid, revision, getDocument, onStatus, delay = 2000 }) {
    Object.assign(this, { uuid, revision, getDocument, onStatus, delay });
    this.timer = null; this.saving = null; this.dirty = false; this.conflict = false;
    this.recoveryKey = `viddeo:recovery:${uuid}`;
    window.addEventListener('beforeunload', (e) => {
      if (!this.dirty) return;
      this.writeRecovery();
      this.flush(true);
      e.preventDefault();
      e.returnValue = '';
    });
  }
  writeRecovery() {
    try { localStorage.setItem(this.recoveryKey, JSON.stringify({ revision: this.revision, at: Date.now(), document: this.getDocument() })); } catch {}
  }
  recovery() {
    try { const r = JSON.parse(localStorage.getItem(this.recoveryKey) || 'null'); return r && r.revision >= this.revision ? r : null; } catch { return null; }
  }
  clearRecovery() { localStorage.removeItem(this.recoveryKey); }
  touch() {
    if (this.conflict) return;
    this.dirty = true;
    this.onStatus('Unsaved changes');
    this.writeRecovery();
    clearTimeout(this.timer);
    this.timer = setTimeout(() => this.flush(), this.delay);
  }
  async flush(keepalive = false, manual = false, label = null) {
    clearTimeout(this.timer);
    if (this.saving) { await this.saving.catch(() => {}); if (!this.dirty && !manual) return; }
    if (!this.dirty && !manual) return;
    this.dirty = false;
    this.onStatus('Saving…');
    this.saving = api('PUT', `/api/v1/projects/${this.uuid}/document`, { revision: this.revision, document: this.getDocument(), manual, label }, { keepalive });
    try {
      const res = await this.saving;
      this.revision = res.data.revision;
      this.onStatus(manual ? 'Version saved' : 'Saved');
      if (!this.dirty) this.clearRecovery();
    } catch (e) {
      this.dirty = true;
      if (e.status === 409) {
        this.conflict = true;
        this.onStatus('Conflict');
        toast('This project was changed elsewhere. Reload to get the latest version; your edits are kept locally.', 'error');
      } else {
        this.onStatus('Save failed — retrying');
        this.timer = setTimeout(() => this.flush(), 5000);
      }
    } finally { this.saving = null; }
  }
}
