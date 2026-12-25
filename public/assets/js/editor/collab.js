// Share / Comments / Activity drawer shared by the design and video editors.
import { api, toast, escapeHtml as esc } from '../lib/api.js';

const boot = JSON.parse(document.getElementById('editor-boot').textContent);
const P = `/api/v1/projects/${boot.project.uuid}`;
const canManage = ['owner', 'editor'].includes(boot.project.access);
const fmtMs = (ms) => `${String(Math.floor(ms / 60000)).padStart(2, '0')}:${String(Math.floor(ms / 1000) % 60).padStart(2, '0')}`;
const when = (s) => new Date(`${s.replace(' ', 'T')}Z`).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

const drawer = document.createElement('aside');
drawer.className = 'fixed inset-y-0 right-0 z-50 hidden w-96 max-w-full flex-col border-l border-ink-200 bg-white text-ink-900 shadow-2xl';
drawer.innerHTML = `
  <div class="flex items-center gap-1 border-b border-ink-100 px-3 py-2 text-sm">
    ${['share', 'comments', 'activity'].map((t) => `<button class="rounded-md px-3 py-1.5 font-medium" data-tab="${t}">${t[0].toUpperCase() + t.slice(1)}</button>`).join('')}
    <button class="ml-auto rounded-md px-2 py-1 text-ink-500 hover:bg-ink-100" data-close aria-label="Close">✕</button>
  </div>
  <div class="min-h-0 flex-1 overflow-y-auto p-4 text-sm" data-body></div>`;
document.body.appendChild(drawer);
const body = drawer.querySelector('[data-body]');
let tab = 'share';

export function openCollab(which = 'share') {
  tab = which;
  drawer.classList.remove('hidden');
  drawer.classList.add('flex');
  drawer.querySelectorAll('[data-tab]').forEach((b) => b.classList.toggle('bg-ink-100', b.dataset.tab === tab));
  ({ share: renderShare, comments: renderComments, activity: renderActivity })[tab]().catch((e) => { body.textContent = e.message; });
}
drawer.querySelector('[data-close]').onclick = () => { drawer.classList.add('hidden'); drawer.classList.remove('flex'); };
drawer.querySelectorAll('[data-tab]').forEach((b) => { b.onclick = () => openCollab(b.dataset.tab); });
document.querySelectorAll('[data-collab]').forEach((b) => b.addEventListener('click', () => openCollab(b.dataset.collab)));

async function renderShare() {
  const { data } = await api('GET', `${P}/sharing`);
  const dis = canManage ? '' : 'disabled';
  body.innerHTML = `
    <label class="label">Who in the workspace can open it</label>
    <select class="input mt-1 w-full" data-visibility ${dis}>
      <option value="private">Only me and people added below</option><option value="workspace">Everyone in the workspace</option><option value="public">Workspace + listed publicly</option>
    </select>
    <h3 class="mt-5 font-semibold">People</h3>
    <ul class="mt-2 space-y-2">${data.collaborators.map((c) => `<li class="flex items-center gap-2"><div class="min-w-0 flex-1"><p class="truncate font-medium">${esc(c.name)}</p><p class="truncate text-xs text-ink-500">${esc(c.email)}</p></div><span class="chip">${esc(c.role)}</span>${canManage ? `<button class="text-xs text-red-600" data-uncollab="${c.uuid}">Remove</button>` : ''}</li>`).join('') || '<li class="text-ink-400">Nobody added yet.</li>'}</ul>
    ${canManage ? `<form class="mt-3 flex gap-2" data-collab-form><input class="input min-w-0 flex-1" name="email" type="email" placeholder="Email of a Viddeo user" required><select class="input w-28" name="role"><option>viewer</option><option>commenter</option><option>editor</option></select><button class="btn-primary btn-sm">Add</button></form>` : ''}
    <h3 class="mt-6 font-semibold">Share links</h3>
    <ul class="mt-2 space-y-2">${data.links.map((l) => `<li class="rounded-lg border border-ink-100 p-2"><div class="flex items-center gap-2"><span class="chip">${esc(l.permission)}</span>${l.has_password ? '<span class="chip">password</span>' : ''}<span class="text-xs text-ink-400">${l.view_count} views${l.expires_at ? ` · expires ${when(l.expires_at)}` : ''}</span>${canManage ? `<button class="ml-auto text-xs text-red-600" data-revoke="${l.uuid}">Turn off</button>` : ''}</div><div class="mt-2 flex gap-2"><input class="input min-w-0 flex-1 py-1 text-xs" readonly value="${esc(l.url)}"><button class="btn-secondary btn-sm" data-copy="${esc(l.url)}">Copy</button></div></li>`).join('') || '<li class="text-ink-400">No links yet.</li>'}</ul>
    ${canManage ? `<form class="mt-3 grid grid-cols-2 gap-2" data-link-form>
      <select class="input" name="permission"><option value="view">Can view</option><option value="comment">Can comment</option><option value="duplicate">Can copy as template</option></select>
      <select class="input" name="expires_days"><option value="">Never expires</option><option value="1">1 day</option><option value="7">7 days</option><option value="30">30 days</option></select>
      <input class="input col-span-2" name="password" type="password" placeholder="Optional password" minlength="4">
      <button class="btn-primary col-span-2">Create link</button></form>` : ''}`;
  body.querySelector('[data-visibility]').value = data.visibility;
  body.querySelector('[data-visibility]').onchange = async (e) => { await api('PATCH', `${P}/sharing`, { visibility: e.target.value }); toast('Visibility updated.'); };
  body.querySelector('[data-collab-form]')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try { await api('POST', `${P}/collaborators`, { email: e.target.email.value, role: e.target.role.value }); toast('Added.'); renderShare(); } catch (err) { toast(err.message, 'error'); }
  });
  body.querySelector('[data-link-form]')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = e.target;
    const payload = { permission: f.permission.value };
    if (f.expires_days.value) payload.expires_days = Number(f.expires_days.value);
    if (f.password.value) payload.password = f.password.value;
    try { const { data: l } = await api('POST', `${P}/links`, payload); navigator.clipboard?.writeText(l.url); toast('Link created and copied.'); renderShare(); } catch (err) { toast(err.message, 'error'); }
  });
  body.querySelectorAll('[data-uncollab]').forEach((b) => { b.onclick = async () => { await api('DELETE', `${P}/collaborators/${b.dataset.uncollab}`); renderShare(); }; });
  body.querySelectorAll('[data-revoke]').forEach((b) => { b.onclick = async () => { await api('DELETE', `${P}/links/${b.dataset.revoke}`); renderShare(); }; });
  body.querySelectorAll('[data-copy]').forEach((b) => { b.onclick = () => { navigator.clipboard?.writeText(b.dataset.copy); toast('Copied.'); }; });
}

async function renderComments() {
  const { data } = await api('GET', `${P}/comments`);
  const roots = data.filter((c) => !c.parent_uuid);
  const replies = (id) => data.filter((c) => c.parent_uuid === id);
  const item = (c, reply = false) => `
    <div class="${reply ? 'ml-6 mt-2' : ''} ${c.resolved_at ? 'opacity-50' : ''}">
      <div class="flex items-center gap-2 text-xs"><span class="font-semibold text-ink-800">${esc(c.user_name)}</span><span class="text-ink-400">${when(c.created_at)}</span>
        ${c.time_ms !== null ? `<button class="chip" data-seek="${c.time_ms}">${fmtMs(c.time_ms)}</button>` : ''}${c.page_key ? `<button class="chip" data-page="${esc(c.page_key)}">page</button>` : ''}</div>
      <p class="mt-1 whitespace-pre-line">${esc(c.body)}</p>
      ${reply ? '' : `<div class="mt-1 flex gap-3 text-xs text-ink-500"><button data-reply="${c.uuid}">Reply</button><button data-resolve="${c.uuid}" data-state="${c.resolved_at ? 0 : 1}">${c.resolved_at ? 'Reopen' : 'Resolve'}</button><button data-del="${c.uuid}">Delete</button></div>`}
    </div>`;
  body.innerHTML = `
    <form class="flex flex-col gap-2" data-comment-form><textarea class="input h-20 w-full" name="body" placeholder="Comment on ${boot.document?.tracks ? 'the current playhead position' : 'the current page'}…" required maxlength="5000"></textarea><button class="btn-primary btn-sm self-end">Comment</button></form>
    <ul class="mt-4 space-y-4">${roots.map((c) => `<li class="border-b border-ink-100 pb-3">${item(c)}${replies(c.uuid).map((r) => item(r, true)).join('')}</li>`).join('') || '<li class="text-ink-400">No comments yet.</li>'}</ul>`;
  body.querySelector('[data-comment-form]').onsubmit = async (e) => {
    e.preventDefault();
    try { await api('POST', `${P}/comments`, { body: e.target.body.value, ...(window.viddeoEditorContext?.() ?? {}) }); renderComments(); } catch (err) { toast(err.message, 'error'); }
  };
  body.querySelectorAll('[data-reply]').forEach((b) => { b.onclick = async () => {
    const text = prompt('Reply'); if (!text) return;
    await api('POST', `${P}/comments`, { body: text, parent: b.dataset.reply }); renderComments();
  }; });
  body.querySelectorAll('[data-resolve]').forEach((b) => { b.onclick = async () => { await api('PATCH', `${P}/comments/${b.dataset.resolve}`, { resolved: b.dataset.state === '1' }); renderComments(); }; });
  body.querySelectorAll('[data-del]').forEach((b) => { b.onclick = async () => { try { await api('DELETE', `${P}/comments/${b.dataset.del}`); renderComments(); } catch (err) { toast(err.message, 'error'); } }; });
  body.querySelectorAll('[data-seek]').forEach((b) => { b.onclick = () => window.viddeoEditorGoto?.({ time_ms: Number(b.dataset.seek) }); });
  body.querySelectorAll('[data-page]').forEach((b) => { b.onclick = () => window.viddeoEditorGoto?.({ page_key: b.dataset.page }); });
}

async function renderActivity() {
  const { data } = await api('GET', `${P}/activity`);
  body.innerHTML = `<ul class="space-y-3">${data.map((a) => `<li><p>${esc(a.summary)}</p><p class="text-xs text-ink-400">${esc(a.user_name ?? 'Someone')} · ${when(a.created_at)}</p></li>`).join('') || '<li class="text-ink-400">No activity yet.</li>'}</ul>`;
}
