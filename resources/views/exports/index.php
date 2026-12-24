<?php $this->layout('layouts.app', ['title' => 'Exports']); ?>
<div><h1 class="text-2xl font-semibold">Exports</h1><p class="text-sm text-ink-500">Rendered videos and files. Renders run in the background, so you can keep editing while they finish.</p></div>
<div class="mt-6">
  <?php if ($exports === []): ?>
    <div class="empty">No exports yet. Open a video project and click Export to render it.</div>
  <?php else: ?>
    <div class="card divide-y divide-ink-100" id="export-list">
      <?php foreach ($exports as $x): ?>
        <div class="flex flex-wrap items-center gap-4 p-4" data-export="<?= e($x['uuid']) ?>" data-status="<?= e($x['status']) ?>">
          <div class="min-w-0 flex-1">
            <p class="truncate font-medium"><?= e($x['file_name'] ?? $x['project_title']) ?></p>
            <p class="text-xs text-ink-500"><?= e(strtoupper($x['format'])) ?> · <?= (int) ($x['settings']['resolution'] ?? 0) ?>p · <?= (int) ($x['settings']['fps'] ?? 30) ?> fps<?= $x['watermarked'] ? ' · watermarked' : '' ?><?= $x['size'] ? ' · ' . e(format_bytes($x['size'])) : '' ?> · <?= e($x['created_at']) ?> UTC</p>
            <?php if (in_array($x['status'], ['queued', 'processing'], true)): ?>
              <div class="mt-2 h-1.5 w-full max-w-md overflow-hidden rounded-full bg-ink-100"><div class="h-full bg-brand-600 transition-all" data-progress style="width: <?= (int) $x['progress'] ?>%"></div></div>
            <?php endif; ?>
            <?php if ($x['status'] === 'failed' && $x['error']): ?><p class="mt-1 text-xs text-red-600"><?= e($x['error']) ?></p><?php endif; ?>
          </div>
          <span class="chip <?= match ($x['status']) { 'completed' => 'bg-emerald-100 text-emerald-700', 'failed' => 'bg-red-100 text-red-700', 'cancelled', 'expired' => 'bg-ink-100 text-ink-600', default => 'bg-amber-100 text-amber-700' } ?>" data-status-label><?= e($x['status'] === 'processing' ? $x['progress'] . '%' : $x['status']) ?></span>
          <div class="flex gap-2">
            <?php if ($x['status'] === 'completed'): ?><a class="btn-primary btn-sm" href="<?= e($x['download_url']) ?>">Download</a><?php endif; ?>
            <?php if (in_array($x['status'], ['queued', 'processing'], true)): ?><button class="btn-secondary btn-sm" data-action="cancel-export">Cancel</button><?php endif; ?>
            <?php if ($x['status'] === 'failed'): ?><button class="btn-secondary btn-sm" data-action="retry-export">Retry</button><?php endif; ?>
            <a class="btn-ghost btn-sm" href="/projects/<?= e($x['project_uuid']) ?>/edit">Open project</a>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
