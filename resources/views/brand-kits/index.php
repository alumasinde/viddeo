<?php $this->layout('layouts.app', ['title' => 'Brand kits']); ?>
<div class="flex flex-wrap items-end justify-between gap-4">
  <div><h1 class="text-2xl font-semibold">Brand kits</h1><p class="text-sm text-ink-500">Logos, colours, fonts and contact details you can apply to any template or project.</p></div>
  <button class="btn-primary" data-action="new-kit"><?= $this->partial('partials.icon', ['name' => 'plus']) ?>New brand kit</button>
</div>
<div class="mt-6 grid gap-5 lg:grid-cols-2" id="kit-list">
  <?php if ($kits === []): ?><div class="empty lg:col-span-2">No brand kits yet. Create one to reuse your logo, colours and fonts across designs and videos.</div><?php endif; ?>
  <?php foreach ($kits as $k): ?>
    <div class="card p-5" data-kit="<?= e($k['uuid']) ?>" data-json="<?= e(json_encode($k)) ?>">
      <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
          <p class="flex items-center gap-2 font-semibold"><?= e($k['name']) ?><?php if ($k['is_default']): ?><span class="chip bg-brand-50 text-brand-700">Default</span><?php endif; ?></p>
          <p class="truncate text-sm text-ink-500"><?= e(trim(($k['business_name'] ?? '') . ($k['tagline'] ? ' — ' . $k['tagline'] : ''))) ?: 'No business details yet' ?></p>
        </div>
        <div class="flex gap-1"><button class="btn-secondary btn-sm" data-action="edit-kit">Edit</button><button class="btn-ghost btn-sm text-red-600" data-action="delete-kit">Delete</button></div>
      </div>
      <div class="mt-4 flex flex-wrap gap-1.5">
        <?php foreach (array_merge($k['colors']['primary'], $k['colors']['secondary']) as $c): ?><span class="h-8 w-8 rounded-lg ring-1 ring-black/10" style="background: <?= e($c) ?>" title="<?= e($c) ?>"></span><?php endforeach; ?>
      </div>
      <p class="mt-3 text-sm text-ink-600"><?php foreach (['heading', 'body'] as $r): if (!empty($k['fonts'][$r]['family'])): ?><span class="mr-3"><span class="text-ink-400"><?= ucfirst($r) ?>:</span> <span style="font-family: '<?= e($k['fonts'][$r]['family']) ?>'"><?= e($k['fonts'][$r]['family']) ?></span></span><?php endif; endforeach; ?></p>
      <div class="mt-4 flex flex-wrap items-center gap-2">
        <?php foreach ($k['assets'] as $a): ?>
          <div class="relative h-16 w-16 overflow-hidden rounded-lg bg-ink-50 ring-1 ring-ink-200" title="<?= e($a['role'] . ': ' . $a['name']) ?>"><img src="<?= e($a['thumbnail_url']) ?>" class="h-full w-full object-contain p-1" alt=""><button class="absolute right-0 top-0 rounded-bl bg-white/90 px-1 text-xs" data-action="remove-asset" data-media="<?= e($a['uuid']) ?>">✕</button></div>
        <?php endforeach; ?>
        <label class="grid h-16 w-16 cursor-pointer place-items-center rounded-lg border border-dashed border-ink-300 text-xs text-ink-500 hover:bg-ink-50">+ Logo<input type="file" accept="image/*" class="hidden" data-action="upload-logo"></label>
      </div>
      <?php if (!empty($k['website']) || !empty($k['contact'])): ?><p class="mt-3 text-xs text-ink-500"><?= e(implode(' · ', array_filter([$k['website'], $k['contact']['email'] ?? null, $k['contact']['phone'] ?? null]))) ?></p><?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>

<div class="modal-backdrop" id="kit-modal" hidden>
  <form class="modal max-h-[90vh] w-full max-w-2xl overflow-y-auto p-6" id="kit-form">
    <h3 class="text-lg font-semibold" data-heading>New brand kit</h3>
    <div class="mt-4 grid gap-3 sm:grid-cols-2">
      <label class="label">Kit name<input class="input mt-1 w-full" name="name" required maxlength="120"></label>
      <label class="label">Business name<input class="input mt-1 w-full" name="business_name" maxlength="200"></label>
      <label class="label sm:col-span-2">Tagline<input class="input mt-1 w-full" name="tagline" maxlength="255"></label>
      <div class="sm:col-span-2"><span class="label">Primary colours</span><div class="mt-1 flex flex-wrap items-center gap-2" data-colors="primary"></div></div>
      <div class="sm:col-span-2"><span class="label">Secondary colours</span><div class="mt-1 flex flex-wrap items-center gap-2" data-colors="secondary"></div></div>
      <label class="label">Heading font<input class="input mt-1 w-full" name="font_heading" list="font-list" placeholder="e.g. Montserrat"></label>
      <label class="label">Body font<input class="input mt-1 w-full" name="font_body" list="font-list" placeholder="e.g. Inter"></label>
      <label class="label">Website<input class="input mt-1 w-full" name="website" type="url" placeholder="https://"></label>
      <label class="label">Email<input class="input mt-1 w-full" name="email" type="email"></label>
      <label class="label">Phone<input class="input mt-1 w-full" name="phone" maxlength="40"></label>
      <label class="label">Address<input class="input mt-1 w-full" name="address" maxlength="300"></label>
      <label class="label">Instagram<input class="input mt-1 w-full" name="social_instagram" placeholder="@handle"></label>
      <label class="label">Facebook<input class="input mt-1 w-full" name="social_facebook"></label>
      <label class="label">TikTok<input class="input mt-1 w-full" name="social_tiktok"></label>
      <label class="label">X / Twitter<input class="input mt-1 w-full" name="social_x"></label>
      <label class="label sm:col-span-2">Brand guidelines<textarea class="input mt-1 h-24 w-full" name="guidelines" placeholder="Tone of voice, logo usage, do's and don'ts"></textarea></label>
      <label class="flex items-center gap-2 text-sm sm:col-span-2"><input type="checkbox" name="is_default"> Use as the default kit for this workspace</label>
    </div>
    <datalist id="font-list"><?php foreach (['Inter', 'Montserrat', 'Poppins', 'Playfair Display', 'Roboto', 'Lato', 'Oswald', 'Open Sans', 'Raleway', 'Merriweather', 'Bebas Neue', 'DM Sans'] as $f): ?><option value="<?= e($f) ?>"><?php endforeach; ?></datalist>
    <div class="mt-6 flex justify-end gap-2"><button type="button" class="btn-ghost" data-close>Cancel</button><button class="btn-primary">Save brand kit</button></div>
  </form>
</div>
<?php $this->start('scripts'); ?>
<script type="module" src="<?= asset('js/pages/brand-kits.js') ?>"></script>
<?php $this->stop(); ?>
