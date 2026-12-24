<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Exceptions\NotFoundException;
use App\Core\Http\FileResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Storage\StorageManager;
use App\Services\ProjectService;
use App\Services\Render\ExportService;

final class ExportController extends Controller
{
    public function __construct(private ExportService $exports, private ProjectService $projects, private StorageManager $storage)
    {
    }

    /** Web: export history. */
    public function index(Request $request): Response
    {
        $exports = $this->exports->listForUser($this->user($request), (int) $this->workspace($request)['id'], null, 100);
        return $this->view($request, 'exports.index', ['exports' => $exports, 'title' => 'Exports']);
    }

    public function apiIndex(Request $request): Response
    {
        $project = $request->query('project');
        return $this->json(['data' => $this->exports->listForUser($this->user($request), (int) $this->workspace($request)['id'], is_string($project) ? $project : null)]);
    }

    public function store(Request $request): Response
    {
        $user = $this->user($request);
        $project = $this->projects->findForUser((string) $request->route('uuid'), $user, 'editor');
        $data = $this->validate($request, [
            'format' => 'required|in:mp4,webm',
            'resolution' => 'required|int',
            'fps' => 'nullable|int',
            'quality' => 'nullable|in:draft,standard,high',
        ]);
        $export = $this->exports->createVideoExport($project, $user, $data);
        return $this->json(['data' => $this->exports->present($export)], 201);
    }

    public function show(Request $request): Response
    {
        $export = $this->exports->findForUser((string) $request->route('uuid'), $this->user($request));
        return $this->json(['data' => $this->exports->present($export)]);
    }

    public function cancel(Request $request): Response
    {
        $user = $this->user($request);
        $export = $this->exports->findForUser((string) $request->route('uuid'), $user);
        $this->exports->cancel($export, $user);
        return $this->json(['data' => $this->exports->present($this->exports->find($export['uuid']))]);
    }

    public function retry(Request $request): Response
    {
        $user = $this->user($request);
        $export = $this->exports->findForUser((string) $request->route('uuid'), $user);
        return $this->json(['data' => $this->exports->present($this->exports->retry($export, $user))]);
    }

    public function download(Request $request): Response
    {
        $export = $this->exports->findForUser((string) $request->route('uuid'), $this->user($request));
        if ($export['status'] !== 'completed' || !$export['output_path']) {
            throw new NotFoundException('This export is not available.');
        }
        $path = $this->storage->disk((string) $export['output_disk'])->localPath((string) $export['output_path']);
        if (!is_file($path)) {
            throw new NotFoundException('This export has expired.');
        }
        $mime = $export['format'] === 'webm' ? 'video/webm' : 'video/mp4';
        if (!$request->query('inline')) {
            app(\App\Core\Database\Database::class)->query('UPDATE exports SET download_count = download_count + 1 WHERE id = ?', [$export['id']]);
        }
        return new FileResponse($path, $mime, $request->query('inline') ? null : (string) $export['file_name'], $request);
    }
}
