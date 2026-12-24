<?php $pages = (int) ceil($total / $perPage); if ($pages > 1): $q = $request->allQuery(); ?>
<nav class="mt-8 flex items-center justify-center gap-2 text-sm">
  <?php if ($page > 1): $q['page'] = $page - 1; ?><a class="btn-secondary btn-sm" href="?<?= e(http_build_query($q)) ?>">Previous</a><?php endif; ?>
  <span class="text-ink-500">Page <?= (int) $page ?> of <?= $pages ?></span>
  <?php if ($page < $pages): $q['page'] = $page + 1; ?><a class="btn-secondary btn-sm" href="?<?= e(http_build_query($q)) ?>">Next</a><?php endif; ?>
</nav>
<?php endif; ?>
