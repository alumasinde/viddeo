<!doctype html>
<html lang="en" class="h-full">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= e($csrfToken ?? '') ?>">
  <title><?= e(($title ?? '') !== '' ? $title . ' · ' : '') ?><?= e(config('app.name', 'Viddeo')) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
  <link rel="stylesheet" href="<?= asset('css/app.css') ?>">
  <?= $this->section('head') ?>
</head>
<body class="h-full <?= e($bodyClass ?? '') ?>">
<?= $this->section('content') ?>
<div id="toasts" class="pointer-events-none fixed bottom-4 right-4 z-[60] flex flex-col gap-2"></div>
<script type="module" src="<?= asset('js/app.js') ?>"></script>
<?= $this->section('scripts') ?>
</body>
</html>
