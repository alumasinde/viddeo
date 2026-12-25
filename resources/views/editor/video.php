<?php $this->layout('layouts.base', ['title' => $project['title'], 'bodyClass' => 'overflow-hidden bg-ink-950 text-ink-100']); ?>
<?php $this->start('head'); ?>
<script id="editor-boot" type="application/json"><?= json_encode([
    'project' => ['uuid' => $project['uuid'], 'title' => $project['title'], 'type' => $project['type'], 'revision' => (int) $project['revision'], 'access' => $project['access']],
    'document' => $document,
    'chunkSize' => (int) config('storage.uploads.chunk_size'),
    'transitions' => \App\Services\Editor\DocumentService::TRANSITIONS,
    'ai' => (bool) ($aiAvailable ?? true),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?></script>
<?php $this->stop(); ?>
<div id="video-editor" class="ve flex h-screen select-none flex-col">
  <header class="flex h-12 shrink-0 items-center gap-2 border-b border-white/10 bg-ink-900 px-3">
    <a href="/dashboard" class="ve-btn" title="Back to dashboard">←</a>
    <input id="project-title" class="w-56 rounded-md border border-transparent bg-transparent px-2 py-1 text-sm font-medium hover:border-white/20 focus:border-brand-500 focus:outline-none" value="<?= e($project['title']) ?>" maxlength="200">
    <span id="save-status" class="text-xs text-ink-400">Saved</span>
    <div class="mx-2 h-6 w-px bg-white/10"></div>
    <button class="ve-btn" data-cmd="undo" title="Undo (Ctrl+Z)">↶</button>
    <button class="ve-btn" data-cmd="redo" title="Redo (Ctrl+Shift+Z)">↷</button>
    <div class="mx-2 h-6 w-px bg-white/10"></div>
    <label class="text-xs text-ink-400">Aspect</label>
    <select id="aspect" class="ve-input w-28">
      <option value="1920x1080">16:9</option><option value="1080x1920">9:16</option><option value="1080x1080">1:1</option><option value="1080x1350">4:5</option><option value="custom">Custom…</option>
    </select>
    <div class="ml-auto flex items-center gap-2">
      <button class="ve-btn" data-collab="comments">Comments</button>
      <button class="ve-btn" data-collab="share">Share</button>
      <button class="ve-btn" data-cmd="history">History</button>
      <button class="ve-btn" data-cmd="save">Save</button>
      <button class="rounded-md bg-brand-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-brand-500" data-cmd="export">Export</button>
    </div>
  </header>
  <div class="flex min-h-0 flex-1">
    <nav class="flex w-16 shrink-0 flex-col items-center gap-1 border-r border-white/10 bg-ink-900 py-2 text-[11px]">
      <?php foreach (['media' => 'Media', 'audio' => 'Audio', 'text' => 'Text', 'effects' => 'Effects', 'transitions' => 'Transitions', 'captions' => 'Captions'] as $k => $l): ?>
        <button class="ve-tab" data-tab="<?= $k ?>"><span class="ve-dot"></span><?= $l ?></button>
      <?php endforeach; ?>
    </nav>
    <aside id="left-panel" class="w-72 shrink-0 overflow-y-auto border-r border-white/10 bg-ink-900 p-3"></aside>
    <main class="flex min-w-0 flex-1 flex-col bg-ink-950">
      <div id="preview-wrap" class="relative flex min-h-0 flex-1 items-center justify-center p-4">
        <canvas id="preview" class="max-h-full max-w-full bg-black shadow-2xl"></canvas>
      </div>
      <div class="flex h-11 shrink-0 items-center justify-center gap-2 border-t border-white/10 bg-ink-900 text-sm">
        <button class="ve-btn" data-cmd="start" title="Go to start (Home)">⏮</button>
        <button class="ve-btn" data-cmd="prev-frame" title="Previous frame (←)">◀︎|</button>
        <button class="ve-btn w-12 text-base" data-cmd="play" id="play-btn" title="Play/Pause (Space)">▶</button>
        <button class="ve-btn" data-cmd="next-frame" title="Next frame (→)">|▶︎</button>
        <button class="ve-btn" data-cmd="end" title="Go to end (End)">⏭</button>
        <span id="timecode" class="ml-3 w-40 font-mono text-xs text-ink-300">00:00.00 / 00:00.00</span>
      </div>
    </main>
    <aside id="props" class="w-72 shrink-0 overflow-y-auto border-l border-white/10 bg-ink-900 p-3 text-sm"></aside>
  </div>
  <section class="flex h-72 shrink-0 flex-col border-t border-white/10 bg-ink-900">
    <div class="flex h-9 shrink-0 items-center gap-1 border-b border-white/10 px-2 text-xs">
      <button class="ve-btn" data-cmd="split" title="Split at playhead (S)">Split</button>
      <button class="ve-btn" data-cmd="trim-start" title="Trim start to playhead (Q)">Trim ⇤</button>
      <button class="ve-btn" data-cmd="trim-end" title="Trim end to playhead (W)">Trim ⇥</button>
      <button class="ve-btn" data-cmd="duplicate" title="Duplicate (Ctrl+D)">Duplicate</button>
      <button class="ve-btn" data-cmd="merge" title="Merge selected adjacent clips">Merge</button>
      <button class="ve-btn" data-cmd="delete" title="Delete (Del)">Delete</button>
      <button class="ve-btn" data-cmd="ripple-delete" title="Ripple delete (Shift+Del)">Ripple delete</button>
      <div class="mx-1 h-5 w-px bg-white/10"></div>
      <button class="ve-btn" data-cmd="add-track" data-kind="video">+ Video track</button>
      <button class="ve-btn" data-cmd="add-track" data-kind="audio">+ Audio track</button>
      <button class="ve-btn" data-cmd="add-track" data-kind="text">+ Text track</button>
      <button class="ve-btn" data-cmd="record" id="record-btn" title="Record voiceover at playhead">● Voiceover</button>
      <label class="ml-auto flex items-center gap-1 text-ink-400"><input type="checkbox" id="snap" checked> Snap</label>
      <label class="ml-3 flex items-center gap-1 text-ink-400">Zoom <input type="range" id="tl-zoom" min="10" max="400" value="80" class="w-28"></label>
    </div>
    <div id="timeline" class="relative flex min-h-0 flex-1 overflow-hidden">
      <div id="track-heads" class="w-48 shrink-0 overflow-hidden border-r border-white/10"></div>
      <div id="tl-scroll" class="relative min-w-0 flex-1 overflow-auto">
        <div id="tl-inner" class="relative">
          <div id="ruler" class="sticky top-0 z-20 h-6 border-b border-white/10 bg-ink-900"></div>
          <div id="lanes"></div>
          <div id="playhead" class="pointer-events-none absolute top-0 z-30 h-full w-px bg-red-500"><div class="absolute -left-1.5 top-0 h-3 w-3 rotate-45 bg-red-500"></div></div>
        </div>
      </div>
    </div>
  </section>
</div>
<div id="ve-modal-root"></div>
<script type="module" src="<?= asset('js/editor/collab.js') ?>"></script>
<script type="module" src="/assets/js/editor/video/main.js?v=<?= e((string) @filemtime(base_path('public/assets/js/editor/video/main.js'))) ?>"></script>
