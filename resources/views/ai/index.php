<?php $this->layout('layouts.app', ['title' => 'AI assistant']); ?>
<div class="flex flex-wrap items-end justify-between gap-4">
  <div><h1 class="text-2xl font-semibold">AI creative assistant</h1><p class="text-sm text-ink-500">Draft headlines, copy, captions, scripts and storyboards, edit them, then turn them into a design or video.</p></div>
  <span class="chip bg-ink-100 text-ink-700" id="ai-usage"><?= $usage['enabled'] ? e($usage['used'] . ' / ' . ((int) $usage['limit'] < 0 ? '∞' : $usage['limit'])) . ' requests this month' : 'Not included in your plan' ?></span>
</div>
<?php if ($canManage): ?>
  <label class="mt-4 inline-flex cursor-pointer items-center gap-2 text-sm"><input type="checkbox" class="h-4 w-4 accent-brand-600" data-ai-switch="<?= e($workspaceUuid) ?>" <?= $aiOn ? 'checked' : '' ?>> AI tools are <?= $aiOn ? 'on' : 'off' ?> for this workspace</label>
<?php endif; ?>
<?php if (!$aiOn): ?>
  <div class="mt-4 rounded-xl border border-ink-200 bg-white p-6 text-sm text-ink-600">AI tools are turned off for this workspace. Every editor feature still works; the AI buttons are hidden.<?= $canManage ? ' Use the switch above to turn them back on.' : ' Ask a workspace admin to turn them on.' ?></div>
<?php $this->start('scripts'); ?><script type="module" src="<?= asset('js/pages/ai.js') ?>"></script><?php $this->stop(); ?>
<?php return; endif; ?>
<?php if (!$usage['enabled']): ?><div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">The AI assistant is available on the Creator plan and above.</div><?php endif; ?>
<div class="mt-6 grid gap-6 lg:grid-cols-[380px_1fr]">
  <form id="ai-form" class="card space-y-3 p-5">
    <label class="block text-sm font-medium">What do you need?
      <select class="input mt-1" name="task"><?php foreach ($tasks as $t): ?><option value="<?= e($t['key']) ?>" title="<?= e($t['hint']) ?>"><?= e($t['label']) ?></option><?php endforeach; ?></select></label>
    <label class="block text-sm font-medium">Brief
      <textarea class="input mt-1" name="prompt" rows="5" required minlength="3" maxlength="4000" placeholder="Create an advertisement for a Nairobi car hire company promoting a Nissan X-Trail."></textarea></label>
    <div class="grid grid-cols-2 gap-3">
      <label class="block text-sm font-medium">Brand kit<select class="input mt-1" name="brand_kit"><option value="">None</option><?php foreach ($kits as $k): ?><option value="<?= e($k['uuid']) ?>" <?= $k['is_default'] ? 'selected' : '' ?>><?= e($k['name']) ?></option><?php endforeach; ?></select></label>
      <label class="block text-sm font-medium">Tone<select class="input mt-1" name="tone"><option value="">Any</option><?php foreach (['Friendly', 'Professional', 'Bold', 'Playful', 'Luxury', 'Urgent'] as $t): ?><option><?= $t ?></option><?php endforeach; ?></select></label>
      <label class="block text-sm font-medium">Platform<select class="input mt-1" name="platform"><option value="">Any</option><?php foreach (['Instagram', 'TikTok', 'Facebook', 'YouTube', 'LinkedIn', 'X', 'WhatsApp', 'Print'] as $t): ?><option><?= $t ?></option><?php endforeach; ?></select></label>
      <label class="block text-sm font-medium">Video length (s)<input class="input mt-1" type="number" name="duration_s" min="3" max="600" placeholder="15"></label>
    </div>
    <button class="btn-primary w-full" <?= $usage['enabled'] && $availability['text'] ? '' : 'disabled' ?>><?= $this->partial('partials.icon', ['name' => 'sparkles']) ?>Generate</button>
    <?php if (!$availability['text']): ?><p class="text-xs text-red-600">No AI text provider is configured.</p><?php endif; ?>
    <div class="border-t border-ink-100 pt-3">
      <p class="mb-2 text-sm font-medium">Images and voiceovers</p>
      <textarea class="input" id="ai-media-prompt" rows="2" placeholder="A white Nissan X-Trail on a sunny Nairobi street"></textarea>
      <div class="mt-2 grid grid-cols-2 gap-2">
        <button type="button" class="btn-secondary" data-media="image" <?= $availability['image'] ? '' : 'disabled title="No image provider configured"' ?>>Generate image</button>
        <button type="button" class="btn-secondary" data-media="voice" <?= $availability['voice'] ? '' : 'disabled title="No text-to-speech provider configured"' ?>>Generate voiceover</button>
      </div>
      <p class="mt-1 text-xs text-ink-400">Results are saved to Uploads.</p>
    </div>
  </form>
  <div class="min-w-0 space-y-6">
    <div id="ai-result" class="card p-5"><div class="empty">Results appear here. Every field stays editable, and you can turn a result into a design or video.</div></div>
    <div class="card p-5"><h2 class="mb-3 font-semibold">Recent</h2><ul class="divide-y divide-ink-100 text-sm" id="ai-history">
      <?php foreach ($history as $h): ?><li><button class="flex w-full items-center gap-3 py-2 text-left hover:text-brand-700" data-history="<?= e($h['uuid']) ?>"><span class="chip bg-ink-100 text-ink-700"><?= e($h['task']) ?></span><span class="min-w-0 flex-1 truncate"><?= e($h['prompt'] ?? '') ?></span><span class="text-xs text-ink-400"><?= e($h['status']) ?></span></button></li><?php endforeach; ?>
      <?php if ($history === []): ?><li class="py-2 text-ink-400">Nothing yet.</li><?php endif; ?>
    </ul></div>
  </div>
</div>
<?php $this->start('scripts'); ?>
<script type="module" src="<?= asset('js/pages/ai.js') ?>"></script>
<?php $this->stop(); ?>
