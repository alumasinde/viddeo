<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Services\TeamService;

final class TeamController extends Controller
{
    public function __construct(private TeamService $team)
    {
    }

    public function index(Request $request): Response
    {
        $ws = (int) $this->workspace($request)['id'];
        return $this->view($request, 'team.index', ['members' => $this->team->members($ws), 'invitations' => $this->team->invitations($ws), 'me' => $this->user($request)]);
    }

    public function invite(Request $request): Response
    {
        $data = $this->validate($request, ['email' => 'required|email', 'role' => 'required|in:admin,editor,viewer']);
        return $this->json(['data' => $this->team->invite($this->user($request), (int) $this->workspace($request)['id'], $data['email'], $data['role'])], 201);
    }

    public function revoke(Request $request): Response
    {
        $this->team->revokeInvitation($this->user($request), (int) $this->workspace($request)['id'], (int) $request->route('id'));
        return $this->json(['ok' => true]);
    }

    public function updateMember(Request $request): Response
    {
        $data = $this->validate($request, ['role' => 'required|in:admin,editor,viewer']);
        $this->team->changeRole($this->user($request), (int) $this->workspace($request)['id'], (string) $request->route('uuid'), $data['role']);
        return $this->json(['ok' => true]);
    }

    public function removeMember(Request $request): Response
    {
        $this->team->remove($this->user($request), (int) $this->workspace($request)['id'], (string) $request->route('uuid'));
        return $this->json(['ok' => true]);
    }

    public function createWorkspace(Request $request): Response
    {
        $data = $this->validate($request, ['name' => 'required|string|min:2|max:120']);
        $ws = $this->team->createWorkspace($this->user($request), (int) $this->workspace($request)['id'], $data['name']);
        return $this->json(['data' => ['uuid' => $ws['uuid'], 'name' => $ws['name']]], 201);
    }

    /** Invitation link: guests are sent to sign in or register first, then come back here. */
    public function showInvitation(Request $request): Response
    {
        $token = (string) $request->route('token');
        $inv = $this->team->findInvitation($token);
        $user = $request->attribute('user');
        if ($user === null) {
            app(\App\Core\Http\Session::class)->put('intended', $request->path());
        }
        return $this->view($request, 'team.invitation', ['inv' => $inv, 'token' => $token, 'user' => $user]);
    }

    public function acceptInvitation(Request $request): Response
    {
        $this->team->accept($this->user($request), (string) $request->route('token'));
        return Response::redirect('/team');
    }
}
