<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database\Database;
use App\Core\Exceptions\HttpException;
use App\Services\AuthService;
use App\Services\AuthorizationService;
use App\Services\CollaborationService;
use App\Services\ProjectService;
use App\Services\WorkspaceService;
use PHPUnit\Framework\TestCase;

final class CollaborationServiceTest extends TestCase
{
    private Database $db;
    private array $owner;
    private array $other;
    private array $project;

    protected function setUp(): void
    {
        $this->db = app(Database::class);
        $this->assertStringEndsWith('_test', (string) config('database.database'));
        $auth = app(AuthService::class);
        $this->owner = $auth->register('Owner', 'co-' . bin2hex(random_bytes(4)) . '@example.test', 'correct-horse-battery');
        $this->other = $auth->register('Other', 'cx-' . bin2hex(random_bytes(4)) . '@example.test', 'correct-horse-battery');
        $ws = (int) app(WorkspaceService::class)->current($this->owner)['id'];
        $p = app(ProjectService::class)->create($this->owner, $ws, 'design', 'Shared poster', 'instagram-post');
        $this->project = app(ProjectService::class)->findForUser($p['uuid'], $this->owner, 'editor');
    }

    protected function tearDown(): void
    {
        foreach ([$this->owner, $this->other] as $u) {
            $this->db->query('DELETE FROM projects WHERE owner_id = ?', [$u['id']]);
            $this->db->query('DELETE FROM workspaces WHERE owner_id = ?', [$u['id']]);
            $this->db->query('DELETE FROM users WHERE id = ?', [$u['id']]);
        }
    }

    private function httpStatus(callable $fn): int
    {
        try {
            $fn();
        } catch (HttpException $e) {
            return $e->status();
        }
        return 200;
    }

    public function testShareLinksResolveExpireAndRevoke(): void
    {
        $c = app(CollaborationService::class);
        $link = $c->createLink($this->project, $this->owner, 'comment', null, 'secret-pass');
        $token = basename($link['url']);
        [$row, $project] = $c->resolveLink($token);
        $this->assertSame($this->project['id'], $project['id']);
        $this->assertTrue(password_verify('secret-pass', $row['password_hash']));
        $this->assertSame($link['url'], $c->sharing($this->project)['links'][0]['url']);
        $c->revokeLink($this->project, $this->owner, $c->sharing($this->project)['links'][0]['uuid'] ?? '');
        $this->assertSame(404, $this->httpStatus(fn () => $c->resolveLink($token)));
        $exp = basename($c->createLink($this->project, $this->owner, 'view', 1, null)['url']);
        $this->db->query('UPDATE shared_links SET expires_at = ? WHERE project_id = ?', [gmdate('Y-m-d H:i:s', time() - 5), $this->project['id']]);
        $this->assertSame(404, $this->httpStatus(fn () => $c->resolveLink($exp)));
    }

    public function testCollaboratorGetsAccessAndCanComment(): void
    {
        $c = app(CollaborationService::class);
        $authz = app(AuthorizationService::class);
        $this->assertNull($authz->projectAccess((int) $this->other['id'], $this->project));
        $this->assertSame(403, $this->httpStatus(fn () => $c->createLink(array_replace($this->project, ['access' => 'viewer']), $this->other, 'view', null, null)));
        $c->addCollaborator($this->project, $this->owner, $this->other['email'], 'commenter');
        $this->assertSame('viewer', $authz->projectAccess((int) $this->other['id'], $this->project));
        $seen = app(ProjectService::class)->findForUser($this->project['uuid'], $this->other);
        $root = $c->addComment($seen, $this->other, 'Make the logo bigger', ['time_ms' => 1500, 'page_key' => 'p1']);
        $c->addComment($this->project, $this->owner, 'Done', ['parent' => $root['uuid']]);
        $list = $c->comments($this->project);
        $this->assertCount(2, $list);
        $this->assertSame(1500, (int) $list[0]['time_ms']);
        $this->assertSame($root['uuid'], $list[1]['parent_uuid']);
        $this->assertSame(403, $this->httpStatus(fn () => $c->deleteComment($seen, $this->other, $list[1]['uuid'])));
        $c->resolveComment($this->project, $this->owner, $root['uuid'], true);
        $this->assertNotNull($c->comments($this->project)[0]['resolved_at']);
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'project.comment'", [$this->owner['id']]));
        $this->assertNotEmpty($c->activityFeed($this->project));
        $this->assertCount(1, $c->sharedWithMe((int) $this->other['id']));
        $c->removeCollaborator($this->project, $this->other, $this->other['uuid']);
        $this->assertNull($authz->projectAccess((int) $this->other['id'], $this->project));
    }

    public function testUnknownCollaboratorEmailIsRejected(): void
    {
        $this->assertSame(422, $this->httpStatus(fn () => app(CollaborationService::class)->addCollaborator($this->project, $this->owner, 'nobody-here@example.test', 'viewer')));
    }
}
