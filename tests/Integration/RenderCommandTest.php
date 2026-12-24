<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Jobs\RenderVideoJob;
use App\Services\Editor\DocumentService;
use PHPUnit\Framework\TestCase;

final class RenderCommandTest extends TestCase
{
    public function testBuildsArgumentArrayWithoutShellInterpolation(): void
    {
        $docs = new DocumentService();
        $doc = $docs->blank('video', 1280, 720, 30);
        $evil = "'; rm -rf / #\$(whoami)";
        $doc['clips'][] = ['id' => 'clp_c', 'track_id' => $doc['tracks'][1]['id'], 'kind' => 'color', 'color' => '#ff0000', 'start_ms' => 0, 'duration_ms' => 2000];
        $doc['clips'][] = ['id' => 'clp_t', 'track_id' => $doc['tracks'][0]['id'], 'kind' => 'text', 'start_ms' => 0, 'duration_ms' => 2000,
            'text' => ['content' => $evil], 'keyframes' => ['x' => [['t' => 0, 'v' => 0.2], ['t' => 2000, 'v' => 0.8]]]];
        $doc = $docs->sanitize($doc, 'video')['document'];

        $work = sys_get_temp_dir() . '/viddeo-test-' . bin2hex(random_bytes(4));
        mkdir($work);
        try {
            [$args, $duration] = app(RenderVideoJob::class)->buildCommand($doc, ['resolution' => 720, 'fps' => 30, 'quality' => 'draft'], 0, true, 'mp4', $work);
            $this->assertIsList($args);
            $this->assertEqualsWithDelta(2.0, $duration, 0.01);
            $this->assertContains('-filter_complex', $args);
            $graph = $args[array_search('-filter_complex', $args, true) + 1];
            $this->assertStringContainsString('drawtext', $graph);
            $this->assertStringContainsString('if(lt(t,', $graph, 'x keyframes become a time expression');
            $this->assertStringNotContainsString('rm -rf', $graph, 'user text goes through a textfile, not the filter graph');
            $this->assertStringContainsString('libx264', implode(' ', $args));
        } finally {
            array_map('unlink', glob("$work/*") ?: []);
            rmdir($work);
        }
    }
}
