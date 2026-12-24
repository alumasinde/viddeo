<?php $ratio = $p['width'] && $p['height'] ? max(0.5, min(2, $p['width'] / $p['height'])) : 1; ?>
<div class="group relative" data-project="<?= e($p['uuid']) ?>">
  <a href="/projects/<?= e($p['uuid']) ?>/edit" class="thumb block border border-ink-200/70 transition group-hover:border-brand-400">
    <?php if (!empty($p['thumbnail_path'])): ?>
      <img src="/projects/<?= e($p['uuid']) ?>/thumbnail" alt="" class="h-full w-full object-contain" loading="lazy">
    <?php else: ?>
      <span class="flex items-center justify-center rounded bg-white text-ink-300 shadow-card" style="width:<?= $ratio >= 1 ? 70 : round(70 * $ratio) ?>%;aspect-ratio:<?= (int) $p['width'] ?>/<?= (int) $p['height'] ?>"><?= $this->partial('partials.icon', ['name' => $p['type'] === 'video' ? 'video' : ($p['type'] === 'presentation' ? 'presentation' : 'image'), 'size' => 28]) ?></span>
    <?php endif; ?>
    <span class="chip absolute left-2 top-2 bg-white/90 capitalize"><?= e($p['type']) ?></span>
  </a>
  <div class="mt-2 flex items-start gap-2">
    <div class="min-w-0 flex-1">
      <p class="truncate text-sm font-medium" data-title><?= e($p['title']) ?></p>
      <p class="text-xs text-ink-500"><?= (int) $p['width'] ?>×<?= (int) $p['height'] ?> · <?= e(date('M j, H:i', strtotime($p['updated_at'] . ' UTC'))) ?></p>
    </div>
    <button class="btn-ghost btn-sm <?= !empty($p['is_favourite']) ? 'text-amber-500' : 'text-ink-300' ?>" data-action="favourite" title="Favourite"><?= $this->partial('partials.icon', ['name' => 'star', 'size' => 16]) ?></button>
    <div class="relative" data-dropdown>
      <button class="btn-ghost btn-sm" data-dropdown-toggle aria-label="More"><?= $this->partial('partials.icon', ['name' => 'dots', 'size' => 16]) ?></button>
      <div class="menu right-0" hidden data-dropdown-menu>
        <?php if (($p['status'] ?? 'active') === 'trashed'): ?>
          <button class="menu-item" data-action="restore">Restore</button>
          <button class="menu-item text-red-600" data-action="destroy">Delete forever</button>
        <?php else: ?>
          <a class="menu-item" href="/projects/<?= e($p['uuid']) ?>/edit">Open</a>
          <button class="menu-item" data-action="rename">Rename</button>
          <button class="menu-item" data-action="duplicate">Duplicate</button>
          <button class="menu-item text-red-600" data-action="trash">Move to trash</button>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
