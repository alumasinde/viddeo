<?php $this->layout('layouts.base', ['title' => $title ?? '', 'bodyClass' => 'bg-ink-50']); ?>
<div class="flex min-h-full">
  <div class="relative hidden w-1/2 overflow-hidden bg-ink-950 lg:block">
    <div class="absolute inset-0 bg-[radial-gradient(circle_at_30%_20%,rgba(109,85,251,.55),transparent_50%),radial-gradient(circle_at_80%_80%,rgba(236,72,153,.35),transparent_45%)]"></div>
    <div class="relative flex h-full flex-col justify-between p-12 text-white">
      <div class="flex items-center gap-2 text-lg font-semibold"><span class="grid h-8 w-8 place-items-center rounded-lg bg-white/10">▶</span><?= e(config('app.name', 'Viddeo')) ?></div>
      <div>
        <h2 class="max-w-md text-4xl font-semibold leading-tight">Design, edit and publish — in one creative studio.</h2>
        <p class="mt-4 max-w-md text-white/70">Graphics, multi-track video, templates, brand kits and AI assistance for creators and teams.</p>
      </div>
      <p class="text-sm text-white/50">&copy; <?= date('Y') ?> <?= e(config('app.name', 'Viddeo')) ?></p>
    </div>
  </div>
  <div class="flex flex-1 items-center justify-center p-6">
    <div class="w-full max-w-sm"><?= $this->section('content') ?></div>
  </div>
</div>
