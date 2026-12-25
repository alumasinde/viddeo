<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database\Database;
use App\Core\Exceptions\ForbiddenException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Http\FileResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\Session;
use App\Core\Storage\StorageManager;
use App\Services\CollaborationService;
use App\Services\ProjectService;

/** Public share links: /s/{token}. Password-protected links unlock per session. */
final class ShareController extends Controller
{
    public function __construct(private CollaborationService $collab, private Session $session)
    {
    }

    private function resolve(Request $request, bool $requireUnlocked = true): array
    {
        [$link, $project] = $this->collab->resolveLink((string) $request->route('token'));
        if ($requireUnlocked && $link['password_hash'] !== null && !in_array((int) $link['id'], (array) $this->session->get('share_unlocked', []), true)) {
            throw new ForbiddenException('This link is password protected.');
        }
        return [$link, $project];
    }

    public function show(Request $request): Response
    {
        [$link, $project] = $this->resolve($request, false);
        $token = (string) $request->route('token');
        $locked = $link['password_hash'] !== null && !in_array((int) $link['id'], (array) $this->session->get('share_unlocked', []), true);
        if (!$locked) {
            $this->collab->recordView($link);
        }
        $video = $locked ? null : $this->latestVideo((int) $project['id']);
        return $this->view($request, 'share.show', [
            'link' => $link, 'project' => $project, 'token' => $token, 'locked' => $locked, 'video' => $video, 'viewer' => $request->attribute('user'),
            'comments' => !$locked && $link['permission'] === 'comment' ? $this->collab->comments($project) : [],
        ]);
    }

    public function unlock(Request $request): Response
    {
        [$link] = $this->resolve($request, false);
        $password = (string) $request->input('password', '');
        if ($link['password_hash'] === null || !password_verify($password, $link['password_hash'])) {
            $this->session->flash('error', 'Wrong password.');
        } else {
            $this->session->put('share_unlocked', array_values(array_unique([...(array) $this->session->get('share_unlocked', []), (int) $link['id']])));
        }
        return Response::redirect('/s/' . $request->route('token'));
    }

    public function thumbnail(Request $request): Response
    {
        [, $project] = $this->resolve($request);
        $disk = app(StorageManager::class)->disk('previews');
        if (!$project['thumbnail_path'] || !$disk->exists($project['thumbnail_path'])) {
            throw new NotFoundException();
        }
        return new FileResponse($disk->localPath($project['thumbnail_path']), 'image/' . (pathinfo($project['thumbnail_path'], PATHINFO_EXTENSION) === 'jpg' ? 'jpeg' : pathinfo($project['thumbnail_path'], PATHINFO_EXTENSION)), null, $request, false);
    }

    public function video(Request $request): Response
    {
        [, $project] = $this->resolve($request);
        $export = $this->latestVideo((int) $project['id']);
        $path = $export ? app(StorageManager::class)->disk((string) $export['output_disk'])->localPath((string) $export['output_path']) : null;
        if ($path === null || !is_file($path)) {
            throw new NotFoundException();
        }
        return new FileResponse($path, $export['format'] === 'webm' ? 'video/webm' : 'video/mp4', null, $request);
    }

    public function comment(Request $request): Response
    {
        [$link, $project] = $this->resolve($request);
        if ($link['permission'] !== 'comment') {
            throw new ForbiddenException('This link does not allow comments.');
        }
        $this->collab->addComment($project, $this->user($request), (string) $request->input('body', ''));
        return Response::redirect('/s/' . $request->route('token') . '#comments');
    }

    public function duplicate(Request $request): Response
    {
        [$link, $project] = $this->resolve($request);
        if ($link['permission'] !== 'duplicate') {
            throw new ForbiddenException('This link does not allow copying.');
        }
        $copy = app(ProjectService::class)->duplicate($project, $this->user($request), (int) $this->workspace($request)['id']);
        return Response::redirect('/projects/' . $copy['uuid'] . '/edit');
    }

    private function latestVideo(int $projectId): ?array
    {
        return app(Database::class)->fetch("SELECT * FROM exports WHERE project_id = ? AND status = 'completed' AND format IN ('mp4','webm') ORDER BY id DESC LIMIT 1", [$projectId]);
    }
}
