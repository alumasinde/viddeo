<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Exceptions\AuthenticationException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\View;
use App\Services\EntitlementService;
use App\Services\NotificationService;
use App\Services\WorkspaceService;
use App\Validators\Validator;

abstract class Controller
{
    protected function user(Request $request): array
    {
        $user = $request->attribute('user');
        if ($user === null) {
            throw new AuthenticationException();
        }
        return $user;
    }

    protected function workspace(Request $request): array
    {
        $ws = $request->attribute('workspace');
        if ($ws === null) {
            $ws = app(WorkspaceService::class)->current($this->user($request));
            $request->setAttribute('workspace', $ws);
        }
        return $ws;
    }

    protected function view(Request $request, string $template, array $data = []): Response
    {
        $user = $request->attribute('user');
        if ($user !== null) {
            $ws = $this->workspace($request);
            $data += [
                'workspace' => $ws,
                'workspaces' => app(WorkspaceService::class)->forUser((int) $user['id']),
                'unreadNotifications' => app(NotificationService::class)->unreadCount((int) $user['id']),
                'plan' => app(EntitlementService::class)->plan((int) $ws['id']),
                'aiOn' => app(\App\Services\Ai\AiService::class)->switchedOn((int) $ws['id']),
                'aiAvailable' => app(\App\Services\Ai\AiService::class)->available((int) $ws['id']),
                'wsRole' => app(\App\Services\AuthorizationService::class)->workspaceRole((int) $user['id'], (int) $ws['id']),
            ];
        }
        return Response::html(app(View::class)->render($template, $data));
    }

    protected function validate(Request $request, array $rules): array
    {
        $input = $request->wantsJson() || str_contains((string) $request->header('Content-Type', ''), 'json') ? $request->json() + $request->all() : $request->all();
        return Validator::validate($input, $rules);
    }

    protected function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status);
    }
}
