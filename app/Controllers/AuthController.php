<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Exceptions\ForbiddenException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\Support\RateLimiter;
use App\Services\AuthService;
use App\Services\SettingsService;

final class AuthController extends Controller
{
    public function __construct(private AuthService $auth, private Session $session, private RateLimiter $limiter, private SettingsService $settings)
    {
    }

    public function showLogin(Request $request): Response
    {
        return $this->view($request, 'auth.login', ['registrationEnabled' => (bool) $this->settings->get('auth.registration_enabled', true)]);
    }

    public function login(Request $request): Response
    {
        $data = $this->validate($request, ['email' => 'required|email|max:191', 'password' => 'required|string|max:200']);
        $key = 'login:' . $request->ip() . ':' . mb_strtolower($data['email']);
        if ($this->limiter->tooManyAttempts($key, (int) config('app.auth.login_max_attempts', 10))) {
            throw ValidationException::withMessage('email', 'Too many login attempts. Try again in ' . ceil($this->limiter->availableIn($key) / 60) . ' minute(s).');
        }
        $this->limiter->hit($key, (int) config('app.auth.login_decay_seconds', 900));
        $user = $this->auth->attempt($data['email'], $data['password'], $request->ip());
        $this->limiter->clear($key);
        $this->auth->login($user);
        if ($request->wantsJson()) {
            return $this->json(['user' => ['uuid' => $user['uuid'], 'name' => $user['name'], 'email' => $user['email']]]);
        }
        $intended = (string) $this->session->pull('intended', '/dashboard');
        return Response::redirect(str_starts_with($intended, '/') && !str_starts_with($intended, '//') ? $intended : '/dashboard');
    }

    public function showRegister(Request $request): Response
    {
        if (!$this->settings->get('auth.registration_enabled', true)) {
            throw new ForbiddenException('Registration is currently closed.');
        }
        return $this->view($request, 'auth.register');
    }

    public function register(Request $request): Response
    {
        if (!$this->settings->get('auth.registration_enabled', true)) {
            throw new ForbiddenException('Registration is currently closed.');
        }
        $data = $this->validate($request, [
            'name' => 'required|string|min:2|max:120',
            'email' => 'required|email|max:191',
            'password' => 'required|string|min:10|max:200|confirmed',
        ]);
        $key = 'register:' . $request->ip();
        if ($this->limiter->hit($key, 3600) > 10) {
            throw ValidationException::withMessage('email', 'Too many registrations from this network. Try again later.');
        }
        $user = $this->auth->register($data['name'], $data['email'], $data['password']);
        $this->auth->login($user);
        $intended = (string) $this->session->pull('intended', '/dashboard');
        return $request->wantsJson() ? $this->json(['user' => ['uuid' => $user['uuid']]], 201) : Response::redirect(str_starts_with($intended, '/') && !str_starts_with($intended, '//') ? $intended : '/dashboard');
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout($request->attribute('user'));
        return $request->wantsJson() ? Response::noContent() : Response::redirect('/login');
    }

    public function me(Request $request): Response
    {
        $u = $this->user($request);
        $ws = $this->workspace($request);
        return $this->json(['user' => ['uuid' => $u['uuid'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role_slug']], 'workspace' => ['uuid' => $ws['uuid'], 'name' => $ws['name'], 'role' => $ws['role']]]);
    }

    public function createToken(Request $request): Response
    {
        $data = $this->validate($request, ['name' => 'required|string|max:100']);
        return $this->json($this->auth->createApiToken((int) $this->user($request)['id'], $data['name']), 201);
    }
}
