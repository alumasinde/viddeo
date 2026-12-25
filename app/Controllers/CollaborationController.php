<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Services\CollaborationService;
use App\Services\ProjectService;

/** In-editor sharing, collaborators, comments and activity (JSON API). */
final class CollaborationController extends Controller
{
    public function __construct(private CollaborationService $collab, private ProjectService $projects)
    {
    }

    private function project(Request $request, string $minimum = 'viewer'): array
    {
        return $this->projects->findForUser((string) $request->route('uuid'), $this->user($request), $minimum);
    }

    public function sharing(Request $request): Response
    {
        return $this->json(['data' => $this->collab->sharing($this->project($request)) + ['can_manage' => in_array($this->project($request)['access'], ['owner', 'editor'], true)]]);
    }

    public function setVisibility(Request $request): Response
    {
        $data = $this->validate($request, ['visibility' => 'required|in:private,workspace,public']);
        $this->collab->setVisibility($this->project($request), $this->user($request), $data['visibility']);
        return $this->json(['ok' => true]);
    }

    public function createLink(Request $request): Response
    {
        $data = $this->validate($request, ['permission' => 'required|in:view,comment,duplicate', 'expires_days' => 'nullable|int|min:1|max:365', 'password' => 'nullable|string|min:4|max:100']);
        return $this->json(['data' => $this->collab->createLink($this->project($request), $this->user($request), $data['permission'], isset($data['expires_days']) ? (int) $data['expires_days'] : null, $data['password'] ?? null)], 201);
    }

    public function revokeLink(Request $request): Response
    {
        $this->collab->revokeLink($this->project($request), $this->user($request), (string) $request->route('link'));
        return $this->json(['ok' => true]);
    }

    public function addCollaborator(Request $request): Response
    {
        $data = $this->validate($request, ['email' => 'required|email', 'role' => 'required|in:viewer,commenter,editor']);
        return $this->json(['data' => $this->collab->addCollaborator($this->project($request), $this->user($request), $data['email'], $data['role'])], 201);
    }

    public function removeCollaborator(Request $request): Response
    {
        $this->collab->removeCollaborator($this->project($request), $this->user($request), (string) $request->route('user'));
        return $this->json(['ok' => true]);
    }

    public function comments(Request $request): Response
    {
        return $this->json(['data' => $this->collab->comments($this->project($request))]);
    }

    public function addComment(Request $request): Response
    {
        $body = $request->json();
        $data = \App\Validators\Validator::validate($body, ['body' => 'required|string|max:5000', 'parent' => 'nullable|string|max:36', 'page_key' => 'nullable|string|max:40', 'element_key' => 'nullable|string|max:40', 'time_ms' => 'nullable|int|min:0']);
        $data['anchor'] = is_array($body['anchor'] ?? null) ? $body['anchor'] : null;
        return $this->json(['data' => $this->collab->addComment($this->project($request), $this->user($request), $data['body'], $data)], 201);
    }

    public function updateComment(Request $request): Response
    {
        $data = $this->validate($request, ['resolved' => 'required|bool']);
        $this->collab->resolveComment($this->project($request), $this->user($request), (string) $request->route('comment'), (bool) $data['resolved']);
        return $this->json(['ok' => true]);
    }

    public function deleteComment(Request $request): Response
    {
        $this->collab->deleteComment($this->project($request), $this->user($request), (string) $request->route('comment'));
        return $this->json(['ok' => true]);
    }

    public function activity(Request $request): Response
    {
        return $this->json(['data' => $this->collab->activityFeed($this->project($request))]);
    }
}
