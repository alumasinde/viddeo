import { api, toast, confirmDialog } from '../lib/api.js';
import { uploadFile } from '../lib/uploader.js';

const list = document.getElementById('kit-list');
const modal = document.getElementById('kit-modal');
const form = document.getElementById('kit-form');
let editing = null;

function colorRow(container, colors) {
  container.innerHTML = '';
  const add = (value) => {
    const wrap = document.createElement('span');
    wrap.className = 'flex items-center gap-1 rounded-lg bg-ink-50 p-1 ring-1 ring-ink-200';
    wrap.innerHTML = `<input type="color" class="h-7 w-9 cursor-pointer rounded border-0 bg-transparent" value="${value}"><button type="button" class="px-1 text-xs text-ink-500" title="Remove">✕</button>`;
    wrap.querySelector('button').onclick = () => wrap.remove();
    container.insertBefore(wrap, container.lastElementChild);
  };
  const plus = document.createElement('button');
  plus.type = 'button';
  plus.className = 'btn-secondary btn-sm';
  plus.textContent = '+ Add colour';
  plus.onclick = () => add('#6d28d9');
  container.appendChild(plus);
  colors.forEach(add);
}

function open(kit = null) {
  editing = kit;
  form.reset();
  modal.querySelector('[data-heading]').textContent = kit ? `Edit ${kit.name}` : 'New brand kit';
  const k = kit || { colors: { primary: ['#6d28d9'], secondary: [] }, fonts: {}, contact: {}, social_accounts: {} };
  for (const f of ['name', 'business_name', 'tagline', 'website', 'guidelines']) form[f].value = k[f] ?? '';
  form.font_heading.value = k.fonts?.heading?.family ?? '';
  form.font_body.value = k.fonts?.body?.family ?? '';
  for (const f of ['email', 'phone', 'address']) form[f].value = k.contact?.[f] ?? '';
  for (const s of ['instagram', 'facebook', 'tiktok', 'x']) form[`social_${s}`].value = k.social_accounts?.[s] ?? '';
  form.is_default.checked = !!k.is_default;
  colorRow(form.querySelector('[data-colors="primary"]'), k.colors.primary);
  colorRow(form.querySelector('[data-colors="secondary"]'), k.colors.secondary);
  modal.hidden = false;
  form.name.focus();
}

const colors = (role) => [...form.querySelectorAll(`[data-colors="${role}"] input[type=color]`)].map((i) => i.value);

form?.addEventListener('submit', async (e) => {
  e.preventDefault();
  const payload = {
    name: form.name.value, business_name: form.business_name.value, tagline: form.tagline.value,
    website: form.website.value, guidelines: form.guidelines.value,
    colors: { primary: colors('primary'), secondary: colors('secondary') },
    fonts: { heading: form.font_heading.value ? { family: form.font_heading.value, weight: 700 } : null, body: form.font_body.value ? { family: form.font_body.value, weight: 400 } : null },
    contact: { email: form.email.value, phone: form.phone.value, address: form.address.value },
    social_accounts: Object.fromEntries(['instagram', 'facebook', 'tiktok', 'x'].map((s) => [s, form[`social_${s}`].value]).filter(([, v]) => v)),
    is_default: form.is_default.checked,
  };
  try {
    await api(editing ? 'PATCH' : 'POST', editing ? `/api/v1/brand-kits/${editing.uuid}` : '/api/v1/brand-kits', payload);
    location.reload();
  } catch (err) { toast(err.message, 'error'); }
});

modal?.addEventListener('click', (e) => { if (e.target === modal || e.target.closest('[data-close]')) modal.hidden = true; });
document.querySelector('[data-action="new-kit"]')?.addEventListener('click', () => open());

list?.addEventListener('click', async (e) => {
  const btn = e.target.closest('[data-action]');
  if (!btn || btn.tagName === 'INPUT') return;
  const card = btn.closest('[data-kit]');
  const kit = JSON.parse(card.dataset.json);
  try {
    if (btn.dataset.action === 'edit-kit') open(kit);
    else if (btn.dataset.action === 'delete-kit') {
      if (!(await confirmDialog(`Delete the brand kit "${kit.name}"? Projects that used it keep their current look.`, { confirmText: 'Delete', danger: true }))) return;
      await api('DELETE', `/api/v1/brand-kits/${kit.uuid}`);
      location.reload();
    } else if (btn.dataset.action === 'remove-asset') {
      await api('DELETE', `/api/v1/brand-kits/${kit.uuid}/assets/${btn.dataset.media}`);
      location.reload();
    }
  } catch (err) { toast(err.message, 'error'); }
});

list?.addEventListener('change', async (e) => {
  const input = e.target.closest('[data-action="upload-logo"]');
  if (!input?.files?.length) return;
  const card = input.closest('[data-kit]');
  const kit = JSON.parse(card.dataset.json);
  try {
    toast('Uploading logo…');
    const media = await uploadFile(input.files[0]);
    await api('POST', `/api/v1/brand-kits/${kit.uuid}/assets`, { media: media.uuid, role: kit.assets.some((a) => a.role === 'logo') ? 'logo_alt' : 'logo' });
    location.reload();
  } catch (err) { toast(err.message, 'error'); }
});
