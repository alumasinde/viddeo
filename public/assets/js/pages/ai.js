import { api, toast, escapeHtml } from '../lib/api.js';

const $ = (s, el = document) => el.querySelector(s);
const form = $('#ai-form');
const box = $('#ai-result');
let current = null;

const LABELS = { headline: 'Headline', supporting_text: 'Supporting text', ctas: 'Calls to action', scenes: 'Scenes', music: 'Music', captions: 'Captions', hashtags: 'Hashtags',
  headlines: 'Headlines', body: 'Body', lines: 'Script', title: 'Title', short: 'Short', long: 'Long', bullets: 'Bullets', palettes: 'Palettes', layouts: 'Layouts', cues: 'Cues', cta: 'Call to action' };
const VIDEO = ['storyboard', 'campaign', 'script'];
const DESIGN = ['campaign', 'copy', 'headline', 'product_description', 'cta'];

function field(value, path) {
  if (Array.isArray(value)) {
    return `<div class="space-y-2">${value.map((v, i) => `<div class="rounded-lg ${typeof v === 'object' ? 'border border-ink-200 p-3' : ''}">${field(v, [...path, i])}</div>`).join('')}</div>`;
  }
  if (value && typeof value === 'object') {
    if (Array.isArray(value.colors)) {
      return `<p class="mb-1 text-xs font-medium">${escapeHtml(value.name)}</p><div class="flex gap-1">${value.colors.map((c) => `<button class="h-9 w-9 rounded-lg ring-1 ring-black/10" style="background:${escapeHtml(c)}" title="Copy ${escapeHtml(c)}" data-copy="${escapeHtml(c)}"></button>`).join('')}</div>`;
    }
    return `<div class="grid gap-2 sm:grid-cols-2">${Object.entries(value).map(([k, v]) => `<label class="block text-xs text-ink-500 ${typeof v === 'string' && v.length > 60 ? 'sm:col-span-2' : ''}">${escapeHtml(LABELS[k] || k.replace(/_/g, ' '))}${field(v, [...path, k])}</label>`).join('')}</div>`;
  }
  const isNum = typeof value === 'number';
  const v = escapeHtml(String(value ?? ''));
  return isNum ? `<input class="input mt-0.5 py-1" type="number" step="0.1" value="${v}" data-path='${JSON.stringify(path)}' data-num>`
    : `<textarea class="input mt-0.5 py-1 text-sm text-ink-900" rows="${Math.min(6, Math.max(1, Math.ceil(v.length / 70)))}" data-path='${JSON.stringify(path)}'>${v}</textarea>`;
}

function edited() {
  const out = structuredClone(current.output);
  box.querySelectorAll('[data-path]').forEach((el) => {
    const path = JSON.parse(el.dataset.path);
    let o = out;
    path.slice(0, -1).forEach((k) => { o = o[k]; });
    o[path.at(-1)] = el.hasAttribute('data-num') ? Number(el.value) : el.value;
  });
  return out;
}

function show(req) {
  current = req;
  if (req.status !== 'completed') { box.innerHTML = `<div class="empty">${escapeHtml(req.status === 'failed' ? 'This request failed. Please try again.' : 'Working…')}</div>`; return; }
  const order = Object.keys(LABELS);
  const sections = Object.entries(req.output).sort(([a], [b]) => order.indexOf(a) - order.indexOf(b)).map(([k, v]) => `<section class="mb-5"><h3 class="mb-2 flex items-center justify-between text-sm font-semibold">${escapeHtml(LABELS[k] || k)}
    ${typeof v === 'string' || (Array.isArray(v) && typeof v[0] === 'string') ? `<button class="btn-ghost btn-sm" data-copy-section="${escapeHtml(k)}">Copy</button>` : ''}</h3>${field(v, [k])}</section>`).join('');
  const canVideo = VIDEO.includes(req.task);
  const canDesign = DESIGN.includes(req.task);
  box.innerHTML = `<div class="mb-4 flex flex-wrap items-center justify-between gap-2"><p class="text-xs text-ink-400">${escapeHtml(req.provider || '')} · ${escapeHtml(req.model || '')}</p>
    <div class="flex flex-wrap gap-2">
      ${canDesign ? `<select class="input w-auto py-1 text-sm" id="ai-design-format"><option value="instagram-post">Instagram post</option><option value="instagram-portrait">Instagram portrait</option><option value="instagram-story">Instagram story</option><option value="facebook-post">Facebook post</option></select><button class="btn-secondary btn-sm" data-create="design">Create design</button>` : ''}
      ${canVideo ? `<select class="input w-auto py-1 text-sm" id="ai-video-format"><option value="video-9x16">Video 9:16</option><option value="video-16x9">Video 16:9</option><option value="video-1x1">Video 1:1</option><option value="video-4x5">Video 4:5</option></select><button class="btn-primary btn-sm" data-create="video">Create video</button>` : ''}
    </div></div>${sections}`;
}

form?.addEventListener('submit', async (e) => {
  e.preventDefault();
  const body = Object.fromEntries([...new FormData(form)].filter(([, v]) => v !== ''));
  if (body.duration_s) body.duration_s = Number(body.duration_s);
  const btn = form.querySelector('button:not([type])');
  btn.disabled = true;
  box.innerHTML = '<div class="empty">Generating…</div>';
  try {
    show((await api('POST', '/api/v1/ai/generate', body)).data);
    refreshUsage();
  } catch (err) { box.innerHTML = `<div class="empty text-red-600">${escapeHtml(err.message)}</div>`; } finally { btn.disabled = false; }
});

box?.addEventListener('click', async (e) => {
  const t = e.target.closest('button');
  if (!t) return;
  if (t.dataset.copy) { await navigator.clipboard?.writeText(t.dataset.copy); toast(`Copied ${t.dataset.copy}`); }
  if (t.dataset.copySection) {
    const v = edited()[t.dataset.copySection];
    await navigator.clipboard?.writeText(Array.isArray(v) ? (t.dataset.copySection === 'hashtags' ? v.map((h) => `#${h}`).join(' ') : v.join('\n')) : v);
    toast('Copied to clipboard');
  }
  if (t.dataset.create) {
    const format = $(`#ai-${t.dataset.create}-format`).value;
    t.disabled = true;
    try {
      const res = await api('POST', '/api/v1/ai/projects', { request: current.uuid, format, output: edited(), brand_kit: form.brand_kit.value || null });
      location.href = res.data.url;
    } catch (err) { toast(err.message, 'error'); t.disabled = false; }
  }
});

$('#ai-history')?.addEventListener('click', async (e) => {
  const t = e.target.closest('[data-history]');
  if (t) show((await api('GET', `/api/v1/ai/requests/${t.dataset.history}`)).data);
});

async function refreshUsage() {
  const { data } = await api('GET', '/api/v1/ai/tasks');
  $('#ai-usage').textContent = `${data.usage.used} / ${data.usage.limit < 0 ? '∞' : data.usage.limit} requests this month`;
}

document.querySelectorAll('[data-media]').forEach((b) => b.addEventListener('click', async () => {
  const prompt = $('#ai-media-prompt').value.trim();
  if (prompt.length < 3) return toast('Describe the image or type the voiceover text first.', 'error');
  b.disabled = true;
  try {
    let { data } = await api('POST', '/api/v1/ai/media', { kind: b.dataset.media, prompt });
    toast('Queued. This can take a minute…');
    while (data.status === 'pending') {
      await new Promise((r) => setTimeout(r, 2500));
      ({ data } = await api('GET', `/api/v1/ai/requests/${data.uuid}`));
    }
    if (data.status === 'completed') toast(`${b.dataset.media === 'image' ? 'Image' : 'Voiceover'} saved to Uploads.`); else toast('Generation failed. Please try again.', 'error');
  } catch (err) { toast(err.message, 'error'); } finally { b.disabled = false; }
}));

document.querySelector('[data-ai-switch]')?.addEventListener('change', async (e) => {
  try {
    await api('PATCH', `/api/v1/workspaces/${e.target.dataset.aiSwitch}/settings`, { ai_enabled: e.target.checked });
    location.reload();
  } catch (err) { toast(err.message, 'error'); e.target.checked = !e.target.checked; }
});
