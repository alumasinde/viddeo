<?php $this->layout('layouts.app', ['title' => 'Home']);
$quick = [['design', 'instagram-post', 'Instagram post', 'image'], ['video', 'video-9x16', 'Vertical video', 'video'], ['video', 'video-16x9', 'YouTube video', 'video'], ['presentation', 'presentation-16x9', 'Presentation', 'presentation'], ['advertisement', 'ad-square', 'Advertisement', 'megaphone'], ['design', 'flyer-a4', 'Flyer', 'image']];
$storagePct = $storage['percent'];
?>
<section class="relative overflow-hidden rounded-2xl bg-ink-950 px-6 py-8 text-white sm:px-10">
  <div class="absolute inset-0 bg-[radial-gradient(circle_at_85%_0%,rgba(109,85,251,.6),transparent_45%),radial-gradient(circle_at_0%_100%,rgba(236,72,153,.3),transparent_40%)]"></div>
  <div class="relative flex flex-col gap-6 md:flex-row md:items-end md:justify-between">
    <div>
      <p class="text-sm text-white/60">Good to see you, <?= e(explode(' ', $currentUser['name'])[0]) ?></p>
      <h1 class="mt-1 text-3xl font-semibold">What will you create today?</h1>
    </div>
    <button class="btn bg-white text-ink-900 hover:bg-ink-100" data-action="open-create"><?= $this->partial('partials.icon', ['name' => 'plus']) ?>Create new</button>
  </div>
  <div class="relative mt-6 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
    <?php foreach ($quick as [$type, $preset, $label, $icon]): ?>
      <button class="flex items-center gap-2 rounded-xl bg-white/10 px-3 py-3 text-left text-sm font-medium backdrop-blur hover:bg-white/20" data-quick-create="<?= e($type) ?>" data-preset="<?= e($preset) ?>"><?= $this->partial('partials.icon', ['name' => $icon]) ?><?= e($label) ?></button>
    <?php endforeach; ?>
  </div>
</section>

<div class="mt-8 grid gap-8 xl:grid-cols-[1fr_320px]">
  <div class="space-y-10">
    <section>
      <div class="mb-4 flex items-center justify-between"><h2 class="section-title">Recent projects</h2><a href="/projects" class="text-sm font-medium text-brand-600">View all</a></div>
      <?php if ($recent === []): ?>
        <div class="empty"><p class="font-medium text-ink-700">No projects yet</p><p class="mt-1">Start with a design or video — it autosaves as you work.</p><button class="btn-primary mt-4" data-action="open-create">Create your first project</button></div>
      <?php else: ?>
        <div class="grid grid-cols-2 gap-5 sm:grid-cols-3 lg:grid-cols-4"><?php foreach ($recent as $p) { echo $this->partial('partials.project-card', ['p' => $p]); } ?></div>
      <?php endif; ?>
    </section>
    <?php foreach ([['My designs', $designs['items'], '/projects?type=design'], ['My videos', $videos['items'], '/projects?type=video'], ['Favourites', $favourites, '/projects?favourites=1'], ['Shared with me', $shared, '/projects?shared=1']] as [$heading, $items, $link]): if ($items === []) { continue; } ?>
      <section>
        <div class="mb-4 flex items-center justify-between"><h2 class="section-title"><?= e($heading) ?></h2><a href="<?= e($link) ?>" class="text-sm font-medium text-brand-600">View all</a></div>
        <div class="grid grid-cols-2 gap-5 sm:grid-cols-3 lg:grid-cols-6"><?php foreach ($items as $p) { echo $this->partial('partials.project-card', ['p' => $p]); } ?></div>
      </section>
    <?php endforeach; ?>
    <section>
      <div class="mb-4 flex items-center justify-between"><h2 class="section-title">Uploaded assets</h2><a href="/media" class="text-sm font-medium text-brand-600">Manage uploads</a></div>
      <?php if ($assets['items'] === []): ?>
        <div class="empty"><p>Upload images, videos, audio and fonts to use them in your projects.</p><a href="/media" class="btn-secondary mt-4">Upload files</a></div>
      <?php else: ?>
        <div class="grid grid-cols-4 gap-3 sm:grid-cols-6 lg:grid-cols-8">
          <?php foreach ($assets['items'] as $a): ?>
            <a href="/media" class="thumb aspect-square" title="<?= e($a['name']) ?>"><?php if ($a['thumbnail_url']): ?><img src="<?= e($a['thumbnail_url']) ?>" alt="" class="h-full w-full object-cover" loading="lazy"><?php else: ?><?= $this->partial('partials.icon', ['name' => $a['kind'] === 'audio' ? 'music' : ($a['kind'] === 'video' ? 'video' : 'image')]) ?><?php endif; ?></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  </div>

  <aside class="space-y-5">
    <div class="card p-5">
      <div class="flex items-center justify-between"><h3 class="text-sm font-semibold">Storage</h3><span class="text-xs text-ink-500"><?= e(format_bytes($storage['used'])) ?> of <?= $storage['quota'] === PHP_INT_MAX ? 'unlimited' : e(format_bytes($storage['quota'])) ?></span></div>
      <div class="mt-3 h-2 overflow-hidden rounded-full bg-ink-100"><div class="h-full rounded-full <?= $storagePct > 90 ? 'bg-red-500' : 'bg-brand-600' ?>" style="width: <?= (float) $storagePct ?>%"></div></div>
      <ul class="mt-3 space-y-1 text-xs text-ink-500"><?php foreach ($storage['breakdown'] as $k => $b): ?><li class="flex justify-between"><span class="capitalize"><?= e($k) ?></span><span><?= e(format_bytes($b)) ?></span></li><?php endforeach; ?></ul>
    </div>
    <div class="card p-5">
      <div class="flex items-center justify-between"><h3 class="text-sm font-semibold">Subscription</h3><span class="chip bg-brand-50 text-brand-700"><?= e($plan['name'] ?? 'Free') ?></span></div>
      <dl class="mt-3 space-y-2 text-xs">
        <div class="flex justify-between"><dt class="text-ink-500">Projects</dt><dd><?= (int) $projectCount ?> / <?= (int) ($entitlements['projects.max'] ?? 0) < 0 ? '∞' : (int) ($entitlements['projects.max'] ?? 0) ?></dd></div>
        <div class="flex justify-between"><dt class="text-ink-500">Exports this month</dt><dd><?= (int) $exportsUsed ?> / <?= (int) ($entitlements['exports.monthly'] ?? 0) ?></dd></div>
        <div class="flex justify-between"><dt class="text-ink-500">Max export</dt><dd><?= (int) ($entitlements['exports.max_height'] ?? 720) ?>p</dd></div>
        <div class="flex justify-between"><dt class="text-ink-500">Watermark</dt><dd><?= !empty($entitlements['exports.watermark']) ? 'Yes' : 'No' ?></dd></div>
      </dl>
      <a href="/billing" class="btn-secondary btn-sm mt-4 w-full">Manage plan</a>
    </div>
    <div class="card p-5">
      <div class="flex items-center justify-between"><h3 class="text-sm font-semibold">Brand kits</h3><a href="/brand-kits" class="text-xs text-brand-600">Manage</a></div>
      <?php if ($brandKits === []): ?><p class="mt-2 text-xs text-ink-500">Save logos, colours and fonts to reuse across designs.</p>
      <?php else: foreach ($brandKits as $bk): $colors = json_decode((string) $bk['colors'], true) ?: []; ?>
        <div class="mt-3 flex items-center gap-2"><span class="text-sm"><?= e($bk['name']) ?></span><span class="ml-auto flex gap-1"><?php foreach (array_slice(array_merge($colors['primary'] ?? [], $colors['secondary'] ?? []), 0, 5) as $c): ?><span class="h-4 w-4 rounded-full border border-ink-200" style="background: <?= e($c) ?>"></span><?php endforeach; ?></span></div>
      <?php endforeach; endif; ?>
    </div>
    <div class="card p-5">
      <div class="flex items-center justify-between"><h3 class="text-sm font-semibold">Recent exports</h3><a href="/exports" class="text-xs text-brand-600">History</a></div>
      <?php if ($exports === []): ?><p class="mt-2 text-xs text-ink-500">Exports you render will appear here.</p>
      <?php else: foreach ($exports as $x): ?>
        <div class="mt-3 flex items-center justify-between text-xs"><span class="truncate"><?= e($x['title']) ?> · <?= e(strtoupper($x['format'])) ?></span><span class="chip"><?= e($x['status']) ?><?= $x['status'] === 'processing' ? ' ' . (int) $x['progress'] . '%' : '' ?></span></div>
      <?php endforeach; endif; ?>
    </div>
    <div class="card p-5">
      <h3 class="text-sm font-semibold">Notifications</h3>
      <?php if ($notificationsList === []): ?><p class="mt-2 text-xs text-ink-500">You're all caught up.</p>
      <?php else: foreach ($notificationsList as $n): ?>
        <div class="mt-3 text-xs"><p class="font-medium <?= $n['read_at'] ? 'text-ink-500' : 'text-ink-900' ?>"><?= e($n['title']) ?></p><p class="text-ink-500"><?= e($n['body']) ?></p></div>
      <?php endforeach; endif; ?>
    </div>
  </aside>
</div>
