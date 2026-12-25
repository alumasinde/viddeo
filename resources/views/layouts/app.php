<?php
$this->layout('layouts.base', ['title' => $title ?? '']);
$path = $request->path();
$nav = [
    ['/dashboard', 'Home', 'home'], ['/projects', 'All projects', 'folder'], ['/projects?type=design', 'Designs', 'image'],
    ['/projects?type=video', 'Videos', 'video'], ['/media', 'Uploads', 'upload'], ['/templates', 'Templates', 'template'],
    ['/brand-kits', 'Brand kits', 'brand'], ['/ai', 'AI assistant', 'sparkles'], ['/exports', 'Exports', 'export'], ['/team', 'Team', 'users'], ['/billing', 'Billing', 'card'],
];
if (empty($aiOn) && !in_array($wsRole ?? null, ['owner', 'admin'], true)) {
    $nav = array_values(array_filter($nav, fn ($n) => $n[0] !== '/ai'));
}
$currentUri = $path . (($q = http_build_query($request->allQuery())) ? '?' . $q : '');
?>
<div class="flex min-h-full">
  <aside id="sidebar" class="fixed inset-y-0 left-0 z-30 hidden w-64 flex-col border-r border-ink-200/70 bg-white lg:flex">
    <div class="flex h-16 items-center gap-2 px-5 text-lg font-semibold"><span class="grid h-8 w-8 place-items-center rounded-lg bg-brand-600 text-sm text-white">▶</span><?= e(config('app.name', 'Viddeo')) ?></div>
    <div class="px-4"><button class="btn-primary w-full" data-action="open-create"><?= $this->partial('partials.icon', ['name' => 'plus']) ?>Create new</button></div>
    <nav class="mt-4 flex-1 space-y-0.5 px-3">
      <?php foreach ($nav as [$href, $label, $icon]):
          $active = $href === $currentUri || ($href === $path && !str_contains($href, '?') && $request->query('type') === null); ?>
        <a href="<?= e($href) ?>" class="nav-link <?= $active ? 'active' : '' ?>"><?= $this->partial('partials.icon', ['name' => $icon]) ?><?= e($label) ?></a>
      <?php endforeach; ?>
      <?php if (($currentUser['role_slug'] ?? 'user') !== 'user'): ?>
        <a href="/admin" class="nav-link"><?= $this->partial('partials.icon', ['name' => 'settings']) ?>Admin</a>
      <?php endif; ?>
    </nav>
    <div class="border-t border-ink-100 p-4 text-xs text-ink-500">
      <div class="flex items-center justify-between"><span><?= e($plan['name'] ?? 'Free') ?> plan</span><a href="/billing" class="font-medium text-brand-600">Upgrade</a></div>
    </div>
  </aside>

  <div class="flex min-h-full flex-1 flex-col lg:pl-64">
    <header class="sticky top-0 z-20 flex h-16 items-center gap-3 border-b border-ink-200/70 bg-white/90 px-4 backdrop-blur lg:px-8">
      <button class="btn-ghost lg:hidden" data-action="toggle-sidebar" aria-label="Menu">☰</button>
      <form action="/projects" class="relative hidden max-w-md flex-1 sm:block">
        <span class="pointer-events-none absolute left-3 top-2.5 text-ink-400"><?= $this->partial('partials.icon', ['name' => 'search', 'size' => 16]) ?></span>
        <input class="input pl-9" name="q" placeholder="Search your projects" value="<?= e((string) $request->query('q', '')) ?>">
      </form>
      <div class="ml-auto flex items-center gap-2">
        <div class="relative" data-dropdown>
          <button class="btn-secondary btn-sm max-w-[200px]" data-dropdown-toggle><span class="truncate"><?= e($workspace['name']) ?></span> ▾</button>
          <div class="menu right-0" hidden data-dropdown-menu>
            <p class="px-3 py-1 text-xs font-medium uppercase text-ink-400">Workspaces</p>
            <?php foreach ($workspaces as $w): ?>
              <form method="post" action="/workspaces/<?= e($w['uuid']) ?>/switch"><input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
                <button class="menu-item"><?= (int) $w['id'] === (int) $workspace['id'] ? '✓' : '<span class="w-3"></span>' ?> <?= e($w['name']) ?> <span class="ml-auto chip"><?= e($w['role']) ?></span></button></form>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="relative" data-dropdown>
          <button class="btn-ghost relative" data-dropdown-toggle data-action="load-notifications" aria-label="Notifications">
            <?= $this->partial('partials.icon', ['name' => 'bell']) ?>
            <span id="notif-badge" class="absolute right-1 top-1 h-4 min-w-[16px] rounded-full bg-brand-600 px-1 text-[10px] leading-4 text-white" <?= $unreadNotifications ? '' : 'hidden' ?>><?= (int) $unreadNotifications ?></span>
          </button>
          <div class="menu right-0 w-80" hidden data-dropdown-menu>
            <div class="flex items-center justify-between px-3 py-1.5"><span class="text-sm font-semibold">Notifications</span><button class="text-xs text-brand-600" data-action="mark-all-read">Mark all read</button></div>
            <div id="notif-list" class="max-h-80 overflow-auto"><p class="px-3 py-4 text-sm text-ink-400">Loading…</p></div>
          </div>
        </div>
        <div class="relative" data-dropdown>
          <button class="grid h-9 w-9 place-items-center rounded-full bg-brand-100 text-sm font-semibold text-brand-700" data-dropdown-toggle><?= e(mb_strtoupper(mb_substr($currentUser['name'], 0, 1))) ?></button>
          <div class="menu right-0" hidden data-dropdown-menu>
            <div class="px-3 py-2"><p class="text-sm font-medium"><?= e($currentUser['name']) ?></p><p class="text-xs text-ink-500"><?= e($currentUser['email']) ?></p></div>
            <a class="menu-item" href="/settings"><?= $this->partial('partials.icon', ['name' => 'settings', 'size' => 16]) ?>Settings</a>
            <form method="post" action="/logout"><input type="hidden" name="_token" value="<?= e($csrfToken) ?>"><button class="menu-item"><?= $this->partial('partials.icon', ['name' => 'logout', 'size' => 16]) ?>Sign out</button></form>
          </div>
        </div>
      </div>
    </header>
    <main class="flex-1 px-4 py-6 lg:px-8"><?= $this->section('content') ?></main>
  </div>
</div>
<?= $this->partial('partials.create-modal', ['presets' => (array) config('editor.presets', [])]) ?>
