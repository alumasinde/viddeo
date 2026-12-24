<?php $this->layout('layouts.base', ['title' => (string) $status]); ?>
<div class="flex min-h-full items-center justify-center p-6">
  <div class="card max-w-lg p-8 text-center">
    <p class="text-5xl font-semibold text-brand-600"><?= (int) $status ?></p>
    <p class="mt-3 text-ink-700"><?= e($message) ?></p>
    <a href="/dashboard" class="btn-primary mt-6">Back to dashboard</a>
    <?php if (!empty($trace)): ?><pre class="mt-6 max-h-80 overflow-auto rounded bg-ink-950 p-3 text-left text-xs text-ink-100"><?= e($trace) ?></pre><?php endif; ?>
  </div>
</div>
