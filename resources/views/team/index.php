<?php $this->layout('layouts.app', ['title' => 'Team']); $isAdmin = in_array($wsRole, ['owner', 'admin'], true); ?>
<div class="flex flex-wrap items-end justify-between gap-4">
  <div><h1 class="text-2xl font-semibold">Team</h1><p class="text-sm text-ink-500">People who can work in <?= e($workspace['name']) ?>. Owners and admins manage members and billing; editors create and edit; viewers can only view and comment.</p></div>
  <button class="btn-secondary" data-action="new-workspace"><?= $this->partial('partials.icon', ['name' => 'plus']) ?>New team workspace</button>
</div>
<div class="mt-6 grid gap-5 lg:grid-cols-3">
  <div class="card overflow-hidden lg:col-span-2">
    <div class="px-5 py-4"><h2 class="font-semibold">Members (<?= count($members) ?>)</h2></div>
    <ul class="divide-y divide-ink-100 border-t border-ink-100">
      <?php foreach ($members as $m): $self = $m['uuid'] === $me['uuid']; ?>
        <li class="flex items-center gap-3 px-5 py-3" data-member="<?= e($m['uuid']) ?>">
          <span class="grid h-9 w-9 place-items-center rounded-full bg-brand-100 text-sm font-semibold text-brand-700"><?= e(mb_strtoupper(mb_substr($m['name'], 0, 1))) ?></span>
          <div class="min-w-0 flex-1"><p class="truncate text-sm font-medium"><?= e($m['name']) ?><?= $self ? ' <span class="text-ink-400">(you)</span>' : '' ?></p><p class="truncate text-xs text-ink-500"><?= e($m['email']) ?></p></div>
          <?php if ($isAdmin && $m['role'] !== 'owner' && !$self): ?>
            <select class="input w-28 py-1 text-sm" data-action="role"><?php foreach (['admin', 'editor', 'viewer'] as $r): ?><option <?= $r === $m['role'] ? 'selected' : '' ?>><?= $r ?></option><?php endforeach; ?></select>
            <button class="btn-ghost btn-sm text-red-600" data-action="remove">Remove</button>
          <?php else: ?>
            <span class="chip"><?= e($m['role']) ?></span>
            <?php if ($self && $m['role'] !== 'owner'): ?><button class="btn-ghost btn-sm text-red-600" data-action="remove" data-leave>Leave</button><?php endif; ?>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
  <div class="space-y-5">
    <?php if ($isAdmin): ?>
    <form class="card p-5" id="invite-form">
      <h2 class="font-semibold">Invite someone</h2>
      <label class="label mt-3 block">Email<input class="input mt-1 w-full" name="email" type="email" required></label>
      <label class="label mt-3 block">Role<select class="input mt-1 w-full" name="role"><option>editor</option><option>viewer</option><option>admin</option></select></label>
      <button class="btn-primary mt-4 w-full">Create invitation</button>
      <div class="mt-3 hidden rounded-lg bg-ink-50 p-3 text-xs" data-link><p class="text-ink-500">Send this link (valid 7 days). People who already have an account also get a notification.</p><div class="mt-2 flex gap-2"><input class="input flex-1 py-1 text-xs" readonly><button type="button" class="btn-secondary btn-sm" data-copy>Copy</button></div></div>
    </form>
    <?php endif; ?>
    <div class="card p-5">
      <h2 class="font-semibold">Pending invitations</h2>
      <ul class="mt-2 space-y-2" data-pending>
        <?php if ($invitations === []): ?><li class="text-sm text-ink-400" data-empty>None.</li><?php endif; ?>
        <?php foreach ($invitations as $i): ?>
          <li class="flex items-center gap-2 text-sm"><span class="min-w-0 flex-1 truncate"><?= e($i['email']) ?></span><span class="chip"><?= e($i['role']) ?></span><?php if ($isAdmin): ?><button class="btn-ghost btn-sm text-red-600" data-revoke="<?= (int) $i['id'] ?>">Revoke</button><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
</div>
<?php $this->start('scripts'); ?><script type="module" src="<?= asset('js/pages/team.js') ?>"></script><?php $this->stop(); ?>
