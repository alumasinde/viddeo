<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Exceptions\ForbiddenException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Services\Ai\AiService;
use App\Services\Ai\AiTasks;
use App\Services\Ai\ContentBuilder;
use App\Services\Ai\ProviderRegistry;
use App\Services\AuthorizationService;
use App\Services\ProjectService;
use App\Services\Templates\BrandKitService;

final class AiController extends Controller
{
    private const VIDEO_TASKS = ['storyboard', 'campaign', 'script'];
    private const DESIGN_TASKS = ['campaign', 'copy', 'headline', 'product_description', 'cta'];

    public function __construct(private AiService $ai, private ProviderRegistry $providers, private ProjectService $projects, private BrandKitService $kits, private AuthorizationService $authz)
    {
    }

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $ws = (int) $this->workspace($request)['id'];
        return $this->view($request, 'ai.index', [
            'title' => 'AI assistant', 'tasks' => AiTasks::catalog(), 'usage' => $this->ai->usage($ws), 'availability' => $this->providers->availability(),
            'kits' => $this->kits->listForWorkspace($user, $ws), 'history' => $this->ai->history($user, $ws),
            'canManage' => in_array($this->authz->workspaceRole((int) $user['id'], $ws), ['owner', 'admin'], true),
            'workspaceUuid' => $this->workspace($request)['uuid'],
        ]);
    }

    public function tasks(Request $request): Response
    {
        $ws = (int) $this->workspace($request)['id'];
        return $this->json(['data' => ['tasks' => AiTasks::catalog(), 'availability' => $this->providers->availability(), 'usage' => $this->ai->usage($ws)]]);
    }

    private function context(Request $request, array $user, array $data): array
    {
        $ctx = array_intersect_key($data, array_flip(['tone', 'platform', 'audience', 'language', 'duration_s', 'canvas']));
        $ctx = array_map(fn ($v) => mb_substr(trim((string) $v), 0, 120), array_filter($ctx, fn ($v) => is_scalar($v) && $v !== ''));
        if (!empty($data['brand_kit'])) {
            $k = $this->kits->present($this->kits->findForUser((string) $data['brand_kit'], $user));
            $ctx['brand'] = array_filter(['business_name' => $k['business_name'] ?? $k['name'], 'tagline' => $k['tagline'] ?? null, 'website' => $k['website'] ?? null,
                'phone' => $k['contact']['phone'] ?? null, 'email' => $k['contact']['email'] ?? null]);
        }
        return $ctx;
    }

    public function generate(Request $request): Response
    {
        $user = $this->user($request);
        $data = $this->validate($request, ['task' => 'required|string|max:40', 'prompt' => 'required|string|max:4000', 'brand_kit' => 'nullable|uuid', 'project' => 'nullable|uuid',
            'tone' => 'nullable|string|max:60', 'platform' => 'nullable|string|max:60', 'audience' => 'nullable|string|max:120', 'language' => 'nullable|string|max:40',
            'duration_s' => 'nullable|int|between:3,600', 'canvas' => 'nullable|string|max:40']);
        $ws = (int) $this->workspace($request)['id'];
        $projectId = null;
        if (!empty($data['project'])) {
            $project = $this->projects->findForUser($data['project'], $user, 'editor');
            $ws = (int) $project['workspace_id'];
            $projectId = (int) $project['id'];
        }
        return $this->json(['data' => $this->ai->generate($user, $ws, $data['task'], $data['prompt'], $this->context($request, $user, $data), $projectId)], 201);
    }

    public function media(Request $request): Response
    {
        $user = $this->user($request);
        $data = $this->validate($request, ['kind' => 'required|in:image,voice,captions', 'prompt' => 'nullable|string|max:4000', 'voice' => 'nullable|string|max:20',
            'size' => 'nullable|string|max:20', 'media' => 'nullable|uuid', 'language' => 'nullable|string|max:5', 'project' => 'nullable|uuid']);
        $ws = (int) $this->workspace($request)['id'];
        $projectId = null;
        if (!empty($data['project'])) {
            $project = $this->projects->findForUser($data['project'], $user, 'editor');
            $ws = (int) $project['workspace_id'];
            $projectId = (int) $project['id'];
        }
        return $this->json(['data' => $this->ai->queueMedia($user, $ws, $data['kind'], $data, $projectId)], 202);
    }

    public function history(Request $request): Response
    {
        $user = $this->user($request);
        return $this->json(['data' => $this->ai->history($user, (int) $this->workspace($request)['id'], max(1, (int) $request->query('page', 1)), $request->query('task'))]);
    }

    public function show(Request $request): Response
    {
        return $this->json(['data' => $this->ai->present($this->ai->find((string) $request->route('uuid'), $this->user($request)))]);
    }

    /** Builds an editable video or design project from (optionally user-edited) AI output. */
    public function createProject(Request $request): Response
    {
        $user = $this->user($request);
        $data = $this->validate($request, ['request' => 'required|uuid', 'format' => 'required|string|max:40', 'brand_kit' => 'nullable|uuid', 'title' => 'nullable|string|max:200', 'output' => 'nullable|array']);
        $req = $this->ai->present($this->ai->find($data['request'], $user));
        if ($req['status'] !== 'completed' || $req['capability'] !== 'text') {
            throw ValidationException::withMessage('request', 'That AI result cannot be turned into a project.');
        }
        $output = $req['output'];
        if (!empty($data['output'])) {
            try {
                $output = AiTasks::normalize($req['task'], $data['output']);
            } catch (\Throwable) {
                throw ValidationException::withMessage('output', 'The edited content is incomplete.');
            }
        }
        $preset = (array) (config('editor.presets', [])[$data['format']] ?? []);
        if ($preset === []) {
            throw ValidationException::withMessage('format', 'Unknown format.');
        }
        [, , $w, $h, $type] = $preset;
        $isVideo = $type === 'video';
        if (!in_array($req['task'], $isVideo ? self::VIDEO_TASKS : self::DESIGN_TASKS, true)) {
            throw ValidationException::withMessage('format', $isVideo ? 'Only storyboards, campaigns and scripts can become videos.' : 'This result cannot become a design.');
        }
        $ws = (int) $this->workspace($request)['id'];
        $kit = null;
        $palette = [];
        $fonts = ['Inter', 'Inter'];
        if (!empty($data['brand_kit'])) {
            $kit = $this->kits->findForUser($data['brand_kit'], $user);
            $p = $this->kits->present($kit);
            $palette = array_merge($p['colors']['secondary'] ?? [], $p['colors']['primary'] ?? []);
            $fonts = [$p['fonts']['heading']['family'] ?? 'Inter', $p['fonts']['body']['family'] ?? ($p['fonts']['heading']['family'] ?? 'Inter')];
        }
        $builder = new ContentBuilder();
        if ($isVideo) {
            $scenes = $output['scenes'] ?? array_map(fn ($l) => ['title' => $l['speaker'], 'on_screen_text' => '', 'voiceover' => $l['line'], 'duration_s' => $l['duration_s'], 'transition' => 'fade'], $output['lines'] ?? []);
            $doc = $builder->videoFromScenes($scenes, $w, $h, $palette, $fonts[0]);
        } else {
            $copy = [
                'headline' => $output['headline'] ?? ($output['headlines'][0] ?? ($output['short'] ?? '')),
                'body' => $output['body'] ?? ($output['supporting_text'] ?? ($output['long'] ?? '')),
                'cta' => $output['ctas'][0] ?? 'Learn more',
            ];
            if ($req['task'] === 'cta') {
                $copy['headline'] = $req['prompt'];
            }
            $doc = $builder->designFromCopy($copy, $w, $h, $palette, $fonts[0], $fonts[1], $kit ? '{{brand.name}}' : '');
        }
        if ($kit !== null) {
            $doc = $this->kits->apply($doc, $kit);
        }
        $title = trim((string) ($data['title'] ?? '')) ?: mb_substr((string) ($output['title'] ?? $output['headline'] ?? $req['prompt']), 0, 120);
        $project = $this->projects->create($user, $ws, $type, $title, $data['format'], null, null, $doc);
        return $this->json(['data' => ['uuid' => $project['uuid'], 'url' => '/projects/' . $project['uuid'] . '/edit']], 201);
    }

    private function requireAdmin(array $user): void
    {
        if (!$this->authz->userHasPermission($user, 'ai.manage')) {
            throw new ForbiddenException();
        }
    }

    public function providers(Request $request): Response
    {
        $this->requireAdmin($this->user($request));
        return $this->json(['data' => array_map([$this->providers, 'present'], $this->providers->all())]);
    }

    public function updateProvider(Request $request): Response
    {
        $user = $this->user($request);
        $this->requireAdmin($user);
        $in = array_intersect_key($request->json() + $request->all(), array_flip(['name', 'driver', 'capabilities', 'api_key', 'base_url', 'enabled', 'priority', 'models']));
        $res = $this->providers->configure((string) $request->route('slug'), $in);
        app(\App\Services\AuditLogger::class)->log('ai.provider.updated', (int) $user['id'], 'ai_provider', null, [], ['slug' => $res['slug'], 'fields' => array_keys(array_diff_key($in, ['api_key' => 1]))]);
        return $this->json(['data' => $res]);
    }
}
