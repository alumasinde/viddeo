import { api, toast, confirmDialog } from '../lib/api.js';

const modal = document.getElementById('pay-modal');
const form = document.getElementById('pay-form');
let cycle = 'monthly';
let chosen = null;
let polling = null;

document.querySelectorAll('[data-cycle]').forEach((btn) => btn.addEventListener('click', () => {
  cycle = btn.dataset.cycle;
  document.querySelectorAll('[data-cycle]').forEach((b) => {
    const on = b === btn;
    b.classList.toggle('bg-white', on); b.classList.toggle('shadow-sm', on); b.classList.toggle('font-medium', on); b.classList.toggle('text-ink-600', !on);
  });
  document.querySelectorAll('[data-price]').forEach((el) => {
    el.textContent = el.dataset[cycle];
    const per = el.nextElementSibling;
    if (el.dataset.monthly !== 'Free') per.textContent = cycle === 'yearly' ? 'per year' : 'per month';
  });
}));

const step = (name) => form.querySelectorAll('[data-step]').forEach((s) => { s.hidden = s.dataset.step !== name; });
const syncPhone = () => {
  const r = form.querySelector('input[name=provider]:checked');
  form.querySelector('[data-phone-field]').hidden = !r || r.dataset.phone !== '1';
};
form.querySelectorAll('input[name=provider]').forEach((r) => r.addEventListener('change', syncPhone));

function close() {
  modal.hidden = true;
  clearInterval(polling);
  polling = null;
}
modal.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', close));

document.querySelectorAll('[data-action=choose]').forEach((btn) => btn.addEventListener('click', () => {
  chosen = btn.dataset.plan;
  const price = btn.closest('.card').querySelector('[data-price]').textContent;
  form.querySelector('[data-heading]').textContent = `${btn.dataset.name} plan`;
  form.querySelector('[data-summary]').textContent = `${price} ${cycle === 'yearly' ? 'per year' : 'per month'}`;
  step('form');
  syncPhone();
  modal.hidden = false;
}));

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  const provider = form.querySelector('input[name=provider]:checked')?.value;
  const submit = form.querySelector('[data-step=form] button.btn-primary');
  submit.disabled = true;
  try {
    const res = await api('POST', '/api/v1/billing/checkout', { plan: chosen, billing_cycle: cycle, provider, phone: form.phone.value || null });
    step('wait');
    form.querySelector('[data-message]').textContent = res.message;
    form.querySelector('[data-spinner]').hidden = provider === 'manual';
    if (provider !== 'manual') watch(res.data.uuid);
  } catch (err) {
    toast(err.message, 'error');
  } finally {
    submit.disabled = false;
  }
});

function watch(uuid) {
  const started = Date.now();
  polling = setInterval(async () => {
    if (Date.now() - started > 180000) { close(); toast('Still waiting for payment confirmation. Check back shortly.'); return; }
    try {
      const { data } = await api('GET', `/api/v1/billing/payments/${uuid}`);
      if (data.status === 'completed') {
        clearInterval(polling);
        form.querySelector('[data-spinner]').hidden = true;
        form.querySelector('[data-message]').textContent = `Payment received (${data.reference}). Your plan is active.`;
        setTimeout(() => location.reload(), 1500);
      } else if (data.status !== 'pending') {
        clearInterval(polling);
        form.querySelector('[data-spinner]').hidden = true;
        form.querySelector('[data-message]').textContent = data.failure_reason || 'The payment was not completed.';
      }
    } catch { /* keep polling */ }
  }, 3000);
}

document.querySelector('[data-action=cancel]')?.addEventListener('click', async () => {
  if (!(await confirmDialog('Cancel your plan? You keep it until the end of the current period.', { confirmText: 'Cancel plan', danger: true }))) return;
  await api('POST', '/api/v1/billing/cancel'); location.reload();
});
document.querySelector('[data-action=resume]')?.addEventListener('click', async () => {
  await api('POST', '/api/v1/billing/resume'); location.reload();
});
