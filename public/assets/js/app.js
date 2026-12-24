import { api, toast, confirmDialog, promptDialog, escapeHtml } from './lib/api.js';
import { uploadFile } from './lib/uploader.js';

const $ = (s, el = document) => el.querySelector(s);
const $$ = (s, el = document) => [...el.querySelectorAll(s)];

// ---- Dropdowns ----------------------------------------------------------
document.addEventListener('click', (e) => {
  const toggle = e.target.closest('[data-dropdown-toggle]');
  $$('[data-dropdown-menu]').forEach((m) => { if (!toggle || m !== toggle.closest('[data-dropdown]').querySelector('[data-dropdown-menu]')) m.hidden = true; });
  if (toggle) {
    const menu = toggle.closest('[data-dropdown]').querySelector('[data-dropdown-menu]');
    menu.hidden = !menu.hidden;
  }
});
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') { $$('[data-dropdown-menu]').forEach((m) => (m.hidden = true)); closeCreate(); } });
$$('[data-autosubmit]').forEach((el) => el.addEventListener('change', () => el.form.submit()));
$('[data-action="toggle-sidebar"]')?.addEventListener('click', () => { const s = $('#sidebar'); s.classList.toggle('hidden'); s.classList.toggle('flex'); });

// ---- Create new ------------------------------------------------------------
const modal = $('#create-modal');
let createType = 'design';
function openCreate() {
  if (!modal) return;
  modal.hidden = false;
  selectType('design');
}
function closeCreate() { if (modal) modal.hidden = true; }
function selectType(type) {
  createType = type;
  $$('[data-create-type]').forEach((b) => b.classList.toggle('!border-brand-500', b.dataset.createType === type));
  $$('[data-preset]', modal).forEach((b) => {
    const pt = b.dataset.presetType;
    const visible = type === 'video' ? pt === 'video' : pt !== 'video' || false;
    b.hidden = !visible;
  });
  $$('[data-preset-group]', modal).forEach((g) => (g.hidden = $$('[data-preset]', g).every((b) => b.hidden)));
}
async function createProject(payload) {
  try {
    const res = await api('POST', '/api/v1/projects', payload);
    window.location.href = res.redirect;
  } catch (e) { toast(e.message, 'error'); }
}
$$('[data-action="open-create"]').forEach((b) => b.addEventListener('click', openCreate));
$('[data-action="close-modal"]')?.addEventListener('click', closeCreate);
modal?.addEventListener('click', (e) => e.target === modal && closeCreate());
$$('[data-create-type]').forEach((b) => b.addEventListener('click', () => selectType(b.dataset.createType)));
modal && $$('[data-preset]', modal).forEach((b) => b.addEventListener('click', () => {
  const type = createType === 'video' ? 'video' : (createType === 'design' && b.dataset.presetType !== 'design' ? b.dataset.presetType : createType);
  createProject({ type, preset: b.dataset.preset, title: $('#create-name').value });
}));
$('#create-custom')?.addEventListener('submit', (e) => {
  e.preventDefault();
  const fd = new FormData(e.target);
  createProject({ type: createType, width: +fd.get('width'), height: +fd.get('height'), title: $('#create-name').value });
});
$$('[data-quick-create]').forEach((b) => b.addEventListener('click', () => createProject({ type: b.dataset.quickCreate, preset: b.dataset.preset })));

// ---- Project card actions -----------------------------------------------
document.addEventListener('click', async (e) => {
  const btn = e.target.closest('[data-action]');
  const card = btn?.closest('[data-project]');
  if (!btn || !card) return;
  const uuid = card.dataset.project;
  const action = btn.dataset.action;
  try {
    if (action === 'favourite') {
      const res = await api('POST', `/api/v1/projects/${uuid}/favourite`);
      btn.classList.toggle('text-amber-500', res.data.favourite);
      btn.classList.toggle('text-ink-300', !res.data.favourite);
    } else if (action === 'rename') {
      const title = await promptDialog('Rename project', $('[data-title]', card).textContent);
      if (!title) return;
      await api('PATCH', `/api/v1/projects/${uuid}`, { title });
      $('[data-title]', card).textContent = title;
      toast('Renamed', 'success');
    } else if (action === 'duplicate') {
      await api('POST', `/api/v1/projects/${uuid}/duplicate`);
      toast('Duplicated', 'success');
      setTimeout(() => location.reload(), 400);
    } else if (action === 'trash') {
      if (!(await confirmDialog('Move this project to trash? You can restore it for 30 days.', { confirmText: 'Move to trash', danger: true }))) return;
      await api('POST', `/api/v1/projects/${uuid}/trash`);
      card.remove();
      toast('Moved to trash');
    } else if (action === 'restore') {
      await api('POST', `/api/v1/projects/${uuid}/restore`);
      card.remove();
      toast('Restored', 'success');
    } else if (action === 'destroy') {
      if (!(await confirmDialog('Delete this project permanently? This cannot be undone.', { confirmText: 'Delete forever', danger: true }))) return;
      await api('DELETE', `/api/v1/projects/${uuid}`);
      card.remove();
    }
  } catch (err) { toast(err.message, 'error'); }
});

// ---- Notifications ------------------------------------------------------
$('[data-action="load-notifications"]')?.addEventListener('click', async () => {
  const list = $('#notif-list');
  try {
    const res = await api('GET', '/api/v1/notifications');
    list.innerHTML = res.data.length ? res.data.map((n) => `<a href="${escapeHtml(n.action_url || '#')}" class="block px-3 py-2 hover:bg-ink-50"><p class="text-sm ${n.read_at ? 'text-ink-500' : 'font-medium'}">${escapeHtml(n.title)}</p><p class="text-xs text-ink-500">${escapeHtml(n.body || '')}</p></a>`).join('') : '<p class="px-3 py-4 text-sm text-ink-400">No notifications.</p>';
  } catch (e) { list.textContent = e.message; }
});
$('[data-action="mark-all-read"]')?.addEventListener('click', async (e) => {
  e.stopPropagation();
  await api('POST', '/api/v1/notifications/read', {});
  $('#notif-badge').hidden = true;
});

// ---- Media library --------------------------------------------------------
const dropzone = $('#dropzone');
if (dropzone) {
  const chunkSize = +dropzone.dataset.chunkSize;
  const folder = dropzone.dataset.folder || null;
  const queue = $('#upload-queue');
  const handle = async (files) => {
    let ok = 0;
    for (const file of files) {
      const row = document.createElement('div');
      row.className = 'rounded-lg border border-ink-200 px-3 py-2';
      row.innerHTML = `<div class="flex justify-between text-xs"><span class="truncate">${escapeHtml(file.name)}</span><span data-pct>0%</span></div><div class="mt-1 h-1.5 rounded bg-ink-100"><div class="h-full rounded bg-brand-600" style="width:0%" data-bar></div></div>`;
      queue.appendChild(row);
      try {
        await uploadFile(file, { folder, chunkSize, onProgress: (p) => { $('[data-bar]', row).style.width = `${Math.round(p * 100)}%`; $('[data-pct]', row).textContent = `${Math.round(p * 100)}%`; } });
        $('[data-pct]', row).textContent = 'Processing…';
        ok++;
      } catch (e) {
        $('[data-pct]', row).textContent = e.message;
        row.classList.add('border-red-300', 'text-red-700');
      }
    }
    if (ok) { toast(`${ok} file(s) uploaded`, 'success'); setTimeout(() => location.reload(), 800); }
  };
  $('#media-input').addEventListener('change', (e) => handle([...e.target.files]));
  ['dragenter', 'dragover'].forEach((ev) => dropzone.addEventListener(ev, (e) => { e.preventDefault(); dropzone.classList.add('border-brand-500', 'bg-brand-50'); }));
  ['dragleave', 'drop'].forEach((ev) => dropzone.addEventListener(ev, (e) => { e.preventDefault(); dropzone.classList.remove('border-brand-500', 'bg-brand-50'); }));
  dropzone.addEventListener('drop', (e) => handle([...e.dataTransfer.files]));
}
$('[data-action="new-folder"]')?.addEventListener('click', async () => {
  const name = await promptDialog('Folder name');
  if (!name) return;
  try { await api('POST', '/api/v1/media/folders', { name }); location.reload(); } catch (e) { toast(e.message, 'error'); }
});
document.addEventListener('click', async (e) => {
  const btn = e.target.closest('[data-action="rename-media"],[data-action="delete-media"]');
  if (!btn) return;
  const item = btn.closest('[data-media]');
  const uuid = item.dataset.media;
  try {
    if (btn.dataset.action === 'rename-media') {
      const name = await promptDialog('Rename file', $('p', item).textContent);
      if (!name) return;
      await api('PATCH', `/api/v1/media/${uuid}`, { name });
      $('p', item).textContent = name;
    } else {
      if (!(await confirmDialog('Delete this file? Projects using it will show a missing-media placeholder.', { confirmText: 'Delete', danger: true }))) return;
      await api('DELETE', `/api/v1/media/${uuid}`);
      item.remove();
    }
  } catch (err) { toast(err.message, 'error'); }
});

// ---- Export history: live progress + actions ----
const exportList = document.getElementById('export-list');
if (exportList) {
  exportList.addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-action$="-export"]');
    if (!btn) return;
    const uuid = btn.closest('[data-export]').dataset.export;
    try {
      await api('POST', `/api/v1/exports/${uuid}/${btn.dataset.action === 'cancel-export' ? 'cancel' : 'retry'}`);
      location.reload();
    } catch (err) { toast(err.message, 'error'); }
  });
  const poll = async () => {
    const rows = [...exportList.querySelectorAll('[data-status="queued"],[data-status="processing"]')];
    if (!rows.length) return;
    for (const row of rows) {
      try {
        const { data } = await api('GET', `/api/v1/exports/${row.dataset.export}`);
        if (data.status !== row.dataset.status && !['queued', 'processing'].includes(data.status)) { location.reload(); return; }
        row.dataset.status = data.status;
        const bar = row.querySelector('[data-progress]');
        if (bar) bar.style.width = `${data.progress}%`;
        row.querySelector('[data-status-label]').textContent = data.status === 'processing' ? `${data.progress}%` : data.status;
      } catch { /* transient */ }
    }
    setTimeout(poll, 2000);
  };
  setTimeout(poll, 2000);
}
