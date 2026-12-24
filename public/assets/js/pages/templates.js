import { api, toast } from '../lib/api.js';
import { elementToObject, backgroundFill } from '../editor/design/serializer.js';

/** Live template previews rendered from the template document (no stored thumbnail needed). */
async function renderPreview(canvasEl) {
  const card = canvasEl.closest('[data-template]');
  const box = canvasEl.parentElement.getBoundingClientRect();
  const { data: doc } = await api('GET', `/api/v1/templates/${card.dataset.template}/document`);
  const { width: W, height: H } = doc.canvas;
  const ratio = window.devicePixelRatio || 1;
  const cw = Math.round(box.width * ratio);
  const ch = Math.round(box.height * ratio);
  const zoom = Math.min(cw / W, ch / H);
  if (canvasEl.dataset.preview === 'video') {
    const ctx = canvasEl.getContext('2d');
    canvasEl.width = cw; canvasEl.height = ch;
    const first = Math.min(...doc.clips.map((c) => c.start_ms));
    const bg = doc.clips.find((c) => c.kind === 'color' && c.start_ms === first);
    ctx.fillStyle = bg?.color || doc.canvas.background || '#000';
    ctx.fillRect(0, 0, cw, ch);
    const txt = doc.clips.filter((c) => c.kind === 'text').sort((a, b) => a.start_ms - b.start_ms)[0];
    if (txt) {
      const t = txt.text;
      ctx.fillStyle = t.color || '#fff';
      ctx.textAlign = 'center';
      ctx.font = `${t.fontWeight || 700} ${t.fontSize * zoom}px ${t.fontFamily || 'Inter'}, sans-serif`;
      const lines = String(t.content).replace(/\{\{brand\.(\w+)\}\}/g, (_, k) => (k === 'name' ? 'Your Brand' : `your ${k}`)).split('\n');
      lines.forEach((line, i) => ctx.fillText(line, cw * (txt.transform?.x ?? 0.5), ch * (txt.transform?.y ?? 0.45) + (i - (lines.length - 1) / 2) * t.fontSize * zoom * 1.2));
    }
  } else {
    const sc = new fabric.StaticCanvas(canvasEl, { width: cw, height: ch, renderOnAddRemove: false, enableRetinaScaling: false });
    const page = doc.pages[0];
    sc.setBackgroundColor(backgroundFill(page.background, W, H) || '#fff', () => {});
    sc.setZoom(zoom);
    for (const el of page.elements) {
      if (el.hidden) continue;
      const clone = structuredClone(el);
      if (clone.text?.content) clone.text.content = clone.text.content.replace(/\{\{brand\.(\w+)\}\}/g, (_, k) => (k === 'name' ? 'Your Brand' : `your ${k}`));
      try { const o = await elementToObject(clone); if (o) sc.add(o); } catch { /* skip unsupported */ }
    }
    sc.renderAll();
    canvasEl.style.width = '100%'; canvasEl.style.height = '100%';
  }
  canvasEl.nextElementSibling?.remove();
  canvasEl.closest('.relative').querySelector('canvas').classList.add('bg-white');
}

const io = new IntersectionObserver((entries) => entries.forEach((e) => {
  if (!e.isIntersecting) return;
  io.unobserve(e.target);
  renderPreview(e.target).catch(() => {});
}), { rootMargin: '200px' });
document.querySelectorAll('canvas[data-preview]').forEach((c) => io.observe(c));

const grid = document.getElementById('template-grid');
const modal = document.getElementById('use-template-modal');
const form = document.getElementById('use-template-form');
let current = null;

grid?.addEventListener('click', async (e) => {
  const btn = e.target.closest('[data-action]');
  if (!btn) return;
  const card = btn.closest('[data-template]');
  const uuid = card.dataset.template;
  if (btn.dataset.action === 'favourite-template') {
    try {
      const { data } = await api('POST', `/api/v1/templates/${uuid}/favourite`);
      btn.textContent = data.favourite ? '★' : '☆';
      btn.classList.toggle('text-amber-500', data.favourite);
      btn.classList.toggle('text-ink-400', !data.favourite);
    } catch (err) { toast(err.message, 'error'); }
  } else if (btn.dataset.action === 'use-template') {
    if (card.dataset.locked === '1') { location.href = '/billing'; return; }
    current = uuid;
    form.title.value = card.dataset.title;
    modal.querySelector('[data-template-title]').textContent = card.dataset.title;
    modal.hidden = false;
    form.title.focus();
  }
});

modal?.addEventListener('click', (e) => { if (e.target === modal || e.target.closest('[data-close]')) modal.hidden = true; });

form?.addEventListener('submit', async (e) => {
  e.preventDefault();
  const submit = form.querySelector('button:not([type])');
  submit.disabled = true;
  try {
    const { data } = await api('POST', `/api/v1/templates/${current}/use`, { title: form.title.value, brand_kit: form.brand_kit.value || null });
    location.href = data.edit_url;
  } catch (err) {
    toast(err.message, 'error');
    submit.disabled = false;
  }
});
