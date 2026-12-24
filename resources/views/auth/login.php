<?php $this->layout('layouts.auth', ['title' => 'Sign in']); $old = $session->getFlash('old', []); ?>
<h1 class="text-2xl font-semibold">Welcome back</h1>
<p class="mt-1 text-sm text-ink-500">Sign in to continue creating.</p>
<div class="mt-6"><?= $this->partial('partials.form-errors', ['session' => $session]) ?></div>
<form method="post" action="/login" class="space-y-4">
  <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
  <div><label class="label" for="email">Email</label><input class="input" id="email" type="email" name="email" value="<?= e($old['email'] ?? '') ?>" required autofocus autocomplete="email"></div>
  <div><label class="label" for="password">Password</label><input class="input" id="password" type="password" name="password" required autocomplete="current-password"></div>
  <button class="btn-primary w-full" type="submit">Sign in</button>
</form>
<?php if ($registrationEnabled): ?><p class="mt-6 text-center text-sm text-ink-500">New here? <a class="font-medium text-brand-600 hover:underline" href="/register">Create an account</a></p><?php endif; ?>
