/* global fabric */
import { api, toast, confirmDialog, escapeHtml } from '../../lib/api.js';
import { uploadFile } from '../../lib/uploader.js';
import { elementToObject, objectToElement, backgroundFill, toFabricFill, uid, SHAPES, mediaUrl, round } from './serializer.js';
import { History } from './history.js';
import { Autosave } from './autosave.js';

const $ = (s, el = document) => el.querySelector(s);
const $$ = (s, el = document) => [...el.querySelectorAll(s)];
const boot = JSON.parse($('#editor-boot').textContent);
const project = boot.project;
const doc = boot.document;
const readOnly = project.access === 'viewer';
const FONTS = ['Inter', 'Roboto', 'Open Sans', 'Montserrat', 'Poppins', 'Lato', 'Oswald', 'Playfair Display', 'Merriweather', 'Raleway', 'Bebas Neue', 'Anton', 'Pacifico', 'Lobster', 'Dancing Script', 'Nunito', 'Rubik', 'Work Sans', 'DM Sans', 'Archivo Black'];
const ICONS = {
  check: 'M4 12l5 5L20 6', heartOutline: SHAPES.heart, bolt: 'M13 2L3 14h8l-1 8 10-12h-8z', phone: 'M5 3h4l2 5-3 2a11 11 0 0 0 6 6l2-3 5 2v4a2 2 0 0 1-2 2A17 17 0 0 1 3 5a2 2 0 0 1 2-2z',
  pin: 'M12 22s7-7 7-12a7 7 0 1 0-14 0c0 5 7 12 7 12zM12 12.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z', mail: 'M3 5h18v14H3zM3 5l9 8 9-8', cart: 'M3 3h2l3 12h11l2-8H6M9 20a1 1 0 1 0 0-.01M18 20a1 1 0 1 0 0-.01',
  play: 'M6 4l14 8-14 8z', car: 'M3 13l2-6h14l2 6v5h-3v-2H6v2H3zM6 13h12', home: 'M3 11l9-8 9 8v10H3z', starOutline: SHAPES.star, globe: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zM2 12h20M12 2c3 3 3 17 0 20M12 2c-3 3-3 17 0 20',
};

// ---- Canvas setup ---------------------------------------------------------
fabric.Object.prototype.set({ transparentCorners: false, cornerColor: '#ffffff', cornerStrokeColor: '#6d55fb', borderColor: '#6d55fb', cornerSize: 10, cornerStyle: 'circle', padding: 0 });
const canvas = new fabric.Canvas('canvas', { preserveObjectStacking: true, selection: !readOnly, controlsAboveOverlay: true, stopContextMenu: true, fireRightClick: true });
const history = new History(100);
let pageIndex = 0;
let zoom = 1;
let loading = false;
let clipboard = null;

const autosave = new Autosave({
  uuid: project.uuid, revision: project.revision, getDocument: () => { syncPage(); return doc; },
  onStatus: (s) => { $('#save-status').textContent = s; },
});

function syncPage() {
  if (loading) return;
  doc.pages[pageIndex].elements = canvas.getObjects().filter((o) => o.data && !o.excludeFromExport).map(objectToElement).filter(Boolean);
}
function snapshot() { syncPage(); return JSON.stringify({ pages: doc.pages, canvas: doc.canvas }); }
function commit() {
  if (loading || readOnly) return;
  if (history.push(snapshot())) { autosave.touch(); refreshUi(); scheduleThumb(); }
}

async function loadPage(i) {
  loading = true;
  pageIndex = i;
  const page = doc.pages[i];
  canvas.discardActiveObject();
  canvas.clear();
  applyCanvasSize();
  await applyBackground(page.background);
  for (const el of page.elements) {
    const obj = await elementToObject(el).catch(() => null);
    if (obj) { canvas.add(obj); if (el.locked) obj.set({ selectable: true }); if (readOnly) obj.set({ selectable: false, evented: false }); }
  }
  canvas.requestRenderAll();
  loading = false;
  refreshUi();
}
async function restoreSnapshot(json) {
  const s = JSON.parse(json);
  doc.pages = s.pages; doc.canvas = s.canvas;
  await loadPage(Math.min(pageIndex, doc.pages.length - 1));
  autosave.touch();
}
function applyCanvasSize() {
  canvas.setDimensions({ width: doc.canvas.width * zoom, height: doc.canvas.height * zoom });
  canvas.setZoom(zoom);
  $('#zoom-label').textContent = `${Math.round(zoom * 100)}%`;
}
async function applyBackground(bg) {
  canvas.setBackgroundImage(null, () => {});
  canvas.setBackgroundColor(backgroundFill(bg, doc.canvas.width, doc.canvas.height), () => {});
  if (bg?.type === 'image' && bg.asset) {
    await new Promise((resolve) => fabric.Image.fromURL(mediaUrl(bg.asset), (img) => {
      if (img?.width) {
        const W = doc.canvas.width, H = doc.canvas.height;
        const s = bg.fit === 'contain' ? Math.min(W / img.width, H / img.height) : Math.max(W / img.width, H / img.height);
        img.set(bg.fit === 'stretch' ? { scaleX: W / img.width, scaleY: H / img.height, left: 0, top: 0 } : { scaleX: s, scaleY: s, left: (W - img.width * s) / 2, top: (H - img.height * s) / 2 });
        canvas.setBackgroundImage(img, () => {});
      }
      resolve();
    }));
  }
  canvas.requestRenderAll();
}
function setZoom(z) { zoom = Math.max(0.05, Math.min(5, z)); applyCanvasSize(); canvas.requestRenderAll(); }
function zoomToFit() {
  const stage = $('#stage');
  setZoom(Math.min((stage.clientWidth - 80) / doc.canvas.width, (stage.clientHeight - 80) / doc.canvas.height, 1));
}

// ---- Snapping & alignment guides -------------------------------------
const SNAP = 6;
let guides = [];
function clearGuides() { guides.forEach((g) => canvas.remove(g)); guides = []; }
function drawGuide(x1, y1, x2, y2) {
  const l = new fabric.Line([x1, y1, x2, y2], { stroke: '#ec4899', strokeWidth: 1 / zoom, selectable: false, evented: false, excludeFromExport: true, strokeDashArray: [4 / zoom, 4 / zoom] });
  guides.push(l); canvas.add(l);
}
canvas.on('object:moving', (e) => {
  clearGuides();
  if (!$('#snap-toggle').checked) return;
  const o = e.target;
  const b = o.getBoundingRect(true, true);
  const W = doc.canvas.width, H = doc.canvas.height;
  const xs = [0, W / 2, W], ys = [0, H / 2, H];
  canvas.getObjects().forEach((other) => {
    if (other === o || !other.data || !other.visible) return;
    const ob = other.getBoundingRect(true, true);
    xs.push(ob.left, ob.left + ob.width / 2, ob.left + ob.width);
    ys.push(ob.top, ob.top + ob.height / 2, ob.top + ob.height);
  });
  const edgesX = [b.left, b.left + b.width / 2, b.left + b.width];
  const edgesY = [b.top, b.top + b.height / 2, b.top + b.height];
  let dx = null, dy = null, gx = null, gy = null;
  for (const t of xs) for (const ex of edgesX) if (Math.abs(t - ex) < SNAP / zoom && (dx === null || Math.abs(t - ex) < Math.abs(dx))) { dx = t - ex; gx = t; }
  for (const t of ys) for (const ey of edgesY) if (Math.abs(t - ey) < SNAP / zoom && (dy === null || Math.abs(t - ey) < Math.abs(dy))) { dy = t - ey; gy = t; }
  if (dx !== null) { o.left += dx; drawGuide(gx, 0, gx, H); }
  if (dy !== null) { o.top += dy; drawGuide(0, gy, W, gy); }
  o.setCoords();
});
canvas.on('mouse:up', clearGuides);

// ---- Change tracking -------------------------------------------------------
canvas.on('object:modified', () => { clearGuides(); commit(); });
canvas.on('text:changed', () => commit());
canvas.on('selection:created', refreshUi);
canvas.on('selection:updated', refreshUi);
canvas.on('selection:cleared', refreshUi);
canvas.on('object:scaling', (e) => {
  // Text boxes reflow instead of stretching glyphs.
  const o = e.target;
  if (o.type === 'textbox' && o.scaleX !== 1 && Math.abs(o.scaleY - 1) < 0.001) { o.set({ width: o.width * o.scaleX, scaleX: 1 }); }
});

async function addElement(el, select = true) {
  if (readOnly) return;
  el.id = el.id || uid();
  const obj = await elementToObject(el);
  if (!obj) return;
  if (el.center !== false) {
    const w = obj.getScaledWidth(), h = obj.getScaledHeight();
    obj.set({ left: (doc.canvas.width - w) / 2, top: (doc.canvas.height - h) / 2 });
  }
  canvas.add(obj);
  if (select) canvas.setActiveObject(obj);
  canvas.requestRenderAll();
  commit();
}
const unit = () => Math.min(doc.canvas.width, doc.canvas.height);

// ---- Left panels ------------------------------------------------------------
let aiBrief = '';
let aiOut = '';
function aiRender(task, o) {
  const btn = (t, size) => `<button class="block w-full rounded-md border border-ink-200 px-2 py-1.5 text-left hover:border-brand-400 hover:bg-brand-50" data-ai-text="${escapeHtml(t)}" data-size="${size}">${escapeHtml(t)}</button>`;
  if (task === 'colors') return o.palettes.map((p) => `<p class="mt-2 font-medium">${escapeHtml(p.name)}</p><div class="flex gap-1">${p.colors.map((c) => `<button class="h-7 w-7 rounded ring-1 ring-black/10" style="background:${escapeHtml(c)}" title="${escapeHtml(c)}" data-brand-color="${escapeHtml(c)}"></button>`).join('')}</div>`).join('');
  const items = [...(o.headlines || []).map((t) => [t, 'heading']), ...(o.headline ? [[o.headline, 'heading']] : []), ...(o.short ? [[o.short, 'subheading']] : []), ...(o.body ? [[o.body, 'body']] : []), ...(o.long ? [[o.long, 'body']] : []), ...(o.bullets || []).map((t) => [t, 'body']), ...(o.ctas || []).map((t) => [t, 'subheading'])];
  return items.map(([t, sz]) => btn(t, sz)).join('');
}

const panels = {
  text() {
    return `<h3 class="mb-3 text-sm font-semibold">Text</h3>
      <button class="btn-secondary mb-2 w-full justify-start text-2xl font-bold" data-add-text="heading">Add a heading</button>
      <button class="btn-secondary mb-2 w-full justify-start text-lg font-semibold" data-add-text="subheading">Add a subheading</button>
      <button class="btn-secondary mb-4 w-full justify-start" data-add-text="body">Add body text</button>
      <h4 class="mb-2 text-xs font-semibold uppercase text-ink-400">Font combinations</h4>
      <div class="grid grid-cols-2 gap-2">${[['Bebas Neue', 'BIG SALE'], ['Playfair Display', 'Elegant'], ['Pacifico', 'Hello!'], ['Montserrat', 'MODERN'], ['Anton', 'IMPACT'], ['Dancing Script', 'Lovely']].map(([f, t]) => `<button class="rounded-lg border border-ink-200 p-3 text-lg hover:border-brand-500" data-add-font="${f}" style="font-family:'${f}'">${t}</button>`).join('')}</div>`;
  },
  shapes() {
    const shapes = ['rect', 'circle', 'triangle', 'star', 'heart', 'arrow', 'hexagon', 'polygon'];
    return `<h3 class="mb-3 text-sm font-semibold">Shapes</h3><div class="grid grid-cols-4 gap-2">${shapes.map((s) => `<button class="grid aspect-square place-items-center rounded-lg border border-ink-200 hover:border-brand-500" data-add-shape="${s}" title="${s}"><svg viewBox="0 0 100 100" class="h-8 w-8 fill-ink-700">${s === 'rect' ? '<rect width="100" height="100" rx="6"/>' : s === 'circle' ? '<circle cx="50" cy="50" r="50"/>' : `<path d="${SHAPES[s]}"/>`}</svg></button>`).join('')}
      <button class="grid aspect-square place-items-center rounded-lg border border-ink-200 hover:border-brand-500" data-add-line title="line"><svg viewBox="0 0 100 100" class="h-8 w-8 stroke-ink-700" stroke-width="8"><line x1="5" y1="50" x2="95" y2="50"/></svg></button></div>
      <h3 class="mb-3 mt-5 text-sm font-semibold">Icons</h3><div class="grid grid-cols-4 gap-2">${Object.entries(ICONS).map(([k, p]) => `<button class="grid aspect-square place-items-center rounded-lg border border-ink-200 hover:border-brand-500" data-add-icon="${k}" title="${k}"><svg viewBox="${p === SHAPES.heart || p === SHAPES.star ? '0 0 100 100' : '0 0 24 24'}" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="${p === SHAPES.heart || p === SHAPES.star ? 8 : 2}"><path d="${p}"/></svg></button>`).join('')}</div>`;
  },
  uploads() {
    setTimeout(loadUploads, 0);
    return `<h3 class="mb-3 text-sm font-semibold">Uploads</h3><label class="btn-primary mb-3 w-full cursor-pointer">Upload image<input type="file" accept="image/*" multiple class="hidden" id="ed-upload"></label><div id="ed-upload-progress" class="mb-2 text-xs text-ink-500"></div><div id="ed-uploads" class="grid grid-cols-2 gap-2"><p class="col-span-2 text-xs text-ink-400">Loading…</p></div>`;
  },
  background() {
    const bg = doc.pages[pageIndex].background;
    const swatches = ['#ffffff', '#f8fafc', '#111827', '#6d55fb', '#ec4899', '#f97316', '#facc15', '#22c55e', '#06b6d4', '#3b82f6', '#fde68a', '#fecdd3'];
    const grads = [['#6366f1', '#ec4899'], ['#f97316', '#facc15'], ['#06b6d4', '#3b82f6'], ['#22c55e', '#14b8a6'], ['#111827', '#4b5563'], ['#fde68a', '#fb7185']];
    return `<h3 class="mb-3 text-sm font-semibold">Background</h3>
      <label class="label text-xs">Colour</label><input type="color" id="bg-color" value="${/^#[0-9a-f]{6}$/i.test(bg.color) ? bg.color : '#ffffff'}" class="h-10 w-full rounded">
      <div class="mt-3 grid grid-cols-6 gap-2">${swatches.map((c) => `<button class="aspect-square rounded-md border border-ink-200" style="background:${c}" data-bg-color="${c}"></button>`).join('')}</div>
      <label class="label mt-4 text-xs">Gradients</label><div class="grid grid-cols-3 gap-2">${grads.map(([a, b]) => `<button class="h-12 rounded-md" style="background:linear-gradient(90deg,${a},${b})" data-bg-grad="${a},${b}"></button>`).join('')}</div>
      <label class="label mt-4 text-xs">Image</label><p class="text-xs text-ink-500">Select an image on the canvas and click "Set as background", or pick from uploads.</p>
      <button class="btn-secondary btn-sm mt-2 w-full" id="bg-from-selection">Set selected image as background</button>
      ${bg.type === 'image' ? '<button class="btn-ghost btn-sm mt-2 w-full" id="bg-clear">Remove background image</button>' : ''}`;
  },
  ai() {
    return `<h3 class="mb-3 text-sm font-semibold">AI assistant</h3>
      <select class="input mb-2 py-1 text-sm" id="ai-task"><option value="headline">Headlines</option><option value="copy">Marketing copy</option><option value="cta">Calls to action</option><option value="product_description">Product description</option><option value="colors">Colour palettes</option></select>
      <textarea class="input mb-2 text-sm" id="ai-brief" rows="4" maxlength="4000" placeholder="What is this design for?">${escapeHtml(aiBrief)}</textarea>
      <button class="btn-primary btn-sm mb-3 w-full" data-ai-run>✦ Generate</button><div id="ai-out" class="space-y-1 text-xs">${aiOut}</div>
      <p class="mt-3 text-[11px] text-ink-400">Click a result to add it as text, or a colour to apply it. Everything stays editable.</p>`;
  },
  brand() {
    setTimeout(loadBrand, 0);
    return `<h3 class="mb-3 text-sm font-semibold">Brand kit</h3><div id="ed-brand" class="text-xs text-ink-500">Loading…</div>`;
  },
  layers() {
    const objs = canvas.getObjects().filter((o) => o.data).slice().reverse();
    const active = canvas.getActiveObjects();
    return `<h3 class="mb-3 text-sm font-semibold">Layers</h3>${objs.length ? '' : '<p class="text-xs text-ink-400">No elements on this page.</p>'}<ul class="space-y-1">${objs.map((o) => `<li class="flex items-center gap-1 rounded-md px-2 py-1.5 text-xs ${active.includes(o) ? 'bg-brand-50 text-brand-700' : 'hover:bg-ink-50'}" data-layer="${o.data.id}">
      <button class="flex-1 truncate text-left" data-layer-select>${escapeHtml(o.data.name)}</button>
      <button title="Up" data-layer-up>▲</button><button title="Down" data-layer-down>▼</button>
      <button title="Visibility" data-layer-hide class="${o.visible ? '' : 'opacity-40'}">👁</button><button title="Lock" data-layer-lock>${o.data.locked ? '🔒' : '🔓'}</button></li>`).join('')}</ul>`;
  },
  pages() {
    return `<h3 class="mb-3 text-sm font-semibold">Pages</h3><p class="text-xs text-ink-500">Use the page strip at the bottom to switch, add, duplicate, reorder and delete pages.</p><button class="btn-secondary btn-sm mt-3 w-full" data-page-add>Add page</button>`;
  },
};
let activePanel = 'text';
function showPanel(name) { activePanel = name; $('#left-panel').innerHTML = panels[name](); $$('[data-panel]').forEach((b) => b.classList.toggle('bg-brand-50', b.dataset.panel === name)); }
async function loadUploads() {
  const box = $('#ed-uploads');
  if (!box) return;
  const res = await api('GET', '/api/v1/media?kind=image&per_page=60');
  box.innerHTML = res.data.length ? res.data.map((a) => `<button class="thumb aspect-square border border-ink-200 hover:border-brand-500" data-add-image="${a.uuid}" data-w="${a.width || ''}" data-h="${a.height || ''}" title="${escapeHtml(a.name)}"><img src="${a.thumbnail_url}" class="h-full w-full object-cover" loading="lazy" alt=""></button>`).join('') : '<p class="col-span-2 text-xs text-ink-400">No images yet. Upload one above.</p>';
}
let brandKits = null;
let brandIndex = 0;
async function loadBrand() {
  const box = $('#ed-brand');
  if (!box) return;
  if (!brandKits) brandKits = (await api('GET', '/api/v1/brand-kits')).data;
  if (!brandKits.length) { box.innerHTML = 'No brand kits yet. <a class="text-brand-600 underline" href="/brand-kits" target="_blank">Create one</a> to reuse your logo, colours and fonts.'; return; }
  const k = brandKits[brandIndex] || brandKits[0];
  const colors = [...(k.colors?.primary || []), ...(k.colors?.secondary || [])];
  const fonts = [k.fonts?.heading?.family, k.fonts?.body?.family].filter(Boolean);
  const logos = (k.assets || []).filter((a) => a.uuid);
  box.innerHTML = `<select class="input mb-3 py-1" id="brand-kit-select">${brandKits.map((b, i) => `<option value="${i}" ${i === brandIndex ? 'selected' : ''}>${escapeHtml(b.name)}</option>`).join('')}</select>
    <p class="mb-1 font-medium text-ink-700">Colours</p><p class="mb-2">Click to colour the selection, or the background if nothing is selected.</p>
    <div class="mb-4 grid grid-cols-6 gap-2">${colors.map((c) => `<button class="aspect-square rounded-md border border-ink-200" style="background:${escapeHtml(c)}" title="${escapeHtml(c)}" data-brand-color="${escapeHtml(c)}"></button>`).join('') || '<span>None</span>'}</div>
    <p class="mb-1 font-medium text-ink-700">Fonts</p><div class="mb-4 space-y-2">${fonts.map((f, i) => `<button class="btn-secondary w-full justify-start ${i ? '' : 'text-lg font-bold'}" style="font-family:'${escapeHtml(f)}'" data-brand-font="${escapeHtml(f)}" data-brand-role="${i ? 'body' : 'heading'}">${escapeHtml(f)}</button>`).join('') || '<span>None</span>'}</div>
    <p class="mb-1 font-medium text-ink-700">Logos</p><div class="mb-4 grid grid-cols-3 gap-2">${logos.map((a) => `<button class="thumb aspect-square border border-ink-200 hover:border-brand-500" data-add-image="${a.uuid}" data-w="${a.width || ''}" data-h="${a.height || ''}"><img src="${mediaUrl(a.uuid, 'thumbnail')}" class="h-full w-full object-contain" alt=""></button>`).join('') || '<span>None</span>'}</div>
    ${k.business_name ? `<button class="btn-secondary btn-sm mb-2 w-full" data-brand-text="${escapeHtml(k.business_name)}">Add business name</button>` : ''}
    ${k.website ? `<button class="btn-secondary btn-sm mb-2 w-full" data-brand-text="${escapeHtml(k.website)}">Add website</button>` : ''}
    ${readOnly ? '' : '<button class="btn-primary btn-sm mt-2 w-full" id="brand-apply-all">Apply kit to whole design</button><p class="mt-1">Swaps accent colours and fonts on every page and fills {{brand.*}} placeholders. Undo with History.</p>'}`;
  for (const f of fonts) ensureFont(f).catch(() => {});
}

async function addImage(uuid, w, h) {
  const u = unit() * 0.6;
  const s = w && h ? Math.min(u / w, u / h, 1) : 1;
  await addElement({ type: 'image', name: 'Image', asset: uuid, x: 0, y: 0, width: w || 400, height: h || 400, scaleX: s, scaleY: s });
}

$('#left-panel').addEventListener('click', async (e) => {
  const t = e.target.closest('button');
  if (!t) return;
  const u = unit();
  if (t.dataset.addText) {
    const cfg = { heading: [u * 0.09, '700', 'Add a heading'], subheading: [u * 0.055, '600', 'Add a subheading'], body: [u * 0.035, '400', 'Add a little bit of body text'] }[t.dataset.addText];
    await addElement({ type: 'text', name: 'Text', x: 0, y: 0, width: u * 0.7, fill: '#111111', text: { content: cfg[2], fontSize: Math.round(cfg[0]), fontWeight: cfg[1], fontFamily: 'Inter', align: 'center' } });
  } else if (t.dataset.addFont) {
    await ensureFont(t.dataset.addFont);
    await addElement({ type: 'text', name: 'Text', x: 0, y: 0, width: u * 0.7, fill: '#111111', text: { content: t.textContent, fontSize: Math.round(u * 0.1), fontFamily: t.dataset.addFont, align: 'center' } });
  } else if (t.dataset.addShape) {
    const s = t.dataset.addShape;
    await addElement({ type: 'shape', shape: s, name: s[0].toUpperCase() + s.slice(1), x: 0, y: 0, width: u * 0.3, height: u * 0.3, fill: '#6d55fb' });
  } else if (t.hasAttribute('data-add-line')) {
    await addElement({ type: 'line', name: 'Line', x: 0, y: 0, points: [{ x: 0, y: 0 }, { x: u * 0.4, y: 0 }], stroke: { color: '#111111', width: Math.max(2, u * 0.006) } });
  } else if (t.dataset.addIcon) {
    await addElement({ type: 'icon', name: t.dataset.addIcon, path: ICONS[t.dataset.addIcon], x: 0, y: 0, width: u * 0.15, height: u * 0.15, fill: 'transparent', stroke: { color: '#111111', width: 2 } });
  } else if (t.dataset.addImage) {
    await addImage(t.dataset.addImage, +t.dataset.w, +t.dataset.h);
  } else if (t.hasAttribute('data-ai-run')) {
    aiBrief = $('#ai-brief').value.trim();
    const task = $('#ai-task').value;
    if (aiBrief.length < 3) return toast('Describe what the design is for first.', 'error');
    t.disabled = true; t.textContent = 'Generating…';
    try {
      const { data } = await api('POST', '/api/v1/ai/generate', { task, prompt: aiBrief, project: project.uuid });
      aiOut = aiRender(task, data.output);
      $('#ai-out').innerHTML = aiOut;
    } catch (err) { toast(err.message, 'error'); } finally { t.disabled = false; t.textContent = '✦ Generate'; }
  } else if (t.dataset.aiText) {
    const cfg = { heading: [u * 0.08, '700'], subheading: [u * 0.05, '600'], body: [u * 0.032, '400'] }[t.dataset.size] || [u * 0.04, '400'];
    await addElement({ type: 'text', name: 'AI text', x: 0, y: 0, width: u * 0.8, fill: '#111111', text: { content: t.dataset.aiText, fontSize: Math.round(cfg[0]), fontWeight: cfg[1], fontFamily: 'Inter', align: 'center' } });
  } else if (t.dataset.brandColor) {
    const objs = canvas.getActiveObjects();
    if (!objs.length) return setBackground({ type: 'color', color: t.dataset.brandColor });
    objs.forEach((o) => { if (o.type === 'line' || (o.fill === 'transparent' && o.stroke)) o.set('stroke', t.dataset.brandColor); else { o.set('fill', t.dataset.brandColor); if (o.data) o.data.fill = t.dataset.brandColor; } });
    canvas.requestRenderAll(); commit(); refreshUi();
  } else if (t.dataset.brandFont) {
    const f = t.dataset.brandFont;
    await ensureFont(f);
    const texts = canvas.getActiveObjects().filter((o) => o.type === 'textbox');
    if (texts.length) { texts.forEach((o) => o.set('fontFamily', f)); canvas.requestRenderAll(); commit(); refreshUi(); }
    else await addElement({ type: 'text', name: 'Text', x: 0, y: 0, width: u * 0.7, fill: '#111111', text: { content: t.dataset.brandRole === 'heading' ? 'Brand heading' : 'Brand body text', fontSize: Math.round(u * (t.dataset.brandRole === 'heading' ? 0.08 : 0.035)), fontWeight: t.dataset.brandRole === 'heading' ? '700' : '400', fontFamily: f, align: 'center' } });
  } else if (t.dataset.brandText) {
    const k = brandKits[brandIndex];
    const f = k.fonts?.heading?.family || 'Inter';
    await ensureFont(f);
    await addElement({ type: 'text', name: 'Text', x: 0, y: 0, width: u * 0.7, fill: k.colors?.primary?.[0] || '#111111', text: { content: t.dataset.brandText, fontSize: Math.round(u * 0.05), fontWeight: '700', fontFamily: f, align: 'center' } });
  } else if (t.id === 'brand-apply-all') {
    if (!(await confirmDialog('Apply this brand kit to every page? A version is saved first so you can restore it from History.'))) return;
    try {
      await autosave.flush(false, true, 'Before brand kit');
      await api('POST', `/api/v1/projects/${project.uuid}/apply-brand`, { brand_kit: brandKits[brandIndex].uuid, revision: autosave.revision });
      autosave.clearRecovery?.();
      location.reload();
    } catch (err) { toast(err.message, 'error'); }
  } else if (t.dataset.bgColor) {
    setBackground({ type: 'color', color: t.dataset.bgColor });
  } else if (t.dataset.bgGrad) {
    const [a, b] = t.dataset.bgGrad.split(',');
    setBackground({ type: 'gradient', color: a, gradient: { type: 'linear', angle: 135, stops: [{ offset: 0, color: a }, { offset: 1, color: b }] } });
  } else if (t.id === 'bg-from-selection') {
    const o = canvas.getActiveObject();
    if (!o || o.data?.type !== 'image') return toast('Select an image first');
    canvas.remove(o);
    setBackground({ type: 'image', color: '#ffffff', asset: o.data.asset, fit: 'cover' });
  } else if (t.id === 'bg-clear') {
    setBackground({ type: 'color', color: '#ffffff' });
  } else if (t.hasAttribute('data-page-add')) {
    addPage();
  } else {
    const li = t.closest('[data-layer]');
    if (!li) return;
    const obj = canvas.getObjects().find((o) => o.data?.id === li.dataset.layer);
    if (!obj) return;
    if (t.hasAttribute('data-layer-select')) { canvas.setActiveObject(obj); }
    else if (t.hasAttribute('data-layer-up')) { canvas.bringForward(obj); }
    else if (t.hasAttribute('data-layer-down')) { canvas.sendBackwards(obj); }
    else if (t.hasAttribute('data-layer-hide')) { obj.visible = !obj.visible; if (!obj.visible) canvas.discardActiveObject(); }
    else if (t.hasAttribute('data-layer-lock')) { setLocked(obj, !obj.data.locked); }
    canvas.requestRenderAll();
    commit();
    refreshUi();
  }
});
$('#left-panel').addEventListener('input', (e) => { if (e.target.id === 'bg-color') setBackground({ type: 'color', color: e.target.value }, false); });
$('#left-panel').addEventListener('change', async (e) => {
  if (e.target.id === 'brand-kit-select') { brandIndex = +e.target.value; loadBrand(); }
  if (e.target.id === 'bg-color') commit();
  if (e.target.id === 'ed-upload') {
    for (const file of e.target.files) {
      try {
        const a = await uploadFile(file, { onProgress: (p) => { $('#ed-upload-progress').textContent = `Uploading ${file.name} ${Math.round(p * 100)}%`; } });
        $('#ed-upload-progress').textContent = '';
        await addImage(a.uuid, a.width, a.height);
      } catch (err) { toast(err.message, 'error'); }
    }
    loadUploads();
  }
});
$$('[data-panel]').forEach((b) => b.addEventListener('click', () => showPanel(b.dataset.panel)));

async function setBackground(bg, record = true) {
  doc.pages[pageIndex].background = bg;
  await applyBackground(bg);
  if (record) { commit(); if (activePanel === 'background') showPanel('background'); }
}
function setLocked(obj, locked) {
  obj.data.locked = locked;
  obj.set({ lockMovementX: locked, lockMovementY: locked, lockRotation: locked, lockScalingX: locked, lockScalingY: locked, hasControls: !locked });
}

// ---- Properties panel -------------------------------------------------------
const row = (label, html) => `<div class="mb-3"><label class="label text-xs">${label}</label>${html}</div>`;
const num = (prop, v, step = 1, min = '', max = '') => `<input class="input py-1" type="number" data-prop="${prop}" value="${round(v, 2)}" step="${step}" min="${min}" max="${max}">`;
const range = (prop, v, min, max, step) => `<input class="w-full" type="range" data-prop="${prop}" value="${v}" min="${min}" max="${max}" step="${step}">`;
const colorInput = (prop, v) => `<input type="color" class="h-9 w-full rounded" data-prop="${prop}" value="${/^#[0-9a-f]{6}$/i.test(v || '') ? v : '#000000'}">`;

function renderProps() {
  const p = $('#props-panel');
  const objs = canvas.getActiveObjects();
  if (!objs.length) {
    p.innerHTML = `<h3 class="mb-3 text-sm font-semibold">Page</h3><p class="text-xs text-ink-500">${doc.canvas.width} × ${doc.canvas.height}px · page ${pageIndex + 1} of ${doc.pages.length}</p>
      <p class="mt-4 text-xs text-ink-400">Select an element to edit its properties. Shortcuts: Ctrl+Z undo, Ctrl+Shift+Z redo, Ctrl+C/V copy/paste, Ctrl+D duplicate, Ctrl+G group, Delete remove, arrows nudge.</p>`;
    return;
  }
  const o = canvas.getActiveObject();
  if (o.type === 'activeSelection') {
    p.innerHTML = `<h3 class="mb-3 text-sm font-semibold">${objs.length} elements</h3>${alignButtons()}<div class="grid grid-cols-2 gap-2"><button class="btn-secondary btn-sm" data-act="group">Group</button><button class="btn-secondary btn-sm" data-act="duplicate">Duplicate</button><button class="btn-danger btn-sm col-span-2" data-act="delete">Delete</button></div>`;
    return;
  }
  const d = o.data;
  const fill = typeof o.fill === 'string' ? o.fill : (o.fill?.colorStops?.[0]?.color || '#000000');
  let html = `<div class="mb-3 flex items-center justify-between"><input class="rounded border border-transparent px-1 text-sm font-semibold hover:border-ink-200" data-prop="name" value="${escapeHtml(d.name)}"><span class="chip">${d.type}</span></div>`;
  html += `<div class="grid grid-cols-2 gap-2">${row('X', num('left', o.left))}${row('Y', num('top', o.top))}${row('W', num('w', o.getScaledWidth(), 1, 1))}${row('H', num('h', o.getScaledHeight(), 1, 1))}${row('Rotation', num('angle', o.angle, 1, -360, 360))}${row('Opacity %', num('opacity', o.opacity * 100, 1, 0, 100))}</div>`;
  if (d.type === 'text') {
    html += row('Font', `<select class="input py-1" data-prop="fontFamily">${FONTS.map((f) => `<option ${f === o.fontFamily ? 'selected' : ''}>${f}</option>`).join('')}</select>`);
    html += `<div class="grid grid-cols-2 gap-2">${row('Size', num('fontSize', o.fontSize, 1, 1, 2000))}${row('Weight', `<select class="input py-1" data-prop="fontWeight">${[300, 400, 500, 600, 700, 800, 900].map((w) => `<option ${String(w) === String(o.fontWeight) ? 'selected' : ''}>${w}</option>`).join('')}</select>`)}${row('Line height', num('lineHeight', o.lineHeight, 0.05, 0.5, 5))}${row('Spacing', num('charSpacing', o.charSpacing / 10, 0.5))}</div>`;
    html += `<div class="mb-3 flex flex-wrap gap-1">${['left', 'center', 'right', 'justify'].map((a) => `<button class="btn-sm btn ${o.textAlign === a ? 'bg-ink-900 text-white' : 'border border-ink-200'}" data-set="textAlign:${a}">${a[0].toUpperCase()}</button>`).join('')}
      <button class="btn-sm btn border border-ink-200 font-bold" data-toggle="bold">B</button><button class="btn-sm btn border border-ink-200 italic" data-toggle="italic">I</button><button class="btn-sm btn border border-ink-200 underline" data-toggle="underline">U</button><button class="btn-sm btn border border-ink-200" data-toggle="upper">Aa</button></div>`;
    html += row('Text highlight', `<div class="flex gap-2">${colorInput('textBackgroundColor', o.textBackgroundColor)}<button class="btn-ghost btn-sm" data-set="textBackgroundColor:">None</button></div>`);
  }
  if (['text', 'shape', 'icon'].includes(d.type)) {
    html += row('Fill', `<div class="flex gap-2">${colorInput('fill', fill)}<button class="btn-ghost btn-sm" data-act="gradient" title="Gradient fill">Gradient</button>${d.type !== 'text' ? '<button class="btn-ghost btn-sm" data-set="fill:transparent">None</button>' : ''}</div>`);
  }
  if (d.type === 'shape' && o.type === 'rect') html += row('Corner radius', range('rx', o.rx || 0, 0, Math.min(o.width, o.height) / 2, 1));
  html += `<details class="mb-3" ${o.strokeWidth ? 'open' : ''}><summary class="cursor-pointer text-xs font-medium text-ink-700">Border</summary><div class="mt-2 grid grid-cols-2 gap-2">${colorInput('stroke', o.stroke)}${num('strokeWidth', o.strokeWidth || 0, 1, 0, 500)}</div><label class="mt-2 flex items-center gap-2 text-xs"><input type="checkbox" data-prop="dashed" ${o.strokeDashArray?.length ? 'checked' : ''}> Dashed</label></details>`;
  html += `<details class="mb-3" ${o.shadow ? 'open' : ''}><summary class="cursor-pointer text-xs font-medium text-ink-700">Shadow</summary><label class="mt-2 flex items-center gap-2 text-xs"><input type="checkbox" data-prop="shadowOn" ${o.shadow ? 'checked' : ''}> Enable</label>${o.shadow ? `<div class="mt-2 grid grid-cols-3 gap-2">${num('shadowBlur', o.shadow.blur, 1, 0, 200)}${num('shadowX', o.shadow.offsetX)}${num('shadowY', o.shadow.offsetY)}</div>${colorInput('shadowColor', o.shadow.color?.startsWith('#') ? o.shadow.color : '#000000')}` : ''}</details>`;
  if (d.type === 'image') {
    const f = d.filters || {};
    html += `<details class="mb-3" open><summary class="cursor-pointer text-xs font-medium text-ink-700">Adjust</summary><div class="mt-2">${[['brightness', -1, 1, 0.02, 0], ['contrast', 0, 3, 0.02, 1], ['saturation', 0, 3, 0.02, 1], ['exposure', -3, 3, 0.05, 0], ['hue', -180, 180, 1, 0], ['blur', 0, 50, 1, 0], ['sharpen', 0, 5, 0.1, 0]].map(([k, mn, mx, st, def]) => row(k[0].toUpperCase() + k.slice(1), range('filter:' + k, f[k] ?? def, mn, mx, st))).join('')}
      <div class="flex flex-wrap gap-2 text-xs">${['grayscale', 'sepia', 'invert'].map((k) => `<label class="flex items-center gap-1"><input type="checkbox" data-prop="filter:${k}" ${f[k] ? 'checked' : ''}>${k}</label>`).join('')}</div><button class="btn-ghost btn-sm mt-2" data-act="reset-filters">Reset adjustments</button></div></details>`;
    html += row('Mask', `<select class="input py-1" data-prop="mask">${['none', 'circle', 'rounded', 'star', 'heart', 'hexagon'].map((m) => `<option ${m === (d.mask || 'none') ? 'selected' : ''}>${m}</option>`).join('')}</select>`);
    const nw = o._element?.naturalWidth || o.width, nh = o._element?.naturalHeight || o.height;
    html += `<details class="mb-3"><summary class="cursor-pointer text-xs font-medium text-ink-700">Crop</summary><div class="mt-2 grid grid-cols-2 gap-2">${row('Left %', num('cropL', (o.cropX || 0) / nw * 100, 1, 0, 95))}${row('Top %', num('cropT', (o.cropY || 0) / nh * 100, 1, 0, 95))}${row('Right %', num('cropR', (nw - (o.cropX || 0) - o.width) / nw * 100, 1, 0, 95))}${row('Bottom %', num('cropB', (nh - (o.cropY || 0) - o.height) / nh * 100, 1, 0, 95))}</div></details>`;
  }
  html += alignButtons();
  html += `<div class="grid grid-cols-2 gap-2">
    <button class="btn-secondary btn-sm" data-act="duplicate">Duplicate</button><button class="btn-secondary btn-sm" data-act="lock">${d.locked ? 'Unlock' : 'Lock'}</button>
    <button class="btn-secondary btn-sm" data-act="front">Bring to front</button><button class="btn-secondary btn-sm" data-act="back">Send to back</button>
    <button class="btn-secondary btn-sm" data-act="flipX">Flip H</button><button class="btn-secondary btn-sm" data-act="flipY">Flip V</button>
    ${d.type === 'group' ? '<button class="btn-secondary btn-sm col-span-2" data-act="ungroup">Ungroup</button>' : ''}
    <button class="btn-danger btn-sm col-span-2" data-act="delete">Delete</button></div>`;
  p.innerHTML = html;
}
const alignButtons = () => `<p class="mb-1 text-xs font-medium text-ink-700">Align to page</p><div class="mb-3 grid grid-cols-6 gap-1">${[['left', '⇤'], ['hcenter', '↔'], ['right', '⇥'], ['top', '⤒'], ['vcenter', '↕'], ['bottom', '⤓']].map(([a, l]) => `<button class="btn-secondary btn-sm px-0" data-align="${a}" title="${a}">${l}</button>`).join('')}</div>`;

function applyFilters(o) {
  const tmp = { ...o.data };
  elementToObject({ ...objectToElement(o), filters: tmp.filters }).then((n) => {
    if (!n) return;
    o.filters = n.filters; o.applyFilters(); canvas.requestRenderAll();
  });
}

$('#props-panel').addEventListener('input', (e) => {
  const prop = e.target.dataset.prop;
  const o = canvas.getActiveObject();
  if (!prop || !o) return;
  const v = e.target.type === 'checkbox' ? e.target.checked : e.target.value;
  const n = parseFloat(v);
  switch (true) {
    case prop === 'name': o.data.name = v; break;
    case prop === 'left' || prop === 'top' || prop === 'angle': if (!isNaN(n)) o.set(prop, n); break;
    case prop === 'w': if (n > 0) o.type === 'textbox' ? o.set({ width: n / o.scaleX }) : o.set({ scaleX: n / o.width }); break;
    case prop === 'h': if (n > 0 && o.type !== 'textbox') o.set({ scaleY: n / o.height }); break;
    case prop === 'opacity': o.set('opacity', Math.max(0, Math.min(1, n / 100))); break;
    case prop === 'fill': o.set('fill', v); o.data.fill = v; break;
    case prop === 'charSpacing': o.set('charSpacing', n * 10); break;
    case ['fontSize', 'lineHeight', 'strokeWidth', 'rx'].includes(prop): if (!isNaN(n)) { o.set(prop, n); if (prop === 'rx') o.set('ry', n); if (prop === 'strokeWidth' && !o.stroke) o.set('stroke', '#000000'); } break;
    case prop === 'fontFamily': ensureFont(v).then(() => { o.set('fontFamily', v); canvas.requestRenderAll(); commit(); }); return;
    case prop === 'fontWeight' || prop === 'stroke' || prop === 'textBackgroundColor': o.set(prop, v); break;
    case prop === 'dashed': o.set('strokeDashArray', v ? [o.strokeWidth * 3 || 6, o.strokeWidth * 2 || 4] : null); break;
    case prop === 'shadowOn': o.set('shadow', v ? new fabric.Shadow({ color: 'rgba(0,0,0,0.35)', blur: 20, offsetX: 6, offsetY: 6 }) : null); renderProps(); break;
    case prop.startsWith('shadow'): { const s = o.shadow; if (!s) break; if (prop === 'shadowBlur') s.blur = n; if (prop === 'shadowX') s.offsetX = n; if (prop === 'shadowY') s.offsetY = n; if (prop === 'shadowColor') s.color = v; break; }
    case prop.startsWith('filter:'): { const k = prop.slice(7); o.data.filters = { ...(o.data.filters || {}), [k]: e.target.type === 'checkbox' ? (v ? 1 : 0) : n }; applyFilters(o); break; }
    case prop === 'mask': o.data.mask = v; elementToObject(objectToElement(o)).then((n2) => { o.clipPath = n2?.clipPath || null; o.dirty = true; canvas.requestRenderAll(); commit(); }); return;
    case prop.startsWith('crop'): {
      const el = o._element; const nw = el.naturalWidth, nh = el.naturalHeight;
      const g = (k) => Math.max(0, Math.min(95, parseFloat($(`[data-prop="${k}"]`).value) || 0)) / 100;
      const l = g('cropL'), t = g('cropT'), r = g('cropR'), b = g('cropB');
      if (l + r >= 0.95 || t + b >= 0.95) break;
      o.set({ cropX: nw * l, cropY: nh * t, width: nw * (1 - l - r), height: nh * (1 - t - b) });
      if (o.clipPath) { o.data.mask && elementToObject(objectToElement(o)).then((n2) => { o.clipPath = n2?.clipPath || null; canvas.requestRenderAll(); }); }
      break;
    }
  }
  o.setCoords();
  canvas.requestRenderAll();
  commitDebounced();
});
let commitTimer;
function commitDebounced() { clearTimeout(commitTimer); commitTimer = setTimeout(commit, 300); }

$('#props-panel').addEventListener('click', (e) => {
  const b = e.target.closest('button');
  const o = canvas.getActiveObject();
  if (!b || !o) return;
  if (b.dataset.set) { const [k, v] = b.dataset.set.split(':'); o.set(k, v); if (k === 'fill') o.data.fill = v; }
  if (b.dataset.toggle) {
    const t = b.dataset.toggle;
    if (t === 'bold') o.set('fontWeight', Number(o.fontWeight) >= 600 ? '400' : '700');
    if (t === 'italic') o.set('fontStyle', o.fontStyle === 'italic' ? 'normal' : 'italic');
    if (t === 'underline') o.set('underline', !o.underline);
    if (t === 'upper') { const up = o.data.textTransform !== 'uppercase'; o.data.textTransform = up ? 'uppercase' : 'none'; o.set('text', up ? o.text.toUpperCase() : o.text); }
  }
  if (b.dataset.align) alignObject(o, b.dataset.align);
  if (b.dataset.act) return action(b.dataset.act);
  canvas.requestRenderAll();
  commit();
  renderProps();
});

function alignObject(o, a) {
  const r = o.getBoundingRect(true, true);
  const W = doc.canvas.width, H = doc.canvas.height;
  const dx = { left: -r.left, hcenter: (W - r.width) / 2 - r.left, right: W - r.width - r.left }[a] ?? 0;
  const dy = { top: -r.top, vcenter: (H - r.height) / 2 - r.top, bottom: H - r.height - r.top }[a] ?? 0;
  o.set({ left: o.left + dx, top: o.top + dy });
  o.setCoords();
}

async function action(act) {
  const o = canvas.getActiveObject();
  if (readOnly) return;
  switch (act) {
    case 'delete':
      canvas.getActiveObjects().forEach((x) => canvas.remove(x));
      canvas.discardActiveObject();
      break;
    case 'duplicate': {
      if (!o) return;
      const els = serializeSelection();
      canvas.discardActiveObject();
      const created = [];
      for (const el of els) {
        const n = await elementToObject(reId({ ...el, x: el.x + 24, y: el.y + 24, name: el.name }));
        if (n) { canvas.add(n); created.push(n); }
      }
      selectObjects(created);
      break;
    }
    case 'lock': if (o) setLocked(o, !o.data.locked); break;
    case 'front': if (o) canvas.bringToFront(o); break;
    case 'back': if (o) canvas.sendToBack(o); break;
    case 'flipX': if (o) o.set('flipX', !o.flipX); break;
    case 'flipY': if (o) o.set('flipY', !o.flipY); break;
    case 'group': {
      if (!o || o.type !== 'activeSelection') return;
      const g = o.toGroup();
      g.data = { id: uid(), type: 'group', name: 'Group' };
      break;
    }
    case 'ungroup': {
      if (!o || o.type !== 'group') return;
      const sel = o.toActiveSelection();
      sel.getObjects().forEach((x) => { x.data = x.data || { id: uid(), type: 'shape', name: 'Element' }; });
      break;
    }
    case 'gradient': {
      if (!o) return;
      const base = typeof o.fill === 'string' && o.fill !== 'transparent' ? o.fill : '#6366f1';
      const fill = { gradient: { type: 'linear', angle: 90, stops: [{ offset: 0, color: base }, { offset: 1, color: '#ec4899' }] } };
      o.data.fill = fill;
      o.set('fill', toFabricFill(fill, o.width, o.height));
      break;
    }
    case 'reset-filters': if (o) { o.data.filters = {}; applyFilters(o); } break;
  }
  canvas.requestRenderAll();
  commit();
  renderProps();
}

function reId(el) { const n = { ...el, id: uid() }; if (n.children) n.children = n.children.map(reId); return n; }
function serializeSelection() {
  const o = canvas.getActiveObject();
  if (!o) return [];
  if (o.type === 'activeSelection') {
    // Serialize with absolute coordinates.
    const objs = o.getObjects();
    canvas.discardActiveObject();
    const els = objs.map(objectToElement);
    selectObjects(objs);
    return els;
  }
  return [objectToElement(o)];
}
function selectObjects(objs) {
  if (!objs.length) return;
  canvas.setActiveObject(objs.length === 1 ? objs[0] : new fabric.ActiveSelection(objs, { canvas }));
  canvas.requestRenderAll();
}

// ---- Pages --------------------------------------------------------------------
const thumbs = new Map();
function renderPages() {
  const strip = $('#page-strip');
  const ratio = doc.canvas.width / doc.canvas.height;
  strip.innerHTML = doc.pages.map((p, i) => `<div class="group relative shrink-0" data-page="${i}" draggable="true">
    <button class="block overflow-hidden rounded-md border-2 ${i === pageIndex ? 'border-brand-600' : 'border-ink-200'} bg-white" style="height:64px;width:${Math.round(64 * ratio)}px" data-page-open>${thumbs.get(p.id) ? `<img src="${thumbs.get(p.id)}" class="h-full w-full object-contain" alt="">` : ''}</button>
    <span class="absolute bottom-1 left-1 rounded bg-ink-900/70 px-1 text-[10px] text-white">${i + 1}</span>
    <div class="absolute right-0.5 top-0.5 hidden gap-0.5 group-hover:flex"><button class="rounded bg-white/90 px-1 text-[10px] shadow" data-page-dup title="Duplicate page">⧉</button>${doc.pages.length > 1 ? '<button class="rounded bg-white/90 px-1 text-[10px] shadow" data-page-del title="Delete page">✕</button>' : ''}</div></div>`).join('')
    + `<button class="grid h-16 w-16 shrink-0 place-items-center rounded-md border-2 border-dashed border-ink-200 text-ink-400 hover:border-brand-500 hover:text-brand-600" data-page-add title="Add page">+</button>`;
}
function updateThumb() {
  if (!doc.pages[pageIndex]) return;
  thumbs.set(doc.pages[pageIndex].id, canvas.toDataURL({ format: 'png', multiplier: 120 / Math.max(doc.canvas.width, doc.canvas.height) / zoom }));
  renderPages();
}
async function addPage(copyFrom = null) {
  syncPage();
  const page = copyFrom !== null ? reIdPage(doc.pages[copyFrom]) : { id: uid('pg_'), name: `Page ${doc.pages.length + 1}`, background: { type: 'color', color: '#ffffff' }, elements: [] };
  const at = copyFrom !== null ? copyFrom + 1 : doc.pages.length;
  doc.pages.splice(at, 0, page);
  await loadPage(at);
  commit();
}
function reIdPage(p) { return { ...JSON.parse(JSON.stringify(p)), id: uid('pg_'), name: `${p.name} copy`, elements: p.elements.map(reId) }; }
$('#page-strip').addEventListener('click', async (e) => {
  const b = e.target.closest('button');
  if (!b) return;
  const i = +b.closest('[data-page]')?.dataset.page;
  if (b.hasAttribute('data-page-add')) return addPage();
  if (b.hasAttribute('data-page-open') && i !== pageIndex) { syncPage(); updateThumb(); await loadPage(i); }
  if (b.hasAttribute('data-page-dup')) await addPage(i);
  if (b.hasAttribute('data-page-del')) {
    if (!(await confirmDialog(`Delete page ${i + 1}?`, { confirmText: 'Delete', danger: true }))) return;
    syncPage();
    doc.pages.splice(i, 1);
    await loadPage(Math.min(pageIndex >= i ? Math.max(0, pageIndex - 1) : pageIndex, doc.pages.length - 1));
    commit();
  }
});
let dragFrom = null;
$('#page-strip').addEventListener('dragstart', (e) => { dragFrom = +e.target.closest('[data-page]')?.dataset.page; });
$('#page-strip').addEventListener('dragover', (e) => e.preventDefault());
$('#page-strip').addEventListener('drop', async (e) => {
  const to = +e.target.closest('[data-page]')?.dataset.page;
  if (dragFrom === null || isNaN(to) || to === dragFrom) return;
  syncPage();
  const current = doc.pages[pageIndex];
  const [moved] = doc.pages.splice(dragFrom, 1);
  doc.pages.splice(to, 0, moved);
  pageIndex = doc.pages.indexOf(current);
  dragFrom = null;
  commit();
  renderPages();
});

// ---- Fonts --------------------------------------------------------------------
const loadedFonts = new Set(['Inter']);
async function ensureFont(family) {
  if (loadedFonts.has(family)) return;
  const link = document.createElement('link');
  link.rel = 'stylesheet';
  link.href = `https://fonts.googleapis.com/css2?family=${encodeURIComponent(family).replace(/%20/g, '+')}:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;0,900;1,400;1,700&display=swap`;
  document.head.appendChild(link);
  await new Promise((r) => { link.onload = r; link.onerror = r; });
  await document.fonts.load(`400 24px "${family}"`).catch(() => {});
  await document.fonts.load(`700 24px "${family}"`).catch(() => {});
  loadedFonts.add(family);
}
async function ensureDocumentFonts() {
  const fams = new Set();
  const walk = (els) => els.forEach((el) => { if (el.type === 'text') fams.add(el.text?.fontFamily || 'Inter'); if (el.children) walk(el.children); });
  doc.pages.forEach((p) => walk(p.elements));
  await Promise.all([...fams].filter((f) => FONTS.includes(f)).map(ensureFont));
}

// ---- Keyboard shortcuts -----------------------------------------------------
document.addEventListener('keydown', async (e) => {
  const tag = document.activeElement?.tagName;
  const editingText = canvas.getActiveObject()?.isEditing;
  if (['INPUT', 'TEXTAREA', 'SELECT'].includes(tag) || editingText) return;
  const mod = e.ctrlKey || e.metaKey;
  const k = e.key.toLowerCase();
  if (mod && k === 'z') { e.preventDefault(); const s = e.shiftKey ? history.redo() : history.undo(); if (s) await restoreSnapshot(s); }
  else if (mod && k === 'y') { e.preventDefault(); const s = history.redo(); if (s) await restoreSnapshot(s); }
  else if (mod && k === 's') { e.preventDefault(); autosave.flush(false, true); }
  else if (mod && k === 'c') { clipboard = serializeSelection(); }
  else if (mod && k === 'x') { clipboard = serializeSelection(); action('delete'); }
  else if (mod && k === 'v' && clipboard) {
    e.preventDefault();
    canvas.discardActiveObject();
    const created = [];
    for (const el of clipboard) { const n = await elementToObject(reId({ ...el, x: el.x + 20, y: el.y + 20 })); if (n) { canvas.add(n); created.push(n); } }
    clipboard = clipboard.map((el) => ({ ...el, x: el.x + 20, y: el.y + 20 }));
    selectObjects(created); commit();
  }
  else if (mod && k === 'd') { e.preventDefault(); action('duplicate'); }
  else if (mod && k === 'g') { e.preventDefault(); action(e.shiftKey ? 'ungroup' : 'group'); }
  else if (mod && k === 'a') { e.preventDefault(); selectObjects(canvas.getObjects().filter((o) => o.data && o.selectable !== false)); }
  else if (k === 'delete' || k === 'backspace') { if (canvas.getActiveObject()) { e.preventDefault(); action('delete'); } }
  else if (k.startsWith('arrow') && canvas.getActiveObject()) {
    e.preventDefault();
    const step = e.shiftKey ? 10 : 1;
    const o = canvas.getActiveObject();
    if (o.data?.locked) return;
    o.set({ left: o.left + (k === 'arrowleft' ? -step : k === 'arrowright' ? step : 0), top: o.top + (k === 'arrowup' ? -step : k === 'arrowdown' ? step : 0) });
    o.setCoords(); canvas.requestRenderAll(); commitDebounced(); renderProps();
  }
  else if ((k === '=' || k === '+') && mod) { e.preventDefault(); setZoom(zoom * 1.2); }
  else if (k === '-' && mod) { e.preventDefault(); setZoom(zoom / 1.2); }
  else if (k === '0' && mod) { e.preventDefault(); zoomToFit(); }
});
$('#stage').addEventListener('wheel', (e) => { if (e.ctrlKey || e.metaKey) { e.preventDefault(); setZoom(zoom * (e.deltaY < 0 ? 1.1 : 1 / 1.1)); } }, { passive: false });

// ---- Toolbar ------------------------------------------------------------------
$$('[data-cmd]').forEach((b) => b.addEventListener('click', async () => {
  const c = b.dataset.cmd;
  if (c === 'undo') { const s = history.undo(); if (s) await restoreSnapshot(s); }
  if (c === 'redo') { const s = history.redo(); if (s) await restoreSnapshot(s); }
  if (c === 'zoom-in') setZoom(zoom * 1.2);
  if (c === 'zoom-out') setZoom(zoom / 1.2);
  if (c === 'zoom-fit') zoomToFit();
  if (c === 'save') { await autosave.flush(false, true, 'Manual save'); uploadThumb(); }
  if (c === 'export') openExport();
  if (c === 'resize') openResize();
  if (c === 'versions') openVersions();
}));
$('#project-title').addEventListener('change', async (e) => {
  try { await api('PATCH', `/api/v1/projects/${project.uuid}`, { title: e.target.value.trim() || 'Untitled' }); document.title = e.target.value; } catch (err) { toast(err.message, 'error'); }
});

function modal(html) {
  const wrap = document.createElement('div');
  wrap.className = 'modal-backdrop';
  wrap.innerHTML = `<div class="modal max-w-md p-6">${html}</div>`;
  wrap.addEventListener('click', (e) => { if (e.target === wrap || e.target.closest('[data-close]')) wrap.remove(); });
  document.body.appendChild(wrap);
  return wrap;
}

function renderPageImage(index, format, multiplier) {
  // Renders a page to a data URL on an offscreen canvas at full resolution.
  return new Promise(async (resolve) => {
    const el = document.createElement('canvas');
    const off = new fabric.StaticCanvas(el, { width: doc.canvas.width, height: doc.canvas.height, enableRetinaScaling: false });
    const page = doc.pages[index];
    off.setBackgroundColor(backgroundFill(page.background, doc.canvas.width, doc.canvas.height), () => {});
    if (page.background.type === 'image' && index === pageIndex && canvas.backgroundImage) off.setBackgroundImage(canvas.backgroundImage, () => {});
    for (const e of page.elements) { const o = await elementToObject(e).catch(() => null); if (o) off.add(o); }
    off.renderAll();
    const url = off.toDataURL({ format, quality: 0.92, multiplier });
    off.dispose();
    resolve(url);
  });
}
function openExport() {
  const w = modal(`<h3 class="text-lg font-semibold">Download</h3>
    <label class="label mt-4">File type</label><select class="input" id="ex-format"><option value="png">PNG (best quality)</option><option value="jpeg">JPG (small file)</option><option value="webp">WebP</option></select>
    <label class="label mt-3">Size</label><select class="input" id="ex-scale"><option value="0.5">0.5× (${doc.canvas.width / 2}×${doc.canvas.height / 2})</option><option value="1" selected>1× (${doc.canvas.width}×${doc.canvas.height})</option><option value="2">2× (${doc.canvas.width * 2}×${doc.canvas.height * 2})</option></select>
    <label class="label mt-3">Pages</label><select class="input" id="ex-pages"><option value="current">Current page</option><option value="all">All pages (${doc.pages.length})</option></select>
    <p class="mt-3 text-xs text-ink-500">PDF and server-rendered exports with plan limits are available from the export queue.</p>
    <div class="mt-6 flex justify-end gap-2"><button class="btn-secondary" data-close>Cancel</button><button class="btn-primary" id="ex-go">Download</button></div>`);
  $('#ex-go', w).onclick = async () => {
    syncPage();
    const format = $('#ex-format', w).value, mult = +$('#ex-scale', w).value;
    const idx = $('#ex-pages', w).value === 'all' ? doc.pages.map((_, i) => i) : [pageIndex];
    $('#ex-go', w).disabled = true; $('#ex-go', w).textContent = 'Rendering…';
    for (const i of idx) {
      const url = await renderPageImage(i, format, mult);
      const a = document.createElement('a');
      a.href = url; a.download = `${(project.title || 'design').replace(/[^\w\- ]+/g, '').trim() || 'design'}${idx.length > 1 ? `-${i + 1}` : ''}.${format === 'jpeg' ? 'jpg' : format}`;
      a.click();
    }
    w.remove();
    toast('Download started', 'success');
  };
}
function openResize() {
  const opts = Object.entries(boot.presets).filter(([, p]) => p[4] !== 'video').map(([k, p]) => `<option value="${p[2]}x${p[3]}">${escapeHtml(p[0])} — ${p[2]}×${p[3]}</option>`).join('');
  const w = modal(`<h3 class="text-lg font-semibold">Resize design</h3><label class="label mt-4">Preset</label><select class="input" id="rs-preset"><option value="">Custom…</option>${opts}</select>
    <div class="mt-3 grid grid-cols-2 gap-2"><div><label class="label">Width</label><input class="input" type="number" id="rs-w" value="${doc.canvas.width}" min="16" max="8192"></div><div><label class="label">Height</label><input class="input" type="number" id="rs-h" value="${doc.canvas.height}" min="16" max="8192"></div></div>
    <label class="mt-3 flex items-center gap-2 text-sm"><input type="checkbox" id="rs-scale" checked> Scale content to fit</label>
    <div class="mt-6 flex justify-end gap-2"><button class="btn-secondary" data-close>Cancel</button><button class="btn-primary" id="rs-go">Resize</button></div>`);
  $('#rs-preset', w).onchange = (e) => { if (e.target.value) { const [a, b] = e.target.value.split('x'); $('#rs-w', w).value = a; $('#rs-h', w).value = b; } };
  $('#rs-go', w).onclick = async () => {
    const nw = Math.max(16, Math.min(8192, +$('#rs-w', w).value)), nh = Math.max(16, Math.min(8192, +$('#rs-h', w).value));
    syncPage();
    if ($('#rs-scale', w).checked) {
      const s = Math.min(nw / doc.canvas.width, nh / doc.canvas.height);
      const ox = (nw - doc.canvas.width * s) / 2, oy = (nh - doc.canvas.height * s) / 2;
      const scaleEl = (el) => ({ ...el, x: el.x * s + ox, y: el.y * s + oy, scaleX: el.scaleX * s, scaleY: el.scaleY * s, ...(el.type === 'text' ? { text: { ...el.text } } : {}), ...(el.children ? { children: el.children.map(scaleEl) } : {}) });
      doc.pages.forEach((p) => { p.elements = p.elements.map(scaleEl); });
    }
    doc.canvas.width = nw; doc.canvas.height = nh;
    w.remove();
    await loadPage(pageIndex);
    zoomToFit();
    commit();
  };
}
async function openVersions() {
  const w = modal('<h3 class="text-lg font-semibold">Version history</h3><div id="vs-list" class="mt-4 max-h-80 space-y-2 overflow-auto text-sm">Loading…</div><div class="mt-6 flex justify-end"><button class="btn-secondary" data-close>Close</button></div>');
  const res = await api('GET', `/api/v1/projects/${project.uuid}/versions`);
  $('#vs-list', w).innerHTML = res.data.length ? res.data.map((v) => `<div class="flex items-center justify-between rounded-lg border border-ink-200 px-3 py-2"><div><p class="font-medium">${escapeHtml(v.label || (v.reason === 'autosave' ? 'Autosave' : v.reason === 'restore' ? 'Before restore' : 'Saved version'))}</p><p class="text-xs text-ink-500">${escapeHtml(v.created_at)} · rev ${v.revision}${v.author ? ' · ' + escapeHtml(v.author) : ''}</p></div><button class="btn-secondary btn-sm" data-restore="${v.id}">Restore</button></div>`).join('') : '<p class="text-ink-400">No versions yet. Versions are saved periodically and when you click Save.</p>';
  $('#vs-list', w).addEventListener('click', async (e) => {
    const id = e.target.dataset.restore;
    if (!id || !(await confirmDialog('Restore this version? Your current state is kept as a version too.'))) return;
    await autosave.flush();
    await api('POST', `/api/v1/projects/${project.uuid}/versions/${id}/restore`);
    autosave.dirty = false;
    autosave.clearRecovery();
    location.reload();
  });
}

// ---- Project thumbnail ------------------------------------------------------------
let thumbTimer;
function scheduleThumb() { clearTimeout(thumbTimer); thumbTimer = setTimeout(() => { updateThumb(); uploadThumb(); }, 4000); }
async function uploadThumb() {
  if (readOnly) return;
  try {
    syncPage();
    const url = await renderPageImage(0, 'png', 480 / Math.max(doc.canvas.width, doc.canvas.height));
    const bin = atob(url.split(',')[1]);
    const bytes = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
    const blob = new Blob([bytes], { type: 'image/png' });
    await api('POST', `/api/v1/projects/${project.uuid}/thumbnail`, blob, { headers: { 'Content-Type': 'image/png' } });
  } catch { /* thumbnail is best-effort */ }
}

function refreshUi() {
  renderProps();
  renderPages();
  if (activePanel === 'layers') showPanel('layers');
  $('[data-cmd="undo"]').disabled = !history.canUndo();
  $('[data-cmd="redo"]').disabled = !history.canRedo();
}

// ---- Init --------------------------------------------------------------------------
(async function init() {
  await ensureDocumentFonts();
  const rec = autosave.recovery();
  if (rec && !readOnly && JSON.stringify(rec.document) !== JSON.stringify(doc)
      && await confirmDialog(`Unsaved changes from ${new Date(rec.at).toLocaleString()} were found. Restore them?`, { confirmText: 'Restore' })) {
    Object.assign(doc, rec.document);
    await loadPage(0);
    history.reset(snapshot());
    autosave.touch();
  } else {
    autosave.clearRecovery();
    await loadPage(0);
    history.reset(snapshot());
  }
  zoomToFit();
  requestAnimationFrame(() => { zoomToFit(); canvas.renderAll(); });
  showPanel('text');
  updateThumb();
  if (readOnly) { $$('[data-cmd="save"],[data-cmd="resize"],[data-cmd="undo"],[data-cmd="redo"]').forEach((b) => b.remove()); $('#save-status').textContent = 'View only'; }
  window.addEventListener('resize', () => zoomToFit());
  window.viddeoEditor = { canvas, doc, history, autosave, loadPage, addElement };
})();

window.viddeoEditorContext = () => ({ page_key: String(doc.pages[pageIndex]?.id ?? '') });
window.viddeoEditorGoto = ({ page_key }) => { const i = doc.pages.findIndex((p) => String(p.id) === page_key); if (i >= 0 && i !== pageIndex) { syncPage(); updateThumb(); loadPage(i); } };
