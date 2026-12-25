<?php $this->layout('layouts.base', ['title' => $project['title'], 'bodyClass' => 'overflow-hidden bg-ink-100']); ?>
<?php $this->start('head'); ?>
<script id="editor-boot" type="application/json"><?= json_encode([
    'project' => ['uuid' => $project['uuid'], 'title' => $project['title'], 'type' => $project['type'], 'revision' => (int) $project['revision'], 'access' => $project['access']],
    'document' => $document,
    'presets' => config('editor.presets'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?></script>
<?php $this->stop(); ?>
<div id="design-editor" class="flex h-screen flex-col">
  <header class="flex h-14 shrink-0 items-center gap-2 border-b border-ink-200 bg-white px-3">
    <a href="/dashboard" class="btn-ghost btn-sm" title="Back to dashboard">←</a>
    <input id="project-title" class="w-56 rounded-md border border-transparent px-2 py-1 text-sm font-medium hover:border-ink-200 focus:border-brand-500 focus:outline-none" value="<?= e($project['title']) ?>" maxlength="200">
    <span id="save-status" class="text-xs text-ink-400">Saved</span>
    <div class="mx-2 h-6 w-px bg-ink-200"></div>
    <button class="btn-ghost btn-sm" data-cmd="undo" title="Undo (Ctrl+Z)">↶</button>
    <button class="btn-ghost btn-sm" data-cmd="redo" title="Redo (Ctrl+Shift+Z)">↷</button>
    <div class="mx-2 h-6 w-px bg-ink-200"></div>
    <button class="btn-ghost btn-sm" data-cmd="zoom-out">−</button>
    <button class="btn-ghost btn-sm w-14" data-cmd="zoom-fit" id="zoom-label">100%</button>
    <button class="btn-ghost btn-sm" data-cmd="zoom-in">+</button>
    <label class="ml-2 flex items-center gap-1 text-xs text-ink-500"><input type="checkbox" id="snap-toggle" checked> Snap</label>
    <div class="ml-auto flex items-center gap-2">
      <button class="btn-secondary btn-sm" data-cmd="resize">Resize</button>
      <button class="btn-secondary btn-sm" data-collab="comments">Comments</button>
      <button class="btn-secondary btn-sm" data-collab="share">Share</button>
      <button class="btn-secondary btn-sm" data-cmd="versions">History</button>
      <button class="btn-secondary btn-sm" data-cmd="save">Save</button>
      <button class="btn-primary btn-sm" data-cmd="export">Export</button>
    </div>
  </header>
  <div class="flex min-h-0 flex-1">
    <nav class="flex w-16 shrink-0 flex-col items-center gap-1 border-r border-ink-200 bg-white py-3 text-[11px] text-ink-600">
      <?php foreach (array_filter(['text' => 'Text', 'shapes' => 'Shapes', 'uploads' => 'Uploads', 'background' => 'Bg', 'brand' => 'Brand', 'ai' => 'AI', 'layers' => 'Layers', 'pages' => 'Pages'], fn ($k) => $k !== 'ai' || ($aiAvailable ?? true), ARRAY_FILTER_USE_KEY) as $k => $l): ?>
        <button class="flex w-14 flex-col items-center rounded-lg py-2 hover:bg-ink-100" data-panel="<?= $k ?>"><span class="text-base">●</span><?= $l ?></button>
      <?php endforeach; ?>
    </nav>
    <aside id="left-panel" class="w-72 shrink-0 overflow-y-auto border-r border-ink-200 bg-white p-4"></aside>
    <main id="stage" class="relative min-w-0 flex-1 overflow-auto">
      <div id="canvas-wrap" class="m-auto p-10"><canvas id="canvas"></canvas></div>
    </main>
    <aside id="props-panel" class="w-72 shrink-0 overflow-y-auto border-l border-ink-200 bg-white p-4 text-sm"></aside>
  </div>
  <footer id="page-strip" class="flex h-24 shrink-0 items-center gap-2 overflow-x-auto border-t border-ink-200 bg-white px-3"></footer>
</div>
<?php $this->start('scripts'); ?>
<script src="<?= asset('vendor/fabric.min.js') ?>"></script>
<script type="module" src="<?= asset('js/editor/design/main.js') ?>"></script>
<script type="module" src="<?= asset('js/editor/collab.js') ?>"></script>
<?php $this->stop(); ?>
