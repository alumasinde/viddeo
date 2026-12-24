// Fetch wrapper: CSRF header, JSON in/out, normalised errors.
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

export class ApiError extends Error {
  constructor(status, body) {
    super(body?.error?.message || `Request failed (${status})`);
    this.status = status;
    this.body = body;
    this.errors = body?.error?.errors || {};
  }
}

export async function api(method, url, data, opts = {}) {
  const headers = { Accept: 'application/json', 'X-CSRF-Token': csrf(), ...(opts.headers || {}) };
  let body = data;
  if (data !== undefined && !(data instanceof FormData) && !(data instanceof Blob) && !(data instanceof ArrayBuffer)) {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(data);
  }
  const res = await fetch(url, { method, headers, body, credentials: 'same-origin', signal: opts.signal, keepalive: opts.keepalive });
  if (res.status === 204) return null;
  const json = await res.json().catch(() => null);
  if (!res.ok) throw new ApiError(res.status, json);
  return json;
}

export function toast(message, kind = 'info') {
  const box = document.getElementById('toasts');
  if (!box) return;
  const el = document.createElement('div');
  el.className = 'toast' + (kind === 'error' ? ' !bg-red-600' : kind === 'success' ? ' !bg-emerald-600' : '');
  el.textContent = message;
  box.appendChild(el);
  setTimeout(() => el.remove(), 4000);
}

export function confirmDialog(message, { confirmText = 'Confirm', danger = false } = {}) {
  return new Promise((resolve) => {
    const wrap = document.createElement('div');
    wrap.className = 'modal-backdrop';
    wrap.innerHTML = `<div class="modal max-w-sm p-6"><p class="text-sm text-ink-700"></p><div class="mt-6 flex justify-end gap-2"><button class="btn-secondary" data-no>Cancel</button><button class="${danger ? 'btn-danger' : 'btn-primary'}" data-yes></button></div></div>`;
    wrap.querySelector('p').textContent = message;
    wrap.querySelector('[data-yes]').textContent = confirmText;
    const done = (v) => { wrap.remove(); resolve(v); };
    wrap.querySelector('[data-yes]').onclick = () => done(true);
    wrap.querySelector('[data-no]').onclick = () => done(false);
    wrap.addEventListener('click', (e) => e.target === wrap && done(false));
    document.body.appendChild(wrap);
    wrap.querySelector('[data-yes]').focus();
  });
}

export function promptDialog(message, value = '') {
  return new Promise((resolve) => {
    const wrap = document.createElement('div');
    wrap.className = 'modal-backdrop';
    wrap.innerHTML = `<form class="modal max-w-sm p-6"><label class="label"></label><input class="input" maxlength="200" required><div class="mt-6 flex justify-end gap-2"><button type="button" class="btn-secondary" data-no>Cancel</button><button class="btn-primary">Save</button></div></form>`;
    wrap.querySelector('label').textContent = message;
    const input = wrap.querySelector('input');
    input.value = value;
    const done = (v) => { wrap.remove(); resolve(v); };
    wrap.querySelector('form').onsubmit = (e) => { e.preventDefault(); done(input.value.trim()); };
    wrap.querySelector('[data-no]').onclick = () => done(null);
    document.body.appendChild(wrap);
    input.select();
  });
}

export const escapeHtml = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
