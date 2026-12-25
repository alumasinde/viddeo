<?php
$this->layout('layouts.app', ['title' => 'Billing']);
$money = fn ($v, $c) => $c . ' ' . number_format((float) $v);
$fmt = function ($f, $v) {
    if ($f['value_type'] === 'bool') return $v ? '✓' : '—';
    if ($f['value_type'] === 'json') return is_array($v) ? strtoupper(implode(', ', $v)) : '';
    if (is_numeric($v) && $v < 0) return 'Unlimited';
    if ($f['key'] === 'storage.max_mb') return $v >= 1024 ? round($v / 1024) . ' GB' : $v . ' MB';
    if ($f['key'] === 'exports.max_height') return $v >= 2160 ? '4K' : $v . 'p';
    return number_format((float) $v) . ($f['unit'] && !in_array($f['unit'], ['projects', 'exports', 'requests', 'members', 'kits', 'workspaces'], true) ? ' ' . $f['unit'] : '');
};
$shown = ['projects.max', 'storage.max_mb', 'exports.monthly', 'exports.max_height', 'exports.watermark', 'templates.premium', 'brand_kits.max', 'ai.monthly_requests', 'team.max_members', 'exports.commercial_license'];
$catalog = array_column($catalog, null, 'key');
$currentSlug = $subscription['plan_slug'] ?? ($plan['slug'] ?? 'free');
$statusChip = ['completed' => 'bg-emerald-50 text-emerald-700', 'pending' => 'bg-amber-50 text-amber-700', 'failed' => 'bg-red-50 text-red-700', 'cancelled' => 'bg-ink-100 text-ink-600', 'refunded' => 'bg-ink-100 text-ink-600'];
?>
<div class="flex flex-wrap items-end justify-between gap-4">
  <div><h1 class="text-2xl font-semibold">Billing &amp; plans</h1><p class="text-sm text-ink-500">Your plan, usage and payments for <?= e($workspace['name']) ?>.</p></div>
</div>

<div class="mt-6 grid gap-5 lg:grid-cols-3">
  <div class="card p-5">
    <p class="text-xs font-medium uppercase text-ink-400">Current plan</p>
    <p class="mt-1 text-xl font-semibold"><?= e($subscription['plan_name'] ?? $plan['name'] ?? 'Free') ?>
      <?php if ($subscription && $subscription['status'] !== 'active'): ?><span class="chip ml-1 bg-amber-50 text-amber-700"><?= e(str_replace('_', ' ', $subscription['status'])) ?></span><?php endif; ?></p>
    <?php if (!empty($subscription['current_period_end'])): ?>
      <p class="mt-1 text-sm text-ink-500"><?= $subscription['cancel_at_period_end'] ? 'Ends' : 'Renews' ?> on <?= e(date('j M Y', strtotime($subscription['current_period_end'] . ' UTC'))) ?> · billed <?= e($subscription['billing_cycle']) ?></p>
      <?php if ($canManage): ?>
        <button class="btn-secondary btn-sm mt-4" data-action="<?= $subscription['cancel_at_period_end'] ? 'resume' : 'cancel' ?>"><?= $subscription['cancel_at_period_end'] ? 'Keep my plan' : 'Cancel plan' ?></button>
      <?php endif; ?>
    <?php else: ?>
      <p class="mt-1 text-sm text-ink-500">Free forever. Upgrade any time.</p>
    <?php endif; ?>
  </div>
  <div class="card p-5 lg:col-span-2">
    <p class="text-xs font-medium uppercase text-ink-400">Usage</p>
    <div class="mt-3 grid gap-4 sm:grid-cols-2">
      <?php foreach ($usage as $u): $pct = $u['limit'] > 0 ? min(100, round($u['used'] / $u['limit'] * 100)) : ($u['limit'] < 0 ? 0 : 100); ?>
        <div>
          <div class="flex justify-between text-sm"><span><?= e($u['label']) ?></span><span class="text-ink-500"><?= number_format((float) $u['used']) ?> / <?= $u['limit'] < 0 ? '∞' : number_format((float) $u['limit']) ?> <?= e($u['unit']) ?></span></div>
          <div class="mt-1 h-1.5 rounded-full bg-ink-100"><div class="h-1.5 rounded-full <?= $pct >= 90 ? 'bg-red-500' : 'bg-brand-600' ?>" style="width: <?= $pct ?>%"></div></div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<div class="mt-8 flex flex-wrap items-center justify-between gap-3">
  <h2 class="text-lg font-semibold">Plans</h2>
  <div class="inline-flex rounded-lg bg-ink-100 p-1 text-sm" id="cycle">
    <button class="rounded-md bg-white px-3 py-1 font-medium shadow-sm" data-cycle="monthly">Monthly</button>
    <button class="rounded-md px-3 py-1 text-ink-600" data-cycle="yearly">Yearly <span class="text-emerald-600">save ~17%</span></button>
  </div>
</div>
<div class="mt-4 grid gap-5 md:grid-cols-2 xl:grid-cols-4">
  <?php foreach ($plans as $p): $isCurrent = $p['slug'] === $currentSlug; $free = (float) $p['price_monthly'] <= 0; ?>
    <div class="card flex flex-col p-5 <?= $isCurrent ? 'ring-2 ring-brand-500' : '' ?>">
      <div class="flex items-center justify-between"><p class="font-semibold"><?= e($p['name']) ?></p><?php if ($isCurrent): ?><span class="chip bg-brand-50 text-brand-700">Current</span><?php endif; ?></div>
      <p class="mt-1 min-h-[40px] text-sm text-ink-500"><?= e($p['description']) ?></p>
      <p class="mt-3 text-2xl font-semibold" data-price data-monthly="<?= e($free ? 'Free' : $money($p['price_monthly'], $p['currency'])) ?>" data-yearly="<?= e($free ? 'Free' : $money($p['price_yearly'], $p['currency'])) ?>"><?= e($free ? 'Free' : $money($p['price_monthly'], $p['currency'])) ?></p>
      <p class="text-xs text-ink-400" data-per><?= $free ? '&nbsp;' : 'per month' ?></p>
      <ul class="mt-4 flex-1 space-y-1.5 text-sm">
        <?php foreach ($shown as $k): if (!isset($catalog[$k])) continue; ?>
          <li class="flex justify-between gap-2"><span class="text-ink-500"><?= e($catalog[$k]['name']) ?></span><span class="font-medium"><?= e($fmt($catalog[$k], $p['features'][$k] ?? null)) ?></span></li>
        <?php endforeach; ?>
      </ul>
      <?php if (!$free && $canManage): ?>
        <button class="<?= $isCurrent ? 'btn-secondary' : 'btn-primary' ?> mt-5 w-full" data-action="choose" data-plan="<?= e($p['slug']) ?>" data-name="<?= e($p['name']) ?>"><?= $isCurrent ? 'Renew / extend' : 'Upgrade to ' . e($p['name']) ?></button>
      <?php elseif (!$free): ?>
        <p class="mt-5 text-center text-xs text-ink-400">Ask a workspace owner to upgrade.</p>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>

<div class="card mt-8 overflow-hidden">
  <div class="px-5 py-4"><h2 class="font-semibold">Payment history</h2></div>
  <?php if ($payments === []): ?><div class="empty m-5 mt-0">No payments yet.</div><?php else: ?>
  <div class="overflow-x-auto"><table class="w-full text-left text-sm">
    <thead class="border-y border-ink-100 bg-ink-50 text-xs uppercase text-ink-500"><tr><th class="px-5 py-2">Date</th><th class="px-5 py-2">Plan</th><th class="px-5 py-2">Method</th><th class="px-5 py-2">Reference</th><th class="px-5 py-2 text-right">Amount</th><th class="px-5 py-2">Status</th></tr></thead>
    <tbody class="divide-y divide-ink-100">
      <?php foreach ($payments as $p): ?>
        <tr><td class="px-5 py-2.5 text-ink-600"><?= e(date('j M Y H:i', strtotime($p['created_at'] . ' UTC'))) ?></td><td class="px-5 py-2.5"><?= e(($p['plan_name'] ?? '—') . ($p['billing_cycle'] ? ' · ' . $p['billing_cycle'] : '')) ?></td>
          <td class="px-5 py-2.5"><?= e($p['provider'] === 'mpesa' ? 'M-Pesa' : ucfirst($p['provider'])) ?></td><td class="px-5 py-2.5 font-mono text-xs"><?= e($p['provider_reference'] ?? $p['checkout_reference'] ?? '') ?></td>
          <td class="px-5 py-2.5 text-right"><?= e($money($p['amount'], $p['currency'])) ?></td>
          <td class="px-5 py-2.5"><span class="chip <?= $statusChip[$p['status']] ?? '' ?>" title="<?= e($p['failure_reason'] ?? '') ?>"><?= e($p['status']) ?></span></td></tr>
      <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<div class="modal-backdrop" id="pay-modal" hidden>
  <form class="modal w-full max-w-md p-6" id="pay-form">
    <h3 class="text-lg font-semibold" data-heading>Upgrade</h3>
    <p class="mt-1 text-sm text-ink-500" data-summary></p>
    <div data-step="form">
      <?php if ($gateways === []): ?><p class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800">No payment method is configured yet. An administrator must set up M-Pesa or enable manual payments.</p><?php endif; ?>
      <div class="mt-4 space-y-2">
        <?php foreach ($gateways as $i => $g): ?>
          <label class="flex cursor-pointer items-center gap-3 rounded-lg border border-ink-200 p-3 has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50/40"><input type="radio" name="provider" value="<?= e($g['slug']) ?>" data-phone="<?= $g['needs_phone'] ? '1' : '0' ?>" <?= $i === 0 ? 'checked' : '' ?> class="accent-brand-600"><span class="font-medium"><?= e($g['name']) ?></span></label>
        <?php endforeach; ?>
      </div>
      <label class="label mt-4 block" data-phone-field>M-Pesa phone number<input class="input mt-1 w-full" name="phone" inputmode="tel" placeholder="0712 345 678" maxlength="20"></label>
      <div class="mt-6 flex justify-end gap-2"><button type="button" class="btn-secondary" data-close>Cancel</button><button class="btn-primary" <?= $gateways === [] ? 'disabled' : '' ?>>Pay</button></div>
    </div>
    <div data-step="wait" hidden class="mt-5 text-center">
      <div class="mx-auto h-10 w-10 animate-spin rounded-full border-4 border-brand-200 border-t-brand-600" data-spinner></div>
      <p class="mt-4 text-sm" data-message></p>
      <div class="mt-6 flex justify-center"><button type="button" class="btn-secondary" data-close>Close</button></div>
    </div>
  </form>
</div>
<?php $this->start('scripts'); ?><script type="module" src="<?= asset('js/pages/billing.js') ?>"></script><?php $this->stop(); ?>
