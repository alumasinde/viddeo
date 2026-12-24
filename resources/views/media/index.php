<?php $this->layout('layouts.app', ['title' => 'Uploads']); ?>
<div class="flex flex-wrap items-center justify-between gap-4">
  <div><h1 class="text-2xl font-semibold">Uploads</h1><p class="text-sm text-ink-500">Images, videos, audio and fonts for this workspace.</p></div>
  <div class="flex gap-2">
    <button class="btn-secondary" data-action="new-folder">New folder</button>
    <label class="btn-primary cursor-pointer"><?= $this->partial('partials.icon', ['name' => 'upload']) ?>Upload files<input type="file" multiple class="hidden" id="media-input" accept="image/*,video/*,audio/*,.ttf,.otf,.woff,.woff2"></label>
  </div>
</div>
<div id="dropzone" class="mt-6 rounded-xl border-2 border-dashed border-ink-200 bg-white p-6 text-center text-sm text-ink-500 transition" data-chunk-size="<?= (int) $chunkSize ?>" data-folder="<?= e($filters['folder']) ?>">
  Drag and drop files here. Large files upload in resumable chunks.
  <div id="upload-queue" class="mt-4 space-y-2 text-left"></div>
</div>
<div class="mt-6 flex flex-wrap items-center gap-2">
  <?php foreach (['' => 'All', 'image' => 'Images', 'video' => 'Videos', 'audio' => 'Audio', 'font' => 'Fonts'] as $k => $label): ?>
    <a href="/media?<?= e(http_build_query(array_filter(['kind' => $k, 'folder' => $filters['folder']]))) ?>" class="btn btn-sm <?= $filters['kind'] === $k ? 'bg-ink-900 text-white' : 'border border-ink-200 bg-white text-ink-700' ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
  <?php foreach ($folders as $f): ?><a href="/media?folder=<?= e($f['uuid']) ?>" class="btn btn-sm <?= $filters['folder'] === $f['uuid'] ? 'bg-brand-600 text-white' : 'border border-ink-200 bg-white text-ink-700' ?>"><?= $this->partial('partials.icon', ['name' => 'folder', 'size' => 14]) ?><?= e($f['name']) ?></a><?php endforeach; ?>
  <form class="ml-auto"><input type="hidden" name="kind" value="<?= e($filters['kind']) ?>"><input class="input w-56" name="q" value="<?= e($filters['q']) ?>" placeholder="Search files"></form>
</div>
<div class="mt-6">
  <?php if ($result['items'] === []): ?>
    <div class="empty">No files yet. Upload media to use it in your designs and videos.</div>
  <?php else: ?>
    <div class="grid grid-cols-2 gap-4 sm:grid-cols-4 lg:grid-cols-6" id="media-grid">
      <?php foreach ($result['items'] as $a): ?>
        <div class="group" data-media="<?= e($a['uuid']) ?>">
          <div class="thumb aspect-square border border-ink-200/70">
            <?php if ($a['thumbnail_url']): ?><img src="<?= e($a['thumbnail_url']) ?>" alt="" class="h-full w-full object-cover" loading="lazy">
            <?php else: ?><span class="text-ink-400"><?= $this->partial('partials.icon', ['name' => $a['kind'] === 'audio' ? 'music' : ($a['kind'] === 'video' ? 'video' : 'image'), 'size' => 32]) ?></span><?php endif; ?>
            <?php if ($a['status'] !== 'ready'): ?><span class="chip absolute left-2 top-2 <?= $a['status'] === 'failed' ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-700' ?>"><?= e($a['status']) ?></span><?php endif; ?>
            <?php if ($a['duration_ms']): ?><span class="chip absolute bottom-2 right-2 bg-ink-900/80 text-white"><?= e(gmdate($a['duration_ms'] >= 3600000 ? 'H:i:s' : 'i:s', intdiv($a['duration_ms'], 1000))) ?></span><?php endif; ?>
          </div>
          <div class="mt-1.5 flex items-start gap-1">
            <div class="min-w-0 flex-1"><p class="truncate text-xs font-medium" title="<?= e($a['name']) ?>"><?= e($a['name']) ?></p><p class="text-[11px] text-ink-500"><?= e(format_bytes($a['size'])) ?><?= $a['width'] ? ' · ' . (int) $a['width'] . '×' . (int) $a['height'] : '' ?></p></div>
            <div class="relative" data-dropdown><button class="btn-ghost btn-sm" data-dropdown-toggle aria-label="More"><?= $this->partial('partials.icon', ['name' => 'dots', 'size' => 14]) ?></button>
              <div class="menu right-0" hidden data-dropdown-menu>
                <a class="menu-item" href="<?= e($a['url']) ?>?download=1">Download</a>
                <button class="menu-item" data-action="rename-media">Rename</button>
                <button class="menu-item text-red-600" data-action="delete-media">Delete</button>
              </div>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <?= $this->partial('partials.pagination', ['total' => $result['total'], 'page' => $page, 'perPage' => $perPage, 'request' => $request]) ?>
  <?php endif; ?>
</div>
