import { api, toast, confirmDialog, promptDialog } from '../lib/api.js';

const form = document.getElementById('invite-form');
form?.addEventListener('submit', async (e) => {
  e.preventDefault();
  try {
    const { data } = await api('POST', '/api/v1/team/invitations', { email: form.email.value, role: form.role.value });
    const box = form.querySelector('[data-link]');
    box.classList.remove('hidden');
    box.querySelector('input').value = data.url;
    toast(`Invitation created for ${data.email}.`);
    const list = document.querySelector('[data-pending]');
    list.querySelector('[data-empty]')?.remove();
    const li = document.createElement('li');
    li.className = 'flex items-center gap-2 text-sm';
    li.innerHTML = '<span class="min-w-0 flex-1 truncate"></span><span class="chip"></span>';
    li.children[0].textContent = data.email;
    li.children[1].textContent = data.role;
    list.prepend(li);
    form.email.value = '';
  } catch (err) { toast(err.message, 'error'); }
});
form?.querySelector('[data-copy]').addEventListener('click', () => {
  navigator.clipboard?.writeText(form.querySelector('[data-link] input').value);
  toast('Link copied.');
});
document.querySelectorAll('[data-member]').forEach((row) => {
  const uuid = row.dataset.member;
  row.querySelector('[data-action=role]')?.addEventListener('change', async (e) => {
    try { await api('PATCH', `/api/v1/team/members/${uuid}`, { role: e.target.value }); toast('Role updated.'); } catch (err) { toast(err.message, 'error'); }
  });
  row.querySelector('[data-action=remove]')?.addEventListener('click', async (e) => {
    const leave = e.target.hasAttribute('data-leave');
    if (!(await confirmDialog(leave ? 'Leave this workspace?' : 'Remove this member from the workspace?', { confirmText: leave ? 'Leave' : 'Remove', danger: true }))) return;
    try { await api('DELETE', `/api/v1/team/members/${uuid}`); location.href = leave ? '/dashboard' : '/team'; } catch (err) { toast(err.message, 'error'); }
  });
});
document.querySelectorAll('[data-revoke]').forEach((b) => b.addEventListener('click', async () => {
  await api('DELETE', `/api/v1/team/invitations/${b.dataset.revoke}`); location.reload();
}));
document.querySelector('[data-action=new-workspace]')?.addEventListener('click', async () => {
  const name = await promptDialog('Name for the new team workspace', '');
  if (!name) return;
  try { await api('POST', '/api/v1/workspaces', { name }); location.href = '/team'; } catch (err) { toast(err.message, 'error'); }
});
