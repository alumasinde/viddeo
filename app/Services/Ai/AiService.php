<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\Database\Database;
use App\Core\Exceptions\HttpException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\TooManyRequestsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Queue\Queue;
use App\Core\Storage\StorageManager;
use App\Core\Support\Logger;
use App\Core\Support\RateLimiter;
use App\Core\Support\Uuid;
use App\Jobs\AiMediaJob;
use App\Services\AuthorizationService;
use App\Services\EntitlementService;
use App\Services\Media\MediaService;

/**
 * Provider-agnostic AI layer: entitlement + rate checks, prompt building, provider fallback,
 * output normalisation and request logging (ai_requests + usage_records).
 */
class AiService
{
    public const MEDIA_KINDS = ['image', 'voice', 'captions'];
    public const PER_MINUTE = 20;

    public function __construct(
        private Database $db,
        private ProviderRegistry $providers,
        private EntitlementService $entitlements,
        private AuthorizationService $authz,
        private RateLimiter $limiter,
        private Queue $queue,
        private Logger $logger,
    ) {
    }

    /** AI is on for a workspace when the platform flag is on and the workspace has not turned it off. */
    public function switchedOn(int $workspaceId): bool
    {
        if (!app(\App\Services\SettingsService::class)->flag('ai_assistant')) {
            return false;
        }
        $settings = json_decode((string) $this->db->fetchValue('SELECT settings FROM workspaces WHERE id = ?', [$workspaceId]), true);
        return ($settings['ai_enabled'] ?? true) !== false;
    }

    /** Switched on and included in the workspace's plan: AI controls are shown in the editors. */
    public function available(int $workspaceId): bool
    {
        return $this->switchedOn($workspaceId) && $this->entitlements->enabled($workspaceId, 'ai.enabled');
    }

    public function guard(array $user, int $workspaceId): void
    {
        if (!$this->switchedOn($workspaceId)) {
            throw new \App\Core\Exceptions\ForbiddenException('AI tools are turned off for this workspace.');
        }
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'editor');
        $this->entitlements->requireEnabled($workspaceId, 'ai.enabled', 'The AI creative assistant is not included in your plan. Upgrade to use it.');
        $used = $this->entitlements->usedThisPeriod($workspaceId, 'ai.requests');
        $this->entitlements->requireWithin($workspaceId, 'ai.monthly_requests', $used, 1, 'You have used all of your AI requests for this month.');
        $key = 'ai:user:' . $user['id'];
        if ($this->limiter->tooManyAttempts($key, self::PER_MINUTE)) {
            throw new TooManyRequestsException($this->limiter->availableIn($key), 'Too many AI requests. Please wait a moment.');
        }
        $this->limiter->hit($key, 60);
    }

    public function usage(int $workspaceId): array
    {
        return ['used' => $this->entitlements->usedThisPeriod($workspaceId, 'ai.requests'), 'limit' => $this->entitlements->value($workspaceId, 'ai.monthly_requests'),
            'enabled' => $this->entitlements->enabled($workspaceId, 'ai.enabled')];
    }

    /** Synchronous text generation (seconds, not minutes) with provider fallback. */
    public function generate(array $user, int $workspaceId, string $task, string $prompt, array $context = [], ?int $projectId = null): array
    {
        if (!AiTasks::exists($task)) {
            throw ValidationException::withMessage('task', 'Unknown AI task.');
        }
        $prompt = trim($prompt);
        if (mb_strlen($prompt) < 3 || mb_strlen($prompt) > 4000) {
            throw ValidationException::withMessage('prompt', 'Describe what you need in 3 to 4000 characters.');
        }
        $this->guard($user, $workspaceId);
        $candidates = $this->providers->candidates('text');
        if ($candidates === []) {
            throw new HttpException(503, 'No AI text provider is configured. Ask an administrator to connect one.');
        }
        $id = $this->db->insert('ai_requests', [
            'uuid' => Uuid::v7(), 'user_id' => $user['id'], 'workspace_id' => $workspaceId, 'project_id' => $projectId, 'capability' => 'text', 'task' => $task,
            'input' => ['prompt' => $prompt, 'context' => $context], 'status' => 'pending', 'created_at' => now(),
        ]);
        $system = AiTasks::systemPrompt($task);
        $userPrompt = AiTasks::userPrompt($prompt, $context);
        $errors = [];
        foreach ($candidates as [$row, $driver]) {
            $started = microtime(true);
            try {
                $res = $driver->text($system, $userPrompt, ['task' => $task, 'brief' => $prompt, 'brand' => $context['brand'] ?? [], 'duration_s' => $context['duration_s'] ?? 0, 'max_tokens' => AiTasks::TASKS[$task]['tokens']]);
                $output = AiTasks::normalize($task, AiTasks::decode($res['content']));
                $this->db->update('ai_requests', [
                    'provider_id' => $row['id'], 'model' => mb_substr((string) $res['model'], 0, 100), 'output' => $output, 'status' => 'completed',
                    'tokens_in' => $res['tokens_in'], 'tokens_out' => $res['tokens_out'], 'latency_ms' => (int) round((microtime(true) - $started) * 1000),
                    'error_message' => null, 'completed_at' => now(),
                ], ['id' => $id]);
                $this->entitlements->record($workspaceId, (int) $user['id'], 'ai.requests', 1, 'ai_request', $id);
                return $this->present($this->row($id));
            } catch (AiProviderException $e) {
                $errors[] = $row['slug'] . ': ' . $e->getMessage();
                $this->logger->warning('AI provider failed', ['provider' => $row['slug'], 'task' => $task, 'error' => $e->getMessage()]);
            }
        }
        $this->db->update('ai_requests', ['status' => 'failed', 'error_message' => mb_substr(implode(' | ', $errors), 0, 1000), 'completed_at' => now()], ['id' => $id]);
        throw new HttpException(502, 'The AI assistant could not complete this request. Please try again.');
    }

    /** Queues image / voice generation or transcription; results land in the media library or the request output. */
    public function queueMedia(array $user, int $workspaceId, string $kind, array $input, ?int $projectId = null): array
    {
        if (!in_array($kind, self::MEDIA_KINDS, true)) {
            throw ValidationException::withMessage('kind', 'Unknown AI media type.');
        }
        if ($kind === 'captions') {
            $asset = $this->db->fetch("SELECT id, uuid, kind FROM media_assets WHERE uuid = ? AND workspace_id = ? AND deleted_at IS NULL AND status = 'ready'", [(string) ($input['media'] ?? ''), $workspaceId]);
            if ($asset === null || !in_array($asset['kind'], ['video', 'audio'], true)) {
                throw ValidationException::withMessage('media', 'Choose a ready video or audio file from this workspace.');
            }
            $input = ['media' => $asset['uuid'], 'language' => preg_match('/^[a-z]{2}$/', (string) ($input['language'] ?? '')) ? $input['language'] : null];
        } else {
            $text = trim((string) ($input['prompt'] ?? ''));
            if (mb_strlen($text) < 3 || mb_strlen($text) > 4000) {
                throw ValidationException::withMessage('prompt', 'Enter between 3 and 4000 characters.');
            }
            $input = ['prompt' => $text, 'voice' => (string) ($input['voice'] ?? ''), 'size' => in_array($input['size'] ?? '', ['1024x1024', '1024x1536', '1536x1024'], true) ? $input['size'] : '1024x1024'];
        }
        $this->guard($user, $workspaceId);
        if ($this->providers->candidates($kind) === []) {
            $label = ['image' => 'image generation', 'voice' => 'text-to-speech', 'captions' => 'speech-to-text'][$kind];
            throw new HttpException(503, "No AI provider for {$label} is configured. Ask an administrator to connect one under AI providers.");
        }
        $id = $this->db->insert('ai_requests', [
            'uuid' => Uuid::v7(), 'user_id' => $user['id'], 'workspace_id' => $workspaceId, 'project_id' => $projectId, 'capability' => $kind, 'task' => $kind,
            'input' => $input, 'status' => 'pending', 'created_at' => now(),
        ]);
        $this->entitlements->record($workspaceId, (int) $user['id'], 'ai.requests', 1, 'ai_request', $id);
        $this->queue->push(AiMediaJob::class, ['ai_request_id' => $id], 'ai', 0, 60, 2);
        return $this->present($this->row($id));
    }

    /** Executed by AiMediaJob inside a worker. */
    public function runMedia(int $id): void
    {
        $req = $this->row($id);
        if ($req === null || $req['status'] !== 'pending') {
            return;
        }
        $user = $this->db->fetch('SELECT * FROM users WHERE id = ?', [$req['user_id']]);
        $input = json_decode((string) $req['input'], true);
        $kind = $req['capability'];
        $errors = [];
        foreach ($this->providers->candidates($kind) as [$row, $driver]) {
            $started = microtime(true);
            try {
                if ($kind === 'captions') {
                    $asset = $this->db->fetch('SELECT * FROM media_assets WHERE uuid = ? AND workspace_id = ?', [$input['media'], $req['workspace_id']]);
                    if ($asset === null) {
                        throw new NotFoundException('Media not found.');
                    }
                    $file = app(StorageManager::class)->disk($asset['storage_disk'])->localPath($asset['storage_path']);
                    $res = $driver->transcribe($file, ['language' => $input['language'] ?? null]);
                    $output = ['cues' => AiTasks::cues($res['cues']), 'media' => $asset['uuid']];
                } else {
                    $res = $kind === 'image' ? $driver->image($input['prompt'], ['size' => $input['size']]) : $driver->voice($input['prompt'], ['voice' => $input['voice']]);
                    $ext = $res['mime'] === 'audio/mpeg' ? 'mp3' : 'png';
                    $tmp = tempnam(sys_get_temp_dir(), 'ai_') . '.' . $ext;
                    file_put_contents($tmp, $res['bytes']);
                    $name = mb_substr(preg_replace('/[^\p{L}\p{N} _-]/u', '', $input['prompt']), 0, 60) ?: 'AI ' . $kind;
                    $asset = app(MediaService::class)->ingest($user, (int) $req['workspace_id'], $tmp, ($kind === 'voice' ? 'Voiceover - ' : 'AI - ') . $name . '.' . $ext, null, 'ai');
                    $output = ['media' => $asset['uuid']];
                }
                $this->db->update('ai_requests', ['provider_id' => $row['id'], 'model' => mb_substr((string) $res['model'], 0, 100), 'output' => $output, 'status' => 'completed',
                    'latency_ms' => (int) round((microtime(true) - $started) * 1000), 'error_message' => null, 'completed_at' => now()], ['id' => $id]);
                return;
            } catch (AiProviderException $e) {
                $errors[] = $row['slug'] . ': ' . $e->getMessage();
            }
        }
        $this->markFailed($id, $errors !== [] ? implode(' | ', $errors) : 'No provider available.');
    }

    public function markFailed(int $id, string $error): void
    {
        $this->db->update('ai_requests', ['status' => 'failed', 'error_message' => mb_substr($error, 0, 1000), 'completed_at' => now()], ['id' => $id]);
    }

    public function find(string $uuid, array $user): array
    {
        $row = $this->db->fetch('SELECT r.*, p.name AS provider_name FROM ai_requests r LEFT JOIN ai_providers p ON p.id = r.provider_id WHERE r.uuid = ?', [$uuid]);
        if ($row === null || $this->authz->workspaceRole((int) $user['id'], (int) $row['workspace_id']) === null) {
            throw new NotFoundException('AI request not found.');
        }
        return $row;
    }

    public function history(array $user, int $workspaceId, int $page = 1, ?string $task = null): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'viewer');
        $params = [$workspaceId, $user['id']];
        $sql = "SELECT r.*, p.name AS provider_name FROM ai_requests r LEFT JOIN ai_providers p ON p.id = r.provider_id WHERE r.workspace_id = ? AND r.user_id = ?";
        if ($task !== null && $task !== '') {
            $sql .= ' AND r.task = ?';
            $params[] = $task;
        }
        $offset = max(0, ($page - 1) * 20);
        return array_map([$this, 'present'], $this->db->fetchAll($sql . " ORDER BY r.id DESC LIMIT 20 OFFSET {$offset}", $params));
    }

    private function row(int $id): ?array
    {
        return $this->db->fetch('SELECT r.*, p.name AS provider_name FROM ai_requests r LEFT JOIN ai_providers p ON p.id = r.provider_id WHERE r.id = ?', [$id]);
    }

    public function present(array $r): array
    {
        $input = is_string($r['input']) ? json_decode($r['input'], true) : $r['input'];
        return [
            'uuid' => $r['uuid'], 'task' => $r['task'], 'capability' => $r['capability'], 'status' => $r['status'],
            'prompt' => $input['prompt'] ?? null, 'output' => is_string($r['output'] ?? null) ? json_decode($r['output'], true) : ($r['output'] ?? null),
            'error' => $r['status'] === 'failed' ? 'The request failed. Please try again.' : null,
            'provider' => $r['provider_name'] ?? null, 'model' => $r['model'], 'created_at' => $r['created_at'], 'completed_at' => $r['completed_at'],
        ];
    }
}
