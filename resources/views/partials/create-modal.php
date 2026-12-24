<?php
$groups = [];
foreach ($presets as $key => [$label, $group, $w, $h, $type]) {
    $groups[$group][] = compact('key', 'label', 'w', 'h', 'type');
}
$types = [['design', 'Design', 'image', 'Social posts, posters, flyers'], ['video', 'Video', 'video', 'Multi-track video editing'], ['presentation', 'Presentation', 'presentation', 'Slides and pitch decks'], ['advertisement', 'Advertisement', 'megaphone', 'Marketing ads']];
?>
<div id="create-modal" class="modal-backdrop" hidden>
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="create-title">
    <div class="flex items-center justify-between border-b border-ink-100 px-6 py-4">
      <h2 id="create-title" class="text-lg font-semibold">Create something new</h2>
      <button class="btn-ghost" data-action="close-modal" aria-label="Close"><?= $this->partial('partials.icon', ['name' => 'x']) ?></button>
    </div>
    <div class="max-h-[70vh] overflow-auto p-6">
      <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
        <?php foreach ($types as [$t, $label, $icon, $desc]): ?>
          <button class="card flex flex-col items-start gap-1 p-4 text-left hover:border-brand-400" data-create-type="<?= e($t) ?>">
            <span class="grid h-9 w-9 place-items-center rounded-lg bg-brand-50 text-brand-600"><?= $this->partial('partials.icon', ['name' => $icon]) ?></span>
            <span class="mt-2 text-sm font-semibold"><?= e($label) ?></span><span class="text-xs text-ink-500"><?= e($desc) ?></span>
          </button>
        <?php endforeach; ?>
      </div>
      <div class="mt-6">
        <label class="label" for="create-name">Name</label>
        <input id="create-name" class="input" placeholder="Untitled" maxlength="200">
      </div>
      <div class="mt-6 space-y-5" id="create-presets">
        <?php foreach ($groups as $group => $items): ?>
          <div data-preset-group>
            <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-400"><?= e($group) ?></p>
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
              <?php foreach ($items as $p): ?>
                <button class="flex items-center gap-3 rounded-lg border border-ink-200 px-3 py-2 text-left hover:border-brand-500 hover:bg-brand-50" data-preset="<?= e($p['key']) ?>" data-preset-type="<?= e($p['type']) ?>">
                  <span class="block shrink-0 rounded-sm border border-ink-300 bg-ink-100" style="width:<?= round(28 * min(1, $p['w'] / max($p['w'], $p['h']))) ?>px;height:<?= round(28 * min(1, $p['h'] / max($p['w'], $p['h']))) ?>px"></span>
                  <span><span class="block text-sm font-medium"><?= e($p['label']) ?></span><span class="text-xs text-ink-500"><?= (int) $p['w'] ?> × <?= (int) $p['h'] ?> px</span></span>
                </button>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
        <div>
          <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-400">Custom size</p>
          <form id="create-custom" class="flex flex-wrap items-end gap-2">
            <div><label class="label text-xs">Width (px)</label><input class="input w-28" type="number" name="width" min="16" max="8192" value="1080" required></div>
            <div><label class="label text-xs">Height (px)</label><input class="input w-28" type="number" name="height" min="16" max="8192" value="1080" required></div>
            <button class="btn-primary" type="submit">Create custom</button>
          </form>
        </div>
      </div>
    </div>
  </div>
</div>
