<?php
$heading = match (true) { $filters['status'] === 'trashed' => 'Trash', (bool) $filters['favourites'] => 'Favourites', (bool) $filters['shared'] => 'Shared with me', $filters['type'] === 'design' => 'Designs', $filters['type'] === 'video' => 'Videos', $filters['type'] === 'presentation' => 'Presentations', $filters['type'] === 'advertisement' => 'Advertisements', default => 'All projects' };
$this->layout('layouts.app', ['title' => $heading]);
$tab = fn (array $q) => '/projects' . ($q ? '?' . http_build_query($q) : '');
?>
<div class="flex flex-wrap items-center justify-between gap-4">
  <h1 class="text-2xl font-semibold"><?= e($heading) ?></h1>
  <button class="btn-primary" data-action="open-create"><?= $this->partial('partials.icon', ['name' => 'plus']) ?>Create new</button>
</div>
<div class="mt-6 flex flex-wrap items-center gap-2">
  <?php foreach ([['All', []], ['Designs', ['type' => 'design']], ['Videos', ['type' => 'video']], ['Presentations', ['type' => 'presentation']], ['Ads', ['type' => 'advertisement']], ['Favourites', ['favourites' => 1]], ['Shared', ['shared' => 1]], ['Trash', ['status' => 'trashed']]] as [$label, $q]):
      $active = $tab($q) === $tab(array_filter(['type' => $filters['type'] ?: null, 'favourites' => $filters['favourites'] ?: null, 'shared' => $filters['shared'] ?: null, 'status' => $filters['status'] !== 'active' ? $filters['status'] : null])); ?>
    <a href="<?= e($tab($q)) ?>" class="btn-sm btn <?= $active ? 'bg-ink-900 text-white' : 'bg-white border border-ink-200 text-ink-700 hover:bg-ink-50' ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
  <form class="ml-auto flex items-center gap-2">
    <?php foreach (['type', 'status'] as $k): if ($filters[$k] && $filters[$k] !== 'active'): ?><input type="hidden" name="<?= $k ?>" value="<?= e($filters[$k]) ?>"><?php endif; endforeach; ?>
    <input class="input w-56" name="q" value="<?= e($filters['q']) ?>" placeholder="Search by title">
    <select class="input w-40" name="sort" data-autosubmit><option value="updated" <?= $filters['sort'] === 'updated' ? 'selected' : '' ?>>Last edited</option><option value="created" <?= $filters['sort'] === 'created' ? 'selected' : '' ?>>Newest</option><option value="title" <?= $filters['sort'] === 'title' ? 'selected' : '' ?>>Title</option></select>
  </form>
</div>
<div class="mt-6">
  <?php if ($result['items'] === []): ?>
    <div class="empty"><p class="font-medium text-ink-700"><?= $filters['q'] ? 'No projects match your search.' : ($filters['status'] === 'trashed' ? 'Trash is empty.' : 'Nothing here yet.') ?></p><?php if ($filters['status'] !== 'trashed'): ?><button class="btn-primary mt-4" data-action="open-create">Create a project</button><?php endif; ?></div>
  <?php else: ?>
    <div class="grid grid-cols-2 gap-5 sm:grid-cols-3 lg:grid-cols-4 2xl:grid-cols-6"><?php foreach ($result['items'] as $p) { echo $this->partial('partials.project-card', ['p' => $p]); } ?></div>
    <?= $this->partial('partials.pagination', ['total' => $result['total'], 'page' => $page, 'perPage' => $perPage, 'request' => $request]) ?>
  <?php endif; ?>
</div>
