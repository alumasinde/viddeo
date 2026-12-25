<?php $this->layout($viewer ? 'layouts.app' : 'layouts.auth', ['title' => $project['title']]); $base = '/s/' . $token; ?>
<div class="mx-auto max-w-3xl">
  <div class="card overflow-hidden">
    <div class="flex items-center justify-between gap-3 border-b border-ink-100 px-5 py-4">
      <div class="min-w-0"><h1 class="truncate text-lg font-semibold"><?= e($project['title']) ?></h1><p class="text-xs text-ink-500"><?= e(ucfirst($project['type'])) ?> · <?= (int) $project['width'] ?>×<?= (int) $project['height'] ?> · shared with <?= e($link['permission']) ?> access</p></div>
      <?php if (!$locked && $link['permission'] === 'duplicate'): ?>
        <?php if ($viewer): ?><form method="post" action="<?= e($base) ?>/duplicate"><input type="hidden" name="_token" value="<?= e($csrfToken ?? '') ?>"><button class="btn-primary btn-sm">Copy to my workspace</button></form>
        <?php else: ?><a class="btn-primary btn-sm" href="/login">Sign in to copy</a><?php endif; ?>
      <?php endif; ?>
    </div>
    <?php if ($locked): ?>
      <form method="post" action="<?= e($base) ?>/unlock" class="p-6">
        <input type="hidden" name="_token" value="<?= e($csrfToken ?? '') ?>">
        <p class="text-sm">This link is password protected.</p>
        <?php if ($msg = app(\App\Core\Http\Session::class)->getFlash('error')): ?><p class="mt-2 text-sm text-red-600"><?= e($msg) ?></p><?php endif; ?>
        <div class="mt-3 flex gap-2"><input class="input flex-1" type="password" name="password" required autofocus><button class="btn-primary">Open</button></div>
      </form>
    <?php else: ?>
      <div class="grid place-items-center bg-ink-900 p-4">
        <?php if ($video): ?><video class="max-h-[70vh] max-w-full" src="<?= e($base) ?>/video" controls playsinline poster="<?= e($base) ?>/thumbnail"></video>
        <?php elseif ($project['thumbnail_path']): ?><img class="max-h-[70vh] max-w-full" src="<?= e($base) ?>/thumbnail" alt="<?= e($project['title']) ?>">
        <?php else: ?><p class="py-16 text-sm text-ink-300">No preview yet.</p><?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
  <?php if (!$locked && $link['permission'] === 'comment'): ?>
    <div class="card mt-5 p-5" id="comments">
      <h2 class="font-semibold">Comments (<?= count($comments) ?>)</h2>
      <ul class="mt-3 space-y-3">
        <?php foreach ($comments as $c): ?>
          <li class="text-sm <?= $c['resolved_at'] ? 'opacity-50' : '' ?>"><span class="font-medium"><?= e($c['user_name']) ?></span> <span class="text-xs text-ink-400"><?= e(date('j M H:i', strtotime($c['created_at'] . ' UTC'))) ?></span><?php if ($c['time_ms'] !== null): ?> <span class="chip"><?= e(gmdate('i:s', intdiv((int) $c['time_ms'], 1000))) ?></span><?php endif; ?><p class="mt-0.5 whitespace-pre-line"><?= e($c['body']) ?></p></li>
        <?php endforeach; ?>
      </ul>
      <?php if ($viewer): ?>
        <form method="post" action="<?= e($base) ?>/comments" class="mt-4 flex gap-2"><input type="hidden" name="_token" value="<?= e($csrfToken ?? '') ?>"><input class="input flex-1" name="body" placeholder="Add a comment" required maxlength="5000"><button class="btn-primary">Post</button></form>
      <?php else: ?><p class="mt-4 text-sm"><a class="text-brand-600" href="/login">Sign in</a> to comment.</p><?php endif; ?>
    </div>
  <?php endif; ?>
</div>
