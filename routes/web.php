<?php

declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\AiController;
use App\Controllers\BillingController;
use App\Controllers\BrandKitController;
use App\Controllers\DashboardController;
use App\Controllers\ExportController;
use App\Controllers\MediaController;
use App\Controllers\ProjectController;
use App\Controllers\ShareController;
use App\Controllers\TeamController;
use App\Controllers\TemplateController;
use App\Controllers\WorkspaceController;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Router;

return function (Router $router): void {
    $router->get('/', fn (Request $r) => Response::redirect($r->attribute('user') ? '/dashboard' : '/login'));
    $router->group(['middleware' => ['throttle:120,1']], function (Router $r) {
        $r->post('/webhooks/mpesa/{token}', [BillingController::class, 'mpesaCallback']);
    });
    $router->get('/s/{token:[a-f0-9]+}', [ShareController::class, 'show']);
    $router->get('/s/{token:[a-f0-9]+}/thumbnail', [ShareController::class, 'thumbnail']);
    $router->get('/s/{token:[a-f0-9]+}/video', [ShareController::class, 'video']);
    $router->group(['middleware' => ['csrf', 'throttle:30,1']], function (Router $r) {
        $r->post('/s/{token:[a-f0-9]+}/unlock', [ShareController::class, 'unlock']);
    });
    $router->get('/invitations/{token:[a-f0-9]+}', [TeamController::class, 'showInvitation']);
    $router->get('/health', fn () => Response::json(['status' => 'ok', 'time' => gmdate('c')]));

    $router->group(['middleware' => ['guest', 'csrf']], function (Router $r) {
        $r->get('/login', [AuthController::class, 'showLogin'], 'login');
        $r->post('/login', [AuthController::class, 'login']);
        $r->get('/register', [AuthController::class, 'showRegister'], 'register');
        $r->post('/register', [AuthController::class, 'register']);
    });

    $router->group(['middleware' => ['auth', 'csrf']], function (Router $r) {
        $r->post('/logout', [AuthController::class, 'logout'], 'logout');
        $r->get('/dashboard', [DashboardController::class, 'index'], 'dashboard');
        $r->get('/projects', [ProjectController::class, 'index'], 'projects');
        $r->get('/projects/{uuid}/edit', [ProjectController::class, 'edit'], 'projects.edit');
        $r->get('/projects/{uuid}/thumbnail', [ProjectController::class, 'thumbnail']);
        $r->get('/media', [MediaController::class, 'index'], 'media');
        $r->get('/templates', [TemplateController::class, 'index'], 'templates');
        $r->get('/templates/{uuid}/thumbnail', [TemplateController::class, 'thumbnail']);
        $r->get('/brand-kits', [BrandKitController::class, 'index'], 'brand-kits');
        $r->get('/ai', [AiController::class, 'index'], 'ai');
        $r->get('/exports', [ExportController::class, 'index'], 'exports');
        $r->get('/billing', [BillingController::class, 'index'], 'billing');
        $r->get('/team', [TeamController::class, 'index'], 'team');
        $r->post('/s/{token:[a-f0-9]+}/comments', [ShareController::class, 'comment']);
        $r->post('/s/{token:[a-f0-9]+}/duplicate', [ShareController::class, 'duplicate']);
        $r->post('/invitations/{token:[a-f0-9]+}/accept', [TeamController::class, 'acceptInvitation']);
        $r->get('/exports/{uuid}/download', [ExportController::class, 'download'], 'exports.download');
        $r->get('/media/{uuid}/{variant:file|thumbnail|proxy|waveform}', [MediaController::class, 'file'], 'media.file');
        $r->post('/workspaces/{uuid}/switch', [WorkspaceController::class, 'switch']);
    });
};
