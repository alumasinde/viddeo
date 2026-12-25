<?php $this->layout($user ? 'layouts.app' : 'layouts.auth', ['title' => 'Invitation']); ?>
<div class="mx-auto max-w-md card p-6 text-center">
  <h1 class="text-xl font-semibold">Join <?= e($inv['workspace_name']) ?></h1>
  <p class="mt-2 text-sm text-ink-500"><?= e($inv['inviter_name']) ?> invited <strong><?= e($inv['email']) ?></strong> to join as <?= e($inv['role']) ?>.</p>
  <?php if ($user): ?>
    <form method="post" action="/invitations/<?= e($token) ?>/accept" class="mt-5"><input type="hidden" name="_token" value="<?= e($csrfToken ?? "") ?>"><button class="btn-primary w-full">Accept invitation</button></form>
  <?php else: ?>
    <p class="mt-4 text-sm">Sign in or create an account with that email. You'll come straight back here to accept.</p>
    <div class="mt-5 flex gap-2"><a class="btn-secondary flex-1" href="/login">Sign in</a><a class="btn-primary flex-1" href="/register">Create account</a></div>
  <?php endif; ?>
</div>
