<?php $this->layout('layouts.auth', ['title' => 'Create account']); $old = $session->getFlash('old', []); ?>
<h1 class="text-2xl font-semibold">Create your account</h1>
<p class="mt-1 text-sm text-ink-500">Free forever plan. No card required.</p>
<div class="mt-6"><?= $this->partial('partials.form-errors', ['session' => $session]) ?></div>
<form method="post" action="/register" class="space-y-4">
  <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
  <div><label class="label" for="name">Full name</label><input class="input" id="name" name="name" value="<?= e($old['name'] ?? '') ?>" required minlength="2" maxlength="120" autocomplete="name"></div>
  <div><label class="label" for="email">Email</label><input class="input" id="email" type="email" name="email" value="<?= e($old['email'] ?? '') ?>" required autocomplete="email"></div>
  <div><label class="label" for="password">Password</label><input class="input" id="password" type="password" name="password" required minlength="10" autocomplete="new-password"><p class="mt-1 text-xs text-ink-400">At least 10 characters.</p></div>
  <div><label class="label" for="password_confirmation">Confirm password</label><input class="input" id="password_confirmation" type="password" name="password_confirmation" required minlength="10" autocomplete="new-password"></div>
  <button class="btn-primary w-full" type="submit">Create account</button>
</form>
<p class="mt-6 text-center text-sm text-ink-500">Already have an account? <a class="font-medium text-brand-600 hover:underline" href="/login">Sign in</a></p>
