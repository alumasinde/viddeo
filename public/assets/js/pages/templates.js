import { api, toast } from '../lib/api.js';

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
