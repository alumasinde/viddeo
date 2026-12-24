<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Services\NotificationService;

final class NotificationController extends Controller
{
    public function __construct(private NotificationService $notifications)
    {
    }

    public function index(Request $request): Response
    {
        $uid = (int) $this->user($request)['id'];
        return $this->json(['data' => $this->notifications->forUser($uid, 30), 'unread' => $this->notifications->unreadCount($uid)]);
    }

    public function markRead(Request $request): Response
    {
        $uuid = $request->json()['uuid'] ?? null;
        $this->notifications->markRead((int) $this->user($request)['id'], is_string($uuid) ? $uuid : null);
        return Response::noContent();
    }
}
