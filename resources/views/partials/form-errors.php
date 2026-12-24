<?php $errors = $session->getFlash('errors', []); $flashError = $session->getFlash('error'); ?>
<?php if ($errors || $flashError): ?>
  <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">
    <?php if ($flashError): ?><p><?= e($flashError) ?></p><?php endif; ?>
    <?php foreach ((array) $errors as $messages): foreach ((array) $messages as $m): ?><p><?= e($m) ?></p><?php endforeach; endforeach; ?>
  </div>
<?php endif; ?>
