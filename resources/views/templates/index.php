<?php $this->layout('layouts.app', ['title' => 'Templates']);
$q = fn (array $over) => '/templates?' . http_build_query(array_filter(array_merge($filters, $over), fn ($v) => $v !== '' && $v !== false && $v !== null));
?>
<div class="flex flex-wrap items-end justify-between gap-4">
  <div><h1 class="text-2xl font-semibold">Templates</h1><p class="text-sm text-ink-500">Start from a professionally laid-out design or video. Every template is fully editable, and you can apply a brand kit as you start.</p></div>
  <form class="flex gap-2" method="get" action="/templates">
    <?php foreach (['category', 'type', 'sort', 'price'] as $k): if ($filters[$k] !== ''): ?><input type="hidden" name="<?= $k ?>" value="<?= e($filters[$k]) ?>"><?php endif; endforeach; ?>
    <input class="input w-64" name="q" value="<?= e($filters['q']) ?>" placeholder="Search templates, e.g. car hire">
    <button class="btn-secondary"><?= $this->partial('partials.icon', ['name' => 'search', 'size' => 16]) ?>Search</button>
  </form>
</div>

<div class="mt-5 flex flex-wrap gap-2">
  <a class="chip <?= $filters['category'] === '' ? 'bg-ink-900 text-white' : 'bg-white ring-1 ring-ink-200 text-ink-700' ?>" href="<?= e($q(['category' => '', 'page' => ''])) ?>">All</a>
  <?php foreach ($categories as $c): ?>
    <a class="chip <?= $filters['category'] === $c['slug'] ? 'bg-ink-900 text-white' : 'bg-white ring-1 ring-ink-200 text-ink-700' ?>" href="<?= e($q(['category' => $c['slug'], 'page' => ''])) ?>"><?= e($c['name']) ?> <span class="opacity-60"><?= (int) $c['template_count'] ?></span></a>
  <?php endforeach; ?>
</div>

<div class="mt-4 flex flex-wrap items-center gap-3 text-sm">
  <?php foreach (['' => 'All types', 'design' => 'Designs', 'video' => 'Videos', 'presentation' => 'Presentations', 'advertisement' => 'Ads'] as $v => $l): ?>
    <a class="<?= $filters['type'] === $v ? 'font-semibold text-brand-700' : 'text-ink-500 hover:text-ink-800' ?>" href="<?= e($q(['type' => $v, 'page' => ''])) ?>"><?= e($l) ?></a>
  <?php endforeach; ?>
  <span class="mx-2 h-4 w-px bg-ink-200"></span>
  <?php foreach (['' => 'Free & premium', 'free' => 'Free', 'premium' => 'Premium'] as $v => $l): ?>
    <a class="<?= $filters['price'] === $v ? 'font-semibold text-brand-700' : 'text-ink-500 hover:text-ink-800' ?>" href="<?= e($q(['price' => $v, 'page' => ''])) ?>"><?= e($l) ?></a>
  <?php endforeach; ?>
  <span class="mx-2 h-4 w-px bg-ink-200"></span>
  <a class="<?= $filters['favourites'] ? 'font-semibold text-brand-700' : 'text-ink-500 hover:text-ink-800' ?>" href="<?= e($q(['favourites' => $filters['favourites'] ? '' : '1', 'page' => ''])) ?>">★ Favourites</a>
  <div class="ml-auto flex items-center gap-2"><span class="text-ink-500">Sort</span>
    <?php foreach (['featured' => 'Featured', 'popular' => 'Popular', 'recent' => 'Recently added'] as $v => $l): ?>
      <a class="<?= ($filters['sort'] ?: 'featured') === $v ? 'font-semibold text-brand-700' : 'text-ink-500 hover:text-ink-800' ?>" href="<?= e($q(['sort' => $v, 'page' => ''])) ?>"><?= e($l) ?></a>
    <?php endforeach; ?>
  </div>
</div>

<div class="mt-6">
<?php if ($templates === []): ?>
  <div class="empty">No templates match. Try another category or search, or save one of your projects as a template from its ⋯ menu.</div>
<?php else: ?>
  <div class="grid grid-cols-2 gap-5 sm:grid-cols-3 xl:grid-cols-4" id="template-grid">
    <?php foreach ($templates as $t): $ratio = $t['height'] > 0 ? min(1.6, max(0.4, $t['height'] / $t['width'])) : 1; ?>
      <div class="group" data-template="<?= e($t['uuid']) ?>" data-title="<?= e($t['title']) ?>" data-locked="<?= $t['locked'] ? '1' : '0' ?>">
        <div class="relative overflow-hidden rounded-xl bg-ink-100 ring-1 ring-ink-200/70" style="aspect-ratio: <?= (int) $t['width'] ?> / <?= (int) $t['height'] ?>; max-height: 340px">
          <?php if ($t['thumbnail_url']): ?><img src="<?= e($t['thumbnail_url']) ?>" alt="" loading="lazy" class="h-full w-full object-cover">
          <?php else: ?><canvas class="absolute inset-0 h-full w-full" data-preview="<?= e($t['type'] === 'video' ? 'video' : 'design') ?>"></canvas><div class="grid h-full w-full place-items-center bg-gradient-to-br from-brand-100 to-ink-100 p-4 text-center text-sm font-semibold text-ink-600"><?= e($t['title']) ?></div><?php endif; ?>
          <div class="absolute left-2 top-2 flex gap-1">
            <?php if ($t['is_premium']): ?><span class="chip bg-amber-400 text-amber-950">Premium</span><?php endif; ?>
            <?php if ($t['type'] === 'video'): ?><span class="chip bg-ink-900/80 text-white">Video<?= $t['duration_ms'] ? ' · ' . round($t['duration_ms'] / 1000) . 's' : '' ?></span><?php endif; ?>
            <?php if ($t['scope'] === 'workspace'): ?><span class="chip bg-white/90 text-ink-700">Team</span><?php endif; ?>
          </div>
          <button class="absolute right-2 top-2 grid h-8 w-8 place-items-center rounded-full bg-white/90 text-lg <?= $t['is_favourite'] ? 'text-amber-500' : 'text-ink-400' ?> shadow" data-action="favourite-template" title="Favourite"><?= $t['is_favourite'] ? '★' : '☆' ?></button>
          <div class="absolute inset-x-0 bottom-0 flex gap-2 bg-gradient-to-t from-black/60 p-3 opacity-0 transition group-hover:opacity-100">
            <button class="btn-primary btn-sm flex-1" data-action="use-template"><?= $t['locked'] ? 'Upgrade to use' : 'Use template' ?></button>
          </div>
        </div>
        <p class="mt-2 truncate text-sm font-medium"><?= e($t['title']) ?></p>
        <p class="text-xs text-ink-500"><?= e($t['category_name'] ?? 'Uncategorised') ?> · <?= (int) $t['width'] ?>×<?= (int) $t['height'] ?> · used <?= (int) $t['usage_count'] ?>×</p>
      </div>
    <?php endforeach; ?>
  </div>
  <?php if ($meta['pages'] > 1): ?>
    <div class="mt-8 flex justify-center gap-2">
      <?php if ($meta['page'] > 1): ?><a class="btn-secondary btn-sm" href="<?= e($q(['page' => $meta['page'] - 1])) ?>">Previous</a><?php endif; ?>
      <span class="px-3 py-1 text-sm text-ink-500">Page <?= (int) $meta['page'] ?> of <?= (int) $meta['pages'] ?></span>
      <?php if ($meta['page'] < $meta['pages']): ?><a class="btn-secondary btn-sm" href="<?= e($q(['page' => $meta['page'] + 1])) ?>">Next</a><?php endif; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>
</div>

<div class="modal-backdrop" id="use-template-modal" hidden>
  <form class="modal w-full max-w-md p-6" id="use-template-form">
    <h3 class="text-lg font-semibold">Use template</h3>
    <p class="mt-1 text-sm text-ink-500" data-template-title></p>
    <label class="label mt-4">Project name<input class="input mt-1 w-full" name="title"></label>
    <label class="label mt-3">Apply brand kit
      <select class="input mt-1 w-full" name="brand_kit">
        <option value="">No brand kit</option>
        <?php foreach ($brandKits as $k): ?><option value="<?= e($k['uuid']) ?>" <?= $k['is_default'] ? 'selected' : '' ?>><?= e($k['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <p class="mt-2 text-xs text-ink-500">The brand kit swaps the template's accent colours for your palette, sets your fonts and fills in placeholders like your business name and website.</p>
    <div class="mt-6 flex justify-end gap-2"><button type="button" class="btn-ghost" data-close>Cancel</button><button class="btn-primary">Create project</button></div>
  </form>
</div>
<?php $this->start('scripts'); ?>
<script src="<?= asset('vendor/fabric.min.js') ?>"></script>
<script type="module" src="<?= asset('js/pages/templates.js') ?>"></script>
<?php $this->stop(); ?>
