<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database\Database;
use App\Core\Queue\Queue;
use PHPUnit\Framework\TestCase;

final class QueueTest extends TestCase
{
    private Database $db;
    private Queue $queue;

    protected function setUp(): void
    {
        $this->db = app(Database::class);
        $this->assertStringEndsWith('_test', (string) config('database.database'));
        $this->db->query("DELETE FROM jobs");
        $this->queue = new Queue($this->db);
    }

    public function testPushReserveComplete(): void
    {
        $id = $this->queue->push('Tests\\Fake', ['a' => 1], 'cleanup');
        $job = $this->queue->reserve(['cleanup'], 'w1');
        $this->assertSame($id, (int) $job['id']);
        $this->assertNull($this->queue->reserve(['cleanup'], 'w2'), 'a reserved job must not be handed out twice');
        $this->queue->complete($id);
        $this->assertSame('completed', $this->jobStatus($id));
    }

    public function testFailRetriesThenDies(): void
    {
        $id = $this->queue->push('Tests\\Fake', [], 'cleanup', maxAttempts: 2);
        $job = $this->queue->reserve(['cleanup'], 'w1');
        $this->assertTrue($this->queue->fail($job, 'boom'));
        $this->assertSame('pending', $this->jobStatus($id));
        $this->db->query('UPDATE jobs SET available_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 1), $id]);
        $job = $this->queue->reserve(['cleanup'], 'w1');
        $this->assertFalse($this->queue->fail($job, 'boom again'));
        $this->assertSame('dead', $this->jobStatus($id));
        $this->queue->retry($id);
        $this->assertSame('pending', $this->jobStatus($id));
    }

    public function testCancelPendingJob(): void
    {
        $id = $this->queue->push('Tests\\Fake', [], 'cleanup');
        $this->queue->cancel($id);
        $this->assertSame('cancelled', $this->jobStatus($id));
        $this->assertNull($this->queue->reserve(['cleanup'], 'w1'));
    }

    public function testRecoverStaleRequeuesDeadWorkerJobs(): void
    {
        $id = $this->queue->push('Tests\\Fake', [], 'cleanup');
        $this->queue->reserve(['cleanup'], 'w1');
        $this->db->query('UPDATE jobs SET heartbeat_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 3600), $id]);
        $this->assertGreaterThanOrEqual(1, $this->queue->recoverStale(600));
        $this->assertSame('pending', $this->jobStatus($id));
    }

    private function jobStatus(int $id): string
    {
        return (string) $this->db->fetch('SELECT status FROM jobs WHERE id = ?', [$id])['status'];
    }
}
